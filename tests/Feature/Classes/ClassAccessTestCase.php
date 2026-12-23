<?php

namespace Tests\Feature\Classes;

use App\Models\ClassGroup;
use App\Models\ClassificationScope;
use App\Models\Lesson;
use App\Models\LessonStatus;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * O mundo comum dos testes de «quem escreve numa turma» (product-direction §9.1
 * e §9.2): uma turma com alunos e elementos de avaliação (DemoDataSeeder), o
 * titular, um coprofessor e um observador, e o que é preciso para pedir uma rota
 * por nome como cada um deles e comparar a base de dados antes e depois.
 *
 * O relógio fixa-se ANTES de qualquer dado.
 */
abstract class ClassAccessTestCase extends TestCase
{
    use RefreshDatabase, SubscribesOrganizations;

    /** Recusada numa turma arquivada: uma turma arquivada só se consulta (product-direction §9.10). */
    public const ARCHIVED = 'archived';

    /** O que a decisão deixa passar numa turma arquivada: reativar, arquivar, desistir de uma operação pendente. */
    public const ALLOWED = 'allowed';

    /** Só o titular. */
    public const OWNER = 'owner';

    /** Recusada numa turma arquivada, mas a política também depende do estado do objeto (o coprofessor não prova nada aqui). */
    public const STATEFUL = 'stateful';

    protected User $teacher;

    protected User $coTeacher;

    protected User $observer;

    protected SchoolClass $class;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test', 'name' => 'Ana Martins']);
        $this->coTeacher = User::factory()->create(['name' => 'Rui Pinto']);
        $this->observer = User::factory()->create(['name' => 'Olga Observadora']);
        $this->seed(DemoDataSeeder::class);
        $this->subscribeOrganizationTo($this->teacher->personalOrganization(), 'pro');

        $organization = $this->teacher->personalOrganization();
        $this->class = $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());

        foreach ([[$this->coTeacher, 'co_teacher'], [$this->observer, 'observer']] as [$user, $role]) {
            $organization->members()->attach($user, ['joined_at' => now()]);
            $this->asTenant(fn () => $this->class->teachers()->attach($user, ['role' => $role]));
        }
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    protected function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    protected function as(User $user): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);
    }

    protected function archive(): void
    {
        $this->asTenant(function (): void {
            $this->class->forceFill(['archived_at' => now()])->save();
            $this->class->refresh();
        });
    }

    /**
     * Os dados sobre os quais a matriz escreve.
     *
     * @return array<string, mixed>
     */
    protected function world(): array
    {
        return $this->asTenant(function (): array {
            $class = $this->class;
            $period = $class->academicYear->periods()->where('sequence', 1)->firstOrFail();
            $enrollments = $class->enrollments()->orderBy('class_number')->get();
            $instrument = $class->instruments()->orderBy('id')->firstOrFail();

            $lesson = Lesson::create([
                'class_id' => $class->id,
                'starts_at' => '2026-12-17 09:30:00',
                'ends_at' => '2026-12-17 10:20:00',
                'status' => LessonStatus::Preparation,
                'created_by' => $this->teacher->id,
            ]);
            $slot = RecurringLessonSlot::create([
                'class_id' => $class->id,
                'day_of_week' => 4,
                'starts_at' => '09:30',
                'ends_at' => '10:20',
            ]);
            $group = ClassGroup::create(['class_id' => $class->id, 'label' => 'T1', 'position' => 1]);

            app(ProposeClassifications::class)->forPeriod($class, $period, ClassificationScope::Period);

            return compact('class', 'period', 'enrollments', 'instrument', 'lesson', 'slot', 'group');
        });
    }

    /**
     * Medida, registo, intercalar e importação de correções criados como o
     * titular os cria — pela aplicação — mais os dados da matriz.
     */
    /**
     * Medida, registo, intercalar e importação de correções criados como o
     * titular os cria — pela aplicação — para a matriz ter o que alterar.
     */
    protected function seedThroughTheApplication(): void
    {
        $period = $this->asTenant(fn () => $this->class->academicYear->periods()->where('sequence', 1)->firstOrFail());
        $enrollment = $this->asTenant(fn () => $this->class->enrollments()->orderBy('class_number')->firstOrFail());

        $this->as($this->teacher)->postJson(route('interventions.store', $this->class, false), $this->interventionPayload())->assertRedirect();
        $this->as($this->teacher)->postJson(route('records.store', $this->class, false), [
            'kind' => 'participation',
            'participation_level' => 'positive',
            'description' => 'Participou de forma sustentada.',
            'occurred_at' => '2026-12-10',
            'enrollment_ids' => [$enrollment->id],
        ])->assertRedirect();
        $this->as($this->teacher)->post(route('interim-assessments.store', $this->class, false), [
            'academic_period_id' => $period->id,
            'reference_date' => '2026-12-14',
            'name' => 'Intercalar de dezembro',
        ])->assertSessionHasNoErrors();
        $this->as($this->teacher)->post(route('correction-imports.store', [], false), [
            'class_id' => $this->class->id,
            'source' => 'generic',
            'file' => UploadedFile::fake()->createWithContent('respostas.csv', 'Aluno;P1
Ana;1
'),
        ], ['Accept' => 'application/json'])->assertSessionHasNoErrors();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function interventionPayload(array $overrides = []): array
    {
        return array_merge([
            'target_type' => 'class',
            'enrollment_ids' => [],
            'intervention_type' => 'writing_organization_support',
            'domain_relation' => 'none',
            'description' => null,
            'started_on' => '2026-12-01',
            'available_for_reports' => true,
        ], $overrides);
    }

    /**
     * @param  list<mixed>  $params
     * @param  array<string, mixed>  $payload
     */
    protected function request(User $user, string $name, array $params, array $payload): TestResponse
    {
        $route = Route::getRoutes()->getByName($name);
        $this->assertNotNull($route, "A rota «{$name}» já não existe: o inventário está desatualizado.");

        $uri = route($name, $params, false);
        $method = collect($route->methods())->first(fn (string $m): bool => ! in_array($m, ['GET', 'HEAD'], true));

        // Um ficheiro só viaja em multipart; tudo o resto, como o browser o envia, em JSON.
        $hasFile = collect($payload)->contains(fn (mixed $value): bool => $value instanceof UploadedFile);

        return $hasFile
            ? $this->as($user)->post($uri, $payload, ['Accept' => 'application/json'])
            : $this->as($user)->json($method, $uri, $payload);
    }

    /**
     * Uma fotografia de TODAS as tabelas com `id` que uma recusa nunca pode tocar.
     *
     * @return array<string, string>
     */
    protected function snapshot(): array
    {
        $ignored = '/^(sessions|cache|cache_locks|jobs|job_batches|failed_jobs|migrations|usage_.*|audit_.*|password_reset_tokens)$/';
        $snapshot = [];

        // Só as tabelas desta base de dados: num servidor MySQL com várias bases,
        // `getTables()` sem schema também lista as das outras.
        $schema = DB::connection()->getDriverName() === 'mysql' ? DB::connection()->getDatabaseName() : null;

        foreach (Schema::getTableListing($schema, false) as $table) {
            $table = (string) preg_replace('/^.*\./', '', $table);

            if (preg_match($ignored, $table) === 1 || ! Schema::hasColumn($table, 'id')) {
                continue;
            }

            $snapshot[$table] = md5((string) json_encode(DB::table($table)->orderBy('id')->get()->all()));
        }

        return $snapshot;
    }
}
