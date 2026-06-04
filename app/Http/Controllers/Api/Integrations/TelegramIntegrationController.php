<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceIntegration;
use App\Models\IntegrationMessage;
use App\Services\Integrations\TelegramApiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TelegramIntegrationController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $integration = DeviceIntegration::where('device_id', $device->id)
            ->where('provider', 'telegram')
            ->first();

        return response()->json([
            'connected' => (bool) $integration,
            'bot' => $integration?->metadata,
        ]);
    }

    public function connect(Request $request, TelegramApiService $telegram): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'bot_token' => ['required', 'string'],
            'set_webhook' => ['nullable', 'boolean'],
            'webhook_url' => ['nullable', 'string'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);

        $info = $telegram->getMe($data['bot_token']);
        if (!$info->successful() || !$info->json('ok')) {
            return response()->json([
                'detail' => 'Invalid Telegram bot token.',
                'error' => $info->json(),
            ], 400);
        }

        $webhookSecret = Str::random(32);
        $webhookUrl = $data['webhook_url'] ?? $this->defaultWebhookUrl();
        $shouldSetWebhook = (bool) ($data['set_webhook'] ?? true);

        if ($shouldSetWebhook) {
            $hookResp = $telegram->setWebhook($data['bot_token'], $webhookUrl, $webhookSecret);
            if (!$hookResp->successful() || !$hookResp->json('ok')) {
                return response()->json([
                    'detail' => 'Failed to set Telegram webhook.',
                    'error' => $hookResp->json(),
                ], 400);
            }
        }

        DeviceIntegration::updateOrCreate(
            ['device_id' => $device->id, 'provider' => 'telegram'],
            [
                'access_token' => $data['bot_token'],
                'metadata' => [
                    'bot_id' => $info->json('result.id'),
                    'bot_username' => $info->json('result.username'),
                    'webhook_url' => $webhookUrl,
                    'webhook_secret' => $webhookSecret,
                ],
            ]
        );

        return response()->json([
            'status' => 'connected',
            'bot' => $info->json('result'),
        ]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        DeviceIntegration::where('device_id', $device->id)
            ->where('provider', 'telegram')
            ->delete();

        return response()->json(['status' => 'disconnected']);
    }

    public function sendMessage(Request $request, TelegramApiService $telegram)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'chat_id' => ['required'],
            'text' => ['required', 'string'],
            'parse_mode' => ['nullable', 'string'],
            'disable_web_page_preview' => ['nullable', 'boolean'],
            'reply_to_message_id' => ['nullable', 'integer'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $integration = DeviceIntegration::where('device_id', $device->id)
            ->where('provider', 'telegram')
            ->firstOrFail();

        $payload = [
            'chat_id' => $data['chat_id'],
            'text' => $data['text'],
        ];

        if (!empty($data['parse_mode'])) {
            $payload['parse_mode'] = $data['parse_mode'];
        }
        if (array_key_exists('disable_web_page_preview', $data)) {
            $payload['disable_web_page_preview'] = (bool) $data['disable_web_page_preview'];
        }
        if (!empty($data['reply_to_message_id'])) {
            $payload['reply_to_message_id'] = $data['reply_to_message_id'];
        }

        $resp = $telegram->sendMessage($integration->access_token, $payload);

        if ($resp->successful() && $resp->json('ok')) {
            IntegrationMessage::create([
                'device_id' => $device->id,
                'provider' => 'telegram',
                'direction' => 'outbound',
                'external_id' => (string) $resp->json('result.message_id'),
                'from' => (string) ($resp->json('result.from.id') ?? ''),
                'to' => (string) $data['chat_id'],
                'payload' => $payload,
            ]);
        }

        return response()->json($resp->json(), $resp->status());
    }

    public function messages(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'direction' => ['nullable', 'string', 'in:inbound,outbound'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $limit = (int) ($data['limit'] ?? 20);

        $query = IntegrationMessage::where('device_id', $device->id)
            ->where('provider', 'telegram')
            ->orderByDesc('id')
            ->limit($limit);

        if (!empty($data['direction'])) {
            $query->where('direction', $data['direction']);
        }

        $messages = $query->get()->map(function (IntegrationMessage $message) {
            $payload = is_array($message->payload) ? $message->payload : [];
            $chatId = $payload['chat']['id'] ?? $payload['chat_id'] ?? $message->to ?? $message->from;
            $text = $payload['text'] ?? $payload['caption'] ?? null;

            return [
                'id' => $message->id,
                'direction' => $message->direction,
                'chat_id' => $chatId,
                'from' => $message->from,
                'to' => $message->to,
                'text' => $text,
                'created_at' => $message->created_at,
                'payload' => $message->payload,
            ];
        });

        return response()->json(['messages' => $messages]);
    }

    private function resolveDevice(Request $request, int $deviceId): Device
    {
        return $request->user()->devices()->whereKey($deviceId)->firstOrFail();
    }

    private function defaultWebhookUrl(): string
    {
        $override = config('services.telegram.webhook_url');
        if ($override) {
            return $override;
        }

        $base = config('app.url') ?: env('APP_URL');
        return rtrim((string) $base, '/').'/api/webhooks/telegram';
    }
}
