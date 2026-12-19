<?php

namespace App\Http\Controllers;

use App\Models\Accompaniment;
use App\Models\SessionNotHeldReason;
use App\Models\User;
use App\Services\Accompaniment\AccompanimentOverview;
use App\Services\Accompaniment\AccompanimentSyntheses;
use App\Services\Accompaniment\DiaryTagLibrary;
use App\Services\Accompaniment\SynthesisIntervals;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Acompanhamento → Visão geral» (E13, incremento E; EE02, EE18; D10): a porta da
 * área. O dia dos apoios, o que ficou por registar, as próximas sessões, as
 * medidas a rever e os prazos de quem acompanha — e, para o responsável de uma
 * instituição que não acompanha ninguém, só o que gere.
 *
 * Só leitura: registar uma sessão a partir daqui usa as mesmas rotas do Diário
 * (`accompaniment.diary.sessions.*`), que só o AUTOR abre. Esta página não leva
 * `{student}` nem `{accompaniment}`; o que lê é do próprio utilizador
 * (AccompanimentOverview), e quem não tem nada recebe o estado vazio.
 *
 * O TÍTULO DA PÁGINA É GENÉRICO: o nome de um aluno nunca vai para o título.
 */
class AccompanimentOverviewController extends Controller
{
    public function __construct(
        protected CurrentOrganization $currentOrganization,
        protected AccompanimentOverview $overview,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Accompaniment::class);

        /** @var User $user */
        $user = $request->user();
        $organization = $this->currentOrganization->get();
        $now = CarbonImmutable::now($organization->timezone);

        return Inertia::render('accompaniment/Overview', $this->overview->for($user, $organization, $now) + [
            'reasons' => SessionNotHeldReason::options(),
            // As etiquetas do diário (decisão 4): o mesmo formulário do Diário.
            'diaryTags' => app(DiaryTagLibrary::class)->forPicker($user),
            'canCreate' => Gate::forUser($user)->allows('createOwn', [Accompaniment::class, $organization]),
            // «Consultar medidas e adaptações»: a consulta do referencial, que não depende de nenhum
            // aluno e vive fora desta área (módulo das Estratégias e Medidas, em todos os planos).
            'measuresReferenceHref' => route('measures-reference.index', absolute: false),
            // «Preparar síntese» (E13, decisão 1): os alunos que o próprio acompanha hoje e
            // os atalhos de intervalo. Gerar passa pela rota do aluno (404 a quem não o acompanha).
            'synthesisStudents' => app(AccompanimentSyntheses::class)->studentsFor($user),
            'synthesisPresets' => app(SynthesisIntervals::class)->presets($organization->today()),
            // Quem já não acompanha ninguém encontra os acompanhamentos terminados (e as suas
            // sínteses, só de leitura) a partir do estado vazio.
            'endedHref' => Accompaniment::query()->forProfessional($user)->ended()->exists()
                ? route('accompaniment.list', ['estado' => 'terminados'])
                : null,
            'area' => [
                'organization' => Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $organization]),
            ],
        ]);
    }
}
