<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Intervention;
use App\Models\InterventionType;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * «REGISTAR MEDIDA» NO SEPARADOR «MEDIDAS E ADAPTAÇÕES» (contributo 2 de uma professora de
 * Educação Especial em validação experimental).
 *
 * O separador passa a dizer de onde se começa uma medida: lista os alunos que o utilizador
 * acompanha HOJE e leva ao formulário de sempre — o da ficha do aluno —, que volta ao
 * separador depois de gravar. Não há rota nova nem regra nova: a porta continua a ser
 * StudentPolicy::manageMeasures (StudentMeasureAccess), e quem não acompanha o aluno não vê
 * a ação nem chega ao formulário, venha de onde vier.
 */
class RegisterMeasureFromTabTest extends TestCase
{
    use BuildsAccompanimentFixtures, RefreshDatabase;

    private User $professional;

    private Organization $personal;

    private Student $withoutClass;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio primeiro: todos os dados nascem no dia para que os casos foram escritos.
        $this->freezeToday();

        [$this->professional, $this->personal] = $this->personalAccount('Professora de Educação Especial Fictícia');
        $this->withoutClass = $this->unenrolled($this->personal, 'Aluno Sem Turma');
        $this->accompany($this->personal, $this->withoutClass, $this->professional, $this->professional);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'intervention_types' => [InterventionType::Other->value],
            'description' => 'Enunciados curtos, um de cada vez.',
            'motive_label' => 'Dificuldade em seguir instruções longas.',
            'objective' => 'Seguir instruções de dois passos.',
            'started_on' => '2026-10-15',
        ];
    }

    // ------------------------------------------------------------ o separador

    #[Test]
    public function the_tab_lists_the_students_accompanied_today_with_the_way_to_their_measures_form(): void
    {
        $second = $this->unenrolled($this->personal, 'Aluna Também Acompanhada');
        $this->accompany($this->personal, $second, $this->professional, $this->professional);

        $this->actAs($this->professional, $this->personal)->get('/acompanhamento/medidas')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('accompaniment/Measures')
                // Sem medidas ainda: o separador vazio continua a saber a quem se pode registar.
                ->where('groups', [])
                ->has('students', 2)
                // Por identificação.
                ->where('students.0.identification', 'Aluna Também Acompanhada')
                ->where('students.0.ulid', $second->ulid)
                ->where('students.0.href', route('accompaniment.students.measures.index', [$second->ulid, 'voltar' => 'medidas']))
                ->where('students.1.identification', 'Aluno Sem Turma')
                ->where('students.1.href', route('accompaniment.students.measures.index', [$this->withoutClass->ulid, 'voltar' => 'medidas'])));
    }

    #[Test]
    public function the_tab_offers_nobody_to_who_accompanies_nobody_today(): void
    {
        [$other, $otherOrganization] = $this->personalAccount('Outra Professora');
        // Um acompanhamento que já terminou não conta: só os de hoje.
        $former = $this->unenrolled($otherOrganization, 'Aluno de Antes');
        $this->accompany($otherOrganization, $former, $other, $other, ['starts_on' => '2026-09-01', 'ends_on' => '2026-09-30']);

        $this->actAs($other, $otherOrganization)->get('/acompanhamento/medidas')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('students', []));
    }

    #[Test]
    public function an_institution_head_who_accompanies_nobody_is_offered_nobody_even_with_assignments_in_the_school(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $special = $this->plainUser('Docente de Apoio Fictícia');
        $school = $this->institution($head, [$special]);
        /** @var SchoolClass $class */
        $class = $this->makeClass($school, '7.º A', [$special->id => 'owner']);
        $student = $this->enrolled($school, $class, 'Aluna da Escola', number: 1);
        $this->accompany($school, $student, $special, $head);

        // Quem acompanha vê a aluna…
        $this->actAs($special, $school)->get('/acompanhamento/medidas')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('students', 1)->where('students.0.ulid', $student->ulid));

        // …o responsável, que só atribui, não.
        $this->actAs($head, $school)->get('/acompanhamento/medidas')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('students', []));
    }

    // --------------------------------------------------- o formulário de sempre

    #[Test]
    public function opened_from_the_tab_the_form_is_the_same_and_points_back_to_the_tab(): void
    {
        $this->actAs($this->professional, $this->personal)
            ->get("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas?voltar=medidas")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('interventions/Show')
                ->where('anchor.kind', 'accompaniment')
                ->where('anchor.student.ulid', $this->withoutClass->ulid)
                ->where('anchor.endpoints.store', route('accompaniment.students.measures.store', [$this->withoutClass->ulid, 'voltar' => 'medidas']))
                ->where('backTo.href', route('accompaniment.measures'))
                ->where('backTo.label', 'Voltar a Medidas e adaptações'));
    }

    #[Test]
    public function opened_from_the_student_page_everything_stays_as_it_was(): void
    {
        $this->actAs($this->professional, $this->personal)
            ->get("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('anchor.endpoints.store', route('accompaniment.students.measures.store', $this->withoutClass->ulid))
                ->where('backTo.href', route('accompaniment.students.show', $this->withoutClass->ulid))
                ->where('backTo.label', 'Voltar ao aluno'));
    }

    #[Test]
    public function an_unknown_return_value_is_ignored_and_never_becomes_a_redirect_target(): void
    {
        $this->actAs($this->professional, $this->personal)
            ->get("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas?voltar=https://exemplo.invalid/")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('backTo.href', route('accompaniment.students.show', $this->withoutClass->ulid))
                ->where('anchor.endpoints.store', route('accompaniment.students.measures.store', $this->withoutClass->ulid)));

        $this->actAs($this->professional, $this->personal)
            ->from("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas")
            ->post("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas?voltar=https://exemplo.invalid/", $this->payload())
            ->assertRedirect("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas");
    }

    // ------------------------------------------------------------------ gravar

    #[Test]
    public function registering_from_the_tab_saves_the_same_measure_and_returns_to_the_tab_where_it_shows(): void
    {
        $this->actAs($this->professional, $this->personal)
            ->from("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas?voltar=medidas")
            ->post("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas?voltar=medidas", $this->payload())
            ->assertRedirect(route('accompaniment.measures'))
            ->assertSessionHas('inertia.flash_data', fn ($flash) => ($flash['toast']['type'] ?? null) === 'success');

        /** @var Intervention $measure */
        $measure = $this->inTenant($this->personal, fn () => Intervention::query()->studentAnchored()->sole());

        // A mesma âncora de sempre: o aluno e o acompanhamento de quem regista, sem turma.
        $this->assertNull($measure->class_id);
        $this->assertSame($this->withoutClass->id, (int) $measure->student_id);
        $this->assertSame(
            $this->inTenant($this->personal, fn () => Accompaniment::query()->where('student_id', $this->withoutClass->id)->sole()->id),
            (int) $measure->accompaniment_id,
        );
        $this->assertSame($this->professional->id, (int) $measure->created_by);

        // De volta ao separador, a medida nova aparece no grupo do aluno.
        $this->actAs($this->professional, $this->personal)->get('/acompanhamento/medidas')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('groups', 1)
                ->where('groups.0.student_ulid', $this->withoutClass->ulid)
                ->where('groups.0.measures.0.ulid', $measure->ulid));
    }

    #[Test]
    public function registering_from_the_student_page_still_goes_back_to_where_it_was(): void
    {
        $this->actAs($this->professional, $this->personal)
            ->from("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas")
            ->post("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas", $this->payload())
            ->assertRedirect("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas");
    }

    #[Test]
    public function a_validation_error_from_the_tab_keeps_the_teacher_on_the_form(): void
    {
        $this->actAs($this->professional, $this->personal)
            ->from("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas?voltar=medidas")
            ->post("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas?voltar=medidas", $this->payload(['started_on' => '']))
            ->assertRedirect("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas?voltar=medidas")
            ->assertSessionHasErrors('started_on');

        $this->assertSame(0, $this->inTenant($this->personal, fn () => Intervention::query()->studentAnchored()->count()));
    }

    // ------------------------------------------------- o servidor decide quem pode

    #[Test]
    public function who_does_not_accompany_the_student_never_reaches_the_form_nor_registers_from_the_tab(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $special = $this->plainUser('Docente de Apoio Fictícia');
        $colleague = $this->plainUser('Colega Sem Relação');
        $teacher = $this->plainUser('Professor da Turma Fictício');
        $school = $this->institution($head, [$special, $colleague, $teacher]);
        /** @var SchoolClass $class */
        $class = $this->makeClass($school, '7.º A', [$teacher->id => 'owner']);
        $student = $this->enrolled($school, $class, 'Aluna da Escola', number: 1);
        $this->accompany($school, $student, $special, $head);

        // O responsável da instituição, o professor da turma e um colega: 404, nunca 403 —
        // venham do separador ou não.
        foreach ([$head, $teacher, $colleague] as $outsider) {
            $this->actAs($outsider, $school)->get('/acompanhamento/medidas')
                ->assertInertia(fn (AssertableInertia $page) => $page->where('students', []));
            $this->actAs($outsider, $school)->get("/acompanhamento/alunos/{$student->ulid}/medidas?voltar=medidas")->assertNotFound();
            $this->actAs($outsider, $school)->post("/acompanhamento/alunos/{$student->ulid}/medidas?voltar=medidas", $this->payload())->assertNotFound();
        }

        $this->assertSame(0, $this->inTenant($school, fn () => Intervention::query()->studentAnchored()->count()));
    }

    #[Test]
    public function who_stopped_accompanying_the_student_loses_the_action_and_the_form(): void
    {
        $this->inTenant($this->personal, fn () => Accompaniment::query()->where('student_id', $this->withoutClass->id)->sole()->forceFill(['ends_on' => '2026-10-10'])->save());

        $this->actAs($this->professional, $this->personal)->get('/acompanhamento/medidas')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('students', []));
        $this->actAs($this->professional, $this->personal)->get("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas?voltar=medidas")->assertNotFound();
        $this->actAs($this->professional, $this->personal)->post("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas?voltar=medidas", $this->payload())->assertNotFound();
    }

    #[Test]
    public function another_organization_never_reaches_the_form(): void
    {
        [$stranger, $strangerOrganization] = $this->personalAccount('Professora de Outra Conta');

        $this->actAs($stranger, $strangerOrganization)->get("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas?voltar=medidas")->assertNotFound();
        $this->actAs($stranger, $strangerOrganization)->post("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas?voltar=medidas", $this->payload())->assertNotFound();
    }

    #[Test]
    public function without_the_module_the_tab_and_the_form_are_closed(): void
    {
        $this->grantAccompaniment($this->personal, false);

        $this->actAs($this->professional, $this->personal)->get('/acompanhamento/medidas')->assertForbidden();
        $this->actAs($this->professional, $this->personal)->get("/acompanhamento/alunos/{$this->withoutClass->ulid}/medidas?voltar=medidas")->assertForbidden();
    }
}
