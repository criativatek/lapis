<?php

namespace App\Actions\Accounts;

use App\Actions\Accompaniments\EndAccompaniment;
use App\Actions\Collaboration\ErasePersonalCollaboration;
use App\Actions\Sharing\CrossAccountShares;
use App\Actions\Timetable\CloseMemberSupports;
use App\Actions\Usage\ForgetUsageData;
use App\Models\Accompaniment;
use App\Models\DescriptorDimension;
use App\Models\EnrollmentCharacterisation;
use App\Models\LearningKind;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\Report;
use App\Models\ReportStatus;
use App\Models\ReportType;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Services\Assessment\InstrumentCompleteness;
use App\Services\Audit\AuditLog;
use App\Support\Accounts\ClosureFileFailure;
use App\Support\Accounts\ClosureFileFailureReason;
use App\Support\Export\EvaluationSheetExportStorage;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Reporting\SealedReportContent;
use App\Support\Retention\ClosureRetention;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToDeleteFile;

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
 * `students` holding only a pseudonym. Emptying those, and removing the
 * individual free texts listed in docs/account-closure.md, is what this does:
 * a classification, a record or a report survives under the pseudonym. Frozen
 * documents generated earlier and the audit trail follow their own rules.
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
     * Os motivos de um estado de resultado que são códigos de máquina do motor, e não texto do
     * professor: ficam, porque o motor lê-os. Lista exata, nunca um padrão.
     */
    protected const MACHINE_STATE_REASONS = [InstrumentCompleteness::BONUS_NOT_AWARDED];

    /** Relatórios por bloco: um documento congelado pode ser grande. */
    protected const REPORT_CHUNK = 50;

    /**
     * O nome que fica no lugar do de um aluno numa pré-visualização de impacto confirmada
     * (mudança de perfil ou reassociação de domínios). É o mesmo texto que essa leitura já
     * mostra para um aluno sem identidade, por isso uma pré-visualização reduzida continua a
     * ler-se como as outras.
     */
    public const ERASED_STUDENT_NAME = '(sem identidade)';

    /** As chaves de uma pauta guardada que não falam de nenhum aluno nem de quem a guardou. */
    protected const SHEET_SKELETON_KEYS = ['version', 'scope', 'class', 'period', 'moment', 'domains', 'scale', 'interval'];

    /**
     * As chaves de uma fotografia estatística (intercalar, ou a leitura de um momento) que não
     * falam de nenhum aluno: a identificação da turma e do período, a escala, os domínios e os
     * números da turma — contagens e médias, sem linhas por aluno.
     */
    protected const STATISTICS_SKELETON_KEYS = [
        'version', 'reference_date', 'captured_at', 'class', 'period', 'scale', 'domains',
        'summary', 'evolution', 'assigned_distribution', 'distribution', 'domain_statistics',
    ];

    /** As chaves da síntese do ano de um momento que não falam de nenhum aluno. */
    protected const SYNTHESIS_SKELETON_KEYS = ['version', 'weights_declared', 'units', 'domains'];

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
     *
     * @throws ClosureFilesRemain when a file of the personal organization could not be removed:
     *                            nothing in the database changed and the account stays due
     */
    public function execute(User $user): array
    {
        $personal = $user->ownedOrganizations()
            ->where('type', OrganizationType::Personal)
            ->whereNull('sandbox_of_user_id')
            ->first();
        // A organização de ensaio (`PilotSandbox`) só tem dados fictícios, mas pode ter texto que a
        // pessoa escreveu: os seus textos, documentos e ficheiros saem também.
        $sandbox = $user->ownedOrganizations()->whereNotNull('sandbox_of_user_id')->first();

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
            'evidence_material_labels' => 0,
            'characterisation_source_measure_texts' => 0,
            'evaluation_sheet_files' => 0,
            'evaluation_sheet_payloads' => 0,
            'interim_assessment_snapshots' => 0,
            'assessment_moment_documents' => 0,
            'profile_migration_previews' => 0,
            'domain_reassociation_previews' => 0,
            'assessment_moment_reasons' => 0,
            'profile_migration_reasons' => 0,
            'domain_reassociation_reasons' => 0,
        ];

        // ---- Files first: their paths are attributes of rows about to go. ----
        $sheetFilesGone = [];

        if ($personal !== null) {
            $photos = $this->deleteStudentPhotos($personal);
            $sheetFiles = $this->deleteEvaluationSheetFiles($personal);
            $removed['photos'] = $photos['deleted'];
            $sheetFilesGone = $sheetFiles['gone'];
            $removed['evaluation_sheet_files'] = count($sheetFilesGone);

            // UM FICHEIRO QUE NÃO SAIU TRAVA ESTA CONTA, nesta passagem. A transação esquece os
            // caminhos (as identidades saem, e com elas o caminho de cada fotografia) e marca a
            // conta como anonimizada — e `retention:execute` não volta a uma conta anonimizada.
            // Avançar deixaria o ficheiro no disco sem nada que apontasse para ele. Parar aqui,
            // antes de qualquer escrita, deixa a conta devida: a passagem seguinte volta a
            // tentar, e os ficheiros que já saíram não contam como falha da segunda vez.
            if ($photos['failed'] > 0 || $sheetFiles['failed'] > 0) {
                throw new ClosureFilesRemain($photos['failed'], $sheetFiles['failed'], [...$photos['failures'], ...$sheetFiles['failures']]);
            }
        }

        $sandboxFilesGone = [];

        if ($sandbox !== null) {
            $files = $this->deleteEvaluationSheetFiles($sandbox);
            $sandboxFilesGone = $files['gone'];
            $removed['evaluation_sheet_files'] += count($sandboxFilesGone);

            if ($files['failed'] > 0) {
                throw new ClosureFilesRemain(0, $files['failed'], $files['failures']);
            }
        }

        DB::transaction(function () use ($user, $personal, $sandbox, $sheetFilesGone, $sandboxFilesGone, &$removed): void {
            // O que o professor escreveu sai das DUAS organizações pessoais: a real e, se a houver, a
            // de ensaio (`PilotSandbox`). A real fica por último, para as contagens serem as dela.
            $workspaces = array_values(array_filter([$sandbox, $personal]));

            foreach ($workspaces as $workspace) {
                // EXPLICITLY SCOPED, and it has to be. This command closes
                // accounts across every organization on the platform, not just
                // the one resolved as "current" — often none is resolved at
                // all, since ExecuteAccountClosures is a console command. The
                // global scope on StudentIdentity would otherwise throw
                // (no tenant resolved) or, worse, silently filter by the wrong
                // organization if one happened to be. withoutGlobalScope makes
                // that explicit instead of accidental, and the manual
                // `where('organization_id', ...)` below is what actually keeps
                // this targeted at $workspace and nobody else — the isolation
                // test in ExecuteAccountClosuresTest caught exactly this, one
                // closure taking a stranger's students with it.
                $removed['student_identities'] = StudentIdentity::withoutGlobalScope('organization')
                    ->where('organization_id', $workspace->getKey())
                    ->delete();

                $removed['organization_identities'] = DB::table('organization_identities')
                    ->where('organization_id', $workspace->getKey())
                    ->delete();

                // The workspace keeps existing (40 RESTRICT keys point at it),
                // but stops naming anybody.
                $workspace->forceFill(['name' => __('Organização encerrada')])->save();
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
            foreach ($workspaces as $workspace) {
                $removed['support_texts'] = $this->eraseSupportTexts($user, $workspace);
            }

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
                    ->when($workspaces !== [], fn ($inner) => $inner->orWhereIn('organization_id', array_map(fn (Organization $workspace) => $workspace->getKey(), $workspaces))))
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
            foreach ($workspaces as $workspace) {
                $removed['accompaniment_texts'] = DB::table('accompaniments')
                    ->where('organization_id', $workspace->getKey())
                    ->where(fn ($query) => $query->whereNotNull('purpose')->orWhereNotNull('shared_note'))
                    ->update(['purpose' => null, 'shared_note' => null]);
            }

            // OS OBJETIVOS INDIVIDUAIS (E13, EE10). Na conta pessoal perdem os textos —
            // descrição, situação inicial, resultado, estratégias, critérios, notas das
            // observações e fundamentos das revisões — e a partilha; fica o esqueleto (área,
            // datas, estado, níveis), como nos acompanhamentos e no diário. Numa instituição
            // ficam como estão, com a autoria: são história do aluno na organização.
            foreach ($workspaces as $workspace) {
                $removed['goal_texts'] = $this->eraseGoalTexts($workspace);
            }

            // O DIÁRIO COM ETIQUETAS (decisão 4 do contributo 1). As etiquetas pessoais da conta
            // pessoal perdem o texto (nome e frase) e ficam arquivadas — as sessões continuam a
            // apontar para elas, como esqueleto; as apreciações saem com os outros textos das
            // sessões (eraseSupportTexts). As favoritas e escondidas são configuração pessoal:
            // saem em TODAS as organizações. Numa instituição as etiquetas ficam como estão,
            // com as sessões que as usaram.
            foreach ($workspaces as $workspace) {
                $removed['diary_tag_texts'] = DB::table('diary_tags')
                    ->where('organization_id', $workspace->getKey())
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
            foreach ($workspaces as $workspace) {
                $resources = DB::table('pedagogical_resources')
                    ->where('organization_id', $workspace->getKey())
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

            // A BIBLIOTECA PESSOAL DE DESCRITORES (P8.2). Na conta pessoal sai inteira: nada aponta
            // para um descritor (escolhê-lo copia o texto para a observação, que segue o seu próprio
            // destino), e o texto é do professor. Numa instituição fica como está, com a partilha
            // que o autor escolheu, como os recursos da biblioteca.
            foreach ($workspaces as $workspace) {
                $removed['descriptors'] = DB::table('report_library_entries')
                    ->where('organization_id', $workspace->getKey())
                    ->where('user_id', $user->getKey())
                    ->whereIn('kind', DescriptorDimension::kinds())
                    ->delete();
            }

            // A BIBLIOTECA PESSOAL DE APRENDIZAGENS, como a dos descritores: na conta pessoal sai
            // inteira (com as outras designações, em cascata). As associações às questões ficam, com a
            // designação do dia em que foram feitas (`entry_label_snapshot`) e a entrada a NULL: seguem
            // o destino dos elementos de avaliação e não têm dados de alunos.
            foreach ($workspaces as $workspace) {
                $removed['learnings'] = DB::table('report_library_entries')
                    ->where('organization_id', $workspace->getKey())
                    ->where('user_id', $user->getKey())
                    ->whereIn('kind', LearningKind::kinds())
                    ->delete();
            }

            // AS MEDIDAS ANCORADAS NO ALUNO (E13, incremento F) da conta pessoal perdem o
            // texto como o resto do acompanhamento: motivo, estratégia, objetivo,
            // descrição, frequência, indicador, contexto e as notas das revisões. Ficam
            // os códigos, as datas, o enquadramento legal e as decisões; o título passa
            // à designação do tipo. As de uma INSTITUIÇÃO ficam como história dela.
            foreach ($workspaces as $workspace) {
                $removed['accompaniment_measure_texts'] = $this->eraseAnchoredMeasureTexts($workspace);
            }

            // AS NOTAS DAS EXCEÇÕES À APLICAÇÃO DE ADAPTAÇÕES (EE06) da conta pessoal saem: texto
            // livre sobre um aluno. Fica o valor escolhido, já sem pessoa identificável. As de uma
            // INSTITUIÇÃO ficam como história dela.
            foreach ($workspaces as $workspace) {
                $removed['adaptation_exception_notes'] = DB::table('assessment_adaptation_exceptions')
                    ->where('organization_id', $workspace->getKey())
                    ->whereNotNull('note')
                    ->update(['note' => null]);
            }

            // AS SÍNTESES DE AVALIAÇÃO (E13, decisão 1) da conta pessoal perdem o texto como o
            // resto do acompanhamento: as secções dos rascunhos e, nas finalizadas, o documento
            // congelado — fica o esqueleto (o tipo, o intervalo, as datas e os títulos das
            // secções), com o hash recalculado sobre ele para o documento continuar íntegro.
            // As de uma INSTITUIÇÃO ficam como história dela. Corre dentro de eraseIndividualTexts,
            // logo abaixo.
            //
            // OS TEXTOS LIVRES INDIVIDUAIS da conta pessoal (eraseIndividualTexts): as sínteses, o
            // conteúdo de todos os outros relatórios, pela mesma regra, e o texto livre da avaliação, dos
            // registos, das autoavaliações, da caracterização e das medidas dirigidas a alunos.
            // Ficam as linhas — classificações, pontuações, registos, estados, datas e decisões.
            // Numa INSTITUIÇÃO ficam como estão, com a autoria: são história da organização.
            foreach ($workspaces as $workspace) {
                foreach ($this->eraseIndividualTexts($workspace) as $key => $count) {
                    $removed[$key] = $count;
                }
            }

            // OS DOCUMENTOS CONGELADOS da conta pessoal que copiam o nome dos alunos: as pautas
            // guardadas (e o ficheiro de cada exportação, já removido acima), as avaliações
            // intercalares, as leituras dos momentos de consolidação e as pré-visualizações de
            // impacto das mudanças de perfil. Ficam as linhas e os números da turma; saem as
            // linhas por aluno, os nomes e os textos do professor. Fora de eraseIndividualTexts
            // de propósito: não altera o âmbito de `lapis:closure-texts-backfill`.
            foreach ($workspaces as $workspace) {
                foreach ($this->eraseFrozenDocuments($workspace, [...$sheetFilesGone, ...$sandboxFilesGone]) as $key => $count) {
                    $removed[$key] = $count;
                }
            }

            // O PERFIL PEDAGÓGICO DOS ALUNOS (E13, decisão 5) da conta pessoal sai com a identidade:
            // é o estado atual do que se sabe do aluno (interesses, potencialidades, atividades
            // extraescolares), sem história a proteger, e numa conta anonimizada mais ninguém o lê.
            // As atividades primeiro (a chave para o perfil é RESTRICT). Numa INSTITUIÇÃO o perfil
            // é da organização e de quem trabalha hoje com o aluno: fica como está.
            foreach ($workspaces as $workspace) {
                $profiles = DB::table('student_pedagogical_profiles')->where('organization_id', $workspace->getKey())->select('id');
                DB::table('student_external_activities')->whereIn('student_pedagogical_profile_id', $profiles)->delete();
                $removed['pedagogical_profiles'] = DB::table('student_pedagogical_profiles')
                    ->where('organization_id', $workspace->getKey())
                    ->delete();
            }

            // A CADERNETA PEDAGÓGICA (§10.22) da conta pessoal sai com a identidade, como o perfil:
            // só o próprio a escreveu e lia, e numa conta anonimizada mais ninguém a lê (eliminadas
            // incluídas). Numa INSTITUIÇÃO os registos ficam, com a autoria: os partilhados
            // continuam a servir a quem trabalha hoje com o aluno.
            foreach ($workspaces as $workspace) {
                $removed['student_notebook_entries'] = DB::table('student_notebook_entries')
                    ->where('organization_id', $workspace->getKey())
                    ->delete();
            }

            // A UNIFICAÇÃO DE ALUNOS (§10.25): o rasto fica (ulid e pseudónimo absorvidos, manifesto de ids),
            // mas os valores de identidade que a unificação descartou — nome, n.º de processo, data de
            // nascimento, ficheiro da fotografia — são identificação como qualquer outra e saem com ela,
            // na conta pessoal. Numa INSTITUIÇÃO ficam, cifrados, para o suporte poder reverter.
            foreach ($workspaces as $workspace) {
                $removed['student_merge_identities'] = DB::table('student_merges')
                    ->where('organization_id', $workspace->getKey())
                    ->whereNotNull('discarded_identity')
                    ->update(['discarded_identity' => null]);
            }

            // O ENSINO SUPERIOR (B-1) da conta pessoal perde os textos livres que o docente
            // escreveu sobre um estudante: a justificação de cada acréscimo de melhoria e a
            // justificação e o motivo de cada linha do histórico das classificações. Ficam as
            // notas, as faltas, os exames, os valores dos acréscimos e o histórico (valores,
            // estados, autor e data) — o esqueleto, como nos acompanhamentos e nos objetivos.
            foreach ($workspaces as $workspace) {
                foreach ($this->eraseHigherEducationTexts($workspace) as $key => $count) {
                    $removed[$key] = $count;
                }
            }

            // OS PEDIDOS DE COLABORAÇÃO (E14) da conta pessoal perdem o texto como o resto do
            // acompanhamento: o destinatário de fora, a finalidade, as observações, as
            // estratégias já tentadas e as notas dos eventos. Fica o esqueleto (tipo, datas,
            // estado, a sequência dos eventos). Numa INSTITUIÇÃO ficam como estão, com a
            // autoria: são a história da articulação na organização.
            foreach ($workspaces as $workspace) {
                $removed['collaboration_request_texts'] = $this->eraseCollaborationRequestTexts($workspace);
            }

            // A COLABORAÇÃO DIRETA ENTRE CONTAS PESSOAIS: as relações terminam, os convites e os
            // bloqueios saem, e nos pedidos diretos sai o texto que esta pessoa escreveu — a
            // outra parte fica com o esqueleto, com o seu próprio texto e com «Conta encerrada».
            foreach (app(ErasePersonalCollaboration::class)->for($user) as $key => $count) {
                $removed['personal_collaboration_'.$key] = $count;
            }

            // A PARTILHA DE MATERIAIS ENTRE CONTAS: as partilhas que enviou terminam e perdem a
            // fotografia, o endereço, o índice cego e a mensagem; nas que recebeu e aceitou sai o
            // mesmo. As que esperam a sua resposta seguem a rotina diária. As cópias já feitas são
            // elementos de quem as fez e ficam.
            foreach (app(CrossAccountShares::class)->eraseFor($user) as $key => $count) {
                $removed['material_shares_'.$key] = $count;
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
     * Os textos livres individuais que o encerramento retira da conta pessoal: as sínteses de
     * avaliação, o conteúdo dos outros relatórios (desde a 0.335.14) e o texto livre da
     * avaliação, dos registos, das autoavaliações, da caracterização e das medidas dirigidas a
     * alunos.
     *
     * PÚBLICO, porque `lapis:closure-texts-backfill` aplica estes mesmos passos às contas
     * encerradas antes desta versão. Quem chama abre a transação. IDEMPOTENTE: o que já foi
     * retirado não se reescreve nem se conta, por isso uma segunda passagem devolve zeros.
     *
     * @return array<string, int>
     */
    public function eraseIndividualTexts(Organization $personal): array
    {
        return [
            'accompaniment_synthesis_texts' => $this->eraseSynthesisTexts($personal),
            'report_texts' => $this->eraseReportTexts($personal),
            ...$this->eraseAssessmentTexts($personal),
            ...$this->eraseStudentRecordTexts($personal),
            'class_measure_texts' => $this->eraseClassMeasureTexts($personal),
        ];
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
            ->where('type', ReportType::AccompanimentSynthesis->value));
    }

    /**
     * Elimina o conteúdo de todos os outros relatórios da conta pessoal, pela mesma regra
     * (e pela tabela, pela mesma razão) das sínteses.
     */
    protected function eraseReportTexts(Organization $personal): int
    {
        return $this->eraseReportContent(DB::table('reports')
            ->where('organization_id', $personal->getKey())
            ->where('type', '!=', ReportType::AccompanimentSynthesis->value));
    }

    /**
     * Deixa cada relatório só com o esqueleto: as secções sem texto, sem dados e sem fontes;
     * as respostas do professor vazias; o título com a designação do tipo; e, num finalizado,
     * o documento congelado reduzido ao tipo, ao intervalo, às datas e aos títulos das secções
     * — com o hash recalculado sobre ele, para o documento continuar íntegro. Por blocos (os
     * documentos podem ser grandes) e só onde ainda há alguma coisa a retirar. Devolve
     * quantos relatórios mudaram.
     */
    protected function eraseReportContent(Builder $reports): int
    {
        $count = 0;

        $reports->select(['id', 'type', 'status', 'title', 'teacher_input', 'document'])
            ->orderBy('id')
            ->chunkById(self::REPORT_CHUNK, function (Collection $rows) use (&$count): void {
                $withSections = DB::table('report_sections')
                    ->whereIn('report_id', $rows->pluck('id'))
                    ->where(fn ($query) => $query->whereNotNull('body')->orWhereNotNull('generated_body')
                        ->orWhereNotNull('data')->orWhereNotNull('sources')->orWhere('edited', true))
                    ->distinct()
                    ->pluck('report_id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();

                if ($withSections !== []) {
                    DB::table('report_sections')
                        ->whereIn('report_id', $withSections)
                        ->update(['body' => null, 'generated_body' => null, 'data' => null, 'sources' => null, 'edited' => false]);
                }

                foreach ($rows as $report) {
                    $changes = $this->reportSkeletonChanges($report);

                    if ($changes !== []) {
                        DB::table('reports')->where('id', $report->id)->update($changes);
                    }

                    if ($changes !== [] || in_array((int) $report->id, $withSections, true)) {
                        $count++;
                    }
                }
            });

        return $count;
    }

    /**
     * O que falta mudar numa linha de `reports` para ficar só com o esqueleto (vazio se nada).
     *
     * @return array<string, mixed>
     */
    protected function reportSkeletonChanges(\stdClass $report): array
    {
        // O título de um relatório de aluno nasce com o nome dele (CreateReport::defaultTitle).
        $title = ReportType::tryFrom((string) $report->type)?->label() ?? 'Relatório';
        $changes = [];

        if ($report->title !== $title) {
            $changes['title'] = $title;
        }

        if ($report->teacher_input !== null) {
            $changes['teacher_input'] = null;
        }

        if ($report->status !== ReportStatus::Finalized->value || $report->document === null) {
            return $changes;
        }

        // O documento guarda-se cifrado (SealedReportContent): lê-se em claro para tirar o
        // esqueleto, e o esqueleto escreve-se cifrado também. Um já reduzido fica como está.
        $document = SealedReportContent::openJson($report->document) ?? [];

        if (($document['erased'] ?? false) === true) {
            return $changes;
        }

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

        return $changes + [
            'document' => SealedReportContent::sealJson($skeleton),
            'document_hash' => Report::hashFor($skeleton),
        ];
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
     * enquadramento legal e as decisões; o título passa à designação do tipo. Uma medida já
     * sem texto, com esse título, não se reescreve nem se conta.
     *
     * @param  Collection<int, mixed>  $ids
     */
    protected function eraseInterventionTexts(Collection $ids): int
    {
        if ($ids->isEmpty()) {
            return 0;
        }

        // As medidas cujas revisões ainda têm notas contam como alteradas mesmo que o resto já
        // estivesse vazio (a mesma regra das secções dos relatórios).
        $withReviewNotes = DB::table('intervention_reviews')
            ->whereIn('intervention_id', $ids)
            ->whereNotNull('notes')
            ->distinct()
            ->pluck('intervention_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if ($withReviewNotes !== []) {
            DB::table('intervention_reviews')->whereIn('intervention_id', $withReviewNotes)->whereNotNull('notes')->update(['notes' => null]);
        }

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
            $rows = DB::table('interventions')
                ->whereIn('id', $chunk)
                ->get(['id', 'title', 'intervention_type_label', ...array_keys($erased)]);

            foreach ($rows as $row) {
                $label = (string) ($row->intervention_type_label ?? '');
                $title = $label === '' ? 'Medida' : $label;
                $hasText = collect(array_keys($erased))->contains(fn (string $column): bool => $row->{$column} !== null);

                if (! $hasText && $this->opensTo($row->title, $title)) {
                    $count += in_array((int) $row->id, $withReviewNotes, true) ? 1 : 0;

                    continue;
                }

                DB::table('interventions')->where('id', $row->id)->update($erased + [
                    'title' => Crypt::encryptString($title),
                ]);
                $count++;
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
        $comments = $this->sealErasedMarker('instrument_student_comments', 'body',
            fn (Builder $query) => $query->where('organization_id', $organizationId));

        // «Faltou: estava doente» — o motivo escrito de um estado de resultado. Os códigos de
        // máquina do motor ficam (lista exata: uma comparação por padrão, numa colação que
        // ignora acentos e maiúsculas, apanharia texto do professor); o estado e a pontuação
        // ficam sempre.
        $reasons = DB::table('student_item_scores')
            ->where('organization_id', $organizationId)
            ->whereNotNull('state_reason')
            ->whereNotIn('state_reason', self::MACHINE_STATE_REASONS)
            ->update(['state_reason' => null]);

        // A justificação de incluir ou excluir um aluno de um elemento (obrigatória): fica a decisão.
        $applicability = DB::table('enrollment_instrument_applicability')
            ->where('organization_id', $organizationId)
            ->where('reason', '!=', self::ERASED_TEXT)
            ->update(['reason' => self::ERASED_TEXT]);

        // A fundamentação de uma decisão diferente da proposta e a nota de uma retificação, em
        // todas as linhas da cadeia (as substituídas incluídas). Ficam os valores, os estados,
        // o código do motivo da retificação e as ligações entre linhas.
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
     * @return array{evidence_record_texts: int, evidence_material_labels: int, self_assessment_reflections: int, self_assessment_text_answers: int, enrollment_characterisation_texts: int, characterisation_revision_texts: int, characterisation_source_measure_texts: int}
     */
    protected function eraseStudentRecordTexts(Organization $personal): array
    {
        $organizationId = $personal->getKey();

        // A descrição é obrigatória e lê-se cifrada: passa ao marcador, também cifrado. Só nos
        // registos de um aluno: uma nota da turma (sem inscrição) fica, como os sumários.
        $studentRecords = fn (Builder $query) => $query->where('organization_id', $organizationId)->whereNotNull('enrollment_id');
        $records = $this->sealErasedMarker('evidence_records', 'description', $studentRecords);

        // O rótulo de um material acrescentado pelo professor (`custom:`) nesses registos é texto
        // dele, guardado com o registo; os do catálogo são texto da aplicação e ficam.
        $materials = $this->sealErasedMarker('evidence_record_materials', 'label',
            fn (Builder $query) => $query->where('organization_id', $organizationId)
                ->where('material_key', 'like', 'custom:%')
                ->whereIn('evidence_record_id', $studentRecords(DB::table('evidence_records'))->select('id')));

        $selfAssessments = DB::table('self_assessments')->where('organization_id', $organizationId)->select('id');

        $reflections = DB::table('self_assessments')
            ->where('organization_id', $organizationId)
            ->whereNotNull('reflection')
            ->update(['reflection' => null]);

        $answers = DB::table('self_assessment_responses')
            ->whereIn('self_assessment_id', $selfAssessments)
            ->whereNotNull('text_value')
            ->update(['text_value' => null]);

        $sections = ['summary', 'strengths', 'interests', 'needs', 'barriers', 'participation'];
        $characterisations = DB::table('enrollment_characterisations')
            ->where('organization_id', $organizationId)
            ->where(function ($query) use ($sections): void {
                foreach ($sections as $section) {
                    $query->orWhereNotNull($section);
                }
            })
            ->update(array_fill_keys($sections, null));

        // As medidas reconhecidas numa importação guardam o texto de origem tal como veio
        // (obrigatório, em claro) e as anotações por resolver: o texto passa ao marcador e as
        // anotações saem. Ficam o nível, o código e a confirmação.
        $sourceMeasures = DB::table('enrollment_characterisation_source_measures')
            ->where('organization_id', $organizationId)
            ->where(fn ($query) => $query->where('raw_token', '!=', self::ERASED_TEXT)->orWhereNotNull('unresolved_annotations'))
            ->update(['raw_token' => self::ERASED_TEXT, 'unresolved_annotations' => null]);

        // Os valores anteriores de cada revisão são o mesmo texto, de antes: ficam as secções
        // que mudaram, cada uma sem valor. Obrigatório e cifrado (`encrypted:array`), por isso
        // escreve-se cifrado, linha a linha. As revisões da caracterização da TURMA ficam, como
        // ela: não são sobre um aluno.
        $revisions = 0;

        DB::table('characterisation_revisions')
            ->where('organization_id', $organizationId)
            ->where('characterisable_type', EnrollmentCharacterisation::class)
            ->select(['id', 'changed_sections', 'previous_values'])
            ->orderBy('id')
            ->chunkById(200, function (Collection $rows) use (&$revisions): void {
                foreach ($rows as $row) {
                    $changed = array_filter(
                        (array) json_decode((string) $row->changed_sections, true),
                        fn (mixed $section): bool => is_string($section) && $section !== '',
                    );
                    $erased = (string) json_encode(array_fill_keys(array_values($changed), null));

                    if ($this->opensTo($row->previous_values, $erased)) {
                        continue;
                    }

                    $revisions += DB::table('characterisation_revisions')->where('id', $row->id)->update([
                        'previous_values' => Crypt::encryptString($erased),
                    ]);
                }
            });

        return [
            'evidence_record_texts' => $records,
            'evidence_material_labels' => $materials,
            'self_assessment_reflections' => $reflections,
            'self_assessment_text_answers' => $answers,
            'enrollment_characterisation_texts' => $characterisations,
            'characterisation_revision_texts' => $revisions,
            'characterisation_source_measure_texts' => $sourceMeasures,
        ];
    }

    /**
     * Põe o marcador, cifrado, numa coluna obrigatória e cifrada, nas linhas que `$scope`
     * escolher e que ainda não o tenham — uma segunda passagem não reescreve nem conta nada.
     * Por blocos; um valor que não abra com a chave desta instalação também é substituído.
     *
     * @param  \Closure(Builder): Builder  $scope
     */
    protected function sealErasedMarker(string $table, string $column, \Closure $scope): int
    {
        $changed = 0;

        $scope(DB::table($table))
            ->select(['id', $column])
            ->orderBy('id')
            ->chunkById(200, function (Collection $rows) use ($table, $column, &$changed): void {
                $ids = $rows->reject(fn (\stdClass $row): bool => $this->opensTo($row->{$column}, self::ERASED_TEXT))
                    ->pluck('id');

                if ($ids->isNotEmpty()) {
                    $changed += DB::table($table)->whereIn('id', $ids)->update([$column => Crypt::encryptString(self::ERASED_TEXT)]);
                }
            });

        return $changed;
    }

    /** Se o valor cifrado guardado abre e é exatamente `$expected`. */
    protected function opensTo(mixed $stored, string $expected): bool
    {
        if (! is_string($stored) || $stored === '') {
            return false;
        }

        try {
            return Crypt::decryptString($stored) === $expected;
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * Os documentos congelados da conta pessoal que copiam o nome dos alunos ficam só com o
     * esqueleto, e os motivos escritos pelo professor passam ao marcador.
     *
     * - PAUTAS GUARDADAS (`evaluation_sheet_exports`): ficam a turma, o período, o momento,
     *   os domínios, a escala e o intervalo; saem os alunos, os avisos (dizem o nome de cada
     *   um), o nome de quem a guardou e a leitura escrita no Inovar. `payload_hash` é
     *   recalculado sobre o esqueleto, como no documento de um relatório, para a pauta
     *   continuar íntegra. `warning_count` e `exported_with_warnings` ficam como estavam
     *   (contagens): deixam de corresponder a `payload.warnings`, que fica vazio. O ficheiro
     *   de uma exportação já foi removido antes da transação; aqui esquece-se o caminho das
     *   que constam de `$sheetFilesGone`.
     * - AVALIAÇÕES INTERCALARES: o mesmo para a fotografia (ficam os números da turma) e a
     *   nota do professor sai.
     * - MOMENTOS DE CONSOLIDAÇÃO: a leitura estatística e a síntese do ano, pela mesma regra;
     *   o motivo de uma retificação e o de uma anulação passam ao marcador (obrigatórios
     *   nesses estados, pelas restrições da tabela). A fundamentação (`basis`) fica como está:
     *   tem ulids, versões e hashes, e também os nomes do perfil, da escala e dos períodos —
     *   configuração, não alunos. Os hashes das pautas e das intercalares guardados nela
     *   deixam de coincidir com os recalculados aqui; nenhum leitor os compara.
     * - MUDANÇAS DE PERFIL E REASSOCIAÇÕES DE DOMÍNIOS: na pré-visualização de impacto
     *   confirmada, o nome de cada aluno passa a «(sem identidade)» (os valores ficam), e o
     *   motivo, obrigatório, passa ao marcador.
     *
     * OS TÍTULOS FICAM: `moment_label` e `payload.moment.label` de uma pauta, `label` de um
     * momento e `name` de uma intercalar. Escolhem-se dos títulos estruturais do ano (ou são
     * o texto curto que o professor deu ao momento) e são o que identifica cada registo na
     * lista da turma.
     *
     * Pela tabela, sem os modelos: as pautas e as fotografias recusam escritas pelo modelo
     * (é o que as protege), e o encerramento da conta é a única exceção, decidida pelo
     * titular. IDEMPOTENTE: um documento já reduzido ou um motivo já com o marcador não se
     * reescreve nem se conta.
     *
     * Âmbito: só o encerramento. `lapis:closure-texts-backfill` cobre apenas os textos de
     * eraseIndividualTexts.
     *
     * @param  list<int>  $sheetFilesGone
     * @return array{evaluation_sheet_payloads: int, interim_assessment_snapshots: int, assessment_moment_documents: int, profile_migration_previews: int, domain_reassociation_previews: int, assessment_moment_reasons: int, profile_migration_reasons: int, domain_reassociation_reasons: int}
     */
    public function eraseFrozenDocuments(Organization $personal, array $sheetFilesGone = []): array
    {
        $organizationId = $personal->getKey();

        if ($sheetFilesGone !== []) {
            DB::table('evaluation_sheet_exports')
                ->where('organization_id', $organizationId)
                ->whereIn('id', $sheetFilesGone)
                ->update(['file_path' => null, 'file_checksum' => null, 'original_extension' => null]);
        }

        $sheets = 0;

        DB::table('evaluation_sheet_exports')
            ->where('organization_id', $organizationId)
            ->select(['id', 'payload'])
            ->orderBy('id')
            ->chunkById(self::REPORT_CHUNK, function (Collection $rows) use (&$sheets): void {
                foreach ($rows as $row) {
                    $payload = $this->decodeDocument($row->payload);

                    if ($payload === null || ($payload['erased'] ?? false) === true) {
                        continue;
                    }

                    $skeleton = array_intersect_key($payload, array_flip(self::SHEET_SKELETON_KEYS)) + [
                        'author' => ['name' => __('Conta encerrada')],
                        'students' => [],
                        'warnings' => [],
                        'erased' => true,
                    ];

                    $sheets += DB::table('evaluation_sheet_exports')->where('id', $row->id)->update([
                        'payload' => $this->encodeDocument($skeleton),
                        'payload_hash' => CanonicalPayload::hash($skeleton),
                    ]);
                }
            });

        $interims = 0;

        DB::table('interim_assessments')
            ->where('organization_id', $organizationId)
            ->select(['id', 'snapshot', 'note'])
            ->orderBy('id')
            ->chunkById(self::REPORT_CHUNK, function (Collection $rows) use (&$interims): void {
                foreach ($rows as $row) {
                    $changes = $row->note !== null ? ['note' => null] : [];
                    $snapshot = $this->decodeDocument($row->snapshot);

                    if ($snapshot !== null && ($snapshot['erased'] ?? false) !== true) {
                        $skeleton = $this->statisticsSkeleton($snapshot);
                        $changes['snapshot'] = $this->encodeDocument($skeleton);
                        $changes['snapshot_hash'] = CanonicalPayload::hash($skeleton);
                    }

                    if ($changes !== []) {
                        $interims += DB::table('interim_assessments')->where('id', $row->id)->update($changes);
                    }
                }
            });

        $moments = 0;

        DB::table('assessment_moments')
            ->where('organization_id', $organizationId)
            ->where(fn ($query) => $query->whereNotNull('statistics')->orWhereNotNull('synthesis'))
            ->select(['id', 'statistics', 'synthesis'])
            ->orderBy('id')
            ->chunkById(self::REPORT_CHUNK, function (Collection $rows) use (&$moments): void {
                foreach ($rows as $row) {
                    $changes = [];
                    $statistics = $this->decodeDocument($row->statistics);
                    $synthesis = $this->decodeDocument($row->synthesis);

                    if ($statistics !== null && ($statistics['erased'] ?? false) !== true) {
                        $skeleton = $this->statisticsSkeleton($statistics);
                        $changes['statistics'] = $this->encodeDocument($skeleton);
                        $changes['statistics_hash'] = CanonicalPayload::hash($skeleton);
                    }

                    if ($synthesis !== null && ($synthesis['erased'] ?? false) !== true) {
                        $skeleton = array_intersect_key($synthesis, array_flip(self::SYNTHESIS_SKELETON_KEYS)) + ['students' => [], 'erased' => true];
                        $changes['synthesis'] = $this->encodeDocument($skeleton);
                        $changes['synthesis_hash'] = CanonicalPayload::hash($skeleton);
                    }

                    if ($changes !== []) {
                        $moments += DB::table('assessment_moments')->where('id', $row->id)->update($changes);
                    }
                }
            });

        return [
            'evaluation_sheet_payloads' => $sheets,
            'interim_assessment_snapshots' => $interims,
            'assessment_moment_documents' => $moments,
            'profile_migration_previews' => $this->eraseImpactPreviewNames('class_profile_migrations', $organizationId),
            'domain_reassociation_previews' => $this->eraseImpactPreviewNames('class_domain_reassociations', $organizationId),
            'assessment_moment_reasons' => $this->eraseMomentReasons($organizationId),
            'profile_migration_reasons' => DB::table('class_profile_migrations')
                ->where('organization_id', $organizationId)
                ->where('reason', '!=', self::ERASED_TEXT)
                ->update(['reason' => self::ERASED_TEXT]),
            'domain_reassociation_reasons' => DB::table('class_domain_reassociations')
                ->where('organization_id', $organizationId)
                ->where('reason', '!=', self::ERASED_TEXT)
                ->update(['reason' => self::ERASED_TEXT]),
        ];
    }

    /**
     * O motivo de uma retificação e o de uma anulação de um momento passam ao marcador, só
     * onde há texto: um motivo nulo fica nulo, porque as restrições da tabela ligam a sua
     * presença à versão e ao estado do momento. Devolve quantos momentos mudaram.
     */
    protected function eraseMomentReasons(int|string $organizationId): int
    {
        $changed = [];

        foreach (['rectification_reason', 'annulment_reason'] as $column) {
            $ids = DB::table('assessment_moments')
                ->where('organization_id', $organizationId)
                ->whereNotNull($column)
                ->where($column, '!=', self::ERASED_TEXT)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            if ($ids !== []) {
                DB::table('assessment_moments')->whereIn('id', $ids)->update([$column => self::ERASED_TEXT]);
                $changed = [...$changed, ...$ids];
            }
        }

        return count(array_unique($changed));
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    protected function statisticsSkeleton(array $document): array
    {
        return array_intersect_key($document, array_flip(self::STATISTICS_SKELETON_KEYS)) + ['students' => [], 'erased' => true];
    }

    /**
     * O nome de cada aluno numa pré-visualização de impacto confirmada passa ao marcador; os
     * valores, os períodos e as contagens ficam. Uma pré-visualização sem nomes a retirar não
     * se reescreve nem se conta.
     */
    protected function eraseImpactPreviewNames(string $table, int|string $organizationId): int
    {
        $changed = 0;

        DB::table($table)
            ->where('organization_id', $organizationId)
            ->select(['id', 'impact_preview'])
            ->orderBy('id')
            ->chunkById(self::REPORT_CHUNK, function (Collection $rows) use ($table, &$changed): void {
                foreach ($rows as $row) {
                    $preview = $this->decodeDocument($row->impact_preview);

                    if ($preview === null || ! is_array($preview['rows'] ?? null)) {
                        continue;
                    }

                    $touched = false;

                    foreach ($preview['rows'] as $index => $previewRow) {
                        if (is_array($previewRow) && array_key_exists('name', $previewRow) && $previewRow['name'] !== self::ERASED_STUDENT_NAME) {
                            $preview['rows'][$index]['name'] = self::ERASED_STUDENT_NAME;
                            $touched = true;
                        }
                    }

                    if ($touched) {
                        $changed += DB::table($table)->where('id', $row->id)->update(['impact_preview' => $this->encodeDocument($preview)]);
                    }
                }
            });

        return $changed;
    }

    /**
     * Um documento JSON guardado, lido como array; null se a coluna estiver vazia ou não for
     * um objeto (nesse caso não se lhe mexe).
     *
     * @return array<string, mixed>|null
     */
    protected function decodeDocument(mixed $stored): ?array
    {
        if (! is_string($stored) || $stored === '') {
            return null;
        }

        $decoded = json_decode($stored, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** @param  array<string, mixed>  $document */
    protected function encodeDocument(array $document): string
    {
        return (string) json_encode($document, JSON_THROW_ON_ERROR);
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
     *
     * A file already gone is not a failure — this must be safe to re-run. A
     * file that refuses to go is logged (ids only) and counted in `failed`;
     * `execute()` then stops this account before the transaction, so the path
     * is not forgotten and the next run tries again.
     *
     * @return array{deleted: int, failed: int, failures: list<ClosureFileFailure>}
     */
    protected function deleteStudentPhotos(Organization $personal): array
    {
        $photos = StudentIdentity::withoutGlobalScope('organization')
            ->where('organization_id', $personal->getKey())
            ->whereNotNull('photo_path')
            ->where('photo_path', '!=', '')
            ->get(['id', 'photo_path']);

        $deleted = 0;
        $failed = 0;
        $failures = [];

        foreach ($photos as $photo) {
            $failure = $this->deleteFile(self::PHOTO_DISK, (string) $photo->photo_path);

            if ($failure === null) {
                $deleted++;

                continue;
            }

            $failed++;
            $failures[] = new ClosureFileFailure(ClosureFileFailure::KIND_STUDENT_PHOTO, (int) $photo->getKey(), self::PHOTO_DISK, $failure['reason'], $failure['error_class']);
            Log::warning('Foto de aluno não pôde ser removida no encerramento da conta.', [
                'student_identity_id' => (int) $photo->getKey(),
                'organization_id' => $personal->getKey(),
                'error' => $failure['error'],
                'reason' => $failure['reason']->value,
            ]);
        }

        return ['deleted' => $deleted, 'failed' => $failed, 'failures' => $failures];
    }

    /**
     * Os ficheiros das pautas exportadas da conta pessoal (a grelha do Inovar preenchida, que
     * lista os alunos pelo nome). Devolve os ids das pautas cujo ficheiro já não existe — as
     * que o perderam agora e as que já o tinham perdido —, para a transação esquecer o
     * caminho, e quantos recusaram sair. Pela mesma regra das fotografias: um ficheiro já
     * ausente não é falha; um que recusa sair fica registado (só ids) e trava esta conta
     * nesta passagem (`execute()`).
     *
     * @return array{gone: list<int>, failed: int, failures: list<ClosureFileFailure>}
     */
    protected function deleteEvaluationSheetFiles(Organization $personal): array
    {
        $files = DB::table('evaluation_sheet_exports')
            ->where('organization_id', $personal->getKey())
            ->whereNotNull('file_path')
            ->where('file_path', '!=', '')
            ->get(['id', 'file_disk', 'file_path']);

        $gone = [];
        $failed = 0;
        $failures = [];

        foreach ($files as $file) {
            $disk = (string) ($file->file_disk ?: EvaluationSheetExportStorage::DISK);
            $failure = $this->deleteFile($disk, (string) $file->file_path);

            if ($failure === null) {
                $gone[] = (int) $file->id;

                continue;
            }

            $failed++;
            $failures[] = new ClosureFileFailure(ClosureFileFailure::KIND_EVALUATION_SHEET_FILE, (int) $file->id, $disk, $failure['reason'], $failure['error_class']);
            Log::warning('Ficheiro de pauta exportada não pôde ser removido no encerramento da conta.', [
                'evaluation_sheet_export_id' => (int) $file->id,
                'organization_id' => $personal->getKey(),
                'error' => $failure['error'],
                'reason' => $failure['reason']->value,
            ]);
        }

        return ['gone' => $gone, 'failed' => $failed, 'failures' => $failures];
    }

    /**
     * Remove um ficheiro e devolve null se o disco aceitou; senão, o que correu mal: para o
     * registo, `error` (a classe da exceção, ou `refused` quando o disco respondeu `false`); para
     * o Backoffice, o motivo em vocabulário fechado (`ClosureFileFailureReason`) e o nome curto da
     * classe. Nunca a mensagem nem o caminho — podem dizer mais do que um id.
     *
     * A resposta do disco é a que conta: no disco local, `delete` responde com sucesso também
     * quando o ficheiro já não existia, e a ausência não se volta a verificar depois.
     *
     * @return array{error: string, reason: ClosureFileFailureReason, error_class: string|null}|null
     */
    protected function deleteFile(string $disk, string $path): ?array
    {
        try {
            if (Storage::disk($disk)->delete($path)) {
                // No disco local, um ficheiro numa pasta que o processo não consegue atravessar
                // parece ausente (`file_exists` responde que não) e o `delete` responde que sim:
                // o ficheiro ficaria no disco com a conta dada como encerrada.
                if ($this->hiddenBehindUntraversableFolder($disk, $path)) {
                    return [
                        'error' => 'untraversable',
                        'reason' => ClosureFileFailureReason::PermissionDenied,
                        'error_class' => null,
                    ];
                }

                return null;
            }

            return [
                'error' => 'refused',
                'reason' => $this->refusalReason($disk, $path),
                'error_class' => null,
            ];
        } catch (\Throwable $exception) {
            return [
                'error' => $exception::class,
                'reason' => $this->exceptionReason($exception),
                'error_class' => class_basename($exception),
            ];
        }
    }

    /**
     * Um disco que respondeu `false` não diz porquê (o disco local engole a exceção, e com o
     * tratamento de erros do Laravel nem `error_get_last()` a guarda). No disco local, a causa
     * habitual é a pasta não permitir escrita ao utilizador do processo (o agendamento corre com
     * outro utilizador do sistema que não o do servidor web), ou, no Windows, o ficheiro só de
     * leitura: olha-se para a pasta e para as permissões do ficheiro, nunca para o conteúdo.
     */
    protected function refusalReason(string $disk, string $path): ClosureFileFailureReason
    {
        try {
            $absolute = Storage::disk($disk)->path($path);
            $directory = dirname($absolute);

            if ((is_dir($directory) && ! $this->pathIsWritable($directory))
                || (is_file($absolute) && ! $this->pathIsWritable($absolute))) {
                return ClosureFileFailureReason::PermissionDenied;
            }
        } catch (\Throwable) {
            // Um disco sem caminho local (remoto): fica a recusa, sem mais.
        }

        return ClosureFileFailureReason::Refused;
    }

    /** Separado para os testes: as permissões reais dependem do sistema e do utilizador. */
    protected function pathIsWritable(string $path): bool
    {
        return is_writable($path);
    }

    /**
     * Se o caminho fica atrás de uma pasta que existe mas que o processo não pode atravessar,
     * desde a raiz do disco até à pasta do ficheiro. Só no disco local (um disco sem caminho
     * local responde que não); uma pasta que não existe não é falha.
     */
    protected function hiddenBehindUntraversableFolder(string $disk, string $path): bool
    {
        try {
            $root = rtrim(str_replace('\\', '/', Storage::disk($disk)->path('')), '/');
            $absolute = str_replace('\\', '/', Storage::disk($disk)->path($path));
        } catch (\Throwable) {
            return false;
        }

        if ($root === '' || ! str_starts_with($absolute, $root.'/') || ! is_dir($root)) {
            return false;
        }

        $directory = $root;

        foreach (array_slice(explode('/', substr($absolute, strlen($root) + 1)), 0, -1) as $segment) {
            if (! $this->directoryIsTraversable($directory)) {
                return true;
            }

            $directory .= '/'.$segment;

            if (! is_dir($directory)) {
                return false;
            }
        }

        return ! $this->directoryIsTraversable($directory);
    }

    /** Separado para os testes: no Windows, as pastas atravessam-se sempre. */
    protected function directoryIsTraversable(string $directory): bool
    {
        return DIRECTORY_SEPARATOR === '\\' || is_executable($directory);
    }

    /**
     * O motivo de uma exceção do disco. A mensagem lê-se só para reconhecer a falta de permissão e
     * não se guarda em lado nenhum.
     */
    protected function exceptionReason(\Throwable $exception): ClosureFileFailureReason
    {
        $detail = $exception instanceof UnableToDeleteFile ? $exception->reason() : '';
        $detail .= ' '.($exception->getPrevious()?->getMessage() ?? '').' '.$exception->getMessage();

        return str_contains(strtolower($detail), 'permission denied') || str_contains(strtolower($detail), 'operation not permitted')
            ? ClosureFileFailureReason::PermissionDenied
            : ClosureFileFailureReason::DiskError;
    }

    /**
     * @param  array<string, int>  $removed
     */
    protected function recordExecution(User $user, ?Organization $personal, array $removed): void
    {
        // No causer: nobody did this, a schedule did. Attributing it to the
        // person being anonymised would be both false and a way of keeping
        // their id in one more place. `recordWithoutCauser`, never `record` with
        // a null causer: from the Backoffice («Tentar novamente agora») `record`
        // would fall back to the signed-in operator, whose own act is already
        // recorded on the platform (`account.closure_retry_started`).
        $write = fn () => $this->audit->recordWithoutCauser(
            event: 'account.closure_executed',
            subject: $user,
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
