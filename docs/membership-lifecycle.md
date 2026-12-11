# Membership lifecycle — Fatia 4

How a person enters and leaves an institutional organization without the
organization's pedagogical work being touched. Retention/backup/export
policy lives separately in [data-lifecycle.md](data-lifecycle.md); this
document is the operational side: who can do what, and what happens to the
data when they do it.

## The rule everything else follows

**Turmas não pertencem ao utilizador. Pertencem à organização.** Leaving or
being removed changes who currently has operational responsibility for a
class — never what already happened. A departure:

- detaches the person's `organization_memberships` row;
- detaches their `class_teachers` rows for that organization's classes only,
  and ends — never deletes — the matching rows of `class_teaching_periods`,
  the history of who was responsible for each class and when (see "Class
  responsibility history" below);
- ends — never deletes — the person's `accompaniments` in that organization
  (`App\Actions\Accompaniments\EndAccompaniment`, audited as `accompaniment.ended`
  with the reason `member_left` or `member_removed`): they stay as the
  institution's history with the original authorship, and whoever accompanies the
  same student next reads the non-private part of it (`docs/domain-model.md`
  §10.11 and §12.4);
- never touches `classes`, `students`, `enrollments`, `evidence_records`,
  `classifications`, `instruments`, `self_assessments`, `interventions`, or
  any `reports` row;
- never rewrites a historical `created_by` / `overridden_by` / `confirmed_by`
  / `causer_id` column anywhere — those FKs are `restrictOnDelete()` on
  purpose (see `docs/domain-model.md`), and stay pointed at the person who
  actually did the thing, forever.

## Leaving (`App\Actions\Organizations\LeaveOrganization`)

A member of an institutional organization who is **not** its owner can leave
it (`POST /organizations/leave`, no `module:institution_admin` gate — this is
available on every plan, not a governance feature). The owner cannot leave
through this or any other path; the action refuses with *"Antes de sair,
transfira a responsabilidade da organização para outro membro."* Guards are
re-checked inside a `DB::transaction()` with the organization row locked, to
close the window between "is this still true" and "make it so."

## Removal (`App\Actions\Organizations\RemoveOrganizationMember`)

The owner removes another member from the Equipa page
(`DELETE /team/members`, owner-only). Same guards as leaving, plus: the
target cannot be the owner (removal is never a disguised way to demote
yourself), and the target must belong to the SAME organization the acting
owner currently owns — a cross-organization id is rejected by the same
`MembershipException` path as every other invalid target, not a bare 404.

## Ownership transfer (`App\Actions\Organizations\TransferOrganizationOwnership`)

The owner transfers `organizations.owner_id` to another current member
(`POST /team/members/transfer-ownership`). Both remain members afterward —
nothing is detached. The organization row is locked for the update, and if
the transferred organization is the caller's own currently-resolved tenant,
`CurrentOrganization` is refreshed in-process so the new authority applies
within the SAME request/response — a redirect back to the Equipa page
immediately reflects who can and cannot act, without waiting for a fresh
request.

## Class reassignment — derived, not stored

A class "needing reassignment" is not a column. It is
`SchoolClass::query()->needingReassignment()`:
`whereDoesntHave('teachers')->whereIn('status', [Preparation, Active])`.
Zero rows in `class_teachers` for a non-archived, non-closed class **is** the
state — nothing to migrate, nothing that can drift out of sync with the
pivot table it's derived from.

Who taught the class before is no longer lost: the detached link leaves an
ended period behind in `class_teaching_periods` (next section). The
reassignment page reads it — and nothing else does — to tell the owner, for
each orphaned class, *«Lecionada por {nome} até {data}»*: the most recently
ended period of an `owner` or `co_teacher` (an observer does not teach the
class). Only the name and the day, in the organization's own time zone. When
the person's account has since been closed and anonymised, the page says *«um
professor que já não está na organização»* instead of a name. A class
orphaned before the history existed, or one that never had a teacher, shows
nothing. "Previous teacher" is never reconstructed from audit events.

The owner assigns a current member to an orphaned class from "Turmas a
Reatribuir" (`GET /classes/reassignment`, `POST
/classes/reassignment/{class}/assign`) — attaches one `class_teachers` row
with `role: 'owner'`, the same role `ClassService::create()` already gives a
class's creator. The target must be a member of the class's own organization;
a class that already has a teacher cannot be reassigned through this path
(it exists specifically to resolve orphaned classes, not to manage
co-teaching generally).

## Class responsibility history (`class_teaching_periods`)

`class_teachers` says who teaches a class **today** and remains the only
source of every permission (`SchoolClassPolicy`). `class_teaching_periods` is
its memory: one row per period in which a person was linked to a class, with
the role of that period, `started_at`, `ended_at` (null = in force), a
closed-list reason for the start (`class_created`, `assigned`, `restored`,
`role_changed`, `backfilled`, `other`) and for the end (`member_left`,
`member_removed`, `role_changed`, `other`), and who performed each act when
known (`started_by`, `ended_by`). Ids only — no names. No `organization_id`:
the organization is reached through the class, exactly as in
`class_teachers`.

**It is a record, not a rule.** No policy reads it; an ended period grants
access to nothing, and someone who left still gets the same 404/403 as
before.

**Written in one place.** The pivot model `App\Models\ClassTeacher` opens a
period on `created`, ends the one in force on `deleted`, and ends one and
opens another when `role` changes. Every path goes through the
`SchoolClass::teachers()` relation and therefore through those events:

| Path | What it records |
|---|---|
| `ClassService::create()` | starts, `class_created`, by the creator |
| `AssignClassTeacher` ("Turmas a Reatribuir") | starts, `assigned`, by the owner who assigned |
| `ExecuteDataImport` (restore into a personal organization) | starts, `restored`, by the importer, counted from the restore |
| `LeaveOrganization` | ends, `member_left`, by the person leaving |
| `RemoveOrganizationMember` | ends, `member_removed`, by the owner who removed |

The reason and the actor come from the path, through
`App\Services\Classes\ClassTeachingHistory::starting()` / `ending()`: they
hold only while the operation runs and are restored afterwards, even when it
throws. A path that says nothing is still recorded, with the reason `other`
and no actor. The same person leaving and being assigned the same class again
is two rows, never one rewritten.

**End of life.** The class key is `CASCADE`, like `class_teachers`:
permanently deleting a class takes its periods with it (what blocks that
deletion is still `SchoolClassHistory`). The person keys are `RESTRICT`, like
every other authorship column: an account with history is anonymised, not
deleted, and the row stays without identifying anybody. Executing a personal
account closure leaves the person's institutional `class_teachers` rows in
place (see [account-closure.md](account-closure.md)), so their periods stay
in force too.

**Not portable.** The history is the organization's record of
responsibilities, not a teacher's pedagogical data: it is not part of
"Exportar os meus dados" and a restore never recreates it — the restore
opens a fresh `restored` period instead.

**Backfill.** The migration opened one period in force for every link that
already existed, counted from the link's own creation, with the reason
`backfilled`. Departures that happened before it are not reconstructed.

**What it is not:** temporary substitution, planned end dates, the return of
the previous teacher, new roles, or any new reading of pedagogical data.
Those depend on functional decisions still open in
[product-direction.md](product-direction.md) §2.4.

## Impersonation

Every mutating action in this fatia — leave, remove, transfer, reassign —
refuses while `session('impersonator_id')` is set, via the shared
`App\Http\Controllers\Concerns\RefusesDuringImpersonation` trait (extracted
from the check `TeamController` already had for invitations). Support acting
on someone's behalf must never look, to the rest of the school, like that
person's own decision.

## Exporting ("Exportar os meus dados")

`App\Actions\DataExports\GenerateDataExport` builds a ZIP synchronously —
there is no queue infrastructure in production use yet, and one teacher's own
classes are a small, bounded dataset. Content is always the requesting
user's own `class_teachers` scope, the exact same access `SchoolClassPolicy`
already grants — an institutional owner receives additional owner-only rows
(team roster, the audit events `AuditEvent::scopeVisibleTo` already lets
them see) but **never** a colleague's pedagogical data. See
[data-lifecycle.md](data-lifecycle.md) for what the export deliberately
excludes and how long the generated file lives. The class responsibility
history (`class_teaching_periods`) is never exported.

## What this fatia does not do

No intermediate roles, no change to `class_teachers.role`'s three values, no
resolution of duplicate students, no rewrite of assessment formulas or
results, no institutional account closure flow (only the retention *boundary
logic* for one, in `App\Support\Retention\ClosureRetention`, unused until
that flow exists).
