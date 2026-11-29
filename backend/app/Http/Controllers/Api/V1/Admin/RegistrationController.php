<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\EmployeeResource;
use App\Http\Resources\RegistrationResource;
use App\Models\Employee;
use App\Models\Program;
use App\Models\Registration;
use App\Models\Role;
use App\Models\TrainingGroup;
use App\Services\BulkImportService;
use App\Services\Programs\ProgramAnnouncer;
use App\Services\RecommendationEngine;
use App\Services\RegistrationService;
use App\Support\ArabicSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class RegistrationController extends Controller
{
    public function __construct(private readonly RegistrationService $registrations) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $scope = $this->scope();

        $query = Registration::with(['employee.user', 'employee.school', 'employee.jobTitle', 'program', 'certificates', 'trainingGroup'])
            ->when($request->query('group_id'), fn ($q, $id) => $q->where('training_group_id', $id))
            ->tap(fn ($q) => $scope->constrainThroughEmployee($q))
            ->when($request->query('program_id'), fn ($q, $id) => $q->where('program_id', $id))
            ->when($request->query('status'), fn ($q, $s) => $q->whereIn('status', explode(',', $s)))
            ->when($request->query('source'), fn ($q, $s) => $q->where('source', $s))
            ->when($request->query('certificate_status'), fn ($q, $s) => $q->where('certificate_status', $s))
            ->when($request->query('q'), fn ($q, $term) => $q->whereHas('employee', fn ($e) => $e->whereLike('employee_no', "%{$term}%")
                ->orWhereHas('user', fn ($u) => ArabicSearch::where($u, ['name', 'name_ar'], (string) $term))))
            ->latest();

        return RegistrationResource::collection($query->paginate($this->perPage($request, 25)));
    }

    public function show(Registration $registration): RegistrationResource
    {
        $this->authorizeSchool($registration->employee);

        return new RegistrationResource($registration->load(['employee.user', 'employee.school', 'program', 'certificate']));
    }

    /**
     * Direct nomination by the training center or a school administrator.
     */
    public function nominate(Request $request, Program $program): JsonResponse
    {
        $data = $request->validate([
            'employee_ids' => ['required', 'array', 'min:1', 'max:200'],
            'employee_ids.*' => ['uuid', 'exists:employees,id'],
            'justification' => ['nullable', 'string', 'max:1000'],
            'override' => ['sometimes', 'boolean'],
            'group_id' => ['nullable', 'uuid', 'exists:training_groups,id'],
        ]);
        $group = isset($data['group_id']) ? TrainingGroup::findOrFail($data['group_id']) : null;

        $user = $this->user();
        $isCenter = $this->isCenterStaff($user);
        abort_unless($isCenter || $user->hasRole(Role::SCHOOL_ADMIN), 403);

        $results = [];
        $assigned = [];
        foreach (Employee::whereIn('id', $data['employee_ids'])->get() as $employee) {
            try {
                if (! $isCenter) {
                    $this->authorizeSchool($employee);
                }
                $registration = $this->registrations->nominate(
                    $program,
                    $employee,
                    $user,
                    $isCenter ? 'training_center' : 'school_admin',
                    $data['justification'] ?? null,
                    $isCenter && ($data['override'] ?? false),
                    $group,
                );
                $results[] = ['employee_id' => $employee->id, 'ok' => true, 'status' => $registration->status, 'registration_id' => $registration->id];
                $assigned[] = $registration;
            } catch (BusinessRuleException $e) {
                $results[] = ['employee_id' => $employee->id, 'ok' => false, 'message' => $e->getMessage(), 'details' => $e->details];
            }
        }

        // The centre's specialist assigned trainees directly: the programme's trainers and the schools' system administrators are told once for the whole batch.
        if ($isCenter && $assigned !== []) {
            app(ProgramAnnouncer::class)->traineesAssigned($program, $assigned);
        }

        return response()->json(['data' => $results], 201);
    }

    /** Moves trainees to a group of their programme (one registration or several): every trainee belongs to a group. */
    public function assignGroup(Request $request): JsonResponse
    {
        $data = $request->validate(['registration_ids' => ['required', 'array', 'min:1', 'max:200'], 'registration_ids.*' => ['uuid', 'exists:registrations,id'], 'group_id' => ['required', 'uuid', 'exists:training_groups,id'], 'override' => ['sometimes', 'boolean']]);
        $group = TrainingGroup::findOrFail($data['group_id']);
        $results = [];
        // In the order the administrator chose them: when seats run short, the first ones get them (the database returns no order of its own).
        $order = array_flip(array_values($data['registration_ids']));
        foreach (Registration::with('employee')->whereIn('id', $data['registration_ids'])->get()->sortBy(fn ($r) => $order[$r->id] ?? PHP_INT_MAX) as $registration) {
            try {
                $this->authorizeSchool($registration->employee);
                $this->registrations->assignToGroup($registration, $group, $this->user(), (bool) ($data['override'] ?? false) && $this->isCenterStaff());
                $results[] = ['registration_id' => $registration->id, 'ok' => true];
            } catch (BusinessRuleException $e) {
                $results[] = ['registration_id' => $registration->id, 'ok' => false, 'message' => $e->getMessage()];
            }
        }

        return response()->json(['data' => $results]);
    }

    public function updateStatus(Request $request, Registration $registration): RegistrationResource
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([Registration::STATUS_APPROVED, Registration::STATUS_REJECTED, Registration::STATUS_CANCELLED, Registration::STATUS_WAITLISTED, Registration::STATUS_COMPLETED])],
            'notes' => ['nullable', 'string', 'max:1000'],
            'override_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $this->registrations->transition($registration, $data['status'], $this->user(), $data['notes'] ?? null, $data['override_reason'] ?? null);

        return $this->show($registration->refresh());
    }

    public function bulkStatus(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['uuid'],
            'status' => ['required', Rule::in([Registration::STATUS_APPROVED, Registration::STATUS_REJECTED, Registration::STATUS_CANCELLED])],
        ]);

        $done = 0;
        $failed = [];
        foreach (Registration::whereIn('id', $data['ids'])->get() as $registration) {
            try {
                $this->registrations->transition($registration, $data['status'], $this->user());
                $done++;
            } catch (BusinessRuleException $e) {
                $failed[] = ['id' => $registration->id, 'message' => $e->getMessage()];
            }
        }

        return response()->json(['data' => ['updated' => $done, 'failed' => $failed]]);
    }

    public function import(Request $request, Program $program, BulkImportService $import): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:5120'],
            'override' => ['sometimes', 'boolean'],
        ]);

        $report = $import->importRegistrations(
            $program,
            $request->file('file')->getRealPath(),
            $this->user(),
            $this->isCenterStaff() && $request->boolean('override'),
        );

        return response()->json(['data' => $report]);
    }

    public function template(BulkImportService $import): BinaryFileResponse
    {
        return response()->download($import->template(), 'registrations-template.xlsx')->deleteFileAfterSend();
    }

    /**
     * Eligible employees ranked by skill gap — helps admins target nominations.
     */
    public function candidates(Request $request, Program $program, RecommendationEngine $engine): JsonResponse
    {
        $candidates = $engine->candidatesForProgram($program, $request->query('school_id'), 50, $this->scope());

        return response()->json(['data' => $candidates->map(fn ($c) => [
            'employee' => new EmployeeResource($c['employee']),
            'skill_gap' => $c['gap'],
        ])]);
    }

    private function authorizeSchool(Employee $employee): void
    {
        if (! $this->scope()->allowsEmployee($employee)) {
            throw new BusinessRuleException(__('messages.registration.outside_school'), 'outside_school');
        }
    }
}
