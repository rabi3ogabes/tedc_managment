<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Trainer;
use App\Models\TrainingGroup;
use App\Models\User;
use App\Services\Programs\GroupPeople;
use App\Services\Programs\GroupPeopleChanges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The people of one group, changed from the programme page: its supervisor is chosen, changed or taken away, and a
 * trainer is taken out of the group. Each answer carries the group's people as they are now, so the page shows the
 * change without asking again. (A trainer is added with the programme's trainers or a proposal for the group, and a
 * trainee with the registrations: those routes already carry their rules.)
 */
class GroupPeopleController extends Controller
{
    public function __construct(private readonly GroupPeople $people, private readonly GroupPeopleChanges $changes) {}

    /** Who can be given the group to supervise: suggestions with nothing typed, a search otherwise. */
    public function supervisors(Request $request, TrainingGroup $group): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:120']]);

        return response()->json(['data' => $this->changes->supervisorCandidates($group, (string) ($data['q'] ?? ''))]);
    }

    public function setSupervisor(Request $request, TrainingGroup $group): JsonResponse
    {
        $data = $request->validate(['user_id' => ['present', 'nullable', 'uuid', 'exists:users,id']]);
        $this->changes->setSupervisor($group, $data['user_id'] ? User::findOrFail($data['user_id']) : null, $this->user());

        return response()->json(['data' => ['people' => $this->now($group)]]);
    }

    public function removeTrainer(TrainingGroup $group, Trainer $trainer): JsonResponse
    {
        $removed = $this->changes->removeTrainer($group, $trainer, $this->user());

        return response()->json(['data' => ['removed' => $removed, 'people' => $this->now($group)]]);
    }

    /** @return array<string, mixed> the group's people after the change */
    private function now(TrainingGroup $group): array
    {
        $fresh = TrainingGroup::whereKey($group->id)->get();

        return $this->people->of($fresh->first()->program, $fresh)[$group->id];
    }
}
