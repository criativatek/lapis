<?php

namespace Tests\Feature\Accompaniment;

use App\Casts\ProtectedSessionSummary;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\DiaryTag;
use App\Models\Organization;
use App\Models\Report;
use App\Models\Student;
use App\Models\TimetableActivity;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsDiaryTagFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsSynthesisFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * AS ETIQUETAS PESSOAIS SÃO PRIVADAS SEM APAGAR O CONTEÚDO PEDAGÓGICO (§10.16). O sumário
 * que a professora escreveu ou gerou com uma etiqueta pessoal é texto dela: fica como está
 * na sessão quando a etiqueta muda de nome, é arquivada ou sai da sessão; viaja inteiro na
 * cópia de segurança e volta inteiro no restauro — também quando a etiqueta não se restaura;
 * a síntese lê da sessão o que sempre leu (observação, próximos passos) e conta a etiqueta
 * sem a nomear. O nome de uma etiqueta pessoal só o vê a dona. SÓ DADOS FICTÍCIOS.
 */
class PersonalTagsKeepPedagogicalContentTest extends TestCase
{
    use BuildsDiaryTagFixtures;
    use BuildsSynthesisFixtures;
    use RefreshDatabase;

    private const string LABEL = 'ETIQUETA-PESSOAL-PRIVADA';

    private const string SUMMARY = "FRASE-DA-ETIQUETA-PESSOAL.\nAtividades e estratégias: ETIQUETA-PESSOAL-PRIVADA.";

    private User $owner;

    private Organization $personal;

    private Student $student;

    private TimetableActivity $support;

    private DiaryTag $mine;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->freezeToday();

        [$this->owner, $this->personal] = $this->personalAccount();
        $this->student = $this->unenrolled($this->personal, 'M. N.');
        $this->accompany($this->personal, $this->student, $this->owner, $this->owner);

        $this->mine = $this->personalTag($this->personal, $this->owner, self::LABEL, ['default_sentence' => 'FRASE-DA-ETIQUETA-PESSOAL.']);

        $this->support = $this->support($this->owner, $this->personal);
        $this->join($this->personal, $this->support, $this->student);
        $this->saveSession($this->owner, $this->personal, $this->support, '2026-10-13', 'done', [
            'summary' => self::SUMMARY,
            'next_steps' => 'PASSOS-SEGUINTES-DA-PROFESSORA',
            'tags' => [$this->mine->ulid, $this->systemTag('reading_reeducation')->ulid],
            'participants' => [[
                'student' => $this->student->ulid,
                'observation' => 'OBSERVACAO-DA-PROFESSORA',
                'appraisal' => 'with_difficulty',
            ]],
        ])->assertSessionHasNoErrors();
    }

    private function theSession(?Organization $organization = null): TimetableActivitySession
    {
        return $this->inTenant($organization ?? $this->personal, fn (): TimetableActivitySession => TimetableActivitySession::query()->with('tags')->sole());
    }

    // ------------------------------------------------------------------- na sessão

    #[Test]
    public function the_summary_stays_as_written_when_the_tag_is_renamed_archived_or_taken_off_the_session(): void
    {
        $session = $this->theSession();
        $this->assertSame(self::SUMMARY, $session->summary);
        $this->assertStringStartsWith(ProtectedSessionSummary::PREFIX, (string) DB::table('timetable_activity_sessions')->where('id', $session->id)->value('summary'));

        $this->actAs($this->owner, $this->personal)->put("/acompanhamento/etiquetas/{$this->mine->ulid}", [
            'label' => 'NOME-NOVO-DA-ETIQUETA', 'area' => null, 'default_sentence' => 'OUTRA-FRASE.',
        ])->assertSessionHasNoErrors();
        $this->assertSame(self::SUMMARY, $this->theSession()->summary);

        $this->actAs($this->owner, $this->personal)->post("/acompanhamento/etiquetas/{$this->mine->ulid}/arquivar")->assertSessionHasNoErrors();
        $this->assertSame(self::SUMMARY, $this->theSession()->summary);
        $this->assertCount(2, $this->theSession()->tags, 'Arquivada, continua na sessão que a usou.');

        // Guardada outra vez sem as etiquetas: saem as ligações, o texto fica.
        $this->actAs($this->owner, $this->personal)->put("/acompanhamento/diario/sessoes/{$session->ulid}", [
            'action' => 'save',
            'tags' => [],
        ])->assertSessionHasNoErrors();

        $session = $this->theSession();
        $this->assertCount(0, $session->tags);
        $this->assertSame(self::SUMMARY, $session->summary);
        $this->assertSame('PASSOS-SEGUINTES-DA-PROFESSORA', $session->next_steps);
    }

    // ---------------------------------------------------------- cópia e restauro

    #[Test]
    public function the_backup_carries_the_summary_whole_and_the_restore_brings_it_back_even_without_the_tag(): void
    {
        $file = $this->backupUpload();
        $row = $this->backupJson($file)['timetable_activity_occurrences'][0];
        $this->assertSame(self::SUMMARY, $row['summary']);
        $this->assertSame('PASSOS-SEGUINTES-DA-PROFESSORA', $row['next_steps']);
        $this->assertSame([$this->mine->ulid], $row['tag_ulids']);

        // A mesma pessoa noutra conta pessoal: etiqueta e texto de volta.
        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');
        $this->restore($destination, $actor, $this->signedBy($file, $actor));
        $restored = $this->theSession($destination);
        $this->assertSame(self::SUMMARY, $restored->summary);
        $this->assertSame([self::LABEL, 'Reeducação da leitura'], $restored->tags->pluck('label')->sort()->values()->all());

        // A etiqueta pessoal recusada (assinada por outra conta): a sessão volta com o texto
        // inteiro, só sem a ligação à etiqueta.
        [$other, $elsewhere] = $this->freshPersonal('outra-conta@example.test');
        $this->restore($elsewhere, $other, $this->signedBy($file, $other, function (array $json): array {
            $json['diary_tags'][0]['author_email'] = 'quem-nao-e@example.test';

            return $json;
        }));
        $restored = $this->theSession($elsewhere);
        $this->assertSame(self::SUMMARY, $restored->summary);
        $this->assertSame('PASSOS-SEGUINTES-DA-PROFESSORA', $restored->next_steps);
        $this->assertSame(['Reeducação da leitura'], $restored->tags->pluck('label')->all());
        $this->assertSame('OBSERVACAO-DA-PROFESSORA', $this->inTenant($elsewhere, fn () => TimetableActivitySessionParticipant::query()->sole()->observation));
    }

    // ------------------------------------------------------------------- na síntese

    #[Test]
    public function the_synthesis_reads_the_session_content_intact_and_only_counts_the_personal_tag(): void
    {
        $report = $this->synthesisBy($this->owner, $this->personal, $this->student);
        $all = $this->everything($report);

        $this->assertStringContainsString('OBSERVACAO-DA-PROFESSORA', $all);
        $this->assertStringContainsString('PASSOS-SEGUINTES-DA-PROFESSORA', $all);
        $this->assertStringContainsString('1 registo com etiquetas pessoais', $all);
        $this->assertStringContainsString('Reeducação da leitura', $all);
        $this->assertStringNotContainsString(self::LABEL, $all);

        // A etiqueta mudou de nome e foi arquivada: a síntese regenerada lê o mesmo.
        $this->actAs($this->owner, $this->personal)->put("/acompanhamento/etiquetas/{$this->mine->ulid}", ['label' => 'NOME-NOVO-DA-ETIQUETA'])->assertSessionHasNoErrors();
        $this->actAs($this->owner, $this->personal)->post("/acompanhamento/etiquetas/{$this->mine->ulid}/arquivar")->assertSessionHasNoErrors();

        $again = $this->everything($this->synthesisBy($this->owner, $this->personal, $this->student));
        $this->assertStringContainsString('OBSERVACAO-DA-PROFESSORA', $again);
        $this->assertStringContainsString('PASSOS-SEGUINTES-DA-PROFESSORA', $again);
        $this->assertStringContainsString('1 registo com etiquetas pessoais', $again);
        $this->assertStringNotContainsString('NOME-NOVO-DA-ETIQUETA', $again);
        $this->assertSame(self::SUMMARY, $this->theSession()->summary);
    }

    #[Test]
    public function in_an_institution_the_name_of_a_personal_tag_only_reaches_its_owner(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $author = $this->plainUser('Autora Fictícia');
        $colleague = $this->plainUser('Colega Fictícia');
        $school = $this->institution($head, [$author, $colleague]);
        $student = $this->unenrolled($school, 'P. Q.');
        $this->accompany($school, $student, $author, $head);
        $this->accompany($school, $student, $colleague, $head, ['responsibility' => 'tutoring']);

        $tag = $this->personalTag($school, $author, 'ETIQUETA-DA-AUTORA');
        $support = $this->support($author, $school);
        $this->join($school, $support, $student);
        $this->saveSession($author, $school, $support, '2026-10-13', 'done', [
            'summary' => 'Atividades e estratégias: ETIQUETA-DA-AUTORA.',
            'next_steps' => 'PASSOS-PARTILHADOS-DA-AUTORA',
            'share_next_steps' => true,
            'tags' => [$tag->ulid],
            'participants' => [['student' => $student->ulid, 'observation' => 'OBSERVACAO-DA-AUTORA']],
        ])->assertSessionHasNoErrors();

        // A dona vê-a na biblioteca; a colega nunca.
        $this->assertStringContainsString('ETIQUETA-DA-AUTORA', $this->propsJson($this->actAs($author, $school)->get('/acompanhamento/etiquetas')->assertOk()));
        $this->assertStringNotContainsString('ETIQUETA-DA-AUTORA', $this->propsJson($this->actAs($colleague, $school)->get('/acompanhamento/etiquetas')->assertOk()));

        // A síntese da colega lê a observação e os passos partilhados, sem a etiqueta (nem
        // contada: as etiquetas de uma sessão de outra autora são dela).
        $hers = $this->everything($this->synthesisBy($colleague, $school, $student));
        $this->assertStringContainsString('OBSERVACAO-DA-AUTORA', $hers);
        $this->assertStringContainsString('PASSOS-PARTILHADOS-DA-AUTORA', $hers);
        $this->assertStringNotContainsString('ETIQUETA-DA-AUTORA', $hers);
        $this->assertStringNotContainsString('etiquetas pessoais', $hers);

        // E o sumário da autora continua o que ela escreveu.
        $this->assertSame('Atividades e estratégias: ETIQUETA-DA-AUTORA.', $this->sessionOf($school, $support, '2026-10-13')?->summary);
    }

    // ------------------------------------------------------------------ auxiliares

    private function everything(Report $report): string
    {
        return (string) json_encode($report->sections->map(fn ($section) => [$section->body, $section->data])->all(), JSON_UNESCAPED_UNICODE);
    }

    private function backupUpload(): UploadedFile
    {
        $this->actAs($this->owner, $this->personal)->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->owner->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /** @return array<string, mixed> */
    private function backupJson(UploadedFile $file): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        return $json;
    }

    private function signedBy(UploadedFile $file, User $actor, ?callable $also = null): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-tags-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);

        foreach (['timetable_activities', 'timetable_activity_occurrences', 'student_goals', 'diary_tags'] as $collection) {
            foreach ($json[$collection] as &$row) {
                $row['author_email'] = $actor->email;
            }
            unset($row);
        }
        foreach ($json['accompaniments'] as &$row) {
            $row['professional_email'] = $actor->email;
        }
        unset($row);

        $zip->addFromString('backup-lapis.json', (string) json_encode($also === null ? $json : $also($json)));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    private function restore(Organization $organization, User $actor, UploadedFile $file): void
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actAs($actor, $organization)->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->latest('id')->firstOrFail();
        $this->actAs($actor, $organization)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
    }

    /** @return array{User, Organization} */
    private function freshPersonal(string $email): array
    {
        $actor = User::factory()->create(['email' => $email]);
        $this->grantAccompaniment($actor->personalOrganization());

        return [$actor, $actor->personalOrganization()];
    }
}
