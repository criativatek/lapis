<?php

namespace App\Support\Import\Backup;

/**
 * How this app's importer relates to a backup's declared `schema_version`
 * (§4 of the import brief). Never inferred silently — every backup is
 * classified into exactly one of these before anything else happens.
 *
 * CURRENT (63) is what GenerateDataExport writes today. Version 63 (aprendizagens com identidade) adds two
 * collections: `learning_entries` — the exporter's own learnings (`ulid`, `author_email`, `kind`, `label`, `body`,
 * `subject_ulid`, `domain_ulid`, `grade_level`, `parent_ulid`, `merged_into_ulid`, `archived`, `aliases`), restored for
 * the same account, private, by ulid and never matched by name — and `learning_links` — the associations of the
 * questions (or groups, or elements) of the elements carried, removed ones included, restored with their element.
 * Both absent in a backup ≤62 ⇒ none, and such a file plans and restores exactly as before. Earlier code refuses a
 * v63 backup (`UnsupportedNewer`).
 *
 * Version 62 (cópia completa) adds what the file used to
 * leave out without a written reason: `enrollment_characterisations` (with `source_measures`), `class_characterisations`,
 * `domain_appreciation_decisions`, `subject_participations`, `external_subject_results`, `calendar_events`,
 * `academic_calendar_exceptions`, `lesson_sequences` (with `items`), `student_distinctions`, and `students[].birth_date`.
 * All of them are absent in a backup ≤61 ⇒ none, and such a file plans and restores exactly as before. Earlier code
 * refuses a v62 backup (`UnsupportedNewer`).
 *
 * Version 61 (P8.2, a biblioteca pessoal de descritores)
 * adds the collection `descriptors` — the exporter's own descriptors (`ulid`, `author_email`, `dimension`, `text`,
 * `shared`, `archived`), restored for the same account, private, in any destination (absent in a backup ≤60 ⇒
 * none). Earlier code refuses a v61 backup.
 *
 * Version 60 (grelhas do Ensino Superior, entrega 2) adds,
 * inside `higher_education_grids`, `items[].criterion_note` and `students[].comment`/`comment_version` (both absent
 * in a backup ≤59 ⇒ null/0). Earlier code refuses a v60 backup.
 *
 * Version 59 (grelhas de correção por questões, Ensino
 * Superior) adds the collection `higher_education_grids` (`ulid`, `class_ulid`, `component_ulid` or `season`,
 * `applied_on`, `revision`, `confirmed_at`, `confirmed_by_email`, and, nested, `items`, `cells` and `students` —
 * a grid is restored whole or not at all, never merged into an existing one) and, on each row of
 * `higher_education_component_scores` and `higher_education_exam_attempts`, `raw_points`/`raw_max` (the exact
 * fraction of a result that came from a grid; absent in a backup ≤58 ⇒ null). Earlier code refuses a v59 backup.
 *
 * Version 58 (retificação no Ensino Superior) adds
 * `status_reason` to each enrolment row (the value `annulled_by_mistake` keeps an annulled enrolment out of
 * the sheets) and the collection `higher_education_corrections`; exam attempts may carry `status = annulled`
 * and the history the actions `exam_annulled`/`exam_restored`. Earlier code refuses a v58 backup.
 *
 * Version 57 (Fase 1 dos registos — quick phrases, the
 * materials of a situation, the unavailable equipment, the lesson of origin) adds VALUES — the kinds
 * `behaviour_observation`, `engagement` and `equipment_unavailable` in `evidence_records[].kind` and
 * `not_applicable` in `homework_status` — and four FIELDS to each `evidence_records` row: `unavailability_reason`
 * (only for `equipment_unavailable`), `quick_phrases` (the KEYS of the chosen phrases, never text),
 * `lesson_ulid` (linked after the lessons are written, only when that lesson travels and is of the same class)
 * and `materials` (`{material_key, label}`, the label as it was when recorded). The materials travel INSIDE
 * their record and are written only with a record written as new: an existing, deleted or invalid record
 * never receives materials from the file. It also adds the `record_material_preferences` collection (the
 * exporter's own customisation of the materials catalogue in the exported organization), written for the
 * account that confirms and only where it has no choice of its own yet. The same increment adds `severity_scheme`
 * to each `evidence_records` row (null = the historical G2 label, '2026-12' = «Advertência (G2)») and the
 * `evidence_record_consequences` collection (`consequence_ulid`, `fact_ulid`, `created_by_email`: a warning G2 and
 * the fact that motivated it), written only between two records the same restore writes as new and valid — any
 * other link is dropped and counted in the summary. Absent in a backup ≤56 ⇒ null, no materials, no preferences
 * and no links.
 * Earlier code refuses a v57 backup (unsupported newer) — it would read the new kinds as unknown and drop the
 * records.
 *
 * Version 56 (Ensino Superior, E5) makes the academic year
 * identified by (level, institution, designation) instead of the designation alone: every row that points at a
 * year (`academic_periods`, `assessment_profiles`, `classes`, `reports`) carries, next to the `academic_year`
 * designation, the stable reference `academic_year_ulid`; every `academic_years` row carries `institution_key`
 * (the normalised institution name, derived: a key that does not match the name is refused). It adds the
 * collection `higher_education_score_events` (`ulid`, `class_ulid`, `enrollment_ulid`, `subject` score|improvement|
 * exam|exam_decision, `component_ulid`, `exam_attempt_ulid`, `action`, the previous/new status, value and portfolio
 * points as exact decimal text, `max_score`, `justification`, `reason` — in the clear, like the other sealed
 * columns —, `operation_ulid`, `recorded_by_email`, `created_at`), restored append-only and never duplicated, and
 * `revision` on every `higher_education_regimes` row (≤55 ⇒ 1). A backup ≤55 resolves the year by designation
 * WITHIN the file and level, and each cell it writes gets one history line «Importado de cópia (esquema N)» that
 * records the value as it is and never changes one. Earlier code refuses a v56 backup (unsupported newer).
 *
 * Version 55 (Ensino Superior) adds, to
 * every `academic_years` row, `education_level` (`school` or `higher`) and `institution_name` (text ≤160 or
 * null), and five collections: `higher_education_regimes` (one per class: `ulid`, `class_ulid`, the
 * thresholds `global_minimum`, `improvement_max`, `exam_minimum`, `exam_max_score`, `portfolio_cap`, the
 * `criteria` list and the two dates), `higher_education_components` (`ulid`, `regime_ulid`, `label`,
 * `position`, `weight`, `minimum_value`, `minimum_base`, `max_score`, `allows_portfolio`),
 * `higher_education_component_scores` (`component_ulid`, `enrollment_ulid`, `score`, `status`
 * recorded|absent|alternative, `portfolio_points`), `higher_education_improvements` (`class_ulid`,
 * `enrollment_ulid`, `value`, `justification`) and `higher_education_exam_attempts` (`ulid`, `class_ulid`,
 * `enrollment_ulid`, `season` normal|appeal|special, `taken_on`, `score`, `status` recorded|absent) — all of
 * them with `recorded_by_email` (except regimes and components) and the dates of creation and change.
 * Every DECIMAL travels as exact text («9.50»), never as a float. They travel whenever they exist, whether
 * or not the organization still has the `higher_education` capability, and are restored without asking for
 * it (revoking the capability closes the area, not the data); every exam attempt is kept. A year without
 * the new fields (a backup ≤54) restores as `school`/null. Absent in a backup ≤54 ⇒ nothing. Earlier code
 * refuses a v55 backup (unsupported newer): it would otherwise restore a higher education year as a school
 * year and drop every grade. Version 54 (0.303.0 — the types of a collaboration request) adds
 * `kind_other` to the `collaboration_requests` and `direct_collaboration_requests` collections: the author's
 * specification of the type `other` (at most 120 characters, required for that type, null otherwise). The five older
 * types stay valid as historical types. Absent in a backup ≤53 ⇒ null. Earlier code refuses a v54 backup (unsupported
 * newer).
 *
 * Version 53 (0.287.0 — the reading anchor of a measure, E17;
 * docs/domain-model.md §10.1) adds the `intervention_reading_anchors` collection: for a measure that was born of a
 * reading of results, where it was read (`source_kind` `moment` with a `moment_ulid`, or `live`), the domain
 * (`domain_ulid`, null = overall result), the `criterion` the students were chosen by, the `read_on` date, a minimal
 * `basis` and, for a live reading only, the `student_values` of the measure's students (`enrollment_ulid`, `value`,
 * `band_code`, `band_label`; a missing value is null, never zero). A moment never copies values: they stay in the
 * moment's frozen content. Absent in a backup ≤52 ⇒ nothing (a measure without an anchor, as always). Earlier code
 * refuses a v53 backup (unsupported newer).
 *
 * Version 52 (0.274.0 — reports on a consolidated moment;
 * docs/domain-model.md §10.8) adds two optional FIELDS to each `assessment_moments` row — `statistics` and
 * `statistics_hash`, the class statistics reading frozen at consolidation, in the shape of an interim
 * snapshot, with a canonical hash that is checked on restore — and one to each finalized `reports` row,
 * `assessment_moment_ulid`, the version of the moment a historical report rests on. Absent in a backup ≤51 ⇒
 * null (no reading; a report without a moment). A report whose moment neither comes in the file nor exists in
 * the account is restored without a base; its finalized document is never affected. Earlier code refuses a v52
 * backup (unsupported newer).
 *
 * Version 51 (0.266.0 — exceptions to the application of
 * an adaptation; docs/domain-model.md §10.1) adds the `assessment_adaptation_exceptions` collection: what the
 * teacher recorded as NOT having gone as planned, per element of assessment, enrolment, measure and adaptation
 * code — `outcome` (`not_applied`, `applied_differently`) and an optional `note`. Only those whose measure
 * travels in the same file. The absence of a row never means the adaptation was applied. Absent in a backup ≤50
 * ⇒ nothing. Earlier code refuses a v51 backup (unsupported newer).
 *
 * Version 50 (0.264.0 — curricular adaptations;
 * docs/domain-model.md §10.14, §10.15) adds three optional text FIELDS to each measure, of a class
 * (`interventions[]`) and of an accompaniment (`accompaniments[].measures[]`): `curricular_changes`,
 * `curricular_expectations` and `curricular_assessment`; and `student_goals[].measure_ulids`, the measures
 * that serve the goal and travel in the same file. Absent in a backup ≤49 ⇒ null / none; a malformed one is
 * dropped on its own, never the measure. Earlier code refuses a v50 backup (unsupported newer).
 *
 * Version 49 (0.260.0 — direct collaboration in the
 * contexts it starts from; docs/colaboracao-entre-contas-pessoais.md) adds three FIELDS to each row of the
 * read-only `direct_collaboration_requests` collection: `moment_on` (date), `moment_starts_at` and
 * `moment_ends_at` («HH:MM», both or neither, only with the day). The requester's LOCAL LINK to the student, the
 * measure and the assessment element (`direct_collaboration_request_links`) does NOT travel, like the links of
 * internal requests. The collection is still never restored; absent in a backup ≤48 ⇒ nothing; earlier code
 * refuses a v49 backup (unsupported newer), as with every version.
 *
 * Version 48 (contributo 3 — measures and
 * adaptations organised by the law; docs/legal-frameworks.md) adds no field: it adds VALUES to the existing
 * `evaluation_adaptation_code` of interventions — the alíneas of artigo 28.º the catalogue did not have
 * (`diversified_collection_instruments`, `accessible_formats`, … `enlarged_tests`). A reader ≤47 would not know
 * them and would set the row aside, so — as with v31 and v44 — earlier code refuses a v48 backup (unsupported
 * newer). A backup ≤47 restores exactly as before.
 *
 * Version 47 (direct collaboration between personal
 * accounts; docs/colaboracao-entre-contas-pessoais.md) adds the `direct_collaboration_requests` collection: the
 * direct requests in which the exporter took part, with what each party wrote and the events (`by`: `self` or
 * `counterpart`). It is a READ-ONLY record: no restore recreates relationships or requests (the other party is not
 * in the file), so the importer reads past it. Absent in a backup ≤46 ⇒ nothing; earlier code refuses a v47 backup
 * (unsupported newer).
 *
 * Version 46 (E14-3, E14-5 — moment and completion of
 * collaboration requests) adds FIELDS to the existing `collaboration_requests` rows: `moment_on` (date),
 * `moment_starts_at` and `moment_ends_at` («HH:MM», both or neither, only with the day, end after start) and
 * `completed_on` (the day the intervention happened); and one VALUE to `events[].type`: `moment_changed` (the
 * requester set, changed or removed the moment; a fixed sentence, no free text). The support session referred to
 * on completion does NOT travel, like the links to a measure or an assessment element. Absent in a backup ≤45 ⇒
 * null, never an error; earlier code refuses a v46 backup (unsupported newer).
 *
 * Version 45 (several responsibilities in
 * one accompaniment; docs/domain-model.md §10.11) adds ONE field to each row of `accompaniments`:
 * `responsibilities`, the list of the accompaniment's responsibilities (closed vocabulary, no
 * repeats, never empty, in the vocabulary's order). `responsibility` is still written — the
 * principal one, the first of the list — so the row stays readable by its old name. A backup ≤44
 * has no list: the single `responsibility` is read as a list of one and restores exactly as before.
 * Restoring twice never duplicates a line of the list. v45 is refused by earlier code (unsupported
 * newer), which would otherwise restore a single responsibility and drop the others in silence.
 * Version 44 (E14 — collaboration requests and
 * assessment) adds NO field and NO collection: it adds VALUES to one that already existed. An event of
 * a collaboration request (`collaboration_requests[].events[].type`) can now be `due_changed` (the
 * requester changed or removed the due date; `from_status`/`to_status` do not change and `note` is a
 * fixed sentence with the dates) or `commitment_cancelled` (only in internal requests, which never
 * travel — listed because the validator accepts the whole closed list). Why the version goes up: a
 * new value in an existing field is a fact a v≤43 reader cannot read (it would drop the event in
 * silence), like v31 — so earlier code refuses a v44 backup (unsupported newer). The link from a
 * request to the assessment element it started from (`instrument_id`) does NOT travel, like the link
 * to a measure. A backup ≤43 restores exactly as before.
 * Version 43 (E13, EE17 — the bank of resources
 * and strategies) adds two collections. `pedagogical_resources`: the exporter's OWN resources in the
 * organization (`ulid`, `author_email`, `kind`, `title`, `description`, `url` — http/https only —,
 * `source`, `licence_note`, `tags[]` of `{facet, value}`, `shared`, `archived`, `favourite`), never a
 * colleague's; `pedagogical_resource_links`: the references to THOSE resources in the exporter's own
 * goals (`target = student_goal`) and diary sessions (`target = occurrence`), by ulid
 * (`resource_ulid`, `target`, `target_ulid`). Restorable only into a PERSONAL organization, for the
 * same account (a resource that was shared comes back private); in an institution every resource row is
 * `unsupported`, with the reason. Same ulid of this account, or the same kind + title + link, is
 * `existing` (never duplicated). A reference is restored only when BOTH the resource and its target were
 * written or found by the same restore, otherwise it is dropped — never an invalid reference. Absent in
 * a backup ≤42 ⇒ none of it, never an error; v43 is refused by earlier code (unsupported newer).
 * Version 42 (E14 — collaboration requests, first
 * version) adds the `collaboration_requests` collection: the exporter's OWN EXTERNAL requests (prepared in a
 * personal account, never sent by the app) — `ulid`, `author_email`, the context (`accompaniment_ulid`, carried
 * in `accompaniments`, OR `class_ulid` + `student_ulid`, carried in `classes` and `students`), `kind`,
 * `external_recipient`, `purpose`, `observations`, `strategies_tried`, `due_on`, `status` (prepared, sent,
 * answered, completed, withdrawn), `status_changed_at`, `created_at` and `events[]` (`type`, `from_status`,
 * `to_status`, `note`, `occurred_at`). Internal requests of an institution never travel (they have other
 * parties and their notes). Restorable only into a PERSONAL organization, for the same account, with the
 * context this restore writes or finds (never a broken reference); the request keeps its ulid unless it exists
 * in another organization, the events get new ones; in an institution every row is `unsupported`, with the
 * reason. Absent in a backup ≤41 ⇒ none, never an error; v42 is refused by earlier code (unsupported newer).
 * Version 41 (§10.22 — the students' pedagogical
 * notebook) adds the `student_notebook_entries` collection: the exporter's OWN LIVE entries (a deleted one
 * is a decision, not a fact to carry) about the students the file carries — `ulid`, `student_ulid`,
 * `author_email`, `kind`, `body`, `occurred_on`, `context` (`class` | `accompaniment` | `general`),
 * `class_ulid` (an exporter's class, in `classes`) or `accompaniment_ulid` (an exporter's accompaniment, in
 * `accompaniments`), `scope` (`private` | `accompaniment` | `student_teachers`), `created_at`,
 * `edited_at`. A context the file does not carry is written as `general`. Restorable only into a PERSONAL
 * organization, for the same account, onto a student this restore writes or finds; the same ulid already
 * in the destination (deleted ones included) is `existing`, never duplicated; in an institution every row
 * is `unsupported`, with the reason. On restore a context the destination lacks becomes `general`. Absent
 * in a backup ≤40 ⇒ none, never an error; v41 is refused by earlier code.
 * Version 40 (consolidation of the accompaniment)
 * adds two optional things and changes no existing one. On `accompaniment_syntheses`, a `status`
 * (`finalized`, the v38 row, also when absent; or `draft`) and the exporter's OWN DRAFTS: the same
 * envelope (`ulid`, `accompaniment_ulid`, `author_email`, `title`, `scope_label`, `starts_on`,
 * `ends_on`, `created_at`) plus `preset`, `based_on_ulid` and `sections[]` (`key` — one of the
 * `synthesis_*` keys —, `heading`, `position`, `included`, `body`, `generated_body`, `edited`,
 * `sources`, `data`), never a document nor a hash. Restored as drafts, never finalized, into a
 * PERSONAL organization for the same account (same anchor rules); the same draft under another ulid is
 * recognised by anchor + interval + `created_at` (kept on restore). On `student_goals`,
 * `continued_from_goal_ulid` (null unless the goal it continues is also in the file): linked after every
 * goal is written, or restored as no link — never an invalid reference. Report contents are encrypted
 * at rest since this version, and still travel IN CLEAR inside the file (the file is the portable form).
 * Absent in a backup ≤39 ⇒ finalized syntheses only and no link, never an error. Every new field is read
 * with a default. v40 is refused by earlier code
 * (unsupported newer), which would otherwise drop the drafts in silence.
 * Version 39 (E13, contributo 1, decisão 5 — the
 * pedagogical profile) adds the `student_pedagogical_profiles` collection: per student the file carries
 * (a student of the exporter's classes or of one of their accompaniments), ONLY the parts the exporter
 * wrote last — `ulid`, `student_ulid`, `author_email`, `interests` and `interests_updated_at`,
 * `strengths` and `strengths_updated_at`, `activities_updated_at` and nested `activities[]` (`ulid`,
 * `kind` — only `extracurricular` —, `label`, `weekday`, `starts_at`, `ends_at`, `note`). A row with
 * no part left is not written. Restorable only into a PERSONAL organization, for the same account, onto
 * a student this restore writes or finds (file students, the accompaniments' students, or an existing
 * one by ulid); a student who already has a profile keeps it (`existing`, never merged nor duplicated);
 * in an institution every row is `unsupported`, with the reason. An activity of any other kind is left
 * out (reported). Absent in a backup ≤38 ⇒ none, never an error; v39 is refused by earlier code.
 * Version 38 (E13, contributo 1, decisão 1 — the
 * evaluation syntheses) adds the `accompaniment_syntheses` collection: the exporter's OWN FINALIZED
 * syntheses (`ulid`, `accompaniment_ulid` — the anchor, carried in `accompaniments` —, `author_email`,
 * `title`, `scope_label`, `starts_on`, `ends_on`, `created_at`, `finalized_at`, `document_version`, the
 * frozen `document` and its `document_hash`, `based_on_ulid`). Drafts never travel (like reports). The
 * hash must match the document, or the row is refused. Restorable only into a PERSONAL organization, for
 * the same account, copied as frozen (never recomposed); in an institution every row is `unsupported`,
 * with the reason. Absent in a backup ≤37 ⇒ none, never an error; v38 is refused by earlier code.
 * Version 37 (E13, contributo 1, decisão 4 — the
 * diary with tags) adds two collections and three optional fields. `diary_tags`: the exporter's OWN
 * personal tags (`ulid`, `author_email`, `label`, `area`, `default_sentence`, `archived`, `favourite`,
 * `hidden`); `diary_tag_preferences`: the exporter's favourite/hidden marks on the SYSTEM set, by the
 * stable `system_code` (system tags never travel: every destination has them). On
 * `timetable_activity_occurrences`, ONLY when the session has tags: `system_tag_codes` and `tag_ulids`
 * (personal, carried in `diary_tags`); on each per-student line, ONLY when set: `appraisal`
 * (`with_difficulty`, `with_some_support`, `as_expected`, `above_expected`). On each `student_goals`
 * row: `worked_in_occurrence_ulids` — the exporter's sessions where the goal was worked. Tags and
 * preferences restore only into a PERSONAL organization, for the same account; in an institution every
 * row is `unsupported`, with the reason, and a session restored there keeps only its system tags. A
 * system code or a session the destination does not have is dropped (never guessed). Absent in a backup
 * ≤36 ⇒ none of it, never an error; v37 is refused by earlier code (unsupported newer).
 * Version 36 (E13, EE10) adds the `student_goals`
 * collection — the exporter's OWN individual goals (`StudentGoal`): `ulid`, `accompaniment_ulid` (the
 * anchor, carried in `accompaniments`; the student is resolved through it), `author_email`, `area`,
 * the texts (`description`, `initial_situation`, `expected_outcome`, `strategies`,
 * `monitoring_criteria`), `starts_on`, `due_on`, the indicator (`indicator_type`, `indicator_unit`,
 * `indicator_target`), `status`, `status_changed_on`, `share_with_class_teachers`,
 * `exporter_responsible`, and nested `observations[]` (`ulid`, `observed_on`, `value`, `scale_level`,
 * `autonomy_level`, `performance`, `note`, `occurrence_ulid`) and `reviews[]` (`ulid`, `reviewed_on`,
 * `decision`, `grounds`) — only the ones the exporter recorded. Restorable only into a PERSONAL
 * organization, for the same account; in an institution every row is `unsupported`, with the reason.
 * An `occurrence_ulid` the destination does not have is restored as no link (the preview says how many).
 * Absent in a backup ≤35 ⇒ zero goals, never an error; v36 is refused by earlier code (unsupported
 * newer), which would otherwise drop them in silence.
 * Version 35 (E13, incremento F) adds, to each of
 * the exporter's own `accompaniments`, the measures ANCHORED ON THE STUDENT in that accompaniment
 * (`accompaniments[].measures[]`: the measure's own fields, its legal framing and stamp, the subjects it
 * applies to by ulid, the short `application_context`, and its `reviews[]`). Restorable only with its
 * accompaniment — into a PERSONAL organization, for the same account; in an institution they are
 * `unsupported`, with the reason. The named responsible professionals do not travel (they are the
 * destination's state). Absent in a backup ≤34 ⇒ none, never an error; v35 is refused by earlier code
 * (unsupported newer), which would otherwise drop them in silence. Version 34 (E13, incremento D) extends the
 * exporter's own `timetable_activities` and `timetable_activity_occurrences`: a support's `modality`, `location`
 * and `participants` (student, entry and exit dates), and the intervention diary on each session —
 * `duration_minutes`, `next_steps`, `share_next_steps`, `not_held_reason`, `rescheduled_from_ulid`,
 * `intervention_ulids` and the per-student `participants` (presence, observation, share) — plus the status
 * `partial`. Absent in a backup ≤33 ⇒ none, never an error. Restorable only into a PERSONAL organization for the
 * same account; in an institution the lines that carry students are `unsupported`. v34 is refused by earlier code
 * (unsupported newer), which would otherwise drop the diary in silence. Version 33 (E13) adds the
 * `accompaniments` collection — the exporter's OWN accompaniments (`Accompaniment`): `ulid`,
 * `professional_email`, a `student` block (`ulid`, `pseudonym_code`, `display_name` — the
 * identification as its author chose it, null for a pseudonym-only student or one the exporter
 * no longer reaches), `responsibility`, `starts_on`, `ends_on`, `ended_at`, `purpose` and
 * `shared_note`. Restorable only into a PERSONAL organization, for the same account; an
 * institution's assignments are the destination's state and are never restored (the preview
 * reports them as not restored). A student the file does not carry is created without any
 * enrolment. Absent in a backup ≤32 ⇒ zero accompaniments, never an error; v33 is refused by
 * earlier code (unsupported newer), which would otherwise drop them in silence.
 *
 * Version 32 adds, to an
 * `intervention_reviews` row, three optional and independent elements — `implementation`,
 * `adequacy` and `decision` (closed lists, null when not recorded; the grounds of a decision are
 * the review's own `notes`). A backup ≤31 reads them as null and restores as before; v32 is refused by
 * earlier code (unsupported newer), which would otherwise drop the decisions in silence.
 * Version 31 adds no
 * field: it adds VALUES to two that exist — `interventions[].support_measure_code` and
 * `interventions[].support_measures[].code` now also carry `psychopedagogical_tutoring`,
 * `flexible_attendance_regime` and `additional_differentiated_curricular_paths`
 * (Decreto-Lei n.º 208/2026, effective 2027-01-01), and `legal_framework_code` may read
 * `pt-inclusive-education-2027`. Absent in a backup ≤30 ⇒ nothing changes, and a v≤30 file restores as
 * before; v31 is refused by earlier code (unsupported newer), which would otherwise write a code it
 * cannot read back. Since v31 an intervention row whose level, measure code or adaptation code this
 * version does not know is reported (invalid row) and left out, never stored. Version 30 adds
 * `assessment_profiles[].archived_at` (ISO 8601 or null): an archived profile stays archived after a
 * restore, so it is not suggested again for new uses. Absent in a backup ≤29 ⇒ null (not archived),
 * and nothing else changes; v30 is refused by earlier code (unsupported newer), which would otherwise
 * drop the field and offer the profile again. Version 29 (E08) adds the
 * `legacy_conversion` ORIGIN to `assessment_moments`: the header that integrates a Pauta or an interim
 * assessment kept before the consolidation (no new column). Such a moment carries exactly ONE Pauta
 * (in the column of its own reading, the other null) or the interim assessment, version 1, never a
 * year-final, and a basis that says `legacy`. A backup ≤28 restores as before (and the app then
 * converts the loose records it brought, see ConvertLegacyAssessmentRecords); v29 is refused by
 * earlier code (unsupported newer): it would otherwise reject the origin and leave the Pautas loose.
 * Version 28 (E08) adds, to an
 * `evaluation_sheet_exports` row, `interval_starts_on` and `interval_ends_on` — the interval of a
 * custom moment's reading — both null or both a date with start ≤ end, and coherent with the
 * frozen payload (`payload.interval`) and with the moment that holds the Pauta (a `custom` moment
 * with the same interval). A backup ≤27 reads them as null and restores as before; v28 is refused by
 * earlier code (unsupported newer): it would otherwise restore an interval's Pauta as the unit's.
 * Version 27 (E08) adds, to a
 * year-final `assessment_moments` row, the frozen continuous assessment of the Quadro Síntese:
 * `synthesis` (a self-contained, versioned document) and `synthesis_hash` — both or neither, only
 * on a `year_final`, and the hash must match the content as read back (restore only inserts, never
 * recomputes). They travel with the moments, so when the Pautas and moments are left out for size
 * they go too (all or nothing). A backup v25/v26 restores as before (read as no synthesis) and v27
 * is refused by earlier code (unsupported newer). Version 26 (E08) adds the
 * ANNULLED state to `assessment_moments` (a third status next to valid and superseded) and its
 * three facts — `annulled_at`, `annulled_by_email` (resolved exactly like `confirmed_by_email`,
 * never the account that imports) and `annulment_reason` (the teacher's own text) — and accepts
 * a basis v2, which carries the rectification block (what changed in the criteria). A chain has
 * at most one annulled version, always its last, and then no valid one. A backup v25 restores
 * as before and is refused by earlier code (unsupported newer). Version 25 (E08) adds two
 * collections: `evaluation_sheet_exports` (the saved Pautas, with their frozen payload
 * and hash — the Excel of an export never travels) and `assessment_moments` (the header
 * of a consolidation moment: type, title, dates, content by ulid, basis and its hash, the
 * chain of versions with the teacher's rectification reason, status and who confirmed).
 * Facts only; nothing is recalculated, consolidated or rectified by a restore, and the
 * author is never the account that imports. Absent in a backup ≤24 (read as empty lists).
 * A backup v25 is refused by earlier code (unsupported newer): it would otherwise leave
 * the Pautas without their header. Version 24 adds the
 * `lesson_reminders` collection — the teacher's personal reminders on a lesson
 * (`LessonReminder`, issue #76): `ulid`, `lesson_ulid`, `body`, `owner_email`
 * and the two dates. Only the exporter's own reminders travel, never a
 * colleague's nor a legacy one without an owner; and `lesson_summaries[]` no
 * longer carries `private_notes`. On restore the owner is always the account
 * that imports (the file is that teacher's personal export). A backup ≤23 that
 * still carries `lesson_summaries[].private_notes` is read as a reminder of the
 * account that imports, on a lesson whose summary is restored as new. Absent in
 * a backup ≤23 (read as an empty list). A backup v24 is refused by earlier code
 * (unsupported newer): it would otherwise drop the reminders silently.
 * Version 23 adds the
 * `instrument_student_comments` collection — the teacher's private comment on a
 * student in an element of assessment (`InstrumentStudentComment`): `ulid`,
 * `instrument_ulid`, `enrollment_ulid`, `body` (up to 10000 characters since 0.33x — 2000 before; the limit only rose, no schema bump), the two
 * dates and the authors as emails. One per (instrument, enrolment); an empty
 * comment is never exported. Absent in a backup ≤22 (read as an empty list):
 * nothing is restored and nothing at the destination is deleted because of it.
 * A backup v23 is refused by earlier code (unsupported newer): it would
 * otherwise drop the comments silently. Version 22 adds the
 * teacher's private note on a question/criterion of a correction grid:
 * `instrument_items[].criterion_note` (text up to 10000 characters since 0.33x — 2000 before; the limit only rose, no schema bump — or null).
 * Pedagogical metadata, never about a student; absent in a backup ≤21 → null,
 * and nothing else changes. A backup v22 is refused by earlier code
 * (unsupported newer): it would otherwise drop the column silently.
 * Version 21 adds the
 * cause of a lesson that was planned and not held (`outcome = not_held`):
 * `lessons[].outcome_cause`, `outcome_teacher_situation` and
 * `outcome_cause_note`, together with the new outcome value. Absent in a backup
 * ≤20: all null, and nothing else changes. A row that breaks the coherence
 * (cause without `not_held`, situation without `strike`, `other` without a
 * description) is an invalid row, never a refused file. A backup v21 is refused
 * by earlier code (unsupported newer): it would otherwise drop the new columns
 * silently and read `not_held` as an unknown outcome. Version 21 also carries the optional
 * `lesson_outcome_rectifications` collection (the history of the corrections of the exporter's
 * own lessons): additive, absent ⇒ none, and v21 was never published without it. Version 20 adds the
 * chain of rectifications of the classifications — a published decision that
 * was corrected is not edited, a new row replaces it and the old one stays as
 * history: `classifications[].rectifies_ulid` (the row this one replaces),
 * `rectification_reason` (one of `RectificationReason`), `rectification_note`,
 * `rectified_by_email` and `rectified_at`, alongside the `superseded_by_ulid`
 * and `status = superseded` that were already there. The four facts come
 * together or not at all; the chain is restored whole, from the oldest row to
 * the newest, or not at all. Absent in a backup ≤19: no rectification, and the
 * classifications are read exactly as before. A backup v20 is refused by earlier
 * code (unsupported newer). Version 19 adds the
 * `timetable_activity_occurrences` collection — the teacher's own per-session
 * records of their «outras atividades» (`TimetableActivitySession` in the
 * database; named «occurrences» in the file because `SecretScanner` refuses any
 * key that contains `session`): `ulid`,
 * `author_email`, the optional `activity_ulid`, the copy that identifies the
 * session (`activity_kind`, `activity_title`, optional `class_ulid`, the date
 * and the two times), the `summary`, the `status` (planned, done, not_held) and
 * the optional `sequence_number` — and two keys on `timetable_activities`,
 * `numbering_enabled` and `numbering_start` (absent → off, from 1). The
 * `club` kind arrives with it. Exported only for the exporting account and
 * restored only by that same account; a session whose activity is not
 * restorable is kept as an orphan, identified by its copy. Absent in a backup
 * ≤18 (read as an empty list): nothing is restored and nothing at the
 * destination is deleted because of it. A backup v19 is refused by earlier
 * code (unsupported newer). Version 18 adds
 * `lessons[].lesson_number_end` and `lessons[].lesson_number_manual` — a lesson
 * that corresponds to several lessons («11–12») and the number the teacher
 * wrote by hand (never recalculated). Absent in a backup ≤17 → no end and not
 * manual; nothing else changes. Copied as they are on restore, never
 * renumbered. Version 17 adds the
 * `timetable_activities` collection — the teacher's own non-teaching activities
 * of the timetable (`TimetableActivity`: direção de turma, apoio, reuniões):
 * `ulid`, `author_email`, `kind`, `title`, optional `class_ulid`, the weekday,
 * the two times and the optional validity window. Exported only for the
 * exporting account and restored only by that same account. Absent in a
 * backup ≤16 (read as an empty list): nothing is restored and nothing at the
 * destination is deleted because of it. Version 16 adds
 * `self_assessment_responses[].numeric_value` — the number a student wrote on a
 * scale without levels (0–20, a percentage, a scale of the organization's own),
 * as a decimal string (DECIMAL(6,3)), null when the answer is a level or a
 * text. Absent in a backup ≤15 → null; nothing else changes. Version 15 adds the
 * follow-up of the logbook — `record_followup_cases` (student × class ×
 * period × category, with the alert) and `record_followup_confirmations`
 * (the teacher's «Registado no Inovar» declarations, undone ones included,
 * with who/when as emails and the occurrences each one covered). Absent in a
 * backup ≤14 (read as empty lists): nothing is restored and nothing in the
 * destination's follow-up is changed or deleted because of it. Version 14 adds the
 * `class_notebook_entries` collection — a teacher's own private notebook of
 * the class (`ClassNotebookEntry`): `ulid`, `class_ulid`, `author_email`,
 * `title`, `body`, `is_pinned` and the three dates. Exported only for the
 * entries the exporting account wrote, and restored only by that same
 * account (the notebook is private to its author). Absent in a backup ≤13
 * (read as an empty list): zero entries are restored, never an error, and
 * nothing at the destination is ever deleted because of it. Version 13 adds the
 * `results_analysis_notes` collection — a teacher's own qualitative
 * observations for an instrument's Resultados tab (`ResultsAnalysisNote`,
 * `context_kind = 'instrument'` today). Absent in a backup ≤12 (read as an
 * empty list, the same `?? []` fallback every other optional collection
 * gets): zero observations are restored, never an error, and nothing at the
 * destination is ever deleted because of it. Version 12 adds the
 * legal-framework stamp — `interventions[].legal_framework_code` and
 * `interventions[].support_measures[].legal_framework_code` — the version of
 * the law a legal framing was decided under. Absent in older backups, read as
 * null, which means exactly what it meant before the stamp existed: the
 * applicable regime is resolved from the intervention's own `started_on`.
 * Version 11 adds
 * `lessons[].outcome`, `outcome_reason`, `outcome_note`, `outcome_recorded_at`
 * and `outcome_recorded_by_email` (absent in older backups: a `taught` status
 * reads as outcome `taught`, anything else as not yet closed). Version 10 adds
 * `recurring_lesson_slots[].split_lesson_key` and `lessons[].lesson_unit_key`
 * (absent in older backups, read as null). Version 9 adds
 * lessons and attendance — `class_groups`, `class_group_memberships`,
 * `recurring_lesson_slots`, `cancelled_lesson_occurrences`, `lessons`,
 * `lesson_summaries`, `lesson_plans`, `lesson_attendances` — none of which
 * existed in any earlier backup (docs/backup-schema.md, "Aulas e
 * assiduidade"). Version 8 adds
 * `classes[].is_support_class` (absent in older backups, read as false).
 * Version 7 adds
 * intervention batch provenance and multiple legal support measures. Fatia "multi-grade
 * profiles" adds `assessment_profiles[].grade_levels` (a profile may now
 * cover more than one grade level) alongside everything schema_version 5
 * already restored: the "schema v2" capability tier of Fatia 6.2
 * (docs/backup-schema.md) — first-class academic years and subjects, plus
 * the schema v4 assessment structure (profiles/domains/scales),
 * elements/items/scores, persisted classifications, self-assessments,
 * interim assessments, pedagogical records and finalized reports, alongside
 * everything schema_version 3 already restored. MINIMUM_SUPPORTED (2) is the
 * oldest shape this importer still reads — schema_version 2/3 backups
 * ("schema v1" tier) carry none of the new pedagogical collections at all,
 * so every new collection key is simply absent from their JSON; `?? []`
 * fallbacks throughout ValidateBackupPayload/BuildImportPlan turn that
 * absence into empty arrays automatically — no separate v1/v2 validator or
 * importer class, no branching on schema_version anywhere in the pipeline.
 * A schema_version ≤5 backup lacks `assessment_profiles[].grade_levels`
 * entirely but still carries the old singular `grade_level`;
 * ValidateBackupPayload reads both, so restoring one such backup still
 * recovers the (at most one) grade level it had. A schema_version 2 backup
 * additionally lacks `enrollments[].enrolled_on`, so rows that would need it
 * to be CREATED stay `unsupported`; everything else restores normally at
 * whatever tier the backup actually carries.
 */
enum BackupSchemaCompatibility
{
    case Supported;
    case LegacyCompatible;
    case UnsupportedNewer;
    case Invalid;

    public const int CURRENT = 63;

    public const int MINIMUM_SUPPORTED = 2;

    public static function for(mixed $schemaVersion): self
    {
        if (! is_int($schemaVersion) || $schemaVersion < self::MINIMUM_SUPPORTED) {
            return self::Invalid;
        }

        if ($schemaVersion > self::CURRENT) {
            return self::UnsupportedNewer;
        }

        return $schemaVersion === self::CURRENT ? self::Supported : self::LegacyCompatible;
    }

    public function isReadable(): bool
    {
        return $this === self::Supported || $this === self::LegacyCompatible;
    }
}
