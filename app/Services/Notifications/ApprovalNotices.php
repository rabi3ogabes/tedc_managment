<?php

namespace App\Services\Notifications;

use App\Models\AppNotification;
use App\Models\ApprovalNotice;
use App\Models\Employee;
use App\Models\GroupTrainer;
use App\Models\NotificationDelivery;
use App\Models\Program;
use App\Models\ProgramSession;
use App\Models\Registration;
use App\Models\Trainer;
use App\Models\TrainingGroup;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\AccessScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * «إشعارات الاعتماد»: what follows the approval of a group's people.
 *
 *  1. A trainee whose place is approved is told (RegistrationService), and a trainer given the group is told
 *     (TrainerNotices): each by a notification of their own, on every channel that is switched on for it.
 *  2. Each of those is written down here, with the notification it produced — or, when nothing could be written
 *     (no account, the notice switched off), with the reason. That is how the administrator sees who got it and who
 *     did not.
 *  3. Once a group has both — a trainer and approved trainees — its supervisor is told that they were approved and
 *     told: «تم اعتماد المدرب والمتدربين وتم إشعارهم بذلك». One notice for everything approved in one go, not one
 *     per person: the notice is sent when the request ends, and approvals that follow within a few minutes are added
 *     to the same notice while it is still unread. People approved later are reported in a notice of their own.
 *
 * A notification belongs to one person: the trainee's is the trainee's, the trainer's the trainer's, the supervisor's
 * the supervisor's. Nobody else reads it; the administrator reads this log, which says that it was sent and how it
 * fared, not what somebody did with their own inbox.
 */
class ApprovalNotices
{
    public const TYPE = 'program.approvals_announced';

    /** Approvals that follow within this many minutes join the supervisor's notice while it is unread. */
    private const MERGE_MINUTES = 10;

    /** A programme in these states is not announced to the people assigned to it. */
    private const QUIET = [Program::STATUS_DRAFT, Program::STATUS_CANCELLED, Program::STATUS_ARCHIVED];

    /** @var array<string, true> the groups with something to tell their supervisor when the request ends */
    private array $waiting = [];

    /**
     * What was approved during this request, written in one statement when it ends: thirty trainees approved together
     * are one write, not thirty. `again` rows are news for the supervisor even when the log knew the person; `once`
     * rows are written only if the log did not.
     *
     * @var array{again: array<string, array<string, mixed>>, once: array<string, array<string, mixed>>}
     */
    private array $unwritten = ['again' => [], 'once' => []];

    private bool $hooked = false;

    // ───────────────────────────── writing down who was told

    /** A trainee's place was approved: `$sent` is the notification written for them, or null when none was. */
    public function trainee(Registration $registration, ?AppNotification $sent): void
    {
        if ($registration->status !== Registration::STATUS_APPROVED || ! $registration->training_group_id) {
            return;
        }
        // The name is read with the log (from the person's account), so approving thirty people does not look thirty people up.
        $this->record($registration->program_id, $registration->training_group_id, ApprovalNotice::TRAINEE, $registration->id, $registration->employee?->user_id, ['ar' => null, 'en' => null], $sent);
    }

    /**
     * A trainer was given the group (on the programme, on its timetable, or by an approved assignment). `$once` is for a
     * trainer who cannot be told (no account): they are noted the first time and not brought up again at every save.
     */
    public function trainer(Program $program, ?TrainingGroup $group, Trainer $trainer, ?AppNotification $sent, bool $once = false): void
    {
        $group ??= $program->groups()->orderBy('sequence')->first();
        if (! $group) {
            return;
        }
        $this->record($program->id, $group->id, ApprovalNotice::TRAINER, $trainer->id, $trainer->user_id, ['ar' => $trainer->name_ar ?: $trainer->name_en, 'en' => $trainer->name_en ?: $trainer->name_ar], $sent, $once);
    }

    /** @param  array{ar: ?string, en: ?string}  $name */
    private function record(string $programId, string $groupId, string $role, string $key, ?string $userId, array $name, ?AppNotification $sent, bool $once = false): void
    {
        // Nothing was written for them: because they have no active account, or because the notice is switched off.
        $outcome = $sent ? ApprovalNotice::NOTIFIED
            : ($userId && User::whereKey($userId)->where('status', 'active')->exists() ? ApprovalNotice::SWITCHED_OFF : ApprovalNotice::NO_ACCOUNT);
        $this->unwritten[$once ? 'once' : 'again']["{$groupId}|{$role}|{$key}"] = [
            'id' => (string) Str::uuid(), 'group_id' => $groupId, 'role' => $role, 'subject_key' => $key, 'program_id' => $programId, 'user_id' => $userId,
            'name_ar' => $name['ar'] ?: $name['en'], 'name_en' => $name['en'] ?: $name['ar'], 'notification_id' => $sent?->id, 'outcome' => $outcome, 'digest_id' => null,
        ];
        $this->queue($groupId);
    }

    /** Writes down what this request approved, in one statement of each kind. */
    public function write(): void
    {
        ['again' => $again, 'once' => $once] = $this->unwritten;
        $this->unwritten = ['again' => [], 'once' => []];
        // Written or rewritten: approved again (after a withdrawal, say) is news for the supervisor again, so digest_id is emptied.
        foreach (array_chunk(array_values($again), 300) as $chunk) {
            ApprovalNotice::upsert($chunk, ['group_id', 'role', 'subject_key'], ['program_id', 'user_id', 'name_ar', 'name_en', 'notification_id', 'outcome', 'digest_id']);
        }
        $now = now();
        foreach (array_chunk(array_values(array_diff_key($once, $again)), 300) as $chunk) {
            ApprovalNotice::insertOrIgnore(array_map(fn (array $row) => $row + ['created_at' => $now, 'updated_at' => $now], $chunk));
        }
    }

    // ───────────────────────────── telling the supervisor

    /** The group has something for its supervisor: it is told once, when the request (or the command) ends. */
    public function queue(string $groupId): void
    {
        $this->waiting[$groupId] = true;
        if (! $this->hooked) {
            $this->hooked = true;
            app()->terminating(fn () => $this->flush());
        }
    }

    /** Tells the supervisors of the groups that are waiting. @return int how many notices were sent or added to */
    public function flush(): int
    {
        $this->write();
        $ids = array_keys($this->waiting);
        $this->waiting = [];
        $told = 0;
        // One read for all the groups, with the two facts of their programme that decide whether anybody is told.
        $groups = TrainingGroup::query()->join('programs', 'programs.id', '=', 'training_groups.program_id')->whereIn('training_groups.id', $ids)
            ->get(['training_groups.*', 'programs.status as program_status', 'programs.coordinator_id as program_coordinator_id']);
        foreach ($groups as $group) {
            $told += $this->announce($group) ? 1 : 0;
        }

        return $told;
    }

    /**
     * Tells the group's supervisor what was approved and not reported yet — once the group has both a trainer and
     * approved trainees, and somebody supervises it (its own supervisor, else the programme's coordinator). Until then
     * the rows wait: nothing is lost, and the log says what they wait for.
     */
    public function announce(TrainingGroup $group): ?ApprovalNotice
    {
        // The cheap answers first: a programme that tells nobody, a group nobody supervises, nothing left to report.
        // (flush() reads the programme's status and coordinator with the group; a group given by itself reads its programme.)
        $known = array_key_exists('program_status', $group->getAttributes());
        $status = $known ? $group->program_status : $group->program?->status;
        $supervisorId = $group->supervisor_id ?? ($known ? $group->program_coordinator_id : $group->program?->coordinator_id);
        if (! $status || in_array($status, self::QUIET, true) || ! $supervisorId) {
            return null;
        }
        $rows = ApprovalNotice::where('group_id', $group->id)->whereIn('role', [ApprovalNotice::TRAINEE, ApprovalNotice::TRAINER])->get();
        $pending = $rows->whereNull('digest_id');
        if ($pending->isEmpty()) {
            return null;
        }
        $has = $this->has($group, $rows);
        if (! $has['trainer'] || ! $has['trainees']) {
            return null;
        }
        $supervisor = User::whereKey($supervisorId)->where('status', 'active')->first();
        $program = $group->program;
        if (! $supervisor || ! $program) {
            return null;
        }

        // A notice sent a moment ago and not opened yet takes the newcomers, instead of a second notice on the phone.
        $recent = ApprovalNotice::where(['group_id' => $group->id, 'role' => ApprovalNotice::SUPERVISOR, 'user_id' => $supervisor->id, 'outcome' => ApprovalNotice::NOTIFIED])
            ->where('created_at', '>=', now()->subMinutes(self::MERGE_MINUTES))->latest()->first();
        $open = $recent?->notification_id ? AppNotification::whereKey($recent->notification_id)->whereNull('read_at')->first() : null;
        $reported = $open ? $rows->where('digest_id', $recent->id)->concat($pending) : $pending;

        $text = $this->wording($reported, $group, $program, ! $open && $rows->whereNotNull('digest_id')->isNotEmpty());
        $meta = ['trainers' => $reported->where('role', ApprovalNotice::TRAINER)->count(), 'trainees' => $reported->where('role', ApprovalNotice::TRAINEE)->count(),
            'not_notified' => $reported->where('outcome', '!=', ApprovalNotice::NOTIFIED)->count()];
        $data = ['program_id' => $program->id, 'program_code' => $program->code, 'group_id' => $group->id, 'route' => '/admin/my-programs'] + $meta;

        if ($open) {
            $open->update(['title_ar' => $text['title']['ar'], 'title_en' => $text['title']['en'], 'body_ar' => $text['body']['ar'], 'body_en' => $text['body']['en'], 'data' => ['route' => $open->data['route'] ?? '/admin/my-programs'] + $data]);
            $recent->update(['meta' => $meta]);
            ApprovalNotice::whereIn('id', $pending->pluck('id'))->update(['digest_id' => $recent->id]);

            return $recent;
        }

        $sent = app(NotificationService::class)->send($supervisor, self::TYPE, $text['title'], $text['body'], $data);
        $digest = ApprovalNotice::create([
            'program_id' => $program->id, 'group_id' => $group->id, 'role' => ApprovalNotice::SUPERVISOR, 'subject_key' => (string) Str::uuid(), 'user_id' => $supervisor->id,
            'name_ar' => $supervisor->displayName('ar'), 'name_en' => $supervisor->displayName('en'), 'notification_id' => $sent?->id,
            'outcome' => $sent ? ApprovalNotice::NOTIFIED : ApprovalNotice::SWITCHED_OFF, 'meta' => $meta,
        ]);
        ApprovalNotice::whereIn('id', $pending->pluck('id'))->update(['digest_id' => $digest->id]);

        return $digest;
    }

    /**
     * Whether the group has somebody to train it and somebody approved to be trained — read from the group itself, so
     * people who were approved and told before this log existed count: a trainer of the programme, an approved
     * assignment to the group or a session of its timetable given to a trainer; an approved or completed place.
     *
     * @param  Collection<int, ApprovalNotice>  $known  what the log already holds for the group: it answers without asking the database
     * @return array{trainer: bool, trainees: bool}
     */
    private function has(TrainingGroup $group, Collection $known): array
    {
        return [
            'trainer' => $known->contains('role', ApprovalNotice::TRAINER) || DB::table('program_trainer')->where('program_id', $group->program_id)->exists()
                || GroupTrainer::where('group_id', $group->id)->where('status', GroupTrainer::APPROVED)->exists()
                || ProgramSession::where('program_id', $group->program_id)->whereNotNull('trainer_id')->where('status', '!=', 'cancelled')
                    ->where(fn ($q) => $q->where('training_group_id', $group->id)->orWhereNull('training_group_id'))->exists(),
            'trainees' => $known->contains('role', ApprovalNotice::TRAINEE) || Registration::where('training_group_id', $group->id)->whereIn('status', [Registration::STATUS_APPROVED, Registration::STATUS_COMPLETED])->exists(),
        ];
    }

    /**
     * «تم اعتماد المدرب «…» و5 متدربين في «…» من برنامج «…»، وتم إشعارهم بذلك.»
     *
     * @param  Collection<int, ApprovalNotice>  $rows  what this notice reports
     * @param  bool  $more  the group was reported before: these are the ones approved since
     * @return array{title: array{ar: string, en: string}, body: array{ar: string, en: string}}
     */
    private function wording(Collection $rows, TrainingGroup $group, Program $program, bool $more): array
    {
        $trainers = $rows->where('role', ApprovalNotice::TRAINER)->values();
        $trainees = $rows->where('role', ApprovalNotice::TRAINEE)->count();
        $missed = $rows->where('outcome', '!=', ApprovalNotice::NOTIFIED)->count();
        $told = $rows->count() - $missed;

        $traineesAr = match (true) {
            $trainees === 0 => null, $trainees === 1 => 'متدرب واحد', $trainees === 2 => 'متدربَين', $trainees <= 10 => "{$trainees} متدربين", default => "{$trainees} متدرباً",
        };
        $traineesEn = $trainees === 0 ? null : ($trainees === 1 ? 'one trainee' : "{$trainees} trainees");
        $trainersAr = match (true) {
            $trainers->isEmpty() => null, $trainers->count() === 1 => "المدرب «{$trainers[0]->name_ar}»", $trainers->count() === 2 => 'مدربَين', default => "{$trainers->count()} مدربين",
        };
        $trainersEn = $trainers->isEmpty() ? null : ($trainers->count() === 1 ? "the trainer {$trainers[0]->name_en}" : "{$trainers->count()} trainers");
        // People approved after the group was first reported: «متدرب آخر», «متدربَين آخرَين», «3 متدربين آخرين».
        if ($more && $trainers->isEmpty() && $trainees > 0) {
            $traineesAr = match (true) {
                $trainees === 1 => 'متدرب آخر', $trainees === 2 => 'متدربَين آخرَين', $trainees <= 10 => "{$trainees} متدربين آخرين", default => "{$trainees} متدرباً آخرين",
            };
            $traineesEn = $trainees === 1 ? 'one more trainee' : "{$trainees} more trainees";
        }

        $whoAr = implode(' و', array_filter([$trainersAr, $traineesAr]));
        $whoEn = implode(' and ', array_filter([$trainersEn, $traineesEn]));
        $toldAr = $missed === 0 ? 'وتم إشعارهم بذلك' : ($told === 0 ? 'ولم يصل الإشعار إلى أحد منهم' : "وتم إشعار {$told} منهم، ولم يُشعَر {$missed}");
        $toldEn = $missed === 0 ? 'and they were told' : ($told === 0 ? 'and none of them could be told' : "{$told} of them were told, {$missed} could not be");
        $titleAr = $trainers->isNotEmpty() && $trainees > 0 ? 'تم اعتماد المدرب والمتدربين' : ($trainees > 0 ? 'تم اعتماد متدربين' : 'تم اعتماد المدرب');
        $titleEn = $trainers->isNotEmpty() && $trainees > 0 ? 'The trainer and the trainees were approved' : ($trainees > 0 ? 'Trainees were approved' : 'The trainer was approved');

        return [
            'title' => ['ar' => $titleAr, 'en' => $titleEn],
            'body' => [
                'ar' => "تم اعتماد {$whoAr} في «{$group->displayTitle('ar')}» من برنامج «{$program->title_ar}»، {$toldAr}.",
                'en' => ucfirst($whoEn).' '.($rows->count() === 1 ? 'was' : 'were')." approved for “{$group->displayTitle('en')}” of “".($program->title_en ?: $program->title_ar)."”, {$toldEn}.",
            ],
        ];
    }

    // ───────────────────────────── the log the administrator reads

    /**
     * Everybody the programme's approvals were announced to, newest first, each with how the notification fared on every
     * channel (in the app, on the phone, by e-mail, by SMS, in Teams) — and the people who could not be told, with why.
     *
     * @return array{summary: array<string, int>, rows: list<array<string, mixed>>, waiting: list<array<string, mixed>>}
     */
    public function log(Program $program, ?User $by = null): array
    {
        $this->write();
        $rows = ApprovalNotice::where('program_id', $program->id)->latest('updated_at')->limit(600)->get();
        if ($by && ! ($scope = AccessScope::current($by))->isMinistryWide()) {
            $allowed = $scope->constrainEmployees(Employee::query())->whereIn('user_id', $rows->pluck('user_id')->filter())->pluck('user_id')->flip();
            $rows = $rows->filter(fn (ApprovalNotice $r) => $r->user_id === null || $allowed->has($r->user_id) || $r->user_id === $by->id)->values();
        }
        $groups = TrainingGroup::where('program_id', $program->id)->get()->keyBy('id');
        $notifications = AppNotification::whereIn('id', $rows->pluck('notification_id')->filter())->get(['id', 'type', 'title_ar', 'title_en', 'body_ar', 'body_en', 'read_at', 'created_at'])->keyBy('id');
        $deliveries = NotificationDelivery::whereIn('notification_id', $notifications->keys())->get(['notification_id', 'channel', 'status', 'reason', 'to', 'sent_at', 'updated_at'])->groupBy('notification_id');
        $digests = $rows->where('role', ApprovalNotice::SUPERVISOR)->keyBy('id');
        $en = app()->getLocale() === 'en';
        $accounts = User::whereIn('id', $rows->whereNull('name_ar')->pluck('user_id')->filter()->unique())->get(['id', 'name', 'name_ar'])->keyBy('id');

        $out = $rows->map(function (ApprovalNotice $r) use ($groups, $notifications, $deliveries, $digests, $en, $accounts) {
            $n = $r->notification_id ? $notifications->get($r->notification_id) : null;
            $channels = $n ? collect([['channel' => 'in_app', 'status' => $n->read_at ? 'read' : 'delivered', 'reason' => null, 'at' => ($n->read_at ?? $n->created_at)?->toIso8601String()]])
                ->concat(($deliveries->get($n->id) ?? collect())->map(fn (NotificationDelivery $d) => [
                    'channel' => $d->channel, 'status' => $d->status, 'reason' => $d->reason, 'at' => ($d->sent_at ?? $d->updated_at)?->toIso8601String(),
                ]))->values()->all() : [];
            $digest = $r->digest_id ? $digests->get($r->digest_id) : null;

            return [
                'id' => $r->id, 'role' => $r->role, 'name' => (($en ? $r->name_en : $r->name_ar) ?: $accounts->get($r->user_id)?->displayName()) ?: '—', 'group' => $groups->get($r->group_id)?->displayTitle(), 'group_id' => $r->group_id,
                'outcome' => $r->outcome, 'at' => $r->updated_at?->toIso8601String(),
                'notification' => $n ? ['id' => $n->id, 'type' => $n->type, 'title' => $en ? ($n->title_en ?: $n->title_ar) : ($n->title_ar ?: $n->title_en), 'body' => $en ? ($n->body_en ?: $n->body_ar) : ($n->body_ar ?: $n->body_en), 'read_at' => $n->read_at?->toIso8601String()] : null,
                'channels' => $channels,
                // A trainee or a trainer: whether the supervisor was told about them yet, and who that was.
                'reported' => $r->role === ApprovalNotice::SUPERVISOR ? null : ($digest ? ['to' => ($en ? $digest->name_en : $digest->name_ar), 'at' => $digest->created_at?->toIso8601String()] : false),
                'meta' => $r->role === ApprovalNotice::SUPERVISOR ? $r->meta : null,
            ];
        })->values();

        $people = $rows->where('role', '!=', ApprovalNotice::SUPERVISOR);

        return [
            'summary' => [
                'trainees' => $people->where('role', ApprovalNotice::TRAINEE)->count(), 'trainers' => $people->where('role', ApprovalNotice::TRAINER)->count(),
                'supervisor_notices' => $digests->count(),
                'notified' => $rows->where('outcome', ApprovalNotice::NOTIFIED)->count(), 'not_notified' => $rows->where('outcome', '!=', ApprovalNotice::NOTIFIED)->count(),
                'read' => $out->filter(fn ($r) => $r['notification']['read_at'] ?? null)->count(),
                'unreported' => $people->whereNull('digest_id')->count(),
            ],
            'rows' => $out->all(),
            'waiting' => $this->waitingFor($people->whereNull('digest_id'), $groups),
        ];
    }

    /**
     * «سجل الإشعارات» of the menu: every programme whose people were approved, the one with the newest approval first,
     * each with how many were told, how many read it, how many could not be told and how many still wait to reach the
     * supervisor. The counts are made by the database, so a year of approvals is one grouped read; the programme's
     * own log (log()) has the people.
     *
     * @return array{summary: array<string, int>, programs: list<array<string, mixed>>}
     */
    public function overview(?User $by = null, int $limit = 200): array
    {
        $this->write();
        $query = DB::table('approval_notices as a')->leftJoin('notifications as n', 'n.id', '=', 'a.notification_id');
        // Somebody whose reach is a school or a department counts their own people, as in a programme's log.
        if ($by && ! ($scope = AccessScope::current($by))->isMinistryWide()) {
            $mine = $scope->constrainEmployees(Employee::query())->whereNotNull('user_id')->select('user_id');
            $query->where(fn ($w) => $w->whereNull('a.user_id')->orWhere('a.user_id', $by->id)->orWhereIn('a.user_id', $mine));
        }
        $count = fn (string $when) => "sum(case when {$when} then 1 else 0 end)";
        $rows = $query->groupBy('a.program_id')->orderByDesc('last_at')->selectRaw(
            'a.program_id, max(a.updated_at) as last_at, '
            .$count('a.role = ?').' as trainees, '.$count('a.role = ?').' as trainers, '.$count('a.role = ?').' as supervisor_notices, '
            .$count('a.outcome = ?').' as notified, '.$count('a.outcome <> ?').' as not_notified, '
            .$count('n.read_at is not null').' as seen, '.$count('a.role <> ? and a.digest_id is null').' as unreported',
            [ApprovalNotice::TRAINEE, ApprovalNotice::TRAINER, ApprovalNotice::SUPERVISOR, ApprovalNotice::NOTIFIED, ApprovalNotice::NOTIFIED, ApprovalNotice::SUPERVISOR],
        )->get();
        $programs = Program::whereIn('id', $rows->take($limit)->pluck('program_id'))->get(['id', 'code', 'title_ar', 'title_en', 'status', 'start_date', 'end_date'])->keyBy('id');
        $en = app()->getLocale() === 'en';

        return [
            'summary' => [
                'programs' => $rows->count(), 'notified' => (int) $rows->sum('notified'), 'read' => (int) $rows->sum('seen'),
                'not_notified' => (int) $rows->sum('not_notified'), 'unreported' => (int) $rows->sum('unreported'),
            ],
            'programs' => $rows->take($limit)->map(function (object $r) use ($programs, $en) {
                $p = $programs->get($r->program_id);

                return $p ? [
                    'id' => $p->id, 'code' => $p->code, 'title' => $en ? ($p->title_en ?: $p->title_ar) : ($p->title_ar ?: $p->title_en), 'status' => $p->status,
                    'trainees' => (int) $r->trainees, 'trainers' => (int) $r->trainers, 'supervisor_notices' => (int) $r->supervisor_notices,
                    'notified' => (int) $r->notified, 'read' => (int) $r->seen, 'not_notified' => (int) $r->not_notified, 'unreported' => (int) $r->unreported,
                    'last_at' => $r->last_at ? Carbon::parse($r->last_at)->toIso8601String() : null,
                ] : null;
            })->filter()->values()->all(),
        ];
    }

    /**
     * Why the approvals of a group have not reached its supervisor yet.
     *
     * @param  Collection<int, ApprovalNotice>  $unreported
     * @param  Collection<string, TrainingGroup>  $groups
     * @return list<array{group_id: string, group: ?string, reason: string, count: int}>
     */
    private function waitingFor(Collection $unreported, Collection $groups): array
    {
        return $unreported->groupBy('group_id')->map(function (Collection $rows, string $groupId) use ($groups) {
            $group = $groups->get($groupId);
            $has = $group ? $this->has($group, $rows) : ['trainer' => false, 'trainees' => false];
            $supervisor = $group?->supervisor ?? $group?->program?->coordinator;
            $reason = match (true) {
                ! $has['trainer'] => 'no_trainer',
                ! $has['trainees'] => 'no_trainees',
                ! $supervisor || $supervisor->status !== 'active' => 'no_supervisor',
                in_array($group?->program?->status, self::QUIET, true) => 'programme_quiet',
                default => 'next',
            };

            return ['group_id' => $groupId, 'group' => $group?->displayTitle(), 'reason' => $reason, 'count' => $rows->count()];
        })->values()->all();
    }
}
