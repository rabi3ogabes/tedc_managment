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

Nothing here is a new way to assign anybody, and no right changed: «ترشيح مدرب» and «إضافة متدربين» are where they
were, and the supervisor is still chosen in «سابر+».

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
