<?php

namespace App\Http\Controllers;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMomentKind;
use App\Models\FormalMomentState;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\User;
use App\Services\Assessment\BuildEvaluationSheet;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\CurrentPeriod;
use App\Services\Assessment\EvaluationSheetReadiness;
use App\Services\Assessment\FormalProposalBasis;
use App\Services\Assessment\Moments\ConsolidateAssessmentMoment;
use App\Services\Assessment\Moments\SuggestFormalMoments;
use App\Services\Classes\ClassPickerList;
use App\Support\Assessment\DecisionScale;
use App\Support\Assessment\DomainColorPalette;
use App\Support\Assessment\SheetAddressing;
use App\Support\Entitlements\Entitlements;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pautas de Avaliação — one view, not three. Quantitativo, apreciação
 * qualitativa por domínio e classificação (sugerida vs. decidida) chegam todos
 * ao mesmo tempo; o professor só pode OCULTAR grupos no ecrã, nunca alterar o
 * que o servidor calculou.
 *
 * E É AQUI QUE O PROFESSOR DECIDE. A pauta é o ecrã onde toda a informação
 * avaliativa já está reunida, e obrigar a sair dela para atribuir um nível era
 * mandar decidir noutro sítio a partir do que se viu neste. A decisão continua
 * a ser escrita pelo MESMO caminho canónico — `classifications.decide`, o mesmo
 * serviço, a mesma validação, o mesmo bloqueio de linha e o mesmo rasto de
 * auditoria que o ecrã de Classificações usa. Esta página não guarda
 * classificações: aponta para quem as guarda (§3.3).
 */
class EvaluationSheetController extends Controller
{
    public function __construct(
        protected BuildEvaluationSheet $builder,
        protected CaptureEvaluationSheet $capture,
        protected EvaluationSheetReadiness $readiness,
        protected SuggestFormalMoments $formalMoments,
        protected ConsolidateAssessmentMoment $moments,
    ) {}

    public function index(): Response
    {
        $classes = ClassPickerList::ordered(
            SchoolClass::query()
                ->inSchool()
                ->whereHas('teachers', fn ($query) => $query->whereKey($this->user()->getKey()))
                ->with(['subject', 'academicYear'])
                ->get(),
        )->map(fn (SchoolClass $class) => ClassPickerList::row($class));

        return Inertia::render('evaluation-sheets/Index', ['classes' => $classes]);
    }

    public function show(Request $request, SchoolClass $class, ?string $period = null): Response
    {
        Gate::authorize('view', $class);

        $periods = AcademicPeriod::where('academic_year_id', $class->academic_year_id)
            ->orderBy('sequence')
            ->get();

        $selected = $period !== null
            ? $periods->firstWhere('ulid', $period)
            : CurrentPeriod::among($periods);

        // QUAL DOS DOIS MOMENTOS ESTRUTURAIS. Uma unidade temporal tem um
        // momento intercalar e um momento final, e o topo da pauta oferece os
        // dois; o que muda entre eles não é um número — é o que se está a
        // preparar. Sem indicação nenhuma, é o final: é o momento por omissão,
        // e é o que qualquer ligação antiga para esta pauta continua a abrir.
        $moment = SheetMomentKind::fromRequest($request->query('momento') === null ? null : (string) $request->query('momento'));

        // «CONSOLIDAR» a partir de uma sugestão: a ligação traz o título
        // estrutural que se quer guardar, e o diálogo «Guardar» abre nele. O
        // final de ano só vale na última unidade; noutra, é ignorado.
        $consolidating = AssessmentMomentKind::tryFrom((string) $request->query('consolidar'));
        $consolidating = match (true) {
            $selected === null => null,
            $consolidating === AssessmentMomentKind::PeriodFinal => $consolidating,
            $consolidating === AssessmentMomentKind::YearFinal && $this->capture->closesTheYear($selected) => $consolidating,
            default => null,
        };

        if ($consolidating !== null) {
            // Ambos se consolidam no separador do momento final.
            $moment = SheetMomentKind::Final;
        }

        $sheet = $selected !== null
            // A pauta viva leva a origem de cada quantitativo (os instrumentos);
            // a fotografia guardada não.
            ? $this->builder->for($class, $selected, withElements: true)
            : null;

        $canExportToInovar = app(Entitlements::class)->allows('inovar_export');

        // «Preparar fecho» — computed over the very same read model the screen
        // shows, BEFORE presentation decorates it. Nothing is recalculated: the
        // checklist is a reading of the sheet, plus a handful of flat lookups.
        // Null while there is nothing to prepare (no period, or nobody on the
        // sheet), which is exactly when the page shows its empty state instead.
        // A non-null sheet already implies a selected period — it is only ever
        // built from one.
        $readiness = $sheet !== null && $sheet['students'] !== []
            ? $this->readiness->for($class, $selected, $sheet, $canExportToInovar, $moment)
            : null;

        if ($sheet !== null) {
            // BuildEvaluationSheet's domain rows carry no colour of their own —
            // it is an export-neutral read model and colour is presentation.
            // Resolved through the same seam CaptureEvaluationSheet uses, so
            // the kept photograph can never be painted differently from the
            // screen it was taken of.
            $sheet['domains'] = DomainColorPalette::decorate($sheet['domains']);

            // The address each decision is written to. Deliberately outside the
            // read model, so a kept pauta never carries identifiers it has no
            // use for — see SheetAddressing. Domains carry one now too: each
            // domain's appreciation is itself a decision the teacher may write.
            $sheet['domains'] = SheetAddressing::decorateDomains($sheet['domains']);
            $sheet['students'] = SheetAddressing::decorate($sheet['students'], $class);
        }

        // What the teacher is being asked for, said in the terms of the scale
        // itself — the same payload Resultados and Classificações already read,
        // so three screens cannot offer three different decisions (§3).
        $scale = $class->profileVersion?->scale()->with('levels')->first();

        // A ligação para resolver «só percentagens»: só quando a escala não tem
        // menções E quem vê pode editar o perfil. Quem não pode vê a nota sem
        // ligação (Show.vue). Nunca numa pauta guardada — é uma fotografia.
        $profile = $class->profileVersion?->profile;
        $hasBands = $scale !== null && $scale->levels->contains(
            fn ($level): bool => $level->band_min_normalized !== null && $level->band_max_normalized !== null,
        );
        $profileEditUrl = $profile !== null && ! $hasBands && Gate::allows('update', $profile)
            ? route('assessment-profiles.edit', $profile)
            : null;

        return Inertia::render('evaluation-sheets/Show', [
            'schoolClass' => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
                'academic_year' => $class->academicYear->label,
                'has_profile' => $class->assessment_profile_version_id !== null,
                'scale_name' => $scale?->name,
                'profile_edit_url' => $profileEditUrl,
            ],
            'decision' => DecisionScale::for($scale)->toPayload(),
            // A ESCALA POR ORDEM, para a apreciação de cada célula ser pintada
            // pela POSIÇÃO do nível nela e nunca pelo número que ele tem (§24).
            // O ecrã pinta; a fotografia guardada não recebe isto e fica sem cor
            // de nível, porque abri-la não pode ir buscar nada ao presente (§15).
            'scaleBands' => $scale === null ? [] : $scale->levels
                ->sortBy('sequence')
                ->map(fn ($level): array => [
                    'code' => (string) $level->code,
                    'label' => (string) $level->label,
                    'sequence' => (int) $level->sequence,
                    'is_negative' => (bool) $level->is_negative,
                ])->values()->all(),
            // OS MOMENTOS ESTRUTURAIS DO ANO, e apenas eles: para cada unidade
            // temporal configurada, o intercalar e o final, por essa ordem. Uma
            // fotografia guardada não é um momento estrutural e não aparece
            // aqui — vive no Histórico, que é onde um registo vive (§20).
            'periods' => $periods->flatMap(fn (AcademicPeriod $academicPeriod) => array_map(
                fn (SheetMomentKind $kind): array => [
                    'ulid' => $academicPeriod->ulid,
                    'moment' => $kind->value,
                    'label' => $kind->tabLabel($academicPeriod),
                    // A palavra da escola para a sua própria unidade de tempo.
                    // Nada aqui escreve «semestre» (§6).
                    'kind_label' => $academicPeriod->kind->label(),
                    'moment_label' => $kind->momentLabel($academicPeriod),
                    'selected' => $selected !== null
                        && $academicPeriod->id === $selected->id
                        && $kind === $moment,
                ],
                SheetMomentKind::inOrder(),
            ))->values(),
            'moment' => $moment->value,
            'sheet' => $sheet,
            // What the «Consolidar este momento» (antes «Guardar esta pauta») form opens with. A SUGGESTION: both
            // fields are editable, the title is built from the period's own
            // configuration (never a hardcoded «semestre»), and the reference
            // date defaults to today clamped into the period, because a date
            // outside it would be refused the moment the teacher pressed save.
            'saveDefaults' => $selected === null ? null : [
                'period_ulid' => $selected->ulid,
                // O título abre a dizer QUE MOMENTO se está a guardar —
                // «Intercalar 1.º Semestre», «1.º Semestre» —, construído a
                // partir da configuração do próprio período. Continua a ser
                // editável: é uma sugestão.
                'moment_label' => $consolidating === AssessmentMomentKind::YearFinal
                    ? $this->capture->yearFinalTitle($class->academicYear)
                    : $this->capture->suggestedLabel($selected, $moment),
                // OS TÍTULOS ESTRUTURAIS DO ANO INTEIRO, para o campo deixar de
                // ser uma caixa em branco e passar a ser uma escolha (§20). O
                // valor por omissão acima é um destes, e é por isso que a lista
                // abre no momento em que o professor está (§21) sem que nada
                // tenha de comparar textos para o descobrir.
                // Na ÚLTIMA unidade do ano, a lista acrescenta o título
                // estrutural do final do ano letivo (E08): é o que faz da
                // pauta guardada o momento final do ano.
                'moment_titles' => [
                    ...$this->capture->structuralTitles($periods),
                    ...($this->capture->closesTheYear($selected) ? [$this->capture->yearFinalTitle($class->academicYear)] : []),
                ],
                'year_final_title' => $this->capture->closesTheYear($selected)
                    ? $this->capture->yearFinalTitle($class->academicYear)
                    : null,
                // «Consolidar também»: para cada título estrutural da última
                // unidade, o título do OUTRO final, só enquanto esse não tem
                // momento válido. Decidido aqui; vazio fora da última unidade.
                'companion_titles' => $this->companionTitles($class, $selected),
                // Que consolidação a ligação pediu; null no uso normal.
                'consolidating' => $consolidating?->value,
                // Os finais estruturais já consolidados (nativos): o formulário avisa
                // antes de submeter e remete para o histórico, onde se retifica.
                'consolidated_titles' => $this->moments->consolidatedTitles($class, $periods),
                // Para a nota «a unidade ainda não terminou»: o título do final desta
                // unidade e se ela já está na fase final. Guardar continua permitido.
                'final_title' => $this->capture->suggestedLabel($selected, SheetMomentKind::Final),
                'final_closes' => SheetMomentKind::Final->closes($selected, now()),
                // Uma unidade que ainda não começou não tem nada para guardar.
                'unit_started' => ! now()->startOfDay()->lessThan($selected->starts_on->copy()->startOfDay()),
                'effective_at' => $this->capture->defaultEffectiveDate($selected)->toDateString(),
                'starts_on' => $selected->starts_on->toDateString(),
                'ends_on' => $selected->ends_on->toDateString(),
                // Os limites do intervalo próprio de um momento personalizado: o ano letivo.
                'year_starts_on' => $class->academicYear->starts_on->toDateString(),
                'year_ends_on' => $class->academicYear->ends_on->toDateString(),
                // O fim do intervalo próprio nunca é futuro: o limite é o menor entre hoje e o fim do ano.
                'interval_max_ends_on' => min(now()->toDateString(), $class->academicYear->ends_on->toDateString()),
            ],
            // PRESENTATION ONLY. Hiding the action is not access control — the
            // route itself sits behind `module:inovar_export` and refuses on
            // the server. This just spares a teacher a door that opens onto a
            // 403 (§8.2).
            'canExportToInovar' => $canExportToInovar,
            // Guardar a pauta consolida um momento: os observadores da turma
            // consultam, não consolidam. Decidido no servidor.
            'canConsolidate' => Gate::allows('manageAssessmentMoments', $class),
            // Quando a razão de não consolidar é o arquivo da turma, o ecrã di-lo.
            'classArchived' => $class->isArchived(),
            'readiness' => $readiness,
            // A unidade que fecha o ano (havendo outras antes): a proposta
            // nasce da avaliação contínua do ano, e a pauta di-lo. Pelo mesmo
            // serviço que escreve e valida a proposta.
            'isFinalUnit' => $selected !== null
                && $periods->count() > 1
                && app(FormalProposalBasis::class)->isFinalUnit($class, $selected),
            // A proposta nasce da avaliação contínua até à unidade aberta —
            // qualquer unidade com pelo menos uma anterior.
            'proposalFromContinuous' => $selected !== null
                && app(FormalProposalBasis::class)->isFromContinuous($class, $selected),
            // OS MOMENTOS FORMAIS por consolidar relativos à unidade aberta —
            // só os finais, que são os que «terminaram». Informação derivada
            // do calendário e dos momentos válidos: nada se guarda, nada se
            // cria por abrir a página, e nada se dispensa.
            'formalMoments' => $selected === null ? [] : collect($this->formalMoments->for($class, now()))
                ->filter(fn (array $item): bool => $item['period_ulid'] === $selected->ulid
                    && $item['state'] === FormalMomentState::ToConsolidate->value
                    && $item['type'] !== AssessmentMomentKind::Interim->value)
                ->values()
                ->all(),
        ]);
    }

    /**
     * @return array<string, string> título guardado → título do outro final a consolidar também
     */
    protected function companionTitles(SchoolClass $class, AcademicPeriod $period): array
    {
        $titles = [];

        foreach ([
            $this->capture->suggestedLabel($period, SheetMomentKind::Final),
            $this->capture->yearFinalTitle($class->academicYear),
        ] as $title) {
            $other = $this->moments->companionFinalLabel($class, $period, $title, SheetMomentKind::Final);

            if ($other !== null) {
                $titles[$title] = $other;
            }
        }

        return $titles;
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }
}
