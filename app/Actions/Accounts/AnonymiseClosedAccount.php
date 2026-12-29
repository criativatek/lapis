<?php

namespace App\Actions\Accounts;

use App\Actions\Accompaniments\EndAccompaniment;
use App\Actions\Collaboration\ErasePersonalCollaboration;
use App\Actions\Timetable\CloseMemberSupports;
use App\Actions\Usage\ForgetUsageData;
use App\Models\Accompaniment;
use App\Models\EnrollmentCharacterisation;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\Report;
use App\Models\ReportStatus;
use App\Models\ReportType;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Reporting\SealedReportContent;
use App\Support\Retention\ClosureRetention;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Carries out an account closure whose recovery window has run out.
 *
 * WHY THIS ANONYMISES INSTEAD OF DELETING — the schema decided it, not this
 * class. There are 34 `ON DELETE RESTRICT` foreign keys into `users` (every
 * `created_by`, `confirmed_by`, `reviewed_by`, `activated_by`…) and 40 into
 * `organizations`. Most decisively, `audit_events.causer_id` is RESTRICT across
 * every organization — and `RequestPersonalAccountClosure` itself records
 * `account.closure_requested` with that person as the causer. **Asking to close
 * an account writes the very row that makes hard-deleting it impossible.**
 *
 * That is not an accident to work around. `AdminAccountController::destroy`
 * already refuses to delete an account that has data and says why, and its
 * docblock states the principle plainly: deleting history to make a delete
 * succeed «is not on the table (§22.4, §31)». `DeleteUserAccount` therefore
 * only ever worked on an account that never became anything, which is why it is
 * not the executor here.
 *
 * SO THE IDENTITY GOES AND THE ROWS STAY. The schema already put the personal
 * data in a few named places — `users` for the teacher, `student_identities`
 * (encrypted `display_name` and `school_number`) for the student, with
 * `students` holding only a pseudonym. Emptying those is what erasure means
 * here: a classification, a record or a report survives, and no longer relates
 * to an identifiable person.
 *
 * WHAT IT NEVER TOUCHES: an institutional organization. Closure is refused
 * upfront to anyone who owns one (`RequestPersonalAccountClosure`), so at this
 * point the person can only be a member — and a member's departure must not
 * take a school's classes, students or assessments with it. Their membership is
 * left in place on purpose: the account can no longer authenticate, and
 * removing the row would orphan `class_teachers` (also RESTRICT) for teaching
 * that really happened.
 *
 * ORDER MATTERS, AND IT IS: files first (their paths live on the rows about to
 * go), then the database in one transaction. A crash between the two leaves
 * orphaned rows pointing at deleted files, which the next run finishes off —
 * the reverse would leave files nobody can find again.
 */
class AnonymiseClosedAccount
{
    /** Where a student photo's path is rooted. Same disk StudentPhotoService writes to. */
    protected const PHOTO_DISK = 'local';

    /** O que fica no lugar da justificação de um acréscimo de melhoria do Ensino Superior. */
    public const ERASED_HIGHER_EDUCATION_JUSTIFICATION = '[removido]';

    /**
     * O que fica no lugar de um texto livre sobre um aluno numa coluna obrigatória (`NOT NULL`):
     * o comentário interno de um elemento de avaliação, a descrição de um registo e o motivo de
     * uma exceção de aplicabilidade. Nas colunas cifradas escreve-se cifrado.
     */
    public const ERASED_TEXT = '[removido]';

    /**
     * Os motivos de um estado de resultado que são códigos da aplicação, e não texto do professor
     * (p. ex. `InstrumentCompleteness::BONUS_NOT_AWARDED`): ficam, porque o motor lê-os.
     */
    protected const MACHINE_STATE_REASON_PREFIX = 'lapis:';

    public function __construct(
        protected ClosureRetention $retention,
        protected CurrentOrganization $currentOrganization,
        protected AuditLog $audit,
        protected ForgetUsageData $forgetUsage,
        protected EndAccompaniment $endAccompaniments,
        protected CloseMemberSupports $closeSupports,
    ) {}

    /**
     * True when this account is closed, out of its window, and not yet done.
     *
     * The window question is delegated to `ClosureRetention`, which is the same
     * authority `DeletionEligibility` and the banners already use. A second
     * opinion here — comparing `scheduled_deletion_at` directly — would be a
     * second definition of «recoverable», and the two would disagree the first
     * time somebody changed the policy.
     */
    public function isDue(User $user, ?CarbonInterface $now = null): bool
    {
        $now ??= now();

        if ($user->closure_requested_at === null || $user->anonymized_at !== null) {
            return false;
        }

        return ! $this->retention->isPersonalAccountRecoverable($user->closure_requested_at, $now);
    }

    /**
     * @return array<string, int> what was removed, for the audit trail — counts only
     */
    public function execute(User $user): array
    {
        $personal = $user->ownedOrganizations()
            ->where('type', OrganizationType::Personal)
            ->first();

        $removed = [
            'student_identities' => 0,
            'organization_identities' => 0,
            'photos' => 0,
            'passkeys' => 0,
            'sessions' => 0,
            'ai_personal_connections' => 0,
            'usage_events' => 0,
            'timetable_activity_sessions' => 0,
            'timetable_activities' => 0,
            'supports_closed' => 0,
            'support_texts' => 0,
            'lesson_reminders' => 0,
            'classroom_settings' => 0,
            'classroom_items' => 0,
            'accompaniments_ended' => 0,
            'accompaniment_texts' => 0,
            'diary_tag_texts' => 0,
            'diary_tag_preferences' => 0,
            'pedagogical_resource_texts' => 0,
            'pedagogical_resource_favourites' => 0,
            'accompaniment_measure_texts' => 0,
            'accompaniment_synthesis_texts' => 0,
            'pedagogical_profiles' => 0,
            'student_notebook_entries' => 0,
            'student_merge_identities' => 0,
            'higher_education_improvement_texts' => 0,
            'higher_education_score_event_texts' => 0,
            'higher_education_grid_comments' => 0,
            'instrument_student_comments' => 0,
            'item_score_reasons' => 0,
            'applicability_reasons' => 0,
            'classification_notes' => 0,
            'enrollment_notes' => 0,
            'subject_participation_notes' => 0,
            'external_subject_result_notes' => 0,
            'evidence_record_texts' => 0,
            'self_assessment_reflections' => 0,
            'self_assessment_text_answers' => 0,
            'enrollment_characterisation_texts' => 0,
            'characterisation_revision_texts' => 0,
            'class_measure_texts' => 0,
            'report_texts' => 0,
        ];

        // ---- Files first: their paths are attributes of rows about to go. ----
        if ($personal !== null) {
            $removed['photos'] = $this->deleteStudentPhotos($personal);
        }

        DB::transaction(function () use ($user, $personal, &$removed): void {
            if ($personal !== null) {
                // EXPLICITLY SCOPED, and it has to be. This command closes
                // accounts across every organization on the platform, not just
                // the one resolved as "current" — often none is resolved at
                // all, since ExecuteAccountClosures is a console command. The
                // global scope on StudentIdentity would otherwise throw
                // (no tenant resolved) or, worse, silently filter by the wrong
                // organization if one happened to be. withoutGlobalScope makes
                // that explicit instead of accidental, and the manual
                // `where('organization_id', ...)` below is what actually keeps
                // this targeted at $personal and nobody else — the isolation
                // test in ExecuteAccountClosuresTest caught exactly this, one
                // closure taking a stranger's students with it.
                $removed['student_identities'] = StudentIdentity::withoutGlobalScope('organization')
                    ->where('organization_id', $personal->getKey())
                    ->delete();

                $removed['organization_identities'] = DB::table('organization_identities')
                    ->where('organization_id', $personal->getKey())
                    ->delete();

                // The workspace keeps existing (40 RESTRICT keys point at it),
                // but stops naming anybody.
                $personal->forceFill(['name' => __('Organização encerrada')])->save();
            }

            $removed['passkeys'] = DB::table('passkeys')->where('user_id', $user->getKey())->delete();
            $removed['sessions'] = DB::table('sessions')->where('user_id', $user->getKey())->delete();

            // As ligações pessoais de IA (ADR-0024): a chave e o rasto saem com a identidade.
            $removed['ai_personal_connections'] = DB::table('ai_personal_connections')->where('user_id', $user->getKey())->delete();

            // Métricas de utilização (docs/usage-insights.md): eventos, agregados
            // e datas de primeira observação saem com a identidade.
            $removed['usage_events'] = $this->forgetUsage->forUser($user);

            // Os registos por sessão das «outras atividades» (0.170.0) são
            // texto que o professor escreveu: saem com a identidade, ANTES das
            // atividades (a FK é `nullOnDelete`, e apagar a atividade primeiro
            // deixava as sessões órfãs, com o texto, numa conta anonimizada).
            // Nunca a tabela `sessions` do Laravel: esta tem outro nome.
            //
            // EXCEÇÃO (E13, D8): uma sessão COM PARTICIPANTES é história do
            // acompanhamento de alunos e nunca se apaga com a conta do autor
            // (a chave dos participantes é RESTRICT). Numa instituição fica
            // tal como está, com a autoria; na conta pessoal perde os textos
            // (sumário, próximos passos e observações individuais) e fica só o
            // esqueleto — a mesma regra dos acompanhamentos.
            $removed['support_texts'] = $this->eraseSupportTexts($user, $personal);

            // Uma observação de um objetivo (E13, EE10) que aponte para uma sessão que vai
            // sair perde só a referência (a chave é RESTRICT): a observação é do objetivo.
            DB::table('student_goal_observations')
                ->whereIn('timetable_activity_session_id', DB::table('timetable_activity_sessions')
                    ->where('user_id', $user->getKey())
                    ->whereNotIn('id', DB::table('timetable_activity_session_participants')->select('timetable_activity_session_id'))
                    ->select('id'))
                ->update(['timetable_activity_session_id' => null]);

            $removed['timetable_activity_sessions'] = DB::table('timetable_activity_sessions')
                ->where('user_id', $user->getKey())
                ->whereNotIn('id', DB::table('timetable_activity_session_participants')->select('timetable_activity_session_id'))
                ->delete();

            // Os apoios com alunos numa instituição fecham (a vigência acaba) e
            // ficam, para as sessões que guardam continuarem identificáveis.
            $removed['supports_closed'] = $this->closeSupports->forMember($user);

            // As atividades não letivas são configuração pessoal do horário
            // (0.168.0), sem história a proteger: saem com a identidade, em vez
            // de ficarem penduradas numa conta anonimizada. Os apoios com
            // alunos de uma instituição são a exceção, acima.
            $removed['timetable_activities'] = DB::table('timetable_activities')
                ->where('user_id', $user->getKey())
                ->where(fn ($query) => $query
                    ->whereNotIn('id', DB::table('timetable_activity_participants')->select('timetable_activity_id'))
                    ->when($personal !== null, fn ($inner) => $inner->orWhere('organization_id', $personal?->getKey())))
                ->delete();

            // Os lembretes pessoais das aulas (issue #76) são notas de trabalho
            // que só o próprio lia: saem com a identidade, em TODAS as
            // organizações (uma conta anonimizada não fica com texto que mais
            // ninguém pode ver).
            $removed['lesson_reminders'] = DB::table('lesson_reminders')
                ->where('user_id', $user->getKey())
                ->delete();

            // A Sala de Aula (opção C): as preferências e os itens — frases próprias, atividades,
            // leitura e mensagem de fecho — são textos e configuração do próprio, guardados na
            // conta e não numa organização. Saem com a identidade; nunca entraram nas cópias.
            $removed['classroom_settings'] = DB::table('classroom_settings')
                ->where('user_id', $user->getKey())
                ->delete();
            $removed['classroom_items'] = DB::table('classroom_items')
                ->where('user_id', $user->getKey())
                ->delete();

            // OS ACOMPANHAMENTOS (E13). Os da conta pessoal perdem o texto (finalidade
            // e informação partilhada) com o resto do que o professor escreveu; os
            // que o profissional tinha numa INSTITUIÇÃO terminam e ficam como história
            // dela, com a autoria — nunca se apagam, e nenhum aluno fica acompanhado
            // por uma conta que já não autentica. Em ambos os casos terminam.
            if ($personal !== null) {
                $removed['accompaniment_texts'] = DB::table('accompaniments')
                    ->where('organization_id', $personal->getKey())
                    ->where(fn ($query) => $query->whereNotNull('purpose')->orWhereNotNull('shared_note'))
                    ->update(['purpose' => null, 'shared_note' => null]);
            }

            // OS OBJETIVOS INDIVIDUAIS (E13, EE10). Na conta pessoal perdem os textos —
            // descrição, situação inicial, resultado, estratégias, critérios, notas das
            // observações e fundamentos das revisões — e a partilha; fica o esqueleto (área,
            // datas, estado, níveis), como nos acompanhamentos e no diário. Numa instituição
            // ficam como estão, com a autoria: são história do aluno na organização.
            if ($personal !== null) {
                $removed['goal_texts'] = $this->eraseGoalTexts($personal);
            }

            // O DIÁRIO COM ETIQUETAS (decisão 4 do contributo 1). As etiquetas pessoais da conta
            // pessoal perdem o texto (nome e frase) e ficam arquivadas — as sessões continuam a
            // apontar para elas, como esqueleto; as apreciações saem com os outros textos das
            // sessões (eraseSupportTexts). As favoritas e escondidas são configuração pessoal:
            // saem em TODAS as organizações. Numa instituição as etiquetas ficam como estão,
            // com as sessões que as usaram.
            if ($personal !== null) {
                $removed['diary_tag_texts'] = DB::table('diary_tags')
                    ->where('organization_id', $personal->getKey())
                    ->where('user_id', $user->getKey())
                    ->update(['label' => null, 'default_sentence' => null, 'archived_at' => now()]);
            }

            $removed['diary_tag_preferences'] = DB::table('diary_tag_preferences')
                ->where('user_id', $user->getKey())
                ->delete();

            // O BANCO DE RECURSOS E ESTRATÉGIAS (EE17, §10.24). Os recursos da conta pessoal perdem
            // o texto (título, descrição, ligação, fonte, licença e etiquetas) e ficam arquivados —
            // as referências nos objetivos e nas sessões continuam a apontar para eles, como
            // esqueleto. Os favoritos são configuração pessoal: saem em TODAS as organizações.
            // Numa instituição os recursos ficam como estão, com a autoria (e a partilha que o
            // autor escolheu): podem estar referidos em objetivos de alunos dessa organização.
            if ($personal !== null) {
                $resources = DB::table('pedagogical_resources')
                    ->where('organization_id', $personal->getKey())
                    ->where('user_id', $user->getKey())
                    ->pluck('id');

                if ($resources->isNotEmpty()) {
                    DB::table('pedagogical_resource_tags')->whereIn('pedagogical_resource_id', $resources)->delete();
                    $removed['pedagogical_resource_texts'] = DB::table('pedagogical_resources')
                        ->whereIn('id', $resources)
                        ->update([
                            'title' => null, 'description' => null, 'url' => null, 'source' => null, 'licence_note' => null,
                            'shared_at' => null, 'archived_at' => now(),
                        ]);
                }
            }

            $removed['pedagogical_resource_favourites'] = DB::table('pedagogical_resource_favourites')
                ->where('user_id', $user->getKey())
                ->delete();

            // AS MEDIDAS ANCORADAS NO ALUNO (E13, incremento F) da conta pessoal perdem o
            // texto como o resto do acompanhamento: motivo, estratégia, objetivo,
            // descrição, frequência, indicador, contexto e as notas das revisões. Ficam
            // os códigos, as datas, o enquadramento legal e as decisões; o título passa
            // à designação do tipo. As de uma INSTITUIÇÃO ficam como história dela.
            if ($personal !== null) {
                $removed['accompaniment_measure_texts'] = $this->eraseAnchoredMeasureTexts($personal);
            }

            // AS NOTAS DAS EXCEÇÕES À APLICAÇÃO DE ADAPTAÇÕES (EE06) da conta pessoal saem: texto
            // livre sobre um aluno. Fica o valor escolhido, já sem pessoa identificável. As de uma
            // INSTITUIÇÃO ficam como história dela.
            if ($personal !== null) {
                $removed['adaptation_exception_notes'] = DB::table('assessment_adaptation_exceptions')
                    ->where('organization_id', $personal->getKey())
                    ->whereNotNull('note')
                    ->update(['note' => null]);
            }

            // AS SÍNTESES DE AVALIAÇÃO (E13, decisão 1) da conta pessoal perdem o texto como o
            // resto do acompanhamento: as secções dos rascunhos e, nas finalizadas, o documento
            // congelado — fica o esqueleto (o tipo, o intervalo, as datas e os títulos das
            // secções), com o hash recalculado sobre ele para o documento continuar íntegro.
            // As de uma INSTITUIÇÃO ficam como história dela.
            if ($personal !== null) {
                $removed['accompaniment_synthesis_texts'] = $this->eraseSynthesisTexts($personal);
            }

            // OS OUTROS RELATÓRIOS da conta pessoal (de aluno, de turma, de registos, de
            // transição…) perdem o conteúdo pela mesma regra das sínteses: as secções, as
            // respostas do professor e, nos finalizados, o documento congelado — que guarda o
            // aluno e a lista da turma como estavam identificados. O título passa à designação
            // do tipo: o de um relatório de aluno nasce com o nome dele. As de uma INSTITUIÇÃO
            // ficam como história dela.
            if ($personal !== null) {
                $removed['report_texts'] = $this->eraseReportTexts($personal);
            }

            // O TEXTO LIVRE DA AVALIAÇÃO E DOS REGISTOS sobre cada aluno, na conta pessoal: as
            // observações internas dos elementos de avaliação, os motivos escritos dos estados de
            // resultado e das exceções de aplicabilidade, as notas das classificações e das
            // inscrições, as notas das disciplinas não frequentadas e dos resultados externos, as
            // descrições dos registos, as reflexões e respostas abertas das autoavaliações, a
            // caracterização de cada aluno (com os valores anteriores das revisões) e os textos das
            // medidas de turma dirigidas a alunos. Ficam as linhas — classificações, pontuações,
            // registos, estados, datas e decisões —, já sem pessoa identificável. Numa INSTITUIÇÃO
            // ficam como estão, com a autoria: são história do aluno na organização.
            if ($personal !== null) {
                foreach ($this->eraseAssessmentTexts($personal) as $key => $count) {
                    $removed[$key] = $count;
                }

                foreach ($this->eraseStudentRecordTexts($personal) as $key => $count) {
                    $removed[$key] = $count;
                }

                $removed['class_measure_texts'] = $this->eraseClassMeasureTexts($personal);
            }

            // O PERFIL PEDAGÓGICO DOS ALUNOS (E13, decisão 5) da conta pessoal sai com a identidade:
            // é o estado atual do que se sabe do aluno (interesses, potencialidades, atividades
            // extraescolares), sem história a proteger, e numa conta anonimizada mais ninguém o lê.
            // As atividades primeiro (a chave para o perfil é RESTRICT). Numa INSTITUIÇÃO o perfil
            // é da organização e de quem trabalha hoje com o aluno: fica como está.
            if ($personal !== null) {
                $profiles = DB::table('student_pedagogical_profiles')->where('organization_id', $personal->getKey())->select('id');
                DB::table('student_external_activities')->whereIn('student_pedagogical_profile_id', $profiles)->delete();
                $removed['pedagogical_profiles'] = DB::table('student_pedagogical_profiles')
                    ->where('organization_id', $personal->getKey())
                    ->delete();
            }

            // A CADERNETA PEDAGÓGICA (§10.22) da conta pessoal sai com a identidade, como o perfil:
            // só o próprio a escreveu e lia, e numa conta anonimizada mais ninguém a lê (eliminadas
            // incluídas). Numa INSTITUIÇÃO os registos ficam, com a autoria: os partilhados
            // continuam a servir a quem trabalha hoje com o aluno.
            if ($personal !== null) {
                $removed['student_notebook_entries'] = DB::table('student_notebook_entries')
                    ->where('organization_id', $personal->getKey())
                    ->delete();
            }

            // A UNIFICAÇÃO DE ALUNOS (§10.25): o rasto fica (ulid e pseudónimo absorvidos, manifesto de ids),
            // mas os valores de identidade que a unificação descartou — nome, n.º de processo, data de
            // nascimento, ficheiro da fotografia — são identificação como qualquer outra e saem com ela,
            // na conta pessoal. Numa INSTITUIÇÃO ficam, cifrados, para o suporte poder reverter.
            if ($personal !== null) {
                $removed['student_merge_identities'] = DB::table('student_merges')
                    ->where('organization_id', $personal->getKey())
                    ->whereNotNull('discarded_identity')
                    ->update(['discarded_identity' => null]);
            }

            // O ENSINO SUPERIOR (B-1) da conta pessoal perde os textos livres que o docente
            // escreveu sobre um estudante: a justificação de cada acréscimo de melhoria e a
            // justificação e o motivo de cada linha do histórico das classificações. Ficam as
            // notas, as faltas, os exames, os valores dos acréscimos e o histórico (valores,
            // estados, autor e data) — o esqueleto, como nos acompanhamentos e nos objetivos.
            if ($personal !== null) {
                foreach ($this->eraseHigherEducationTexts($personal) as $key => $count) {
                    $removed[$key] = $count;
                }
            }

            // OS PEDIDOS DE COLABORAÇÃO (E14) da conta pessoal perdem o texto como o resto do
            // acompanhamento: o destinatário de fora, a finalidade, as observações, as
            // estratégias já tentadas e as notas dos eventos. Fica o esqueleto (tipo, datas,
            // estado, a sequência dos eventos). Numa INSTITUIÇÃO ficam como estão, com a
            // autoria: são a história da articulação na organização.
            if ($personal !== null) {
                $removed['collaboration_request_texts'] = $this->eraseCollaborationRequestTexts($personal);
            }

            // A COLABORAÇÃO DIRETA ENTRE CONTAS PESSOAIS: as relações terminam, os convites e os
            // bloqueios saem, e nos pedidos diretos sai o texto que esta pessoa escreveu — a
            // outra parte fica com o esqueleto, com o seu próprio texto e com «Conta encerrada».
            foreach (app(ErasePersonalCollaboration::class)->for($user) as $key => $count) {
                $removed['personal_collaboration_'.$key] = $count;
            }

            $removed['accompaniments_ended'] = $this->endOpenAccompaniments($user);

            $this->stripIdentity($user);
        });

        // After the writes, so a failure above leaves no event claiming success.
        // No name, no email, no student data — counts and an id, which is what
        // an audit trail needs to show this ran without keeping what it removed.
        $this->recordExecution($user, $personal, $removed);

        return $removed;
    }

    /**
     * Elimina os textos das sínteses de avaliação da conta pessoal. Pela tabela, sem o
     * modelo: uma síntese finalizada recusa qualquer escrita pelo modelo (é o que a
     * protege), e o encerramento da conta é a única exceção, decidida pelo titular.
     */
    protected function eraseSynthesisTexts(Organization $personal): int
    {
        return $this->eraseReportContent(DB::table('reports')
            ->where('organization_id', $personal->getKey())
            ->where('type', ReportType::AccompanimentSynthesis->value)
            ->get(['id', 'type', 'status', 'document']));
    }

    /**
     * Elimina o conteúdo de todos os outros relatórios da conta pessoal, pela mesma regra
     * (e pela tabela, pela mesma razão) das sínteses.
     */
    protected function eraseReportTexts(Organization $personal): int
    {
        return $this->eraseReportContent(DB::table('reports')
            ->where('organization_id', $personal->getKey())
            ->where('type', '!=', ReportType::AccompanimentSynthesis->value)
            ->get(['id', 'type', 'status', 'document']));
    }

    /**
     * Deixa cada relatório só com o esqueleto: as secções sem texto, sem dados e sem fontes;
     * as respostas do professor vazias; o título com a designação do tipo; e, num finalizado,
     * o documento congelado reduzido ao tipo, ao intervalo, às datas e aos títulos das secções
     * — com o hash recalculado sobre ele, para o documento continuar íntegro. Devolve quantos
     * relatórios ficaram sem conteúdo.
     *
     * @param  Collection<int, \stdClass>  $reports  linhas de `reports` com id, type, status e document
     */
    protected function eraseReportContent(Collection $reports): int
    {
        if ($reports->isEmpty()) {
            return 0;
        }

        DB::table('report_sections')
            ->whereIn('report_id', $reports->pluck('id'))
            ->update(['body' => null, 'generated_body' => null, 'data' => null, 'sources' => null, 'edited' => false]);

        foreach ($reports as $report) {
            // O título de um relatório de aluno nasce com o nome dele (CreateReport::defaultTitle).
            $title = ReportType::tryFrom((string) $report->type)?->label() ?? 'Relatório';
            $changes = ['title' => $title, 'teacher_input' => null];

            if ($report->status === ReportStatus::Finalized->value && $report->document !== null) {
                // O documento guarda-se cifrado (SealedReportContent): lê-se em claro para
                // tirar o esqueleto, e o esqueleto escreve-se cifrado também.
                $document = SealedReportContent::openJson($report->document) ?? [];
                $skeleton = [
                    'version' => $document['version'] ?? Report::CURRENT_DOCUMENT_VERSION,
                    'finalized_at' => $document['finalized_at'] ?? null,
                    'erased' => true,
                    'report' => ['title' => $title] + array_intersect_key((array) ($document['report'] ?? []), array_flip(['ulid', 'type', 'type_label', 'scope_kind', 'scope_label', 'starts_on', 'ends_on', 'created_at'])),
                    'sections' => array_values(array_map(
                        fn (mixed $section): array => array_intersect_key((array) $section, array_flip(['key', 'heading', 'position'])),
                        (array) ($document['sections'] ?? []),
                    )),
                ];

                $changes['document'] = SealedReportContent::sealJson($skeleton);
                $changes['document_hash'] = Report::hashFor($skeleton);
            }

            DB::table('reports')->where('id', $report->id)->update($changes);
        }

        return $reports->count();
    }

    protected function eraseAnchoredMeasureTexts(Organization $personal): int
    {
        return $this->eraseInterventionTexts(DB::table('interventions')
            ->where('organization_id', $personal->getKey())
            ->whereNull('class_id')
            ->whereNotNull('accompaniment_id')
            ->pluck('id'));
    }

    /**
     * As medidas de turma dirigidas a um aluno ou a um grupo de alunos da conta pessoal perdem o
     * texto como as ancoradas. As dirigidas à turma inteira ficam, como os sumários e o caderno
     * da turma: não são sobre um aluno.
     */
    protected function eraseClassMeasureTexts(Organization $personal): int
    {
        return $this->eraseInterventionTexts(DB::table('interventions')
            ->where('organization_id', $personal->getKey())
            ->whereNotNull('class_id')
            ->whereIn('target_type', ['student', 'group'])
            ->pluck('id'));
    }

    /**
     * Os textos de cada medida e as notas das suas revisões. Ficam os códigos, as datas, o
     * enquadramento legal e as decisões; o título passa à designação do tipo.
     *
     * @param  Collection<int, mixed>  $ids
     */
    protected function eraseInterventionTexts(Collection $ids): int
    {
        if ($ids->isEmpty()) {
            return 0;
        }

        DB::table('intervention_reviews')->whereIn('intervention_id', $ids)->whereNotNull('notes')->update(['notes' => null]);

        $erased = [
            'motive_label' => null,
            'strategy_label' => null,
            'objective' => null,
            'description' => null,
            'frequency' => null,
            'tracking_indicator' => null,
            'application_context' => null,
            'class_guidance' => null,
            'curricular_changes' => null,
            'curricular_expectations' => null,
            'curricular_assessment' => null,
        ];

        $count = 0;

        // O título fica com o nome do tipo de medida (o texto do catálogo, nunca o do
        // profissional). Como a coluna é cifrada, escreve-se já cifrado, linha a linha:
        // um COALESCE em SQL deixaria o texto em claro numa coluna que só se lê cifrada.
        foreach ($ids->chunk(200) as $chunk) {
            $labels = DB::table('interventions')->whereIn('id', $chunk)->pluck('intervention_type_label', 'id');

            foreach ($chunk as $id) {
                $title = (string) ($labels[$id] ?? '');
                $count += DB::table('interventions')->where('id', $id)->update($erased + [
                    'title' => Crypt::encryptString($title === '' ? 'Medida' : $title),
                ]);
            }
        }

        return $count;
    }

    /**
     * O texto livre da avaliação de cada aluno da conta pessoal. As colunas obrigatórias
     * passam ao marcador (cifrado onde a coluna se lê cifrada); as facultativas ficam vazias.
     * Pela tabela, sem os modelos: uma classificação confirmada recusa escritas pelo modelo,
     * e o encerramento da conta é a única exceção, decidida pelo titular.
     *
     * @return array{instrument_student_comments: int, item_score_reasons: int, applicability_reasons: int, classification_notes: int, enrollment_notes: int, subject_participation_notes: int, external_subject_result_notes: int}
     */
    protected function eraseAssessmentTexts(Organization $personal): array
    {
        $organizationId = $personal->getKey();

        // As observações internas do professor sobre um aluno num elemento de avaliação.
        $comments = DB::table('instrument_student_comments')
            ->where('organization_id', $organizationId)
            ->update(['body' => Crypt::encryptString(self::ERASED_TEXT)]);

        // «Faltou: estava doente» — o motivo escrito de um estado de resultado. Os códigos
        // da aplicação ficam (o motor lê-os); o estado e a pontuação ficam sempre.
        $reasons = DB::table('student_item_scores')
            ->where('organization_id', $organizationId)
            ->whereNotNull('state_reason')
            ->where('state_reason', 'not like', self::MACHINE_STATE_REASON_PREFIX.'%')
            ->update(['state_reason' => null]);

        // A justificação de incluir ou excluir um aluno de um elemento (obrigatória): fica a decisão.
        $applicability = DB::table('enrollment_instrument_applicability')
            ->where('organization_id', $organizationId)
            ->update(['reason' => self::ERASED_TEXT]);

        // A fundamentação de uma decisão diferente da proposta e a nota de uma retificação.
        // Ficam os valores, os estados, o código do motivo da retificação e as cadeias.
        $classifications = DB::table('classifications')
            ->where('organization_id', $organizationId)
            ->where(fn ($query) => $query->whereNotNull('override_reason')->orWhereNotNull('rectification_note'))
            ->update(['override_reason' => null, 'rectification_note' => null]);

        // As notas de uma inscrição: entrada tardia, importação e autorização de avaliação tardia.
        $enrollments = DB::table('enrollments')
            ->where('organization_id', $organizationId)
            ->where(fn ($query) => $query->whereNotNull('late_entry_note')->orWhereNotNull('import_note')->orWhereNotNull('late_assessment_reason'))
            ->update(['late_entry_note' => null, 'import_note' => null, 'late_assessment_reason' => null]);

        $participations = DB::table('subject_participations')
            ->where('organization_id', $organizationId)
            ->whereNotNull('note')
            ->update(['note' => null]);

        $externalResults = DB::table('external_subject_results')
            ->where('organization_id', $organizationId)
            ->whereNotNull('note')
            ->update(['note' => null]);

        return [
            'instrument_student_comments' => $comments,
            'item_score_reasons' => $reasons,
            'applicability_reasons' => $applicability,
            'classification_notes' => $classifications,
            'enrollment_notes' => $enrollments,
            'subject_participation_notes' => $participations,
            'external_subject_result_notes' => $externalResults,
        ];
    }

    /**
     * Os registos, as autoavaliações e a caracterização de cada aluno da conta pessoal: sai o
     * texto, ficam as linhas (os registos eliminados incluídos — também guardam texto).
     *
     * @return array{evidence_record_texts: int, self_assessment_reflections: int, self_assessment_text_answers: int, enrollment_characterisation_texts: int, characterisation_revision_texts: int}
     */
    protected function eraseStudentRecordTexts(Organization $personal): array
    {
        $organizationId = $personal->getKey();

        // A descrição é obrigatória e lê-se cifrada: passa ao marcador, também cifrado. Só nos
        // registos de um aluno: uma nota da turma (sem inscrição) fica, como os sumários.
        $records = DB::table('evidence_records')
            ->where('organization_id', $organizationId)
            ->whereNotNull('enrollment_id')
            ->update(['description' => Crypt::encryptString(self::ERASED_TEXT)]);

        $selfAssessments = DB::table('self_assessments')->where('organization_id', $organizationId)->select('id');

        $reflections = DB::table('self_assessments')
            ->where('organization_id', $organizationId)
            ->whereNotNull('reflection')
            ->update(['reflection' => null]);

        $answers = DB::table('self_assessment_responses')
            ->whereIn('self_assessment_id', $selfAssessments)
            ->whereNotNull('text_value')
            ->update(['text_value' => null]);

        $characterisations = DB::table('enrollment_characterisations')
            ->where('organization_id', $organizationId)
            ->update([
                'summary' => null, 'strengths' => null, 'interests' => null,
                'needs' => null, 'barriers' => null, 'participation' => null,
            ]);

        // Os valores anteriores de cada revisão são o mesmo texto, de antes: ficam as secções
        // que mudaram, cada uma sem valor. Obrigatório e cifrado (`encrypted:array`), por isso
        // escreve-se cifrado, linha a linha. As revisões da caracterização da TURMA ficam, como
        // ela: não são sobre um aluno.
        $revisions = 0;

        DB::table('characterisation_revisions')
            ->where('organization_id', $organizationId)
            ->where('characterisable_type', EnrollmentCharacterisation::class)
            ->select(['id', 'changed_sections'])
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$revisions): void {
                foreach ($rows as $row) {
                    $sections = array_filter(
                        (array) json_decode((string) $row->changed_sections, true),
                        fn (mixed $section): bool => is_string($section) && $section !== '',
                    );

                    $revisions += DB::table('characterisation_revisions')->where('id', $row->id)->update([
                        'previous_values' => Crypt::encryptString((string) json_encode(array_fill_keys(array_values($sections), null))),
                    ]);
                }
            });

        return [
            'evidence_record_texts' => $records,
            'self_assessment_reflections' => $reflections,
            'self_assessment_text_answers' => $answers,
            'enrollment_characterisation_texts' => $characterisations,
            'characterisation_revision_texts' => $revisions,
        ];
    }

    /**
     * Elimina os textos livres do Ensino Superior da conta pessoal. Pela tabela, sem os
     * modelos: o histórico das classificações recusa qualquer escrita pelo modelo (é o que
     * o protege), e o encerramento da conta é a única exceção, decidida pelo titular.
     *
     * A justificação de um acréscimo é obrigatória (`NOT NULL`) e lê-se cifrada, por isso
     * passa a um marcador fixo, também cifrado — nunca texto em claro numa coluna cifrada.
     * No histórico as duas colunas aceitam `null` e ficam vazias.
     *
     * @return array{higher_education_grid_comments: int, higher_education_correction_texts: int, higher_education_improvement_texts: int, higher_education_score_event_texts: int}
     */
    protected function eraseHigherEducationTexts(Organization $personal): array
    {
        $improvements = DB::table('higher_education_improvements')
            ->where('organization_id', $personal->getKey())
            ->update(['justification' => Crypt::encryptString(self::ERASED_HIGHER_EDUCATION_JUSTIFICATION)]);

        $events = DB::table('higher_education_score_events')
            ->where('organization_id', $personal->getKey())
            ->where(fn ($query) => $query->whereNotNull('justification')->orWhereNotNull('reason'))
            ->update(['justification' => null, 'reason' => null]);

        // As retificações guardam o nome e o número anteriores: saem os valores e o motivo, fica a linha.
        $corrections = DB::table('higher_education_corrections')
            ->where('organization_id', $personal->getKey())
            ->where(fn ($query) => $query->whereNotNull('previous')->orWhereNotNull('new')->orWhereNotNull('reason'))
            ->update(['previous' => null, 'new' => null, 'reason' => null]);

        $comments = DB::table('higher_education_grid_students')
            ->where('organization_id', $personal->getKey())
            ->whereNotNull('comment')
            ->update(['comment' => null]);

        return [
            'higher_education_grid_comments' => $comments,
            'higher_education_correction_texts' => $corrections,
            'higher_education_improvement_texts' => $improvements,
            'higher_education_score_event_texts' => $events,
        ];
    }

    /**
     * Elimina os textos dos pedidos de colaboração da conta pessoal (e as notas dos seus
     * eventos). Devolve quantos pedidos ficaram sem texto.
     */
    protected function eraseCollaborationRequestTexts(Organization $personal): int
    {
        $requestIds = DB::table('collaboration_requests')->where('organization_id', $personal->getKey())->pluck('id')->all();

        if ($requestIds === []) {
            return 0;
        }

        DB::table('collaboration_request_events')->whereIn('collaboration_request_id', $requestIds)->update(['note' => null]);

        return DB::table('collaboration_requests')->whereIn('id', $requestIds)->update([
            'external_recipient' => null,
            'purpose' => null,
            'observations' => null,
            'strategies_tried' => null,
            'kind_other' => null,
        ]);
    }

    /**
     * Elimina os textos dos objetivos individuais da conta pessoal (e das suas
     * observações e revisões). Devolve quantos objetivos ficaram sem texto.
     */
    protected function eraseGoalTexts(Organization $personal): int
    {
        $goalIds = DB::table('student_goals')->where('organization_id', $personal->getKey())->pluck('id')->all();

        if ($goalIds === []) {
            return 0;
        }

        DB::table('student_goal_observations')->whereIn('student_goal_id', $goalIds)->update(['note' => null]);
        DB::table('student_goal_reviews')->whereIn('student_goal_id', $goalIds)->update(['grounds' => null]);

        return DB::table('student_goals')->whereIn('id', $goalIds)->update([
            'description' => null,
            'initial_situation' => null,
            'expected_outcome' => null,
            'strategies' => null,
            'monitoring_criteria' => null,
            'indicator_unit' => null,
            'share_with_class_teachers' => false,
        ]);
    }

    /**
     * Elimina os textos das sessões com participantes que o utilizador escreveu
     * na sua conta pessoal. As de uma instituição ficam como estão.
     */
    protected function eraseSupportTexts(User $user, ?Organization $personal): int
    {
        if ($personal === null) {
            return 0;
        }

        $sessionIds = DB::table('timetable_activity_sessions')
            ->where('user_id', $user->getKey())
            ->where('organization_id', $personal->getKey())
            ->whereIn('id', DB::table('timetable_activity_session_participants')->select('timetable_activity_session_id'))
            ->pluck('id')
            ->all();

        if ($sessionIds === []) {
            return 0;
        }

        DB::table('timetable_activity_session_participants')
            ->whereIn('timetable_activity_session_id', $sessionIds)
            ->update(['observation' => null, 'appraisal' => null, 'share_with_class_teachers' => false]);

        return DB::table('timetable_activity_sessions')
            ->whereIn('id', $sessionIds)
            ->update(['summary' => null, 'next_steps' => null, 'share_next_steps' => false]);
    }

    /**
     * Termina todos os acompanhamentos por terminar do utilizador, em TODAS as
     * organizações, cada um sob a sua (a auditoria precisa do tenant). Sem
     * causador: nenhuma pessoa o fez, foi o encerramento.
     */
    protected function endOpenAccompaniments(User $user): int
    {
        $ended = 0;

        Accompaniment::withoutGlobalScope('organization')
            ->where('user_id', $user->getKey())
            ->whereNull('ended_at')
            ->get()
            ->groupBy('organization_id')
            ->each(function ($accompaniments, $organizationId) use (&$ended): void {
                $organization = Organization::query()->findOrFail($organizationId);

                $this->currentOrganization->runFor($organization, function () use ($accompaniments, &$ended): void {
                    foreach ($accompaniments as $accompaniment) {
                        $this->endAccompaniments->end($accompaniment, null, 'account_closed');
                        $ended++;
                    }
                });
            });

        return $ended;
    }

    /**
     * Everything on `users` that identifies a person, plus everything that
     * could still authenticate as one.
     *
     * An anonymised account that can still log in is not anonymised, it is
     * disguised. The password is overwritten with a value that is not a valid
     * hash, so `Hash::check()` cannot match it for any input rather than merely
     * being unlikely to; `deactivated_at` then makes `EnsureUserIsActive` refuse
     * the session even if some future flow skipped the password entirely.
     */
    protected function stripIdentity(User $user): void
    {
        $user->forceFill([
            'name' => __('Conta encerrada'),
            // Unique index, so it needs a value that cannot collide and cannot
            // be walked back to the original.
            'email' => 'anonimizado-'.Str::lower(Str::ulid()).'@invalido.local',
            'email_verified_at' => null,
            'password' => 'anonymised-no-login-'.Str::random(32),
            'remember_token' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'deactivated_at' => now(),
            'anonymized_at' => now(),
            'teaching_levels' => null,
            'teaching_levels_prompt' => false,
            'last_teaching_context' => null,
            'lapis_presence' => null,
        ])->save();
    }

    /**
     * The photo files of a personal organization's students.
     *
     * Scoped by `organization_id` in the query itself, for the same reason the
     * delete above is: no tenant is necessarily resolved here (console
     * command, arbitrary target organization), so `withoutGlobalScope` plus an
     * explicit filter is what keeps this targeted rather than throwing or
     * drifting to whatever tenant happens to be resolved.
     */
    protected function deleteStudentPhotos(Organization $personal): int
    {
        $paths = StudentIdentity::withoutGlobalScope('organization')
            ->where('organization_id', $personal->getKey())
            ->whereNotNull('photo_path')
            ->pluck('photo_path')
            ->all();

        $deleted = 0;

        foreach ($paths as $path) {
            // A file already gone is not a failure — this must be safe to
            // re-run. A file that refuses to go is logged and does not abort
            // the closure: leaving the account identifiable because one photo
            // was locked would be the worse outcome.
            try {
                if (Storage::disk(self::PHOTO_DISK)->delete($path)) {
                    $deleted++;
                }
            } catch (\Throwable $exception) {
                Log::warning('Foto de aluno não pôde ser removida no encerramento da conta.', [
                    'path' => $path,
                    'organization_id' => $personal->getKey(),
                ]);
            }
        }

        return $deleted;
    }

    /**
     * @param  array<string, int>  $removed
     */
    protected function recordExecution(User $user, ?Organization $personal, array $removed): void
    {
        $write = fn () => $this->audit->record(
            event: 'account.closure_executed',
            subject: $user,
            // No causer: nobody did this, a schedule did. Attributing it to the
            // person being anonymised would be both false and a way of keeping
            // their id in one more place.
            causer: null,
            summary: __('Encerramento executado: identidade removida e credenciais revogadas.'),
            properties: $removed,
        );

        if ($personal !== null) {
            $this->currentOrganization->runFor($personal, $write);

            return;
        }

        $write();
    }
}
