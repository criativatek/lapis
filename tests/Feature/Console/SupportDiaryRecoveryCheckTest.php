<?php

namespace Tests\Feature\Console;

use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * `lapis:support-diary-recovery-check` — que recuperação se aplica aos apoios e
 * ao diário (docs/activity-sessions-recovery.md): 0 quando o código anterior
 * consegue ler tudo (nem sessões «parcialmente realizadas» nem sessões com
 * participantes), 1 quando não. Só contagens: nunca nomes nem texto.
 */
class SupportDiaryRecoveryCheckTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
    }

    #[Test]
    public function it_exits_zero_on_an_empty_database_and_with_only_ordinary_sessions(): void
    {
        $this->artisan('lapis:support-diary-recovery-check')
            ->expectsOutputToContain('sessões com participantes: 0')
            ->assertExitCode(0);

        [$teacher, $organization] = $this->personalAccount();
        $meeting = $this->support($teacher, $organization, ['kind' => 'meeting', 'modality' => null]);
        $this->actAs($teacher, $organization)->post('/acompanhamento/diario/sessoes', ['activity_ulid' => $meeting->ulid, 'occurs_on' => '2026-10-13', 'action' => 'done', 'summary' => 'x']);

        $this->artisan('lapis:support-diary-recovery-check')
            ->expectsOutputToContain('o rollback só de código é seguro')
            ->assertExitCode(0);
    }

    #[Test]
    public function it_exits_one_for_a_partial_session_or_a_session_with_students_and_never_prints_text(): void
    {
        [$teacher, $organization] = $this->personalAccount();
        $class = $this->makeClass($organization, '5.º A', [$teacher->id => 'owner']);
        $student = $this->enrolled($organization, $class, 'Nome Que Não Deve Sair', number: 1);
        $support = $this->support($teacher, $organization, ['title' => 'Título Que Não Deve Sair']);
        $this->join($organization, $support, $student);
        $this->saveSession($teacher, $organization, $support, '2026-10-13', 'partial', ['summary' => 'Texto Que Não Deve Sair']);

        $this->artisan('lapis:support-diary-recovery-check')
            ->expectsOutputToContain('sessões parcialmente realizadas: 1')
            ->expectsOutputToContain('sessões com participantes: 1')
            ->expectsOutputToContain('apoios com participantes: 1')
            ->expectsOutputToContain('Não repor código abaixo desta versão')
            ->doesntExpectOutputToContain('Não Deve Sair')
            ->assertExitCode(1);

        // Só lê.
        $this->assertSame(1, TimetableActivity::withoutGlobalScope('organization')->count());
        $this->assertSame(1, TimetableActivitySession::withoutGlobalScope('organization')->count());
        $this->assertSame(1, TimetableActivityParticipant::withoutGlobalScope('organization')->count());
        $this->assertSame(1, TimetableActivitySessionParticipant::withoutGlobalScope('organization')->count());
    }
}
