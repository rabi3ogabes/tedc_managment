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

    private bool $hooked = false;

    // ───────────────────────────── writing down who was told

    /** A trainee's place was approved: `$sent` is the notification written for them, or null when none was. */
    public function trainee(Registration $registration, ?AppNotification $sent): void
    {
        if ($registration->status !== Registration::STATUS_APPROVED || ! $registration->training_group_id) {
            return;
        }
        $user = $registration->employee?->user;
        $this->record($registration->program_id, $registration->training_group_id, ApprovalNotice::TRAINEE, $registration->id, $user,
            $user ? ['ar' => $user->displayName('ar'), 'en' => $user->displayName('en')] : ['ar' => $registration->employee?->employee_no, 'en' => $registration->employee?->employee_no], $sent);
    }

    /** A trainer was given the group (on the programme, on its timetable, or by an approved assignment). */
    public function trainer(Program $program, ?TrainingGroup $group, Trainer $trainer, ?AppNotification $sent): void
    {
        $group ??= $program->groups()->orderBy('sequence')->first();
        if (! $group) {
            return;
        }
        $user = $trainer->user_id ? User::find($trainer->user_id) : null;
        $this->record($program->id, $group->id, ApprovalNotice::TRAINER, $trainer->id, $user, ['ar' => $trainer->name_ar ?: $trainer->name_en, 'en' => $trainer->name_en ?: $trainer->name_ar], $sent);
    }

    /** Whether the group already knows this trainer (told, or noted as somebody who could not be told). */
    public function knowsTrainer(TrainingGroup $group, Trainer $trainer): bool
    {
        return ApprovalNotice::where(['group_id' => $group->id, 'role' => ApprovalNotice::TRAINER, 'subject_key' => $trainer->id])->exists();
    }

    /** @param  array{ar: ?string, en: ?string}  $name */
    private function record(string $programId, string $groupId, string $role, string $key, ?User $user, array $name, ?AppNotification $sent): void
    {
        ApprovalNotice::updateOrCreate(['group_id' => $groupId, 'role' => $role, 'subject_key' => $key], [
            'program_id' => $programId, 'user_id' => $user?->id, 'name_ar' => $name['ar'] ?: $name['en'], 'name_en' => $name['en'] ?: $name['ar'], 'notification_id' => $sent?->id,
            'outcome' => $sent ? ApprovalNotice::NOTIFIED : (! $user || $user->status !== 'active' ? ApprovalNotice::NO_ACCOUNT : ApprovalNotice::SWITCHED_OFF),
            // Approved again (after a withdrawal, say): it is news for the supervisor again.
            'digest_id' => null,
        ]);
        $this->queue($groupId);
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
        $ids = array_keys($this->waiting);
        $this->waiting = [];
        $told = 0;
        foreach (TrainingGroup::with(['program.coordinator', 'supervisor'])->whereIn('id', $ids)->get() as $group) {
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
        $rows = ApprovalNotice::where('group_id', $group->id)->whereIn('role', [ApprovalNotice::TRAINEE, ApprovalNotice::TRAINER])->get();
        $pending = $rows->whereNull('digest_id');
        $program = $group->program;
        $supervisor = $group->supervisor ?? $program?->coordinator;
        if ($pending->isEmpty() || ! $program || in_array($program->status, self::QUIET, true) || ! $supervisor || $supervisor->status !== 'active') {
            return null;
        }
        $has = $this->has($group);
        if (! $has['trainer'] || ! $has['trainees']) {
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
     * @return array{trainer: bool, trainees: bool}
     */
    private function has(TrainingGroup $group): array
    {
        return [
            'trainer' => DB::table('program_trainer')->where('program_id', $group->program_id)->exists()
                || GroupTrainer::where('group_id', $group->id)->where('status', GroupTrainer::APPROVED)->exists()
                || ProgramSession::where('program_id', $group->program_id)->whereNotNull('trainer_id')->where('status', '!=', 'cancelled')
                    ->where(fn ($q) => $q->where('training_group_id', $group->id)->orWhereNull('training_group_id'))->exists(),
            'trainees' => Registration::where('training_group_id', $group->id)->whereIn('status', [Registration::STATUS_APPROVED, Registration::STATUS_COMPLETED])->exists(),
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

        $out = $rows->map(function (ApprovalNotice $r) use ($groups, $notifications, $deliveries, $digests, $en) {
            $n = $r->notification_id ? $notifications->get($r->notification_id) : null;
            $channels = $n ? collect([['channel' => 'in_app', 'status' => $n->read_at ? 'read' : 'delivered', 'reason' => null, 'at' => ($n->read_at ?? $n->created_at)?->toIso8601String()]])
                ->concat(($deliveries->get($n->id) ?? collect())->map(fn (NotificationDelivery $d) => [
                    'channel' => $d->channel, 'status' => $d->status, 'reason' => $d->reason, 'at' => ($d->sent_at ?? $d->updated_at)?->toIso8601String(),
                ]))->values()->all() : [];
            $digest = $r->digest_id ? $digests->get($r->digest_id) : null;

            return [
                'id' => $r->id, 'role' => $r->role, 'name' => ($en ? $r->name_en : $r->name_ar) ?: '—', 'group' => $groups->get($r->group_id)?->displayTitle(), 'group_id' => $r->group_id,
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
            $has = $group ? $this->has($group) : ['trainer' => false, 'trainees' => false];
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
