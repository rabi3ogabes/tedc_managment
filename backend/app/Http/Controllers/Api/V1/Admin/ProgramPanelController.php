<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\GroupTrainer;
use App\Models\Program;
use App\Models\ProgramSession;
use App\Models\Registration;
use App\Models\Trainer;
use App\Models\TrainingGroup;
use App\Models\TrainingKit;
use App\Services\FileStorage;
use App\Services\Programs\ProgramInstruments;
use App\Services\Teaching\TrainerNotices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The programme's side panel: one place to see and change who is in a programme and what it teaches from — its
 * trainees, its trainers and its training kits — opened from the list of programmes without leaving it.
 *
 * Reading the panel answers with everything the three lists need and with what this person may do, so the screen offers
 * only the actions the server will accept. The trainees themselves are added, moved and withdrawn through the
 * registration routes that already carry the rules (target audience, seats, time conflicts); this controller adds what
 * was missing: one trainer or one kit at a time, where the programme form could only replace the whole list.
 */
class ProgramPanelController extends Controller
{
    public function __construct(private readonly ProgramInstruments $instruments) {}

    public function show(Program $program): JsonResponse
    {
        return response()->json(['data' => $this->panel($program)]);
    }

    // ───────────────────────────── trainers

    /** Makes somebody a trainer of the whole programme (every group of it), or changes the part they already have. */
    public function addTrainer(Request $request, Program $program): JsonResponse
    {
        $data = $request->validate(['trainer_id' => ['required', 'uuid', 'exists:trainers,id'], 'role' => ['sometimes', Rule::in(['lead', 'assistant'])]]);
        $trainer = Trainer::findOrFail($data['trainer_id']);
        if ($trainer->status !== 'active') {
            throw new BusinessRuleException(__('messages.trainer.inactive', ['trainer' => $trainer->translate('name')]), 'trainer_inactive');
        }
        $program->trainers()->syncWithoutDetaching([$trainer->id => ['role' => $data['role'] ?? 'lead']]);
        $this->audit($program, 'program_trainer_added', ['trainer_id' => $trainer->id, 'role' => $data['role'] ?? 'lead']);
        // The trainer is told once that the programme is theirs (never twice, however many times it is saved).
        app(TrainerNotices::class)->sync($program->fresh());

        return response()->json(['data' => $this->panel($program)], 201);
    }

    public function updateTrainer(Request $request, Program $program, Trainer $trainer): JsonResponse
    {
        $data = $request->validate(['role' => ['required', Rule::in(['lead', 'assistant'])]]);
        abort_unless($program->trainers()->updateExistingPivot($trainer->id, ['role' => $data['role']]) > 0 || $program->trainers()->whereKey($trainer->id)->exists(), 404);
        $this->audit($program, 'program_trainer_updated', ['trainer_id' => $trainer->id, 'role' => $data['role']]);

        return response()->json(['data' => $this->panel($program)]);
    }

    /** Takes the trainer off the programme. Sessions given to them by name stay theirs until somebody else is given them. */
    public function removeTrainer(Program $program, Trainer $trainer): JsonResponse
    {
        abort_unless($program->trainers()->detach($trainer->id) > 0, 404);
        $this->audit($program, 'program_trainer_removed', ['trainer_id' => $trainer->id]);

        return response()->json(['data' => $this->panel($program)]);
    }

    // ───────────────────────────── kits

    /** Adds one approved kit to the programme, pinned at the version it has now; a kit with assessment tools brings its draft tests. */
    public function addKit(Request $request, Program $program): JsonResponse
    {
        $data = $request->validate(['kit_id' => ['required', 'uuid', 'exists:training_kits,id']]);
        $kit = TrainingKit::findOrFail($data['kit_id']);
        if (! in_array($kit->status, [TrainingKit::APPROVED, TrainingKit::PUBLISHED], true)) {
            throw new BusinessRuleException(__('messages.program_panel.kit_not_approved', ['kit' => $kit->translate('title')]), 'kit_not_approved');
        }
        if (! DB::table('kit_program')->where('program_id', $program->id)->where('kit_id', $kit->id)->exists()) {
            DB::table('kit_program')->insert(['id' => (string) Str::uuid(), 'kit_id' => $kit->id, 'program_id' => $program->id, 'pinned_version' => $kit->version, 'created_at' => now(), 'updated_at' => now()]);
            if (! $kit->program_id) {
                $kit->update(['program_id' => $program->id]);
            }
            $this->instruments->refreshTests($program, $this->user());
            $this->audit($program, 'program_kit_added', ['kit' => $kit->code, 'version' => $kit->version]);
        }

        return response()->json(['data' => $this->panel($program)], 201);
    }

    /** Moves the programme to the kit's latest version (a programme keeps the version it was given until somebody says so). */
    public function updateKit(Request $request, Program $program, TrainingKit $kit): JsonResponse
    {
        $request->validate(['version' => ['required', Rule::in(['latest'])]]);
        $row = DB::table('kit_program')->where('program_id', $program->id)->where('kit_id', $kit->id);
        abort_unless($row->exists(), 404);
        $from = $row->value('pinned_version');
        $row->update(['pinned_version' => $kit->version, 'updated_at' => now()]);
        $this->audit($program, 'program_kit_version', ['kit' => $kit->code, 'from' => $from, 'to' => $kit->version]);

        return response()->json(['data' => $this->panel($program)]);
    }

    /** Takes the kit off the programme. A test already drafted from it stays with the programme: its questions are somebody's work. */
    public function removeKit(Program $program, TrainingKit $kit): JsonResponse
    {
        abort_unless(DB::table('kit_program')->where('program_id', $program->id)->where('kit_id', $kit->id)->delete() > 0, 404);
        $this->audit($program, 'program_kit_removed', ['kit' => $kit->code]);

        return response()->json(['data' => $this->panel($program)]);
    }

    // ───────────────────────────── what the panel shows

    /** @return array<string, mixed> */
    private function panel(Program $program): array
    {
        $program = $program->fresh();
        $user = $this->user();
        $can = fn (string ...$any) => collect($any)->contains(fn (string $p) => $user->hasPermission($p));
        $groups = TrainingGroup::where('program_id', $program->id)->orderBy('sequence')->get();
        $statuses = Registration::where('program_id', $program->id)->tap(fn ($q) => $this->scope()->constrainThroughEmployee($q))
            ->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status');
        $kits = $program->kits()->with('files:id,kit_id,name,category,kind')->orderBy('title_ar')->get();
        $trainers = $this->trainers($program, $groups);

        return [
            'program' => [
                'id' => $program->id, 'code' => $program->code, 'title' => $program->translate('title'), 'status' => $program->status, 'delivery_mode' => $program->delivery_mode,
                'start_date' => $program->start_date?->toDateString(), 'end_date' => $program->end_date?->toDateString(), 'total_hours' => (float) $program->total_hours, 'capacity' => (int) $program->capacity,
                'seats_taken' => (int) $statuses->only(Registration::SEAT_HOLDING)->sum(),
            ],
            'groups' => $groups->map(fn (TrainingGroup $g) => [
                'id' => $g->id, 'code' => $g->code, 'title' => $g->displayTitle(), 'status' => $g->status, 'capacity' => (int) $g->capacity, 'seats_available' => $g->seatsAvailable(),
                'open' => ! in_array($g->status, [TrainingGroup::CANCELLED, TrainingGroup::COMPLETED], true),
            ])->values(),
            'counts' => [
                'trainees' => (int) $statuses->except([Registration::STATUS_CANCELLED, Registration::STATUS_REJECTED, Registration::STATUS_WITHDRAWN])->sum(),
                'waiting' => (int) $statuses->only([Registration::STATUS_PENDING, Registration::STATUS_PENDING_MANAGER])->sum(),
                'trainers' => count($trainers), 'kits' => $kits->count(),
            ],
            'trainers' => $trainers,
            'kits' => $kits->map(fn (TrainingKit $k) => $this->instruments->kitRow($k, $program->delivery_mode) + [
                'pinned_version' => $k->pivot->pinned_version !== null ? (int) $k->pivot->pinned_version : null,
                'behind' => $k->pivot->pinned_version !== null && (int) $k->pivot->pinned_version < (int) $k->version,
            ])->values(),
            'can' => [
                'view_trainees' => $can('registrations.view'),
                'add_trainees' => $can('nominations.center', 'nominations.school'),
                'override_audience' => $can('nominations.center', 'nominations.school') && $this->isCenterStaff($user),
                'manage_trainees' => $can('registrations.manage'),
                // Choosing a trainer means reading the list of trainers, which has its own right.
                'manage_trainers' => $can('programs.manage') && $can('programs.view', 'trainers.manage'),
                'manage_kits' => $can('programs.manage'),
                'open_program' => $can('programs.view', 'programs.manage'),
            ],
        ];
    }

    /**
     * Everyone who trains the programme, however they came to: named on the programme itself (changed here), assigned
     * to one of its groups (decided on the Groups tab) or given one of its sessions.
     *
     * @param  Collection<int, TrainingGroup>  $groups
     * @return list<array<string, mixed>>
     */
    private function trainers(Program $program, $groups): array
    {
        $own = $program->trainers()->get()->keyBy('id');
        $assigned = GroupTrainer::whereIn('group_id', $groups->pluck('id'))->get()->groupBy('trainer_id');
        $sessions = ProgramSession::where('program_id', $program->id)->whereNotNull('trainer_id')->where('status', '!=', 'cancelled')
            ->select('trainer_id', DB::raw('count(*) as n'))->groupBy('trainer_id')->pluck('n', 'trainer_id');
        $ids = $own->keys()->merge($assigned->keys())->merge($sessions->keys())->unique();
        $people = Trainer::with('partner:id,name_ar,name_en')->whereIn('id', $ids)->get()->keyBy('id');
        $title = $groups->mapWithKeys(fn (TrainingGroup $g) => [$g->id => $g->displayTitle()]);

        return $ids->map(fn (string $id) => $people->get($id))->filter()
            ->sortBy(fn (Trainer $t) => [$own->has($t->id) ? 0 : 1, $own->get($t->id)?->pivot->role === 'assistant' ? 1 : 0, $t->name_ar])
            ->map(fn (Trainer $t) => [
                'id' => $t->id, 'name' => $t->translate('name'), 'title' => $t->translate('title'), 'photo_url' => FileStorage::publicUrl($t->photo_path),
                'organization' => $t->partner ? $t->partner->translate('name') : $t->organization, 'is_external' => (bool) $t->is_external, 'status' => $t->status,
                // Without an account the trainer is on the programme's papers but sees nothing of it in the app.
                'has_account' => $t->user_id !== null,
                'on_program' => $own->has($t->id), 'role' => $own->get($t->id)?->pivot->role,
                'groups' => ($assigned->get($t->id) ?? collect())->map(fn (GroupTrainer $a) => ['id' => $a->id, 'group' => $title[$a->group_id] ?? '—', 'role' => $a->role, 'status' => $a->status])->values(),
                'sessions' => (int) ($sessions[$t->id] ?? 0),
            ])->values()->all();
    }

    /** @param  array<string, mixed>  $values */
    private function audit(Program $program, string $action, array $values): void
    {
        AuditLog::create(['user_id' => $this->user()->id, 'action' => $action, 'auditable_type' => Program::class, 'auditable_id' => $program->id, 'new_values' => $values]);
    }
}
