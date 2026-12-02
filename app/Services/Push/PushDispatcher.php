<?php

namespace App\Services\Push;

use App\Models\DeviceToken;
use App\Models\NotificationDelivery;
use App\Models\PushLog;
use App\Models\UserNotificationPreference;
use App\Services\Notifications\DeliveryPolicy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends the push counterpart of in-app notifications to the recipients' registered devices, in each
 * device's language. Never throws: a push failure must not break the business action that notified.
 */
class PushDispatcher
{
    public function __construct(private readonly PushSettings $settings, private readonly FcmClient $fcm) {}

    /**
     * @param  Collection<int, string>|array<int, string>  $userIds
     * @param  array{ar: string, en: string}  $title
     * @param  array{ar: string, en: string}|null  $body
     */
    public function dispatch(Collection|array $userIds, string $type, array $title, ?array $body = null, array $data = [], bool $force = false, ?string $triggeredBy = null, array $notificationIds = []): ?PushLog
    {
        $userIds = collect($userIds)->filter()->unique()->values();
        // Not set up: the phone stays silent and nothing is written, as for e-mail and SMS without a provider.
        if (! $this->settings->isReady()) {
            return null;
        }
        if (! $force && ! $this->settings->allows($type)) {
            $this->track($notificationIds, $type, fn () => ['skipped', 'push_category_off', null]);

            return null;
        }
        if (! DeviceToken::query()->whereIn('user_id', $userIds)->exists()) {
            $this->track($notificationIds, $type, fn () => ['skipped', 'no_device', null]);

            return null;
        }

        // People who switched the sound off get the silent channel; everyone else hears the TEDC chime (NTF-09).
        $quiet = UserNotificationPreference::whereIn('user_id', $userIds)->where(['event_group' => DeliveryPolicy::SOUND, 'channel' => DeliveryPolicy::SOUND, 'enabled' => false])->pluck('user_id')->flip();
        $devices = DeviceToken::query()->whereIn('user_id', $userIds)->get(['id', 'token', 'locale', 'user_id']);
        $messages = $devices->map(fn (DeviceToken $d) => [
            'token' => $d->token,
            'title' => $d->locale === 'en' ? $title['en'] : $title['ar'],
            'body' => $body ? ($d->locale === 'en' ? $body['en'] : $body['ar']) : null,
            'sound' => ! $quiet->has($d->user_id),
        ])->all();

        try {
            $result = $this->fcm->send($messages, ['type' => $type, 'route' => $data['route'] ?? '/notifications'] + $data);
        } catch (Throwable $e) {
            Log::warning('Push notification failed: '.$e->getMessage());
            $result = ['delivered' => 0, 'failed' => count($messages), 'invalid_tokens' => [], 'error' => mb_substr($e->getMessage(), 0, 300)];
        }

        if ($result['invalid_tokens']) {
            DeviceToken::whereIn('token', $result['invalid_tokens'])->delete();
        }
        // Per person: no phone signed in, every phone refused, or sent to so many phones.
        $invalid = array_flip($result['invalid_tokens']);
        $byUser = $devices->groupBy('user_id');
        $this->track($notificationIds, $type, function (string $userId) use ($byUser, $invalid, $result) {
            $mine = $byUser->get($userId, collect());
            $good = $mine->reject(fn (DeviceToken $d) => isset($invalid[$d->token]))->count();

            return match (true) {
                $mine->isEmpty() => ['skipped', 'no_device', null],
                $result['error'] !== null && $result['delivered'] === 0 => ['failed', 'push_error', null],
                $good === 0 => ['failed', 'device_gone', null],
                default => ['sent', null, (string) $good],
            };
        });

        return PushLog::create([
            'type' => $type,
            'title' => $title['ar'],
            'recipients' => $userIds->count(),
            'devices' => count($messages),
            'delivered' => $result['delivered'],
            'failed' => $result['failed'],
            'pruned' => count($result['invalid_tokens']),
            'error' => $result['error'],
            'triggered_by' => $triggeredBy,
        ]);
    }

    /**
     * Writes what happened to each person's push beside the notification it belongs to, so the delivery log answers
     * «did it reach their phone?» as it does for e-mail and SMS.
     *
     * @param  array<string, string>  $notificationIds  user id => notification id (empty: nothing is written)
     * @param  callable(string): array{0: string, 1: ?string, 2: ?string}  $outcome  status, reason, number of phones
     */
    private function track(array $notificationIds, string $type, callable $outcome): void
    {
        if ($notificationIds === []) {
            return;
        }
        $now = now();
        $rows = [];
        foreach ($notificationIds as $userId => $notificationId) {
            [$status, $reason, $to] = $outcome((string) $userId);
            $rows[] = ['id' => (string) Str::uuid(), 'notification_id' => $notificationId, 'user_id' => $userId, 'channel' => 'push', 'type' => $type, 'status' => $status, 'reason' => $reason,
                'to' => $to, 'attempts' => 1, 'sent_at' => $status === 'sent' ? $now : null, 'campaign_id' => null, 'not_before' => null, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            NotificationDelivery::insert($chunk);
        }
    }
}
