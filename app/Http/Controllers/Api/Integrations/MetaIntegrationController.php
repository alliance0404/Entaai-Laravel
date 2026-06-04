<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceIntegration;
use App\Models\IntegrationMessage;
use App\Services\Integrations\MetaApiService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\URL;

class MetaIntegrationController extends Controller
{
    public function authorize(Request $request, MetaApiService $meta): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'redirect' => ['nullable', 'string'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);

        if (!config('services.meta.app_id') || !config('services.meta.app_secret')) {
            return response()->json(['detail' => 'Meta OAuth is not configured.'], 422);
        }

        $statePayload = [
            'device_id' => $device->id,
            'user_id' => $request->user()->id,
        ];

        if (!empty($data['redirect'])) {
            $statePayload['redirect'] = $this->normalizeRedirectUrl((string) $data['redirect']);
        }

        $state = Crypt::encryptString(json_encode($statePayload));
        $url = $meta->buildAuthUrl($state, $this->defaultScopes());

        return response()->json(['url' => $url]);
    }

    public function callback(Request $request, MetaApiService $meta)
    {
        if ($request->filled('error')) {
            return $this->callbackError($request->query('state'), $request->query('error'));
        }

        $code = $request->query('code');
        $state = $request->query('state');

        if (!$code || !$state) {
            return response()->json(['detail' => 'Missing code or state.'], 400);
        }

        try {
            $payload = json_decode(Crypt::decryptString($state), true);
        } catch (DecryptException) {
            return response()->json(['detail' => 'Invalid state.'], 400);
        }

        if (!is_array($payload) || empty($payload['device_id']) || empty($payload['user_id'])) {
            return response()->json(['detail' => 'Invalid state payload.'], 400);
        }

        $device = Device::whereKey($payload['device_id'])
            ->where('user_id', $payload['user_id'])
            ->firstOrFail();

        $exchange = $meta->exchangeCode($code);
        if (!$exchange['ok']) {
            return response()->json([
                'detail' => 'Meta token exchange failed.',
                'error' => $exchange['data'],
            ], 400);
        }

        $shortToken = $exchange['data']['access_token'] ?? null;
        if (!$shortToken) {
            return response()->json(['detail' => 'Meta response missing access token.'], 400);
        }

        $long = $meta->exchangeLongLivedToken($shortToken);
        $tokenData = $long['ok'] ? $long['data'] : $exchange['data'];

        $accessToken = $tokenData['access_token'] ?? $shortToken;
        $integration = DeviceIntegration::firstOrNew([
            'device_id' => $device->id,
            'provider' => 'meta',
        ]);

        $integration->access_token = $accessToken;
        if (!empty($tokenData['expires_in'])) {
            $integration->expires_at = now()->addSeconds((int) $tokenData['expires_in']);
        }

        $integration->metadata = array_merge($integration->metadata ?? [], [
            'token_type' => $tokenData['token_type'] ?? null,
        ]);

        $me = $meta->get($accessToken, 'me', ['fields' => 'id,name']);
        if ($me->successful()) {
            $integration->metadata = array_merge($integration->metadata ?? [], [
                'user_id' => $me->json('id'),
                'user_name' => $me->json('name'),
            ]);
        }

        $integration->save();

        if (!empty($payload['redirect'])) {
            return redirect()->away($this->appendQuery($this->normalizeRedirectUrl((string) $payload['redirect']), [
                'provider' => 'meta',
                'status' => 'connected',
            ]));
        }

        return response()->json(['status' => 'connected']);
    }

    public function status(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);

        $meta = $this->getIntegration($device, 'meta');
        $messenger = $this->getIntegration($device, 'meta_messenger');
        $whatsapp = $this->getIntegration($device, 'meta_whatsapp');

        $whatsappMetadata = $whatsapp?->metadata ?? [];

        return response()->json([
            'connected' => (bool) $meta,
            'messenger' => (bool) $messenger,
            'whatsapp' => (bool) $whatsapp,
            'whatsapp_receive' => $whatsapp ? (bool) ($whatsappMetadata['receive_messages'] ?? true) : false,
            'whatsapp_phone_number_id' => $whatsappMetadata['phone_number_id'] ?? null,
            'whatsapp_waba_id' => $whatsappMetadata['waba_id'] ?? null,
            'whatsapp_token_set' => $whatsapp ? (bool) $whatsapp->access_token : false,
        ]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        DeviceIntegration::where('device_id', $device->id)
            ->whereIn('provider', ['meta', 'meta_messenger', 'meta_whatsapp'])
            ->delete();

        return response()->json(['status' => 'disconnected']);
    }

    public function listMessengerPages(Request $request, MetaApiService $meta)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $integration = $this->requireIntegration(
            $this->resolveDevice($request, $data['device_id']),
            'meta'
        );

        $resp = $meta->get($integration->access_token, 'me/accounts', [
            'fields' => 'id,name',
        ]);

        return $this->proxyResponse($resp);
    }

    public function connectMessengerPage(Request $request, MetaApiService $meta): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'page_id' => ['required', 'string'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $userIntegration = $this->requireIntegration($device, 'meta');

        $page = $meta->get($userIntegration->access_token, $data['page_id'], [
            'fields' => 'access_token,name',
        ]);

        if (!$page->successful()) {
            return $this->proxyResponse($page);
        }

        $pageToken = $page->json('access_token');
        if (!$pageToken) {
            return response()->json(['detail' => 'Meta page token missing.'], 400);
        }

        $integration = DeviceIntegration::updateOrCreate(
            ['device_id' => $device->id, 'provider' => 'meta_messenger'],
            [
                'access_token' => $pageToken,
                'metadata' => [
                    'page_id' => $data['page_id'],
                    'page_name' => $page->json('name'),
                ],
            ]
        );

        return response()->json([
            'status' => 'connected',
            'page_id' => $integration->metadata['page_id'] ?? $data['page_id'],
        ]);
    }

    public function subscribeMessengerPage(Request $request, MetaApiService $meta)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $integration = $this->requireIntegration(
            $this->resolveDevice($request, $data['device_id']),
            'meta_messenger'
        );

        $pageId = $integration->metadata['page_id'] ?? null;
        if (!$pageId) {
            return response()->json(['detail' => 'Missing Messenger page id.'], 422);
        }

        $resp = $meta->post($integration->access_token, "{$pageId}/subscribed_apps", [
            'subscribed_fields' => 'messages',
        ]);

        return $this->proxyResponse($resp);
    }

    public function sendMessenger(Request $request, MetaApiService $meta)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'recipient_id' => ['required', 'string'],
            'message' => ['required', 'string'],
            'messaging_type' => ['nullable', 'string'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $integration = $this->requireIntegration($device, 'meta_messenger');

        $payload = [
            'messaging_type' => $data['messaging_type'] ?? 'RESPONSE',
            'recipient' => ['id' => $data['recipient_id']],
            'message' => ['text' => $data['message']],
        ];

        $resp = $meta->postJson($integration->access_token, 'me/messages', $payload);

        if ($resp->successful()) {
            IntegrationMessage::create([
                'device_id' => $device->id,
                'provider' => 'meta_messenger',
                'direction' => 'outbound',
                'external_id' => $resp->json('message_id'),
                'from' => $integration->metadata['page_id'] ?? null,
                'to' => $data['recipient_id'],
                'payload' => $payload,
            ]);
        }

        return $this->proxyResponse($resp);
    }

    public function connectFacebookPage(Request $request, MetaApiService $meta): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'page_id' => ['required', 'string'],
            'access_token' => ['nullable', 'string'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $token = $data['access_token'] ?? null;
        if (!$token) {
            $metaIntegration = $this->getIntegration($device, 'meta');
            $token = $metaIntegration?->access_token;
        }
        if (!$token) {
            return response()->json(['detail' => 'Missing Meta access token.'], 422);
        }

        $page = $meta->get($token, $data['page_id'], [
            'fields' => 'id,name,access_token,instagram_business_account{id,username}',
        ]);
        if (!$page->successful()) {
            return $this->proxyResponse($page);
        }

        $pageAccessToken = $page->json('access_token');
        if (!$pageAccessToken) {
            return response()->json(['detail' => 'Meta page token missing.'], 400);
        }

        $instagramAccount = $page->json('instagram_business_account');
        $instagramUserId = is_array($instagramAccount) ? ($instagramAccount['id'] ?? null) : null;

        $integration = DeviceIntegration::updateOrCreate(
            ['device_id' => $device->id, 'provider' => 'facebook_page'],
            [
                'access_token' => $pageAccessToken,
                'metadata' => [
                    'page_id' => $page->json('id') ?: $data['page_id'],
                    'page_name' => $page->json('name'),
                    'instagram_business_user_id' => $instagramUserId,
                ],
            ]
        );

        return response()->json([
            'status' => 'connected',
            'page_id' => $integration->metadata['page_id'] ?? $data['page_id'],
            'instagram_business_user_id' => $integration->metadata['instagram_business_user_id'] ?? null,
        ]);
    }

    public function publishFacebookPost(Request $request, MetaApiService $meta)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'message' => ['nullable', 'string'],
            'link' => ['nullable', 'string'],
            'image_url' => ['nullable', 'string'],
            'schedule_time' => ['nullable', 'date'],
            'published' => ['nullable', 'boolean'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $integration = $this->requireIntegration($device, 'facebook_page');
        $pageId = $integration->metadata['page_id'] ?? null;
        if (!$pageId) {
            return response()->json(['detail' => 'Missing Facebook page id.'], 422);
        }

        $message = trim((string) ($data['message'] ?? ''));
        $link = trim((string) ($data['link'] ?? ''));
        $imageUrl = trim((string) ($data['image_url'] ?? ''));
        if ($message === '' && $link === '' && $imageUrl === '') {
            return response()->json(['detail' => 'At least one of message, link, image_url is required.'], 422);
        }

        $scheduledAt = $data['schedule_time'] ?? null;
        $isScheduled = !empty($scheduledAt);
        $isPublished = array_key_exists('published', $data) ? (bool) $data['published'] : !$isScheduled;
        $params = [];
        if ($message !== '') {
            $params['message'] = $message;
        }
        if ($link !== '') {
            $params['link'] = $link;
        }
        if ($isScheduled) {
            $params['published'] = false;
            $params['scheduled_publish_time'] = strtotime((string) $scheduledAt);
        } else {
            $params['published'] = $isPublished;
        }

        if ($imageUrl !== '' && $link === '') {
            $params['url'] = $imageUrl;
            if ($message !== '') {
                $params['caption'] = $message;
            }
            $resp = $meta->post($integration->access_token, "{$pageId}/photos", $params);
        } else {
            $resp = $meta->post($integration->access_token, "{$pageId}/feed", $params);
        }

        return $this->proxyResponse($resp);
    }

    public function connectInstagramMessaging(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'instagram_user_id' => ['nullable', 'string'],
            'page_id' => ['nullable', 'string'],
            'access_token' => ['nullable', 'string'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $facebookPage = $this->getIntegration($device, 'facebook_page');

        $instagramUserId = $data['instagram_user_id']
            ?? ($facebookPage?->metadata['instagram_business_user_id'] ?? null);
        $pageId = $data['page_id'] ?? ($facebookPage?->metadata['page_id'] ?? null);
        $token = $data['access_token'] ?? ($facebookPage?->access_token ?? $this->getIntegration($device, 'meta')?->access_token);

        if (!$instagramUserId) {
            return response()->json(['detail' => 'Missing Instagram business user id.'], 422);
        }
        if (!$token) {
            return response()->json(['detail' => 'Missing access token.'], 422);
        }

        DeviceIntegration::updateOrCreate(
            ['device_id' => $device->id, 'provider' => 'instagram_messaging'],
            [
                'access_token' => $token,
                'metadata' => [
                    'instagram_user_id' => $instagramUserId,
                    'page_id' => $pageId,
                ],
            ]
        );

        return response()->json([
            'status' => 'connected',
            'instagram_user_id' => $instagramUserId,
        ]);
    }

    public function sendInstagramMessage(Request $request, MetaApiService $meta)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'recipient_id' => ['required', 'string'],
            'message' => ['required', 'string'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $integration = $this->requireIntegration($device, 'instagram_messaging');
        $instagramUserId = $integration->metadata['instagram_user_id'] ?? null;
        if (!$instagramUserId) {
            return response()->json(['detail' => 'Missing Instagram business user id.'], 422);
        }

        $payload = [
            'messaging_product' => 'instagram',
            'recipient' => ['id' => $data['recipient_id']],
            'message' => ['text' => $data['message']],
        ];
        $resp = $meta->postJson($integration->access_token, "{$instagramUserId}/messages", $payload);
        return $this->proxyResponse($resp);
    }

    public function connectInstagramPage(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'instagram_user_id' => ['nullable', 'string'],
            'page_id' => ['nullable', 'string'],
            'access_token' => ['nullable', 'string'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $facebookPage = $this->getIntegration($device, 'facebook_page');

        $instagramUserId = $data['instagram_user_id']
            ?? ($facebookPage?->metadata['instagram_business_user_id'] ?? null);
        $pageId = $data['page_id'] ?? ($facebookPage?->metadata['page_id'] ?? null);
        $token = $data['access_token'] ?? ($facebookPage?->access_token ?? $this->getIntegration($device, 'meta')?->access_token);

        if (!$instagramUserId) {
            return response()->json(['detail' => 'Missing Instagram business user id.'], 422);
        }
        if (!$token) {
            return response()->json(['detail' => 'Missing access token.'], 422);
        }

        DeviceIntegration::updateOrCreate(
            ['device_id' => $device->id, 'provider' => 'instagram_page'],
            [
                'access_token' => $token,
                'metadata' => [
                    'instagram_user_id' => $instagramUserId,
                    'page_id' => $pageId,
                ],
            ]
        );

        return response()->json([
            'status' => 'connected',
            'instagram_user_id' => $instagramUserId,
        ]);
    }

    public function publishInstagramPost(Request $request, MetaApiService $meta)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'image_url' => ['required', 'string'],
            'caption' => ['nullable', 'string'],
            'schedule_time' => ['nullable', 'date'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $integration = $this->requireIntegration($device, 'instagram_page');
        $instagramUserId = $integration->metadata['instagram_user_id'] ?? null;
        if (!$instagramUserId) {
            return response()->json(['detail' => 'Missing Instagram business user id.'], 422);
        }

        $containerPayload = [
            'image_url' => $data['image_url'],
        ];
        if (!empty($data['caption'])) {
            $containerPayload['caption'] = $data['caption'];
        }
        if (!empty($data['schedule_time'])) {
            $containerPayload['published'] = false;
        }

        $containerResp = $meta->post($integration->access_token, "{$instagramUserId}/media", $containerPayload);
        if (!$containerResp->successful()) {
            return $this->proxyResponse($containerResp);
        }
        $creationId = $containerResp->json('id');
        if (!$creationId) {
            return response()->json(['detail' => 'Instagram media creation id missing.'], 422);
        }

        $publishPayload = ['creation_id' => $creationId];
        if (!empty($data['schedule_time'])) {
            $publishPayload['publish_time'] = strtotime((string) $data['schedule_time']);
        }

        $publishResp = $meta->post($integration->access_token, "{$instagramUserId}/media_publish", $publishPayload);
        return $this->proxyResponse($publishResp);
    }

    public function listWhatsAppAccounts(Request $request, MetaApiService $meta)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'access_token' => ['nullable', 'string'],
        ]);

        $token = $data['access_token'] ?? null;
        if (!$token) {
            $integration = $this->requireIntegration(
                $this->resolveDevice($request, $data['device_id']),
                'meta'
            );
            $token = $integration->access_token;
        }

        $resp = $meta->get($token, 'me/whatsapp_business_accounts', [
            'fields' => 'id,name',
        ]);

        return $this->proxyResponse($resp);
    }

    public function listWhatsAppPhoneNumbers(Request $request, MetaApiService $meta)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'waba_id' => ['required', 'string'],
            'access_token' => ['nullable', 'string'],
        ]);

        $token = $data['access_token'] ?? null;
        if (!$token) {
            $integration = $this->requireIntegration(
                $this->resolveDevice($request, $data['device_id']),
                'meta'
            );
            $token = $integration->access_token;
        }

        $resp = $meta->get($token, "{$data['waba_id']}/phone_numbers");

        return $this->proxyResponse($resp);
    }

    public function connectWhatsApp(Request $request, MetaApiService $meta): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'waba_id' => ['required', 'string'],
            'phone_number_id' => ['required', 'string'],
            'access_token' => ['nullable', 'string'],
            'receive_messages' => ['nullable', 'boolean'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $token = $data['access_token'] ?? null;
        if (!$token) {
            $metaIntegration = $this->getIntegration($device, 'meta');
            $token = $metaIntegration?->access_token;
        }
        if (!$token) {
            return response()->json(['detail' => 'Missing Meta access token.'], 422);
        }
        $receiveMessages = array_key_exists('receive_messages', $data)
            ? (bool) $data['receive_messages']
            : true;

        $subscribeResp = $meta->post($token, "{$data['waba_id']}/subscribed_apps");
        if (!$subscribeResp->successful()) {
            return response()->json([
                'detail' => 'Failed to subscribe app to WhatsApp webhook.',
                'error' => $subscribeResp->json() ?: $subscribeResp->body(),
            ], 422);
        }

        $integration = DeviceIntegration::updateOrCreate(
            ['device_id' => $device->id, 'provider' => 'meta_whatsapp'],
            [
                'access_token' => $token,
                'metadata' => [
                    'waba_id' => $data['waba_id'],
                    'phone_number_id' => $data['phone_number_id'],
                    'receive_messages' => $receiveMessages,
                    'webhook_subscribed' => true,
                    'webhook_subscribed_at' => now()->toIso8601String(),
                ],
            ]
        );

        return response()->json([
            'status' => 'connected',
            'phone_number_id' => $integration->metadata['phone_number_id'] ?? $data['phone_number_id'],
            'receive_messages' => $integration->metadata['receive_messages'] ?? $receiveMessages,
        ]);
    }

    public function sendWhatsApp(Request $request, MetaApiService $meta)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'to' => ['required', 'string'],
            'text' => ['nullable', 'string'],
            'media_url' => ['nullable', 'string'],
            'file_url' => ['nullable', 'string'],
            'url' => ['nullable', 'string'],
            'caption' => ['nullable', 'string'],
            'preview_url' => ['nullable', 'boolean'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $integration = $this->requireIntegration($device, 'meta_whatsapp');
        $phoneId = $integration->metadata['phone_number_id'] ?? null;


        if (!$phoneId) {
            return response()->json(['detail' => 'Missing WhatsApp phone number id.'], 422);
        }
        if (!$integration->access_token) {
            return response()->json(['detail' => 'Missing WhatsApp access token.'], 422);
        }

        $mediaUrl = $data['media_url'] ?? $data['file_url'] ?? $data['url'] ?? null;
        $text = isset($data['text']) ? trim((string) $data['text']) : '';

        if (!$mediaUrl && $text === '') {
            return response()->json(['detail' => 'Either text or media_url is required.'], 422);
        }

        if ($mediaUrl) {
            $payload = [
                'messaging_product' => 'whatsapp',
                'to' => $data['to'],
                'type' => 'image',
                'image' => [
                    'link' => (string) $mediaUrl,
                ],
            ];
            $caption = trim((string) ($data['caption'] ?? ''));
            if ($caption !== '') {
                $payload['image']['caption'] = $caption;
            }
        } else {
            $payload = [
                'messaging_product' => 'whatsapp',
                'to' => $data['to'],
                'type' => 'text',
                'text' => [
                    'body' => $text,
                    'preview_url' => (bool) ($data['preview_url'] ?? false),
                ],
            ];
        }

//        return response()->json([
//            'phoneId' => $phoneId,
//            'access_token' => $integration->access_token
//        ], 200);

        $resp = $meta->postJson($integration->access_token, "{$phoneId}/messages", $payload);

        if ($resp->successful()) {
            $messageId = $resp->json('messages.0.id');
            IntegrationMessage::create([
                'device_id' => $device->id,
                'provider' => 'meta_whatsapp',
                'direction' => 'outbound',
                'external_id' => $messageId,
                'from' => $phoneId,
                'to' => $data['to'],
                'payload' => $payload,
            ]);
        }

        return $this->proxyResponse($resp);
    }

    public function whatsappMessages(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'direction' => ['nullable', 'string', 'in:inbound,outbound,status'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $limit = (int) ($data['limit'] ?? 20);

        $query = IntegrationMessage::where('device_id', $device->id)
            ->where('provider', 'meta_whatsapp')
            ->orderByDesc('id')
            ->limit($limit);

        if (!empty($data['direction'])) {
            $query->where('direction', $data['direction']);
        }

        $messages = $query->get()->map(function (IntegrationMessage $message) {
            $payload = is_array($message->payload) ? $message->payload : [];
            $text = null;

            if (isset($payload['text'])) {
                $text = is_array($payload['text']) ? ($payload['text']['body'] ?? null) : $payload['text'];
            }

            $status = $payload['status'] ?? null;
            $error = $payload['errors'][0]['title'] ?? null;

            return [
                'id' => $message->id,
                'direction' => $message->direction,
                'from' => $message->from,
                'to' => $message->to,
                'text' => $text,
                'status' => $status,
                'error' => $error,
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

    private function getIntegration(Device $device, string $provider): ?DeviceIntegration
    {
        return DeviceIntegration::where('device_id', $device->id)
            ->where('provider', $provider)
            ->first();
    }

    private function requireIntegration(Device $device, string $provider): DeviceIntegration
    {
        return DeviceIntegration::where('device_id', $device->id)
            ->where('provider', $provider)
            ->firstOrFail();
    }

    private function defaultScopes(): array
    {
        return [
            'public_profile',
            'email',
            'pages_show_list',
            'pages_read_engagement',
            'pages_manage_posts',
            'pages_manage_metadata',
            'pages_messaging',
            'instagram_basic',
            'instagram_manage_messages',
            'instagram_content_publish',
            'whatsapp_business_management',
            'whatsapp_business_messaging',
            'business_management',
        ];
    }

    private function proxyResponse($response)
    {
        $contentType = (string) $response->header('Content-Type', '');
        if (str_contains($contentType, 'application/json')) {
            return response()->json($response->json(), $response->status());
        }

        return response($response->body(), $response->status())
            ->header('Content-Type', $contentType ?: 'text/plain');
    }

    private function appendQuery(string $url, array $params): string
    {
        $separator = str_contains($url, '?') ? '&' : '?';
        return $url.$separator.http_build_query($params);
    }

    private function callbackError(?string $state, string $error)
    {
        if ($state) {
            try {
                $payload = json_decode(Crypt::decryptString($state), true);
            } catch (DecryptException) {
                $payload = null;
            }

            if (is_array($payload) && !empty($payload['redirect'])) {
                return redirect()->away($this->appendQuery($this->normalizeRedirectUrl((string) $payload['redirect']), [
                    'provider' => 'meta',
                    'status' => 'error',
                    'error' => $error,
                ]));
            }
        }

        return response()->json(['detail' => $error], 400);
    }

    private function normalizeRedirectUrl(string $url): string
    {
        $raw = trim($url);
        if ($raw === '') {
            return $raw;
        }

        // Force HTTPS redirects when dashboard runs on HTTPS.
        if (str_starts_with(strtolower($raw), 'http://')) {
            $raw = 'https://'.substr($raw, 7);
        }

        if (str_starts_with($raw, '/')) {
            $base = URL::to('/');
            if (str_starts_with(strtolower($base), 'http://')) {
                $base = 'https://'.substr($base, 7);
            }
            return rtrim($base, '/').$raw;
        }

        return $raw;
    }
}
