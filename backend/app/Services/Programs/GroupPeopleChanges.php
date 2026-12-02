<?php

namespace App\Services\Programs;

use App\Exceptions\BusinessRuleException;
use App\Models\AuditLog;
use App\Models\GroupTrainer;
use App\Models\Program;
use App\Models\ProgramSession;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\TrainingGroup;
use App\Models\User;
use App\Services\Notifications\ApprovalNotices;
use App\Services\NotificationService;
use App\Support\ArabicSearch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Changing who is in a group from the programme page: giving the group a supervisor (or taking them away), and taking
 * a trainer out of the group however they came to it. Adding a trainer and adding or removing a trainee go through the
 * routes that already carry their rules (the programme's trainers, the proposal for a group, the registrations).
 *
 * A change made here is also written into the programme's open «سابر+» draft, when it has one: the draft holds the
 * whole plan of a group, and publishing it would otherwise put back what was just changed.
 */
class GroupPeopleChanges
{
    /** The roles whose holders supervise training groups. */
    public const SUPERVISING = [Role::SUPERVISOR, Role::COORDINATOR, Role::TRAINING_HEAD];

    private const SEARCH_LIMIT = 12;

    /** A programme in these states is not announced to the people assigned to it. */
    private const QUIET = [Program::STATUS_DRAFT, Program::STATUS_CANCELLED, Program::STATUS_ARCHIVED];

    public function __construct(private readonly GroupPeople $people, private readonly NotificationService $notifications) {}

    // ───────────────────────────── the supervisor

    /**
     * Who may be given the group: with nothing typed, the people already close to it (its supervisor, the programme's
     * coordinator, the supervisors of its sister groups) and then the rest by name; with a name or an e-mail typed,
     * whoever it finds, the name read however it is typed.
     *
     * @return list<array<string, mixed>>
     */
    public function supervisorCandidates(TrainingGroup $group, string $typed): array
    {
        $typed = trim($typed);
        $query = $this->supervising();
        if ($typed !== '') {
            $email = str_replace(['%', '_'], '', $typed);
            $query->where(fn ($w) => ArabicSearch::where($w, ['name', 'name_ar'], $typed)->when($email !== '', fn ($q) => $q->orWhereLike('email', "%{$email}%")));
        }
        $close = collect([$group->supervisor_id, $group->program?->coordinator_id])
            ->merge(TrainingGroup::where('program_id', $group->program_id)->whereNotNull('supervisor_id')->pluck('supervisor_id'))->filter()->unique()->values();
        $found = $query->with('roles:id,slug,name_ar,name_en')->orderBy('name_ar')->orderBy('name')->limit($typed === '' ? 200 : self::SEARCH_LIMIT)->get(['id', 'name', 'name_ar', 'email'])
            ->sortBy(fn (User $u) => [$close->search($u->id) === false ? 99 : $close->search($u->id)])->take(self::SEARCH_LIMIT)->values();
        $load = TrainingGroup::whereIn('supervisor_id', $found->pluck('id'))->where('status', '!=', TrainingGroup::CANCELLED)
            ->select('supervisor_id', DB::raw('count(*) as n'))->groupBy('supervisor_id')->pluck('n', 'supervisor_id');
        $en = app()->getLocale() === 'en';

        return $found->map(fn (User $u) => [
            'id' => $u->id, 'name' => $u->displayName(), 'email' => $u->email ?: null,
            'roles' => $u->roles->whereIn('slug', self::SUPERVISING)->map(fn (Role $r) => $en ? $r->name_en : $r->name_ar)->unique()->values()->all(),
            'current' => $u->id === $group->supervisor_id, 'coordinator' => $u->id === $group->program?->coordinator_id,
            // How many groups they supervise today, so the load is seen before another one is added to it.
            'groups' => (int) ($load[$u->id] ?? 0),
        ])->all();
    }

    /** Gives the group its supervisor, or takes the supervisor away (null): the programme's coordinator then stands in. */
    public function setSupervisor(TrainingGroup $group, ?User $supervisor, User $by): TrainingGroup
    {
        if ($supervisor && ! $this->supervising()->whereKey($supervisor->id)->exists()) {
            throw new BusinessRuleException(__('messages.groups.supervisor_not_eligible', ['name' => $supervisor->displayName()]), 'supervisor_not_eligible');
        }
        $before = $group->supervisor_id;
        if ($before === $supervisor?->id) {
            return $group;
        }

        DB::transaction(function () use ($group, $supervisor, $by, $before) {
            $group->update(['supervisor_id' => $supervisor?->id]);
            $this->mirror($group, fn (array $plan) => ['supervisor_id' => $supervisor?->id] + $plan, $by);
            $this->audit($group, 'group_supervisor_'.($supervisor ? 'set' : 'cleared'), ['from' => $before, 'to' => $supervisor?->id], $by);
        });

        $program = $group->program;
        if ($supervisor && $supervisor->id !== $by->id && ! in_array($program->status, self::QUIET, true)) {
            $this->notifications->send($supervisor, 'program.supervisor_assigned',
                ['ar' => 'أُسندت إليك مجموعة للإشراف', 'en' => 'A group was given to you to supervise'],
                ['ar' => "أنت مشرف «{$group->displayTitle('ar')}» من برنامج «{$program->title_ar}». تجدها في «برامجي».", 'en' => 'You supervise “'.$group->displayTitle('en').'” of “'.($program->title_en ?: $program->title_ar).'”. It is under My programmes.'],
                ['program_id' => $program->id, 'group_id' => $group->id, 'route' => '/admin/my-programs']);
        }

        // Approvals that waited for a supervisor are reported to the one the group now has.
        if ($supervisor) {
            app(ApprovalNotices::class)->queue($group->id);
        }

        return $group->refresh();
    }

    // ───────────────────────────── a trainer

    /**
     * Takes a trainer out of the group, however they came to it: off the programme (which covers every group of it),
     * off the assignment made for this group, and off the sessions of the group that have not started. A session
     * already held stays on the trainer's record: it is what they taught.
     *
     * @return array{programme: bool, assignment: bool, sessions: int, kept: int}
     */
    public function removeTrainer(TrainingGroup $group, Trainer $trainer, User $by): array
    {
        $program = $group->program;
        $onProgramme = $program->trainers()->whereKey($trainer->id)->exists();
        $assignment = GroupTrainer::where('group_id', $group->id)->where('trainer_id', $trainer->id)->first();
        $sessions = ProgramSession::where('program_id', $program->id)->where('trainer_id', $trainer->id)->where('status', '!=', 'cancelled')
            ->where(fn ($q) => $q->where('training_group_id', $group->id)->orWhereNull('training_group_id'))->get();
        $upcoming = $sessions->filter(fn (ProgramSession $s) => GroupPeople::notStarted($s));

        if (! $onProgramme && ! $assignment && $upcoming->isEmpty()) {
            throw new BusinessRuleException(__($sessions->isEmpty() ? 'messages.groups.trainer_not_in_group' : 'messages.groups.trainer_only_taught', ['name' => $trainer->translate('name')]), 'trainer_not_removable');
        }
        // Each part asks for the right it always needed: the programme and its timetable, or the group's assignments.
        if (($onProgramme || $upcoming->isNotEmpty()) && ! $by->hasPermission('programs.manage')) {
            throw new AuthorizationException(__('messages.groups.trainer_needs_programme_right'));
        }
        if ($assignment && ! $by->hasPermission('groups.manage')) {
            throw new AuthorizationException(__('messages.groups.trainer_needs_group_right'));
        }

        DB::transaction(function () use ($group, $program, $trainer, $by, $onProgramme, $assignment, $upcoming) {
            if ($onProgramme) {
                $program->trainers()->detach($trainer->id);
            }
            $assignment?->delete();
            ProgramSession::whereIn('id', $upcoming->pluck('id'))->update(['trainer_id' => null]);
            // The days still to come that the draft gives to this trainer are freed too.
            $today = today()->toDateString();
            $this->mirror($group, function (array $plan) use ($trainer, $today) {
                $plan['days'] = array_map(fn (array $d) => ($d['trainer_id'] ?? null) === $trainer->id && ($d['date'] ?? '') > $today ? ['trainer_id' => null] + $d : $d, $plan['days'] ?? []);

                return $plan;
            }, $by);
            $this->audit($group, 'group_trainer_removed', ['trainer_id' => $trainer->id, 'programme' => $onProgramme, 'assignment' => $assignment?->status, 'sessions' => $upcoming->count()], $by);
        });

        return ['programme' => $onProgramme, 'assignment' => $assignment !== null, 'sessions' => $upcoming->count(), 'kept' => $sessions->count() - $upcoming->count()];
    }

    // ───────────────────────────── shared

    /** The active people who hold a supervising role. @return Builder<User> */
    private function supervising(): Builder
    {
        return User::query()->where('status', 'active')->whereHas('roles', fn ($q) => $q->whereIn('slug', self::SUPERVISING));
    }

    /**
     * Writes the change into the programme's open «سابر+» draft too (its copy of this group), so publishing the draft
     * does not undo it.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    private function mirror(TrainingGroup $group, callable $change, User $by): void
    {
        $draft = $this->people->draft($group->program);
        if (! $draft) {
            return;
        }
        $state = $draft->state;
        $touched = false;
        foreach ($state['groups'] ?? [] as $i => $plan) {
            if (($plan['key'] ?? null) === $group->id && ! empty($plan['live']) && ($new = $change($plan)) != $plan) {
                $state['groups'][$i] = $new;
                $touched = true;
            }
        }
        if ($touched) {
            $draft->update(['state' => $state, 'updated_by' => $by->id]);
        }
    }

    /** @param  array<string, mixed>  $values */
    private function audit(TrainingGroup $group, string $action, array $values, User $by): void
    {
        AuditLog::create(['user_id' => $by->id, 'action' => $action, 'auditable_type' => TrainingGroup::class, 'auditable_id' => $group->id, 'new_values' => $values + ['program_id' => $group->program_id],
            'ip_address' => request()?->ip(), 'user_agent' => substr((string) request()?->userAgent(), 0, 255)]);
    }
}
