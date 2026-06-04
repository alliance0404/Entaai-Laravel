<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\DeviceIntegration;
use App\Models\IntegrationMessage;
use App\Services\Integrations\InboundMessageResponder;
use Illuminate\Http\Request;

class TelegramWebhookController extends Controller
{
    public function handle(Request $request, InboundMessageResponder $responder)
    {
        $secret = $request->header('X-Telegram-Bot-Api-Secret-Token');
        if (!$secret) {
            return response('Missing secret token', 403);
        }

        $integration = DeviceIntegration::where('provider', 'telegram')
            ->where('metadata->webhook_secret', $secret)
            ->first();

        if (!$integration) {
            return response('Invalid secret token', 403);
        }

        $payload = $request->json()->all();
        $message = $payload['message']
            ?? $payload['edited_message']
            ?? $payload['channel_post']
            ?? $payload['edited_channel_post']
            ?? null;

        if ($message) {
            $chatId = (string) ($message['chat']['id'] ?? '');
            if ($chatId !== '') {
                $message['contact_id'] = $chatId;
            }
            $record = IntegrationMessage::create([
                'device_id' => $integration->device_id,
                'provider' => 'telegram',
                'direction' => 'inbound',
                'external_id' => (string) ($message['message_id'] ?? ''),
                'from' => (string) ($message['from']['id'] ?? ''),
                'to' => $chatId,
                'payload' => $message,
            ]);

            $responder->handleTelegram($integration, $message, $record);
        }

        return response()->json(['ok' => true]);
    }
}
