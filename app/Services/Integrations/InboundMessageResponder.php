<?php

namespace App\Services\Integrations;

use App\Models\Agent;
use App\Models\Device;
use App\Models\DeviceIntegration;
use App\Models\IntegrationMessage;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class InboundMessageResponder
{
    private const MAX_HISTORY = 8;
    private const MAX_ATTACHMENT_BYTES = 10485760;
    private const SWITCH_HINT = 'To change assistant, reply /agent.';

    public function __construct(
        private TelegramApiService $telegram,
        private GeminiImageService $gemini,
        private MetaApiService $metaApi
    ) {
    }

    public function handleTelegram(DeviceIntegration $integration, array $message, ?IntegrationMessage $stored = null): void
    {
        if (($message['from']['is_bot'] ?? false) === true) {
            return;
        }
        $attachments = $this->extractTelegramAttachments($integration->access_token, $message);
        $storedAttachments = $this->storeInboundAttachments($attachments, $integration->device_id);
        $this->stampStoredMessageAttachments($stored, $storedAttachments);
        $attachmentNote = $this->formatAttachmentNote($storedAttachments);

        $text = $this->extractTelegramText($message);
        if (!$text && !$storedAttachments) {
            return;
        }
        if (!$text) {
            $text = 'User sent an attachment.';
        }

        $chatId = $message['chat']['id'] ?? $message['chat_id'] ?? null;
        if (!$chatId) {
            return;
        }

        $agent = $this->resolveAgentForContact(
            $integration,
            'telegram',
            (string) $chatId,
            $text,
            $stored,
            function (string $prompt) use ($integration, $chatId) {
                $this->sendTelegramControlMessage($integration, (string) $chatId, $prompt);
            }
        );
        if (!$agent) {
            return;
        }

        $this->stampStoredMessageAgent($stored, $agent->id);

        $history = $this->buildHistory(
            $integration->device_id,
            'telegram',
            (string) $chatId,
            $stored?->id,
            $agent->id
        );
        if ($attachmentNote) {
            $history = array_merge(
                [['role' => 'system', 'content' => $attachmentNote]],
                $history
            );
        }
        $reply = $this->runAgent($agent, $integration->device_id, $text, $history, $storedAttachments);
        if (!$reply) {
            return;
        }
        if ($this->looksLikeProgressReply($reply)) {
            $rewrite = $this->rewriteMarketingCopy($agent, $integration->device_id, $text);
            if ($rewrite) {
                $reply = $rewrite;
            }
        }

        $sendText = $this->appendAgentCommand($reply);
        $response = $this->telegram->sendMessage($integration->access_token, [
            'chat_id' => $chatId,
            'text' => $sendText,
        ]);

        if ($response->successful() && $response->json('ok')) {
            IntegrationMessage::create([
                'device_id' => $integration->device_id,
                'provider' => 'telegram',
                'direction' => 'outbound',
                'external_id' => (string) ($response->json('result.message_id') ?? ''),
                'from' => (string) ($response->json('result.from.id') ?? ''),
                'to' => (string) $chatId,
                'payload' => [
                    'contact_id' => (string) $chatId,
                    'chat_id' => $chatId,
                    'text' => $reply,
                    'agent_id' => $agent->id,
                    'auto_hint' => true,
                ],
            ]);
        }
    }

    public function handleMetaWhatsApp(DeviceIntegration $integration, array $item, ?IntegrationMessage $stored = null): void
    {
        $attachments = $this->extractWhatsAppAttachments($item);
        $text = $this->extractWhatsAppText($item);
        if (!$text && !$attachments) {
            Log::info('Meta WhatsApp responder skipped: no text and no attachments', [
                'device_id' => $integration->device_id,
                'integration_id' => $integration->id,
                'message_id' => $item['id'] ?? null,
                'type' => $item['type'] ?? null,
            ]);
            return;
        }

        $metadata = is_array($integration->metadata) ? $integration->metadata : [];
        $phoneId = (string) ($metadata['phone_number_id'] ?? '');
        $recipient = trim((string) ($item['from'] ?? ''));
        if ($recipient === '' || $phoneId === '' || !$integration->access_token) {
            Log::warning('Meta WhatsApp responder skipped: missing required integration/message fields', [
                'device_id' => $integration->device_id,
                'integration_id' => $integration->id,
                'recipient' => $recipient,
                'phone_number_id' => $phoneId,
                'has_access_token' => (bool) $integration->access_token,
                'message_id' => $item['id'] ?? null,
            ]);
            return;
        }

        $storedAttachments = $this->storeInboundAttachments($attachments, $integration->device_id);
        $this->stampStoredMessageAttachments($stored, $storedAttachments);
        $attachmentNote = $this->formatAttachmentNote($storedAttachments);
        if (!$text) {
            $text = 'User sent an attachment.';
        }

        $agent = $this->resolveAgentForContact(
            $integration,
            'meta-whatsapp',
            $recipient,
            $text,
            $stored,
            function (string $prompt) use ($integration, $recipient): void {
                $this->sendMetaWhatsAppControlMessage($integration, $recipient, $prompt);
            }
        );
        if (!$agent) {
            $agent = $this->resolveAgentForContact(
                $integration,
                'meta_whatsapp',
                $recipient,
                $text,
                $stored,
                function (string $prompt) use ($integration, $recipient): void {
                    $this->sendMetaWhatsAppControlMessage($integration, $recipient, $prompt);
                }
            );
        }
        if (!$agent) {
            Log::warning('Meta WhatsApp responder skipped: no eligible agent resolved for contact', [
                'device_id' => $integration->device_id,
                'integration_id' => $integration->id,
                'recipient' => $recipient,
                'message_id' => $item['id'] ?? null,
            ]);
            return;
        }

        $this->stampStoredMessageAgent($stored, $agent->id);

        $history = $this->buildHistory(
            $integration->device_id,
            'meta_whatsapp',
            $recipient,
            $stored?->id,
            $agent->id
        );
        if ($attachmentNote) {
            $history = array_merge(
                [['role' => 'system', 'content' => $attachmentNote]],
                $history
            );
        }

        $reply = $this->runAgent($agent, $integration->device_id, $text, $history, $storedAttachments);
        if (!$reply) {
            Log::warning('Meta WhatsApp responder skipped: empty agent reply', [
                'device_id' => $integration->device_id,
                'integration_id' => $integration->id,
                'agent_id' => $agent->id,
                'recipient' => $recipient,
                'message_id' => $item['id'] ?? null,
            ]);
            return;
        }

        $imageUrls = $this->extractImageUrls($reply);
        $textBody = $this->stripImageLines($reply, $imageUrls);
        $textBody = $this->cleanMarketingText($textBody);
        if ($textBody === '' || $this->looksLikeProgressReply($textBody)) {
            $textBody = $this->fallbackMarketingCopy($text);
        }

        if ($textBody !== '') {
            $sendText = $this->appendAgentCommand($textBody);
            $payload = [
                'messaging_product' => 'whatsapp',
                'to' => $recipient,
                'type' => 'text',
                'text' => [
                    'body' => $sendText,
                    'preview_url' => false,
                ],
            ];
            $response = $this->metaApi->postJson($integration->access_token, "{$phoneId}/messages", $payload);
            if (!$response->successful()) {
                Log::warning('Meta WhatsApp auto-reply failed.', [
                    'device_id' => $integration->device_id,
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'recipient' => $recipient,
                ]);
            } else {
                Log::info('Meta WhatsApp auto-reply sent', [
                    'device_id' => $integration->device_id,
                    'integration_id' => $integration->id,
                    'agent_id' => $agent->id,
                    'recipient' => $recipient,
                    'message_id' => $item['id'] ?? null,
                    'chars' => mb_strlen($textBody),
                ]);
                $externalId = $response->json('messages.0.id');
                IntegrationMessage::create([
                    'device_id' => $integration->device_id,
                    'provider' => 'meta_whatsapp',
                    'direction' => 'outbound',
                    'external_id' => $externalId ? (string) $externalId : null,
                    'from' => $phoneId,
                    'to' => $recipient,
                    'payload' => [
                        'contact_id' => $recipient,
                        'text' => $textBody,
                        'agent_id' => $agent->id,
                        'auto_hint' => true,
                    ],
                ]);
            }
        }

        foreach (array_slice($imageUrls, 0, 2) as $url) {
            $payload = [
                'messaging_product' => 'whatsapp',
                'to' => $recipient,
                'type' => 'image',
                'image' => ['link' => $url],
            ];
            $response = $this->metaApi->postJson($integration->access_token, "{$phoneId}/messages", $payload);
            if (!$response->successful()) {
                Log::warning('Meta WhatsApp image auto-reply failed.', [
                    'device_id' => $integration->device_id,
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'recipient' => $recipient,
                    'image_url' => $url,
                ]);
                continue;
            }
            $externalId = $response->json('messages.0.id');
            IntegrationMessage::create([
                'device_id' => $integration->device_id,
                'provider' => 'meta_whatsapp',
                'direction' => 'outbound',
                'external_id' => $externalId ? (string) $externalId : null,
                'from' => $phoneId,
                'to' => $recipient,
                'payload' => [
                    'contact_id' => $recipient,
                    'media_url' => $url,
                    'agent_id' => $agent->id,
                    'auto_hint' => true,
                ],
            ]);
        }
    }

    public function handleMetaMessenger(DeviceIntegration $integration, array $event, ?IntegrationMessage $stored = null): void
    {
        $message = $event['message'] ?? null;
        if (!is_array($message)) {
            return;
        }

        $text = trim((string) ($message['text'] ?? ''));
        if ($text === '') {
            return;
        }

        $metadata = is_array($integration->metadata) ? $integration->metadata : [];
        $pageId = trim((string) ($metadata['page_id'] ?? ($event['recipient']['id'] ?? '')));
        $recipient = trim((string) ($event['sender']['id'] ?? ''));
        if ($recipient === '' || $pageId === '' || !$integration->access_token) {
            Log::warning('Meta Messenger responder skipped: missing required fields', [
                'device_id' => $integration->device_id,
                'integration_id' => $integration->id,
                'recipient' => $recipient,
                'page_id' => $pageId,
                'has_access_token' => (bool) $integration->access_token,
            ]);
            return;
        }

        [$metadata, $conversations, $conversation] = $this->getConversationState($integration, $recipient);

        $agent = null;
        if ($this->isSwitchCommand($text) || !empty($conversation['awaiting_agent'])) {
            $agent = $this->resolveAgentForContact(
                $integration,
                'meta',
                $recipient,
                $text,
                $stored,
                function (string $prompt) use ($integration, $recipient): void {
                    $this->sendMetaMessengerControlMessage($integration, $recipient, $prompt);
                }
            );
            if (!$agent) {
                $agent = $this->resolveAgentForContact(
                    $integration,
                    'meta-messenger',
                    $recipient,
                    $text,
                    $stored,
                    function (string $prompt) use ($integration, $recipient): void {
                        $this->sendMetaMessengerControlMessage($integration, $recipient, $prompt);
                    }
                );
            }
            if (!$agent) {
                $agent = $this->resolveAgentForContact(
                    $integration,
                    'meta_messenger',
                    $recipient,
                    $text,
                    $stored,
                    function (string $prompt) use ($integration, $recipient): void {
                        $this->sendMetaMessengerControlMessage($integration, $recipient, $prompt);
                    }
                );
            }
            if (!$agent) {
                return;
            }
        }
        if (!$agent && !empty($conversation['agent_id'])) {
            $agent = Agent::where('device_id', $integration->device_id)
                ->where('id', (int) $conversation['agent_id'])
                ->first();
        }
        if (!$agent) {
            $agent = $this->resolveAutoReplyAgent($integration->device_id, [
                'meta',
                'meta-messenger',
                'meta_messenger',
            ]);
        }
        if (!$agent) {
            Log::warning('Meta Messenger responder skipped: no eligible agent resolved.', [
                'device_id' => $integration->device_id,
                'integration_id' => $integration->id,
                'recipient' => $recipient,
            ]);
            return;
        }
        $conversation['agent_id'] = $agent->id;
        $conversation['awaiting_agent'] = false;
        $this->saveConversationState($integration, $metadata, $conversations, $recipient, $conversation);

        $this->stampStoredMessageAgent($stored, $agent->id);
        $history = $this->buildHistory(
            $integration->device_id,
            'meta_messenger',
            $recipient,
            $stored?->id,
            $agent->id
        );
        $reply = $this->runAgent($agent, $integration->device_id, $text, $history, []);
        if (!$reply) {
            return;
        }

        $payload = [
            'recipient' => ['id' => $recipient],
            'messaging_type' => 'RESPONSE',
            'message' => ['text' => $reply],
        ];
        $response = $this->metaApi->postJson($integration->access_token, "{$pageId}/messages", $payload);
        if (!$response->successful()) {
            Log::warning('Meta Messenger auto-reply failed.', [
                'device_id' => $integration->device_id,
                'status' => $response->status(),
                'body' => $response->body(),
                'recipient' => $recipient,
            ]);
            return;
        }

        $externalId = $response->json('message_id') ?? $response->json('recipient_id');
        IntegrationMessage::create([
            'device_id' => $integration->device_id,
            'provider' => 'meta_messenger',
            'direction' => 'outbound',
            'external_id' => $externalId ? (string) $externalId : null,
            'from' => $pageId,
            'to' => $recipient,
            'payload' => [
                'contact_id' => $recipient,
                'text' => $reply,
                'agent_id' => $agent->id,
                'auto_hint' => true,
            ],
        ]);
    }

    private function resolveAgentForContact(
        DeviceIntegration $integration,
        string $integrationId,
        string $contactId,
        string $text,
        ?IntegrationMessage $stored,
        callable $sendPrompt
    ): ?Agent {
        $agents = $this->eligibleAgents($integration->device_id, $integrationId);
        if ($agents === []) {
            return null;
        }

        [$metadata, $conversations, $conversation] = $this->getConversationState($integration, $contactId);

        if ($this->isSwitchCommand($text)) {
            $this->markControlMessage($stored, 'agent_switch');
            if (count($agents) === 1) {
                $conversation['agent_id'] = $agents[0]->id;
                $conversation['awaiting_agent'] = false;
                $this->saveConversationState($integration, $metadata, $conversations, $contactId, $conversation);
                $sendPrompt($this->appendAgentCommand(
                    "Only one assistant is available: {$agents[0]->name}."
                ));
                return null;
            }

            $conversation['agent_id'] = null;
            $conversation['awaiting_agent'] = true;
            $this->saveConversationState($integration, $metadata, $conversations, $contactId, $conversation);
            $sendPrompt($this->buildSelectionPrompt($agents));
            return null;
        }

        if (!empty($conversation['agent_id'])) {
            $selected = $this->findAgentById($agents, (int) $conversation['agent_id']);
            if ($selected) {
                return $selected;
            }
            $conversation['agent_id'] = null;
            $conversation['awaiting_agent'] = false;
        }

        if (count($agents) === 1) {
            $conversation['agent_id'] = $agents[0]->id;
            $conversation['awaiting_agent'] = false;
            $this->saveConversationState($integration, $metadata, $conversations, $contactId, $conversation);
            return $agents[0];
        }

        if (!empty($conversation['awaiting_agent'])) {
            $selected = $this->parseSelection($text, $agents);
            if ($selected) {
                $conversation['agent_id'] = $selected->id;
                $conversation['awaiting_agent'] = false;
                $this->saveConversationState($integration, $metadata, $conversations, $contactId, $conversation);
                $this->markControlMessage($stored, 'agent_select');
                $sendPrompt($this->appendAgentCommand(
                    "Great, you're now chatting with {$selected->name}. Send your message."
                ));
                return null;
            }

            $this->markControlMessage($stored, 'agent_select');
            $sendPrompt($this->buildSelectionPrompt($agents, true));
            return null;
        }

        $conversation['agent_id'] = null;
        $conversation['awaiting_agent'] = true;
        $this->saveConversationState($integration, $metadata, $conversations, $contactId, $conversation);
        $this->markControlMessage($stored, 'agent_prompt');
        $sendPrompt($this->buildSelectionPrompt($agents));
        return null;
    }

    private function eligibleAgents(int $deviceId, string $integrationId): array
    {
        $agents = Agent::where('device_id', $deviceId)->orderByDesc('updated_at')->get();
        $eligible = [];
        foreach ($agents as $agent) {
            $integration = $this->findIntegrationConfig($agent, $integrationId);
            if (!$integration) {
                continue;
            }
            if ($this->autoReplyEnabled($integration)) {
                $eligible[] = $agent;
            }
        }

        usort($eligible, fn (Agent $a, Agent $b) => strcasecmp($a->name, $b->name));
        return $eligible;
    }

    private function resolveAutoReplyAgent(int $deviceId, array $integrationIds): ?Agent
    {
        $agents = Agent::where('device_id', $deviceId)->orderByDesc('updated_at')->get();
        foreach ($agents as $agent) {
            foreach ($integrationIds as $integrationId) {
                $integration = $this->findIntegrationConfig($agent, (string) $integrationId);
                if (!$integration) {
                    continue;
                }
                if ($this->autoReplyEnabled($integration)) {
                    return $agent;
                }
            }
        }

        return null;
    }

    private function getConversationState(DeviceIntegration $integration, string $contactId): array
    {
        $metadata = is_array($integration->metadata) ? $integration->metadata : [];
        $conversations = [];
        if (isset($metadata['conversations']) && is_array($metadata['conversations'])) {
            $conversations = $metadata['conversations'];
        }
        $conversation = [];
        if (isset($conversations[$contactId]) && is_array($conversations[$contactId])) {
            $conversation = $conversations[$contactId];
        }

        $conversation = array_merge([
            'agent_id' => null,
            'awaiting_agent' => false,
        ], $conversation);

        return [$metadata, $conversations, $conversation];
    }

    private function saveConversationState(
        DeviceIntegration $integration,
        array $metadata,
        array $conversations,
        string $contactId,
        array $conversation
    ): void {
        $conversation['updated_at'] = now()->toISOString();
        $conversations[$contactId] = $conversation;
        $metadata['conversations'] = $conversations;
        $integration->metadata = $metadata;
        $integration->save();
    }

    private function findIntegrationConfig(Agent $agent, string $integrationId): ?array
    {
        $config = is_array($agent->config) ? $agent->config : [];
        $integrations = $config['integrations'] ?? [];
        if (!is_array($integrations)) {
            return null;
        }

        foreach ($integrations as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (array_key_exists('enabled', $item) && !$item['enabled']) {
                continue;
            }
            if (($item['id'] ?? null) === $integrationId) {
                return $item;
            }
        }

        return null;
    }

    private function autoReplyEnabled(array $integration): bool
    {
        $creds = $integration['credentials'] ?? [];
        if (!is_array($creds)) {
            return true;
        }

        if (array_key_exists('auto_reply', $creds)) {
            return (bool) $creds['auto_reply'];
        }

        return true;
    }

    private function runAgent(
        Agent $agent,
        int $deviceId,
        string $input,
        array $history,
        array $attachments = []
    ): ?string
    {
        $device = $agent->device;
        $user = $device?->user;
        if (!$user) {
            return null;
        }

        $token = $this->ensureEmbedToken($user);
        if (!$token) {
            return null;
        }

        $payload = [
            'input' => $input,
            'messages' => $history,
            'device_id' => $deviceId,
            'auth_token' => $token,
            'api_base' => $this->integrationBase(),
            'attachments' => $attachments ?: null,
        ];

        $baseUrl = rtrim((string) config('services.ai_builder.url', 'http://localhost:8000'), '/');
        try {
            $response = Http::timeout(120)->post($baseUrl."/agents/{$agent->name}/run", $payload);
        } catch (\Throwable $exc) {
            Log::warning('Auto-reply request failed.', [
                'agent' => $agent->name,
                'device_id' => $deviceId,
                'error' => $exc->getMessage(),
            ]);
            return null;
        }

        if (!$response->successful()) {
            Log::warning('Auto-reply run failed.', [
                'agent' => $agent->name,
                'device_id' => $deviceId,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            return null;
        }

        $output = $response->json('output');
        if (!is_string($output)) {
            return null;
        }

        $output = trim($output);
        return $output !== '' ? $output : null;
    }

    private function ensureEmbedToken(User $user): ?string
    {
        if (!$this->isValidEmbedToken($user->embed_token)) {
            $user->embed_token = $this->generateUniqueEmbedToken();
            $user->save();
        }

        return $user->embed_token;
    }

    private function generateUniqueEmbedToken(): string
    {
        for ($i = 0; $i < 10; $i++) {
            $token = Str::random(6);
            $existsOnDevice = Device::query()->where('embed_token', $token)->exists();
            $existsOnUser = User::query()->where('embed_token', $token)->exists();
            if (!$existsOnDevice && !$existsOnUser) {
                return $token;
            }
        }

        for ($i = 0; $i < 10; $i++) {
            $token = Str::random(7);
            $existsOnDevice = Device::query()->where('embed_token', $token)->exists();
            $existsOnUser = User::query()->where('embed_token', $token)->exists();
            if (!$existsOnDevice && !$existsOnUser) {
                return $token;
            }
        }

        return Str::upper(Str::random(7));
    }

    private function isValidEmbedToken(?string $token): bool
    {
        if (!is_string($token)) {
            return false;
        }

        return (bool) preg_match('/^[A-Za-z0-9]{6,7}$/', $token);
    }

    private function integrationBase(): string
    {
        $base = config('services.ai_builder.integration_base')
            ?: (rtrim((string) config('app.url'), '/').'/api');
        return rtrim((string) $base, '/');
    }

    private function buildHistory(
        int $deviceId,
        string $provider,
        string $contactId,
        ?int $excludeId,
        ?int $agentId = null
    ): array {
        $query = IntegrationMessage::where('device_id', $deviceId)
            ->where('provider', $provider)
            ->where(function ($inner) use ($contactId) {
                $inner
                    ->where('from', $contactId)
                    ->orWhere('to', $contactId);
            })
            ->orderByDesc('id')
            ->limit(self::MAX_HISTORY * 3);

        if ($excludeId) {
            $query->where('id', '<', $excludeId);
        }

        $messages = $query->get()->reverse();
        $history = [];
        foreach ($messages as $message) {
            $payload = is_array($message->payload) ? $message->payload : [];
            $from = (string) ($message->from ?? '');
            $to = (string) ($message->to ?? '');
            $payloadContact = (string) ($payload['contact_id'] ?? '');
            if ($from !== $contactId && $to !== $contactId && $payloadContact !== $contactId) {
                continue;
            }
            if ($agentId) {
                $payloadAgent = $payload['agent_id'] ?? null;
                if ((string) $payloadAgent !== (string) $agentId) {
                    continue;
                }
            }
            $text = $this->extractPayloadText($provider, $payload);
            if (!$text) {
                continue;
            }
            $history[] = [
                'role' => $message->direction === 'inbound' ? 'user' : 'assistant',
                'content' => $text,
            ];
            if (count($history) >= self::MAX_HISTORY) {
                break;
            }
        }

        return $history;
    }

    private function extractTelegramText(array $message): ?string
    {
        $text = $message['text'] ?? $message['caption'] ?? null;
        if (is_array($text)) {
            return $text['text'] ?? $text['body'] ?? null;
        }
        if (!is_string($text)) {
            return null;
        }
        $text = trim($text);
        return $text !== '' ? $text : null;
    }

    private function extractTelegramAttachments(string $token, array $message): array
    {
        $attachments = [];
        $photo = $message['photo'] ?? null;
        if (is_array($photo) && $photo) {
            $last = end($photo);
            if (is_array($last)) {
                $fileId = $last['file_id'] ?? null;
                if ($fileId) {
                    $url = $this->resolveTelegramFileUrl($token, (string) $fileId);
                    if ($url) {
                        $attachments[] = ['url' => $url, 'mime_type' => 'image/jpeg', 'filename' => 'photo.jpg'];
                    }
                }
            }
        }
        $document = $message['document'] ?? null;
        if (is_array($document)) {
            $fileId = $document['file_id'] ?? null;
            if ($fileId) {
                $url = $this->resolveTelegramFileUrl($token, (string) $fileId);
                if ($url) {
                    $mime = $document['mime_type'] ?? null;
                    $name = $document['file_name'] ?? 'document';
                    $attachments[] = ['url' => $url, 'mime_type' => $mime, 'filename' => $name];
                }
            }
        }
        $image = $message['image'] ?? null;
        if (is_array($image)) {
            $fileId = $image['file_id'] ?? null;
            if ($fileId) {
                $url = $this->resolveTelegramFileUrl($token, (string) $fileId);
                if ($url) {
                    $mime = $image['mime_type'] ?? null;
                    $name = $image['file_name'] ?? 'image';
                    $attachments[] = ['url' => $url, 'mime_type' => $mime, 'filename' => $name];
                }
            }
        }
        return $attachments;
    }

    private function resolveTelegramFileUrl(string $token, string $fileId): ?string
    {
        try {
            $response = $this->telegram->getFile($token, $fileId);
        } catch (\Throwable $exc) {
            Log::warning('Telegram getFile failed.', ['error' => $exc->getMessage()]);
            return null;
        }
        if (!$response->successful()) {
            Log::warning('Telegram getFile failed.', ['status' => $response->status(), 'body' => $response->body()]);
            return null;
        }
        $filePath = $response->json('result.file_path');
        if (!is_string($filePath) || $filePath === '') {
            return null;
        }
        return $this->telegram->fileUrl($token, $filePath);
    }

    private function extractWhatsAppText(array $item): ?string
    {
        $text = $item['text'] ?? $item['body'] ?? ($item['caption'] ?? null);
        if (is_array($text)) {
            $text = $text['body'] ?? $text['text'] ?? null;
        }

        if (!$text && isset($item['message']) && is_array($item['message'])) {
            $text = $item['message']['text']
                ?? $item['message']['body']
                ?? ($item['message']['caption'] ?? null);
        }

        if (!is_string($text)) {
            return null;
        }

        $text = trim($text);
        return $text !== '' ? $text : null;
    }

    private function extractWhatsAppAttachments(array $item): array
    {
        $attachments = [];
        $sources = [$item];
        if (isset($item['message']) && is_array($item['message'])) {
            $sources[] = $item['message'];
        }

        foreach ($sources as $source) {
            if (!is_array($source)) {
                continue;
            }

            if (isset($source['attachments']) && is_array($source['attachments'])) {
                foreach ($source['attachments'] as $attachment) {
                    $normalized = $this->normalizeWhatsAppAttachment($attachment);
                    if ($normalized) {
                        $attachments[] = $normalized;
                    }
                }
            }

            foreach (['file', 'media', 'document', 'image', 'audio', 'video'] as $key) {
                if (!array_key_exists($key, $source)) {
                    continue;
                }
                $normalized = $this->normalizeWhatsAppAttachment($source[$key], $key);
                if ($normalized) {
                    $attachments[] = $normalized;
                }
            }
        }

        $unique = [];
        foreach ($attachments as $attachment) {
            $fingerprint = strtolower(
                trim((string) ($attachment['url'] ?? ''))
                .'|'.trim((string) ($attachment['filename'] ?? $attachment['name'] ?? ''))
            );
            if ($fingerprint === '|') {
                $fingerprint = 'data:'.substr((string) ($attachment['data'] ?? ''), 0, 24);
            }
            if (isset($unique[$fingerprint])) {
                continue;
            }
            $unique[$fingerprint] = $attachment;
        }

        return array_values($unique);
    }

    private function normalizeWhatsAppAttachment(mixed $value, ?string $kind = null): ?array
    {
        if (is_string($value)) {
            $url = trim($value);
            return $url !== '' ? ['url' => $url, 'kind' => $kind] : null;
        }
        if (!is_array($value)) {
            return null;
        }

        $url = $value['url']
            ?? $value['link']
            ?? $value['href']
            ?? $value['file']
            ?? $value['download_url']
            ?? null;
        if (is_array($url)) {
            $url = $url['url'] ?? $url['link'] ?? $url['href'] ?? null;
        }
        $url = is_string($url) ? trim($url) : null;

        $data = $value['data'] ?? $value['base64'] ?? $value['content'] ?? null;
        $data = is_string($data) ? trim($data) : null;

        $mime = $value['mime_type'] ?? $value['mimetype'] ?? $value['mime'] ?? null;
        $mime = is_string($mime) ? trim($mime) : null;

        $name = $value['filename'] ?? $value['name'] ?? $value['file_name'] ?? null;
        $name = is_string($name) ? trim($name) : null;

        if (!$url && !$data) {
            return null;
        }

        return [
            'url' => $url,
            'data' => $data,
            'filename' => $name,
            'mime_type' => $mime,
            'kind' => $kind,
        ];
    }

    private function storeInboundAttachments(array $attachments, int $deviceId): array
    {
        if (empty($attachments)) {
            return [];
        }
        $stored = [];
        foreach ($attachments as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $saved = $this->storeInboundAttachment($attachment, $deviceId);
            if ($saved) {
                $stored[] = $saved;
            }
        }
        return $stored;
    }

    private function storeInboundAttachment(array $attachment, int $deviceId): ?array
    {
        $binary = null;
        $mime = $attachment['mime_type'] ?? null;
        $filename = $attachment['filename'] ?? $attachment['name'] ?? null;

        $data = $attachment['data'] ?? null;
        if (is_string($data) && $data !== '') {
            $decoded = base64_decode($data, true);
            if ($decoded !== false) {
                $binary = $decoded;
            }
        }

        $url = $attachment['url'] ?? null;
        if (!$binary && is_string($url) && $url !== '') {
            $response = Http::withOptions(['decode_content' => false])
                ->timeout(20)
                ->get($url);
            if ($response->successful()) {
                $binary = $response->body();
                $mime = $mime ?: (string) $response->header('Content-Type');
                if (!$filename) {
                    $filename = basename(parse_url($url, PHP_URL_PATH) ?: '');
                }
            }
        }

        if (!$binary) {
            return $attachment;
        }

        if (strlen($binary) > self::MAX_ATTACHMENT_BYTES) {
            return $attachment;
        }

        if (!$mime || !str_starts_with($mime, 'image/')) {
            $mime = $mime ?: 'application/octet-stream';
        }

        $ext = str_starts_with($mime, 'image/')
            ? $this->extensionFromMime($mime)
            : pathinfo((string) $filename, PATHINFO_EXTENSION);
        $ext = $ext ? strtolower($ext) : 'bin';
        $storedName = Str::uuid()->toString().'.'.$ext;
        $path = "integrations/whatsapp/{$deviceId}/{$storedName}";
        Storage::disk('public')->put($path, $binary);
        $publicUrl = $this->absoluteMediaUrl(Storage::disk('public')->url($path));

        return [
            'url' => $publicUrl,
            'stored_url' => $publicUrl,
            'mime_type' => $mime,
            'filename' => $filename ?: $storedName,
            'size' => strlen($binary),
            'kind' => $attachment['kind'] ?? null,
        ];
    }

    private function stampStoredMessageAttachments(?IntegrationMessage $stored, array $attachments): void
    {
        if (!$stored || empty($attachments)) {
            return;
        }
        $payload = is_array($stored->payload) ? $stored->payload : [];
        $payload['attachments'] = $attachments;
        $stored->payload = $payload;
        $stored->save();
    }

    private function formatAttachmentNote(array $attachments): string
    {
        if (empty($attachments)) {
            return '';
        }
        $lines = ['User provided attachments:'];
        foreach ($attachments as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $label = $attachment['filename'] ?? $attachment['name'] ?? 'attachment';
            $url = $attachment['url'] ?? $attachment['stored_url'] ?? null;
            if ($url) {
                $lines[] = "- {$label} ({$url})";
            } else {
                $lines[] = "- {$label}";
            }
        }
        $lines[] = 'If asked to generate images, use the latest attached image as the logo.';
        return implode("\n", $lines);
    }

    private function formatAttachmentSummary(array $attachments): ?string
    {
        if (empty($attachments)) {
            return null;
        }
        $labels = [];
        foreach ($attachments as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $labels[] = $attachment['filename'] ?? $attachment['name'] ?? 'attachment';
        }
        $labels = array_values(array_filter($labels));
        if (!$labels) {
            return null;
        }
        return 'User attached: '.implode(', ', $labels).'.';
    }

    private function latestImageUrl(array $attachments): ?string
    {
        if (empty($attachments)) {
            return null;
        }
        for ($i = count($attachments) - 1; $i >= 0; $i--) {
            $attachment = $attachments[$i];
            if (!is_array($attachment)) {
                continue;
            }
            $mime = $attachment['mime_type'] ?? '';
            $url = $attachment['url'] ?? $attachment['stored_url'] ?? null;
            if ($mime && str_starts_with((string) $mime, 'image/')) {
                return $url ?: null;
            }
            if ($url && preg_match('/\\.(png|jpe?g|webp|gif)$/i', $url)) {
                return $url;
            }
        }
        return null;
    }

    private function shouldGenerateImages(string $text, ?array $integration): bool
    {
        if (!$integration) {
            return false;
        }
        $text = strtolower($text);
        $keywords = [
            'image',
            'images',
            'photo',
            'photos',
            'visual',
            'banner',
            'poster',
            'marketing',
            'social',
        ];
        foreach ($keywords as $keyword) {
            if (str_contains($text, $keyword)) {
                return true;
            }
        }
        return false;
    }

    private function extractImageUrls(string $text): array
    {
        if ($text === '') {
            return [];
        }
        preg_match_all('~https?://\\S+\\.(?:png|jpe?g|webp|gif)(?:\\?\\S+)?~i', $text, $matches);
        if (empty($matches[0])) {
            return [];
        }
        $unique = array_values(array_unique($matches[0]));
        return $unique;
    }

    private function stripImageLines(string $text, array $urls): string
    {
        if ($text === '' || $urls === []) {
            return trim($text);
        }
        $lines = preg_split('/\\r?\\n/', $text) ?: [];
        $filtered = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '' && preg_match('/^images? generated\\b/i', $trimmed)) {
                continue;
            }
            if ($trimmed !== '' && preg_match('/^here are (the )?links\\b/i', $trimmed)) {
                continue;
            }
            $skip = false;
            foreach ($urls as $url) {
                if (str_contains($line, $url)) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }
            $filtered[] = $line;
        }
        return trim(implode("\n", $filtered));
    }

    private function filenameFromUrl(string $url, int $index): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $name = $path ? basename($path) : '';
        $name = trim((string) $name);
        if ($name === '' || $name === '/' || $name === '.') {
            return "image-{$index}.png";
        }
        return $name;
    }

    private function buildSelectionPrompt(array $agents, bool $invalid = false): string
    {
        $lines = [];
        if ($invalid) {
            $lines[] = 'Please reply with a number or the assistant name.';
        }
        $lines[] = 'Choose an assistant:';
        foreach ($agents as $index => $agent) {
            $lines[] = ($index + 1).') '.$agent->name;
        }
        $lines[] = 'Reply with the number or name to continue.';
        return $this->appendAgentCommand(implode("\n", $lines));
    }

    private function parseSelection(string $text, array $agents): ?Agent
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^\s*(\d+)\s*[).:\-]?\s*$/', $trimmed, $matches)) {
            $index = (int) $matches[1];
            if ($index >= 1 && $index <= count($agents)) {
                return $agents[$index - 1];
            }
        }

        $needle = mb_strtolower($trimmed);
        foreach ($agents as $agent) {
            if (mb_strtolower($agent->name) === $needle) {
                return $agent;
            }
        }

        return null;
    }

    private function findAgentById(array $agents, int $agentId): ?Agent
    {
        foreach ($agents as $agent) {
            if ($agent->id === $agentId) {
                return $agent;
            }
        }

        return null;
    }

    private function isSwitchCommand(string $text): bool
    {
        $normalized = trim(mb_strtolower($text));
        if ($normalized === '') {
            return false;
        }
        if (preg_match('/^\/agents?(@\w+)?$/i', $normalized)) {
            return true;
        }
        return in_array($normalized, ['agent', 'agents', 'change agent', 'switch agent', '/switch', 'غير الوكيل', 'تغيير الوكيل'], true);
    }

    private function appendAgentCommand(string $message): string
    {
        $message = trim($message);
        if ($message === '') {
            return self::SWITCH_HINT;
        }
        if (str_contains($message, self::SWITCH_HINT)) {
            return $message;
        }
        return $message."\n\n".self::SWITCH_HINT;
    }

    private function buildWhatsAppSystemPrompt(bool $includeImages): string
    {
        $prompt = 'NO_WHATSAPP_TOOLS. Reply with a ready-to-post marketing caption only. '
            .'Use 2-4 short sentences and include a clear call to action (e.g., "Book now"). '
            .'Do not include progress updates, planning language, or meta commentary '
            .'like "the content will focus", "I will", or "this post".';
        if ($includeImages) {
            $prompt .= ' Do not include image URLs or mention image generation; '
                .'images are handled separately.';
        }
        return $prompt;
    }

    private function cleanMarketingText(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }

        $lower = strtolower($text);
        $hasMarker = str_contains($lower, 'marketing content');
        if (!$hasMarker && !$this->looksLikeProgressReply($text)) {
            return $text;
        }

        $lines = preg_split('/\\r?\\n/', $text) ?: [];
        $kept = [];
        $startCollect = !$hasMarker;
        $skipPhrases = [
            'i will',
            "i'll",
            'let me',
            'generating',
            'please hold',
            'hold on',
            'please wait',
            'now, i will',
            'now i will',
            'now i will send',
            'i will send',
            'i will create',
            'i will craft',
            'i will provide',
            'i will generate',
            'i am going to',
            'i\'m going to',
            'content will focus',
            'the content',
            'this content',
            'this post',
            'the post',
            'will focus',
            'will highlight',
            'sent to your phone',
            'sent to you',
            'sending',
            'here\'s the marketing content',
            'here is the marketing content',
            'marketing content:',
        ];

        foreach ($lines as $line) {
            $raw = trim($line);
            if ($raw === '') {
                continue;
            }
            $lineLower = strtolower($raw);
            if (!$startCollect) {
                if (str_contains($lineLower, 'marketing content')) {
                    $startCollect = true;
                }
                continue;
            }
            $skip = false;
            foreach ($skipPhrases as $phrase) {
                if (str_contains($lineLower, $phrase)) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }
            $kept[] = $line;
        }

        $cleaned = trim(implode("\n", $kept));
        if ($cleaned !== '' && $this->looksLikeProgressReply($cleaned)) {
            return '';
        }
        return $cleaned;
    }

    private function looksLikeProgressReply(string $reply): bool
    {
        $reply = strtolower($reply);
        $phrases = [
            'generating content',
            'generating',
            'generated',
            'generate',
            'please hold',
            'hold on',
            'please wait',
            'wait a moment',
            'sending the message',
            'sending now',
            'sending the',
            'sending',
            'sent to your phone',
            'sent to you',
            'sent successfully',
            'will send it',
            'will now send',
            'i will',
            'i\'ll',
            'let me',
            'content will focus',
            'will focus',
            'will highlight',
            'this content',
            'the content',
            'this post',
            'the post',
        ];
        foreach ($phrases as $phrase) {
            if (str_contains($reply, $phrase)) {
                return true;
            }
        }
        return false;
    }

    private function rewriteMarketingCopy(Agent $agent, int $deviceId, string $requestText): ?string
    {
        $input = 'Write the final marketing copy only. '
            .'Do not mention sending, generating, or waiting. '
            .'Request: '.$requestText;
        $history = [
            [
                'role' => 'system',
                'content' => $this->buildWhatsAppSystemPrompt(false),
            ],
        ];
        return $this->runAgent($agent, $deviceId, $input, $history, []);
    }

    private function fallbackMarketingCopy(string $requestText): string
    {
        $requestText = trim($requestText);
        $lines = [
            'Limited-time offer for your next hotel stay.',
            'Enjoy premium comfort, top amenities, and unforgettable memories.',
            'Book now to secure the offer and plan your perfect getaway.',
        ];
        if ($requestText !== '') {
            $lines[] = 'Details: '.$requestText;
        }
        return implode("\n", $lines);
    }

    private function generateGeminiImageUrls(
        int $deviceId,
        string $prompt,
        int $count,
        ?string $modelOverride = null,
        ?string $referenceImageUrl = null
    ): array {
        $integration = DeviceIntegration::where('device_id', $deviceId)
            ->where('provider', 'gemini_image')
            ->first();
        if (!$integration || !$integration->access_token) {
            return [];
        }

        $metadata = is_array($integration->metadata) ? $integration->metadata : [];
        $model = trim((string) ($modelOverride ?: ($metadata['model'] ?? '')));
        if ($model === '') {
            $model = 'gemini-2.5-flash-image';
        }

        $count = max(1, min(5, $count));
        $maxAttempts = max($count, $count * 3);
        $attempts = 0;
        $urls = [];

        $prompt = trim($prompt);
        if ($prompt !== '') {
            $prompt .= "\n";
        }
        $prompt .= 'Do not include women or female people. Avoid females in the image.';
        if ($referenceImageUrl) {
            $prompt .= "\nUse the attached image as the logo. Keep it intact.";
        }

        $inlineImage = $this->gemini->inlineImageFromUrl($referenceImageUrl);

        while (count($urls) < $count && $attempts < $maxAttempts) {
            $attempts++;
            $response = $this->gemini->generate($integration->access_token, $model, $prompt, $inlineImage);
            if (!$response->successful()) {
                Log::warning('Gemini image request failed.', [
                    'device_id' => $deviceId,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
                usleep(250000);
                continue;
            }

            $payload = $response->json();
            if (!is_array($payload)) {
                Log::warning('Gemini response invalid JSON.', [
                    'device_id' => $deviceId,
                ]);
                break;
            }

            foreach ($this->extractGeminiInlineImages($payload) as $image) {
                $binary = base64_decode($image['data'], true);
                if ($binary === false) {
                    continue;
                }
                $ext = $this->extensionFromMime($image['mime_type']);
                $filename = Str::uuid()->toString().'.'.$ext;
                $path = "integrations/gemini/{$deviceId}/{$filename}";
                Storage::disk('public')->put($path, $binary);
                $url = $this->absoluteMediaUrl(Storage::disk('public')->url($path));
                if ($url) {
                    $urls[] = $url;
                }
                if (count($urls) >= $count) {
                    break;
                }
            }
            if (count($urls) < $count) {
                usleep(600000);
            }
        }

        if (!$urls) {
            return [];
        }
        return array_values(array_slice($urls, 0, $count));
    }

    private function extractGeminiInlineImages(array $payload): array
    {
        $candidates = $payload['candidates'] ?? [];
        if (!is_array($candidates)) {
            return [];
        }
        $results = [];
        foreach ($candidates as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $content = $candidate['content'] ?? [];
            $parts = is_array($content) ? ($content['parts'] ?? []) : [];
            if (!is_array($parts)) {
                continue;
            }
            foreach ($parts as $part) {
                if (!is_array($part)) {
                    continue;
                }
                $inline = $part['inlineData'] ?? $part['inline_data'] ?? null;
                if (!is_array($inline)) {
                    continue;
                }
                $data = $inline['data'] ?? null;
                if (!$data) {
                    continue;
                }
                $mime = $inline['mimeType'] ?? $inline['mime_type'] ?? 'image/png';
                $results[] = [
                    'mime_type' => (string) $mime,
                    'data' => (string) $data,
                ];
            }
        }
        return $results;
    }

    private function extensionFromMime(string $mime): string
    {
        $mime = strtolower(trim($mime));
        return match ($mime) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => 'png',
        };
    }

    private function absoluteMediaUrl(string $path): ?string
    {
        if (preg_match('~^https?://~i', $path)) {
            return $path;
        }

        $candidates = [
            config('media.public_base_url'),
            config('app.asset_url'),
            config('app.url'),
            env('APP_URL'),
        ];
        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate === '') {
                continue;
            }
            if (!preg_match('~^https?://~i', $candidate)) {
                $scheme = str_contains($candidate, 'localhost') || str_contains($candidate, '127.0.0.1')
                    ? 'http://'
                    : 'https://';
                $candidate = $scheme.ltrim($candidate, '/');
            }
            return rtrim($candidate, '/').'/'.ltrim($path, '/');
        }

        return null;
    }

    private function markControlMessage(?IntegrationMessage $stored, string $type): void
    {
        if (!$stored) {
            return;
        }
        $payload = is_array($stored->payload) ? $stored->payload : [];
        $payload['control'] = $type;
        $stored->payload = $payload;
        $stored->save();
    }

    private function stampStoredMessageAgent(?IntegrationMessage $stored, int $agentId): void
    {
        if (!$stored) {
            return;
        }
        $payload = is_array($stored->payload) ? $stored->payload : [];
        if (!empty($payload['control'])) {
            return;
        }
        if (($payload['agent_id'] ?? null) === $agentId) {
            return;
        }
        $payload['agent_id'] = $agentId;
        $stored->payload = $payload;
        $stored->save();
    }

    private function sendTelegramControlMessage(DeviceIntegration $integration, string $chatId, string $text): void
    {
        $response = $this->telegram->sendMessage($integration->access_token, [
            'chat_id' => $chatId,
            'text' => $text,
        ]);

        if ($response->successful() && $response->json('ok')) {
            IntegrationMessage::create([
                'device_id' => $integration->device_id,
                'provider' => 'telegram',
                'direction' => 'outbound',
                'external_id' => (string) ($response->json('result.message_id') ?? ''),
                'from' => (string) ($response->json('result.from.id') ?? ''),
                'to' => (string) $chatId,
                'payload' => [
                    'contact_id' => (string) $chatId,
                    'chat_id' => $chatId,
                    'text' => $text,
                    'control' => 'agent_prompt',
                ],
            ]);
        }
    }

    private function sendMetaWhatsAppControlMessage(
        DeviceIntegration $integration,
        string $recipient,
        string $text
    ): void {
        $metadata = is_array($integration->metadata) ? $integration->metadata : [];
        $phoneId = (string) ($metadata['phone_number_id'] ?? '');
        if ($phoneId === '' || !$integration->access_token) {
            return;
        }

        $sendText = $this->appendAgentCommand($text);
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $recipient,
            'type' => 'text',
            'text' => [
                'body' => $sendText,
                'preview_url' => false,
            ],
        ];

        $response = $this->metaApi->postJson($integration->access_token, "{$phoneId}/messages", $payload);
        if (!$response->successful()) {
            Log::warning('Meta WhatsApp control message failed.', [
                'device_id' => $integration->device_id,
                'status' => $response->status(),
                'body' => $response->body(),
                'recipient' => $recipient,
            ]);
            return;
        }

        $externalId = $response->json('messages.0.id');
        IntegrationMessage::create([
            'device_id' => $integration->device_id,
            'provider' => 'meta_whatsapp',
            'direction' => 'outbound',
            'external_id' => $externalId ? (string) $externalId : null,
            'from' => $phoneId,
            'to' => $recipient,
            'payload' => [
                'contact_id' => $recipient,
                'text' => $text,
                'control' => 'agent_prompt',
            ],
        ]);
    }

    private function sendMetaMessengerControlMessage(
        DeviceIntegration $integration,
        string $recipient,
        string $text
    ): void {
        $metadata = is_array($integration->metadata) ? $integration->metadata : [];
        $pageId = trim((string) ($metadata['page_id'] ?? ''));
        if ($pageId === '' || !$integration->access_token) {
            return;
        }

        $payload = [
            'recipient' => ['id' => $recipient],
            'messaging_type' => 'RESPONSE',
            'message' => ['text' => $text],
        ];
        $response = $this->metaApi->postJson($integration->access_token, "{$pageId}/messages", $payload);
        if (!$response->successful()) {
            Log::warning('Meta Messenger control message failed.', [
                'device_id' => $integration->device_id,
                'status' => $response->status(),
                'body' => $response->body(),
                'recipient' => $recipient,
            ]);
            return;
        }

        $externalId = $response->json('message_id') ?? $response->json('recipient_id');
        IntegrationMessage::create([
            'device_id' => $integration->device_id,
            'provider' => 'meta_messenger',
            'direction' => 'outbound',
            'external_id' => $externalId ? (string) $externalId : null,
            'from' => $pageId,
            'to' => $recipient,
            'payload' => [
                'contact_id' => $recipient,
                'text' => $text,
                'control' => 'agent_prompt',
            ],
        ]);
    }

    private function extractPayloadText(string $provider, array $payload): ?string
    {
        if (!empty($payload['control'])) {
            return null;
        }
        if ($provider === 'telegram') {
            return $this->extractTelegramText($payload);
        }
        if ($provider === 'meta_messenger') {
            $text = $payload['message']['text']
                ?? $payload['text']
                ?? ($payload['message']['body'] ?? null);
            if (is_string($text)) {
                $text = trim($text);
                if ($text !== '') {
                    return $text;
                }
            }
            return null;
        }

        $text = $this->extractWhatsAppText($payload);
        if ($text) {
            return $text;
        }
        $attachments = $this->extractWhatsAppAttachments($payload);
        return $this->formatAttachmentSummary($attachments);
    }
}
