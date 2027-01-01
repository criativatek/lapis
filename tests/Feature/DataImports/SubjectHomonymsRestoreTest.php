<?php

namespace Tests\Feature\DataImports;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Domain;
use App\Models\InstrumentType;
use App\Models\LessonSequence;
use App\Models\Organization;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\RecordScores;
use App\Services\Import\Backup\BuildImportPlan;
use App\Services\Import\Backup\SubjectAmbiguity;
use App\Services\StudentEnrollmentService;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

/**
 * Disciplinas com o mesmo nome numa cópia que não leva a referência estável nas linhas (v60, v61 e as v62
 * escritas antes de `subject_ulid`). O restauro nunca escolhe «a primeira» nem «a última»: resolve sozinho
 * só o que é certo, pergunta ao professor o resto e, até ele decidir, não grava nada.
 *
 * O restauro com substituição vive noutra frente: o cenário correspondente corre quando ela existir.
 *
 * Só dados fictícios.
 */
class SubjectHomonymsRestoreTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    /** The collections schema 62 adds (a v61 file has none of them). */
    private const array V62_COLLECTIONS = [
        'enrollment_characterisations', 'class_characterisations', 'domain_appreciation_decisions', 'subject_participations',
        'external_subject_results', 'calendar_events', 'academic_calendar_exceptions', 'lesson_sequences', 'student_distinctions',
    ];

    private User $teacher;

    private Organization $source;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo(Carbon::parse('2027-03-15 10:00:00'));
        $this->teacher = User::factory()->create(['name' => 'Professora Fictícia', 'email' => 'homonimas@exemplo.test']);
        $this->source = $this->teacher->personalOrganization();
        $this->subscribeOrganizationTo($this->source, 'pro');
        app(Entitlements::class)->flush();
    }

    // ------------------------------------------------------------------ cenários

    /** @return array<string, array{string}> */
    public static function olderFormats(): array
    {
        return ['cópia v62 sem subject_ulid (0.335.23)' => ['62'], 'cópia v61' => ['61']];
    }

    #[Test]
    #[DataProvider('olderFormats')]
    public function two_homonyms_both_in_use_are_asked_and_nothing_is_written_until_the_teacher_decides(string $format): void
    {
        $this->bothInUse();
        $file = $this->older($this->export(), (int) $format);
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($file, $owner, $destination);

        $plan = $this->plan($import, $owner, $destination);
        $this->assertFalse($plan['can_confirm'], 'Sem decisão, o restauro fica bloqueado.');
        // Quatro conjuntos: cada turma sozinha (a aplicação deixa uma turma usar um perfil de outra disciplina)
        // e cada perfil com os seus domínios.
        $this->assertSame(4, $plan['subject_pending']);
        $this->assertCount(1, $plan['subject_ambiguities']);
        $group = $plan['subject_ambiguities'][0];
        $this->assertSame('Matemática', $group['name']);
        $this->assertSame(['MAT7', 'MAT8'], collect($group['candidates'])->pluck('code')->sort()->values()->all());
        $this->assertCount(4, $group['components']);
        $this->assertTrue($group['needs_decision']);
        $this->assertSame(['7.º A', '8.º C'], collect($group['components'])->flatMap(fn (array $set): array => array_column($set['classes'], 'label'))->sort()->values()->all());
        // O que ajuda a decidir: o ano, o número de alunos, o perfil e os domínios — nunca o nome de um aluno.
        $seventh = collect($group['components'])->first(fn (array $set): bool => ($set['classes'][0]['label'] ?? null) === '7.º A');
        $this->assertSame(['label' => '7.º A', 'academic_year' => '2026/2027', 'students' => 2, 'profile' => 'Matemática 7.º ano'], array_diff_key($seventh['classes'][0], ['profile_key' => true]));
        $profile = collect($group['components'])->first(fn (array $set): bool => ($set['profiles'][0]['name'] ?? null) === 'Matemática 7.º ano');
        $this->assertSame(['name' => 'Matemática 7.º ano', 'academic_year' => '2026/2027', 'classes' => ['7.º A']], array_diff_key($profile['profiles'][0], ['key' => true]));
        $this->assertSame($seventh['classes'][0]['profile_key'], $profile['profiles'][0]['key'], 'A turma aponta o perfil pela chave, não pelo nome.');
        $this->assertSame(['Conhecimentos', 'Raciocínio'], collect($profile['domains'])->sort()->values()->all());
        $this->assertStringNotContainsString('Aluno', (string) json_encode($group));

        // Confirmar sem decidir: recusado, e nada é gravado.
        $this->actingAs($owner)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/confirm", ['plan_fingerprint' => $plan['fingerprint']])->assertSessionHasErrors('import');
        $this->assertSame(0, $this->rowsIn($destination, 'classes'));
        $this->assertSame(0, $this->rowsIn($destination, 'subjects'));

        // A professora indica a correspondência: cada turma volta com a SUA disciplina (e o seu perfil e domínios).
        $this->choose($import, $owner, $destination, $group, ['7.º A' => 'MAT7', '8.º C' => 'MAT8']);
        $plan = $this->plan($import, $owner, $destination);
        $this->assertTrue($plan['can_confirm']);
        $this->confirm($import, $owner, $destination, $plan['fingerprint']);

        $this->assertSame(['7.º A' => 'MAT7', '8.º C' => 'MAT8'], $this->classSubjects($destination));
        $this->assertSame(['Matemática 7.º ano' => 'MAT7', 'Matemática 8.º ano' => 'MAT8'], $this->profileSubjects($destination));
        $this->assertSame(['Conhecimentos' => 'MAT7', 'Números' => 'MAT8', 'Raciocínio' => 'MAT7'], $this->domainSubjects($destination));
    }

    #[Test]
    public function only_one_homonym_in_use_by_the_rows_is_resolved_by_exclusion_without_asking(): void
    {
        // A «Matemática» MAT8 só vai na cópia por causa de uma sequência de aulas; a turma (sem perfil) só pode ser da outra.
        $this->bothInUse(withEighth: false, sequenceOn: 'MAT8', withProfile: false);
        $file = $this->older($this->export(), 62);
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($file, $owner, $destination);
        $plan = $this->plan($import, $owner, $destination);

        $this->assertFalse(collect($plan['subject_ambiguities'])->contains('needs_decision', true), 'Sem passo para o professor.');
        $this->assertSame('elimination', $plan['subject_ambiguities'][0]['components'][0]['automatic']);
        $this->confirm($import, $owner, $destination, $plan['fingerprint']);
        $this->assertSame(['7.º A' => 'MAT7'], $this->classSubjects($destination));
    }

    #[Test]
    public function with_a_class_and_its_profile_the_exclusion_is_not_enough_and_the_teacher_is_asked(): void
    {
        // A turma e o perfil podem ser de disciplinas diferentes: com dois conjuntos por resolver e uma só
        // disciplina «obrigatória», não se sabe qual dos dois é dela. Pergunta-se.
        $this->bothInUse(withEighth: false, sequenceOn: 'MAT8');
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($this->older($this->export(), 62), $owner, $destination);
        $plan = $this->plan($import, $owner, $destination);

        $this->assertSame(2, $plan['subject_pending']);
        $this->choose($import, $owner, $destination, $plan['subject_ambiguities'][0], ['7.º A' => 'MAT7']);
        $plan = $this->plan($import, $owner, $destination);
        $this->confirm($import, $owner, $destination, $plan['fingerprint']);
        $this->assertSame(['7.º A' => 'MAT7'], $this->classSubjects($destination));
        $this->assertSame(['Matemática 7.º ano' => 'MAT7'], $this->profileSubjects($destination));
    }

    #[Test]
    public function a_class_using_a_profile_of_the_homonym_keeps_each_on_its_own_subject(): void
    {
        // A 7.º A (MAT7) usa o perfil da MAT8 — a aplicação deixa. A professora indica cada um; nada se junta por dedução.
        $this->bothInUse(seventhUsesEighthProfile: true);
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($this->older($this->export(), 62), $owner, $destination);
        $group = $this->plan($import, $owner, $destination)['subject_ambiguities'][0];
        $seventh = collect($group['components'])->first(fn (array $set): bool => ($set['classes'][0]['label'] ?? null) === '7.º A');
        $this->assertSame('Matemática 8.º ano', $seventh['classes'][0]['profile']);

        $this->choose($import, $owner, $destination, $group, ['7.º A' => 'MAT7', '8.º C' => 'MAT8', 'perfil:Matemática 7.º ano' => 'MAT7', 'perfil:Matemática 8.º ano' => 'MAT8']);
        $plan = $this->plan($import, $owner, $destination);
        $this->confirm($import, $owner, $destination, $plan['fingerprint']);
        $this->assertSame(['7.º A' => 'MAT7', '8.º C' => 'MAT8'], $this->classSubjects($destination));
        $this->assertSame(['Matemática 7.º ano' => 'MAT7', 'Matemática 8.º ano' => 'MAT8'], $this->profileSubjects($destination));
    }

    #[Test]
    public function joining_two_sets_whose_elements_cannot_live_together_is_refused_before_restoring(): void
    {
        // Os dois perfis têm um domínio «Conhecimentos»: levados para a mesma disciplina, a base de dados recusaria
        // o segundo a meio do restauro. A pré-visualização devolve a decisão ao professor, com o motivo.
        $this->bothInUse(eighthDomains: [['name' => 'Conhecimentos', 'weight' => 50], ['name' => 'Números', 'weight' => 50]]);
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($this->older($this->export(), 62), $owner, $destination);
        $group = $this->plan($import, $owner, $destination)['subject_ambiguities'][0];

        $this->choose($import, $owner, $destination, $group, ['7.º A' => 'MAT7', '8.º C' => 'MAT7']);
        $plan = $this->plan($import, $owner, $destination);
        $this->assertFalse($plan['can_confirm']);
        $this->assertSame(2, $plan['subject_pending']);
        $this->assertStringContainsString('o domínio «Conhecimentos» aparece nos dois', $plan['subject_ambiguities'][0]['problems'][0]);
        $this->actingAs($owner)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/confirm", ['plan_fingerprint' => $plan['fingerprint']])->assertSessionHasErrors('import');
        $this->assertSame(0, $this->rowsIn($destination, 'classes'));
    }

    #[Test]
    public function a_homonym_of_the_file_the_restore_cannot_use_is_never_offered(): void
    {
        // A MAT8 da cópia tem um ulid que esta instalação não conhece e o código de uma disciplina que a conta já
        // tem: não se pode usar (é um conflito). Oferece-se a da conta, nunca a do ficheiro.
        $this->bothInUse();
        $json = $this->older($this->export(), 62);
        foreach ($json['subjects'] as $index => $row) {
            if ($row['code'] === 'MAT8') {
                $json['subjects'][$index]['ulid'] = '01JZZZZZZZZZZZZZZZZZZZZZZZ';
            }
        }
        [$owner, $destination] = $this->emptyAccount();
        $this->inOrganization($destination, fn () => Subject::create(['name' => 'Matemática', 'code' => 'MAT8']));
        $import = $this->upload($json, $owner, $destination);
        $group = $this->plan($import, $owner, $destination)['subject_ambiguities'][0];

        $this->assertSame(['destination' => ['MAT8'], 'file' => ['MAT7']], collect($group['candidates'])->groupBy('origin')->map(fn ($candidates): array => $candidates->pluck('code')->all())->sortKeys()->all());
        $this->choose($import, $owner, $destination, $group, ['7.º A' => 'MAT7', '8.º C' => 'MAT8']);
        $plan = $this->plan($import, $owner, $destination);
        $this->confirm($import, $owner, $destination, $plan['fingerprint']);
        $this->assertSame(['7.º A' => 'MAT7', '8.º C' => 'MAT8'], $this->classSubjects($destination));
        $this->assertSame(1, $this->inOrganization($destination, fn (): int => Subject::query()->where('code', 'MAT8')->count()));
    }

    #[Test]
    public function a_profile_that_changed_subject_keeps_each_version_with_its_own_domains(): void
    {
        // O perfil do 7.º A foi criado na MAT8 e depois mudou para a MAT7: a versão antiga (congelada) fica com os
        // domínios da MAT8, a atual com os da MAT7. Nada se junta por dedução, e nada rebenta a meio.
        $this->bothInUse(withEighth: false);
        $this->inOrganization($this->source, function (): void {
            $profile = AssessmentProfile::query()->where('name', 'Matemática 7.º ano')->sole();
            $old = AssessmentProfileVersion::query()->where('assessment_profile_id', $profile->id)->sole();
            $eighth = Subject::query()->where('code', 'MAT8')->sole();
            $legacy = Domain::create(['subject_id' => $eighth->id, 'name' => 'Conhecimentos', 'code' => 'CONHECIMENTOS', 'sequence' => 1, 'is_active' => true]);
            // A versão 1 (antiga) passa a ter os domínios da MAT8; a versão 2 (atual) fica com os da MAT7.
            DB::table('assessment_profile_versions')->where('id', $old->id)->update(['status' => 'superseded']);
            $current = $old->replicate(['ulid', 'active_flag'])->forceFill(['version_number' => 2, 'status' => 'active']);
            $current->save();
            DB::table('profile_version_domains')->where('assessment_profile_version_id', $old->id)->get()->each(function (object $row) use ($current): void {
                DB::table('profile_version_domains')->insert(['assessment_profile_version_id' => $current->id, 'domain_id' => $row->domain_id, 'weight_percent' => $row->weight_percent, 'sequence' => $row->sequence, 'created_at' => now(), 'updated_at' => now()]);
            });
            DB::table('profile_version_domains')->where('assessment_profile_version_id', $old->id)->delete();
            DB::table('profile_version_domains')->insert(['assessment_profile_version_id' => $old->id, 'domain_id' => $legacy->id, 'weight_percent' => 100, 'sequence' => 1, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('assessment_profiles')->where('id', $profile->id)->update(['current_version_id' => $current->id]);
        });
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($this->older($this->export(), 62), $owner, $destination);
        $group = $this->plan($import, $owner, $destination)['subject_ambiguities'][0];

        $legacySet = collect($group['components'])->first(fn (array $set): bool => $set['profiles'] === [] && $set['classes'] === []);
        $this->assertNotNull($legacySet, 'Os domínios da versão antiga são um conjunto próprio.');
        $this->assertSame(['Conhecimentos'], $legacySet['domains']);
        $this->assertSame(['Perfil «Matemática 7.º ano», versão 1'], $legacySet['context']);
        $this->assertFalse($legacySet['can_skip'], 'A versão antiga não pode ficar sem os seus domínios.');

        // A professora junta tudo na MAT7: os dois «Conhecimentos» colidiriam — volta a pedir, com o motivo.
        $this->choose($import, $owner, $destination, $group, ['7.º A' => 'MAT7', 'domínio:Conhecimentos' => 'MAT7']);
        $plan = $this->plan($import, $owner, $destination);
        $this->assertFalse($plan['can_confirm']);
        $this->assertNotEmpty($plan['subject_ambiguities'][0]['problems']);

        // Com a versão antiga na MAT8, restaura-se tudo, cada um na sua.
        $this->choose($import, $owner, $destination, $group, ['7.º A' => 'MAT7', 'domínio:Conhecimentos' => 'MAT8']);
        $plan = $this->plan($import, $owner, $destination);
        $this->confirm($import, $owner, $destination, $plan['fingerprint']);
        $this->assertSame(['MAT7', 'MAT8'], $this->inOrganization($destination, fn (): array => Domain::query()->with('subject')->where('name', 'Conhecimentos')->get()->map(fn (Domain $domain): string => (string) $domain->subject?->code)->sort()->values()->all()));
        // A versão atual pesa os domínios da MAT7; a antiga, o da MAT8.
        $byVersion = $this->inOrganization($destination, fn (): array => DB::table('profile_version_domains')
            ->join('assessment_profile_versions', 'assessment_profile_versions.id', '=', 'profile_version_domains.assessment_profile_version_id')
            ->join('domains', 'domains.id', '=', 'profile_version_domains.domain_id')->join('subjects', 'subjects.id', '=', 'domains.subject_id')
            ->orderBy('assessment_profile_versions.version_number')->get(['assessment_profile_versions.version_number', 'subjects.code'])
            ->groupBy('version_number')->map(fn ($rows): array => $rows->pluck('code')->unique()->values()->all())->all());
        $this->assertSame([1 => ['MAT8'], 2 => ['MAT7']], $byVersion);
    }

    #[Test]
    public function with_three_versions_only_the_conflicting_one_is_set_apart(): void
    {
        // v1 com «Conhecimentos» da MAT8; v2 com «Conhecimentos» e «Raciocínio» da MAT7; v3 (rascunho) com «Saberes»
        // da MAT7. Só a v1 conflitua: a v2 continua com o perfil, mesmo não sendo a mais recente.
        $this->bothInUse(withEighth: false);
        $this->inOrganization($this->source, function (): void {
            $profile = AssessmentProfile::query()->where('name', 'Matemática 7.º ano')->sole();
            $v2 = AssessmentProfileVersion::query()->where('assessment_profile_id', $profile->id)->sole();
            $eighth = Subject::query()->where('code', 'MAT8')->sole();
            $legacy = Domain::create(['subject_id' => $eighth->id, 'name' => 'Conhecimentos', 'code' => 'CONHECIMENTOS', 'sequence' => 1, 'is_active' => true]);
            $saberes = Domain::create(['subject_id' => $profile->subject_id, 'name' => 'Saberes', 'code' => 'SABERES', 'sequence' => 3, 'is_active' => true]);
            $v1 = AssessmentProfileVersion::query()->whereKey($v2->id)->sole()->replicate(['ulid', 'active_flag'])->forceFill(['version_number' => 0, 'status' => 'superseded']);
            $v1->save();
            DB::table('profile_version_domains')->insert(['assessment_profile_version_id' => $v1->id, 'domain_id' => $legacy->id, 'weight_percent' => 100, 'sequence' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $v3 = AssessmentProfileVersion::query()->whereKey($v2->id)->sole()->replicate(['ulid', 'active_flag'])->forceFill(['version_number' => 3, 'status' => 'draft']);
            $v3->save();
            DB::table('profile_version_domains')->insert(['assessment_profile_version_id' => $v3->id, 'domain_id' => $saberes->id, 'weight_percent' => 100, 'sequence' => 1, 'created_at' => now(), 'updated_at' => now()]);
        });
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($this->older($this->export(), 62), $owner, $destination);
        $group = $this->plan($import, $owner, $destination)['subject_ambiguities'][0];

        $loose = collect($group['components'])->filter(fn (array $set): bool => $set['profiles'] === [] && $set['classes'] === [])->values();
        $this->assertCount(1, $loose);
        $this->assertSame(['Conhecimentos'], $loose[0]['domains']);
        $profileSet = collect($group['components'])->first(fn (array $set): bool => $set['profiles'] !== []);
        $this->assertSame(['Conhecimentos', 'Raciocínio', 'Saberes'], collect($profileSet['domains'])->sort()->values()->all());
    }

    #[Test]
    public function what_already_exists_still_counts_for_the_exclusion_so_a_new_class_is_asked_not_guessed(): void
    {
        // Na própria conta: a 7.º A (MAT7) e o perfil da 8.º (MAT8) já existem; a 8.º C chega com outra identidade
        // (como se tivesse sido apagada), e há uma sequência na MAT8. A MAT7 está explicada pela 7.º A: a 8.º C não
        // pode ser atribuída à MAT7 por exclusão — pergunta-se.
        $this->bothInUse(sequenceOn: 'MAT8');
        $json = $this->older($this->export(), 62);
        foreach ($json['classes'] as $index => $row) {
            if ($row['label'] === '8.º C') {
                $old = $row['ulid'];
                $json['classes'][$index]['ulid'] = '01JZZZZZZZZZZZZZZZZZZZZZZX';
                $json['classes'][$index]['label'] = '8.º C (reposta)';
                foreach ($json['enrollments'] as $enrollmentIndex => $enrollment) {
                    if ($enrollment['class_ulid'] === $old) {
                        $json['enrollments'][$enrollmentIndex]['class_ulid'] = '01JZZZZZZZZZZZZZZZZZZZZZZX';
                    }
                }
            }
        }
        $import = $this->upload($json, $this->teacher, $this->source);
        $plan = $this->plan($import, $this->teacher, $this->source);

        $this->assertSame(1, $plan['subject_pending']);
        $set = $plan['subject_ambiguities'][0]['components'][0];
        $this->assertSame('8.º C (reposta)', $set['classes'][0]['label']);
        $this->assertNull($set['automatic']);
    }

    #[Test]
    public function a_homonym_nothing_uses_is_not_recreated_when_everything_else_already_exists(): void
    {
        // Na própria conta, tudo existe; a «Matemática» MAT8 sem uso foi apagada depois da cópia. Restaurar não a
        // recria vazia.
        $this->bothInUse(withEighth: false, sequenceOn: 'MAT8');
        $json = $this->older($this->export(), 62);
        $json['lesson_sequences'] = [];
        $this->inOrganization($this->source, function (): void {
            LessonSequence::query()->delete();
            Subject::query()->where('code', 'MAT8')->delete();
        });
        $import = $this->upload($json, $this->teacher, $this->source);
        $plan = $this->plan($import, $this->teacher, $this->source);

        $this->assertSame([], $plan['subject_ambiguities']);
        $eighthUlid = collect($json['subjects'])->firstWhere('code', 'MAT8')['ulid'];
        $this->assertSame('unsupported', collect($plan['rows']['subjects'])->firstWhere('ulid', $eighthUlid)['classification']);
    }

    #[Test]
    public function a_version_sharing_a_domain_with_a_conflicting_one_never_makes_the_profile_impossible(): void
    {
        // Na disciplina antiga (MAT8): v1 com «Conhecimentos» e «Números», v2 só com «Números» (partilhado). Depois
        // o perfil mudou para a MAT7: v3 (atual) com «Conhecimentos» e «Raciocínio». A v1 e a v2 ficam juntas, à
        // parte; o perfil fica com a v3 — e há sempre uma escolha que restaura tudo.
        $this->bothInUse(withEighth: false);
        $this->inOrganization($this->source, function (): void {
            $profile = AssessmentProfile::query()->where('name', 'Matemática 7.º ano')->sole();
            $current = AssessmentProfileVersion::query()->where('assessment_profile_id', $profile->id)->sole();
            DB::table('assessment_profile_versions')->where('id', $current->id)->update(['version_number' => 3]);
            $eighth = Subject::query()->where('code', 'MAT8')->sole();
            $legacy = Domain::create(['subject_id' => $eighth->id, 'name' => 'Conhecimentos', 'code' => 'CONHECIMENTOS', 'sequence' => 1, 'is_active' => true]);
            $numbers = Domain::create(['subject_id' => $eighth->id, 'name' => 'Números', 'code' => 'NUMEROS', 'sequence' => 2, 'is_active' => true]);
            foreach ([1 => [$legacy, $numbers], 2 => [$numbers]] as $number => $domains) {
                $version = $current->fresh()->replicate(['ulid', 'active_flag'])->forceFill(['version_number' => $number, 'status' => 'superseded']);
                $version->save();
                foreach ($domains as $sequence => $domain) {
                    DB::table('profile_version_domains')->insert(['assessment_profile_version_id' => $version->id, 'domain_id' => $domain->id, 'weight_percent' => $domains === [$numbers] ? 100 : 50, 'sequence' => $sequence + 1, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        });
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($this->older($this->export(), 62), $owner, $destination);
        $group = $this->plan($import, $owner, $destination)['subject_ambiguities'][0];

        $loose = collect($group['components'])->filter(fn (array $set): bool => $set['classes'] === [] && $set['profiles'] === [])->values();
        $this->assertCount(1, $loose);
        $this->assertSame(['Conhecimentos', 'Números'], collect($loose[0]['domains'])->sort()->values()->all());
        $answers = ['7.º A' => 'MAT7', 'perfil:Matemática 7.º ano' => 'MAT7'];
        foreach ($group['components'] as $set) {
            if ($set['classes'] === [] && $set['profiles'] === []) {
                $answers['domínio:'.$set['domains'][0]] = 'MAT8';
            }
        }
        $this->choose($import, $owner, $destination, $group, $answers);
        $plan = $this->plan($import, $owner, $destination);
        $this->assertSame([], $plan['subject_ambiguities'][0]['problems'], 'O perfil nunca fica impossível de restaurar.');
        $this->assertTrue($plan['can_confirm']);
        $this->confirm($import, $owner, $destination, $plan['fingerprint']);
        $this->assertSame(['Matemática 7.º ano' => 'MAT7'], $this->profileSubjects($destination));
        $this->assertSame(['Conhecimentos' => 'MAT8', 'Números' => 'MAT8'], $this->inOrganization($destination, fn (): array => Domain::query()->with('subject')->whereIn('name', ['Números'])->orWhere(fn ($query) => $query->where('name', 'Conhecimentos')->whereHas('subject', fn ($subject) => $subject->where('code', 'MAT8')))->orderBy('name')->get()->mapWithKeys(fn (Domain $domain): array => [$domain->name => (string) $domain->subject?->code])->all()));
    }

    #[Test]
    public function a_new_class_taken_to_a_subject_where_the_same_class_already_exists_says_so(): void
    {
        // Na própria conta, uma turma «7.º A» chega com outra identidade: levada para a MAT7, onde a 7.º A já existe,
        // a base de dados recusá-la-ia. A janela diz que já existe, e não volta a marcar essa escolha.
        $this->bothInUse();
        $json = $this->older($this->export(), 62);
        foreach ($json['classes'] as $index => $row) {
            if ($row['label'] === '8.º C') {
                $json['classes'][$index]['ulid'] = '01JZZZZZZZZZZZZZZZZZZZZZZW';
                $json['classes'][$index]['label'] = '7.º A';
                $json['classes'][$index]['academic_year_ulid'] = collect($json['classes'])->firstWhere('label', '7.º A')['academic_year_ulid'];
            }
        }
        $import = $this->upload($json, $this->teacher, $this->source);
        $group = $this->plan($import, $this->teacher, $this->source)['subject_ambiguities'][0];
        $set = $group['components'][0];
        $mat7 = collect($group['candidates'])->firstWhere('code', 'MAT7')['key'];

        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->source->id])->post("/data-imports/{$import->ulid}/subject-choices", [
            'choices' => [$group['key'] => [$set['key'] => $mat7]],
        ])->assertRedirect();
        $after = $this->plan($import, $this->teacher, $this->source)['subject_ambiguities'][0];
        $this->assertStringContainsString('Já existe nesta conta', $after['problems'][0]);
        $this->assertNull($after['components'][0]['previous_choice']);
        $this->assertNull($after['components'][0]['choice']);
    }

    #[Test]
    public function a_draft_version_with_renamed_domains_stays_with_its_profile(): void
    {
        // A versão ativa tem «Conhecimentos» e «Raciocínio»; um rascunho mudou-lhes o nome (domínios novos na mesma
        // disciplina). Sem prova de disciplinas diferentes, o perfil fica com os domínios de todas as versões.
        $this->bothInUse(withEighth: false, sequenceOn: 'MAT8');
        $this->inOrganization($this->source, function (): void {
            $profile = AssessmentProfile::query()->where('name', 'Matemática 7.º ano')->sole();
            app(ProfileBuilder::class)->update($profile, ['academic_year_id' => $profile->academic_year_id, 'subject_id' => $profile->subject_id, 'name' => $profile->name], Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id, [['name' => 'Números e operações', 'weight' => 50], ['name' => 'Álgebra', 'weight' => 50]]);
        });
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($this->older($this->export(), 62), $owner, $destination);
        $group = $this->plan($import, $owner, $destination)['subject_ambiguities'][0];

        $this->assertFalse(collect($group['components'])->contains(fn (array $set): bool => $set['profiles'] === [] && $set['classes'] === []), 'Nenhum conjunto de domínios solto.');
        $profileSet = collect($group['components'])->first(fn (array $set): bool => $set['profiles'] !== []);
        $this->assertSame(['Conhecimentos', 'Números e operações', 'Raciocínio', 'Álgebra'], collect($profileSet['domains'])->sort()->values()->all());
    }

    #[Test]
    public function while_something_is_pending_the_homonyms_of_the_file_are_not_announced_as_left_out(): void
    {
        $this->bothInUse();
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($this->older($this->export(), 62), $owner, $destination);
        $plan = $this->plan($import, $owner, $destination);

        $this->assertSame(['new', 'new'], collect($plan['rows']['subjects'])->where('name', 'Matemática')->pluck('classification')->values()->all());
    }

    #[Test]
    public function joining_to_the_accounts_subject_where_a_profile_with_the_same_name_already_lives_never_fails_halfway(): void
    {
        $this->bothInUse();
        $file = $this->older($this->export(), 62);
        // O perfil da cópia existe noutra conta desta instalação (o ulid é conhecido): é o caminho em que, antes,
        // se associava pelo nome ao perfil da conta. Levado para a disciplina da conta, nunca se funde.
        [$owner, $destination] = $this->emptyAccount();
        $this->inOrganization($destination, function (): void {
            $year = AcademicYear::create(['label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30', 'status' => 'active', 'country_code' => 'PT']);
            $mine = Subject::create(['name' => 'Matemática', 'code' => 'MAT']);
            app(ProfileBuilder::class)->create(['academic_year_id' => $year->id, 'subject_id' => $mine->id, 'name' => 'Matemática 8.º ano'], Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id, [['name' => 'Cálculo', 'weight' => 100]]);
        });
        $import = $this->upload($file, $owner, $destination);
        $group = $this->plan($import, $owner, $destination)['subject_ambiguities'][0];

        $this->choose($import, $owner, $destination, $group, ['7.º A' => 'MAT7', '8.º C' => 'MAT']);
        $plan = $this->plan($import, $owner, $destination);
        $eighthProfile = collect($plan['rows']['assessment_profiles'])->firstWhere('name', 'Matemática 8.º ano');
        // Nunca «novo» (a base de dados recusá-lo-ia a meio do restauro), e nunca fundido com o perfil da conta pelo nome.
        $this->assertSame('conflict', $eighthProfile['classification']);
        $this->confirm($import, $owner, $destination, $plan['fingerprint']);
        $this->assertSame(['7.º A' => 'MAT7', '8.º C' => 'MAT'], $this->classSubjects($destination));
    }

    #[Test]
    public function in_an_institution_a_member_only_sees_the_destination_classes_they_teach(): void
    {
        $this->bothInUse();
        $file = $this->older($this->export(), 62);
        $head = User::factory()->create();
        $member = User::factory()->create();
        $school = Organization::factory()->institutional()->create(['owner_id' => $head->id]);
        $school->members()->attach([$head->id => ['joined_at' => now()], $member->id => ['joined_at' => now()]]);
        $this->subscribeOrganizationTo($school, 'institutional');
        app(Entitlements::class)->flush();
        $this->inOrganization($school, function () use ($head, $member): void {
            $year = AcademicYear::create(['label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30', 'status' => 'active', 'country_code' => 'PT']);
            $maths = Subject::create(['name' => 'Matemática', 'code' => 'MAT']);
            SchoolClass::create(['academic_year_id' => $year->id, 'subject_id' => $maths->id, 'label' => '9.º do colega', 'status' => 'active'])->teachers()->attach($head, ['role' => 'owner']);
            SchoolClass::create(['academic_year_id' => $year->id, 'subject_id' => $maths->id, 'label' => '9.º meu', 'status' => 'active'])->teachers()->attach($member, ['role' => 'owner']);
        });

        $import = $this->upload($file, $member, $school);
        $group = $this->plan($import, $member, $school)['subject_ambiguities'][0];
        $this->assertSame(['9.º meu'], collect($group['candidates'])->firstWhere('code', 'MAT')['destination_classes']);
    }

    #[Test]
    public function homonyms_of_different_years_with_different_classes_criteria_and_weights_keep_each_set_together(): void
    {
        $this->bothInUse(eighthYear: '2025/2026');
        $file = $this->older($this->export(), 61);
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($file, $owner, $destination);
        $group = $this->plan($import, $owner, $destination)['subject_ambiguities'][0];

        $years = collect($group['components'])->filter(fn (array $set): bool => $set['classes'] !== [])->mapWithKeys(fn (array $set): array => [$set['classes'][0]['label'] => $set['classes'][0]['academic_year']])->sortKeys()->all();
        $this->assertSame(['7.º A' => '2026/2027', '8.º C' => '2025/2026'], $years, 'O ano ajuda a decidir, mas não decide: continua a perguntar.');
        $this->assertTrue($group['needs_decision']);

        // A escolha contrária à origem também é respeitada — é o professor que decide — e cada conjunto fica inteiro.
        $this->choose($import, $owner, $destination, $group, ['7.º A' => 'MAT8', '8.º C' => 'MAT7']);
        $plan = $this->plan($import, $owner, $destination);
        $this->confirm($import, $owner, $destination, $plan['fingerprint']);
        $this->assertSame(['7.º A' => 'MAT8', '8.º C' => 'MAT7'], $this->classSubjects($destination));
        $this->assertSame(['Matemática 7.º ano' => 'MAT8', 'Matemática 8.º ano' => 'MAT7'], $this->profileSubjects($destination));
        $weights = $this->inOrganization($destination, fn (): array => DB::table('profile_version_domains')
            ->join('domains', 'domains.id', '=', 'profile_version_domains.domain_id')->orderBy('domains.name')->pluck('weight_percent', 'domains.name')->map(fn ($weight): string => str_contains((string) $weight, '.') ? rtrim(rtrim((string) $weight, '0'), '.') : (string) $weight)->all());
        $this->assertSame(['Conhecimentos' => '60', 'Números' => '100', 'Raciocínio' => '40'], $weights);
    }

    #[Test]
    public function not_restoring_a_set_leaves_it_out_and_restores_the_rest(): void
    {
        $this->bothInUse();
        $file = $this->older($this->export(), 62);
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($file, $owner, $destination);
        $group = $this->plan($import, $owner, $destination)['subject_ambiguities'][0];

        $this->choose($import, $owner, $destination, $group, ['7.º A' => 'MAT7', '8.º C' => SubjectAmbiguity::SKIP]);
        $plan = $this->plan($import, $owner, $destination);
        $eighth = collect($plan['rows']['classes'])->firstWhere('label', '8.º C');
        $this->assertSame('invalid', $eighth['classification']);
        $this->assertStringContainsString('escolheu não associar', (string) $eighth['reason']);
        $this->confirm($import, $owner, $destination, $plan['fingerprint']);
        $this->assertSame(['7.º A' => 'MAT7'], $this->classSubjects($destination));
    }

    #[Test]
    public function into_an_account_with_data_a_homonym_of_the_account_is_offered_and_the_account_keeps_its_own(): void
    {
        $this->bothInUse();
        $file = $this->older($this->export(), 62);
        [$owner, $destination] = $this->emptyAccount();
        // A conta já tem a sua «Matemática» (outro código) com uma turma.
        $this->inOrganization($destination, function () use ($owner): void {
            $year = AcademicYear::create(['label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30', 'status' => 'active', 'country_code' => 'PT']);
            $mine = Subject::create(['name' => 'Matemática', 'code' => 'MAT']);
            $class = SchoolClass::create(['academic_year_id' => $year->id, 'subject_id' => $mine->id, 'label' => '9.º X', 'status' => 'active']);
            $class->teachers()->attach($owner, ['role' => 'owner']);
        });
        $import = $this->upload($file, $owner, $destination);
        $group = $this->plan($import, $owner, $destination)['subject_ambiguities'][0];

        $existing = collect($group['candidates'])->firstWhere('code', 'MAT');
        $this->assertSame('destination', $existing['origin']);
        $this->assertSame(['9.º X'], $existing['destination_classes'], 'Mostra o que a conta já tem com essa disciplina.');

        // O 8.º C junta-se à disciplina que a conta já tem; o 7.º A fica com a da cópia.
        $this->choose($import, $owner, $destination, $group, ['7.º A' => 'MAT7', '8.º C' => 'MAT']);
        $plan = $this->plan($import, $owner, $destination);
        $this->confirm($import, $owner, $destination, $plan['fingerprint']);
        $this->assertSame(['7.º A' => 'MAT7', '8.º C' => 'MAT', '9.º X' => 'MAT'], $this->classSubjects($destination));
        $this->assertSame(1, $this->inOrganization($destination, fn (): int => Subject::query()->where('code', 'MAT')->count()), 'A disciplina da conta não é duplicada.');
        $this->assertSame(0, $this->inOrganization($destination, fn (): int => Subject::query()->where('code', 'MAT8')->count()), 'A homónima da cópia que nada ficou a usar não é criada.');
    }

    #[Test]
    public function restoring_into_the_account_that_has_the_sets_resolves_them_by_what_it_already_has(): void
    {
        $this->bothInUse();
        $file = $this->older($this->export(), 62);
        $import = $this->upload($file, $this->teacher, $this->source);
        $plan = $this->plan($import, $this->teacher, $this->source);

        // Tudo já existe na conta: nada é escrito, e nada há a decidir — nem sequer um grupo a mostrar.
        $this->assertSame([], $plan['subject_ambiguities']);
        $this->assertSame(0, $plan['subject_pending']);
    }

    #[Test]
    public function a_changed_choice_after_the_preview_refuses_the_confirmation_of_that_preview(): void
    {
        $this->bothInUse();
        $file = $this->older($this->export(), 62);
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($file, $owner, $destination);
        $group = $this->plan($import, $owner, $destination)['subject_ambiguities'][0];
        $this->choose($import, $owner, $destination, $group, ['7.º A' => 'MAT7', '8.º C' => 'MAT8']);
        $seen = $this->plan($import, $owner, $destination)['fingerprint'];

        // Noutro separador, a escolha muda.
        $this->choose($import, $owner, $destination, $group, ['7.º A' => 'MAT8', '8.º C' => 'MAT7']);
        $this->actingAs($owner)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/confirm", ['plan_fingerprint' => $seen])->assertSessionHasErrors('import');
        $this->assertSame(0, $this->rowsIn($destination, 'classes'));
    }

    #[Test]
    public function a_choice_the_analysis_does_not_offer_is_ignored(): void
    {
        $this->bothInUse();
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($this->older($this->export(), 62), $owner, $destination);
        $group = $this->plan($import, $owner, $destination)['subject_ambiguities'][0];

        $this->actingAs($owner)->withSession(['organization_id' => $destination->id])->post("/data-imports/{$import->ulid}/subject-choices", [
            'choices' => [$group['key'] => [$group['components'][0]['key'] => 'file:01ARZ3NDEKTSV4RRFFQ69G5FAV'], 'grupo-inventado' => ['x' => 'skip']],
        ])->assertRedirect();

        $this->assertSame([], $import->fresh()->canonical_snapshot[SubjectAmbiguity::CHOICES_KEY] ?? null);
        $this->assertFalse($this->plan($import, $owner, $destination)['can_confirm']);
    }

    #[Test]
    public function without_homonyms_an_older_backup_restores_with_no_additional_step(): void
    {
        $this->bothInUse(withEighth: false);
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($this->older($this->export(), 61), $owner, $destination);
        $plan = $this->plan($import, $owner, $destination);

        $this->assertSame([], $plan['subject_ambiguities']);
        $this->assertTrue($plan['can_confirm']);
        $this->confirm($import, $owner, $destination, $plan['fingerprint']);
        $this->assertSame(['7.º A' => 'MAT7'], $this->classSubjects($destination));
    }

    #[Test]
    public function the_new_schema_never_asks_even_with_homonyms(): void
    {
        $this->bothInUse();
        [$owner, $destination] = $this->emptyAccount();
        $import = $this->upload($this->export(), $owner, $destination);
        $plan = $this->plan($import, $owner, $destination);

        $this->assertSame([], $plan['subject_ambiguities'], 'Com subject_ulid não há nada a decidir.');
        $this->confirm($import, $owner, $destination, $plan['fingerprint']);
        $this->assertSame(['7.º A' => 'MAT7', '8.º C' => 'MAT8'], $this->classSubjects($destination));
    }

    #[Test]
    public function the_restore_with_replacement_keeps_the_teachers_correspondence(): void
    {
        if (! class_exists('App\\Services\\Import\\Backup\\BuildReplacementPlan')) {
            $this->markTestSkipped('O restauro com substituição ainda não está neste ramo (feat/restauro-com-substituicao). Este cenário corre quando entrar.');
        }

        // Restauro por substituição para a conta que já tem as duas turmas: a correspondência resolve-se pelo que
        // já existe (sem passo), substituir repõe a pontuação alterada depois da cópia, e nunca muda a disciplina
        // de uma turma para a homónima.
        $this->bothInUse();
        $score = $this->inOrganization($this->source, function (): StudentItemScore {
            $class = SchoolClass::query()->where('label', '7.º A')->sole();
            $domain = Domain::query()->where('name', 'Conhecimentos')->sole();
            $instrument = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => AcademicPeriod::create(['academic_year_id' => $class->academic_year_id, 'label' => '1.º Período', 'kind' => 'trimester', 'sequence' => 1, 'starts_on' => '2026-09-14', 'ends_on' => '2026-12-18', 'status' => 'open'])->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id, 'title' => 'Ficha fictícia', 'applied_on' => '2026-10-20',
                'status' => 'in_correction', 'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
            ], [['code' => 'Q1', 'label' => 'Questão', 'points_possible' => 10, 'domains' => [['domain_id' => $domain->id, 'allocation_percent' => 100]]]]);
            $enrollment = $class->enrollments()->orderBy('class_number')->firstOrFail();
            app(RecordScores::class)->save($instrument, [['enrollment_id' => $enrollment->id, 'instrument_item_id' => $instrument->items()->sole()->id, 'result_state' => 'assessed', 'points_earned' => 7]], $this->teacher);

            return StudentItemScore::query()->sole();
        });
        $file = $this->older($this->export(), 62);
        // Depois da cópia, a pontuação muda por engano.
        $this->inOrganization($this->source, fn () => $score->fresh()->forceFill(['points_earned' => 2])->save());

        $import = $this->upload($file, $this->teacher, $this->source);
        $props = $this->actingAs($this->teacher)->withSession(['organization_id' => $this->source->id])->get("/data-imports/{$import->ulid}")->viewData('page')['props'];
        $this->assertFalse(collect($props['plan']['subject_ambiguities'])->contains('needs_decision', true));
        $replace = collect($props['replacement']['domains'] ?? [])->mapWithKeys(fn (array $domain): array => [$domain['domain'] => $domain['fingerprint']])->all();
        $this->assertArrayHasKey('student_item_scores', $replace);

        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->source->id])->post("/data-imports/{$import->ulid}/confirm", [
            'plan_fingerprint' => $props['plan']['fingerprint'], 'replace' => $replace, 'replace_confirmed' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertSame('7', rtrim(rtrim((string) $this->inOrganization($this->source, fn () => $score->fresh()->points_earned), '0'), '.'));
        $this->assertSame(['7.º A' => 'MAT7', '8.º C' => 'MAT8'], $this->classSubjects($this->source));
    }

    // ------------------------------------------------------------------ a origem

    /**
     * Duas «Matemática» na conta de origem: MAT7 (turma 7.º A, perfil com Conhecimentos 60 / Raciocínio 40) e,
     * em uso ou não, MAT8 (turma 8.º C, perfil com Números 100).
     */
    private function bothInUse(bool $withEighth = true, string $eighthYear = '2026/2027', ?string $sequenceOn = null, bool $withProfile = true, ?array $eighthDomains = null, bool $seventhUsesEighthProfile = false): void
    {
        $this->inOrganization($this->source, function () use ($withEighth, $eighthYear, $sequenceOn, $withProfile, $eighthDomains, $seventhUsesEighthProfile): void {
            $years = [];
            $year = function (string $label) use (&$years): AcademicYear {
                return $years[$label] ??= AcademicYear::create([
                    'label' => $label, 'starts_on' => substr($label, 0, 4).'-09-14', 'ends_on' => substr($label, 5, 4).'-06-30', 'status' => 'active', 'country_code' => 'PT',
                ]);
            };
            $subjects = ['MAT7' => Subject::create(['name' => 'Matemática', 'code' => 'MAT7']), 'MAT8' => Subject::create(['name' => 'Matemática', 'code' => 'MAT8'])];
            $current = $year('2026/2027');
            $seventh = $this->classWithProfile($current, $subjects['MAT7'], '7.º A', $withProfile ? 'Matemática 7.º ano' : null, [['name' => 'Conhecimentos', 'weight' => 60], ['name' => 'Raciocínio', 'weight' => 40]], ['Aluno Fictício Um', 'Aluno Fictício Dois']);

            if ($withEighth) {
                $eighth = $this->classWithProfile($eighthYear === '2026/2027' ? $current : $year($eighthYear), $subjects['MAT8'], '8.º C', 'Matemática 8.º ano', $eighthDomains ?? [['name' => 'Números', 'weight' => 100]], ['Aluno Fictício Três']);

                if ($seventhUsesEighthProfile) {
                    $seventh->forceFill(['assessment_profile_version_id' => $eighth->assessment_profile_version_id])->save();
                }
            }

            if ($sequenceOn !== null) {
                (new LessonSequence)->forceFill([
                    'organization_id' => $this->source->id, 'user_id' => $this->teacher->id, 'subject_id' => $subjects[$sequenceOn]->id,
                    'academic_year_id' => $current->id, 'grade_level' => '8', 'name' => 'Sequência fictícia',
                ])->save();
            }
        });
    }

    /**
     * @param  list<array{name: string, weight: int}>  $domains
     * @param  list<string>  $students
     */
    private function classWithProfile(AcademicYear $year, Subject $subject, string $label, ?string $profileName, array $domains, array $students): SchoolClass
    {
        $version = null;

        if ($profileName !== null) {
            $profile = app(ProfileBuilder::class)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => $profileName], Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id, $domains);
            $version = app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $this->teacher);
        }

        $class = SchoolClass::create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => $label, 'status' => 'active', 'assessment_profile_version_id' => $version?->id]);
        $class->teachers()->attach($this->teacher, ['role' => 'owner']);

        foreach ($students as $index => $name) {
            app(StudentEnrollmentService::class)->enrollNew($class, ['name' => $name, 'class_number' => $index + 1, 'enrolled_on' => $year->starts_on->toDateString()]);
        }

        return $class;
    }

    // ------------------------------------------------------------------ ficheiros e pedidos

    /** @return array<string, mixed> */
    private function export(): array
    {
        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->source->id])->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->teacher->id)->latest('id')->firstOrFail();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path((string) $export->disk_path)));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        return $json;
    }

    /**
     * The file as an earlier version wrote it: only the subjects something uses, no `subject_ulid` in the rows,
     * and — for 61 — none of what 62 adds.
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    private function older(array $json, int $version): array
    {
        // Como as versões anteriores: só as disciplinas que uma turma, um perfil, um domínio ou uma sequência usam.
        $used = collect(['classes', 'assessment_profiles', 'domains', 'lesson_sequences'])
            ->flatMap(fn (string $collection): array => array_column($json[$collection] ?? [], 'subject_ulid'))->filter()->flip();
        $json['subjects'] = array_values(array_filter($json['subjects'], fn (array $row): bool => $used->has($row['ulid'])));

        foreach (['classes', 'assessment_profiles', 'domains'] as $collection) {
            foreach ($json[$collection] as $index => $row) {
                unset($json[$collection][$index]['subject_ulid']);
            }
        }

        if ($version === 61) {
            $json['schema_version'] = 61;

            foreach (self::V62_COLLECTIONS as $collection) {
                unset($json[$collection]);
            }
        }

        return $json;
    }

    /** @return array{User, Organization} */
    private function emptyAccount(): array
    {
        $owner = User::factory()->create(['name' => 'Professora Fictícia']);
        $organization = $owner->personalOrganization();
        $this->subscribeOrganizationTo($organization, 'pro');
        app(Entitlements::class)->flush();

        return [$owner, $organization];
    }

    /** @param  array<string, mixed>  $json */
    private function upload(array $json, User $actor, Organization $destination): DataImport
    {
        $path = tempnam(sys_get_temp_dir(), 'lapis-homonimas-').'.json';
        file_put_contents($path, (string) json_encode($json));
        $this->actingAs($actor)->withSession(['organization_id' => $destination->id])
            ->post('/data-imports', ['file' => new UploadedFile($path, 'backup.json', 'application/json', null, true)])->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function plan(DataImport $import, User $actor, Organization $destination): array
    {
        return $this->inOrganization($destination, fn (): array => app(BuildImportPlan::class)->build($import->fresh()->canonical_snapshot ?? [], $destination, $actor, []));
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  array<string, string>  $byClass  class label, «perfil:<nome>» or «domínio:<nome>» => subject code (or SubjectAmbiguity::SKIP)
     */
    private function choose(DataImport $import, User $actor, Organization $destination, array $group, array $byClass): void
    {
        $candidateByCode = collect($group['candidates'])->mapWithKeys(fn (array $candidate): array => [(string) $candidate['code'] => $candidate['key']]);
        $choices = [];

        foreach ($group['components'] as $set) {
            if ($set['automatic'] !== null) {
                continue;
            }

            // Uma turma pela designação; um perfil pelo nome («perfil:…») ou, por omissão, pela turma que o usa.
            $key = $set['classes'][0]['label'] ?? (isset($set['profiles'][0]) ? 'perfil:'.$set['profiles'][0]['name'] : 'domínio:'.($set['domains'][0] ?? ''));
            $wanted = $byClass[$key] ?? (isset($set['profiles'][0]['classes'][0]) ? ($byClass[$set['profiles'][0]['classes'][0]] ?? null) : null);

            if ($wanted !== null) {
                $choices[$group['key']][$set['key']] = $wanted === SubjectAmbiguity::SKIP ? $wanted : $candidateByCode[$wanted];
            }
        }

        $this->actingAs($actor)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/subject-choices", ['choices' => $choices])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function confirm(DataImport $import, User $actor, Organization $destination, string $fingerprint): void
    {
        $this->actingAs($actor)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/confirm", ['plan_fingerprint' => $fingerprint])->assertRedirect()->assertSessionHasNoErrors();
    }

    // ------------------------------------------------------------------ leituras

    /** @return array<string, string> class label => subject code */
    private function classSubjects(Organization $organization): array
    {
        return $this->inOrganization($organization, fn (): array => SchoolClass::query()->with('subject')->orderBy('label')->get()->mapWithKeys(fn (SchoolClass $class): array => [$class->label => (string) $class->subject?->code])->all());
    }

    /** @return array<string, string> */
    private function profileSubjects(Organization $organization): array
    {
        return $this->inOrganization($organization, fn (): array => DB::table('assessment_profiles')->join('subjects', 'subjects.id', '=', 'assessment_profiles.subject_id')
            ->where('assessment_profiles.organization_id', $organization->id)->orderBy('assessment_profiles.name')->pluck('subjects.code', 'assessment_profiles.name')->all());
    }

    /** @return array<string, string> */
    private function domainSubjects(Organization $organization): array
    {
        return $this->inOrganization($organization, fn (): array => Domain::query()->with('subject')->orderBy('name')->get()->mapWithKeys(fn (Domain $domain): array => [$domain->name => (string) $domain->subject?->code])->all());
    }

    private function rowsIn(Organization $organization, string $table): int
    {
        return DB::table($table)->where('organization_id', $organization->id)->count();
    }

    private function inOrganization(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }
}
