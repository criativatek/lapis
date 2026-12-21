<?php

namespace Tests\Feature\Export;

use App\Models\AcademicPeriod;
use App\Models\Classification;
use App\Models\Domain;
use App\Models\EvaluationSheetExport;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\ConfirmClassification;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InovarGridFixture;
use Tests\TestCase;

/**
 * Como a grelha do Inovar é lida COLUNA A COLUNA: o que se reconhece sozinho, o
 * que se pergunta ao professor, e o que nunca se escreve.
 *
 * O cabeçalho compara-se sem acentos, maiúsculas, espaços repetidos nem
 * pontuação — e só assim, sem aproximações. «Nível» e «Classificação» são a
 * coluna do nível, não um domínio desconhecido; uma coluna sem correspondência
 * única bloqueia até o professor a associar a um domínio do perfil ou a mandar
 * deixar como está.
 */
class InovarColumnRecognitionTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        OrganizationSubscription::withoutGlobalScope('organization')
            ->where('organization_id', $this->teacher->personalOrganization()->getKey())->delete();
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $this->teacher->personalOrganization()->getKey(),
            'plan_id' => Plan::where('key', 'pro')->firstOrFail()->getKey(),
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);
        app(Entitlements::class)->flush();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
    }

    // ------------------------------------------------------------ andaimes

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    private function schoolClass(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    private function period(): AcademicPeriod
    {
        return $this->asTenant(fn (): AcademicPeriod => $this->schoolClass()
            ->academicYear->periods()->where('sequence', 1)->firstOrFail());
    }

    /** @return list<string> os nomes dos domínios do perfil, por ordem alfabética */
    private function profileDomainNames(): array
    {
        return $this->asTenant(function (): array {
            $version = $this->schoolClass()->profileVersion;

            return Domain::whereIn('id', $version->domains()->pluck('domain_id'))->orderBy('name')->pluck('name')->all();
        });
    }

    /** @return array<string, string> aluno → N.º de processo */
    private function giveProcessNumbers(): array
    {
        return $this->asTenant(function (): array {
            $assigned = [];
            $next = 1234;

            foreach ($this->schoolClass()->enrollments()->with('student.identity')->orderBy('class_number')->get() as $enrollment) {
                $number = str_pad((string) $next++, 6, '0', STR_PAD_LEFT);
                $enrollment->student->identity->update(['school_number' => $number]);
                $assigned[$enrollment->student->identity->display_name] = $number;
            }

            return $assigned;
        });
    }

    /**
     * Uma grelha da turma com os cabeçalhos pedidos.
     *
     * @param  array<string, string>  $headers  coluna → cabeçalho
     * @param  array<string, mixed>  $options
     */
    private function gridWith(array $headers, array $options = []): string
    {
        return (new InovarGridFixture)->build([
            'domains' => $headers,
            'students' => array_flip($this->giveProcessNumbers()),
            ...$options,
        ]);
    }

    private function base(): string
    {
        return "/classes/{$this->schoolClass()->ulid}/pauta-avaliacao/inovar/{$this->period()->ulid}";
    }

    private function upload(string $path): TestResponse
    {
        return $this->actingAs($this->teacher)->post($this->base(), [
            'template' => UploadedFile::fake()->createWithContent('grelha.xls', (string) file_get_contents($path)),
        ]);
    }

    /** @return array<string, mixed> */
    private function preparation(TestResponse $response): array
    {
        $response->assertOk();

        /** @var array<string, mixed> $page */
        $page = $response->viewData('page');

        return $page['props']['preparation'];
    }

    private function token(TestResponse $response): string
    {
        /** @var array<string, mixed> $page */
        $page = $response->viewData('page');

        return (string) $page['props']['token'];
    }

    /** @param  array<string, string|int>  $mappings */
    private function resolve(string $token, array $mappings): TestResponse
    {
        return $this->actingAs($this->teacher)->post("{$this->base()}/{$token}/correspondencias", [
            'column_mappings' => $mappings,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function confirm(string $token, array $payload = []): TestResponse
    {
        return $this->actingAs($this->teacher)->post("{$this->base()}/{$token}", [
            'include_level' => false,
            ...$payload,
        ]);
    }

    private function exportCount(): int
    {
        return $this->asTenant(fn (): int => EvaluationSheetExport::query()->count());
    }

    private function storedSheet(): Worksheet
    {
        $export = $this->asTenant(fn (): EvaluationSheetExport => EvaluationSheetExport::query()->latest('id')->firstOrFail());
        $path = tempnam(sys_get_temp_dir(), 'inovar_cols_').'.xls';
        file_put_contents($path, (string) Storage::disk($export->file_disk)->get((string) $export->file_path));

        $sheet = @IOFactory::load($path)->getActiveSheet();
        @unlink($path);

        return $sheet;
    }

    /** @param  array<string, mixed>  $preparation */
    private function profileDomainId(array $preparation, string $name): int
    {
        foreach ($preparation['profile_domains'] as $domain) {
            if ($domain['name'] === $name) {
                return (int) $domain['id'];
            }
        }

        $this->fail("O domínio {$name} não está no perfil.");
    }

    /** @param  array<string, mixed>  $preparation */
    private function column(array $preparation, string $letter): array
    {
        foreach ($preparation['domains'] as $domain) {
            if ($domain['inovar_column'] === $letter) {
                return $domain;
            }
        }

        $this->fail("A coluna {$letter} não foi lida como domínio.");
    }

    // ------------------------------------- 1. o cabeçalho, sem aproximações

    #[Test]
    public function headers_match_domains_regardless_of_accents_case_spacing_and_punctuation(): void
    {
        $names = $this->profileDomainNames();

        $this->asTenant(fn () => Domain::where('name', $names[0])->update(['name' => 'Compreensão Oral']));

        foreach (['Compreensão Oral', 'COMPREENSAO ORAL', 'Compreensão-oral', '  compreensao   oral. '] as $header) {
            $preparation = $this->preparation($this->upload($this->gridWith([
                'D' => $header,
                'E' => $names[1],
                'F' => $names[2],
            ])));

            $this->assertSame([], $preparation['summary']['blocking_errors'], "«{$header}» devia reconhecer-se");
            $this->assertSame(3, $preparation['summary']['mapped_domains']);
            $this->assertSame('Compreensão Oral', $this->column($preparation, 'D')['lapis_domain']);
        }
    }

    #[Test]
    public function an_approximate_name_is_never_recognised(): void
    {
        $names = $this->profileDomainNames();

        // «Escrit» é um prefixo, «Leitur» falta uma letra: nenhum corresponde.
        $preparation = $this->preparation($this->upload($this->gridWith([
            'D' => substr($names[0], 0, -1),
            'E' => $names[1],
            'F' => $names[2],
        ])));

        $this->assertTrue($this->column($preparation, 'D')['needs_mapping']);
        $this->assertNull($this->column($preparation, 'D')['lapis_domain']);
        $this->assertNotSame([], $preparation['summary']['blocking_errors']);
    }

    // ------------------------------------- 2. a coluna do nível

    #[Test]
    #[DataProvider('levelHeaders')]
    public function a_level_header_is_a_level_candidate_and_never_an_unknown_domain(string $header): void
    {
        $names = $this->profileDomainNames();

        $path = $this->gridWith(
            ['D' => $names[0], 'E' => $names[1], 'F' => $names[2]],
            ['level_column' => 'I', 'level_header' => $header],
        );

        $preparation = $this->preparation($this->upload($path));

        $this->assertSame([], $preparation['summary']['blocking_errors']);
        $this->assertCount(3, $preparation['domains']);
        $this->assertSame('I', $preparation['level']['candidates'][0]['column']);
        $this->assertSame($header, $preparation['level']['candidates'][0]['header']);
        $this->assertSame('I', $preparation['level']['suggested_column']);
    }

    /** @return array<string, array{string}> */
    public static function levelHeaders(): array
    {
        return [
            'Nível' => ['Nível'],
            'NIVEL' => ['NIVEL'],
            'Classificação final' => ['Classificação final'],
            'classificacao' => ['classificacao'],
        ];
    }

    #[Test]
    public function a_suggested_level_column_is_written_only_after_the_teacher_confirms_it(): void
    {
        $names = $this->profileDomainNames();
        $path = $this->gridWith(
            ['D' => $names[0], 'E' => $names[1], 'F' => $names[2]],
            ['level_column' => 'I', 'level_header' => 'Nível', 'level_values' => ['3']],
        );

        $this->decideLevels('5');

        // Sem incluir o nível: a coluna sugerida fica como veio.
        $token = $this->token($upload = $this->upload($path));
        $this->preparation($upload);
        $this->confirm($token)->assertRedirect();
        $untouched = $this->storedSheet();
        $this->assertSame('3', (string) $untouched->getCell('I4')->getValue());

        // Incluir sem escolher a coluna: recusado, a sugestão não conta como escolha.
        $token = $this->token($this->upload($path));
        $this->confirm($token, ['include_level' => true])->assertSessionHasErrors('level_column');

        // Escolhida pelo professor: escreve-se.
        $token = $this->token($this->upload($path));
        $this->confirm($token, ['include_level' => true, 'level_column' => 'I'])->assertRedirect();
        $this->assertSame('5', (string) $this->storedSheet()->getCell('I4')->getValue());
    }

    private function decideLevels(string $levelCode): void
    {
        $class = $this->schoolClass();
        $period = $this->period();

        $this->asTenant(function () use ($class, $period, $levelCode): void {
            app(ProposeClassifications::class)->forPeriod($class, $period);
            $level = $class->profileVersion->scale->levels()->where('code', $levelCode)->firstOrFail();

            foreach (Classification::query()->where('academic_period_id', $period->id)->get() as $classification) {
                app(ConfirmClassification::class)->confirm($classification, $this->teacher, $level->id);
            }
        });
    }

    // ------------------------------------- 3. associação manual

    #[Test]
    public function an_unrecognised_column_blocks_until_it_is_mapped_or_ignored(): void
    {
        $names = $this->profileDomainNames();
        $path = $this->gridWith(['D' => $names[0], 'E' => $names[1], 'F' => 'Cidadania e Desenvolvimento']);

        $upload = $this->upload($path);
        $preparation = $this->preparation($upload);

        $this->assertTrue($this->column($preparation, 'F')['needs_mapping']);
        $this->assertSame(1, $preparation['summary']['unmapped_domains']);
        $this->assertStringContainsString('Associe-a a um domínio', implode(' ', $preparation['summary']['blocking_errors']));

        // O ecrã não deixa avançar, e o servidor também não.
        $this->confirm($this->token($upload))->assertSessionHasErrors('template');
        $this->assertSame(0, $this->exportCount());

        // Sem escolha válida continua bloqueado; ignorar ou associar desbloqueia.
        $ignored = $this->preparation($this->resolve($this->token($upload), ['F' => 'ignore']));
        $this->assertSame([], $ignored['summary']['blocking_errors']);
        $this->assertTrue($this->column($ignored, 'F')['ignored']);
        $this->assertSame(0, $ignored['summary']['unmapped_domains']);

        $mapped = $this->preparation($this->resolve($this->token($upload), ['F' => $this->profileDomainId($preparation, $names[2])]));
        $this->assertSame([], $mapped['summary']['blocking_errors']);
        $this->assertSame($names[2], $this->column($mapped, 'F')['lapis_domain']);
    }

    #[Test]
    public function a_column_mapped_by_the_teacher_receives_that_domains_codes(): void
    {
        $names = $this->profileDomainNames();
        $path = $this->gridWith(['D' => $names[0], 'E' => $names[1], 'F' => 'Cidadania e Desenvolvimento']);

        $upload = $this->upload($path);
        $token = $this->token($upload);
        $domainId = $this->profileDomainId($this->preparation($upload), $names[2]);

        $preparation = $this->preparation($this->resolve($token, ['F' => $domainId]));

        $expected = [];

        foreach ($preparation['students'] as $student) {
            foreach ($student['domains'] as $cell) {
                if ($cell['column'] === 'F' && $cell['writable']) {
                    $this->assertSame($names[2], $cell['domain']);
                    $expected[$student['row']] = $cell['code'];
                }
            }
        }

        $this->assertNotSame([], $expected, 'Sem células prontas este teste não provava nada.');

        $this->confirm($token, ['column_mappings' => ['F' => $domainId]])->assertRedirect();

        $sheet = $this->storedSheet();

        foreach ($expected as $row => $code) {
            $this->assertSame($code, $sheet->getCell('F'.$row)->getValue());
        }
    }

    #[Test]
    public function an_ignored_column_is_left_exactly_as_the_file_had_it(): void
    {
        $names = $this->profileDomainNames();
        $path = $this->gridWith(['D' => $names[0], 'E' => $names[1], 'F' => 'Cidadania e Desenvolvimento']);
        $original = @IOFactory::load($path)->getActiveSheet();

        $token = $this->token($this->upload($path));
        $this->confirm($token, ['column_mappings' => ['F' => 'ignore']])->assertRedirect();

        $sheet = $this->storedSheet();

        $this->assertSame('Cidadania e Desenvolvimento', $sheet->getCell('F3')->getValue());

        for ($row = 4; $row <= 9; $row++) {
            $this->assertSame($original->getCell('F'.$row)->getValue(), $sheet->getCell('F'.$row)->getValue());
        }

        // As outras colunas escreveram-se na mesma.
        $written = 0;

        for ($row = 4; $row <= 9; $row++) {
            $written += ($sheet->getCell('D'.$row)->getValue() !== null ? 1 : 0) + ($sheet->getCell('E'.$row)->getValue() !== null ? 1 : 0);
        }

        $this->assertGreaterThan(0, $written);
    }

    #[Test]
    public function a_mapping_the_server_cannot_vouch_for_is_refused(): void
    {
        $names = $this->profileDomainNames();
        $path = $this->gridWith([
            'D' => $names[0],
            'E' => 'Coluna Desconhecida',
            'F' => 'Outra Desconhecida',
        ]);

        $upload = $this->upload($path);
        $token = $this->token($upload);
        $preparation = $this->preparation($upload);
        $free = $this->profileDomainId($preparation, $names[1]);

        $outside = $this->asTenant(fn (): int => (int) (Domain::query()
            ->whereNotIn('id', array_column($preparation['profile_domains'], 'id'))->value('id') ?? 999999));

        // Um domínio fora do perfil desta turma.
        $bad = $this->preparation($this->resolve($token, ['E' => $outside, 'F' => 'ignore']));
        $this->assertNotSame([], $bad['summary']['blocking_errors']);
        $this->assertTrue($this->column($bad, 'E')['needs_mapping']);
        $this->confirm($token, ['column_mappings' => ['E' => $outside, 'F' => 'ignore']])->assertSessionHasErrors('template');

        // O mesmo domínio em duas colunas: nenhuma das duas vale.
        $twice = $this->preparation($this->resolve($token, ['E' => $free, 'F' => $free]));
        $this->assertTrue($this->column($twice, 'E')['needs_mapping']);
        $this->assertTrue($this->column($twice, 'F')['needs_mapping']);
        $this->confirm($token, ['column_mappings' => ['E' => $free, 'F' => $free]])->assertSessionHasErrors('template');

        // Um domínio que outra coluna já reconheceu pelo nome.
        $taken = $this->profileDomainId($preparation, $names[0]);
        $clash = $this->preparation($this->resolve($token, ['E' => $taken, 'F' => 'ignore']));
        $this->assertTrue($this->column($clash, 'E')['needs_mapping']);

        // E uma coluna já reconhecida não é reatribuída pelo navegador.
        $reassigned = $this->preparation($this->resolve($token, ['D' => $free, 'E' => 'ignore', 'F' => 'ignore']));
        $this->assertSame($names[0], $this->column($reassigned, 'D')['lapis_domain']);

        $this->assertSame(0, $this->exportCount());
    }
}
