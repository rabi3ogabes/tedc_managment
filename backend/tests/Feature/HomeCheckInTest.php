<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Program;
use App\Models\Registration;
use App\Models\Role;
use App\Models\Trainer;
use Tests\TestCase;

class HomeCheckInTest extends TestCase
{
    public function test_check_in_is_offered_only_for_the_session_happening_now_and_the_rest_are_listed_below(): void
    {
        $employee = $this->makeEmployee();
        $program = $this->makeProgram();
        Registration::create(['program_id' => $program->id, 'employee_id' => $employee->id, 'source' => 'self', 'status' => Registration::STATUS_APPROVED]);

        // Nothing is happening now: no check-in, the upcoming sessions are listed.
        $later = $this->makeSession($program, now()->addDays(2));
        $this->makeSession($program, now()->addDays(3));
        $res = $this->asUser($employee->user)->getJson('/api/v1/me/home')->assertOk();
        $this->assertNull($res->json('data.current_session'));
        $this->assertCount(2, $res->json('data.upcoming_sessions'));
        $this->assertSame($later->id, $res->json('data.next_session.id'));

        // A session that started half an hour ago: check-in appears and it leaves the upcoming list.
        $live = $this->makeSession($program, now()->subMinutes(30));
        $res = $this->asUser($employee->user)->getJson('/api/v1/me/home')->assertOk();
        $this->assertSame($live->id, $res->json('data.current_session.id'));
        $this->assertTrue($res->json('data.current_session.live'));
        $this->assertNotContains($live->id, array_column($res->json('data.upcoming_sessions'), 'id'));
        $this->assertCount(2, $res->json('data.upcoming_sessions'));
    }

    public function test_the_home_screen_counts_what_the_person_still_has_to_do(): void
    {
        $employee = $this->makeEmployee();
        $program = $this->makeProgram();
        Registration::create(['program_id' => $program->id, 'employee_id' => $employee->id, 'source' => 'self', 'status' => Registration::STATUS_APPROVED]);
        $done = $this->makeProgram();
        Registration::create(['program_id' => $done->id, 'employee_id' => $employee->id, 'source' => 'self', 'status' => Registration::STATUS_COMPLETED, 'evaluation_completed' => false]);

        $todo = $this->asUser($employee->user)->getJson('/api/v1/me/home')->assertOk()->json('data.todo');

        $this->assertSame(['tasks', 'changes', 'evaluations', 'surveys'], array_keys($todo));
        $this->assertSame(1, $todo['evaluations']);
        $this->assertSame(0, $todo['tasks']);
    }

    public function test_the_home_gives_each_programme_its_days_to_come_its_trainers_and_what_was_attended(): void
    {
        $employee = $this->makeEmployee();
        $program = $this->makeProgram(['status' => Program::STATUS_IN_PROGRESS, 'start_date' => today()->subDay(), 'end_date' => today()->addDays(2), 'total_hours' => 12]);
        $user = $this->makeUser(Role::TRAINER, ['name_ar' => 'خالد']);
        $trainer = Trainer::create(['user_id' => $user->id, 'name_ar' => 'د. خالد المري', 'name_en' => 'Dr Khalid', 'email' => $user->email, 'status' => 'active']);
        $program->trainers()->attach($trainer->id, ['role' => 'lead']);
        $registration = Registration::create(['program_id' => $program->id, 'employee_id' => $employee->id, 'source' => 'self', 'status' => Registration::STATUS_APPROVED]);
        $held = $this->makeSession($program, now()->subDay()->setTime(8, 0), 3);
        $this->makeSession($program, now()->addDay()->setTime(8, 0), 3);
        $this->makeSession($program, now()->addDays(2)->setTime(8, 0), 3);
        Attendance::create(['program_session_id' => $held->id, 'registration_id' => $registration->id, 'employee_id' => $employee->id, 'status' => 'present', 'check_in_at' => $held->starts_at, 'method' => 'qr']);

        $row = $this->asUser($employee->user)->getJson('/api/v1/me/home')->assertOk()->json('data.upcoming_programs.0');
        $this->assertSame($registration->id, $row['registration_id']);
        $this->assertSame(3, $row['days_total']);
        $this->assertSame(1, $row['days_done']);
        $this->assertSame(1, $row['attended']);
        $this->assertEquals(12, $row['hours']);
        $this->assertCount(2, $row['days'], 'the days still to come, the soonest first');
        $this->assertTrue($row['days'][0]['starts_at'] < $row['days'][1]['starts_at']);
        $this->assertArrayHasKey('map_place', $row['days'][0]);
        $this->assertSame(['د. خالد المري'], $row['trainers']);

        // His programme page names who trains it.
        $this->asUser($employee->user)->getJson("/api/v1/me/registrations/{$registration->id}")->assertOk()->assertJsonPath('data.trainers.0.name', 'د. خالد المري');
    }
}
