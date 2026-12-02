<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\GroupTrainer;
use App\Models\JobTitle;
use App\Models\Program;
use App\Models\ProgramSession;
use App\Models\Role;
use App\Models\SaberRevision;
use App\Models\Trainer;
use App\Models\TrainingGroup;
use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * The people of a group are changed from the programme page: its supervisor is chosen, changed and taken away, a
 * trainer is taken out however they came, and what «سابر+» still plans in an open draft is told apart and kept in step.
 */
class GroupPeopleChangesTest extends TestCase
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
        $program->update(['status' => Program::STATUS_PUBLISHED]);
        [$g1, $g2] = $program->groups()->orderBy('sequence')->get()->all();

        return [$admin, $program, $g1, $g2];
    }

    /** @return array<string, mixed> the people of one group as the page reads them */
    private function people(Program $program, TrainingGroup $group): array
    {
        return collect($this->getJson("/api/v1/admin/programs/{$program->id}/groups")->assertOk()->json('data'))->firstWhere('id', $group->id)['people'];
    }

    private function day(Program $program, TrainingGroup $group, Trainer $trainer, int $n, int $inDays, string $status = 'scheduled'): ProgramSession
    {
        return ProgramSession::create(['program_id' => $program->id, 'training_group_id' => $group->id, 'trainer_id' => $trainer->id, 'sequence' => $n, 'title_ar' => "اليوم {$n}", 'title_en' => "Day {$n}",
            'starts_at' => today()->addDays($inDays)->setTime(8, 0), 'ends_at' => today()->addDays($inDays)->setTime(11, 0), 'status' => $status]);
    }

    public function test_whoever_supervises_is_found_however_the_name_is_typed(): void
    {
        [$admin, $program, $g1, $g2] = $this->world();
        $first = $this->makeUser(Role::SUPERVISOR, ['name_ar' => 'المشرف التجريبي الأول', 'name' => 'Demo supervisor 1']);
        $coordinator = $this->makeUser(Role::COORDINATOR, ['name_ar' => 'منسّقة البرامج', 'name' => 'Programme coordinator']);
        $teacher = $this->makeUser(Role::EMPLOYEE, ['name_ar' => 'المشرف على نفسه فقط', 'name' => 'Only a teacher']);
        $left = $this->makeUser(Role::SUPERVISOR, ['name_ar' => 'المشرف السابق', 'name' => 'Former supervisor', 'status' => 'inactive']);
        $program->update(['coordinator_id' => $coordinator->id]);
        $g2->update(['supervisor_id' => $first->id]);

        $find = fn (string $q) => array_column($this->asUser($admin)->getJson("/api/v1/admin/groups/{$g1->id}/supervisor-search?q=".urlencode($q))->assertOk()->json('data'), 'id');
        // No shadda, a bare alef: the way it is typed.
        $this->assertSame([$first->id], $find('المشرف التجريبي الاول'));
        $this->assertSame([$first->id], $find('demo SUPERVISOR'));
        $this->assertSame([$coordinator->id], $find(explode('@', $coordinator->email)[0]));
        // Somebody who only teaches, or who has left, is not offered a group.
        $this->assertNotContains($teacher->id, $find('المشرف'));
        $this->assertNotContains($left->id, $find('المشرف'));

        // With nothing typed: the people already close to the group come first, with what each already carries.
        $suggested = $this->getJson("/api/v1/admin/groups/{$g1->id}/supervisor-search")->assertOk()->json('data');
        $this->assertSame([$coordinator->id, $first->id], array_slice(array_column($suggested, 'id'), 0, 2));
        $this->assertTrue($suggested[0]['coordinator']);
        $this->assertSame(1, $suggested[1]['groups']);
        $this->assertFalse($suggested[1]['current']);
    }

    public function test_a_group_is_given_a_supervisor_who_is_told_and_can_lose_them_again(): void
    {
        [$admin, $program, $g1] = $this->world();
        $coordinator = $this->makeUser(Role::COORDINATOR, ['name_ar' => 'منسّقة البرامج']);
        $program->update(['coordinator_id' => $coordinator->id]);
        $supervisor = $this->makeUser(Role::SUPERVISOR, ['name_ar' => 'المشرف التجريبي الأول']);

        $people = $this->asUser($admin)->putJson("/api/v1/admin/groups/{$g1->id}/supervisor", ['user_id' => $supervisor->id])->assertOk()->json('data.people');
        $this->assertSame([$supervisor->id, 'group'], [$people['supervisor']['id'], $people['supervisor']['via']]);
        $this->assertSame($supervisor->id, $g1->fresh()->supervisor_id);
        $this->assertSame(1, AppNotification::where('user_id', $supervisor->id)->where('type', 'program.supervisor_assigned')->count());
        $this->assertSame(1, AuditLog::where('action', 'group_supervisor_set')->where('auditable_id', $g1->id)->count());

        // Saving the programme (its dates, its seats, its status) leaves the group's own supervisor where they are.
        $program->update(['capacity' => 12, 'end_date' => today()->addDays(25)]);
        $program->update(['status' => Program::STATUS_REGISTRATION_OPEN]);
        $this->assertSame($supervisor->id, $g1->fresh()->supervisor_id);

        // The same person again changes nothing and tells nobody twice.
        $this->putJson("/api/v1/admin/groups/{$g1->id}/supervisor", ['user_id' => $supervisor->id])->assertOk();
        $this->assertSame(1, AppNotification::where('user_id', $supervisor->id)->where('type', 'program.supervisor_assigned')->count());

        // Taken away: the programme's coordinator stands in again.
        $people = $this->putJson("/api/v1/admin/groups/{$g1->id}/supervisor", ['user_id' => null])->assertOk()->json('data.people');
        $this->assertSame([$coordinator->id, 'programme'], [$people['supervisor']['id'], $people['supervisor']['via']]);
        $this->assertNull($g1->fresh()->supervisor_id);
        $this->assertSame(1, AuditLog::where('action', 'group_supervisor_cleared')->where('auditable_id', $g1->id)->count());

        // Somebody who does not supervise is refused, and so is somebody who may not manage groups.
        $teacher = $this->makeUser(Role::EMPLOYEE);
        $this->putJson("/api/v1/admin/groups/{$g1->id}/supervisor", ['user_id' => $teacher->id])->assertStatus(422)->assertJsonPath('code', 'supervisor_not_eligible');
        $this->putJson("/api/v1/admin/groups/{$g1->id}/supervisor", [])->assertStatus(422);
        $this->asUser($teacher)->putJson("/api/v1/admin/groups/{$g1->id}/supervisor", ['user_id' => $supervisor->id])->assertForbidden();
        $this->getJson("/api/v1/admin/groups/{$g1->id}/supervisor-search")->assertForbidden();
        $this->assertNull($g1->fresh()->supervisor_id);
    }

    public function test_a_draft_programme_is_not_announced_to_its_supervisor(): void
    {
        [$admin, $program, $g1] = $this->world();
        $program->update(['status' => Program::STATUS_DRAFT]);
        $supervisor = $this->makeUser(Role::SUPERVISOR);
        $this->asUser($admin)->putJson("/api/v1/admin/groups/{$g1->id}/supervisor", ['user_id' => $supervisor->id])->assertOk();
        $this->assertSame($supervisor->id, $g1->fresh()->supervisor_id);
        $this->assertSame(0, AppNotification::where('user_id', $supervisor->id)->where('type', 'program.supervisor_assigned')->count());
    }

    public function test_a_trainer_is_taken_out_of_a_group_however_they_came_and_keeps_what_they_taught(): void
    {
        [$admin, $program, $g1, $g2] = $this->world();
        $trainer = Trainer::create(['name_ar' => 'المدرّب التجريبي الأول', 'name_en' => 'Demo trainer 1', 'status' => 'active']);
        $other = Trainer::create(['name_ar' => 'مدرّبة أخرى', 'name_en' => 'Another trainer', 'status' => 'active']);
        // On the programme, proposed for the group, and on its timetable: one day held, two to come, one of the other group.
        $this->asUser($admin)->postJson("/api/v1/admin/programs/{$program->id}/trainers", ['trainer_id' => $trainer->id, 'role' => 'lead'])->assertCreated();
        GroupTrainer::create(['group_id' => $g1->id, 'trainer_id' => $trainer->id, 'role' => 'lead', 'status' => GroupTrainer::APPROVED, 'proposed_by' => $admin->id]);
        $held = $this->day($program, $g1, $trainer, 1, -2, 'completed');
        $coming = [$this->day($program, $g1, $trainer, 2, 3), $this->day($program, $g1, $trainer, 3, 4)];
        $elsewhere = $this->day($program, $g2, $trainer, 4, 5);
        $untouched = $this->day($program, $g1, $other, 5, 6);

        $row = collect($this->people($program, $g1)['trainers'])->firstWhere('id', $trainer->id);
        $this->assertSame(['programme' => true, 'assignment' => true, 'upcoming' => 2, 'kept' => 1], $row['removal']);

        $answer = $this->deleteJson("/api/v1/admin/groups/{$g1->id}/people/trainers/{$trainer->id}")->assertOk()->json('data');
        $this->assertSame(['programme' => true, 'assignment' => true, 'sessions' => 2, 'kept' => 1], $answer['removed']);
        $this->assertFalse($program->trainers()->whereKey($trainer->id)->exists());
        $this->assertFalse(GroupTrainer::where('group_id', $g1->id)->where('trainer_id', $trainer->id)->exists());
        $this->assertSame([null, null], [$coming[0]->fresh()->trainer_id, $coming[1]->fresh()->trainer_id]);
        // What was taught stays theirs, and so does the other group's day and the other trainer's.
        $this->assertSame($trainer->id, $held->fresh()->trainer_id);
        $this->assertSame($trainer->id, $elsewhere->fresh()->trainer_id);
        $this->assertSame($other->id, $untouched->fresh()->trainer_id);
        $this->assertSame(1, AuditLog::where('action', 'group_trainer_removed')->where('auditable_id', $g1->id)->count());

        // The group still names them for the day they taught, with nothing left to take away.
        $row = collect($answer['people']['trainers'])->firstWhere('id', $trainer->id);
        $this->assertSame(['programme' => false, 'assignment' => false, 'upcoming' => 0, 'kept' => 1], $row['removal']);
        $this->deleteJson("/api/v1/admin/groups/{$g1->id}/people/trainers/{$trainer->id}")->assertStatus(422)->assertJsonPath('code', 'trainer_not_removable');
        // Somebody who was never in the group, and somebody who may not change it.
        $stranger = Trainer::create(['name_ar' => 'غريب', 'name_en' => 'Stranger', 'status' => 'active']);
        $this->deleteJson("/api/v1/admin/groups/{$g1->id}/people/trainers/{$stranger->id}")->assertStatus(422);
        $this->asUser($this->makeUser(Role::EMPLOYEE))->deleteJson("/api/v1/admin/groups/{$g2->id}/people/trainers/{$trainer->id}")->assertForbidden();
        $this->assertSame($trainer->id, $elsewhere->fresh()->trainer_id);
    }

    public function test_what_saber_plans_in_an_open_draft_is_told_apart_and_kept_in_step(): void
    {
        [$admin, $program, $g1, $g2] = $this->world();
        $old = $this->makeUser(Role::COORDINATOR, ['name_ar' => 'المشرفة المخطّطة']);
        $new = $this->makeUser(Role::SUPERVISOR, ['name_ar' => 'المشرف التجريبي الأول']);
        $live = Trainer::create(['name_ar' => 'مدرب قائم', 'name_en' => 'Live trainer', 'status' => 'active']);
        $planned = Trainer::create(['name_ar' => 'مدرب مخطّط', 'name_en' => 'Planned trainer', 'status' => 'active']);
        $this->day($program, $g1, $live, 1, 3);
        $future = today()->addDays(3)->toDateString();
        $draft = SaberRevision::create(['program_id' => $program->id, 'status' => SaberRevision::DRAFT, 'source' => 'manual', 'created_by' => $admin->id, 'updated_by' => $admin->id, 'state' => ['program' => [], 'groups' => [
            ['key' => $g1->id, 'live' => true, 'deleted' => false, 'number' => 1, 'title' => 'المجموعة الأولى', 'color' => null, 'term' => null, 'supervisor_id' => $old->id, 'default_room_id' => null, 'status' => 'planned', 'days' => [
                ['idx' => 1, 'date' => $future, 'start_time' => '08:00', 'end_time' => '11:00', 'room_id' => null, 'trainer_id' => $live->id],
                ['idx' => 2, 'date' => today()->addDays(4)->toDateString(), 'start_time' => '08:00', 'end_time' => '11:00', 'room_id' => null, 'trainer_id' => $planned->id],
                ['idx' => 3, 'date' => today()->addDays(5)->toDateString(), 'start_time' => '08:00', 'end_time' => '11:00', 'room_id' => null, 'trainer_id' => $planned->id],
            ]],
            ['key' => $g2->id, 'live' => true, 'deleted' => false, 'number' => 2, 'title' => 'المجموعة الثانية', 'color' => null, 'term' => null, 'supervisor_id' => null, 'default_room_id' => null, 'status' => 'planned', 'days' => []],
        ]]]);

        // The page says what waits in the draft: a supervisor the group does not have, a trainer it does not have yet.
        $people = $this->asUser($admin)->people($program, $g1);
        $this->assertNull($people['supervisor']);
        $this->assertSame('draft', $people['planned']['status']);
        $this->assertSame($old->id, $people['planned']['supervisor']['id']);
        $this->assertSame([['id' => $planned->id, 'name' => 'مدرب مخطّط', 'days' => 2]], $people['planned']['trainers']);
        $this->assertNull($this->people($program, $g2)['planned']);

        // A supervisor chosen on the page goes into the draft too, so publishing it does not put the old one back.
        $people = $this->putJson("/api/v1/admin/groups/{$g1->id}/supervisor", ['user_id' => $new->id])->assertOk()->json('data.people');
        $this->assertSame($new->id, $draft->fresh()->state['groups'][0]['supervisor_id']);
        $this->assertNull($people['planned']['supervisor']);
        $this->assertNull($draft->fresh()->state['groups'][1]['supervisor_id']);

        // A trainer taken out of the group loses the draft's days still to come as well.
        $this->deleteJson("/api/v1/admin/groups/{$g1->id}/people/trainers/{$live->id}")->assertOk()->assertJsonPath('data.removed.sessions', 1);
        $days = $draft->fresh()->state['groups'][0]['days'];
        $this->assertSame([null, $planned->id, $planned->id], array_column($days, 'trainer_id'));
        $this->assertSame($future, $days[0]['date']);
    }
}
