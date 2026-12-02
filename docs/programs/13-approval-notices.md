# إشعارات الاعتماد — who is told when a group's people are approved

2026-12-03. When a trainee's place is approved, the trainee is told. When a programme is given to a trainer, the trainer
is told. Then the supervisor of the group is told that they were approved and told. The administrator sees, live, who
got each notice, on which channel, and who did not and why.

## The three notices

| Who | When | Notification |
| --- | --- | --- |
| المتدرب | their place becomes «معتمد» (added by the centre or a school, imported, or a request approved) | `program.assigned` «تم إسنادك إلى برنامج تدريبي», or `registration.approved` for a request they made themselves |
| المدرب | the programme is theirs: named on the programme, given a session, or an assignment to the group approved | `trainer.assigned` «أُسند إليك برنامج تدريبي» (once per group), and `trainer.assignment_decided` for a proposal |
| المشرف | the group has a trainer and approved trainees, and something approved has not been reported to them yet | `program.approvals_announced` «تم اعتماد المدرب والمتدربين» |

Each goes on every channel that is switched on for it — in the app, to the phone, by e-mail, by SMS, in Teams — under
the same switches as every other notification (Settings → notification templates, channels, rules, and each person's
own preferences). **Each notice is one person's**: it is written for the trainee, the trainer or the supervisor alone,
and nobody else reads it.

### The supervisor's notice

«تم اعتماد المدرب «…» و5 متدربين في «المجموعة 1» من برنامج «…»، وتم إشعارهم بذلك.»

- **One notice, not one per person.** It is sent when the request ends, so thirty trainees approved in one go are one
  notice. Approvals that follow within ten minutes join the same notice while it is still unread (its text and counts
  are brought up to date; the phone does not ring twice). After that, people approved later are a notice of their own:
  «تم اعتماد متدرب آخر في …».
- **It says the truth about the telling.** If somebody could not be told (no account, the notice switched off), the
  sentence ends «وتم إشعار 4 منهم، ولم يُشعَر 1» instead of «وتم إشعارهم بذلك».
- **Who is the supervisor:** the group's own supervisor, else the programme's coordinator. With neither, the approvals
  wait, and reach the supervisor the group is given later.
- **It waits** for a group that has no trainer yet or no approved trainee yet, and for a programme that is a draft,
  cancelled or archived. Nothing is lost: the log says what each group waits for.
- A group whose trainer was in place before this release counts as having a trainer: its trainees approved today are
  reported.

## What was wrong before

- **The phone was never rung for these.** The push settings let through only the notification kinds they listed
  (registration, session, task, certificate, impact, announcement, training need). `program.assigned` and
  `trainer.assigned` are of the kinds `program` and `trainer`, which were not listed, so a trainee added by the centre
  and a trainer given a programme got the notice in the app and never on the phone. Both kinds are now listed («الإسناد
  إلى البرامج», «المدربون»), on by default, and can be switched off like the others.
- **Nobody could see whose phone got it.** A push was counted per send, not per person. Each person's push is now
  written beside the notification, like e-mail and SMS: sent (and to how many phones), or not, with the reason — this
  kind switched off for phones, never signed in from the app, the phone no longer registered. While phone notifications
  are not set up at all nothing is written for the phone, as for e-mail and SMS without a provider.
- **A supervisor chosen for a group was silently taken away** when the programme's dates, seats or status were saved
  (a programme with one group copied its coordinator over the group's supervisor on every save). The group now follows
  the coordinator only while it has no supervisor of its own.

## The log — «سجل الإشعارات»

Two ways in, for whoever holds `notifications.reports`:

- **The side menu → «سجل الإشعارات»** (`/admin/notification-log`, under «التحليلات والذكاء», after «مركز التواصل»).
  It opens on the programmes whose people were approved, the newest approval first: five counts for all of them
  (programmes, told, read, not told, waiting to reach the supervisor), then one row a programme with its own counts.
  A search by name or code (read however it is typed) and three views — all, «فيها من لم يُشعَر», «بانتظار إبلاغ
  المشرف» — narrow the list. A row opens that programme's log, described below, with «كل البرامج» to go back and a
  link to the programme's page. The second part, «كل الإشعارات», is every notification the platform sent, of any
  kind. The list reads itself again every 10 seconds; the part and the programme are kept in the address
  (`?part=all`, `?program=`). The page only shows things: it has nothing to add, edit or delete.
- **A programme's page → «الاستبيان والإشعارات» → «سجل الإشعارات»**: the same log, of that programme.

The log of a programme:

- **Four counts:** told, read the notice, not told, waiting to reach the supervisor.
- **Each person:** the trainee, the trainer or the supervisor, the notice they were sent, and a chip per channel with
  what happened — «داخل المنصة: مقروء», «إشعار فوري: لم يُرسل · لم يسجّل الدخول من تطبيق الهاتف». Somebody who could
  not be told at all is listed in red with why. Under a trainee or a trainer: whether the supervisor was told about
  them yet.
- **Filters:** everybody, trainees, trainers, the supervisor, and «لم يصلهم» (not told, or a channel failed or was
  skipped).
- **Live:** it reads itself again every 8 seconds; an approval made in another window appears without a refresh, and a
  notice opened by its owner turns to «مقروء».
- **Under it, every notification of the programme**, of any kind and channel (the delivery log narrowed to this
  programme, with its filters and Excel / PDF exports).

The same per-person push rows appear in the general delivery log (التواصل → التسليم), for every notification.

## Server

- `App\Services\Notifications\ApprovalNotices` — writes down who was told (`approval_notices`), tells the supervisor,
  and builds the log. Hooked into `RegistrationService::notifyStatus`, `TrainerNotices::assigned` and
  `GroupPeopleChanges::setSupervisor`.
- `approval_notices` — `role` (trainee | trainer | supervisor), `subject_key`, `user_id`, the name as it was,
  `notification_id`, `outcome` (notified | no_account | switched_off), `digest_id` (the supervisor's notice that
  reported the row), `meta`.
- `GET /admin/programs/{program}/approval-notices` → `summary`, `rows[]` (with `channels[]`), `waiting[]`, `now`.
- `GET /admin/notifications/approval-notices` → `summary` (programs, notified, read, not_notified, unreported),
  `programs[]` (the newest approval first, each with its counts and `last_at`), `now`. One grouped read; somebody
  whose reach is a school or a department counts their own people, as in a programme's log.
- `GET /admin/notifications/deliveries?program_id=` — the delivery log of one programme.
- `PushDispatcher::dispatch(..., notificationIds:)` writes a `push` row in `notification_deliveries` per person.
- `PushSettings::CATEGORIES` gains `program` and `trainer`. The notice of a group given to a supervisor is now
  `program.supervisor_assigned` (it was named under a kind the phone did not take).
- Catalogue: `program.approvals_announced`, `program.supervisor_assigned` — an administrator can switch each off or
  rewrite it.

## Screen

`web/src/pages/admin/NotificationLog.tsx` (the menu's page; its button is in `components/admin/menuCatalog.ts`);
`web/src/pages/admin/program/ProgramNoticeLog.tsx`; `communication/DeliveriesTab.tsx` takes a programme and reads
itself again; words under `noticeLog.*` (`i18n/structure.ts`).

The side panel's «لا مجموعة مفتوحة» now says which groups the programme has and their state, and links to the
programme's groups to open a new one.

## Tests

`ApprovalNoticesTest` (8): the three notices and that each reaches its own person only; one notice for approvals made
together or a moment apart, a new one later; who could not be told, the log and its channels, and that a trainee may
not read it; approvals waiting for a supervisor; a draft programme and a cancelled place; a group set up before the
log; the phone's kinds, a push written per person, and the delivery log of one programme; the menu's list of programmes
with their counts, the newest first, closed to a trainee.
`GroupPeopleChangesTest`: saving the programme leaves the group's supervisor.

## Not in this change

A notification sent to many people at once (an announcement) does not write a push row per person yet, and appears not
to queue its e-mail and SMS copies at all; that is reported separately, since fixing it can send real messages to a
large audience.
