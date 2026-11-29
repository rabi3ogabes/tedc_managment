<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\NotificationCampaign;
use App\Models\PartnerOrganization;
use App\Models\Role;
use App\Models\SchoolGroup;
use App\Models\Skill;
use App\Models\Trainer;
use App\Models\TrainingKit;
use App\Models\TrainingRoom;
use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * A name or a title is found however it is typed, wherever it is looked for: a school stored as «مدرسة الإسراء» answers
 * to «مدرسه الاسراء». Codes, e-mail addresses and phone numbers are still compared as they are written.
 */
class ArabicSearchEverywhereTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->admin = $this->makeUser(Role::SUPER_ADMIN, ['name' => 'Root', 'name_ar' => 'مدير النظام']);
    }

    /** The ids a list answers with for one search, as the administrator. @return list<string> */
    private function found(string $url, string $typed, string $key = 'data', string $column = 'id'): array
    {
        $sep = str_contains($url, '?') ? '&' : '?';
        $rows = $this->asUser($this->admin)->getJson($url.$sep.'q='.urlencode($typed))->assertOk()->json($key);

        return array_values(array_column($rows, $column));
    }

    private function person(string $nameAr, string $name, string $role = Role::EMPLOYEE): User
    {
        return $this->makeUser($role, ['name_ar' => $nameAr, 'name' => $name]);
    }

    public function test_a_school_is_found_by_a_name_typed_without_its_hamza_and_taa_marbuta(): void
    {
        $school = $this->makeSchool(['code' => 'ISR-77', 'name_ar' => 'مدرسة الإسراء الابتدائية', 'name_en' => 'Al Israa Primary']);
        $this->makeSchool(['code' => 'NUR-12', 'name_ar' => 'مدرسة النور', 'name_en' => 'Al Noor']);

        foreach (['مدرسه الاسراء', 'الاسراء مدرسة', 'الإِسْرَاء', 'al ISRAA'] as $typed) {
            $this->assertSame([$school->id], $this->found('/api/v1/admin/schools', $typed), $typed);
        }
        $this->assertSame([$school->id], $this->found('/api/v1/admin/schools', 'isr-77'));   // the code, as it is written
        $this->assertSame([], $this->found('/api/v1/admin/schools', 'مدرسه الزهراء'));
    }

    public function test_a_school_group_is_found_however_its_name_is_typed(): void
    {
        $group = SchoolGroup::create(['code' => 'G-NORTH', 'name_ar' => 'مجموعة مدارس الشمال الأولى', 'name_en' => 'North cluster', 'type' => 'cluster']);
        SchoolGroup::create(['code' => 'G-SOUTH', 'name_ar' => 'مجموعة مدارس الجنوب', 'name_en' => 'South cluster', 'type' => 'cluster']);

        $this->assertSame([$group->id], $this->found('/api/v1/admin/school-groups', 'مجموعه الشمال الاولي'));
        $this->assertSame([$group->id], $this->found('/api/v1/admin/school-groups', 'NORTH'));
        $this->assertSame([$group->id], $this->found('/api/v1/admin/school-groups', 'g-north'));
    }

    public function test_a_room_is_found_however_its_name_is_typed(): void
    {
        $room = TrainingRoom::create(['code' => 'R-ITQ', 'name_ar' => 'قاعة الإتقان', 'name_en' => 'Mastery Hall', 'capacity' => 20, 'status' => 'active']);
        TrainingRoom::create(['code' => 'R-TMZ', 'name_ar' => 'قاعة التميّز', 'name_en' => 'Excellence Hall', 'capacity' => 20, 'status' => 'active']);

        $this->assertSame([$room->id], $this->found('/api/v1/admin/rooms', 'قاعه الاتقان'));
        $this->assertSame([$room->id], $this->found('/api/v1/admin/rooms', 'MASTERY'));
        $this->assertSame([$room->id], $this->found('/api/v1/admin/rooms', 'r-itq'));
    }

    public function test_a_competency_is_found_however_its_name_is_typed(): void
    {
        $skill = Skill::create(['code' => 'LAB-MGT', 'name_ar' => 'إدارة المختبر العلميّ', 'name_en' => 'Science lab management', 'category' => 'pedagogy']);
        Skill::create(['code' => 'ASK-Q', 'name_ar' => 'طرح الأسئلة', 'name_en' => 'Questioning', 'category' => 'pedagogy']);

        $this->assertSame([$skill->id], $this->found('/api/v1/admin/competencies', 'اداره المختبر العلمي'));
        $this->assertSame([$skill->id], $this->found('/api/v1/admin/competencies', 'lab-mgt'));
    }

    public function test_a_partner_organisation_is_found_however_its_name_is_typed(): void
    {
        $partner = PartnerOrganization::create(['name_ar' => 'مؤسسة قطر للتربية', 'name_en' => 'Qatar Foundation', 'type' => 'foundation']);
        PartnerOrganization::create(['name_ar' => 'وزارة الصحة العامة', 'name_en' => 'Ministry of Public Health', 'type' => 'ministry']);

        $this->assertSame([$partner->id], $this->found('/api/v1/admin/partners', 'موسسه قطر'));
        $this->assertSame([$partner->id], $this->found('/api/v1/admin/partners', 'FOUNDATION qatar'));
        $this->assertSame([], $this->found('/api/v1/admin/partners', '%%'));   // no letter in it: nobody, not everybody
    }

    public function test_a_saber_trainer_is_found_however_the_name_is_typed_and_still_by_e_mail_and_phone(): void
    {
        $trainer = Trainer::create(['name_ar' => 'أحمد المُهندي', 'name_en' => 'Ahmad Al-Mohannadi', 'email' => 'ahmad.m@trainers.qa', 'phone' => '+97455512345', 'status' => 'active', 'source' => 'center']);
        Trainer::create(['name_ar' => 'سارة الكواري', 'name_en' => 'Sara', 'email' => 'sara.k@trainers.qa', 'phone' => '+97466600000', 'status' => 'active', 'source' => 'center']);

        foreach (['احمد المهندي', 'المهندى أحمد', 'AHMAD', 'ahmad.m@', '555123'] as $typed) {
            $this->assertSame([$trainer->id], $this->found('/api/v1/admin/saber/data/trainers', $typed), $typed);
        }
    }

    public function test_a_person_is_found_for_a_kit_team_and_a_kit_by_its_title(): void
    {
        $developer = $this->person('مُعدّة الحقائب سارة', 'Sara Kits', Role::KIT_DEVELOPER);
        $this->person('مراجع الجودة خالد', 'Khalid QA', Role::QA_REVIEWER);

        $this->assertSame([$developer->id], $this->found('/api/v1/admin/kits/people', 'معده الحقائب'));
        $this->assertSame([$developer->id], $this->found('/api/v1/admin/kits/people', $developer->email));

        $kit = TrainingKit::create(['owner_id' => $this->admin->id, 'code' => 'KIT-LEAD', 'title_ar' => 'حقيبة القيادة المدرسيّة', 'title_en' => 'School leadership kit', 'status' => TrainingKit::PUBLISHED, 'delivery' => 'online']);
        TrainingKit::create(['owner_id' => $this->admin->id, 'code' => 'KIT-EVAL', 'title_ar' => 'حقيبة التقويم', 'title_en' => 'Assessment kit', 'status' => TrainingKit::PUBLISHED, 'delivery' => 'online']);

        // The studio's list and the picker on the programme form read the title the same way.
        foreach (['/api/v1/admin/kits', '/api/v1/admin/programs/kit-options'] as $url) {
            $this->assertSame([$kit->id], $this->found($url, 'حقيبه القياده المدرسيه'), $url);
            $this->assertSame([$kit->id], $this->found($url, 'kit-lead'), $url);
        }
    }

    public function test_notifications_are_tracked_by_the_name_of_the_person_however_it_is_typed(): void
    {
        $mona = $this->person('مُنى عليّ الهاجري', 'Mona Ali');
        $other = $this->person('خالد السليطي', 'Khalid');
        $campaign = NotificationCampaign::create(['event' => 'manual', 'kind' => 'manual', 'title_ar' => 'تذكير', 'title_en' => 'Reminder', 'recipients' => 2, 'created_by' => $this->admin->id]);
        foreach ([$mona, $other] as $user) {
            AppNotification::create(['user_id' => $user->id, 'type' => 'manual', 'title_ar' => 'تذكير', 'title_en' => 'Reminder', 'campaign_id' => $campaign->id]);
        }

        foreach (['منى علي', 'الهاجرى', 'MONA', $mona->email] as $typed) {
            $this->assertSame([$mona->id], $this->found('/api/v1/admin/notifications/tracking', $typed, 'data.data', 'user_id'), $typed);
            $this->assertSame([$mona->id], $this->found("/api/v1/admin/notifications/campaigns/{$campaign->id}", $typed, 'recipients.data', 'user_id'), $typed);
        }
    }

    public function test_a_data_change_request_is_found_by_the_name_of_the_person_however_it_is_typed(): void
    {
        $mona = $this->person('مُنى عليّ الهاجري', 'Mona Ali');
        $other = $this->person('خالد السليطي', 'Khalid');
        $id = $this->asUser($mona)->postJson('/api/v1/me/account/requests', ['field' => 'phone', 'requested_value' => '+974 5555 1234'])->assertCreated()->json('data.id');
        $this->asUser($other)->postJson('/api/v1/me/account/requests', ['field' => 'phone', 'requested_value' => '+974 5555 9999'])->assertCreated();

        foreach (['منى علي', 'mona', $mona->email] as $typed) {
            $this->assertSame([$id], $this->found('/api/v1/admin/profile-requests', $typed, 'data.data'), $typed);
        }
    }

    public function test_a_person_is_found_for_a_test_push_notification_however_the_name_is_typed(): void
    {
        $mona = $this->person('مُنى عليّ الهاجري', 'Mona Ali');
        $this->person('خالد السليطي', 'Khalid');

        foreach (['منى علي', 'ali MONA', $mona->email] as $typed) {
            $this->assertSame([$mona->id], $this->found('/api/v1/admin/settings/push/recipients', $typed, 'data.people'), $typed);
        }
    }

    public function test_a_colleague_is_found_however_the_name_is_typed(): void
    {
        $me = $this->makeEmployee();
        $colleague = $this->makeEmployee([], $this->person('فاطمة الزهراء المرّي', 'Fatima Al-Marri'));
        $this->makeEmployee([], $this->person('خالد السليطي', 'Khalid'));
        $find = fn (string $typed) => array_column($this->asUser($me->user)->getJson('/api/v1/me/colleagues?q='.urlencode($typed))->assertOk()->json('data'), 'id');

        foreach (['فاطمه الزهراء المري', 'المري فاطمة', 'fatima'] as $typed) {
            $this->assertSame([$colleague->id], $find($typed), $typed);
        }
        $this->assertSame([], $find('%%'));
    }

    public function test_a_programme_is_found_by_its_title_however_it_is_typed(): void
    {
        $program = $this->makeProgram(['code' => 'P-LEAD-01', 'title_ar' => 'برنامج القيادة التربويّة للمدارس', 'title_en' => 'Educational leadership']);
        $this->makeProgram(['code' => 'P-EVAL-02', 'title_ar' => 'برنامج التقويم', 'title_en' => 'Assessment']);

        foreach (['القياده التربويه', 'للمدارس برنامج القيادة', 'LEADERSHIP', 'p-lead'] as $typed) {
            $this->assertSame([$program->id], $this->found('/api/v1/admin/programs', $typed), $typed);
        }
    }
}
