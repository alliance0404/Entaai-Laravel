<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceIntegration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class TikTokIntegrationController extends Controller
{
    public function connect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'access_token' => ['required', 'string'],
            'open_id' => ['nullable', 'string'],
            'publish_api_base' => ['nullable', 'string'],
            'messaging_api_base' => ['nullable', 'string'],
            'messaging_endpoint' => ['nullable', 'string'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        DeviceIntegration::updateOrCreate(
            ['device_id' => $device->id, 'provider' => 'tiktok'],
            [
                'access_token' => $data['access_token'],
                'metadata' => [
                    'open_id' => $data['open_id'] ?? null,
                    'publish_api_base' => $data['publish_api_base'] ?? 'https://open.tiktokapis.com',
                    'messaging_api_base' => $data['messaging_api_base'] ?? 'https://open.tiktokapis.com',
                    'messaging_endpoint' => $data['messaging_endpoint'] ?? '/v2/business/messages/send/',
                ],
            ]
        );

        return response()->json(['status' => 'connected']);
    }

    public function publish(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'caption' => ['nullable', 'string'],
            'video_url' => ['required', 'string'],
            'schedule_time' => ['nullable', 'date'],
            'privacy_level' => ['nullable', 'string'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $integration = DeviceIntegration::where('device_id', $device->id)
            ->where('provider', 'tiktok')
            ->firstOrFail();

        $baseUrl = (string) ($integration->metadata['publish_api_base'] ?? 'https://open.tiktokapis.com');
        $baseUrl = rtrim($baseUrl, '/');
        $endpoint = $baseUrl.'/v2/post/publish/video/init/';

        $payload = [
            'post_info' => [
                'title' => (string) ($data['caption'] ?? ''),
                'privacy_level' => (string) ($data['privacy_level'] ?? 'PUBLIC_TO_EVERYONE'),
            ],
            'source_info' => [
                'source' => 'PULL_FROM_URL',
                'video_url' => (string) $data['video_url'],
            ],
        ];
        if (!empty($data['schedule_time'])) {
            $payload['post_info']['scheduled_publish_time'] = strtotime((string) $data['schedule_time']);
        }

        $resp = Http::withToken($integration->access_token)
            ->acceptJson()
            ->asJson()
            ->post($endpoint, $payload);

        if ($resp->failed()) {
            return response()->json([
                'detail' => 'TikTok publish request failed.',
                'error' => $resp->json() ?: $resp->body(),
            ], $resp->status() ?: 422);
        }

        return response()->json($resp->json());
    }

    public function sendMessage(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'recipient_id' => ['required', 'string'],
            'message' => ['required', 'string'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $integration = DeviceIntegration::where('device_id', $device->id)
            ->where('provider', 'tiktok')
            ->firstOrFail();

        $metadata = is_array($integration->metadata) ? $integration->metadata : [];
        $baseUrl = rtrim((string) ($metadata['messaging_api_base'] ?? 'https://open.tiktokapis.com'), '/');
        $endpointPath = (string) ($metadata['messaging_endpoint'] ?? '/v2/business/messages/send/');
        if (!str_starts_with($endpointPath, '/')) {
            $endpointPath = '/'.$endpointPath;
        }
        $endpoint = $baseUrl.$endpointPath;

        $payload = [
            'recipient_id' => (string) $data['recipient_id'],
            'message' => (string) $data['message'],
        ];
        if (!empty($metadata['open_id'])) {
            $payload['sender_open_id'] = (string) $metadata['open_id'];
        }

        $resp = Http::withToken($integration->access_token)
            ->acceptJson()
            ->asJson()
            ->post($endpoint, $payload);

        if ($resp->failed()) {
            return response()->json([
                'detail' => 'TikTok messaging request failed.',
                'error' => $resp->json() ?: $resp->body(),
            ], $resp->status() ?: 422);
        }

        return response()->json($resp->json());
    }

    private function resolveDevice(Request $request, int $deviceId): Device
    {
        return $request->user()->devices()->whereKey($deviceId)->firstOrFail();
    }
}
