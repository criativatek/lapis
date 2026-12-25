<?php

namespace App\Actions\Demo;

use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\Domain;
use App\Models\Scale;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Audit\AuditLog;
use App\Support\Demo\DemoScenario;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * «Usar este perfil como ponto de partida» (D13): a única ponte entre a turma
 * de demonstração e os dados reais do professor.
 *
 * O QUE ATRAVESSA A PONTE É SÓ A ESTRUTURA DO PERFIL: os nomes dos domínios e
 * as ponderações de exemplo, lidos do cenário versionado (nunca do pedido), e a
 * escala de sistema que o cenário nomeia. Nada mais: nem alunos, nem elementos,
 * nem classificações, nem comentários, nem decisões, nem a disciplina ou o ano
 * fictícios (o destino é o ano e a disciplina REAIS que o professor escolhe).
 *
 * O perfil nasce pelo MESMO caminho do formulário de perfis
 * (`ProfileBuilder::create`): um rascunho, sem versão ativa e sem turmas. O
 * registo de auditoria é o mesmo evento que esse formulário grava
 * (`assessment_profile.created`) — é um perfil real como outro qualquer.
 *
 * DUPLICAÇÕES. Sem nenhuma marca nas entidades reais (uma coluna `is_demo` foi
 * rejeitada), a deteção é pelo NOME, na organização inteira, sem distinguir
 * maiúsculas nem espaços nas pontas. Escolheu-se o nome e não a nota da
 * descrição porque a descrição é livre: o professor pode apagá-la ou reescrevê-la,
 * e uma nota apagada deixaria passar a duplicação que pretendia evitar. O nome é
 * o que o professor vê na lista de perfis, e é aí que dois iguais confundem —
 * venham ou não da demonstração. A regra é mais larga do que a unicidade do
 * formulário real (que só compara no mesmo ano e disciplina): esta ação nunca
 * substitui nem altera um perfil existente; avisa e deixa abrir o existente ou
 * escolher outro nome.
 */
class CreateProfileFromDemo
{
    /** A nota que fica na descrição do perfil criado. Informação, não marca: a deteção não depende dela. */
    public const DESCRIPTION_NOTE = 'Criado a partir da turma de demonstração do Lapispro. As ponderações dos domínios são um exemplo fictício, sem caráter normativo: ajuste-as ao seu contexto antes de ativar o perfil.';

    public function __construct(
        protected ProfileBuilder $builder,
        protected AuditLog $audit,
        protected Entitlements $entitlements,
    ) {}

    /**
     * A estrutura que a ação cria, tal como o diálogo a mostra. Sai do cenário,
     * a mesma fonte que `create()` usa: o que se revê é o que se cria.
     *
     * @return array{domains: list<array{name: string, weight: string}>, scale: string, subject: string, grade_level: string}
     */
    public function structure(): array
    {
        $scenario = DemoScenario::load()->data;
        $domains = [];

        foreach ($scenario['domains'] as $domain) {
            $domains[] = ['name' => strval($domain['name']), 'weight' => strval($domain['weight'])];
        }

        return [
            'domains' => $domains,
            'scale' => strval($scenario['scale']),
            'subject' => strval($scenario['subject']['name']),
            'grade_level' => strval($scenario['grade_level']),
        ];
    }

    /**
     * Se esta pessoa pode usar a ação AGORA, e porquê não, com as mesmas regras
     * que a criação de perfis: o módulo `assessment_profiles` com escrita (um
     * plano suspenso fica só para consulta) e a Policy `create`. E o destino:
     * sem ano letivo ou sem disciplina da escola não há onde criar o perfil.
     *
     * @return array{reason: string|null, message: string|null}
     */
    public function availabilityFor(User $user): array
    {
        $state = $this->entitlements->accessState('assessment_profiles');

        if ($state === AccessState::Locked) {
            return ['reason' => 'module', 'message' => 'O plano atual não inclui os perfis de avaliação, por isso não é possível criar um perfil a partir da demonstração.'];
        }

        if ($state === AccessState::ReadOnly) {
            return ['reason' => 'read_only', 'message' => 'Os perfis de avaliação estão só para consulta enquanto a assinatura da organização estiver suspensa.'];
        }

        if (Gate::forUser($user)->denies('create', AssessmentProfile::class)) {
            return ['reason' => 'permission', 'message' => 'Só quem gere a organização pode criar perfis de avaliação. Pode continuar a explorar a demonstração.'];
        }

        return ['reason' => null, 'message' => null];
    }

    /**
     * O que o diálogo precisa para rever e escolher o destino. Lido só quando o
     * diálogo abre (prop opcional): abrir a pauta fictícia continua a não ler
     * nenhuma tabela pedagógica.
     *
     * @return array<string, mixed>
     */
    public function offerFor(User $user): array
    {
        $availability = $this->availabilityFor($user);
        $structure = $this->structure();

        if ($availability['reason'] !== null) {
            return [...$availability, 'structure' => $structure, 'academicYears' => [], 'subjects' => [], 'subjectDomains' => [], 'existingProfiles' => [], 'defaultName' => null];
        }

        $academicYears = AcademicYear::query()->forSchool()->orderByDesc('starts_on')->get(['id', 'label'])
            ->map(fn (AcademicYear $year): array => ['id' => $year->id, 'label' => $year->label])->values()->all();
        $subjects = Subject::query()->forSchool()->orderBy('name')->get(['id', 'name'])
            ->map(fn (Subject $subject): array => ['id' => $subject->id, 'label' => $subject->name])->values()->all();

        $reason = null;
        $message = null;

        if ($academicYears === []) {
            [$reason, $message] = ['no_year', 'Ainda não existe nenhum ano letivo. Crie primeiro o ano letivo onde o perfil vai ficar.'];
        } elseif ($subjects === []) {
            [$reason, $message] = ['no_subject', 'Ainda não existe nenhuma disciplina. Crie primeiro a disciplina do perfil.'];
        }

        return [
            'reason' => $reason,
            'message' => $message,
            'structure' => $structure,
            'academicYears' => $academicYears,
            'subjects' => $subjects,
            'subjectDomains' => $this->existingDomainNames(array_column($subjects, 'id'), $structure['domains']),
            'existingProfiles' => AssessmentProfile::query()->orderBy('name')->get(['id', 'ulid', 'name'])
                ->map(fn (AssessmentProfile $profile): array => ['ulid' => $profile->ulid, 'name' => $profile->name])->values()->all(),
            'defaultName' => $structure['subject'].' – '.$structure['grade_level'].' ano (ponto de partida)',
        ];
    }

    /**
     * Os domínios que JÁ EXISTEM em cada disciplina com o código de um domínio do
     * exemplo, e com que nome. O `ProfileBuilder` reutiliza um domínio pelo
     * código (`ProfileBuilder::domainCode`): se a disciplina tem «ORALIDADE»
     * chamado «Expressão oral», é esse o nome que o perfil vai ter, e o diálogo
     * tem de o dizer. Os que não existem são criados na disciplina.
     *
     * @param  list<int>  $subjectIds
     * @param  list<array{name: string, weight: string}>  $domains
     * @return array<int, array<int, string>> disciplina => posição do domínio no exemplo => nome existente
     */
    private function existingDomainNames(array $subjectIds, array $domains): array
    {
        $codes = [];
        foreach ($domains as $index => $domain) {
            $codes[$index] = ProfileBuilder::domainCode($domain['name'], $index);
        }

        if ($subjectIds === []) {
            return [];
        }

        $existing = [];
        foreach (Domain::query()->whereIn('subject_id', $subjectIds)->whereIn('code', array_values($codes))->get(['subject_id', 'code', 'name']) as $domain) {
            foreach ($codes as $index => $code) {
                if ($code === $domain->code) {
                    $existing[(int) $domain->subject_id][$index] = (string) $domain->name;
                }
            }
        }

        return $existing;
    }

    /**
     * O perfil da organização ativa com este nome, se houver.
     *
     * Primeiro pela BASE DE DADOS, com a colação dela: em MySQL
     * (utf8mb4_unicode_ci) a comparação não distingue maiúsculas nem acentos, como
     * o índice único `assessment_profiles_identity_unique` — «Portugues» e
     * «Português» são o mesmo nome. Depois em PHP, para os espaços repetidos e
     * para as bases sem essa colação (a SQLite dos testes): sem maiúsculas, sem
     * acentos e sem espaços a mais. Mesmo assim, o pedido apanha a violação do
     * índice (DemoProfileController), para dois envios em simultâneo.
     */
    public function existingWithName(string $name): ?AssessmentProfile
    {
        $byCollation = AssessmentProfile::query()->where('name', trim($name))->first(['id', 'ulid', 'name']);

        if ($byCollation !== null) {
            return $byCollation;
        }

        $wanted = self::normalizedName($name);

        return AssessmentProfile::query()->get(['id', 'ulid', 'name'])
            ->first(fn (AssessmentProfile $profile): bool => self::normalizedName($profile->name) === $wanted);
    }

    public static function normalizedName(string $name): string
    {
        return mb_strtolower(Str::ascii(trim((string) preg_replace('/\s+/u', ' ', $name))));
    }

    /**
     * Cria o perfil em rascunho na organização ativa. Quem chama já validou o
     * destino (Form Request) e a autorização (Policy); o nome repetido também é
     * recusado na validação, e nunca aqui se substitui um perfil.
     */
    public function create(User $teacher, string $name, AcademicYear $academicYear, Subject $subject, ?string $gradeLevel): AssessmentProfile
    {
        $structure = $this->structure();
        $scale = Scale::query()->whereNull('organization_id')->where('name', $structure['scale'])->firstOrFail();
        // As ponderações seguem como STRING até à coluna DECIMAL (regra §24.4):
        // nunca passam por float, para «12.5» chegar a 12.5000 sem arredondamentos.
        $domains = array_map(
            fn (array $domain): array => ['name' => $domain['name'], 'weight' => $domain['weight']],
            $structure['domains'],
        );
        $gradeLevels = $gradeLevel === null || trim($gradeLevel) === '' ? [] : [trim($gradeLevel)];

        $profile = $this->builder->create(
            [
                'name' => trim($name),
                'academic_year_id' => $academicYear->id,
                'subject_id' => $subject->id,
                'description' => self::DESCRIPTION_NOTE,
            ],
            (int) $scale->id,
            $domains,
            $gradeLevels,
        );

        // O mesmo evento, o mesmo resumo e as mesmas propriedades do formulário
        // de perfis (AssessmentProfileController::store): nenhum evento novo.
        $this->audit->record(
            'assessment_profile.created',
            $profile,
            $teacher,
            'Perfil de avaliação criado.',
            [
                'academic_year_id' => $profile->academic_year_id,
                'subject_id' => $profile->subject_id,
                'domains_count' => count($domains),
                'grade_levels_count' => count($gradeLevels),
            ],
        );

        return $profile;
    }
}
