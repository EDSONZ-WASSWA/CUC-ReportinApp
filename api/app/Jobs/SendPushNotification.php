<?php

namespace App\Jobs;

use App\Models\DeviceToken;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * Push fan-out for one notification to one user. Expo push (native) and Web Push
 * (browsers) are both optional — a missing extension or key disables that leg
 * once and logs it; the in-app inbox row already exists either way.
 */
class SendPushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int $userId,
        public string $title,
        public string $body,
        public array $data = [],
    ) {}

    public function handle(): void
    {
        $tokens = DeviceToken::query()->where('user_id', $this->userId)->get();
        if ($tokens->isEmpty()) {
            return;
        }

        $expo = $tokens->whereIn('platform', ['ios', 'android'])->values();
        $web = $tokens->where('platform', 'web')->values();

        if ($expo->isNotEmpty()) {
            $this->sendExpo($expo);
        }
        if ($web->isNotEmpty()) {
            $this->sendWebPush($web);
        }
    }

    /** @param Collection<int, DeviceToken> $tokens */
    private function sendExpo($tokens): void
    {
        $messages = $tokens->map(fn (DeviceToken $t) => [
            'to' => $t->token,
            'title' => $this->title,
            'body' => $this->body,
            'data' => $this->data,
        ]);

        // Expo accepts batches; keep them small per the hosting constraints.
        foreach ($messages->chunk(100) as $chunk) {
            $response = Http::acceptJson()
                ->when(config('push.expo.access_token'), fn ($h) => $h->withToken(config('push.expo.access_token')))
                ->post(config('push.expo.endpoint'), $chunk->values()->all());
            if (! $response->successful()) {
                Log::warning('Expo push failed', ['status' => $response->status()]);

                continue;
            }
            foreach ((array) ($response->json('data') ?? []) as $i => $ticket) {
                if (($ticket['details']['error'] ?? null) === 'DeviceNotRegistered') {
                    $tokens->get($i)?->delete();
                }
            }
        }
    }

    /** @param Collection<int, DeviceToken> $tokens */
    private function sendWebPush($tokens): void
    {
        static $warned = false;
        if (! extension_loaded('gmp') || ! class_exists(WebPush::class)) {
            if (! $warned) {
                $warned = true;
                Log::info('Web Push disabled: gmp extension or minishlink/web-push missing.');
            }

            return;
        }
        $vapid = config('push.vapid');
        if (! ($vapid['public_key'] ?? null) || ! ($vapid['private_key'] ?? null)) {
            if (! $warned) {
                $warned = true;
                Log::info('Web Push disabled: VAPID keys not configured.');
            }

            return;
        }

        $push = new WebPush(['VAPID' => [
            'subject' => $vapid['subject'],
            'publicKey' => $vapid['public_key'],
            'privateKey' => $vapid['private_key'],
        ]]);
        $payload = json_encode(['title' => $this->title, 'body' => $this->body, 'data' => $this->data]);

        foreach ($tokens as $token) {
            $keys = $token->keys ?? [];
            $subscription = Subscription::create([
                'endpoint' => $token->token,
                'publicKey' => $keys['p256dh'] ?? null,
                'authToken' => $keys['auth'] ?? null,
            ]);
            $push->queueNotification($subscription, $payload);
        }
        foreach ($push->flush() as $report) {
            if (! $report->isSuccess() && in_array($report->getResponse()?->getStatusCode(), [404, 410], true)) {
                $tokens->firstWhere('token', $report->getEndpoint())?->delete();
            }
        }
    }
}
