<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceIntegration;
use App\Models\User;
use App\Services\Integrations\GeminiImageService;
use App\Services\Billing\BillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class GeminiImageIntegrationController extends Controller
{
    private const PROVIDER = 'gemini_image';

    public function status(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $integration = DeviceIntegration::where('device_id', $device->id)
            ->where('provider', self::PROVIDER)
            ->first();

        $apiKey = $this->resolveApiKey($integration);
        $model = $this->resolveModel($integration, null);

        return response()->json([
            'connected' => (bool) $apiKey,
            'api_key_set' => (bool) $apiKey,
            'model' => $model,
            'integration_exists' => (bool) $integration,
        ]);
    }

    public function connect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'api_key' => ['nullable', 'string'],
            'model' => ['nullable', 'string'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $integration = DeviceIntegration::firstOrNew([
            'device_id' => $device->id,
            'provider' => self::PROVIDER,
        ]);

        if ($request->has('api_key')) {
            $integration->access_token = $data['api_key'] ?: null;
        }

        $metadata = is_array($integration->metadata) ? $integration->metadata : [];
        if ($request->has('model')) {
            $model = trim((string) ($data['model'] ?? ''));
            if ($model !== '') {
                $metadata['model'] = $model;
            } else {
                unset($metadata['model']);
            }
        }

        $integration->metadata = $metadata;
        $integration->save();

        $apiKey = $this->resolveApiKey($integration);
        if (!$apiKey) {
            return response()->json(['detail' => 'Gemini API key is missing.'], 422);
        }

        return response()->json([
            'status' => 'connected',
            'model' => $this->resolveModel($integration, null),
        ]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        DeviceIntegration::where('device_id', $device->id)
            ->where('provider', self::PROVIDER)
            ->delete();

        return response()->json(['status' => 'disconnected']);
    }

    public function generate(Request $request, GeminiImageService $gemini, BillingService $billing): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'prompt' => ['required', 'string'],
            'model' => ['nullable', 'string'],
            'count' => ['nullable', 'integer', 'min:1', 'max:5'],
            'image_url' => ['nullable', 'string'],
            'integration_id' => ['nullable', 'string'],
            'integrationId' => ['nullable', 'string'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $integration = DeviceIntegration::where('device_id', $device->id)
            ->where('provider', self::PROVIDER)
            ->first();

        $apiKey = $this->resolveApiKey($integration);
        if (!$apiKey) {
            return response()->json(['detail' => 'Gemini API key is missing.'], 422);
        }

        $model = $this->resolveModel($integration, $data['model'] ?? null);

        $count = (int) ($data['count'] ?? 1);
        $count = max(1, min(5, $count));
        $integrationId = $this->resolvePricingIntegrationId($request, $model);
        $cost = $this->resolveImageCost($request->user(), $integrationId, $count);
        // Super admins should never be blocked by balance checks (used heavily in builder/template creation).
        if ($request->user()?->isSuperAdmin()) {
            $cost = '0';
        }
        if ($this->bcCmp($cost, '0') === 1) {
            $balance = $billing->ensureBalance($request->user(), (int) $device->id);
            if ($this->bcCmp((string) $balance->balance_sar, $cost) < 0) {
                return response()->json(['detail' => 'Insufficient balance. Please recharge.'], 402);
            }
        }
        $maxAttempts = max($count, (int) config('services.gemini.max_attempts', $count * 3));
        if ($maxAttempts < $count) {
            $maxAttempts = $count;
        }

        $inlineImage = $gemini->inlineImageFromUrl($data['image_url'] ?? null);

        $images = [];
        $texts = [];
        $attempts = 0;
        while (count($images) < $count && $attempts < $maxAttempts) {
            $attempts++;
            $response = $gemini->generate($apiKey, $model, $data['prompt'], $inlineImage);
            if (!$response->successful()) {
                return response()->json([
                    'detail' => 'Gemini image request failed.',
                    'error' => $response->json() ?: $response->body(),
                ], $response->status());
            }

            $payload = $response->json();
            if (!is_array($payload)) {
                return response()->json(['detail' => 'Gemini response was not valid JSON.'], 500);
            }

            $batch = $this->extractInlineImages($payload);
            foreach ($batch as $image) {
                $images[] = $image;
                if (count($images) >= $count) {
                    break;
                }
            }

            $text = $this->extractText($payload);
            if ($text) {
                $texts[] = $text;
            }
        }

        if (!$images) {
            return response()->json([
                'detail' => 'Gemini did not return image data.',
            ], 422);
        }

        $images = array_slice($images, 0, $count);
        $stored = [];
        foreach ($images as $image) {
            $binary = base64_decode($image['data'], true);
            if ($binary === false) {
                return response()->json(['detail' => 'Gemini returned invalid base64 image data.'], 422);
            }

            $ext = $this->extensionFromMime($image['mime_type']);
            $filename = Str::uuid()->toString().'.'.$ext;
            $path = "integrations/gemini/{$device->id}/{$filename}";
            Storage::disk('public')->put($path, $binary);

            $imageUrl = $this->absoluteMediaUrl(Storage::disk('public')->url($path));
            $stored[] = [
                'mime_type' => $image['mime_type'],
                'image_url' => $imageUrl,
            ];
        }

        $imageUrls = array_map(
            fn (array $item) => $item['image_url'],
            $stored
        );
        $imageUrl = $imageUrls[0] ?? null;

        if ($this->bcCmp($cost, '0') === 1) {
            if (!$billing->useBalance($request->user(), $cost, 'image', $integrationId, (int) $device->id)) {
                return response()->json(['detail' => 'Insufficient balance. Please recharge.'], 402);
            }
        }

        return response()->json([
            'status' => 'ok',
            'model' => $model,
            'mime_type' => $stored[0]['mime_type'] ?? null,
            'image_url' => $imageUrl,
            'image_urls' => $imageUrls,
            'images' => $stored,
            'text' => $texts ? trim(implode("\n", array_unique($texts))) : null,
        ]);
    }

    private function resolveDevice(Request $request, int $deviceId): Device
    {
        return $request->user()->devices()->whereKey($deviceId)->firstOrFail();
    }

    private function resolveApiKey(?DeviceIntegration $integration): ?string
    {
        $fromDevice = $integration?->access_token;
        if ($fromDevice) {
            return $fromDevice;
        }

        $envKey = config('services.gemini.api_key');
        return $envKey ? (string) $envKey : null;
    }

    private function resolveModel(?DeviceIntegration $integration, ?string $override): string
    {
        $override = trim((string) ($override ?? ''));
        if ($override !== '') {
            return $override;
        }

        $model = null;
        if ($integration && is_array($integration->metadata)) {
            $model = $integration->metadata['model'] ?? null;
        }
        $model = $model ?: config('services.gemini.image_model', 'gemini-2.5-flash-image');

        return trim((string) $model) ?: 'gemini-2.5-flash-image';
    }

    private function resolvePricingIntegrationId(Request $request, ?string $model): string
    {
        $integration = $request->input('integration_id')
            ?? $request->input('integrationId')
            ?? $request->query('integration_id')
            ?? $request->query('integrationId');
        if (is_string($integration) && trim($integration) !== '') {
            return trim($integration);
        }
        $model = strtolower((string) $model);
        if ($model !== '' && str_contains($model, 'gemini-3-pro-image-preview')) {
            return 'nano-banan-pro';
        }
        return 'nano-banan-pro';
    }

    private function resolveImageCost(User $user, string $integrationId, int $count): string
    {
        $plan = $user->subscription?->plan;
        if (!$plan || !is_array($plan->integration_costs)) {
            return '0';
        }
        $entry = $plan->integration_costs[$integrationId] ?? null;
        if (is_numeric($entry)) {
            return $this->bcMul((string) $entry, max($count, 1));
        }
        if (is_array($entry)) {
            if (($entry['no_balance'] ?? false) === true) {
                return '0';
            }
            $rate = isset($entry['output']) && is_numeric($entry['output']) ? (string) $entry['output'] : '0';
            return $this->bcMul($rate, max($count, 1));
        }
        return '0';
    }

    private function bcAvailable(): bool
    {
        return function_exists('bccomp');
    }

    private function bcMul(string $left, int $right): string
    {
        if ($this->bcAvailable()) {
            return bcmul($left, (string) $right, 18);
        }
        return (string) ((float) $left * $right);
    }

    private function bcCmp(string $left, string $right): int
    {
        if ($this->bcAvailable()) {
            return bccomp($left, $right, 18);
        }
        return ((float) $left) <=> ((float) $right);
    }

    private function extractInlineImage(array $payload): ?array
    {
        $images = $this->extractInlineImages($payload);
        return $images[0] ?? null;
    }

    private function extractInlineImages(array $payload): array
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

    private function extractText(array $payload): ?string
    {
        $texts = [];
        $candidates = $payload['candidates'] ?? [];
        if (!is_array($candidates)) {
            return null;
        }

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
                $text = $part['text'] ?? null;
                if ($text) {
                    $texts[] = (string) $text;
                }
            }
        }

        if (!$texts) {
            return null;
        }

        return trim(implode("\n", $texts)) ?: null;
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

        $base = $this->mediaBaseUrl();
        if (!$base) {
            return null;
        }

        return rtrim($base, '/').'/'.ltrim($path, '/');
    }

    private function mediaBaseUrl(): ?string
    {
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

            return rtrim($candidate, '/');
        }

        return null;
    }
}
