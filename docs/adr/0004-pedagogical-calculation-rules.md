# ADR-0004 — Pedagogical calculation rules and student-identity encryption

- **Status:** Accepted
- **Date:** 2026-07-18
- **Deciders:** Pedro Alves (product owner)

## Context

Two sets of decisions were pending that the spec forbids inventing:

- **Calculation rules (§1, §13.3):** the domain model (`docs/domain-model.md` §13) listed four questions (Q1–Q4) that block the calculation engine (Fase 2). Their columns exist on `assessment_profile_versions` but were left nullable until decided.
- **Student-identity encryption (§22.3, §31):** storing a student's name requires a proposal before implementing field encryption; §31 lists it among decisions not to take alone.

## Decisions

### Calculation rules — the defaults for every new profile version

These are versioned with the profile (frozen on activation) and editable per version later. New versions are created with them (`ProfileBuilder::create`).

| Rule | Decision | Column value |
|---|---|---|
| **Scale bands (Q1)** | **No automatic conversion.** The system shows the raw value (%); the teacher assigns the level. Complies with §10.4 — no converting descriptors without approved config. | `scale_levels.band_min/max_normalized` stay `NULL`; `normalized_value` `NULL`. The engine returns the raw value and never guesses a level. |
| **Absences (Q2)** | **Exclude and warn.** An absence does not enter the denominator and the system flags insufficient coverage. Never a silent zero. | `absence_mode = 'exclude_all_warn'` |
| **Rounding (Q3)** | **Half up, final only, 0 decimals.** Intermediate values keep full precision; only the final classification is rounded to an integer. | `rounding_mode = 'half_up'`, `rounding_stage = 'final_only'`, `rounding_scale = 0` |
| **Accumulated result (Q4)** | **All valid year elements.** The accumulated result reprocesses every valid assessment element of the year (1st + 2nd semester) as one set with the profile's weights — the literal reading of "todas as aprendizagens do ano letivo". Not an average of period averages. | `accumulated_mode = 'all_valid_year_elements'` |

**Revision — 2026-07-27 (Q1):** the original 2026-07-18 decision remains the default for scales without configured bands, but is superseded for the system scale «Escala 1 a 5». Its approved inclusive normalized bands are: level 1 «Fraco» `0.000000–19.499999`; level 2 «Insuficiente» `19.500000–49.499999`; level 3 «Suficiente» `49.500000–69.499999`; level 4 «Bom» `69.500000–89.499999`; level 5 «Muito Bom» `89.500000–100.000000`. The 0–20, percentage, and custom numeric scales remain without automatic qualitative conversion.

These are defaults, not hard-codes (§4.3): a version can carry different values, and the columns are `CHECK`-constrained to their allowed sets.

**Revision — 2026-09-06 (Q3, Q4 and `period_result_mode`): the columns accept what the engine does not compute, so activation now refuses it.**

The sentence above was true of the schema and false of the engine, and an audit
found the gap. `CalculationEngine` implements exactly one combination — period
result by weighted domain average, accumulated over all valid year elements,
rounded once at the final proposal. The other `CHECK`-allowed values were read
from the column, carried into `CalculationRule`, and then ignored:
`accumulated_mode` and `period_result_mode` had no reader in the calculation at
all, and `rounding_stage` reached the engine only to be **written into the
explanation** that freezes into `calculation_snapshots` — so a snapshot could
state a rounding stage that never ran.

Nothing wrong reached production (all ten profile versions carried the
implemented values, and no snapshot existed), and implementing the missing
modes was not an option here: choosing how `last_period_only` or
`simple_domain_average` should behave is a pedagogical decision, and §1 says
those are not invented. So:

- `ActivateProfileVersion::guardSupportedRules()` refuses to activate a version
  whose rule the engine does not implement, naming the field and the value. A
  `NULL` column is not a different rule — it is unset, and takes the approved
  default above.
- The engine's explanation reports the rounding stage it **applied**
  (`CalculationEngine::ROUNDING_STAGE_APPLIED`), never the configured column.
  The historical record cannot claim a rule that did not run.

The columns stay, with their `CHECK` sets intact: the day a mode is approved,
implementing it means removing one line from `SUPPORTED_RULES`. Until then the
product refuses loudly instead of computing quietly by another rule.

**Revision — 2026-12-25 (Q3, D-3 of DEC-RESP-20261225-L): the canonical value is rounded to six decimals, not truncated.**

«Intermediate values keep full precision» was not literally true: the engine handed out each domain's percentage and the global one cut (truncated) to six decimals. A result exactly at 69.5 % arrived as 69.499999 (the domain value 47/60 = 78.333333 was already truncated to six decimals before being weighted) and the proposal came out 69, not 70; 49.5 % came out «Insuficiente». The product owner approved rounding half up to six decimals in engine 1.2 (not yet published, so no 1.3). `CalculationEngine::canonical()` now does it at the two points that truncated (domain and global), and at the values in the same unit computed outside the engine: the continuous-assessment average (`ContinuousAssessment`, from which every unit after the first takes its proposal — before, 40 × 67.5 + 60 × 70.833333 gave 69.4999998, which fell in the gap between the bands 69.499999 and 69.5 and had no level), each element's percentage (`EvaluationSheetElements`) and each domain's contribution (`AccumulatedBreakdown`). The bands are contiguous at six decimals, so a canonical value always falls in one. An exact value with up to six decimals comes out exact; any other changes at most in the sixth decimal (inside the engine: domain +0 or +0.000001, global +0 to +0.000002, never down; the continuous average, previously at ten decimals, can move by less than 0.0000005 either way without crossing a half-up boundary), so the proposal and the level change only at a boundary, upwards. The pedagogical rounding is still one, at the proposal, by the profile version's rule. Confirmed classifications, calculation snapshots and kept sheets are not recalculated (`CanonicalRoundingNoRetroactiveImpactTest`); a production read on 2026-12-24 found 0 of 34 classifications with a truncated value next to a round one.

**Still open (not blocking):** Q5 — the Intuitivo import format. A real anonymized export file is needed before writing the parser; the spec says CSV/XLSX, a mockup shows `.xml`.

### Student identity — Laravel encryption + blind index

`student_identities` (1:1 with `students`, separate table, own Policy) stores:

- `display_name` — encrypted with Laravel's `encrypted` cast. This uses `APP_KEY` via the framework's authenticated encryption (AES-256-GCM), **not** a bespoke scheme — §22.3 forbids hand-rolled crypto.
- `display_name_index` — a blind index (HMAC-SHA256 of the normalized name, keyed by a dedicated app secret) for exact-match search without decrypting (§22.3).
- The pseudonym (`students.pseudonym_code`, e.g. `ALU-7F2K`) is the only student token that ever crosses the AI boundary (§19.3).

**Consequences / follow-ups to document as they land:**
- Key rotation: re-encrypting `display_name` on `APP_KEY` rotation, and rotating the blind-index HMAC key, need a documented procedure before production.
- Backups: encrypted columns are opaque in dumps; restoring requires the matching keys.
- Search is exact-match only via the blind index; partial/sorted search on names is intentionally not supported (it would leak order).
- No health, special-needs or special-category data (§11.3) — a future `student_support_measures` needs its own specification and reinforced protection.

## Rationale

Every calculation rule took the safe, transparent option: nothing is inferred that the teacher did not configure, absences never become silent zeros, and the accumulated result matches the plain meaning of the mockup's own words. The encryption choice keeps identity data separable and protected from day one (§4.4, privacy from the origin) without inventing cryptography.

## Revision — 2026-12-17 (student-identity section: two statements are out of date)

The decision above stands (identity in its own table, `display_name`/`school_number` encrypted, blind index for exact
search). Two sentences written on 2026-07-18 no longer describe the product. The original text is left as written; this
note is what is current.

1. **«The pseudonym (`students.pseudonym_code`) is the only student token that ever crosses the AI boundary.»** It is not,
   and the AI features as built never used it. `pseudonym_code` is a stable internal identifier and is **never
   sent to an AI provider**. What crosses the boundary is, at most, a **positional, ephemeral letter per request**
   («Aluno A», «Aluno B»), built by `App\Support\Privacy\Pseudonyms` from the roster of that one request, kept in memory
   for the duration of the call and used to put names back in the answer. The mapping is not stored and the letter means
   nothing in the next request. This is **pseudonymisation** (art. 4(5) GDPR), not anonymisation. See
   [ai-core-contract.md](../ai-core-contract.md) and [ADR-0007](0007-ai-core-one-gateway-one-policy.md).
2. **«No health, special-needs or special-category data (§11.3) — a future `student_support_measures` needs its own
   specification.»** That specification was written and implemented afterwards: the module «Educação Especial e Inclusão»
   (E13) holds support measures, individual goals, observations, the student notebook and accompaniments, which can
   describe a student's functioning and needs and therefore **may reveal special categories** (art. 9 GDPR) even though
   the product has no clinical field and tells users not to record diagnoses. Protection today: access by an in-force
   accompaniment (no access by membership), field-level encryption of the texts listed in
   [educacao-especial-arquitetura.md](../educacao-especial-arquitetura.md) §6, audit without content, and exclusion from
   every AI context. **Not every free-text field of the measures is encrypted yet** (see that document, §6, «Estado da
   cifra»); the work to extend the encryption is in progress and this note does not describe it as done. The impact
   assessment for this processing is in [aipd-dados-alunos.md](../aipd-dados-alunos.md).

The key-rotation and re-hash procedure listed under «Consequences / follow-ups» is still not a documented, rehearsed
procedure; it remains open.
