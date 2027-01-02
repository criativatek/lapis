<?php

namespace Tests\Feature\Ai;

use App\Actions\InternalDemo\InternalDemoScenario;
use App\Actions\InternalDemo\ProvisionInternalDemoAccount;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Progress\Ai\Results\BuildResultsEvidence;
use App\Services\Progress\Ai\Results\IndividualResultsAnalyst;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What leaves with «Analisar evolução com IA», field by field and character by character, as it was
 * before the pedagogical criteria (0.335.28, the request the data protection assessment
 * describes). The categories are worked out here and none of them travels.
 *
 * The fixture was written by the 0.335.28 code. A difference here is a change to what is sent to a
 * third party: it is not updated without that being decided and the assessment being read again.
 */
class IndividualResultsRequestTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = 'tests/Fixtures/ai/individual-results-request-0.335.28.json';

    #[Test]
    public function the_request_is_the_same_as_before_the_criteria(): void
    {
        $this->travelTo(Carbon::parse('2026-12-31 10:00:00', 'Europe/Lisbon'));
        $operator = User::factory()->create(['email' => 'operadora-ficticia@example.test']);
        $operator->forceFill(['is_platform_admin' => true])->save();
        app(ProvisionInternalDemoAccount::class)->apply($operator);
        $demo = Organization::query()->where('is_internal_demo', true)->sole();

        $sent = app(CurrentOrganization::class)->runFor($demo, function (): array {
            $class = SchoolClass::query()->where('label', InternalDemoScenario::EVOLUTION_CLASS)->where('is_support_class', false)->sole();
            $sent = [];

            // Every student of the class, with and without the class figures on screen.
            foreach ($class->enrollments()->orderBy('class_number')->get() as $enrollment) {
                foreach (['without' => false, 'with' => true] as $name => $withClass) {
                    $evidence = app(BuildResultsEvidence::class)->for($class, $enrollment, withClass: $withClass);
                    $context = app(IndividualResultsAnalyst::class)->context($evidence);
                    $sent[$enrollment->class_number.' '.$name.' class'] = explode("\n", $context->toPayload(app(AiPayloadSanitizer::class))->text);
                }
            }

            return $sent;
        });

        $path = base_path(self::FIXTURE);

        if (getenv('WRITE_REQUEST_FIXTURE') === '1') {
            file_put_contents($path, json_encode($sent, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");
        }

        $before = json_decode((string) file_get_contents($path), true);

        $this->assertSame(array_map($this->comparable(...), $before), array_map($this->comparable(...), $sent));
    }

    /**
     * The lines of a request, whatever order the database lists the domains in: that order differs
     * between engines, and with it the «F» numbers and which of two tied domains is named lowest.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function comparable(array $lines): array
    {
        $lines = array_map(function (string $line): string {
            $line = (string) preg_replace('/^F\d+: /', 'F: ', $line);

            return str_contains($line, 'o domínio com o resultado mais alto é')
                ? (string) preg_replace('/ é [^()]+ \(/u', ' é — (', $line)
                : $line;
        }, $lines);
        sort($lines);

        return $lines;
    }
}
