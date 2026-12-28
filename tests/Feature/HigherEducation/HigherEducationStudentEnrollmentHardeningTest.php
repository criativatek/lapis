<?php

namespace Tests\Feature\HigherEducation;

use App\Models\Enrollment;
use App\Models\HigherEducationRegime;
use App\Models\SchoolClass;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Services\HigherEducation\StudentList\StudentListClassifier;
use App\Services\StudentEnrollmentService;
use App\Support\Limits\Limits;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/**
 * Revisão da #385: a inscrição de estudantes numa UC (por lista e individual) com os mesmos
 * limites, a mesma normalização e o mesmo bloqueio; papéis e turma arquivada; atomicidade do lote.
 * Todos os nomes e números são fictícios.
 */
class HigherEducationStudentEnrollmentHardeningTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    private function preview(string $text, ?User $as = null): TestResponse
    {
        return $this->actor($as)->postJson("/superior/unidades/{$this->heClass->ulid}/estudantes/lista/pre-visualizar", ['text' => $text]);
    }

    private function confirm(string $text, string $fingerprint, ?User $as = null): TestResponse
    {
        return $this->actor($as)->postJson("/superior/unidades/{$this->heClass->ulid}/estudantes/lista", [
            'text' => $text, 'operation' => (string) Str::ulid(), 'fingerprint' => $fingerprint,
        ]);
    }

    private function storeStudent(string $name, string $number, ?User $as = null): TestResponse
    {
        return $this->actor($as)->post("/superior/unidades/{$this->heClass->ulid}/estudantes", ['name' => $name, 'number' => $number]);
    }

    private function actor(?User $as): static
    {
        return $as === null ? $this->heAct() : $this->actAs($as, $this->heOrganization);
    }

    private function enrollmentCount(): int
    {
        return $this->inTenant($this->heOrganization, fn () => Enrollment::query()->count());
    }

    private function colleague(string $role): User
    {
        $user = User::factory()->create(['name' => 'Colega Fictício '.$role]);
        $this->heOrganization->members()->attach($user, ['joined_at' => now()]);
        $this->acceptHigherEducationConditions($this->heOrganization);
        $this->inTenant($this->heOrganization, fn () => $this->heClass->teachers()->attach($user->id, ['role' => $role]));

        return $user;
    }

    #[Test]
    public function the_list_refuses_names_and_numbers_longer_than_the_individual_enrolment_accepts(): void
    {
        $this->higherUnit(0);
        $text = implode("\n", [
            "Número\tNome",
            "A0001\t".str_repeat('n', 120),
            "A0002\t".str_repeat('n', 121),
            str_repeat('9', 30)."\tNúmero No Limite",
            str_repeat('9', 31)."\tNúmero Demasiado Longo",
        ]);

        $response = $this->preview($text)->assertOk()
            ->assertJsonPath('counts_by_category.invalid', 2)
            ->assertJsonPath('to_enroll_count', 2);
        $rows = collect($response->json('rows'))->keyBy('line_number');
        $this->assertStringContainsString('120 caracteres', (string) $rows[3]['reason']);
        $this->assertStringContainsString('30 caracteres', (string) $rows[5]['reason']);

        $this->confirm($text, $response->json('fingerprint'))->assertOk()->assertJsonPath('enrolled', 2);
        $this->assertSame(2, $this->enrollmentCount());

        // A inscrição individual recusa exatamente o mesmo.
        $this->storeStudent(str_repeat('n', 121), 'A0003')->assertSessionHasErrors('name');
        $this->storeStudent('Outro Nome', str_repeat('9', 31))->assertSessionHasErrors('number');
        $this->assertSame(2, $this->enrollmentCount());
    }

    #[Test]
    public function the_individual_enrolment_normalizes_the_number_like_the_list_and_never_duplicates_it(): void
    {
        $this->higherUnit(0);
        $nbsp = "\u{00A0}";

        $this->storeStudent('Ana Espaços Fictícia', "{$nbsp} A0042 {$nbsp}")->assertSessionHasNoErrors();
        $this->assertSame('A0042', $this->inTenant($this->heOrganization, fn () => StudentIdentity::query()->sole()->school_number));

        // O mesmo número com espaços, NBSP ou maiúsculas diferentes é recusado.
        $this->storeStudent('Outra Pessoa Fictícia', 'a0042')->assertSessionHasErrors('number');
        $this->storeStudent('Outra Pessoa Fictícia', "{$nbsp}a0042{$nbsp}")->assertSessionHasErrors('number');
        $this->storeStudent('Outra Pessoa Fictícia', "\u{FEFF}A0042 ")->assertSessionHasErrors('number');
        $this->assertSame(1, $this->enrollmentCount());

        // E a lista reconhece o inscrito individual pelo mesmo número.
        $this->preview("Número\tNome\nA0042\tAna Espaços Fictícia")->assertOk()
            ->assertJsonPath('counts_by_category.already_enrolled', 1)
            ->assertJsonPath('to_enroll_count', 0);
    }

    #[Test]
    public function the_individual_enrolment_validates_the_name_and_number_after_trimming_nbsp_and_bom(): void
    {
        $this->higherUnit(0);
        // O TrimStrings global já apara NBSP e BOM nos pedidos HTTP; o pedido não depende dele (a regra é a
        // da lista, e a lista não passa pelo middleware), por isso prova-se sem ele.
        $this->withoutMiddleware(TrimStrings::class);
        $nbsp = "\u{00A0}";
        $bom = "\u{FEFF}";
        $name = str_repeat('n', StudentListClassifier::MAX_NAME_LENGTH);
        $number = str_repeat('7', StudentListClassifier::MAX_NUMBER_LENGTH);

        // No limite depois de aparado: aceite, e gravado sem as pontas.
        $this->storeStudent("{$bom}{$nbsp} {$name} {$nbsp}{$bom}", "{$nbsp}{$number}{$bom}")->assertSessionHasNoErrors();
        $identity = $this->inTenant($this->heOrganization, fn () => StudentIdentity::query()->sole());
        $this->assertSame($name, $identity->display_name);
        $this->assertSame($number, $identity->school_number);

        // Um nome só com NBSP e BOM falta, como na lista; um número só com eles é «sem número».
        $this->storeStudent("{$nbsp}{$bom} {$nbsp}", 'E0001')->assertSessionHasErrors('name');
        $this->assertSame(1, $this->enrollmentCount());
        $this->storeStudent('Sem Número Fictícia', "{$nbsp}{$bom}")->assertSessionHasNoErrors();
        $this->assertNull($this->inTenant($this->heOrganization, fn () => StudentIdentity::query()->where('id', '!=', $identity->id)->sole()->school_number));
    }

    #[Test]
    public function the_individual_enrolment_checks_and_writes_under_the_same_unit_lock_as_the_list(): void
    {
        $this->higherUnit(0);
        $this->storeStudent('Primeira Fictícia', 'B0001')->assertSessionHasNoErrors();

        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = ['sql' => strtolower($query->sql), 'level' => DB::connection($query->connectionName)->transactionLevel()];
        });
        $this->storeStudent('Segunda Fictícia', 'B0002')->assertSessionHasNoErrors();

        // Só conta o que corre dentro da transação da inscrição (acima do nível do RefreshDatabase): as leituras
        // da autorização e do binding da rota ficam de fora.
        $baseline = $queries[0]['level'];
        $index = function (callable $match) use ($queries, $baseline): ?int {
            foreach ($queries as $position => $query) {
                if ($query['level'] > $baseline && $match($query['sql'])) {
                    return $position;
                }
            }

            return null;
        };
        $fromRegimes = fn (string $sql): bool => str_contains($sql, 'from "higher_education_regimes"') || str_contains($sql, 'from `higher_education_regimes`');
        // O regime bloqueia-se pela chave primária, lido o id antes sem bloqueio: nunca um FOR UPDATE sobre
        // `class_id`, que numa unidade sem regime deixaria um bloqueio de intervalo (revisão #385, B1).
        $regimeLookup = $index(fn (string $sql): bool => $fromRegimes($sql) && str_contains($sql, 'class_id'));
        $regimeLock = $index(fn (string $sql): bool => $fromRegimes($sql) && ! str_contains($sql, 'class_id')
            && (str_contains($sql, '"higher_education_regimes"."id" = ?') || str_contains($sql, '`higher_education_regimes`.`id` = ?')));
        $classLock = $index(fn (string $sql): bool => (str_contains($sql, 'from "classes"') || str_contains($sql, 'from `classes`')) && str_contains($sql, 'limit 1'));
        $enrolledRead = $index(fn (string $sql): bool => str_contains($sql, 'from "enrollments"') || str_contains($sql, 'from `enrollments`'));
        $insert = $index(fn (string $sql): bool => str_starts_with($sql, 'insert into') && (str_contains($sql, 'enrollments')));

        $this->assertNotNull($regimeLookup);
        $this->assertNotNull($regimeLock, 'O regime tem de ser bloqueado pela chave primária.');
        $this->assertLessThan($regimeLock, $regimeLookup);
        $this->assertNotNull($classLock);
        $this->assertNotNull($enrolledRead);
        $this->assertNotNull($insert);
        // Mesma ordem que a importação por lista: regime, turma, e só depois a leitura dos inscritos e a escrita.
        $this->assertLessThan($classLock, $regimeLock);
        $this->assertLessThan($enrolledRead, $classLock);
        $this->assertLessThan($insert, $enrolledRead);

        // Nenhuma leitura dos inscritos desta UC corre fora da transação (onde não estaria protegida pelo bloqueio).
        foreach ($queries as $query) {
            if ($query['level'] <= $baseline && (str_contains($query['sql'], 'from "enrollments"') || str_contains($query['sql'], 'from `enrollments`'))) {
                $this->fail('Leitura dos inscritos fora da transação: '.$query['sql']);
            }
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            // Em MySQL, os dois bloqueios são FOR UPDATE a sério (o SQLite ignora a cláusula).
            $this->assertStringContainsString('for update', $queries[$regimeLock]['sql']);
            $this->assertStringContainsString('for update', $queries[$classLock]['sql']);
            $this->assertStringNotContainsString('for update', $queries[$regimeLookup]['sql']);
        }

        // Uma unidade ainda sem regime: lê-se, mas nada se bloqueia nos regimes.
        $regimeId = $this->inTenant($this->heOrganization, fn () => HigherEducationRegime::query()->where('class_id', $this->heClass->id)->value('id'));
        DB::table('higher_education_components')->where('regime_id', $regimeId)->delete();
        DB::table('higher_education_regimes')->where('id', $regimeId)->delete();
        $queries = [];
        $this->storeStudent('Terceira Fictícia', 'B0003')->assertSessionHasNoErrors();
        $regimeQueries = array_values(array_filter($queries, fn (array $query): bool => $query['level'] > $baseline && $fromRegimes($query['sql'])));
        $this->assertNotSame([], $regimeQueries);
        foreach ($regimeQueries as $query) {
            $this->assertStringContainsString('class_id', $query['sql'], 'Sem regime, não há bloqueio pela chave: '.$query['sql']);
            $this->assertStringNotContainsString('for update', $query['sql']);
        }
    }

    #[Test]
    public function the_list_confirmation_locks_the_regime_by_primary_key_too(): void
    {
        $this->higherUnit(0);
        $text = "Número\tNome\nF0001\tLista Fictícia";
        $fingerprint = $this->preview($text)->assertOk()->json('fingerprint');

        $regimeQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$regimeQueries): void {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'from "higher_education_regimes"') || str_contains($sql, 'from `higher_education_regimes`')) {
                $regimeQueries[] = $sql;
            }
        });
        $this->confirm($text, $fingerprint)->assertOk()->assertJsonPath('enrolled', 1);

        // A primeira leitura do regime na confirmação é o id por `class_id`; o bloqueio vem depois, pela chave.
        $lockByKey = array_values(array_filter($regimeQueries, fn (string $sql): bool => ! str_contains($sql, 'class_id')
            && (str_contains($sql, '"higher_education_regimes"."id" = ?') || str_contains($sql, '`higher_education_regimes`.`id` = ?'))));
        $this->assertNotSame([], $lockByKey, 'A confirmação da lista tem de bloquear o regime pela chave primária.');

        if (DB::connection()->getDriverName() === 'mysql') {
            foreach ($regimeQueries as $sql) {
                if (str_contains($sql, 'for update')) {
                    $this->assertStringNotContainsString('class_id', $sql, 'FOR UPDATE sobre class_id: '.$sql);
                }
            }
        }
    }

    #[Test]
    public function a_co_teacher_may_enrol_but_an_observer_and_an_archived_unit_may_not(): void
    {
        $this->higherUnit(0);
        $coTeacher = $this->colleague('co_teacher');
        $observer = $this->colleague('observer');
        $text = "Número\tNome\nC0001\tCoprofessora Fictícia";

        // Observador: nem pré-visualiza, nem confirma, nem inscreve.
        $this->preview($text, $observer)->assertForbidden();
        $this->confirm($text, str_repeat('a', 64), $observer)->assertForbidden();
        $this->storeStudent('Pelo Observador', 'C0009', $observer)->assertForbidden();
        $this->assertSame(0, $this->enrollmentCount());

        // Coprofessor: pode, pelos dois caminhos.
        $fingerprint = $this->preview($text, $coTeacher)->assertOk()->json('fingerprint');
        $this->confirm($text, $fingerprint, $coTeacher)->assertOk()->assertJsonPath('enrolled', 1);
        $this->storeStudent('Pelo Coprofessor', 'C0002', $coTeacher)->assertSessionHasNoErrors();
        $this->assertSame(2, $this->enrollmentCount());

        // UC arquivada: só para consulta, para todos (incluindo a docente titular).
        $this->inTenant($this->heOrganization, fn () => SchoolClass::query()->whereKey($this->heClass->id)->update(['archived_at' => now()]));
        $other = "Número\tNome\nC0003\tDepois Do Arquivo";
        $this->preview($other)->assertForbidden();
        $this->confirm($other, $fingerprint)->assertForbidden();
        $this->storeStudent('Depois Do Arquivo', 'C0004')->assertForbidden();
        $this->storeStudent('Depois Do Arquivo', 'C0005', $coTeacher)->assertForbidden();
        $this->assertSame(2, $this->enrollmentCount());
    }

    #[Test]
    public function a_failure_in_the_middle_of_the_list_leaves_nothing_enrolled(): void
    {
        $this->higherUnit(0);
        $text = implode("\n", ["Número\tNome", "D0001\tPrimeira Lote", "D0002\tSegunda Lote", "D0003\tTerceira Lote", "D0004\tQuarta Lote"]);
        $fingerprint = $this->preview($text)->assertOk()->json('fingerprint');

        // Força uma falha na terceira inscrição, depois de duas já escritas na transação.
        $this->app->bind(StudentEnrollmentService::class, fn ($app) => new class($app->make(CurrentOrganization::class), $app->make(Limits::class)) extends StudentEnrollmentService
        {
            private int $calls = 0;

            public function enrollNew(SchoolClass $class, array $data): Enrollment
            {
                if (++$this->calls === 3) {
                    throw new RuntimeException('Falha forçada a meio do lote (teste).');
                }

                return parent::enrollNew($class, $data);
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->confirm($text, $fingerprint);
            $this->fail('A falha forçada devia ter interrompido a confirmação.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Falha forçada', $exception->getMessage());
        }

        $this->assertSame(0, $this->enrollmentCount());
        $this->assertSame(0, $this->inTenant($this->heOrganization, fn () => StudentIdentity::query()->count()));
    }
}
