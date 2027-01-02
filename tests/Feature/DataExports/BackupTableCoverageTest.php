<?php

namespace Tests\Feature\DataExports;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Nenhuma tabela de uma organização fica fora da cópia sem decisão escrita.
 *
 * Até ao esquema 62 a cópia deixava de fora vários domínios que o professor regista sem que ninguém o tivesse
 * decidido: uma tabela nova simplesmente não entrava. Este teste lista TODAS as tabelas com `organization_id`
 * e exige que cada uma esteja numa de duas listas — levada pela cópia (e em que coleção) ou excluída de
 * propósito (com o motivo, o mesmo que `docs/backup-schema.md` escreve em «O que nunca é importado»). Uma
 * tabela nova faz este teste falhar até alguém decidir.
 */
class BackupTableCoverageTest extends TestCase
{
    use RefreshDatabase;

    /** Levadas pela cópia: a tabela → a coleção de `backup-lapis.json` em que viaja (diretamente ou dentro de outra linha). */
    private const array CARRIED = [
        'academic_calendar_exceptions' => 'academic_calendar_exceptions',
        'academic_periods' => 'academic_periods',
        'academic_years' => 'academic_years',
        'accompaniments' => 'accompaniments',
        'assessment_adaptation_exceptions' => 'assessment_adaptation_exceptions',
        'assessment_moments' => 'assessment_moments',
        'assessment_profile_versions' => 'assessment_profile_versions',
        'assessment_profiles' => 'assessment_profiles',
        'calendar_events' => 'calendar_events',
        'cancelled_lesson_occurrences' => 'cancelled_lesson_occurrences',
        'class_characterisations' => 'class_characterisations',
        'class_group_memberships' => 'class_group_memberships',
        'class_groups' => 'class_groups',
        'class_notebook_entries' => 'class_notebook_entries',
        'classes' => 'classes',
        'classifications' => 'classifications',
        'collaboration_request_events' => 'collaboration_requests',
        'collaboration_requests' => 'collaboration_requests',
        'diary_tag_preferences' => 'diary_tag_preferences',
        'diary_tags' => 'diary_tags',
        'direct_collaboration_request_links' => 'direct_collaboration_requests',
        'domain_appreciation_decisions' => 'domain_appreciation_decisions',
        'domains' => 'domains',
        'enrollment_characterisation_source_measures' => 'enrollment_characterisations',
        'enrollment_characterisations' => 'enrollment_characterisations',
        'enrollments' => 'enrollments',
        'evaluation_sheet_exports' => 'evaluation_sheet_exports',
        'evidence_record_consequences' => 'evidence_record_consequences',
        'evidence_record_materials' => 'evidence_records',
        'evidence_records' => 'evidence_records',
        'external_subject_results' => 'external_subject_results',
        'higher_education_component_scores' => 'higher_education_component_scores',
        'higher_education_components' => 'higher_education_components',
        'higher_education_corrections' => 'higher_education_corrections',
        'higher_education_exam_attempts' => 'higher_education_exam_attempts',
        'higher_education_grid_cells' => 'higher_education_grids',
        'higher_education_grid_items' => 'higher_education_grids',
        'higher_education_grid_students' => 'higher_education_grids',
        'higher_education_grids' => 'higher_education_grids',
        'higher_education_improvements' => 'higher_education_improvements',
        'higher_education_regimes' => 'higher_education_regimes',
        'higher_education_score_events' => 'higher_education_score_events',
        'instrument_groups' => 'instrument_groups',
        'instrument_items' => 'instrument_items',
        'instrument_student_comments' => 'instrument_student_comments',
        'instrument_types' => 'instrument_types',
        'instruments' => 'instruments',
        'interim_assessments' => 'interim_assessments',
        'intervention_reading_anchors' => 'intervention_reading_anchors',
        'intervention_reviews' => 'intervention_reviews',
        'interventions' => 'interventions',
        // Schema v63: the other names of a learning travel inside its row.
        'library_entry_aliases' => 'learning_entries',
        'learning_links' => 'learning_links',
        'lesson_attendances' => 'lesson_attendances',
        'lesson_outcome_rectifications' => 'lesson_outcome_rectifications',
        'lesson_plans' => 'lesson_plans',
        'lesson_reminders' => 'lesson_reminders',
        'lesson_sequence_items' => 'lesson_sequences',
        'lesson_sequences' => 'lesson_sequences',
        'lesson_summaries' => 'lesson_summaries',
        'lessons' => 'lessons',
        'pedagogical_resource_favourites' => 'pedagogical_resources',
        'pedagogical_resources' => 'pedagogical_resources',
        'record_followup_cases' => 'record_followup_cases',
        'record_followup_confirmations' => 'record_followup_confirmations',
        'record_material_preferences' => 'record_material_preferences',
        'recurring_lesson_slots' => 'recurring_lesson_slots',
        // Only the descriptors (P8.2) and, in `learning_entries`, the learnings (v63); the other kinds of entry are the system's library.
        'report_library_entries' => 'descriptors',
        'reports' => 'reports',
        'results_analysis_notes' => 'results_analysis_notes',
        'scales' => 'scales',
        'self_assessment_templates' => 'self_assessment_templates',
        'self_assessments' => 'self_assessments',
        'student_distinctions' => 'student_distinctions',
        'student_external_activities' => 'student_pedagogical_profiles',
        'student_goal_observations' => 'student_goals',
        'student_goal_reviews' => 'student_goals',
        'student_goals' => 'student_goals',
        'student_identities' => 'students',
        'student_item_scores' => 'student_item_scores',
        'student_notebook_entries' => 'student_notebook_entries',
        'student_pedagogical_profiles' => 'student_pedagogical_profiles',
        'students' => 'students',
        'subject_participations' => 'subject_participations',
        'subjects' => 'subjects',
        'timetable_activities' => 'timetable_activities',
        'timetable_activity_participants' => 'timetable_activities',
        'timetable_activity_session_participants' => 'timetable_activity_occurrences',
        'timetable_activity_sessions' => 'timetable_activity_occurrences',
    ];

    /** Excluídas de propósito: a tabela → o motivo (docs/backup-schema.md, «O que nunca é importado»). */
    private const array EXCLUDED = [
        'ai_budget_operations' => 'IA: operação, não dado pedagógico',
        'ai_usage_events' => 'IA: utilização',
        'audit_events' => 'auditoria; vai só como CSV de consulta para o responsável',
        'billing_profiles' => 'faturação',
        'calculation_snapshots' => 'resultados calculados nunca viajam',
        'capability_grants' => 'comercial (concessões)',
        'capability_voucher_redemptions' => 'comercial (vouchers)',
        'characterisation_import_batches' => 'operação de importação; a caracterização viaja no estado atual',
        'characterisation_revisions' => 'histórico de alterações; a caracterização viaja no estado atual',
        'class_domain_reassociations' => 'auditoria da turma',
        'class_profile_migrations' => 'auditoria da turma',
        'correction_imports' => 'histórico de importações (as pontuações viajam)',
        'data_exports' => 'operação',
        'data_imports' => 'operação',
        'enrollment_instrument_applicability' => 'sem ponto de escrita na aplicação',
        'experimental_access_requests' => 'só CSV de consulta (configuracao/areas-experimentais.csv)',
        'experimental_area_condition_acceptances' => 'só CSV de consulta (configuracao/areas-experimentais.csv)',
        'founder_seats' => 'comercial',
        'higher_education_condition_acceptances' => 'aceitação de condições: prova de uma conta, como legal_acceptances',
        'instrument_origins' => 'ponteiro de uma partilha entre contas',
        'legal_acceptances' => 'prova do contrato de uma conta',
        'material_shares' => 'relação entre membros',
        'organization_identities' => 'cabeçalho da escola; o logótipo viaja só por escolha expressa (imagens/, BackupImages)',
        'organization_invitations' => 'convites',
        'organization_memberships' => 'membros',
        'organization_module_overrides' => 'comercial',
        'organization_subscriptions' => 'comercial',
        'report_sections' => 'rascunhos; o relatório finalizado é autossuficiente',
        'report_templates' => 'o relatório finalizado leva o modelo (template_snapshot)',
        'self_assessment_accesses' => 'credenciais; geram-se cartões novos',
        'student_merges' => 'auditoria de uma fusão, com a identidade descartada',
        'subscription_payments' => 'comercial',
        'support_handovers' => 'registo da organização sobre quem acompanha quem',
        'support_requests' => 'suporte',
        'trial_reminders' => 'comercial',
        'usage_daily_rollups' => 'utilização',
        'usage_events' => 'utilização',
        'voucher_redemptions' => 'comercial',
    ];

    #[Test]
    public function every_table_of_an_organization_is_either_carried_by_the_backup_or_excluded_with_a_reason(): void
    {
        $tenantTables = collect(Schema::getTables(Schema::getCurrentSchemaName()))->pluck('name')
            ->filter(fn (string $table): bool => Schema::hasColumn($table, 'organization_id'))
            ->sort()->values()->all();

        $this->assertSame([], array_values(array_intersect(array_keys(self::CARRIED), array_keys(self::EXCLUDED))), 'Uma tabela não pode ser levada e excluída ao mesmo tempo.');

        $unclassified = array_values(array_diff($tenantTables, array_keys(self::CARRIED), array_keys(self::EXCLUDED)));
        $this->assertSame([], $unclassified, 'Tabela de uma organização sem decisão sobre a cópia: acrescente-a à cópia (e suba o esquema) ou a EXCLUDED, com o motivo, e documente em docs/backup-schema.md.');

        $gone = array_values(array_diff([...array_keys(self::CARRIED), ...array_keys(self::EXCLUDED)], $tenantTables));
        $this->assertSame([], $gone, 'Tabela listada que já não existe (ou deixou de ter organization_id).');
    }

    #[Test]
    public function every_collection_the_coverage_names_is_one_the_export_declares(): void
    {
        $source = (string) file_get_contents(app_path('Actions/DataExports/GenerateDataExport.php'));

        foreach (array_unique(array_values(self::CARRIED)) as $collection) {
            $this->assertStringContainsString("'{$collection}'", $source, "A exportação não declara a coleção {$collection}.");
        }
    }
}
