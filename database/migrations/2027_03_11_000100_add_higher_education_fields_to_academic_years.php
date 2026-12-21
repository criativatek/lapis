<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academic_years', function (Blueprint $table): void {
            $table->string('education_level', 16)->default('school')->after('region_code');
            $table->string('institution_name', 160)->nullable()->after('education_level');
        });
    }

    public function down(): void
    {
        $yearsUseThem = DB::table('academic_years')
            ->where('education_level', 'higher')
            ->orWhereNotNull('institution_name')
            ->exists();

        if ($yearsUseThem) {
            throw new RuntimeException('Cannot remove higher education fields while academic years use them.');
        }

        Schema::table('academic_years', function (Blueprint $table): void {
            $table->dropColumn(['education_level', 'institution_name']);
        });
    }
};
