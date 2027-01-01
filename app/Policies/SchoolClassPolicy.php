<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Sharing\InstrumentSharing;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\DB;

/**
 * "Only my classes" (§23, the menu's central principle). Beyond tenant isolation,
 * a teacher may only see the classes they are assigned to (class_teachers).
 *
 * É AQUI, E SÓ AQUI, QUE SE DIZ «QUEM ESCREVE NUMA TURMA» (docs/domain-model.md
 * §12.1, product-direction §9.1 e §9.2). Três níveis, sem matriz de papéis:
 *  - `view`: quem leciona a turma, observadores incluídos (consulta);
 *  - `update`: titular e coprofessores — o observador consulta, não altera dados
 *    partilhados da turma (aulas, grupos, registos, medidas, caracterização…);
 *  - `manageRoster`, `assess` e também `update`: o mesmo, e ainda a turma não
 *    pode estar arquivada. UMA TURMA ARQUIVADA SÓ SE CONSULTA, SE EXPORTA (com
 *    autorização) E TEM HISTÓRICO (decisão de 2026-12-09, product-direction
 *    §9.10): nenhuma escrita pedagógica ou administrativa corrente passa, e a
 *    saída é a reativação (`restore`). Devolvem uma `Response` com a razão, para
 *    a pessoa ler «turma arquivada» em vez de um 403 seco.
 * O que é estritamente pessoal (caderno, lembretes, sequências, atividades) não
 * passa por aqui: é do autor, observador ou não, turma arquivada ou não.
 */
class SchoolClassPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, SchoolClass $class): bool
    {
        return $this->teaches($user, $class);
    }

    /**
     * The «Retificações» page of one class: the head of the INSTITUTION that owns
     * the class, whether or not they teach it. Read from the class's own
     * organization, never the user's current one; a personal account has no head.
     * Deliberately not `view`, which stays «only my classes». What may then be
     * rectified is still the classification's policy (RectificationAccess).
     */
    public function reviewRectifications(User $user, SchoolClass $class): bool
    {
        $organization = Organization::query()->findOrFail($class->organization_id);

        return $organization->type === OrganizationType::Institutional
            && $user->owns($organization);
    }

    /**
     * Consolidar, retificar ou anular um momento histórico da avaliação (E08):
     * o professor titular e os coprofessores. Os observadores da turma consultam
     * e comparam momentos, mas não os criam nem os alteram. É a ÚNICA porta para
     * as três ações (mesmo padrão de `LessonPolicy`): a regra fina de
     * «autorização de avaliação» — quem, entre os coprofessores, pode avaliar —
     * fica para a E09 e faz-se aqui, sem mexer nos controladores.
     */
    public function manageAssessmentMoments(User $user, SchoolClass $class): Response
    {
        return $this->allowUnlessArchived($class, $this->teachesAndWrites($user, $class));
    }

    /**
     * Aplicar a uma turma uma versão do perfil de avaliação (trocar o perfil, ou
     * confirmar a migração depois da pré-visualização de impacto): muda a regra
     * pela qual a turma é avaliada.
     *
     * REGRA RESTRITIVA (decisão 9.5): SÓ O PROFESSOR TITULAR da turma (papel
     * `owner` na ligação turma–professor), nas organizações pessoais e nas
     * institucionais. Os coprofessores e os observadores não; e o responsável
     * de uma instituição que não leciona a turma também não, porque abriria as
     * turmas dos colegas. A pré-visualização de impacto é a página dessa decisão
     * e usa a mesma porta.
     *
     * Numa organização PESSOAL, uma turma sem titular (nenhum professor com papel
     * `owner`) cai de volta no dono da organização, se lecionar a turma e não for
     * observador — para que nenhuma turma fique sem quem possa aplicar. Nunca
     * acontece numa turma criada pela aplicação, que nasce sempre com titular.
     *
     * Alargar esta regra numa instituição (coprofessores, o responsável, um papel
     * delegado) é uma decisão de produto por tomar e muda-se aqui, num só sítio.
     */
    public function applyProfileVersion(User $user, SchoolClass $class): Response
    {
        return $this->allowUnlessArchived($class, $this->mayApplyProfileVersion($user, $class));
    }

    private function mayApplyProfileVersion(User $user, SchoolClass $class): bool
    {
        if ($this->isTitular($user, $class)) {
            return true;
        }

        $organization = Organization::query()->findOrFail($class->organization_id);

        return $organization->isPersonal()
            && $user->owns($organization)
            && ! $class->teachers()->wherePivot('role', 'owner')->exists()
            && $this->teachesAndWrites($user, $class);
    }

    protected function isTitular(User $user, SchoolClass $class): bool
    {
        return $class->teachers()
            ->whereKey($user->getKey())
            ->wherePivot('role', 'owner')
            ->exists();
    }

    /**
     * As autorizações excecionais sobre uma inscrição que já não está ativa
     * (E09): lançar avaliações após a saída, reativar a inscrição e registar a
     * data de saída.
     *
     * Quem as dá depende do contexto, e É ESTE O ÚNICO SÍTIO onde isso se diz:
     *  - organização PESSOAL: quem leciona a turma e não é observador, porque aí
     *    quem leciona é quem responde por ela;
     *  - INSTITUIÇÃO: o responsável da organização a que a turma pertence
     *    (`$user->owns()`), ensine ou não a turma — tal como em `reviewRectifications`,
     *    lido da organização da turma e não da do utilizador. Os restantes membros
     *    nunca, nem o titular da turma.
     *
     * Uma delegação futura (outro papel institucional) muda só este método;
     * não há matriz de papéis. Dar esta porta ao responsável NÃO lhe dá `view`:
     * a turma dos colegas continua fechada, e a página própria das exceções
     * mostra apenas o que é preciso para decidir.
     */
    public function grantEnrollmentExceptions(User $user, SchoolClass $class): Response
    {
        // Numa turma arquivada não se reativa nem se lança fora de prazo: reativa-se a turma primeiro.
        return $this->allowUnlessArchived($class, $this->mayDecideEnrollmentExceptions($user, $class));
    }

    /**
     * Consultar as exceções (a página do responsável e o histórico): a mesma
     * competência de `grantEnrollmentExceptions`, que continua a valer numa turma
     * arquivada — a consulta e o histórico não se perdem com o arquivo.
     */
    public function viewEnrollmentExceptions(User $user, SchoolClass $class): bool
    {
        return $this->mayDecideEnrollmentExceptions($user, $class);
    }

    private function mayDecideEnrollmentExceptions(User $user, SchoolClass $class): bool
    {
        $organization = Organization::query()->findOrFail($class->organization_id);

        if ($organization->isPersonal()) {
            return $this->teachesAndWrites($user, $class);
        }

        return $user->owns($organization);
    }

    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Alterar dados partilhados da turma (editar, aulas, grupos, caracterização,
     * medidas…): titular e coprofessores, nunca observadores, e nunca numa turma
     * arquivada — essa só se consulta e reativa-se primeiro. As portas de `restore`
     * e `archive` não passam por aqui, de propósito.
     */
    public function update(User $user, SchoolClass $class): Response
    {
        return $this->writeUnlessArchived($user, $class, self::consultationMessage());
    }

    /**
     * Desistir de uma operação PENDENTE do próprio utilizador — descartar a
     * pré-visualização de uma importação de lista, cancelar uma importação de
     * correções por concluir. Só apaga dados temporários de preparação (a pasta
     * do token, o ficheiro carregado): não altera nada da turma, por isso, ao
     * contrário de `update`, continua a valer numa turma arquivada (decisão de
     * 2026-12-09, product-direction §9.10). Observadores nunca.
     */
    public function discardPending(User $user, SchoolClass $class): bool
    {
        return $this->teachesAndWrites($user, $class);
    }

    /**
     * Ter competência para escrever na turma, SEM olhar ao arquivo: titular ou
     * coprofessor, nunca observador. Serve para quem precisa de saber «quem é de
     * casa» (o histórico das exceções, a recuperação de registos eliminados, que
     * dá a sua própria razão para a turma arquivada), e NUNCA para autorizar uma
     * escrita — essas passam por `update` e pelas restantes portas.
     */
    public function hasWriteRole(User $user, SchoolClass $class): bool
    {
        return $this->teachesAndWrites($user, $class);
    }

    /**
     * Pedir uma leitura com IA sobre um aluno desta turma: gasta pedidos, por isso é de quem a
     * leciona sem ser observador. Não escreve nada na turma, e vale numa turma arquivada, que
     * continua consultável.
     */
    public function requestAiReading(User $user, SchoolClass $class): bool
    {
        return $this->hasWriteRole($user, $class);
    }

    /**
     * Preparar a síntese de passagem de testemunho da turma (E15-6): quem a leciona sem
     * ser observador. Não é uma escrita na turma — é um documento do próprio autor,
     * composto do que ele já pode ler —, por isso segue a regra dos relatórios da turma
     * e continua a valer numa turma arquivada (consulta e exportação não se perdem com
     * o arquivo). O observador consulta a turma e lê a síntese de quem a preparou, mas
     * não prepara uma.
     */
    public function prepareHandover(User $user, SchoolClass $class): bool
    {
        return $this->teachesAndWrites($user, $class);
    }

    /**
     * Ver o que outros professores registaram na turma entre duas datas — «Enquanto esteve
     * ausente» (E15-5): quem a leciona sem ser observador. É só leitura do que essa pessoa já
     * lê na turma, por isso vale também numa turma arquivada.
     */
    public function viewOthersWork(User $user, SchoolClass $class): bool
    {
        return $this->teachesAndWrites($user, $class);
    }

    /**
     * Partilhar com um colega da escola a ESTRUTURA de um elemento de avaliação desta turma, e
     * retirar essa partilha (MaterialShare): quem leciona a turma como titular ou coprofessor —
     * nunca um substituto em vigor nem um observador (InstrumentSharing::holdsSharingAuthority).
     * Não escreve dados da turma, por isso vale também numa turma arquivada: a grelha do ano
     * anterior é a que mais se partilha.
     */
    public function shareStructure(User $user, SchoolClass $class): bool
    {
        return InstrumentSharing::holdsSharingAuthority($user, $class);
    }

    /**
     * Inscrever, remover ou reativar alunos, importar a lista, fotografias e

     * números de processo. Uma turma arquivada não aceita novas inscrições.
     */
    public function manageRoster(User $user, SchoolClass $class): Response
    {
        return $this->writeUnlessArchived($user, $class);
    }

    /**
     * Criar elementos, lançar pontuações e classificações, decidir domínios,
     * autoavaliação, importar correções. Uma turma arquivada não aceita novas
     * avaliações.
     */
    public function assess(User $user, SchoolClass $class): Response
    {
        return $this->writeUnlessArchived($user, $class);
    }

    /**
     * Registar, alterar ou apagar registos pedagógicos (TPC, incidentes,
     * acompanhamento). Numa turma arquivada o histórico consulta-se, não cresce.
     */
    public function writeRecords(User $user, SchoolClass $class): Response
    {
        return $this->writeUnlessArchived($user, $class, (string) __('Esta turma está arquivada: está disponível só para consulta. Reative-a para registar.'));
    }

    public function delete(User $user, SchoolClass $class): bool
    {
        // Authorization only — WHO may attempt a permanent delete. Whether the
        // class is actually archived, retention-eligible, and free of
        // pedagogical history is a business rule checked by the controller
        // (never a raw 403 — the teacher gets a readable explanation instead).
        return $class->teachers()
            ->wherePivot('role', 'owner')
            ->whereKey($user->getKey())
            ->exists();
    }

    public function archive(User $user, SchoolClass $class): bool
    {
        return $this->teachesAndWrites($user, $class);
    }

    /** A reativação é um ato expresso de quem tem competência (titular e coprofessores). */
    public function restore(User $user, SchoolClass $class): bool
    {
        return $this->teachesAndWrites($user, $class);
    }

    public function assignTeacher(User $user, SchoolClass $class): bool
    {
        return $user->ownsCurrentOrganization()
            && $class->teachers()->doesntExist();
    }

    /**
     * O que a interface precisa de saber sobre esta turma, numa só consulta
     * (`classAccess`, ver App\Support\Classes\ClassAccess): as MESMAS respostas de
     * `update`, `manageRoster`, `assess`, `writeRecords` e `restore`, sem uma pergunta
     * por botão. `null` = quem pergunta nem sequer leciona a turma. Quem muda uma
     * regra acima muda-a aqui também; o teste das políticas compara as duas formas.
     *
     * @return array{observer: bool, archived: bool, canUpdate: bool, canManageRoster: bool, canAssess: bool, canWriteRecords: bool, canRestore: bool}|null
     */
    public function abilitiesFor(User $user, SchoolClass $class): ?array
    {
        $role = $class->teachers()->whereKey($user->getKey())->first()?->pivot?->role;

        return self::abilitiesForRole(is_string($role) ? $role : null, $class->isArchived());
    }

    /**
     * As mesmas respostas de `abilitiesFor` para VÁRIAS turmas, com UMA só
     * consulta a `class_teachers` (as listas de elementos de avaliação perguntavam
     * uma vez por turma). Chave = id da turma; `null` = quem pergunta não a leciona.
     * Partilha com `abilitiesFor` a mesma função pura, para as duas não poderem divergir.
     *
     * @param  iterable<SchoolClass>  $classes
     * @return array<int, array{observer: bool, archived: bool, canUpdate: bool, canManageRoster: bool, canAssess: bool, canWriteRecords: bool, canRestore: bool}|null>
     */
    public function abilitiesForMany(User $user, iterable $classes): array
    {
        $byId = [];

        foreach ($classes as $class) {
            $byId[(int) $class->getKey()] = $class;
        }

        if ($byId === []) {
            return [];
        }

        /** @var array<int, string> $roles */
        $roles = DB::table('class_teachers')
            ->where('user_id', $user->getKey())
            ->whereIn('class_id', array_keys($byId))
            ->pluck('role', 'class_id')
            ->all();

        $result = [];

        foreach ($byId as $id => $class) {
            $result[$id] = self::abilitiesForRole(isset($roles[$id]) ? (string) $roles[$id] : null, $class->isArchived());
        }

        return $result;
    }

    /**
     * A regra, pura: o papel na turma (`owner`, `co_teacher`, `observer` ou `null`) e
     * se está arquivada. É a ÚNICA fonte de `abilitiesFor` e de `abilitiesForMany`.
     *
     * @return array{observer: bool, archived: bool, canUpdate: bool, canManageRoster: bool, canAssess: bool, canWriteRecords: bool, canRestore: bool}|null
     */
    private static function abilitiesForRole(?string $role, bool $archived): ?array
    {
        if ($role === null) {
            return null;
        }

        $writes = $role !== 'observer';
        $open = $writes && ! $archived;

        return [
            'observer' => $role === 'observer',
            'archived' => $archived,
            // Uma turma arquivada só se consulta: reativa-se (canRestore) antes de a alterar.
            'canUpdate' => $open,
            'canManageRoster' => $open,
            'canAssess' => $open,
            'canWriteRecords' => $open,
            'canRestore' => $writes,
        ];
    }

    /**
     * Quem tem competência mas a turma está arquivada recebe a razão legível; quem não a tem, um
     * simples «não». Os chamadores booleanos (`can()`, `allows()`) continuam a ver verdadeiro/falso.
     */
    private function allowUnlessArchived(SchoolClass $class, bool $competent): Response
    {
        if (! $competent) {
            return Response::deny();
        }

        return $class->isArchived() ? Response::deny($this->archivedMessage()) : Response::allow();
    }

    /** A frase única de «só para consulta» (editar a turma, aulas, grupos, horário, medidas…). */
    public static function consultationMessage(): string
    {
        return (string) __('Esta turma está arquivada: está disponível só para consulta. Reative-a para a alterar.');
    }

    private function archivedMessage(): string
    {
        return (string) __('Esta turma está arquivada: está disponível só para consulta. Reative-a para inscrever alunos ou avaliar.');
    }

    private function writeUnlessArchived(User $user, SchoolClass $class, ?string $archivedMessage = null): Response
    {
        if (! $this->teachesAndWrites($user, $class)) {
            return Response::deny();
        }

        if ($class->isArchived()) {
            return Response::deny($archivedMessage ?? $this->archivedMessage());
        }

        return Response::allow();
    }

    /** Leciona a turma e não é observador. */
    private function teachesAndWrites(User $user, SchoolClass $class): bool
    {
        return $class->teachers()
            ->whereKey($user->getKey())
            ->wherePivot('role', '!=', 'observer')
            ->exists();
    }

    protected function teaches(User $user, SchoolClass $class): bool
    {
        return $class->teachers()->whereKey($user->getKey())->exists();
    }
}
