<?php

namespace Tests\Feature;

use App\Models\GroupTrainer;
use App\Models\JobTitle;
use App\Models\PlcSessionTrainer;
use App\Models\Program;
use App\Models\ProgramSession;
use App\Models\Registration;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\TrainingGroup;
use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * The programme page shows who is in each group whichever screen put them there: the supervisor chosen on the group
 * (or the programme's coordinator), the trainers named on the programme, assigned to the group or given a session,
 * and how many trainees are in, waiting or gone.
 */
class GroupPeopleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    /** @return array{0: User, 1: Program, 2: TrainingGroup, 3: TrainingGroup} */
    private function world(): array
    {
        $admin = $this->makeUser(Role::CENTER_ADMIN);
        $id = $this->asUser($admin)->postJson('/api/v1/admin/programs', ['title_ar' => 'برنامج استراتيجيات التدريس النشط', 'total_hours' => 6, 'capacity' => 10, 'start_date' => today()->addDays(20)->toDateString(),
            'end_date' => today()->addDays(21)->toDateString(), 'target_groups' => [['job_title_id' => JobTitle::where('code', 'TEACHER')->value('id')]], 'groups' => [['title_ar' => 'المجموعة الأولى'], ['title_ar' => 'المجموعة الثانية']]])->assertCreated()->json('data.id');
        $program = Program::findOrFail($id);
        [$g1, $g2] = $program->groups()->orderBy('sequence')->get()->all();

        return [$admin, $program, $g1, $g2];
    }

    /** @return array<string, array<string, mixed>> the people of each group, by the group's id */
    private function people(Program $program): array
    {
        return collect($this->getJson("/api/v1/admin/programs/{$program->id}/groups")->assertOk()->json('data'))->mapWithKeys(fn (array $g) => [$g['id'] => $g['people']])->all();
    }

    private function day(Program $program, ?TrainingGroup $group, ?Trainer $trainer, int $n, string $status = 'scheduled'): ProgramSession
    {
        return ProgramSession::create(['program_id' => $program->id, 'training_group_id' => $group?->id, 'trainer_id' => $trainer?->id, 'sequence' => $n, 'title_ar' => "اليوم {$n}", 'title_en' => "Day {$n}",
            'starts_at' => today()->addDays(20 + $n)->setTime(8, 0), 'ends_at' => today()->addDays(20 + $n)->setTime(11, 0), 'status' => $status]);
    }

    public function test_a_group_shows_its_supervisor_or_the_programmes_coordinator(): void
    {
        [$admin, $program, $g1, $g2] = $this->world();
        $this->assertNull($this->asUser($admin)->people($program)[$g1->id]['supervisor']);

        // The programme's coordinator stands in for every group until a group is given a supervisor of its own.
        $coordinator = $this->makeUser(Role::COORDINATOR, ['name_ar' => 'منسّقة البرنامج']);
        $program->update(['coordinator_id' => $coordinator->id]);
        $supervisor = $this->makeUser(Role::SUPERVISOR, ['name_ar' => 'المشرف التجريبي الأول']);
        $g1->update(['supervisor_id' => $supervisor->id]);   // as «سابر+» does

        $people = $this->people($program);
        $this->assertSame(['id' => $supervisor->id, 'via' => 'group'], array_intersect_key($people[$g1->id]['supervisor'], ['id' => 1, 'via' => 1]));
        $this->assertSame('المشرف التجريبي الأول', $people[$g1->id]['supervisor']['name']);
        $this->assertSame(['id' => $coordinator->id, 'via' => 'programme'], array_intersect_key($people[$g2->id]['supervisor'], ['id' => 1, 'via' => 1]));
    }

    public function test_a_group_shows_every_trainer_however_they_came_to_it(): void
    {
        [$admin, $program, $g1, $g2] = $this->world();
        $mk = fn (string $name) => Trainer::create(['name_ar' => $name, 'name_en' => $name, 'status' => 'active']);
        [$whole, $proposed, $approved, $refused, $bySession, $everyGroup, $workshop, $elsewhere] = array_map($mk, ['مدرب البرنامج', 'مرشح', 'معتمد', 'مرفوض', 'مدرب جلسة', 'مدرب كل المجموعات', 'مدرب ورشة', 'مدرب آخر']);

        // On the programme itself (its side panel): a trainer of every group of it.
        $this->asUser($admin)->postJson("/api/v1/admin/programs/{$program->id}/trainers", ['trainer_id' => $whole->id, 'role' => 'assistant'])->assertCreated();
        // On the group (the Groups tab): proposed, approved, turned down.
        foreach ([[$proposed, GroupTrainer::PROPOSED], [$approved, GroupTrainer::APPROVED], [$refused, GroupTrainer::REJECTED]] as [$trainer, $status]) {
            GroupTrainer::create(['group_id' => $g1->id, 'trainer_id' => $trainer->id, 'role' => 'lead', 'status' => $status, 'proposed_by' => $admin->id]);
        }
        // On the timetable: two sessions of the group, one of every group, one that was cancelled, one of the other group.
        $this->day($program, $g1, $bySession, 1);
        $this->day($program, $g1, $bySession, 2);
        // An older session that belongs to no group is a session of every group (a new one is given the first group).
        $this->day($program, null, $everyGroup, 3)->forceFill(['training_group_id' => null])->save();
        $this->day($program, $g1, $elsewhere, 4, 'cancelled');
        $this->day($program, $g2, $elsewhere, 5);
        // A workshop's session names more than one trainer.
        PlcSessionTrainer::create(['program_session_id' => $this->day($program, $g1, null, 6)->id, 'trainer_id' => $workshop->id, 'role' => 'co', 'status' => 'planned']);

        $people = $this->people($program);
        $first = collect($people[$g1->id]['trainers'])->keyBy('id');
        $this->assertEqualsCanonicalizing([$whole->id, $proposed->id, $approved->id, $refused->id, $bySession->id, $everyGroup->id, $workshop->id], $first->keys()->all());

        $this->assertSame(['assistant', 'assistant', 0, true], [$first[$whole->id]['programme'], $first[$whole->id]['role'], $first[$whole->id]['sessions'], $first[$whole->id]['counts']]);
        $this->assertNull($first[$whole->id]['assignment']);
        $this->assertSame([2, true, null], [$first[$bySession->id]['sessions'], $first[$bySession->id]['counts'], $first[$bySession->id]['programme']]);
        $this->assertSame(1, $first[$everyGroup->id]['sessions']);
        $this->assertSame(1, $first[$workshop->id]['sessions']);
        $this->assertSame([GroupTrainer::APPROVED, 'lead'], [$first[$approved->id]['assignment']['status'], $first[$approved->id]['assignment']['role']]);
        $this->assertTrue($first[$approved->id]['counts']);
        // A proposal that waits, or was turned down, is shown for what it is: not a trainer of the group yet.
        $this->assertSame([GroupTrainer::PROPOSED, false], [$first[$proposed->id]['assignment']['status'], $first[$proposed->id]['counts']]);
        $this->assertSame([GroupTrainer::REJECTED, false], [$first[$refused->id]['assignment']['status'], $first[$refused->id]['counts']]);
        // Those who train the group come before those who do not yet.
        $this->assertSame([true, true, true, true, true, false, false], array_column($people[$g1->id]['trainers'], 'counts'));

        // The other group: the programme's trainer, the trainer of the session of every group, and its own session's trainer.
        $this->assertEqualsCanonicalizing([$whole->id, $everyGroup->id, $elsewhere->id], array_column($people[$g2->id]['trainers'], 'id'));
    }

    public function test_a_group_counts_its_trainees_in_waiting_and_gone(): void
    {
        [$admin, $program, $g1, $g2] = $this->world();
        $school = $this->makeSchool();
        $staff = collect(range(1, 5))->map(fn () => $this->makeEmployee(['school_id' => $school->id]));
        $this->asUser($admin)->postJson("/api/v1/admin/groups/{$g1->id}/trainees", ['employee_ids' => $staff->take(4)->pluck('id')->all()])->assertCreated();
        $this->postJson("/api/v1/admin/groups/{$g2->id}/trainees", ['employee_ids' => [$staff[4]->id]])->assertCreated();
        Registration::where('employee_id', $staff[1]->id)->update(['status' => Registration::STATUS_PENDING]);
        Registration::where('employee_id', $staff[2]->id)->update(['status' => Registration::STATUS_WAITLISTED]);
        Registration::where('employee_id', $staff[3]->id)->update(['status' => Registration::STATUS_WITHDRAWN]);

        $people = $this->people($program);
        $this->assertSame(['current' => 1, 'waiting' => 2, 'gone' => 1], $people[$g1->id]['trainees']);
        $this->assertSame(['current' => 1, 'waiting' => 0, 'gone' => 0], $people[$g2->id]['trainees']);
        // The list itself is the one the page always had.
        $this->assertCount(4, $this->getJson("/api/v1/admin/groups/{$g1->id}/participants")->assertOk()->json('data'));
    }
}
