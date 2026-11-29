<?php

namespace App\Services\Programs;

use App\Models\GroupTrainer;
use App\Models\PlcSessionTrainer;
use App\Models\Program;
use App\Models\ProgramSession;
use App\Models\Registration;
use App\Models\Trainer;
use App\Models\TrainingGroup;
use App\Services\FileStorage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who is in each group of a programme, whichever screen put them there.
 *
 * A group gets its people in several ways: its supervisor is chosen on the group («سابر+») or, failing that, is the
 * programme's coordinator; a trainer is proposed for the group and approved, or is a trainer of the whole programme
 * (the programme form, the programme's side panel), or is given one of its sessions (the timetable, «سابر+», a
 * community's workshop); a trainee is registered, nominated, imported or moved into it. The programme page shows all
 * of them together with how each one came, so nobody is assigned twice because the page did not show them.
 *
 * It reads the same records as «برامجي» does for the person themselves (App\Services\Duties\MyDuties): somebody who
 * sees a group among their programmes is listed on that group here.
 */
class GroupPeople
{
    /** A registration in these states has left the group. */
    private const GONE = [Registration::STATUS_CANCELLED, Registration::STATUS_REJECTED, Registration::STATUS_WITHDRAWN];

    /** A registration in these states waits for somebody's decision. */
    private const WAITING = [Registration::STATUS_PENDING, Registration::STATUS_PENDING_MANAGER, Registration::STATUS_WAITLISTED];

    /**
     * @param  Collection<int, TrainingGroup>  $groups  the programme's groups
     * @return array<string, array{supervisor: ?array<string, mixed>, trainers: list<array<string, mixed>>, trainees: array{current: int, waiting: int, gone: int}}> by group id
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
        $sessions = ProgramSession::where('program_id', $program->id)->where('status', '!=', 'cancelled')->get(['id', 'training_group_id', 'trainer_id']);
        $byGroup = $sessions->groupBy(fn (ProgramSession $s) => (string) $s->training_group_id);
        // The trainers of a workshop's session (a community's workshop names several for one session).
        $extra = PlcSessionTrainer::whereIn('program_session_id', $sessions->pluck('id'))->where('status', '!=', 'replaced')->get(['program_session_id', 'trainer_id'])->groupBy('program_session_id');

        $people = Trainer::with('partner:id,name_ar,name_en')
            ->whereIn('id', $own->keys()->merge($assigned->flatten()->pluck('trainer_id'))->merge($sessions->pluck('trainer_id'))->merge($extra->flatten()->pluck('trainer_id'))->filter()->unique())
            ->get()->keyBy('id');

        $statuses = Registration::whereIn('training_group_id', $ids)->select('training_group_id', 'status', DB::raw('count(*) as n'))
            ->groupBy('training_group_id', 'status')->get()->groupBy('training_group_id');

        $out = [];
        foreach ($groups as $group) {
            $supervisor = $group->supervisor ?? $coordinator;
            $taught = [];   // trainer id => sessions of this group given to them
            foreach (($byGroup->get($group->id) ?? collect())->concat($byGroup->get('') ?? collect()) as $session) {
                foreach (collect([$session->trainer_id])->merge(($extra->get($session->id) ?? collect())->pluck('trainer_id'))->filter()->unique() as $trainerId) {
                    $taught[$trainerId] = ($taught[$trainerId] ?? 0) + 1;
                }
            }
            $proposals = ($assigned->get($group->id) ?? collect())->keyBy('trainer_id');
            $counts = ($statuses->get($group->id) ?? collect())->pluck('n', 'status');

            $out[$group->id] = [
                'supervisor' => $supervisor ? [
                    'id' => $supervisor->id, 'name' => $supervisor->displayName(), 'email' => $supervisor->email ?: null,
                    // 'group': chosen for this group. 'programme': the programme's coordinator stands in until one is.
                    'via' => $group->supervisor ? 'group' : 'programme',
                ] : null,
                'trainers' => $own->keys()->merge($proposals->keys())->merge(array_keys($taught))->unique()
                    ->map(fn (string $id) => $people->get($id))->filter()
                    ->map(fn (Trainer $t) => $this->trainer($t, $own->get($t->id)?->pivot->role, $proposals->get($t->id), $taught[$t->id] ?? 0))
                    // Whoever is in charge first: the leads, then the assistants, then a proposal still waiting or turned down.
                    ->sortBy(fn (array $row) => [$row['counts'] ? 0 : 1, $row['role'] === 'assistant' ? 1 : 0, $row['name']])->values()->all(),
                'trainees' => [
                    'current' => (int) $counts->except([...self::GONE, ...self::WAITING])->sum(),
                    'waiting' => (int) $counts->only(self::WAITING)->sum(),
                    'gone' => (int) $counts->only(self::GONE)->sum(),
                ],
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function trainer(Trainer $t, ?string $onProgramme, ?GroupTrainer $proposal, int $sessions): array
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
        ];
    }
}
