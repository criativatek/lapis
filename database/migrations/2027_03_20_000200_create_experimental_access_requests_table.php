<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Os pedidos de acesso a uma área experimental. SEM TEXTO LIVRE: um pedido nunca recebe dados de
 * alunos, só quem pediu, que área, o estado e quem decidiu. Migração aditiva.
 *
 * Um só pedido PENDENTE por organização e área: `pending_module_key` tem a chave da área enquanto o
 * pedido está pendente e fica a NULL quando se decide. A unicidade (organization_id,
 * pending_module_key) aceita vários NULL (MySQL e SQLite), por isso só os pendentes colidem.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('experimental_access_requests', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('module_key', 50);
            $table->string('status', 16);
            $table->string('pending_module_key', 50)->nullable();
            $table->foreignId('acceptance_id')->nullable()->constrained('experimental_area_condition_acceptances')->nullOnDelete();
            $table->foreignId('capability_grant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'pending_module_key'], 'ea_requests_one_pending');
            $table->index(['module_key', 'status', 'created_at'], 'ea_requests_queue');
        });

        // Em MySQL, a base de dados também guarda as regras: só os quatro estados, e a chave de
        // pendente preenchida se, e só se, o pedido está pendente (é ela que dá a unicidade).
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE experimental_access_requests ADD CONSTRAINT ea_requests_status_check CHECK (status IN ('pending','approved','declined','cancelled'))");
            DB::statement("ALTER TABLE experimental_access_requests ADD CONSTRAINT ea_requests_pending_check CHECK ((status = 'pending' AND pending_module_key IS NOT NULL) OR (status <> 'pending' AND pending_module_key IS NULL))");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('experimental_access_requests') && DB::table('experimental_access_requests')->exists()) {
            throw new RuntimeException('Cannot drop experimental_access_requests: it contains records.');
        }

        Schema::dropIfExists('experimental_access_requests');
    }
};
