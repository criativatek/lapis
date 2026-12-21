<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('modules')->updateOrInsert(['key' => 'higher_education'], ['name' => 'Ensino superior (experimental)', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        $id = DB::table('modules')->where('key', 'higher_education')->value('id');
        if (! $id) {
            return;
        }
        foreach (['module_plan', 'organization_module_overrides', 'capability_grant_module', 'capability_voucher_module', 'capability_grant_preset_module'] as $table) {
            if (DB::table($table)->where('module_id', $id)->exists()) {
                throw new RuntimeException('Cannot remove the higher education module while grants or references exist.');
            }
        }
        DB::table('modules')->where('id', $id)->delete();
    }
};
