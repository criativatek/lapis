<?php

namespace Tests\Feature\Accompaniment;

use App\Models\AcademicPeriod;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestKind;
use App\Models\CollaborationRequestStatus;
use App\Models\Enrollment;
use App\Models\EvaluationAdaptationCode;
use App\Models\Instrument;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Documents\Pdf\DompdfPrinter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;
use Throwable;

/**
 * SENTINELA DA ÁREA RESERVADA NAS PÁGINAS COMPOSTAS: o conteúdo da Educação Especial e Inclusão e
 * dos pedidos de colaboração, semeado com marcas reconhecíveis, NÃO aparece em nenhuma página fora
 * da área numa sessão de suporte técnico — e aparece nas mesmas páginas fora dela, página a página
 * (a prova de que a semente lá chega e de que a ausência quer dizer alguma coisa).
 *
 * Além da lista de páginas, um varrimento de TODAS as rotas GET cujos parâmetros se resolvem com os
 * dados semeados: em suporte, nenhuma marca em nenhuma resposta.
 *
 * SÓ DADOS FICTÍCIOS.
 */
class SupportSessionReservedFragmentsTest extends TestCase
{
    use BuildsGoalFixtures;
    use BuildsSupportFixtures;
    use RefreshDatabase;

    /** Todas as marcas do conteúdo reservado. */
    private const MARKS = [
        'SUMARIO-SECRETO', 'TITULO-APOIO-SECRETO', 'LOCAL-SECRETO', 'NOTA-SECRETA', 'OBJETIVO-SECRETO',
        'ESTRATEGIA-SECRETA', 'GUIA-SECRETA-AEE', 'CURRICULAR-SECRETO', 'ALUNO-SO-EE', 'COLEGA-SECRETA',
        '/colaboracao/pedidos/', '/colaboracao/alunos/', 'Medidas do acompanhamento',
    ];

    private User $teacher;

    private Organization $organization;

    private SchoolClass $class;

    private Student $student;

    private Enrollment $enrollment;

    private Instrument $instrument;

    private Intervention $classMeasure;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday('2026-10-13');
        $this->withoutVite();
        [$this->teacher, $this->organization] = $this->personalAccount('Professora Fictícia Sentinela');

        foreach (['lessons', 'classes', 'interventions', 'reports', 'student_progress', 'students', 'calendar', 'collaboration', 'instruments'] as $module) {
            $this->overrideModule($this->organization, $module, true);
        }

        $this->class = $this->makeClass($this->organization, '7.º A', [$this->teacher->id => 'owner']);
        $this->student = $this->enrolled($this->organization, $this->class, 'Aluno Fictício Sentinela', 'active', 1);
        $this->enrollment = $this->inTenant($this->organization, fn () => $this->student->enrollments()->firstOrFail());
        $accompaniment = $this->accompany($this->organization, $this->student, $this->teacher, $this->teacher);
        $goal = $this->goalOn($this->organization, $accompaniment, null, ['description' => 'OBJETIVO-SECRETO', 'share_with_class_teachers' => false]);

        // Um aluno que só existe pela área: criado fora de uma turma e acompanhado.
        $onlyEe = $this->unenrolled($this->organization, 'ALUNO-SO-EE Fictício');
        $this->accompany($this->organization, $onlyEe, $this->teacher, $this->teacher);

        $this->inTenant($this->organization, function () use ($accompaniment, $goal): void {
            $measure = new Intervention;
            $measure->forceFill([
                'class_id' => null, 'student_id' => $this->student->id, 'accompaniment_id' => $accompaniment->id,
                'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::Other, 'title' => 'ESTRATEGIA-SECRETA', 'strategy_label' => 'ESTRATEGIA-SECRETA',
                'class_guidance' => 'GUIA-SECRETA-AEE',
                'description_source' => InterventionDescriptionSource::Manual, 'status' => InterventionStatus::InProgress,
                'support_measure_level' => 'additional', 'support_measure_code' => 'significant_curricular_adaptation',
                'curricular_changes' => 'CURRICULAR-SECRETO',
                'started_on' => '2026-09-20', 'available_for_reports' => false, 'created_by' => $this->teacher->id,
            ])->save();
            $measure->goals()->attach($goal->id);

            $adaptation = new Intervention;
            $adaptation->forceFill([
                'class_id' => null, 'student_id' => $this->student->id, 'accompaniment_id' => $accompaniment->id,
                'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::Other, 'title' => 'ESTRATEGIA-SECRETA adaptação',
                'description_source' => InterventionDescriptionSource::Manual, 'status' => InterventionStatus::InProgress,
                'evaluation_adaptation_code' => EvaluationAdaptationCode::ExtraTime,
                'started_on' => '2026-09-20', 'available_for_reports' => true, 'created_by' => $this->teacher->id,
            ])->save();
        });

        // Uma medida da TURMA ligada ao objetivo do acompanhamento: a medida é da turma, a ligação é da área.
        $this->classMeasure = $this->measureFor($this->organization, $this->class, $this->student, $this->teacher, ['title' => 'MEDIDA-DA-TURMA']);
        $this->inTenant($this->organization, fn () => $this->classMeasure->goals()->attach($goal->id));

        $activity = $this->support($this->teacher, $this->organization, ['title' => 'TITULO-APOIO-SECRETO', 'location' => 'LOCAL-SECRETO']);
        $this->join($this->organization, $activity, $this->student);
        // A nota partilhada com os professores da turma: lê-se na ficha do aluno, fora do suporte.
        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13', 'done', [
            'summary' => 'SUMARIO-SECRETO',
            'participants' => [['student' => $this->student->ulid, 'presence' => 'present', 'observation' => 'NOTA-SECRETA', 'share' => true]],
        ])->assertSessionHasNoErrors();

        $this->instrument = $this->inTenant($this->organization, function (): Instrument {
            $period = AcademicPeriod::query()->where('academic_year_id', $this->class->academic_year_id)->first()
                ?? AcademicPeriod::factory()->recycle($this->organization)->create(['academic_year_id' => $this->class->academic_year_id]);

            return Instrument::factory()->recycle($this->organization)->create([
                'class_id' => $this->class->id, 'academic_period_id' => $period->id, 'title' => 'Teste Fictício', 'applied_on' => '2026-10-20',
            ]);
        });

        // Pedidos de colaboração: um a partir da medida da turma, outro a partir do elemento.
        $colleague = User::factory()->create(['name' => 'COLEGA-SECRETA Fictícia']);
        $this->inTenant($this->organization, function () use ($colleague): void {
            foreach ([['intervention_id' => $this->classMeasure->id], ['instrument_id' => $this->instrument->id]] as $origin) {
                $request = new CollaborationRequest;
                $request->forceFill($origin + [
                    'organization_id' => $this->organization->id,
                    'student_id' => $this->student->id,
                    'requester_id' => $this->teacher->id,
                    'context_class_id' => $this->class->id,
                    'kind' => CollaborationRequestKind::ObservationMonitoring,
                    'recipient_type' => 'member',
                    'recipient_id' => $colleague->id,
                    'purpose' => 'FINALIDADE-FICTICIA',
                    'due_on' => '2026-10-15',
                    'status' => CollaborationRequestStatus::Sent,
                    'status_changed_at' => now(),
                ])->save();
            }
        });
    }

    /**
     * As páginas compostas e as marcas que cada uma mostra FORA do suporte.
     *
     * @return array<string, list<string>>
     */
    private function pages(): array
    {
        return [
            '/dashboard' => ['TITULO-APOIO-SECRETO'],
            '/timetable?week=2026-10-12' => ['TITULO-APOIO-SECRETO', 'SUMARIO-SECRETO'],
            '/lessons?week=2026-10-12' => ['TITULO-APOIO-SECRETO'],
            "/classes/{$this->class->ulid}/interventions" => ['ESTRATEGIA-SECRETA', 'GUIA-SECRETA-AEE', 'OBJETIVO-SECRETO', '/colaboracao/pedidos/'],
            "/classes/{$this->class->ulid}/evolucao/{$this->enrollment->ulid}" => ['OBJETIVO-SECRETO', 'NOTA-SECRETA'],
            "/reports/turma/{$this->class->ulid}/mapa-de-medidas" => ['Medidas do acompanhamento'],
            '/activity-sessions' => ['SUMARIO-SECRETO', 'TITULO-APOIO-SECRETO'],
            '/calendar?month=2026-10' => ['/colaboracao/pedidos/'],
            "/instruments/{$this->instrument->ulid}" => ['/colaboracao/pedidos/'],
            "/classes/{$this->class->ulid}/existing-students?q=ALUNO" => ['ALUNO-SO-EE'],
        ];
    }

    /** @return array<string, mixed> */
    private function sessionFor(bool $support): array
    {
        return ['organization_id' => $this->organization->id] + ($support ? ['impersonator_id' => User::factory()->create()->id] : []);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function visit(string $url, bool $support, string $method = 'GET', array $data = []): TestResponse
    {
        // A sessão de um pedido de teste fica para o seguinte: cada visita começa do zero.
        $this->flushSession();

        return $this->actingAs($this->teacher)->withSession($this->sessionFor($support))->call($method, $url, $data);
    }

    /**
     * O que o navegador lê: as props de uma página Inertia, ou o corpo da resposta (também em
     * fluxo), com as barras do JSON repostas.
     */
    private function body(TestResponse $response): string
    {
        try {
            $body = $this->propsJson($response);
        } catch (Throwable) {
            $body = $response->baseResponse instanceof StreamedResponse
                ? $response->streamedContent()
                : (string) $response->getContent();
        }

        return str_replace('\\/', '/', $body);
    }

    /** @return list<string> */
    private function found(string $body): array
    {
        return array_values(array_filter(self::MARKS, fn (string $mark): bool => str_contains($body, $mark)));
    }

    #[Test]
    public function each_composed_page_shows_its_marks_outside_and_none_in_a_support_session(): void
    {
        $leaks = [];
        $missing = [];

        foreach ($this->pages() as $url => $expected) {
            $outside = $this->found($this->body($this->visit($url, support: false)->assertOk()));
            $absent = array_values(array_diff($expected, $outside));

            if ($absent !== []) {
                $missing[$url] = $absent;
            }

            $inside = $this->found($this->body($this->visit($url, support: true)->assertOk()));

            if ($inside !== []) {
                $leaks[$url] = $inside;
            }
        }

        $this->assertSame([], $missing, 'A semente devia aparecer fora do suporte, página a página.');
        $this->assertSame([], $leaks, 'Conteúdo reservado numa sessão de suporte.');
    }

    #[Test]
    public function the_student_searches_leave_out_the_students_of_the_area_in_a_support_session(): void
    {
        $url = "/classes/{$this->class->ulid}/possible-students";

        $this->assertContains('ALUNO-SO-EE', $this->found($this->body($this->visit($url, false, 'POST', ['name' => 'ALUNO-SO-EE Fictício'])->assertOk())));
        $this->assertSame([], $this->found($this->body($this->visit($url, true, 'POST', ['name' => 'ALUNO-SO-EE Fictício'])->assertOk())));

        // Os alunos das turmas continuam a encontrar-se, sem a marca «acompanhado».
        $inside = $this->visit("/classes/{$this->class->ulid}/existing-students?q=Sentinela", true)->assertOk()->json('data');
        $this->assertIsArray($inside);

        foreach ($inside as $row) {
            $this->assertFalse((bool) ($row['accompanied'] ?? false));
        }
    }

    #[Test]
    public function creating_students_in_a_class_is_refused_in_a_support_session(): void
    {
        $count = fn (): int => $this->inTenant($this->organization, fn (): int => Student::query()->count());
        $before = $count();
        $refusal = __('Não é possível realizar esta ação durante uma sessão de suporte.');

        // Sem isto, inscrever «ALUNO-SO-EE Fictício» criaria um duplicado do que só existe pela área.
        $response = $this->visit("/classes/{$this->class->ulid}/students", true, 'POST', ['name' => 'ALUNO-SO-EE Fictício']);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame($refusal, $response->exception?->getMessage());

        $response = $this->visit("/classes/{$this->class->ulid}/roster-imports/00000000-0000-4000-8000-000000000000/confirm", true, 'POST', ['rows' => []]);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame($refusal, $response->exception?->getMessage());

        $this->assertSame($before, $count());

        // Fora do suporte, inscrever continua a funcionar.
        $this->visit("/classes/{$this->class->ulid}/students", false, 'POST', ['name' => 'Aluna Fictícia Nova'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($before + 1, $count());
    }

    #[Test]
    public function the_student_merge_pages_are_refused_in_a_support_session(): void
    {
        $other = $this->unenrolled($this->organization, 'Aluno Fictício Sentinela');
        $review = "/alunos-duplicados/rever?keep={$this->student->ulid}&absorb={$other->ulid}";

        $this->visit('/alunos-duplicados', false)->assertOk();
        $this->visit($review, false)->assertOk();
        $this->visit('/alunos-duplicados', true)->assertForbidden();
        $this->visit($review, true)->assertForbidden();
    }

    #[Test]
    public function the_class_measures_map_pdf_is_the_same_inside_and_outside_a_support_session(): void
    {
        $printer = new class extends DompdfPrinter
        {
            public static string $html = '';

            public function __construct() {}

            public function print(string $html, mixed ...$rest): string
            {
                self::$html = $html;

                return '%PDF-ficticio';
            }
        };
        $this->app->instance(DompdfPrinter::class, $printer);
        $url = "/reports/turma/{$this->class->ulid}/mapa-de-medidas/pdf";

        $this->visit($url, false)->assertOk();
        $outside = $printer::$html;
        // O documento só leva designações, nunca o título livre: o controlo positivo é a contagem.
        $this->assertStringContainsString('1 com medidas', $outside);

        // O PDF nunca levou o acompanhamento: é o mesmo, à hora de emissão (fixa no teste) incluída.
        $this->visit($url, true)->assertOk();
        $this->assertSame($outside, $printer::$html);
        $this->assertSame([], $this->found($printer::$html));
    }

    #[Test]
    public function the_measures_map_page_keeps_its_shape_in_a_support_session(): void
    {
        $url = "/reports/turma/{$this->class->ulid}/mapa-de-medidas";

        // A nota neutra vive no ecrã (ReservedContentNote, pela sessão), não no documento.
        $this->visit($url, false)->assertInertia(fn (AssertableInertia $page) => $page->missing('document.reserved_note'));
        $this->visit($url, true)->assertInertia(fn (AssertableInertia $page) => $page->missing('document.reserved_note')
            ->missing('document.accompaniment_measures')
            ->where('impersonating', fn (mixed $value): bool => ! empty($value)));
    }

    #[Test]
    public function no_get_route_whose_parameters_resolve_carries_a_mark_in_a_support_session(): void
    {
        $values = [
            'class' => $this->class->ulid,
            'enrollment' => $this->enrollment->ulid,
            'student' => $this->student->ulid,
            'instrument' => $this->instrument->ulid,
            'intervention' => $this->classMeasure->ulid,
        ];
        $outsideMarked = [];
        $leaks = [];
        $answered = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            /** @var RouteDefinition $route */
            $name = (string) $route->getName();

            if (! in_array('GET', $route->methods(), true) || $name === ''
                || preg_match('/^(admin\.|impersonate|logout|login|register|password\.|verification\.|two-factor|passkey|support\.|storage\.|sanctum|ignition|horizon|telescope|pulse)/', $name) === 1
                || array_diff($route->parameterNames(), array_keys($values)) !== []) {
                continue;
            }

            $url = route($name, array_intersect_key($values, array_flip($route->parameterNames())), absolute: false);

            // O controlo positivo: as rotas que, fora do suporte, levam alguma marca.
            if ($this->found($this->body($this->visit($url, support: false))) !== []) {
                $outsideMarked[] = $name;
            }

            $response = $this->visit($url, support: true);

            if ($response->getStatusCode() === 200) {
                $answered++;
            }

            $found = $this->found($this->body($response));

            if ($found !== []) {
                $leaks[$name] = $found;
            }
        }

        $this->assertGreaterThan(90, $answered, 'O varrimento devia receber respostas 200 de mais de noventa rotas GET.');
        $this->assertGreaterThanOrEqual(22, count($outsideMarked), 'Fora do suporte, as marcas deviam aparecer em muitas rotas: '.implode(', ', $outsideMarked));
        foreach (['dashboard', 'timetable.index', 'lessons.index', 'calendar.index', 'students.index', 'instruments.show', 'interventions.show', 'reports.measures-map.show', 'student-progress.student', 'activity-sessions.index'] as $expected) {
            $this->assertContains($expected, $outsideMarked, "{$expected} devia levar marcas fora do suporte.");
        }
        $this->assertSame([], $leaks, 'Conteúdo reservado numa resposta GET em sessão de suporte.');
    }
}
