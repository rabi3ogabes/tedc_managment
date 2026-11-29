<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\GroupTrainer;
use App\Models\JobTitle;
use App\Models\KitFile;
use App\Models\Program;
use App\Models\Registration;
use App\Models\Role;
use App\Models\School;
use App\Models\Trainer;
use App\Models\TrainingGroup;
use App\Models\TrainingKit;
use App\Models\User;
use App\Support\ArabicSearch;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * The programme's side panel: finding a person however their name is typed, saying why somebody cannot be added, and
 * adding, changing and removing one trainer or one kit at a time.
 */
class ProgramPanelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    /** @return array{0: User, 1: Program, 2: TrainingGroup, 3: TrainingGroup, 4: School, 5: array<string, Employee>} */
    private function world(): array
    {
        $admin = $this->makeUser(Role::CENTER_ADMIN);
        $teacher = JobTitle::where('code', 'TEACHER')->value('id');
        $id = $this->asUser($admin)->postJson('/api/v1/admin/programs', ['title_ar' => 'برنامج استراتيجيات التدريس النشط', 'total_hours' => 6, 'capacity' => 3, 'start_date' => today()->addDays(20)->toDateString(),
            'end_date' => today()->addDays(21)->toDateString(), 'target_groups' => [['job_title_id' => $teacher]], 'groups' => [['title_ar' => 'المجموعة الأولى'], ['title_ar' => 'المجموعة الثانية', 'capacity' => 1]]])->assertCreated()->json('data.id');
        $program = Program::findOrFail($id);
        [$g1, $g2] = $program->groups()->orderBy('sequence')->get()->all();
        $school = $this->makeSchool();
        $mk = fn (string $code, string $name, string $en) => tap($this->makeEmployee(['school_id' => $school->id], null, $code), fn ($e) => $e->user->update(['name_ar' => $name, 'name' => $en]));
        // Written the way the showcase accounts are: with the shadda and the hamza.
        $staff = ['first' => $mk('TEACHER', 'المتدرّب التجريبي الأول', 'Demo trainee 1'), 'second' => $mk('TEACHER', 'المتدرّبة التجريبية الثانية', 'Demo trainee 2'), 'head' => $mk('PRINCIPAL', 'مُنى عليّ الهاجري', 'Mona Ali')];

        return [$admin, $program, $g1, $g2, $school, $staff];
    }

    public function test_a_name_is_read_the_same_however_it_is_written(): void
    {
        $this->assertSame(ArabicSearch::fold('المتدرب التجريبي الاول'), ArabicSearch::fold('المتدرّب  التجريبي الأول'));
        $this->assertSame(ArabicSearch::fold('منى علي'), ArabicSearch::fold('مُنَى عليّ'));
        $this->assertSame(ArabicSearch::fold('مدرسه الاسراء'), ArabicSearch::fold('مدرسة الإسراء'));
        $this->assertSame('ahmad 2026', ArabicSearch::fold(' AHMAD  ٢٠٢٦ '));
        $this->assertSame(['التجريبي', 'الاول'], ArabicSearch::words('التجريبي %الأول_ التجريبي'));
        $this->assertSame([], ArabicSearch::words(' %_ '));
    }

    public function test_a_trainee_is_found_by_a_name_typed_without_its_marks_and_hamza(): void
    {
        [$admin, , $g1, , , $s] = $this->world();

        // What the administrator typed on the programme page: no shadda, a bare alef.
        foreach (['المتدرب التجريبي الاول', 'الاول المتدرب', 'المُتَدَرِّب الأوّل', 'demo TRAINEE 1'] as $typed) {
            $names = array_column($this->asUser($admin)->getJson("/api/v1/admin/groups/{$g1->id}/trainee-search?q=".urlencode($typed))->assertOk()->json('data'), 'id');
            $this->assertSame([$s['first']->id], $names, $typed);
        }
        $both = array_column($this->getJson("/api/v1/admin/groups/{$g1->id}/trainee-search?q=".urlencode('التجريبيه'))->assertOk()->json('data'), 'id');
        $this->assertSame([$s['second']->id], $both);

        // The same reading wherever a person is looked for: the staff register, a programme's registrations, the users.
        $this->assertSame([$s['first']->id], array_column($this->getJson('/api/v1/admin/employees?q='.urlencode('المتدرب التجريبي الاول'))->assertOk()->json('data'), 'id'));
        $this->postJson("/api/v1/admin/groups/{$g1->id}/trainees", ['employee_ids' => [$s['first']->id]])->assertCreated();
        $this->assertCount(1, $this->getJson("/api/v1/admin/registrations?program_id={$g1->program_id}&q=".urlencode('المتدرب الاول'))->assertOk()->json('data'));
        $this->assertSame([$s['head']->user_id], array_column($this->getJson('/api/v1/admin/users?q='.urlencode('منى علي'))->assertOk()->json('data'), 'id'));
        // A search with no letter in it finds nobody, not everybody.
        $this->assertSame([], $this->getJson("/api/v1/admin/groups/{$g1->id}/trainee-search?q=".urlencode('%%'))->assertOk()->json('data'));
    }

    public function test_the_search_says_why_somebody_cannot_be_added(): void
    {
        [$admin, $program, $g1, $g2, , $s] = $this->world();
        $this->asUser($admin)->postJson("/api/v1/admin/groups/{$g2->id}/trainees", ['employee_ids' => [$s['second']->id]])->assertCreated();   // takes the only seat of group 2
        $s['first']->update(['status' => 'inactive']);
        $find = fn (TrainingGroup $g, string $q) => collect($this->getJson("/api/v1/admin/groups/{$g->id}/trainee-search?q=".urlencode($q))->assertOk()->json('data'))->keyBy('id');

        $head = $find($g1, 'منى')->get($s['head']->id);
        $this->assertFalse($head['can_add']);
        $this->assertSame('not_in_target_audience', $head['reason']);
        $this->assertTrue($head['can_override']);                       // the centre may add her as a written exception
        $this->assertNotEmpty($head['failures']);

        $second = $find($g1, 'الثانيه')->get($s['second']->id);
        $this->assertSame('registered_elsewhere', $second['reason']);
        $this->assertStringContainsString('المجموعة الثانية', $second['message']);

        $first = $find($g1, $s['first']->employee_no)->get($s['first']->id);   // by number, and no longer active
        $this->assertSame('inactive', $first['reason']);
        $this->assertFalse($first['can_override']);

        // The exception itself goes through the nomination the centre always had, with its reason on record.
        $this->postJson("/api/v1/admin/programs/{$program->id}/nominations", ['employee_ids' => [$s['head']->id], 'override' => true, 'justification' => 'تشارك بصفتها مشرفة على التطبيق', 'group_id' => $g1->id])
            ->assertCreated()->assertJsonPath('data.0.ok', true);
        $this->assertSame('already_in_group', $find($g1, 'منى')->get($s['head']->id)['reason']);
    }

    public function test_the_panel_shows_the_programme_and_what_the_person_may_change(): void
    {
        [$admin, $program, $g1, , , $s] = $this->world();
        $this->asUser($admin)->postJson("/api/v1/admin/groups/{$g1->id}/trainees", ['employee_ids' => [$s['first']->id, $s['second']->id]])->assertCreated();
        Registration::where('employee_id', $s['second']->id)->update(['status' => Registration::STATUS_CANCELLED]);

        $panel = $this->getJson("/api/v1/admin/programs/{$program->id}/panel")->assertOk()->json('data');
        $this->assertSame($program->code, $panel['program']['code']);
        $this->assertSame(1, $panel['counts']['trainees']);              // a cancelled place is not a trainee
        $this->assertSame(1, $panel['program']['seats_taken']);
        $this->assertSame(['المجموعة الأولى', 'المجموعة الثانية'], array_column($panel['groups'], 'title'));
        $this->assertSame(2, $panel['groups'][0]['seats_available']);
        $this->assertTrue($panel['can']['add_trainees'] && $panel['can']['manage_trainees'] && $panel['can']['manage_trainers'] && $panel['can']['manage_kits'] && $panel['can']['override_audience']);

        // A supervisor reads the panel and is offered nothing to change; the server agrees.
        $supervisor = $this->makeUser(Role::SUPERVISOR);
        $seen = $this->asUser($supervisor)->getJson("/api/v1/admin/programs/{$program->id}/panel");
        if ($seen->status() === 200) {
            $this->assertFalse($seen->json('data.can.manage_trainers') || $seen->json('data.can.manage_kits'));
        }
        $trainer = Trainer::create(['name_ar' => 'مدرب', 'name_en' => 'Trainer', 'status' => 'active']);
        $this->postJson("/api/v1/admin/programs/{$program->id}/trainers", ['trainer_id' => $trainer->id])->assertForbidden();
        $this->asUser($this->makeUser(Role::EMPLOYEE))->getJson("/api/v1/admin/programs/{$program->id}/panel")->assertForbidden();
    }

    public function test_one_trainer_is_added_changed_and_removed(): void
    {
        [$admin, $program, $g1] = $this->world();
        $lead = Trainer::create(['user_id' => $this->makeUser(Role::TRAINER)->id, 'name_ar' => 'المدرّب التجريبي الأول', 'name_en' => 'Demo trainer 1', 'status' => 'active']);
        $guest = Trainer::create(['name_ar' => 'خبير زائر', 'name_en' => 'Guest expert', 'status' => 'active', 'is_external' => true]);
        $retired = Trainer::create(['name_ar' => 'مدرب سابق', 'name_en' => 'Former trainer', 'status' => 'inactive']);

        // He is found the way his name is typed.
        $this->assertSame([$lead->id], array_column($this->asUser($admin)->getJson('/api/v1/admin/trainers?status=active&q='.urlencode('المدرب التجريبي الاول'))->assertOk()->json('data'), 'id'));

        $panel = $this->postJson("/api/v1/admin/programs/{$program->id}/trainers", ['trainer_id' => $lead->id])->assertCreated()->json('data');
        $this->assertSame(1, $panel['counts']['trainers']);
        $this->assertSame(['lead', true, true], [$panel['trainers'][0]['role'], $panel['trainers'][0]['on_program'], $panel['trainers'][0]['has_account']]);
        $this->postJson("/api/v1/admin/programs/{$program->id}/trainers", ['trainer_id' => $retired->id])->assertStatus(422);
        $this->postJson("/api/v1/admin/programs/{$program->id}/trainers", ['trainer_id' => $guest->id, 'role' => 'assistant'])->assertCreated();
        // Adding the same trainer again changes nothing but the part asked for: never two rows.
        $this->postJson("/api/v1/admin/programs/{$program->id}/trainers", ['trainer_id' => $lead->id])->assertCreated();
        $this->assertSame(2, $program->trainers()->count());

        $panel = $this->patchJson("/api/v1/admin/programs/{$program->id}/trainers/{$guest->id}", ['role' => 'lead'])->assertOk()->json('data');
        $this->assertSame('lead', collect($panel['trainers'])->firstWhere('id', $guest->id)['role']);
        $this->assertFalse(collect($panel['trainers'])->firstWhere('id', $guest->id)['has_account']);

        // Somebody assigned to a group only is listed too, with where and how far the assignment got; he is not removed from here.
        $other = Trainer::create(['name_ar' => 'مدرب المجموعة', 'name_en' => 'Group trainer', 'status' => 'active']);
        GroupTrainer::create(['group_id' => $g1->id, 'trainer_id' => $other->id, 'role' => 'lead', 'hours' => 6, 'status' => GroupTrainer::PROPOSED, 'proposed_by' => $admin->id]);
        $row = collect($this->getJson("/api/v1/admin/programs/{$program->id}/panel")->json('data.trainers'))->firstWhere('id', $other->id);
        $this->assertFalse($row['on_program']);
        $this->assertSame([['group' => 'المجموعة الأولى', 'status' => 'proposed']], array_map(fn ($g) => ['group' => $g['group'], 'status' => $g['status']], $row['groups']));
        $this->deleteJson("/api/v1/admin/programs/{$program->id}/trainers/{$other->id}")->assertNotFound();

        $panel = $this->deleteJson("/api/v1/admin/programs/{$program->id}/trainers/{$lead->id}")->assertOk()->json('data');
        $this->assertNotContains($lead->id, array_column(array_filter($panel['trainers'], fn ($t) => $t['on_program']), 'id'));
        $this->assertSame(['program_trainer_added', 'program_trainer_added', 'program_trainer_added', 'program_trainer_updated', 'program_trainer_removed'],
            AuditLog::where('auditable_id', $program->id)->where('action', 'like', 'program_trainer%')->orderBy('created_at')->orderBy('id')->pluck('action')->all());
    }

    public function test_one_kit_is_added_brought_up_to_date_and_removed(): void
    {
        [$admin, $program] = $this->world();
        $kit = TrainingKit::create(['owner_id' => $admin->id, 'code' => 'KIT-ACT', 'title_ar' => 'حقيبة التدريس النشط', 'title_en' => 'Active teaching kit', 'status' => TrainingKit::APPROVED, 'version' => 2, 'delivery' => 'in_person']);
        KitFile::create(['kit_id' => $kit->id, 'name' => 'الاختبار القبلي', 'kind' => 'document', 'category' => 'assessment', 'source' => 'uploaded', 'mime' => 'application/pdf', 'size' => 10]);
        $draft = TrainingKit::create(['owner_id' => $admin->id, 'code' => 'KIT-DRAFT', 'title_ar' => 'حقيبة قيد الإعداد', 'title_en' => 'Kit in progress', 'status' => 'draft', 'delivery' => 'in_person']);
        $mode = $program->survey_mode;

        $this->asUser($admin)->postJson("/api/v1/admin/programs/{$program->id}/kits", ['kit_id' => $draft->id])->assertStatus(422)->assertJsonPath('code', 'kit_not_approved');
        $panel = $this->postJson("/api/v1/admin/programs/{$program->id}/kits", ['kit_id' => $kit->id])->assertCreated()->json('data');
        $this->assertSame([['KIT-ACT', 2, false, true]], array_map(fn ($k) => [$k['code'], $k['pinned_version'], $k['behind'], $k['has_pre']], $panel['kits']));
        // The kit carries a pre-test: its draft waits in the programme's tests; the programme's surveys were not touched.
        $this->assertSame(1, Assessment::where('program_id', $program->id)->where('kind', 'pre_test')->where('status', 'draft')->count());
        $this->assertSame($mode, $program->fresh()->survey_mode);
        // Twice is once.
        $this->postJson("/api/v1/admin/programs/{$program->id}/kits", ['kit_id' => $kit->id])->assertCreated();
        $this->assertSame(1, $program->kits()->count());
        $this->assertSame(1, Assessment::where('program_id', $program->id)->where('kind', 'pre_test')->count());

        // The kit moves on; the programme keeps the version it was given until it is told to follow.
        $kit->update(['version' => 3]);
        $this->assertTrue($this->getJson("/api/v1/admin/programs/{$program->id}/panel")->json('data.kits.0.behind'));
        $panel = $this->patchJson("/api/v1/admin/programs/{$program->id}/kits/{$kit->id}", ['version' => 'latest'])->assertOk()->json('data');
        $this->assertSame([3, false], [$panel['kits'][0]['pinned_version'], $panel['kits'][0]['behind']]);

        $panel = $this->deleteJson("/api/v1/admin/programs/{$program->id}/kits/{$kit->id}")->assertOk()->json('data');
        $this->assertSame(0, $panel['counts']['kits']);
        $this->assertSame(1, Assessment::where('program_id', $program->id)->where('kind', 'pre_test')->count());   // the drafted test stays
        $this->deleteJson("/api/v1/admin/programs/{$program->id}/kits/{$kit->id}")->assertNotFound();
    }
}
