# The programme's side panel, and finding a person however their name is typed

Since 2026-11-29.

## What was wrong

An administrator opened a programme on the dashboard to add two trainees, typed their names — «المتدرب التجريبي الاول»,
«المتدربة التجريبية الثانية» — and found nobody. The two people were there. Their names are stored the way they are
written, «المتدرّب التجريبي الأول», with a shadda and a hamza, and the search compared letter for letter: what a keyboard
types never matched what the register holds. The same was true of every name with a hamza, a taa marbuta, an alef maqsura
or a mark on it, anywhere a person was searched for.

Two more things stood in the way: adding a trainee was a button («ترشيح») inside the second tab of the programme page,
and trainers and kits were set only on the programme form, as whole lists.

## A name is read the same way on both sides

`App\Support\ArabicSearch` (server) and `web/src/lib/arabic.ts` (browser) read a name like this:

- the marks are dropped: tashkeel (fathatan … sukun), the maddah and hamza marks, the dagger alef, the tatweel;
- one letter per sound: `أ إ آ ٱ → ا`, `ى ی ئ → ي`, `ؤ → و`, `ة → ه`, `ک → ك`;
- Latin letters lose their case, Arabic-Indic digits become Latin, runs of spaces become one.

The search is split into words; **every word must be found, in any order, in one of the columns**: «الاول المتدرب»
finds «المتدرّب التجريبي الأول». A search with no letter in it (only `%` or `_`) finds nobody.

The stored value is folded **by the database inside the query** — `translate()` on PostgreSQL, nested `replace()`
elsewhere — so there is no second column beside the name that an import could leave out of step. It is used wherever a
person is looked for: the staff register (`/admin/employees`), a group's candidates and the new trainee search, the
registrations and certificates lists, the trainers register, the users list, the staff lookup, a school's training
timeline and the global search (people and trainers). Schools, rooms and competencies still compare letter for letter.

## The panel

Pressing a programme in **«البرامج»** opens a window from the side (the left in Arabic, the right in English) with the
list still underneath. «التفاصيل» on the card still opens the full programme page, and the page has the same panel
behind **«إدارة المتدربين والمدربين والحقائب»** in its heading. The open panel is in the address (`?panel=<id>`): Back
closes it, and the link opens it for a colleague.

The head of the panel names the programme, its state, its dates, its hours and how many of its seats are taken. Three
sections follow, each with its count.

### المتدربون

- **Adding.** Type a name or an employee number. Everyone found is listed, wherever they work, with the school, the job
  and the hours trained last year. Somebody who can be added has «إضافة»; **somebody who cannot is still shown, with the
  reason**: already in this group, registered in another group (named), outside the target audience (with the rule that
  failed), the group is full, the employee is not active. «إضافة المتاحين» adds everyone addable in one press. With more
  than one group, «يُضاف إلى» chooses the group and shows its free seats.
- **The exception.** For somebody outside the target audience the centre's staff are offered «إضافة باستثناء»: the reason
  is written and kept on the nomination. This is the override the centre already had on «ترشيح»; nobody else is offered it.
- **The registered.** «الحاليون», «بانتظار القرار», «الملغاة والمرفوضة», with a search once the list is long. The pencil
  changes the state (approve, waiting list, reject) and moves the trainee to another group; the bin removes them from
  the programme — the registration is cancelled, the seat is freed and the cancellation stays on record.

### المدربون

Everyone who trains the programme is listed, however they came to: named on the programme itself, assigned to one of
its groups (with the group and how far the approval got), or given sessions by name (with how many). A trainer named on
the programme is added (lead or assistant), given the other role, or removed here. A group assignment is still made and
approved on the «المجموعات» tab, and the panel says so. A trainer with no account on the platform is marked: they will
not see the programme in the app until one is created. Removing a trainer who holds sessions by name says how many stay
theirs.

### الحقائب

The approved kits that suit the programme's way of delivery are offered first; the search reads a title however it is
typed. A kit is added pinned at the version it has now. When the kit moves on, the panel says «صدر الإصدار N» and
«انتقل إلى الإصدار N» moves the programme to it. A kit that carries assessment tools brings the draft of its pre-test or
post-test, as it would from the programme form; the programme's surveys and switches are not touched. Removing a kit
keeps a test already drafted from it.

## Rights

Nothing new is granted. The panel is read with `programs.view` or `programs.manage` and answers with what the person
may do (`can`), so the screen offers only what the server will accept:

| Action | Right |
| --- | --- |
| Search and add trainees | `nominations.center` or `nominations.school` (a school's administrator finds only their own staff) |
| Add as an exception | the same, for the centre's staff only |
| List the registered | `registrations.view` |
| Change a state, move, remove | `registrations.manage` |
| Add, change, remove a trainer | `programs.manage` (with `programs.view` or `trainers.manage` to read the register) |
| Add, update, remove a kit | `programs.manage` |

Every change to a trainer or a kit is written to the audit log (`program_trainer_*`, `program_kit_*`); trainees go
through the registration service, which keeps its own record.

## Server

| Route | What it does |
| --- | --- |
| `GET /admin/programs/{program}/panel` | The programme, its groups with free seats, the counts, the trainers, the kits and `can` |
| `GET /admin/groups/{group}/trainee-search?q=` | Up to 12 people with `can_add`, `reason`, `message`, `failures`, `can_override` |
| `POST|PATCH|DELETE /admin/programs/{program}/trainers[/{trainer}]` | One trainer of the programme: add (`trainer_id`, `role`), change the role, remove |
| `POST|PATCH|DELETE /admin/programs/{program}/kits[/{kit}]` | One kit: add (`kit_id`), move to the latest version (`version: latest`), remove |

Trainees are added with the existing `POST /admin/groups/{group}/trainees` and, for an exception,
`POST /admin/programs/{program}/nominations`; changed with `PATCH /admin/registrations/{id}/status` and
`POST /admin/registrations/assign-group`. Each trainer and kit route answers with the panel as it is now.

`ProgramInstruments::refreshTests()` prepares the pre-test and the post-test from the kits the programme has, without
touching its surveys (the programme form's `generate()` does both).

## Screen

- `web/src/components/ui/Drawer.tsx` — the side window: keeps the keyboard inside, closes on Escape and on a press
  outside, gives the focus back, and stays under the app's confirmation windows.
- `web/src/pages/admin/program/panel/` — `ProgramPanel` (head and sections), `TraineesPane`, `TrainersPane`, `KitsPane`,
  `panelData.ts` (types and the `usePanel` hook), `parts.tsx`.
- Words: `web/src/i18n/programPanel.ts` (`pp.*`), Arabic and English.

## Tests

`backend/tests/Feature/ProgramPanelTest.php` (6): the fold itself; a name typed without its marks and hamza found in
the trainee search, the staff register, the registrations, the users and the trainers; the reason somebody cannot be
added and the exception; what the panel shows and to whom; one trainer added, changed and removed; one kit added,
brought up to date and removed. They pass on SQLite and on PostgreSQL. `web/src/lib/arabic.test.ts` covers the
browser's reading of a name.
