<?php

namespace App\Http\Controllers;

use App\Models\EvaluationAdaptationCode;
use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Interventions\LegalFrameworkResolver;
use App\Support\Tenancy\CurrentOrganization;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Consultar medidas e adaptações»: o referencial legal das medidas universais,
 * seletivas e adicionais e das adaptações ao processo de avaliação, para ler — sem
 * aluno, turma nem acompanhamento.
 *
 * SÓ LEITURA E SEM DADOS PESSOAIS. Nada se regista aqui: aplicar uma medida a um
 * aluno continua a ser o formulário das Estratégias e Medidas (turma) ou o da ficha
 * do aluno (acompanhamento). Por isso a rota não leva `{student}` nem `{class}`, e a
 * página não tem formulários.
 *
 * NENHUM CATÁLOGO PARALELO. As listas, as designações, as referências (artigo e alínea)
 * e as descrições são as MESMAS que os formulários de medidas recebem
 * (`supportMeasureLevels()` e `evaluationAdaptations()` do referencial), lidas pela redação
 * em vigor HOJE para a jurisdição da organização atual — o mecanismo de sempre
 * (LegalFrameworkResolver). Quando há uma redação futura já conhecida (o regime de 2027),
 * a página di-lo, mas continua a mostrar a que vigora.
 *
 * O ACESSO é o do módulo `interventions`, que está em TODOS os planos (Base incluído): é o
 * módulo a que o catálogo pertence (Estratégias e Medidas). Não depende do módulo
 * `accompaniment`, que nenhum plano inclui.
 */
class MeasuresReferenceController extends Controller
{
    /**
     * O guia de apoio à prática do regime da educação inclusiva, do organismo público que a lei
     * encarrega de o elaborar e atualizar (art. 32.º do DL 54/2018, na redação do DL 208/2026).
     * Só ligações, nunca uma cópia: o guia sai por módulos e é atualizado no mesmo local, por isso a
     * página institucional vem sempre ao lado do documento.
     */
    private const PRACTICE_GUIDE = [
        'title' => 'Guia de Apoio à Prática',
        'publisher' => 'EduQA, I. P.',
        'document_url' => 'https://eduqa.pt/wp-content/uploads/2026/12/Guia-de-Apoio-a-Pratica.pdf',
        'page_url' => 'https://eduqa.pt/revisao-do-regime-juridico-da-educacao-inclusiva-guia-de-apoio-a-pratica/',
    ];

    /** Os referenciais portugueses da educação inclusiva: só a eles o guia diz respeito. */
    private const PRACTICE_GUIDE_FRAMEWORKS = ['pt-inclusive-education-2018', 'pt-inclusive-education-2027'];

    public function __construct(
        protected CurrentOrganization $currentOrganization,
        protected LegalFrameworkResolver $frameworks,
    ) {}

    public function index(): Response
    {
        $organization = $this->currentOrganization->get();
        $today = $organization->today();
        $framework = $this->frameworks->for($organization, $today);

        if (! $framework->hasLegalTaxonomy()) {
            return Inertia::render('measures-reference/Index', [
                'legalFramework' => null,
                'upcomingFramework' => null,
                'levels' => [],
                'adaptations' => [],
                'practiceGuide' => null,
            ]);
        }

        $upcoming = collect($this->frameworks->versionsFor($organization))
            ->filter(fn (InterventionLegalFramework $version): bool => $version->hasLegalTaxonomy()
                && $version->validFrom() !== null
                && $version->validFrom()->greaterThan($today))
            ->sortBy(fn (InterventionLegalFramework $version): string => $version->validFrom()?->toDateString() ?? '')
            ->first();

        return Inertia::render('measures-reference/Index', [
            'legalFramework' => [
                'code' => $framework->code(),
                'title' => $framework->title(),
                'legal_reference' => $framework->legalReference(),
                'wording' => $framework->wording(),
                'status' => $framework->status()->value,
                'valid_from' => $framework->validFrom()?->toDateString(),
                'valid_until' => $framework->validUntil()?->toDateString(),
                'sources' => $framework->officialSources(),
            ],
            'upcomingFramework' => $upcoming === null ? null : [
                'title' => $upcoming->title(),
                'wording' => $upcoming->wording(),
                'valid_from' => $upcoming->validFrom()?->toDateString(),
                'sources' => $upcoming->officialSources(),
            ],
            'practiceGuide' => in_array($framework->code(), self::PRACTICE_GUIDE_FRAMEWORKS, true) ? self::PRACTICE_GUIDE : null,
            'levels' => $framework->supportMeasureLevels(),
            'adaptations' => array_map(
                fn (array $adaptation): array => $adaptation + [
                    'list_label' => $this->listLabel($framework, $adaptation['value']),
                ],
                $framework->evaluationAdaptations(),
            ),
        ]);
    }

    /** A lista do artigo 28.º em que a adaptação está, quando a lei a nomeia. */
    private function listLabel(InterventionLegalFramework $framework, string $value): ?string
    {
        $reference = $framework->adaptationReferencesFor(EvaluationAdaptationCode::from($value))[0] ?? null;

        return $reference === null ? null : $framework->adaptationListLabel($reference);
    }
}
