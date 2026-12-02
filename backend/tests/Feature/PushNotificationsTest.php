<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\DeviceToken;
use App\Models\NotificationDelivery;
use App\Models\Role;
use App\Models\SiteSetting;
use App\Services\NotificationService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Firebase push notifications managed from Settings → Notifications. */
class PushNotificationsTest extends TestCase
{
    private const FCM = 'https://fcm.googleapis.com/v1/projects/tedc-demo/messages:send';

    private string $serviceAccount;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $pem = '';
        openssl_pkey_export($key, $pem);
        $this->serviceAccount = json_encode([
            'type' => 'service_account', 'project_id' => 'tedc-demo', 'private_key_id' => 'abcdef1234567890',
            'private_key' => $pem, 'client_email' => 'push@tedc-demo.iam.gserviceaccount.com', 'token_uri' => 'https://oauth2.googleapis.com/token',
        ]);
    }

    private function configure(array $overrides = []): void
    {
        $admin = $this->makeUser(Role::CENTER_ADMIN);
        $this->asUser($admin)->putJson('/api/v1/admin/settings/push', $overrides + [
            'enabled' => true,
            'service_account_json' => $this->serviceAccount,
            'client' => ['api_key' => 'AIzaSyTest_key-123', 'app_id' => '1:123456789:android:abc123', 'messaging_sender_id' => '123456789'],
        ])->assertOk();
    }

    private function fakeGoogle(array $fcmResponses = []): void
    {
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3599]),
            self::FCM => $fcmResponses ? Http::sequence($fcmResponses) : Http::response(['name' => 'projects/tedc-demo/messages/1']),
        ]);
    }

    public function test_settings_never_expose_the_private_key(): void
    {
        $this->configure();
        $admin = $this->makeUser(Role::CENTER_ADMIN);

        $response = $this->asUser($admin)->getJson('/api/v1/admin/settings/push')->assertOk()
            ->assertJsonPath('data.settings.ready', true)
            ->assertJsonPath('data.settings.service_account.client_email', 'push@tedc-demo.iam.gserviceaccount.com')
            ->assertJsonPath('data.settings.client.project_id', 'tedc-demo');

        $this->assertStringNotContainsString('PRIVATE KEY', $response->getContent());
        $audit = AuditLog::where('auditable_type', (new SiteSetting)->getMorphClass())->latest()->first();
        $this->assertSame('[redacted]', $audit->new_values['value']['service_account'] ?? null);
    }

    public function test_each_persons_push_is_written_beside_the_notification_sent_or_why_not(): void
    {
        $this->configure();
        $this->fakeGoogle();
        $withPhone = $this->makeUser(Role::EMPLOYEE);
        $noPhone = $this->makeUser(Role::EMPLOYEE);
        DeviceToken::create(['user_id' => $withPhone->id, 'token' => 'token-of-a-phone', 'platform' => 'android', 'locale' => 'ar']);
        $send = fn ($user, string $type) => app(NotificationService::class)->send($user, $type, ['ar' => 'عنوان', 'en' => 'Title'], ['ar' => 'نص', 'en' => 'Body'], ['program_id' => (string) Str::uuid()]);

        // Being given a programme, as a trainee or as a trainer, rings the phone now: these kinds were not pushed before.
        foreach (['program.assigned', 'trainer.assigned'] as $type) {
            $sent = $send($withPhone, $type);
            $row = NotificationDelivery::where('notification_id', $sent->id)->where('channel', 'push')->sole();
            $this->assertSame(['sent', null, '1', $withPhone->id], [$row->status, $row->reason, $row->to, $row->user_id], $type);
        }
        Http::assertSent(fn ($request) => $request->url() === self::FCM && $request['message']['data']['type'] === 'trainer.assigned');

        // Somebody who never signed in from the app: nothing is pushed, and the log says why.
        $missed = $send($noPhone, 'program.assigned');
        $row = NotificationDelivery::where('notification_id', $missed->id)->where('channel', 'push')->sole();
        $this->assertSame(['skipped', 'no_device'], [$row->status, $row->reason]);

        // A kind the administrator switched off for phones.
        $this->asUser($this->makeUser(Role::CENTER_ADMIN))->putJson('/api/v1/admin/settings/push', ['categories' => ['program' => false]])->assertOk();
        $off = $send($withPhone, 'program.assigned');
        $row = NotificationDelivery::where('notification_id', $off->id)->where('channel', 'push')->sole();
        $this->assertSame(['skipped', 'push_category_off'], [$row->status, $row->reason]);
    }

    public function test_a_push_sent_to_a_group_is_written_for_each_person_too(): void
    {
        $this->configure();
        $this->fakeGoogle();
        $withPhone = $this->makeUser(Role::EMPLOYEE);
        $noPhone = $this->makeUser(Role::EMPLOYEE);
        DeviceToken::create(['user_id' => $withPhone->id, 'token' => 'token-of-a-phone', 'platform' => 'android', 'locale' => 'ar']);

        app(NotificationService::class)->broadcast([$withPhone->id, $noPhone->id], 'program.assigned', ['ar' => 'عنوان', 'en' => 'Title'], ['ar' => 'نص', 'en' => 'Body'], ['program_id' => (string) Str::uuid()]);

        $rows = NotificationDelivery::where('channel', 'push')->get()->keyBy('user_id');
        $this->assertCount(2, $rows);
        $this->assertSame(['sent', null, '1'], [$rows[$withPhone->id]->status, $rows[$withPhone->id]->reason, $rows[$withPhone->id]->to]);
        $this->assertSame(['skipped', 'no_device'], [$rows[$noPhone->id]->status, $rows[$noPhone->id]->reason]);
        // Each row points at that person's own notification.
        foreach ([$withPhone, $noPhone] as $person) {
            $this->assertSame(AppNotification::where('user_id', $person->id)->value('id'), $rows[$person->id]->notification_id);
        }
    }

    public function test_invalid_service_account_is_rejected(): void
    {
        $admin = $this->makeUser(Role::CENTER_ADMIN);

        $this->asUser($admin)->putJson('/api/v1/admin/settings/push', ['service_account_json' => '{"type":"authorized_user"}'])
            ->assertStatus(422)->assertJsonValidationErrors('service_account_json');
    }

    public function test_only_settings_managers_can_change_push_settings(): void
    {
        $this->asUser($this->makeUser(Role::EMPLOYEE))->getJson('/api/v1/admin/settings/push')->assertForbidden();
    }

    public function test_mobile_config_publishes_client_options_only_when_ready(): void
    {
        $this->getJson('/api/v1/public/mobile-config')->assertOk()->assertJsonPath('data.push.enabled', false)->assertJsonPath('data.push.options', null);

        $this->configure();

        $this->getJson('/api/v1/public/mobile-config')->assertOk()
            ->assertJsonPath('data.push.enabled', true)
            ->assertJsonPath('data.push.options.app_id', '1:123456789:android:abc123')
            ->assertJsonPath('data.brand.primary', '#8A1538');
    }

    public function test_notifications_are_pushed_in_each_device_language_and_dead_tokens_pruned(): void
    {
        $this->configure();
        $this->fakeGoogle([
            Http::response(['name' => 'ok']),
            Http::response(['error' => ['code' => 404, 'message' => 'Requested entity was not found.', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404),
        ]);

        $user = $this->makeUser(Role::EMPLOYEE);
        $this->asUser($user)->postJson('/api/v1/me/devices', ['token' => str_repeat('a', 40), 'platform' => 'android', 'locale' => 'en'])->assertCreated();
        $this->asUser($user)->postJson('/api/v1/me/devices', ['token' => str_repeat('b', 40), 'platform' => 'android', 'locale' => 'ar'])->assertCreated();

        app(NotificationService::class)->send($user, 'certificate.issued', ['ar' => 'تم إصدار شهادتك', 'en' => 'Your certificate is ready'], ['ar' => 'مبروك', 'en' => 'Congratulations']);

        Http::assertSent(fn (Request $r) => $r->url() === self::FCM && $r['message']['token'] === str_repeat('a', 40)
            && $r['message']['notification']['title'] === 'Your certificate is ready' && $r->hasHeader('Authorization', 'Bearer ya29.test'));
        Http::assertSent(fn (Request $r) => $r->url() === self::FCM && $r['message']['notification']['title'] === 'تم إصدار شهادتك'
            && $r['message']['data']['type'] === 'certificate.issued' && $r['message']['android']['notification']['channel_id'] === 'tedc_alerts');   // the TEDC chime by default (NTF-09)

        $this->assertDatabaseHas('push_logs', ['type' => 'certificate.issued', 'devices' => 2, 'delivered' => 1, 'failed' => 1, 'pruned' => 1]);
        $this->assertSame(1, DeviceToken::count());
    }

    public function test_disabled_categories_are_not_pushed(): void
    {
        $this->configure(['categories' => ['announcement' => false]]);
        $this->fakeGoogle();
        $user = $this->makeUser(Role::EMPLOYEE);
        DeviceToken::create(['user_id' => $user->id, 'token' => str_repeat('c', 40), 'platform' => 'android']);

        app(NotificationService::class)->broadcast([$user->id], 'announcement', ['ar' => 'إعلان', 'en' => 'News']);

        Http::assertNotSent(fn (Request $r) => $r->url() === self::FCM);
        $this->assertDatabaseHas('notifications', ['user_id' => $user->id, 'type' => 'announcement']);
    }

    public function test_admin_can_verify_and_send_a_test_to_own_devices(): void
    {
        $this->configure();
        $this->fakeGoogle();
        $admin = $this->makeUser(Role::CENTER_ADMIN);

        $this->asUser($admin)->postJson('/api/v1/admin/settings/push/verify')->assertOk()->assertJsonPath('data.project_id', 'tedc-demo');
        $this->asUser($admin)->postJson('/api/v1/admin/settings/push/test')->assertStatus(422)->assertJsonValidationErrors('audience');

        DeviceToken::create(['user_id' => $admin->id, 'token' => str_repeat('d', 40), 'platform' => 'android']);
        $this->asUser($admin)->postJson('/api/v1/admin/settings/push/test')->assertOk()->assertJsonPath('data.delivered', 1);
    }

    public function test_admin_can_send_a_test_to_one_person_or_a_group(): void
    {
        $this->configure();
        $this->fakeGoogle();
        $admin = $this->makeUser(Role::CENTER_ADMIN);
        $employee = $this->makeEmployee();
        $other = $this->makeEmployee();
        DeviceToken::create(['user_id' => $employee->user->id, 'token' => str_repeat('f', 40), 'platform' => 'android']);

        $this->asUser($admin)->postJson('/api/v1/admin/settings/push/test', ['audience' => 'user', 'user_id' => $employee->user->id])
            ->assertOk()->assertJsonPath('data.delivered', 1)->assertJsonPath('data.with_devices', 1);
        // A person who never signed in on the app: a clear message instead of a silent no-op.
        $this->asUser($admin)->postJson('/api/v1/admin/settings/push/test', ['audience' => 'user', 'user_id' => $other->user->id])->assertStatus(422)->assertJsonValidationErrors('audience');

        $this->asUser($admin)->postJson('/api/v1/admin/settings/push/test', ['audience' => 'group', 'group_type' => 'role', 'group_id' => Role::EMPLOYEE])
            ->assertOk()->assertJsonPath('data.targeted', 2)->assertJsonPath('data.with_devices', 1);
        $this->asUser($admin)->postJson('/api/v1/admin/settings/push/test', ['audience' => 'group'])->assertStatus(422)->assertJsonValidationErrors(['group_type', 'group_id']);

        $found = $this->asUser($admin)->getJson('/api/v1/admin/settings/push/recipients?q='.urlencode(substr($employee->user->name, 0, 4)))->assertOk()->json('data');
        $this->assertContains($employee->user->id, array_column($found['people'], 'id'));
        $this->assertContains(Role::EMPLOYEE, array_column($found['groups']['role'], 'id'));
    }

    public function test_device_token_moves_to_the_account_that_signs_in(): void
    {
        $first = $this->makeUser(Role::EMPLOYEE);
        $second = $this->makeUser(Role::EMPLOYEE);
        $token = str_repeat('e', 40);

        $this->asUser($first)->postJson('/api/v1/me/devices', ['token' => $token, 'platform' => 'android'])->assertCreated();
        $this->asUser($second)->postJson('/api/v1/me/devices', ['token' => $token, 'platform' => 'android'])->assertCreated();
        $this->assertSame($second->id, DeviceToken::where('token', $token)->value('user_id'));

        $this->asUser($second)->deleteJson('/api/v1/me/devices', ['token' => $token])->assertNoContent();
        $this->assertSame(0, DeviceToken::count());
    }
}
