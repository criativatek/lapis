<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A ligação PESSOAL de um professor a um fornecedor de IA (ADR-0024).
 *
 * PERTENCE À PESSOA, não a uma organização: consulta-se sempre por `user_id`, e é
 * por isso que não usa o âmbito de tenant. A credencial é cifrada no modelo e
 * APAGADA ao desligar; a linha fica, sem segredo, para o professor saber que chave
 * apagar no fornecedor (`credential_fingerprint`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_personal_connections', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('status', 16);
            $table->text('credential')->nullable();
            $table->char('credential_fingerprint', 64)->nullable();
            $table->string('credential_hint', 8)->nullable();
            // O identificador da conta devolvido pelo fornecedor; não é segredo.
            $table->string('provider_account_ref', 191)->nullable();
            $table->string('default_model', 96)->nullable();
            $table->boolean('is_default_funding')->default(false);
            $table->unsignedBigInteger('personal_monthly_cap_micros')->nullable();
            $table->string('catalogue_version', 32);
            $table->dateTime('connected_at');
            $table->dateTime('last_verified_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->string('revoked_reason', 32)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'ai_connections_user_status_idx');
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE ai_personal_connections ADD CONSTRAINT ai_connections_provider_check CHECK (provider in ('openrouter'))");
            DB::statement("ALTER TABLE ai_personal_connections ADD CONSTRAINT ai_connections_status_check CHECK (status in ('active', 'invalid', 'suspended', 'revoked'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_personal_connections');
    }
};
