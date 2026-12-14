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
  responsibility history" below) — and any substitution that explained one of
  those links stops being in force (see "Substitutions");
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
nothing. "Previous teacher" is never reconstructed from audit events. Under
that line the page also lists the class's **whole history**, oldest first —
who, with which role, from when to when and why — for as long as the class
exists.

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
`role_changed`, `substitution`, `ownership_transfer`, `handover`,
`backfilled`, `other`) and for the end (`member_left`, `member_removed`,
`role_changed`, `substitution_ended`, `ownership_transfer`, `handover_ended`,
`other`), and who performed each act when known (`started_by`, `ended_by`). Ids only — no names. No `organization_id`:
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
| `ClassSubstitutions::start()` | starts, `substitution`, by the owner |
| `ClassSubstitutions::end()` | ends, `substitution_ended` or `handover_ended`, by whoever ended it (nobody, when the effective end was reached) |
| `ClassSubstitutions::transferOwnership()` | previous titular ends with `ownership_transfer` (and, if kept for the handover, starts `handover`); new titular starts `ownership_transfer` |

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

**What it is not:** a rule. Substitutions (next section) are written into
it; they are not derived from it.

## Substitutions (`class_substitutions`)

Institutional organizations only. Decided in
[product-direction.md](product-direction.md) §2.7.

**Who.** The owner of the organization starts, changes and ends
substitutions and passes the ownership of a class — one ability,
`manageSubstitutions` (`OrganizationMembershipPolicy`), which is where a
future delegation will be made. It never depends on the absent teacher. The
pages live next to Equipa (`GET /classes/substitutions`,
`GET /classes/substitutions/{class}`), behind the same `institution_admin`
module as "Turmas a Reatribuir", and show the class, its subject and year,
who is linked to it with which role, and the dates — **never pedagogical
content**: managing who teaches a class does not open the class
(`SchoolClassPolicy::view` is still "only my classes"). Every write refuses
during a support session.

**No new role and no new permission.** `class_teachers` remains the only
source of access:

| Situation | Link in `class_teachers` | Row in `class_substitutions` |
|---|---|---|
| Temporary substitute | `co_teacher` — what anyone teaching the class without being its titular already gets | `kind = temporary` |
| Previous titular kept for the handover | `observer` — read-only | `kind = handover` |

The row is what makes a substitute **distinct from a co-teacher**: it says
what the link is and until when. Class pages show the teachers with the role
in words ("Titular", "Substituto(a)") whenever a substitution is in force,
and the substitute reads who they are substituting and until when.

**Temporary substitution.** `POST /classes/substitutions/{class}` attaches a
member who is not yet linked to the class, starting **today**. The class
must be open (not archived) and have a titular, who **keeps the ownership
and the access**.

**Expected end vs effective end.**

- `expected_end_on` is information. It produces a pending item for the owner
  ("Fim previsto ultrapassado", "Fim previsto em N dias") and **never removes
  access**.
- `ends_on` is the **last day of access, inclusive**, in the organization's
  own calendar day (`Organization::today()`). It may be set in advance and
  changed (`PUT /classes/substitutions/{class}/{substitution}`). The day
  after, the link is deleted and access ends.

**The guarantee that access ends, even if the scheduler never runs.**
Access is read from `class_teachers` in dozens of places, so nothing is
taught what an effective end is: the overdue link is simply deleted before
any of them runs. `ClassSubstitutions::expireDue()` is called by

1. the scheduled command `classes:end-due-substitutions` (hourly, because
   "today" is each organization's day), for everybody; and
2. the `EndDueClassSubstitutions` middleware, on **every authenticated
   request**, for the person making it — one indexed query, almost always
   empty.

The second is the guarantee: a person whose last day has passed cannot make a
request that still finds the link. The first only keeps what other people
see up to date.

**Ending now.** The owner ends a substitution at once
(`DELETE /classes/substitutions/{class}/{substitution}`); the substitute, or
the previous titular in a handover, can leave on their own
(`DELETE /classes/{class}/substitution`).

**Passing the ownership.** `POST /classes/substitutions/{class}/transfer`,
for a class that has a teacher, makes another member its titular. The
previous titular either leaves the class or, with `handover`, becomes an
`observer` until a **mandatory** last day — a bounded, read-only access for
the handover, which the owner may extend or end and which stops by the same
guarantee. A substitute who becomes the titular stops being a substitute
(`became_owner`). "Turmas a Reatribuir" is still the path for a class with no
teacher at all.

**Departures.** When a substitute leaves or is removed from the
organization, the link goes as any other and the substitution ends
(`link_removed`). When the titular leaves while substituted, the class still
has a teacher — it is not orphaned — and the owner passes the ownership.

**What does not pass.** The substitute gets what belongs to the class.
Personal lesson reminders, the class notebook, lesson sequences, other
timetable activities and the reason of a lesson another teacher did not hold
stay with their author (`docs/domain-model.md` §12.5). Authorship never
changes.

**Export.** "Exportar os meus dados" follows `class_teachers`, as always: a
substitute exports the class while they teach it and not afterwards. The
substitution itself is never exported.

**End of life.** Class `CASCADE`, people `RESTRICT`, like `class_teachers`.
A substitution in an archived class still ends on its day.

**Audit.** `class.substitution_started`, `class.substitution_changed`,
`class.substitution_ended` (without a causer when the effective end was
reached) and `class.ownership_transferred` — ids and dates only, no names.

**What the history and the class list say.** The responsibility history tells
how a substitution or handover ended — "na data marcada", "por decisão do
responsável", "por decisão do(a) próprio(a)", "por passar a titular" — read
from `class_substitutions.end_reason` when the history is shown
(`ClassTeachingHistory::timelinesOf()`); the period itself still stores only
`substitution_ended` / `handover_ended`. In `/classes`, only the substitute
sees "Substituto(a) até …" on the card.

**What the returning titular is shown (E15-5).** Nothing is needed to come
back: the titular never lost access. The class page carries a discreet entry,
"Enquanto esteve ausente" ("Trabalho de outros professores" for the substitute
and co-teachers), while a temporary substitution is in force or for 90 days
after it ended; it opens `GET /classes/{class}/trabalho-de-outros`, a derived
read (`ClassOthersWork`, `docs/domain-model.md` §12.6) of what *other people*
created or changed in the class between two dates — by default the last
temporary substitution, from its start to its effective end — always with the
author. Who may open it: whoever teaches the class and is not an observer
(`SchoolClassPolicy::viewOthersWork`). Personal data never appears (reminders,
notebook, per-student comments, sequences, other activities, the reason of a
lesson not held, drafts of other authors' reports, anything from an
accompaniment). After the substitution ends, the titular also reads one line in
the class band ("Durante a substituição de … a …") with "Ver o que foi feito"
and "Dispensar"; the dismissal is kept on the device, per person and
substitution. No notification, no email. The substitute's authorship stays
after their access ends.

**Not done:** a substitution starting on a future date; delegation; a
class-level planning distinct from personal planning.

## Immediate deletion of one's own account

`DELETE /settings/profile` (`DeleteUserAccount`) only works for an account
nothing points at. Whoever taught a class of an institution is in its
responsibility history (people are `RESTRICT`), and any recorded action leaves
the same kind of reference: the request is refused with a reason, nothing is
deleted, and the way out is closing the account, which anonymises it at the
end of the window. The retention rules are unchanged.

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

No intermediate roles, no change to `class_teachers.role`'s three values
(substitutions reuse them), no
resolution of duplicate students, no rewrite of assessment formulas or
results, no institutional account closure flow (only the retention *boundary
logic* for one, in `App\Support\Retention\ClosureRetention`, unused until
that flow exists).
