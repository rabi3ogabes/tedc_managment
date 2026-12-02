<?php

namespace App\Services\Programs;

use App\Models\GroupTrainer;
use App\Models\PlcSessionTrainer;
use App\Models\Program;
use App\Models\ProgramSession;
use App\Models\Registration;
use App\Models\SaberRevision;
use App\Models\Trainer;
use App\Models\TrainingGroup;
use App\Models\User;
use App\Services\FileStorage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who is in each group of a programme, whichever screen put them there.
 *
 * A group gets its people in several ways: its supervisor is chosen on the group (the programme page, «سابر+») or,
 * failing that, is the programme's coordinator; a trainer is proposed for the group and approved, or is a trainer of
 * the whole programme (the programme form, the programme's side panel), or is given one of its sessions (the timetable,
 * «سابر+», a community's workshop); a trainee is registered, nominated, imported or moved into it. The programme page
 * shows all of them together with how each one came, so nobody is assigned twice because the page did not show them.
 *
 * It reads the same records as «برامجي» does for the person themselves (App\Services\Duties\MyDuties): somebody who
 * sees a group among their programmes is listed on that group here. What «سابر+» still holds as a plan (an open draft
 * that nobody published) is not a fact yet: it is told apart, as `planned`, so the page can say where it waits.
 *
 * Changing them is App\Services\Programs\GroupPeopleChanges.
 */
class GroupPeople
{
    /** A registration in these states has left the group. */
    private const GONE = [Registration::STATUS_CANCELLED, Registration::STATUS_REJECTED, Registration::STATUS_WITHDRAWN];

    /** A registration in these states waits for somebody's decision. */
    private const WAITING = [Registration::STATUS_PENDING, Registration::STATUS_PENDING_MANAGER, Registration::STATUS_WAITLISTED];

    /**
     * @param  Collection<int, TrainingGroup>  $groups  the programme's groups
     * @return array<string, array{supervisor: ?array<string, mixed>, trainers: list<array<string, mixed>>, trainees: array{current: int, waiting: int, gone: int}, planned: ?array<string, mixed>}> by group id
     */
    public function of(Program $program, Collection $groups): array
    {
        if ($groups->isEmpty()) {
            return [];
        }
        $ids = $groups->pluck('id');
        $groups->loadMissing('supervisor:id,name,name_ar,email');
        $coordinator = $program->coordinator()->first(['id', 'name', 'name_ar', 'email']);

        $own = $program->trainers()->get()->keyBy('id');
        $assigned = GroupTrainer::whereIn('group_id', $ids)->get()->groupBy('group_id');
        // A session that belongs to no group is a session of every group of its programme (key '').
        $sessions = ProgramSession::where('program_id', $program->id)->where('status', '!=', 'cancelled')->get(['id', 'training_group_id', 'trainer_id', 'starts_at', 'status']);
        $byGroup = $sessions->groupBy(fn (ProgramSession $s) => (string) $s->training_group_id);
        // The trainers of a workshop's session (a community's workshop names several for one session).
        $extra = PlcSessionTrainer::whereIn('program_session_id', $sessions->pluck('id'))->where('status', '!=', 'replaced')->get(['program_session_id', 'trainer_id'])->groupBy('program_session_id');

        $draft = $this->draft($program);
        $planned = collect($draft?->state['groups'] ?? [])->filter(fn ($g) => ! empty($g['live']) && empty($g['deleted']))->keyBy('key');

        $people = Trainer::with('partner:id,name_ar,name_en')
            ->whereIn('id', $own->keys()->merge($assigned->flatten()->pluck('trainer_id'))->merge($sessions->pluck('trainer_id'))->merge($extra->flatten()->pluck('trainer_id'))
                ->merge($planned->flatMap(fn ($g) => array_column($g['days'] ?? [], 'trainer_id')))->filter()->unique())
            ->get()->keyBy('id');
        $plannedSupervisors = User::whereIn('id', $planned->pluck('supervisor_id')->filter()->unique())->get(['id', 'name', 'name_ar'])->keyBy('id');

        $statuses = Registration::whereIn('training_group_id', $ids)->select('training_group_id', 'status', DB::raw('count(*) as n'))
            ->groupBy('training_group_id', 'status')->get()->groupBy('training_group_id');

        $out = [];
        foreach ($groups as $group) {
            $supervisor = $group->supervisor ?? $coordinator;
            $taught = [];     // trainer id => sessions of this group given to them
            $upcoming = [];   // trainer id => those of them that have not started, which a removal takes back
            foreach ($this->sessionsOf($byGroup, $group) as $session) {
                foreach (collect([$session->trainer_id])->merge(($extra->get($session->id) ?? collect())->pluck('trainer_id'))->filter()->unique() as $trainerId) {
                    $taught[$trainerId] = ($taught[$trainerId] ?? 0) + 1;
                }
                if ($session->trainer_id && self::notStarted($session)) {
                    $upcoming[$session->trainer_id] = ($upcoming[$session->trainer_id] ?? 0) + 1;
                }
            }
            $proposals = ($assigned->get($group->id) ?? collect())->keyBy('trainer_id');
            $counts = ($statuses->get($group->id) ?? collect())->pluck('n', 'status');
            $here = $own->keys()->merge($proposals->keys())->merge(array_keys($taught))->unique();

            $out[$group->id] = [
                'supervisor' => $supervisor ? [
                    'id' => $supervisor->id, 'name' => $supervisor->displayName(), 'email' => $supervisor->email ?: null,
                    // 'group': chosen for this group. 'programme': the programme's coordinator stands in until one is.
                    'via' => $group->supervisor ? 'group' : 'programme',
                ] : null,
                'trainers' => $here->map(fn (string $id) => $people->get($id))->filter()
                    ->map(fn (Trainer $t) => $this->trainer($t, $own->get($t->id)?->pivot->role, $proposals->get($t->id), $taught[$t->id] ?? 0, $upcoming[$t->id] ?? 0))
                    // Whoever is in charge first: the leads, then the assistants, then a proposal still waiting or turned down.
                    ->sortBy(fn (array $row) => [$row['counts'] ? 0 : 1, $row['role'] === 'assistant' ? 1 : 0, $row['name']])->values()->all(),
                'trainees' => [
                    'current' => (int) $counts->except([...self::GONE, ...self::WAITING])->sum(),
                    'waiting' => (int) $counts->only(self::WAITING)->sum(),
                    'gone' => (int) $counts->only(self::GONE)->sum(),
                ],
                'planned' => $this->planned($draft, $planned->get($group->id), $group, $here, $people, $plannedSupervisors),
            ];
        }

        return $out;
    }

    /** The open «سابر+» draft of the programme, if it has one. */
    public function draft(Program $program): ?SaberRevision
    {
        return SaberRevision::where('program_id', $program->id)->whereIn('status', SaberRevision::OPEN)->latest()->first();
    }

    /** A session that has not started and is still to be held: the only kind a removal takes from a trainer. */
    public static function notStarted(ProgramSession $session): bool
    {
        return $session->status === 'scheduled' && $session->starts_at !== null && $session->starts_at->isFuture();
    }

    /**
     * The sessions of a group: its own, and those of the programme that belong to no group.
     *
     * @param  Collection<string, Collection<int, ProgramSession>>  $byGroup
     * @return Collection<int, ProgramSession>
     */
    private function sessionsOf(Collection $byGroup, TrainingGroup $group): Collection
    {
        return ($byGroup->get($group->id) ?? collect())->concat($byGroup->get('') ?? collect());
    }

    /**
     * What the open draft plans for the group and the group does not have yet: another supervisor, trainers for its days.
     *
     * @param  ?array<string, mixed>  $plan  the group as the draft holds it
     * @param  Collection<int, string>  $here  the trainers the group already shows
     * @param  Collection<string, Trainer>  $people
     * @param  Collection<string, User>  $supervisors
     * @return ?array<string, mixed>
     */
    private function planned(?SaberRevision $draft, ?array $plan, TrainingGroup $group, Collection $here, Collection $people, Collection $supervisors): ?array
    {
        if (! $draft || ! $plan) {
            return null;
        }
        $supervisorId = $plan['supervisor_id'] ?? null;
        $supervisor = $supervisorId && $supervisorId !== $group->supervisor_id ? $supervisors->get($supervisorId) : null;
        $days = collect($plan['days'] ?? [])->filter(fn ($d) => ! empty($d['trainer_id']) && ! $here->contains($d['trainer_id']))->countBy('trainer_id');
        $trainers = $days->map(fn (int $n, string $id) => $people->has($id) ? ['id' => $id, 'name' => $people->get($id)->translate('name'), 'days' => $n] : null)->filter()->values()->all();
        if (! $supervisor && $trainers === []) {
            return null;
        }

        return ['status' => $draft->status, 'supervisor' => $supervisor ? ['id' => $supervisor->id, 'name' => $supervisor->displayName()] : null, 'trainers' => $trainers];
    }

    /** @return array<string, mixed> */
    private function trainer(Trainer $t, ?string $onProgramme, ?GroupTrainer $proposal, int $sessions, int $upcoming): array
    {
        return [
            'id' => $t->id, 'name' => $t->translate('name'), 'title' => $t->translate('title'), 'photo_url' => FileStorage::publicUrl($t->photo_path),
            'organization' => $t->partner ? $t->partner->translate('name') : $t->organization, 'is_external' => (bool) $t->is_external,
            // Without an account the trainer is on the group's papers but sees nothing of it in the app.
            'has_account' => $t->user_id !== null,
            'role' => $onProgramme ?? $proposal?->role ?? 'lead',
            // Whether the person trains the group today: a proposal that waits, or was turned down, does not make them one by itself.
            'counts' => $onProgramme !== null || $sessions > 0 || $proposal?->status === GroupTrainer::APPROVED,
            // How they came: named on the programme (its role there), assigned to this group (the assignment), given sessions (how many).
            'programme' => $onProgramme,
            'assignment' => $proposal ? ['id' => $proposal->id, 'role' => $proposal->role, 'status' => $proposal->status] : null,
            'sessions' => $sessions,
            // What removing them from the group would undo, and the sessions already held that stay on their record.
            'removal' => ['programme' => $onProgramme !== null, 'assignment' => $proposal !== null, 'upcoming' => $upcoming, 'kept' => max(0, $sessions - $upcoming)],
        ];
    }
}
