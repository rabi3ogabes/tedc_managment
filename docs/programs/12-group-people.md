# The people of a group on the programme page

`/admin/programs/{id}` → «المجموعات». Every group now shows who is in it — **المشرف**, **المدربون**, **المتدربون** —
whichever screen put them there.

## Why

A group gets its people from several screens, and the tab showed only what was done on the tab itself:

| Who | Where they are assigned | What the tab showed before |
| --- | --- | --- |
| The supervisor | «سابر+» (the group's supervisor), or the programme form (its coordinator) | nothing |
| A trainer | the programme form or its side panel (a trainer of the whole programme); the timetable, «سابر+» or a community's workshop (a session given to them); «ترشيح مدرب» on the tab | only the last |
| A trainee | the side panel, a nomination, an import, self-registration, a move from another group | a number, the names folded away |

So a trainer added from the side panel read «لا يوجد مدربون مرشحون» on the group, and a supervisor chosen in «سابر+»
was nowhere on the page.

## What it shows

- **المشرف** — the group's own supervisor («مشرف المجموعة»). When the group has none, the programme's coordinator,
  marked «منسّق البرنامج», with a line saying they stand in until a supervisor is chosen. When there is neither, it
  says so and where one is chosen.
- **المدربون** — everyone who trains the group, each with how they came:
  «مدرب البرنامج» (named on the programme, so on every group of it), «معتمد للمجموعة» / «مرشح للمجموعة» /
  «رُفض ترشيحه» (the assignment made on this tab), «جلسات المجموعة: n» (sessions of the group given to them),
  plus «مدرب خارجي» and «بلا حساب». The number beside the heading counts those who train the group today: a proposal
  that waits or was turned down is listed, in a quieter hand, and not counted. «اعتماد أو رفض» stays on a waiting
  proposal for whoever may approve trainers.
- **المتدربون** — listed without being asked for: the first five, «عرض الكل» for the rest, each with the hours trained
  last year and the state of the registration. Those who wait for a decision are counted beside the heading; those who
  left (withdrawn, cancelled, rejected) are a line under the list and are shown on request. The list of a group is
  fetched when the group comes near the screen, so a programme of many groups does not ask for all of them at once.

## Changing them (2026-12-02)

Each block is also where its people are changed. An action is offered to whoever holds the right it always needed;
no right was added.

| Who | From the block | Right |
| --- | --- | --- |
| المشرف | «تعيين مشرف» / «تغيير» opens a search: with nothing typed, the people already close to the group (its supervisor, the programme's coordinator, the supervisors of its sister groups), then a name or an e-mail, read however it is typed. Each is shown with how many groups they already supervise. The bin takes the supervisor away; the coordinator then stands in. | `groups.manage` |
| المدرب | «إضافة مدرب» adds in one of the two ways the platform has: **مدرب للبرنامج** (at once, and of every group of it) or **ترشيح لهذه المجموعة** (the trainer fills in the assignment form, then it is approved). The bin takes the trainer out however they came, after saying what that undoes. | `programs.manage` for the programme and its timetable, `groups.manage` for a proposal |
| المتدرب | «إضافة متدربين» as before; on a row, the tick approves somebody who waits and the bin removes (the registration is cancelled, the seat is free again). | `nominations.*` to add, `registrations.manage` to approve and remove |

**Taking a trainer out** undoes, in one step: the place on the programme (so on every group of it), the assignment
made for this group, and the group's sessions that have not started. **A session already held stays on the trainer's
record** — it is what they taught — so somebody with only held sessions is still listed and has no bin. The
confirmation lists exactly which of these apply.

**The supervisor** must be active and hold the role of supervisor, programme coordinator or head of training. They
are told once («أُسندت إليك مجموعة للإشراف») unless the programme is a draft, cancelled or archived.

**«سابر+» drafts.** What an open draft plans for a group and the group does not have yet (another supervisor,
trainers for its days) is shown above the blocks as «في سابر+ مسودة لم تُنشر بعد», with a link: it is a plan, not a
fact, until it is published. A change made on this page is written into the open draft too, since the draft holds
the whole plan of the group and publishing it would otherwise put back what was just changed.

Server: `GET /admin/groups/{group}/supervisor-search?q=`, `PUT /admin/groups/{group}/supervisor` (`user_id`, or
`null`), `DELETE /admin/groups/{group}/people/trainers/{trainer}`; each change answers with the group's `people`
and is written to the audit log (`group_supervisor_set`, `group_supervisor_cleared`, `group_trainer_removed`).
`people` also carries `planned` and, per trainer, `removal` (`programme`, `assignment`, `upcoming`, `kept`).
Code: `App\Services\Programs\GroupPeopleChanges`, `GroupPeopleController`; web `GroupPeopleDialogs.tsx`.
Tests: `GroupPeopleChangesTest` (5).

## Server

`GET /admin/programs/{program}/groups` — each group gains `people`:

```json
{
  "supervisor": { "id": "…", "name": "…", "email": "…", "via": "group | programme" },
  "trainers": [{
    "id": "…", "name": "…", "title": "…", "photo_url": null, "organization": null, "is_external": false, "has_account": true,
    "role": "lead | assistant", "counts": true,
    "programme": "lead | assistant | null",
    "assignment": { "id": "…", "role": "lead", "status": "proposed | approved | rejected" },
    "sessions": 3
  }],
  "trainees": { "current": 12, "waiting": 2, "gone": 1 }
}
```

`App\Services\Programs\GroupPeople` builds it from the records every screen writes — `training_groups.supervisor_id`,
`programs.coordinator_id`, `program_trainer`, `group_trainers`, `program_sessions.trainer_id` and
`plc_session_trainers` — the same ones «برامجي» reads for the person themselves (`App\Services\Duties\MyDuties`), so
whoever finds a group among their programmes is listed on that group here. A session that belongs to no group (older
data) counts for every group of its programme; a cancelled session and a replaced workshop trainer do not count.
`counts` is true for a trainer of the programme, a trainer given a session, or an approved assignment.

The rest of the answer is unchanged (`trainers` still lists the group's own assignments for the other screens), and
the list of trainees is the existing `GET /admin/groups/{group}/participants`.

## Screen

- `web/src/pages/admin/program/GroupPeople.tsx` — the three blocks of a group card.
- `web/src/pages/admin/program/GroupsTab.tsx` — uses it in place of the old trainers box and the folded trainees row.
- Words: `groups.people.*` in `web/src/i18n/structure.ts`, Arabic and English.

## Tests

`backend/tests/Feature/GroupPeopleTest.php` (3): the group's supervisor and the coordinator who stands in; every way
a trainer comes to a group, with what counts and what does not, and the other group of the same programme; the
trainees in, waiting and gone.
