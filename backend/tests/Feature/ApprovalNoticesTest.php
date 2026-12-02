<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\ApprovalNotice;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\Program;
use App\Models\Registration;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\TrainingGroup;
use App\Models\User;
use App\Services\Notifications\ApprovalNotices;
use App\Services\Notifications\NotificationTemplates;
use App\Services\Push\PushSettings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * What follows an approval: the trainee is told, the trainer is told, then the group's supervisor is told that they were
 * approved and told — each by a notification only they receive — and the administrator can see who got it, who did
 * not, and why.
 */
class ApprovalNoticesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    /** @return array{0: User, 1: Program, 2: TrainingGroup, 3: User, 4: list<Employee>} */
    private function world(bool $withSupervisor = true): array
    {
        $admin = $this->makeUser(Role::CENTER_ADMIN);
        $id = $this->asUser($admin)->postJson('/api/v1/admin/programs', ['title_ar' => 'برنامج استراتيجيات التدريس النشط', 'title_en' => 'Active teaching strategies', 'total_hours' => 6, 'capacity' => 20,
            'start_date' => today()->addDays(20)->toDateString(), 'end_date' => today()->addDays(21)->toDateString(), 'target_groups' => [['job_title_id' => JobTitle::where('code', 'TEACHER')->value('id')]],
            'groups' => [['title_ar' => 'المجموعة الأولى']]])->assertCreated()->json('data.id');
        $program = Program::findOrFail($id);
        $program->update(['status' => Program::STATUS_PUBLISHED]);
        $group = $program->groups()->first();
        $supervisor = $this->makeUser(Role::SUPERVISOR, ['name_ar' => 'المشرف التجريبي الأول', 'name' => 'Demo supervisor 1']);
        if ($withSupervisor) {
            $group->update(['supervisor_id' => $supervisor->id]);
        }
        $school = $this->makeSchool();
        $staff = collect(range(1, 6))->map(fn ($i) => tap($this->makeEmployee(['school_id' => $school->id]), fn ($e) => $e->user->update(['name_ar' => "متدرب {$i}", 'name' => "Trainee {$i}"])))->all();

        return [$admin, $program, $group, $supervisor, $staff];
    }

    private function trainer(string $name, bool $account = true): Trainer
    {
        $user = $account ? $this->makeUser(Role::TRAINER, ['name_ar' => $name, 'name' => $name]) : null;

        return Trainer::create(['name_ar' => $name, 'name_en' => $name, 'status' => 'active', 'user_id' => $user?->id]);
    }

    /** @param  list<Employee>  $who */
    private function approve(TrainingGroup $group, array $who): void
    {
        $this->postJson("/api/v1/admin/groups/{$group->id}/trainees", ['employee_ids' => array_map(fn (Employee $e) => $e->id, $who)])->assertCreated();
    }

    private function addTrainer(Program $program, Trainer $trainer): void
    {
        $this->postJson("/api/v1/admin/programs/{$program->id}/trainers", ['trainer_id' => $trainer->id, 'role' => 'lead'])->assertCreated();
    }

    /** @return Collection<int, AppNotification> */
    private function inbox(User $user, ?string $type = null)
    {
        return AppNotification::where('user_id', $user->id)->when($type, fn ($q) => $q->where('type', $type))->latest()->get();
    }

    public function test_the_trainee_then_the_trainer_are_told_and_then_the_supervisor_that_they_were(): void
    {
        [$admin, $program, $group, $supervisor, $staff] = $this->world();
        $trainer = $this->trainer('المدرّب التجريبي الأول');

        // Trainees are approved first: each is told, and the supervisor is not told yet — the group has no trainer.
        $this->asUser($admin)->approve($group, [$staff[0], $staff[1]]);
        foreach ([$staff[0], $staff[1]] as $trainee) {
            $mine = $this->inbox($trainee->user, 'program.assigned');
            $this->assertCount(1, $mine);
            $this->assertStringContainsString('برنامج استراتيجيات التدريس النشط', $mine[0]->body_ar);
        }
        $this->assertCount(0, $this->inbox($supervisor, ApprovalNotices::TYPE));
        $this->assertSame(2, ApprovalNotice::where('role', ApprovalNotice::TRAINEE)->where('outcome', ApprovalNotice::NOTIFIED)->whereNull('digest_id')->count());

        // The trainer is given the programme: told, and now the supervisor is told about all three, in one notice.
        $this->addTrainer($program, $trainer);
        $this->assertCount(1, $this->inbox($trainer->user, 'trainer.assigned'));
        $notice = $this->inbox($supervisor, ApprovalNotices::TYPE);
        $this->assertCount(1, $notice);
        $this->assertSame('تم اعتماد المدرب والمتدربين', $notice[0]->title_ar);
        $this->assertSame('تم اعتماد المدرب «المدرّب التجريبي الأول» ومتدربَين في «المجموعة الأولى» من برنامج «برنامج استراتيجيات التدريس النشط»، وتم إشعارهم بذلك.', $notice[0]->body_ar);
        $this->assertStringContainsString('were approved', $notice[0]->body_en);
        $this->assertSame(['trainers' => 1, 'trainees' => 2], ['trainers' => $notice[0]->data['trainers'], 'trainees' => $notice[0]->data['trainees']]);
        $this->assertSame(0, ApprovalNotice::whereIn('role', [ApprovalNotice::TRAINEE, ApprovalNotice::TRAINER])->whereNull('digest_id')->count());

        // Each notice went to the one it concerns, and to nobody else.
        $this->assertEqualsCanonicalizing([$staff[0]->user_id, $staff[1]->user_id], AppNotification::where('type', 'program.assigned')->pluck('user_id')->all());
        $this->assertSame([$trainer->user_id], AppNotification::where('type', 'trainer.assigned')->pluck('user_id')->all());
        $this->assertSame([$supervisor->id], AppNotification::where('type', ApprovalNotices::TYPE)->pluck('user_id')->all());
        // Somebody reads their own notifications only.
        $seen = collect($this->asUser($staff[0]->user)->getJson('/api/v1/me/notifications')->assertOk()->json('data'))->pluck('type');
        $this->assertTrue($seen->contains('program.assigned'));
        $this->assertFalse($seen->contains(ApprovalNotices::TYPE) || $seen->contains('trainer.assigned'));
    }

    public function test_approvals_made_in_one_go_or_a_moment_apart_are_one_notice_and_later_ones_a_new_one(): void
    {
        [$admin, $program, $group, $supervisor, $staff] = $this->world();
        $this->asUser($admin)->addTrainer($program, $this->trainer('مدرب'));
        $this->approve($group, [$staff[0], $staff[1], $staff[2]]);
        $first = $this->inbox($supervisor, ApprovalNotices::TYPE);
        $this->assertCount(1, $first);
        $this->assertStringContainsString('3 متدربين', $first[0]->body_ar);

        // One more a moment later, the notice still unopened: it is added to the same notice.
        $this->approve($group, [$staff[3]]);
        $again = $this->inbox($supervisor, ApprovalNotices::TYPE);
        $this->assertCount(1, $again);
        $this->assertStringContainsString('4 متدربين', $again[0]->body_ar);
        $this->assertSame(1, ApprovalNotice::where('role', ApprovalNotice::SUPERVISOR)->count());

        // Once it was read, somebody approved later is news of its own: «آخرين».
        $again[0]->update(['read_at' => now()]);
        $this->approve($group, [$staff[4]]);
        $later = $this->inbox($supervisor, ApprovalNotices::TYPE);
        $this->assertCount(2, $later);
        $new = $later->firstWhere('id', '!=', $again[0]->id);
        $this->assertSame('تم اعتماد متدربين', $new->title_ar);
        $this->assertSame('تم اعتماد متدرب آخر في «المجموعة الأولى» من برنامج «برنامج استراتيجيات التدريس النشط»، وتم إشعارهم بذلك.', $new->body_ar);
        $this->assertSame('One more trainee was approved for “المجموعة الأولى” of “Active teaching strategies”, and they were told.', $new->body_en);
    }

    public function test_the_log_says_who_could_not_be_told_and_the_supervisor_is_told_so(): void
    {
        [$admin, $program, $group, $supervisor, $staff] = $this->world();
        $noAccount = $this->trainer('مدرب بلا حساب', false);
        // The trainee's notice is switched off by the administrator.
        app(NotificationTemplates::class)->ensure();
        NotificationTemplate::where('event', 'program.assigned')->update(['enabled' => false]);
        app(NotificationTemplates::class)->flush();

        $this->asUser($admin)->approve($group, [$staff[0]]);
        $this->addTrainer($program, $noAccount);

        $this->assertSame(ApprovalNotice::SWITCHED_OFF, ApprovalNotice::where('role', ApprovalNotice::TRAINEE)->value('outcome'));
        $this->assertSame(ApprovalNotice::NO_ACCOUNT, ApprovalNotice::where('role', ApprovalNotice::TRAINER)->value('outcome'));
        $notice = $this->inbox($supervisor, ApprovalNotices::TYPE);
        $this->assertCount(1, $notice);
        $this->assertStringContainsString('ولم يصل الإشعار إلى أحد منهم', $notice[0]->body_ar);

        $log = $this->getJson("/api/v1/admin/programs/{$program->id}/approval-notices")->assertOk()->json('data');
        $this->assertSame(['trainees' => 1, 'trainers' => 1, 'supervisor_notices' => 1, 'notified' => 1, 'not_notified' => 2, 'read' => 0, 'unreported' => 0], $log['summary']);
        $rows = collect($log['rows'])->keyBy('role');
        $this->assertSame([ApprovalNotice::SWITCHED_OFF, [], null], [$rows['trainee']['outcome'], $rows['trainee']['channels'], $rows['trainee']['notification']]);
        $this->assertSame('مدرب بلا حساب', $rows['trainer']['name']);
        $this->assertSame('المشرف التجريبي الأول', $rows['trainee']['reported']['to']);
        // The supervisor's own row: it arrived in the app. (No phone provider is set up here, so no other channel is listed.)
        $this->assertSame([['in_app', 'delivered']], array_map(fn ($c) => [$c['channel'], $c['status']], $rows['supervisor']['channels']));

        // Opened by the supervisor: the log shows it read, at once.
        $notice[0]->update(['read_at' => now()]);
        $log = $this->getJson("/api/v1/admin/programs/{$program->id}/approval-notices")->assertOk()->json('data');
        $this->assertSame('read', collect($log['rows'])->firstWhere('role', 'supervisor')['channels'][0]['status']);
        $this->assertSame(1, $log['summary']['read']);

        // The log is the administrator's: a trainee may not read it.
        $this->asUser($staff[0]->user)->getJson("/api/v1/admin/programs/{$program->id}/approval-notices")->assertForbidden();
    }

    public function test_approvals_wait_for_a_supervisor_and_reach_the_one_the_group_is_given(): void
    {
        [$admin, $program, $group, $supervisor, $staff] = $this->world(withSupervisor: false);
        $this->asUser($admin)->addTrainer($program, $this->trainer('مدرب'));
        $this->approve($group, [$staff[0], $staff[1]]);
        $this->assertSame(0, AppNotification::where('type', ApprovalNotices::TYPE)->count());
        $waiting = $this->getJson("/api/v1/admin/programs/{$program->id}/approval-notices")->assertOk()->json('data.waiting');
        $this->assertSame([['group_id' => $group->id, 'group' => 'المجموعة الأولى', 'reason' => 'no_supervisor', 'count' => 3]], $waiting);

        $this->putJson("/api/v1/admin/groups/{$group->id}/supervisor", ['user_id' => $supervisor->id])->assertOk();
        $this->assertCount(1, $this->inbox($supervisor, 'program.supervisor_assigned'));
        $notice = $this->inbox($supervisor, ApprovalNotices::TYPE);
        $this->assertCount(1, $notice);
        $this->assertStringContainsString('ومتدربَين', $notice[0]->body_ar);
        $this->assertSame([], $this->getJson("/api/v1/admin/programs/{$program->id}/approval-notices")->assertOk()->json('data.waiting'));
    }

    public function test_a_group_whose_trainer_was_told_before_the_log_existed_still_reports_its_trainees(): void
    {
        [$admin, $program, $group, $supervisor, $staff] = $this->world();
        $this->asUser($admin)->addTrainer($program, $this->trainer('مدرب قديم'));
        // As on a programme set up before this release: the trainer is in place, the log knows nothing of it.
        ApprovalNotice::query()->delete();

        $this->approve($group, [$staff[0], $staff[1], $staff[2]]);
        $notice = $this->inbox($supervisor, ApprovalNotices::TYPE);
        $this->assertCount(1, $notice);
        $this->assertSame('تم اعتماد متدربين', $notice[0]->title_ar);
        $this->assertSame('تم اعتماد 3 متدربين في «المجموعة الأولى» من برنامج «برنامج استراتيجيات التدريس النشط»، وتم إشعارهم بذلك.', $notice[0]->body_ar);
    }

    public function test_a_draft_programme_tells_no_supervisor_and_a_cancelled_place_is_not_an_approval(): void
    {
        [$admin, $program, $group, $supervisor, $staff] = $this->world();
        $program->update(['status' => Program::STATUS_DRAFT]);
        $this->asUser($admin)->addTrainer($program, $this->trainer('مدرب'));
        $this->approve($group, [$staff[0]]);
        $this->assertSame(0, AppNotification::where('type', ApprovalNotices::TYPE)->count());
        $this->assertSame('programme_quiet', $this->getJson("/api/v1/admin/programs/{$program->id}/approval-notices")->json('data.waiting.0.reason'));

        // A place that is cancelled writes nothing in the log of approvals.
        $before = ApprovalNotice::count();
        $registration = Registration::where('employee_id', $staff[0]->id)->first();
        $this->patchJson("/api/v1/admin/registrations/{$registration->id}/status", ['status' => 'cancelled'])->assertOk();
        $this->assertSame($before, ApprovalNotice::count());
    }

    public function test_the_menu_log_lists_each_programme_with_its_counts_newest_first(): void
    {
        [$admin, $program, $group, $supervisor, $staff] = $this->world();
        $this->asUser($admin)->addTrainer($program, $this->trainer('مدرب بلا حساب', false));
        $this->approve($group, [$staff[0], $staff[1]]);
        AppNotification::where('user_id', $staff[0]->user_id)->where('type', 'program.assigned')->update(['read_at' => now()]);

        // A second programme, approved later and still waiting for a trainer: it leads the list.
        $otherId = $this->postJson('/api/v1/admin/programs', ['title_ar' => 'برنامج القيادة المدرسية', 'title_en' => 'School leadership', 'total_hours' => 6, 'capacity' => 20,
            'start_date' => today()->addDays(40)->toDateString(), 'end_date' => today()->addDays(41)->toDateString(), 'groups' => [['title_ar' => 'المجموعة الأولى']]])->assertCreated()->json('data.id');
        $other = Program::findOrFail($otherId);
        $other->update(['status' => Program::STATUS_PUBLISHED]);
        $this->travel(5)->minutes();
        $this->approve($other->groups()->first(), [$staff[2]]);

        $data = $this->getJson('/api/v1/admin/notifications/approval-notices')->assertOk()->json('data');
        $this->assertSame(['programs' => 2, 'notified' => 4, 'read' => 1, 'not_notified' => 1, 'unreported' => 1], $data['summary']);
        $this->assertSame([$other->id, $program->id], array_column($data['programs'], 'id'));
        [$late, $first] = $data['programs'];
        $this->assertSame(['برنامج القيادة المدرسية', 1, 0, 0, 1, 0, 0, 1], [$late['title'], $late['trainees'], $late['trainers'], $late['supervisor_notices'], $late['notified'], $late['read'], $late['not_notified'], $late['unreported']]);
        $this->assertSame([2, 1, 1, 3, 1, 1, 0], [$first['trainees'], $first['trainers'], $first['supervisor_notices'], $first['notified'], $first['read'], $first['not_notified'], $first['unreported']]);
        $this->assertNotNull($late['last_at']);

        // The log is the administrator's: a trainee may not read it.
        $this->asUser($staff[0]->user)->getJson('/api/v1/admin/notifications/approval-notices')->assertForbidden();
    }

    public function test_the_phone_is_pushed_for_programme_and_trainer_notices_and_each_push_is_written_down(): void
    {
        // The notices about being given a programme were never pushed: their kind was not among those the phone takes.
        $settings = app(PushSettings::class);
        foreach (['program.assigned', 'trainer.assigned', 'trainer.assignment_decided', 'program.supervisor_assigned', ApprovalNotices::TYPE, 'registration.approved'] as $type) {
            $this->assertTrue($settings->allows($type), $type);
        }

        [$admin, $program, $group, , $staff] = $this->world();
        $this->asUser($admin)->approve($group, [$staff[0]]);
        $notification = AppNotification::where('user_id', $staff[0]->user_id)->where('type', 'program.assigned')->firstOrFail();
        // No phone provider is set up here: nothing is written for the phone, as for e-mail and SMS without one.
        $this->assertSame(0, NotificationDelivery::where('notification_id', $notification->id)->count());

        // The delivery log can be narrowed to one programme, whatever the kind of notification.
        $other = $this->postJson('/api/v1/admin/programs', ['title_ar' => 'برنامج آخر', 'total_hours' => 6, 'capacity' => 5, 'start_date' => today()->addDays(30)->toDateString(), 'end_date' => today()->addDays(31)->toDateString()])->assertCreated()->json('data.id');
        $mine = $this->getJson("/api/v1/admin/notifications/deliveries?program_id={$program->id}")->assertOk()->json('data.data');
        $this->assertNotEmpty($mine);
        $this->assertSame(['in_app'], collect($mine)->where('user_id', $staff[0]->user_id)->pluck('channel')->unique()->values()->all());
        $this->assertSame([], $this->getJson("/api/v1/admin/notifications/deliveries?program_id={$other}")->assertOk()->json('data.data'));
    }
}
