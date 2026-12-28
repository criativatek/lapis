<?php

namespace Tests\Feature\Ai;

use App\Models\DisciplinarySeverity;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Intervention;
use App\Models\InterventionReview;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Services\Assessment\Progress\BuildStudentProgress;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\LiftsAiUseCaseLock;
use Tests\TestCase;

/**
 * Cenários fictícios de intervenções autorizadas e reservadas, e o PEDIDO FINAL
 * que o fornecedor fictício recebe nos dois percursos que falam de medidas
 * (síntese de acompanhamento e sugestão de estratégias).
 *
 * Só dados fictícios. O pedido é capturado pelo `FakeAiTextProvider`: instrução
 * e contexto completos, tal como seguiriam para um fornecedor real. Não é uma
 * estrutura intermédia.
 *
 * Classe abstrata: não corre por si; os testes concretos herdam dela.
 */
abstract class ReservedMeasuresScenarios extends TestCase
{
    use LiftsAiUseCaseLock;
    use RefreshDatabase;

    /** Identificadores e nomes fictícios que nunca podem chegar ao fornecedor. */
    protected const PROCESS_NUMBER = '20260012345';

    protected User $teacher;

    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->liftAiUseCaseLock();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->organization = $this->teacher->personalOrganization();

        $this->travelTo(Carbon::parse('2027-06-30 12:00:00'));

        $this->seed(EntitlementsSeeder::class);

        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->organization->getKey()],
            [
                'plan_id' => Plan::where('key', 'institutional')->firstOrFail()->getKey(),
                'status' => SubscriptionStatus::Active,
                'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
                'ends_at' => null,
            ],
        );
        app(Entitlements::class)->flush();

        // Vários pedidos seguidos no mesmo teste: só o limite por minuto, que
        // não é o que aqui se exerce.
        config([
            'lapis.ai.driver' => 'fake',
            'lapis.ai.model' => 'modelo-de-teste',
            'lapis.ai.per_minute' => 1000,
            'lapis.ai.organization_per_minute' => 1000,
        ]);

        $this->asTenant(function (): void {
            $identity = $this->enrollment(1)->student->identity;
            $identity->update(['display_name' => 'Ana Sá', 'school_number' => self::PROCESS_NUMBER]);
        });
    }

    /**
     * Uma intervenção, descrita só pelo que o cenário precisa de variar.
     *
     * @param  array<string, mixed>  $parts
     * @return array<string, mixed>
     */
    protected function spec(string $type, string $started, array $parts = []): array
    {
        return $parts + ['type' => $type, 'started' => $started, 'domain' => true, 'review_on' => null, 'effectiveness' => null, 'title' => null, 'target' => 'student'];
    }

    /**
     * As intervenções AUTORIZADAS de cada grupo de cenários: o conteúdo
     * pedagógico que tem de produzir sempre o mesmo pedido.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    protected function authorisedGroups(): array
    {
        $a1 = $this->spec('individual_support', '2027-05-12', ['review_on' => '2027-06-10', 'title' => 'Apoio de leitura']);
        $a2 = $this->spec('study_organization_support', '2027-04-20', ['effectiveness' => 'partially_effective', 'title' => 'Plano de estudo']);
        $a3 = $this->spec('small_group_support', '2027-03-15', ['effectiveness' => 'effective', 'title' => 'Pequeno grupo']);

        return [
            'sem-eficaz' => [$a1, $a2],
            'com-eficaz' => [$a1, $a2, $a3],
            'nenhuma' => [],
        ];
    }

    /**
     * As intervenções RESERVADAS que cada cenário acrescenta ao seu grupo.
     * Datas escolhidas para as pôr à frente, no meio e no fim da lista (a
     * lista segue «início mais recente primeiro»).
     *
     * @return array<string, array{group: string, reserved: list<array<string, mixed>>, records?: list<EvidenceKind>}>
     */
    protected function scenarios(): array
    {
        $secret = 'Apoio psicopedagógico — Rui Luz Costa, processo '.self::PROCESS_NUMBER;

        return [
            'A. nenhuma reservada' => ['group' => 'sem-eficaz', 'reserved' => []],
            'A2. nenhuma reservada (com uma autorizada favorável)' => ['group' => 'com-eficaz', 'reserved' => []],
            'B. uma reservada' => ['group' => 'sem-eficaz', 'reserved' => [
                $this->spec('psychopedagogical_support', '2027-05-20'),
            ]],
            'C. várias reservadas' => ['group' => 'sem-eficaz', 'reserved' => [
                $this->spec('psychopedagogical_support', '2027-05-20'),
                $this->spec('extra_time', '2027-05-02', ['domain' => false]),
                $this->spec('significant_curricular_adaptation', '2027-04-02'),
                $this->spec('attention_regulation', '2027-03-02'),
            ]],
            'D. reservadas com revisão pendente' => ['group' => 'sem-eficaz', 'reserved' => [
                $this->spec('psychopedagogical_support', '2027-05-20', ['review_on' => '2027-06-01']),
                $this->spec('class_integration', '2027-05-03', ['review_on' => '2027-06-15', 'domain' => false]),
            ]],
            'E. reservadas com eficácia favorável' => ['group' => 'sem-eficaz', 'reserved' => [
                $this->spec('psychopedagogical_support', '2027-05-20', ['effectiveness' => 'effective']),
                $this->spec('extra_time', '2027-02-01', ['effectiveness' => 'effective']),
            ]],
            'E2. reservadas favoráveis ao lado de uma autorizada favorável' => ['group' => 'com-eficaz', 'reserved' => [
                $this->spec('psychopedagogical_support', '2027-05-25', ['effectiveness' => 'effective']),
                $this->spec('extra_time', '2027-01-10', ['effectiveness' => 'effective']),
            ]],
            'F. reservadas com títulos livres sensíveis' => ['group' => 'sem-eficaz', 'reserved' => [
                $this->spec('psychopedagogical_support', '2027-05-20', ['title' => $secret, 'effectiveness' => 'effective']),
                $this->spec('other', '2027-05-01', ['title' => 'Plano da Ana Sá com dislexia e perturbação da linguagem']),
                $this->spec('extra_time', '2027-04-01', ['title' => 'Tempo suplementar — Zé Maria Pinto']),
            ]],
            'G. reservadas em posições diferentes' => ['group' => 'sem-eficaz', 'reserved' => [
                $this->spec('psychopedagogical_support', '2027-06-20'),
                $this->spec('extra_time', '2027-05-01'),
                $this->spec('attention_regulation', '2027-01-05'),
            ]],
            'H. reservadas acima do limite de linhas' => ['group' => 'sem-eficaz', 'reserved' => array_map(
                fn (int $day): array => $this->spec('psychopedagogical_support', '2027-06-'.str_pad((string) (10 + $day), 2, '0', STR_PAD_LEFT), ['effectiveness' => 'effective', 'review_on' => '2027-06-02']),
                range(0, 11),
            )],
            'K. uma reservada de turma' => ['group' => 'sem-eficaz', 'reserved' => [
                $this->spec('extra_time', '2027-05-21', ['target' => 'class']),
            ]],
            'L. reservadas individuais e de turma, pendentes e favoráveis' => ['group' => 'sem-eficaz', 'reserved' => [
                $this->spec('significant_curricular_adaptation', '2027-06-05', ['target' => 'class', 'review_on' => '2027-06-02', 'effectiveness' => 'effective']),
                $this->spec('psychopedagogical_support', '2027-05-20', ['review_on' => '2027-06-01', 'effectiveness' => 'effective']),
                $this->spec('attention_regulation', '2027-02-02', ['target' => 'class', 'title' => 'Turma de Rui Luz Costa']),
            ]],
            'M. conduta (ocorrências e mérito), apoio e contacto' => ['group' => 'sem-eficaz', 'reserved' => [], 'records' => [
                EvidenceKind::Incident, EvidenceKind::Incident, EvidenceKind::PositiveBehaviour, EvidenceKind::Support, EvidenceKind::Contact,
            ]],
            'I. nenhuma autorizada, só reservadas' => ['group' => 'nenhuma', 'reserved' => [
                $this->spec('psychopedagogical_support', '2027-05-20', ['review_on' => '2027-06-01', 'effectiveness' => 'effective']),
                $this->spec('extra_time', '2027-05-02'),
            ]],
            'J. nenhuma de qualquer tipo' => ['group' => 'nenhuma', 'reserved' => []],
        ];
    }

    /**
     * Cria as intervenções do aluno 1 (apagando as anteriores) e devolve o
     * pedido final de cada percurso.
     *
     * @param  list<array<string, mixed>>  $specs
     * @param  list<EvidenceKind>  $records  registos do aluno (a descrição é sempre fictícia)
     * @return array{followup: string, strategy: string}
     */
    protected function requestsFor(array $specs, array $records = [], ?int $recordsInDomainRow = null): array
    {
        $this->asTenant(function () use ($specs, $records, $recordsInDomainRow): void {
            InterventionReview::withoutGlobalScopes()->delete();
            Intervention::withoutGlobalScopes()->withTrashed()->forceDelete();
            EvidenceRecord::withoutGlobalScopes()->withTrashed()->forceDelete();

            foreach ($records as $kind) {
                EvidenceRecord::create([
                    'class_id' => $this->schoolClass()->getKey(),
                    'enrollment_id' => $this->enrollment(1)->getKey(),
                    'kind' => $kind,
                    'domain_id' => $recordsInDomainRow === null ? null : $this->domainId($recordsInDomainRow),
                    'disciplinary_severity' => $kind === EvidenceKind::Incident ? DisciplinarySeverity::Grade4 : null,
                    'occurred_at' => '2027-06-10',
                    'description' => 'Descrição fictícia do registo.',
                    'created_by' => $this->teacher->getKey(),
                ]);
            }

            $class = $this->schoolClass();
            $enrollment = $this->enrollment(1);
            $domain = $this->domainId();

            foreach ($specs as $spec) {
                $intervention = Intervention::create([
                    'class_id' => $class->getKey(),
                    // Uma medida de turma chega a todos os alunos: sem aluno próprio.
                    'enrollment_id' => $spec['target'] === 'class' ? null : $enrollment->getKey(),
                    'target_type' => $spec['target'],
                    'intervention_type' => $spec['type'],
                    'purpose' => 'recovery',
                    'domain_relation' => $spec['domain'] ? 'specific' : 'none',
                    'domain_id' => $spec['domain'] ? $domain : null,
                    'status' => 'in_progress',
                    'started_on' => $spec['started'],
                    'review_on' => $spec['review_on'],
                    'title' => $spec['title'] ?? 'Intervenção '.$spec['started'],
                    'strategy_label' => $spec['title'],
                    'objective' => 'OBJETIVO-SECRETO',
                    'created_by' => $this->teacher->getKey(),
                ]);

                if ($spec['effectiveness'] !== null) {
                    InterventionReview::create([
                        'intervention_id' => $intervention->getKey(),
                        'reviewed_on' => '2027-06-01',
                        'effectiveness' => $spec['effectiveness'],
                        'reviewed_by' => $this->teacher->getKey(),
                    ]);
                }
            }
        });

        $class = $this->schoolClass();
        $enrollment = $this->enrollment(1);

        $engine = $this->engine();
        $synthesis = "/classes/{$class->ulid}/evolucao/{$enrollment->ulid}/sintese-ia";
        $this->actingAs($this->teacher)->from("/classes/{$class->ulid}/evolucao/{$enrollment->ulid}")->post($synthesis)->assertRedirect();
        $followup = $this->sent($engine);

        $engine = $this->engine();
        $suggestion = "/classes/{$class->ulid}/evolucao/{$enrollment->ulid}/sugestao-estrategia";
        $this->actingAs($this->teacher)->from($suggestion)->post($suggestion, [
            'domain_id' => $this->domainId(),
            'purpose' => 'improvement',
        ])->assertRedirect();
        $strategy = $this->sent($engine);

        return ['followup' => $followup, 'strategy' => $strategy];
    }

    // --------------------------------------------------------------- helpers

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    protected function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    protected function schoolClass(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    protected function enrollment(int $classNumber): Enrollment
    {
        return $this->asTenant(
            fn (): Enrollment => $this->schoolClass()->enrollments()->where('class_number', $classNumber)->firstOrFail(),
        );
    }

    /** Fixa o domínio «0» (renomear um domínio muda a ordem das linhas do painel). */
    protected ?int $pinnedDomain = null;

    protected function domainId(int $row = 0): int
    {
        return $this->asTenant(function () use ($row): int {
            $progress = app(BuildStudentProgress::class)->for($this->schoolClass(), $this->enrollment(1));
            $ids = array_map(fn (array $domain): int => (int) $domain['domain_id'], $progress['domains']['rows']);

            if ($this->pinnedDomain !== null) {
                return $row === 0 ? $this->pinnedDomain : array_values(array_filter($ids, fn (int $id): bool => $id !== $this->pinnedDomain))[$row - 1];
            }

            return $ids[$row];
        });
    }

    protected function engine(): FakeAiTextProvider
    {
        $engine = new FakeAiTextProvider('modelo-de-teste');
        $engine->willReturn(implode("\n", [
            'SINTESE: Os resultados deste período mostram um desempenho globalmente positivo.',
            'PADROES: - Os resultados concentram-se nos níveis intermédios.',
            'FORTES: - A Leitura reúne evidência consistente.',
            'POSITIVOS: - A Leitura reúne evidência consistente.',
            'ATENCAO: - A Escrita apresenta maior dispersão entre alunos.',
            'MUDOU: - Não existe período anterior comparável.',
            'SUGESTOES: - Pode ser útil considerar tarefas de escrita mais frequentes.',
            'PROXIMO: - Pode ser útil verificar com o aluno o que sente na escrita.',
            'CAUTELAS: - Alguns resultados assentam apenas em parte dos elementos previstos.',
        ]));
        $this->app->instance(FakeAiTextProvider::class, $engine);

        return $engine;
    }

    /** O pedido inteiro: instrução e contexto. */
    protected function sent(FakeAiTextProvider $engine): string
    {
        $request = $engine->lastRequest();
        $this->assertNotNull($request, 'O fluxo não chegou ao fornecedor.');

        return $request->instruction."\n=====\n".$request->content;
    }
}
