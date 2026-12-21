<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const REFERENCING_TABLES = [
        'module_plan',
        'organization_module_overrides',
        'capability_grant_module',
        'capability_voucher_module',
        'capability_grant_preset_module',
    ];

    public function up(): void
    {
        DB::table('modules')->updateOrInsert(['key' => 'higher_education'], [
            'name' => 'Ensino superior (experimental)',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $moduleId = DB::table('modules')->where('key', 'higher_education')->value('id');
        if (! $moduleId) {
            return;
        }
        foreach (self::REFERENCING_TABLES as $table) {
            // Num rollback longo algumas destas tabelas já não existem (module_plan deu lugar às versões de plano).
            if (Schema::hasTable($table) && DB::table($table)->where('module_id', $moduleId)->exists()) {
                throw new RuntimeException('Cannot remove the higher education module while grants or references exist.');
            }
        }
        DB::table('modules')->where('id', $moduleId)->delete();
    }
};
