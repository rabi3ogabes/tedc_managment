<?php

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\TrainingRoom;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AppHomeLayoutTest extends TestCase
{
    public function test_each_kind_of_person_starts_with_their_own_view(): void
    {
        $trainee = $this->asUser($this->makeEmployee()->user)->getJson('/api/v1/me/app-home')->assertOk()->json('data');
        $this->assertSame('employee', $trainee['role']);
        $this->assertSame(['scan', 'shortcuts', 'programs', 'hours', 'todo', 'stats', 'needs', 'dashboard', 'sessions', 'recommended'], $trainee['sections']);
        $this->assertSame([], $trainee['actions']);

        $trainer = $this->asUser($this->makeUser(Role::TRAINER))->getJson('/api/v1/me/app-home')->assertOk()->json('data');
        $this->assertSame(['now', 'numbers', 'today', 'running', 'upcoming', 'actions', 'dashboard', 'switch'], $trainer['sections']);
        $this->assertSame(2, $trainer['layout']);
        $this->assertSame(['now', 'numbers', 'today', 'running', 'upcoming', 'actions', 'dashboard', 'switch'], $this->asUser($this->makeUser(Role::SUPERVISOR))->getJson('/api/v1/me/app-home')->assertOk()->json('data.sections'));

        $exec = $this->asUser($this->makeUser(Role::EXECUTIVE))->getJson('/api/v1/me/app-home')->assertOk()->json('data');
        $this->assertSame('dashboard', $exec['sections'][0]);
        // The older mobile config still carries the trainee's cards.
        $this->assertSame($trainee['sections'], $this->getJson('/api/v1/public/mobile-config')->json('data.home.sections'));
    }

    public function test_a_trainers_day_names_the_room_so_the_app_can_show_the_way_to_it(): void
    {
        $user = $this->makeUser(Role::TRAINER);
        $trainer = Trainer::create(['user_id' => $user->id, 'name_ar' => 'مدرب', 'name_en' => 'Trainer', 'status' => 'active']);
        $room = TrainingRoom::create(['code' => 'R14', 'name_ar' => 'قاعة التدريب 14', 'name_en' => 'Training Room 14', 'capacity' => 20, 'status' => 'active']);
        $session = $this->makeSession($this->makeProgram(), now()->setTime(11, 0));
        $session->update(['trainer_id' => $trainer->id, 'training_room_id' => $room->id, 'mode' => 'in_person']);

        $today = $this->asUser($user)->getJson('/api/v1/me/app-home')->assertOk()->json('data.today');
        $this->assertCount(1, $today);
        $this->assertSame($room->id, $today[0]['room_id']);
        $this->assertSame('in_person', $today[0]['mode']);
        $this->assertSame('قاعة التدريب 14', $today[0]['location']);
    }

    public function test_action_tiles_show_only_what_is_waiting_and_only_to_people_who_can_act_on_it(): void
    {
        $employee = $this->makeEmployee();
        Registration::create(['program_id' => $this->makeProgram()->id, 'employee_id' => $employee->id, 'source' => 'self', 'status' => Registration::STATUS_PENDING]);

        $admin = $this->makeUser(Role::CENTER_ADMIN);
        $tiles = $this->asUser($admin)->getJson('/api/v1/me/app-home')->assertOk()->json('data.actions');
        $byKey = array_column($tiles, null, 'key');
        $this->assertSame(1, $byKey['approvals_center']['count']);
        $this->assertArrayNotHasKey('assignments', $byKey);                 // nothing waiting: no tile
        $this->assertSame('/admin/approvals', $byKey['approvals_center']['web']);

        // A trainee has no actions card, so nothing is computed or sent for them.
        $this->assertSame([], $this->asUser($employee->user)->getJson('/api/v1/me/app-home')->json('data.actions'));
    }

    public function test_the_administrator_changes_one_role_without_touching_the_others(): void
    {
        $admin = $this->makeUser(Role::CENTER_ADMIN);
        $res = $this->asUser($admin)->putJson('/api/v1/admin/app-home', ['role' => 'trainer', 'sections' => [
            ['key' => 'actions', 'enabled' => true], ['key' => 'today', 'enabled' => false], ['key' => 'approvals_manager', 'enabled' => false],
        ]])->assertOk();
        $this->assertTrue(collect($res->json('data'))->firstWhere('role', 'trainer')['customised']);
        $this->assertFalse(collect($res->json('data'))->firstWhere('role', 'employee')['customised']);
        Cache::flush();

        $trainer = $this->asUser($this->makeUser(Role::TRAINER))->getJson('/api/v1/me/app-home')->assertOk()->json('data');
        $this->assertSame(['now', 'numbers', 'running', 'upcoming', 'actions', 'dashboard', 'switch'], $trainer['sections'], 'the cards of his own home lead a view saved before they existed; «today» stays off');
        $this->assertSame(['scan', 'shortcuts', 'programs', 'hours', 'todo', 'stats', 'needs', 'dashboard', 'sessions', 'recommended'], $this->asUser($this->makeEmployee()->user)->getJson('/api/v1/me/app-home')->json('data.sections'));

        $this->asUser($admin)->deleteJson('/api/v1/admin/app-home?role=trainer')->assertOk();
        Cache::flush();
        $this->assertSame(['now', 'numbers', 'today', 'running', 'upcoming', 'actions', 'dashboard', 'switch'], $this->asUser($this->makeUser(Role::TRAINER))->getJson('/api/v1/me/app-home')->json('data.sections'));
    }

    public function test_only_settings_managers_change_it_and_bad_input_is_refused(): void
    {
        $body = ['role' => 'trainer', 'sections' => [['key' => 'hours', 'enabled' => true]]];
        $this->asUser($this->makeUser())->putJson('/api/v1/admin/app-home', $body)->assertForbidden();
        $admin = $this->makeUser(Role::CENTER_ADMIN);
        foreach ([
            ['role' => 'janitor', 'sections' => [['key' => 'hours', 'enabled' => true]]],
            ['role' => 'trainer', 'sections' => [['key' => 'nope', 'enabled' => true]]],
            ['role' => 'trainer', 'sections' => [['key' => 'hours', 'enabled' => true], ['key' => 'hours', 'enabled' => false]]],
        ] as $bad) {
            $this->asUser($admin)->putJson('/api/v1/admin/app-home', $bad)->assertStatus(422);
        }
        $this->asUser($admin)->deleteJson('/api/v1/admin/app-home?role=janitor')->assertStatus(422);
    }

    public function test_the_administrator_orders_and_switches_the_cards_of_a_supervisors_own_home(): void
    {
        $admin = $this->makeUser(Role::CENTER_ADMIN);
        $meta = $this->asUser($admin)->getJson('/api/v1/admin/app-home')->assertOk()->json('meta.cards');
        foreach (['now', 'numbers', 'running', 'upcoming', 'switch', 'shortcuts'] as $card) {
            $this->assertContains($card, $meta);
        }
        // The upcoming programmes first, the numbers off.
        $this->asUser($admin)->putJson('/api/v1/admin/app-home', ['role' => 'supervisor', 'sections' => [
            ['key' => 'upcoming', 'enabled' => true], ['key' => 'now', 'enabled' => true], ['key' => 'numbers', 'enabled' => false], ['key' => 'running', 'enabled' => true],
        ]])->assertOk();
        Cache::flush();

        $sections = $this->asUser($this->makeUser(Role::SUPERVISOR))->getJson('/api/v1/me/app-home')->assertOk()->json('data.sections');
        $this->assertSame(['upcoming', 'now', 'running'], array_slice($sections, 0, 3));
        $this->assertNotContains('numbers', $sections);
        // A trainer's view is his own.
        $this->assertSame('now', $this->asUser($this->makeUser(Role::TRAINER))->getJson('/api/v1/me/app-home')->json('data.sections.0'));
    }
}
