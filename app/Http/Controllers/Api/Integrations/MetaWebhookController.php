<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\DeviceIntegration;
use App\Models\IntegrationMessage;
use App\Services\Integrations\InboundMessageResponder;
use Illuminate\Http\Request;

class MetaWebhookController extends Controller
{
    public function verify(Request $request)
    {
        $mode = $request->query('hub_mode') ?? $request->query('hub.mode');
        $token = $request->query('hub_verify_token') ?? $request->query('hub.verify_token');
        $challenge = $request->query('hub_challenge') ?? $request->query('hub.challenge');
        $configuredToken = (string) config('services.meta.verify_token');

        if ($mode === 'subscribe' && $configuredToken === '') {
            return response($challenge, 200);
        }

        if ($mode === 'subscribe' && $token && hash_equals($configuredToken, (string) $token)) {
            return response($challenge, 200);
        }

        return response('Forbidden', 403);
    }

    public function handle(Request $request, InboundMessageResponder $responder)
    {
        if (!$this->verifySignature($request)) {
            logger()->warning('Meta webhook rejected due invalid signature', [
                'ip' => $request->ip(),
                'ua' => (string) $request->userAgent(),
            ]);
            return response('Invalid signature', 403);
        }

        $payload = $request->json()->all();
        $object = $payload['object'] ?? null;
        logger()->info('Meta webhook received', [
            'object' => $object,
            'ip' => $request->ip(),
            'ua' => (string) $request->userAgent(),
        ]);

        if ($object === 'page') {
            $this->handleMessenger($payload, $responder);
        } elseif ($object === 'whatsapp_business_account') {
            $this->handleWhatsApp($payload, $responder);
        }

        return response()->json(['status' => 'ok']);
    }

    private function verifySignature(Request $request): bool
    {
        $signature = $request->header('X-Hub-Signature-256');
        $secret = config('services.meta.app_secret');

        if (!$signature || !$secret) {
            return true;
        }

        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);

        return hash_equals($expected, $signature);
    }

    private function handleMessenger(array $payload, InboundMessageResponder $responder): void
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            $pageId = $entry['id'] ?? null;
            if (!$pageId) {
                logger()->warning('Meta Messenger webhook skipped: missing page id in entry.');
                continue;
            }

            $integration = DeviceIntegration::whereIn('provider', ['meta_messenger', 'meta'])
                ->where('metadata->page_id', $pageId)
                ->orderByRaw("FIELD(provider,'meta_messenger','meta')")
                ->first();

            if (!$integration) {
                logger()->warning('Meta Messenger webhook skipped: no integration found for page id.', [
                    'page_id' => (string) $pageId,
                ]);
                continue;
            }

            foreach ($entry['messaging'] ?? [] as $event) {
                $message = $event['message'] ?? null;
                if (!$message) {
                    continue;
                }
                logger()->info('Meta Messenger inbound message payload', [
                    'page_id' => (string) $pageId,
                    'integration_id' => $integration->id,
                    'provider' => (string) $integration->provider,
                    'sender' => $event['sender']['id'] ?? null,
                    'recipient' => $event['recipient']['id'] ?? null,
                    'message_id' => $message['mid'] ?? null,
                    'has_text' => isset($message['text']),
                ]);

                $record = IntegrationMessage::create([
                    'device_id' => $integration->device_id,
                    'provider' => 'meta_messenger',
                    'direction' => 'inbound',
                    'external_id' => $message['mid'] ?? null,
                    'from' => $event['sender']['id'] ?? null,
                    'to' => $event['recipient']['id'] ?? null,
                    'payload' => $event,
                ]);

                $responder->handleMetaMessenger($integration, $event, $record);
            }
        }
    }

    private function handleWhatsApp(array $payload, InboundMessageResponder $responder): void
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                logger()->info('Meta WhatsApp change received', [
                    'field' => $change['field'] ?? null,
                    'message_count' => is_array($value['messages'] ?? null) ? count($value['messages']) : 0,
                    'status_count' => is_array($value['statuses'] ?? null) ? count($value['statuses']) : 0,
                    'has_contacts' => !empty($value['contacts']),
                    'has_metadata' => !empty($value['metadata']),
                ]);
                $phoneId = $value['metadata']['phone_number_id'] ?? null;
                if (!$phoneId) {
                    logger()->warning('Meta WhatsApp webhook skipped: missing phone_number_id', [
                        'field' => $change['field'] ?? null,
                    ]);
                    continue;
                }

                $candidates = DeviceIntegration::where('provider', 'meta_whatsapp')
                    ->where('metadata->phone_number_id', $phoneId)
                    ->orderByDesc('updated_at')
                    ->get();

                $integration = $candidates->first(function (DeviceIntegration $row) {
                    $metadata = is_array($row->metadata) ? $row->metadata : [];
                    return (bool) ($metadata['receive_messages'] ?? true);
                }) ?? $candidates->first();

                if (!$integration) {
                    logger()->warning('Meta WhatsApp webhook skipped: no integration found for phone id', [
                        'phone_number_id' => $phoneId,
                    ]);
                    continue;
                }

                $receiveMessages = $integration->metadata['receive_messages'] ?? true;
                logger()->info('Meta WhatsApp integration resolved', [
                    'integration_id' => $integration->id,
                    'device_id' => $integration->device_id,
                    'phone_number_id' => $phoneId,
                    'receive_messages' => (bool) $receiveMessages,
                ]);
                if ($receiveMessages) {
                    foreach ($value['messages'] ?? [] as $message) {
                        logger()->info('Meta WhatsApp inbound message payload', [
                            'message_id' => $message['id'] ?? null,
                            'from' => $message['from'] ?? null,
                            'type' => $message['type'] ?? null,
                            'has_text' => isset($message['text']['body']),
                            'has_audio' => isset($message['audio']),
                            'has_image' => isset($message['image']),
                            'has_document' => isset($message['document']),
                        ]);
                        $record = IntegrationMessage::create([
                            'device_id' => $integration->device_id,
                            'provider' => 'meta_whatsapp',
                            'direction' => 'inbound',
                            'external_id' => $message['id'] ?? null,
                            'from' => $message['from'] ?? null,
                            'to' => $phoneId,
                            'payload' => $message,
                        ]);
                        $responder->handleMetaWhatsApp($integration, $message, $record);
                    }
                }

                foreach ($value['statuses'] ?? [] as $status) {
                    IntegrationMessage::create([
                        'device_id' => $integration->device_id,
                        'provider' => 'meta_whatsapp',
                        'direction' => 'status',
                        'external_id' => $status['id'] ?? null,
                        'from' => $status['recipient_id'] ?? null,
                        'to' => $phoneId,
                        'payload' => $status,
                    ]);
                }
            }
        }
    }
}
