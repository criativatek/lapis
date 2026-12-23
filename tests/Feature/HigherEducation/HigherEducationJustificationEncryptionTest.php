<?php

namespace Tests\Feature\HigherEducation;

use App\Models\HigherEducationImprovement;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/**
 * E5 — a justificação de uma melhoria de nota é texto sobre um estudante: cifrada em repouso.
 * Só dados fictícios.
 */
class HigherEducationJustificationEncryptionTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    private const TEXT = 'Justificação fictícia — trabalho adicional entregue.';

    private function migration(): object
    {
        return require base_path('database/migrations/2027_03_11_000700_encrypt_higher_education_improvement_justification.php');
    }

    private function raw(): string
    {
        return (string) DB::table('higher_education_improvements')->orderBy('id')->value('justification');
    }

    #[Test]
    public function the_justification_is_stored_sealed_read_in_clear_and_the_history_is_sealed_too(): void
    {
        $this->higherUnit(1);
        $this->grade('12.00', '14.00', ['value' => '0.50', 'justification' => self::TEXT])->assertSessionHasNoErrors();

        $this->assertNotSame(self::TEXT, $this->raw());
        $this->assertSame(self::TEXT, Crypt::decryptString($this->raw()));
        $this->assertSame(self::TEXT, $this->inTenant($this->heOrganization, fn () => HigherEducationImprovement::query()->sole()->justification));
        $this->assertSame(self::TEXT, $this->unitProps()['improvements'][$this->heEnrollments[0]->ulid]['justification']);

        $historyRaw = (string) DB::table('higher_education_score_events')->where('subject', 'improvement')->orderBy('id')->value('justification');
        $this->assertNotSame(self::TEXT, $historyRaw);
        $this->assertSame(self::TEXT, Crypt::decryptString($historyRaw));
    }

    #[Test]
    public function the_data_migration_seals_plain_rows_is_idempotent_and_reverses(): void
    {
        $this->higherUnit(2);
        $this->grade('12.00', '14.00', ['value' => '0.50', 'justification' => 'Primeira.'], 0)->assertSessionHasNoErrors();
        $this->grade('12.00', '14.00', ['value' => '0.00', 'justification' => 'Segunda.'], 1)->assertSessionHasNoErrors();

        // Estado «antes»: as duas linhas em claro (como estavam antes desta versão).
        DB::table('higher_education_improvements')->orderBy('id')->get()->each(
            fn (object $row) => DB::table('higher_education_improvements')->where('id', $row->id)->update(['justification' => Crypt::decryptString($row->justification)]),
        );
        $migration = $this->migration();
        $this->assertSame(2, $migration->unsealedCount());

        $migration->up();
        $this->assertSame(0, $migration->unsealedCount());
        $sealedOnce = DB::table('higher_education_improvements')->orderBy('id')->pluck('justification')->all();
        $this->assertNotSame('Primeira.', $sealedOnce[0]);

        // Segunda execução: não volta a cifrar nada (os envelopes ficam byte a byte iguais).
        $migration->up();
        $this->assertSame($sealedOnce, DB::table('higher_education_improvements')->orderBy('id')->pluck('justification')->all());
        $this->assertSame(['Primeira.', 'Segunda.'], $this->inTenant($this->heOrganization, fn () => HigherEducationImprovement::query()->orderBy('id')->get()->pluck('justification')->all()));

        // Reversão: texto simples; e repetir também não estraga.
        $migration->down();
        $this->assertSame(['Primeira.', 'Segunda.'], DB::table('higher_education_improvements')->orderBy('id')->pluck('justification')->all());
        $migration->down();
        $this->assertSame(['Primeira.', 'Segunda.'], DB::table('higher_education_improvements')->orderBy('id')->pluck('justification')->all());
    }

    #[Test]
    public function an_unreadable_envelope_is_never_touched_and_the_migration_fails_loudly(): void
    {
        $this->higherUnit(1);
        $this->grade('12.00', '14.00', ['value' => '0.50', 'justification' => self::TEXT])->assertSessionHasNoErrors();
        $envelope = $this->raw();
        // Um envelope reconhecível mas que não abre com a chave desta instalação.
        $foreign = (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('x');
        DB::table('higher_education_improvements')->update(['justification' => $foreign]);

        try {
            $this->migration()->up();
            $this->fail('Devia falhar com um envelope ilegível.');
        } catch (\Throwable) {
            $this->assertSame($foreign, $this->raw());
        }

        $this->assertNotSame($envelope, $foreign);
    }
}
