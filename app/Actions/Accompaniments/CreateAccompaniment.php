<?php

namespace App\Actions\Accompaniments;

use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\StudentEnrollmentService;
use App\Support\Limits\LimitKey;
use App\Support\Limits\Limits;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cria um acompanhamento (E13, incremento C). A competência de o fazer
 * (AccompanimentPolicy::createOwn / ::assign) é verificada pelo CHAMADOR; aqui
 * garantem-se os factos: o profissional é membro da organização, a vigência faz
 * sentido, o profissional ainda não tem um acompanhamento deste aluno nesse
 * período e o limite de alunos do plano (cada aluno conta UMA vez — Limits)
 * continua a caber.
 *
 * RESPONSABILIDADES (docs/domain-model.md §10.11): `responsibilities` é a lista (uma ou
 * mais, nunca zero); a chave antiga `responsibility` continua a ser lida como uma lista
 * de uma. Quem acumula responsabilidades sobre o mesmo aluno tem UM acompanhamento com
 * várias — por isso um segundo acompanhamento do mesmo profissional ao mesmo aluno, no
 * mesmo período, é recusado (`ExistingAccompaniment`), a apontar para o que já existe.
 *
 * A auditoria nunca leva texto nem nomes: o acompanhamento, as responsabilidades
 * (códigos) e ids.
 *
 * Um aluno criado diretamente num acompanhamento (conta pessoal) nasce SEM
 * inscrição, turma, disciplina ou perfil de avaliação; a identificação é a
 * escolha de quem o regista (pseudónimo, iniciais ou nome — D4) e o nome nunca é
 * obrigatório.
 */
class CreateAccompaniment
{
    public function __construct(
        protected AuditLog $audit,
        protected Limits $limits,
        protected CurrentOrganization $currentOrganization,
        protected StudentEnrollmentService $students,
    ) {}

    /**
     * @param  array{responsibilities?: list<string>, responsibility?: string, starts_on?: string|null, ends_on?: string|null, purpose?: string|null, shared_note?: string|null}  $data
     */
    public function forExistingStudent(Organization $organization, Student $student, User $professional, User $assigner, array $data): Accompaniment
    {
        return DB::transaction(function () use ($organization, $student, $professional, $assigner, $data): Accompaniment {
            $this->lock($organization);

            $this->assertMember($organization, $professional);
            $this->assertNotDuplicate($student, $professional, $data);

            if (! $this->limits->studentIsCounted($organization, (int) $student->getKey())) {
                $this->limits->assertCanIncreaseFor($organization, LimitKey::ActiveStudents);
            }

            return $this->persist($student, $professional, $assigner, $data);
        });
    }

    /**
     * @param  array{kind: string, text?: string|null}  $identification  `kind`: pseudonym | initials | name
     * @param  array{responsibilities?: list<string>, responsibility?: string, starts_on?: string|null, ends_on?: string|null, purpose?: string|null, shared_note?: string|null}  $data
     */
    public function forNewStudent(Organization $organization, array $identification, User $professional, User $assigner, array $data): Accompaniment
    {
        return DB::transaction(function () use ($organization, $identification, $professional, $assigner, $data): Accompaniment {
            $this->lock($organization);

            $this->assertMember($organization, $professional);
            $this->limits->assertCanIncreaseFor($organization, LimitKey::ActiveStudents);

            $student = Student::create(['pseudonym_code' => $this->students->newPseudonymCode()]);

            $text = trim((string) ($identification['text'] ?? ''));

            // Pseudónimo: nenhuma identidade. É um estado legítimo — o aluno
            // identifica-se pelo código. Iniciais ou nome: uma identidade
            // cifrada, como a de qualquer aluno (o índice cego segue-a).
            if ($identification['kind'] !== 'pseudonym' && $text !== '') {
                $student->identity()->create([
                    'organization_id' => $organization->getKey(),
                    'display_name' => $text,
                ]);
            }

            return $this->persist($student, $professional, $assigner, $data);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function persist(Student $student, User $professional, User $assigner, array $data): Accompaniment
    {
        $startsOn = Carbon::parse($data['starts_on'] ?? Accompaniment::todayFor((int) $student->organization_id)->toDateString())->startOfDay();
        $endsOn = isset($data['ends_on']) && $data['ends_on'] !== '' ? Carbon::parse($data['ends_on'])->startOfDay() : null;

        if ($endsOn !== null && $endsOn->lessThan($startsOn)) {
            throw ValidationException::withMessages(['ends_on' => __('O fim não pode ser anterior ao início.')]);
        }

        $responsibilities = self::responsibilitiesFrom($data);

        $accompaniment = (new Accompaniment)->fill([
            // A coluna antiga: a responsabilidade principal (a primeira da lista).
            'responsibility' => AccompanimentResponsibility::from($responsibilities[0]),
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'purpose' => $this->nullIfBlank($data['purpose'] ?? null),
            'shared_note' => $this->nullIfBlank($data['shared_note'] ?? null),
        ]);
        // As chaves nunca vêm do pedido: o aluno foi resolvido no âmbito da organização, o
        // profissional é um membro validado e quem atribui é quem está autenticado.
        $accompaniment->forceFill([
            'student_id' => $student->getKey(),
            'user_id' => $professional->getKey(),
            'assigned_by' => $assigner->getKey(),
        ])->save();
        $accompaniment->syncResponsibilities($responsibilities);

        // Sem texto nem nomes: só o tipo e os ids.
        $this->audit->record(
            'accompaniment.created',
            $accompaniment,
            causer: $assigner,
            summary: __('Acompanhamento criado.'),
            properties: [
                'responsibility' => $accompaniment->responsibility->value,
                'responsibilities' => $accompaniment->responsibilityValues(),
                'professional_id' => $professional->getKey(),
                'student_id' => $student->getKey(),
                'self_assigned' => $professional->is($assigner),
            ],
        );

        return $accompaniment;
    }

    protected function lock(Organization $organization): void
    {
        // O mesmo padrão de bloqueio da inscrição: ler a utilização e escrever
        // ficam serializados contra outro pedido da mesma organização.
        Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
    }

    protected function assertMember(Organization $organization, User $professional): void
    {
        if (! $organization->members()->whereKey($professional->getKey())->exists()) {
            throw ValidationException::withMessages(['professional' => __('Escolha um membro da organização.')]);
        }
    }

    /**
     * A lista de responsabilidades do pedido: `responsibilities`, ou a chave antiga
     * `responsibility` como lista de uma. Sem repetidas, pela ordem do vocabulário, e
     * NUNCA vazia.
     *
     * @param  array<string, mixed>  $data
     * @return non-empty-list<string>
     */
    public static function responsibilitiesFrom(array $data): array
    {
        $given = $data['responsibilities'] ?? (isset($data['responsibility']) ? [$data['responsibility']] : []);
        $responsibilities = Accompaniment::normaliseResponsibilities(is_array($given) ? $given : [$given]);

        if ($responsibilities === []) {
            throw ValidationException::withMessages(['responsibilities' => __('Escolha pelo menos uma responsabilidade.')]);
        }

        return $responsibilities;
    }

    /**
     * UM ACOMPANHAMENTO POR PROFISSIONAL E ALUNO, EM CADA PERÍODO. Quem acumula
     * responsabilidades (coadjuvação e apoio direto, por exemplo) tem-nas no MESMO
     * acompanhamento: um segundo, com vigência sobreposta, recusa-se — seja qual for a
     * responsabilidade — e a recusa leva o acompanhamento que já existe, para a interface
     * oferecer «acrescentar a responsabilidade». Sucessivos (sem sobreposição) continuam a
     * poder existir. Os que já existiam em duplicado (criados antes desta regra) não são
     * fundidos: continuam a funcionar, cada um com a sua história.
     *
     * @param  array<string, mixed>  $data
     */
    protected function assertNotDuplicate(Student $student, User $professional, array $data): void
    {
        $startsOn = Carbon::parse($data['starts_on'] ?? Accompaniment::todayFor((int) $student->organization_id)->toDateString())->toDateString();
        $endsOn = isset($data['ends_on']) && $data['ends_on'] !== '' ? Carbon::parse($data['ends_on'])->toDateString() : null;

        $overlapping = Accompaniment::query()
            ->notEnded()
            ->where('student_id', $student->getKey())
            ->where('user_id', $professional->getKey())
            ->when($endsOn !== null, fn ($query) => $query->whereDate('starts_on', '<=', $endsOn))
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $startsOn))
            ->orderBy('id')
            ->first();

        if ($overlapping !== null) {
            throw ValidationException::withMessages([
                'student' => __('Este profissional já acompanha este aluno nesse período. Em vez de criar outro acompanhamento, acrescente a responsabilidade ao que já existe.'),
                // O acompanhamento que já existe (só o identificador): a interface liga-o às
                // suas condições, onde se acrescenta a responsabilidade.
                'existing_accompaniment' => (string) $overlapping->ulid,
            ]);
        }
    }

    protected function nullIfBlank(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }
}
