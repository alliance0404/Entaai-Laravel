<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Device;
use App\Models\Plan;
use App\Models\TokenBalance;
use App\Models\TokenTransaction;
use App\Models\UserVoiceClone;
use App\Services\Billing\BillingService;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BuilderProxyController extends Controller
{
    public function __construct(private readonly BillingService $billing)
    {
    }
    private function baseUrl(): string
    {
        return rtrim(config('services.ai_builder.url', 'http://localhost:8001'), '/');
    }

    private function fallbackBaseUrl(): ?string
    {
        $fallback = trim((string) config('services.ai_builder.fallback_url', ''));
        if ($fallback === '') {
            return null;
        }
        return rtrim($fallback, '/');
    }

    private function builderClient(bool $multipart = false)
    {
        $client = $multipart ? Http::asMultipart() : Http::acceptJson();
        return $client
            ->retry(3, 200, throw: false)
            ->connectTimeout(3)
            ->timeout(120);
    }

    private function encodeAgentName(string $name): string
    {
        return rawurlencode($name);
    }

    private function apiBaseForValidation(Request $request): string
    {
        $configured = trim((string) config('app.url', ''));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }
        return rtrim($request->getSchemeAndHttpHost(), '/');
    }

    private function ensureBuilderAgent(int $deviceId, string $name): bool
    {
        $agent = Agent::where('device_id', $deviceId)->where('name', $name)->first();
        if (!$agent) {
            return false;
        }

        $config = $agent->config ?? [];
        $payload = [
            'name' => $name,
            'description' => $agent->description ?? ($config['description'] ?? ''),
            'behavior' => $config['behavior'] ?? '',
            'services' => $config['services'] ?? '',
            'flow' => $config['flow'] ?? '',
            'device_id' => $deviceId,
        ];

        if (!empty($config['language'])) {
            $payload['language'] = $config['language'];
        }
        if (!empty($config['integrations'])) {
            $payload['integrations'] = json_encode($config['integrations']);
        }
        if (!empty($config['postman_variables'])) {
            $payload['postman_variables'] = json_encode($config['postman_variables']);
        }
        if (array_key_exists('disable_design', $config)) {
            $payload['disable_design'] = (bool) $config['disable_design'];
        }
        if (array_key_exists('enable_design', $config)) {
            $payload['enable_design'] = (bool) $config['enable_design'];
        }
        if (!empty($config['brand_profile'])) {
            $payload['brand_profile'] = json_encode($config['brand_profile']);
        }

        try {
            $response = Http::asForm()
                ->retry(3, 200, throw: false)
                ->connectTimeout(3)
                ->timeout(30)
                ->post($this->baseUrl() . '/agents', $payload);
        } catch (ConnectionException) {
            return false;
        }
        if ($response->successful() || $response->status() === 409) {
            return true;
        }

        $fallback = [
            'name' => $name,
            'description' => $agent->description ?? ($config['description'] ?? 'Assistant'),
            'behavior' => $config['behavior'] ?? '',
            'services' => $config['services'] ?? 'General assistance',
            'flow' => $config['flow'] ?? 'Answer user questions.',
            'device_id' => $deviceId,
        ];
        if (!empty($config['language'])) {
            $fallback['language'] = $config['language'];
        }
        try {
            $fallbackResponse = Http::asForm()
                ->retry(3, 200, throw: false)
                ->connectTimeout(3)
                ->timeout(30)
                ->post($this->baseUrl() . '/agents', $fallback);
        } catch (ConnectionException) {
            return false;
        }

        return $fallbackResponse->successful() || $fallbackResponse->status() === 409;
    }

    private function resolveActivePlan(User $user): ?Plan
    {
        $subscription = $user->subscription?->load('plan');
        if ($subscription && $subscription->status === 'active' && (!$subscription->ends_at || $subscription->ends_at->isFuture())) {
            return $subscription->plan;
        }
        return null;
    }

    private function parseIntegrations(?string $raw): array
    {
        if (!$raw) {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function extractIntegrationIds(array $integrations): array
    {
        $ids = [];
        foreach ($integrations as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = $item['id'] ?? null;
            if (is_string($id) && $id !== '') {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    private function decodeJsonToArray(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function syncLocalAgentFromPayload(int $deviceId, string $name, array $data): Agent
    {
        $agent = Agent::query()->firstOrNew([
            'device_id' => $deviceId,
            'name' => $name,
        ]);

        $config = is_array($agent->config) ? $agent->config : [];
        foreach (['description', 'behavior', 'services', 'flow', 'language', 'voice', 'stt_language', 'wake_word'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null) {
                $config[$key] = $data[$key];
            }
        }
        foreach (['disable_design', 'enable_design'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null) {
                $config[$key] = filter_var($data[$key], FILTER_VALIDATE_BOOLEAN);
            }
        }
        if (array_key_exists('quick_mode', $data) && $data['quick_mode'] !== null) {
            $config['quick_mode'] = filter_var($data['quick_mode'], FILTER_VALIDATE_BOOLEAN);
        }

        $integrations = $this->decodeJsonToArray($data['integrations'] ?? null);
        if ($integrations !== null) {
            $config['integrations'] = Arr::undot($integrations);
        }
        $postmanVariables = $this->decodeJsonToArray($data['postman_variables'] ?? null);
        if ($postmanVariables !== null) {
            $config['postman_variables'] = $postmanVariables;
        }
        $brandProfile = $this->decodeJsonToArray($data['brand_profile'] ?? null);
        if ($brandProfile !== null) {
            $config['brand_profile'] = $brandProfile;
        }

        $agent->description = (string) ($data['description'] ?? ($agent->description ?? ''));
        $agent->config = $config;
        $agent->save();

        return $agent;
    }

    private function extractIntegrationsFromConfig(?array $config): array
    {
        if (!$config) {
            return [];
        }
        $raw = $config['integrations'] ?? [];
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }
        return $this->extractIntegrationIds($raw);
    }

    private function ensureDeviceId(Request $request, int $deviceId): int
    {
        return $request->user()->devices()->whereKey($deviceId)->firstOrFail()->id;
    }

    private function ensureEmbedToken(Request $request, ?int $deviceId = null): string
    {
        $user = $request->user();
        if ($deviceId !== null) {
            $device = $request->user()->devices()->whereKey($deviceId)->first();
            if ($device) {
                if (!$device->embed_token) {
                    $device->embed_token = $this->generateUniqueEmbedToken();
                    $device->save();
                }
                return (string) $device->embed_token;
            }
        }

        if (!$user->embed_token) {
            $user->embed_token = $this->generateUniqueEmbedToken();
            $user->save();
        }

        return $user->embed_token;
    }

    public function listAgents(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);
        $deviceId = $this->ensureDeviceId($request, $data['device_id']);
        $response = Http::get($this->baseUrl() . '/agents', ['device_id' => $deviceId]);
        $payload = $response->json();
        if (is_array($payload)) {
            return response()->json($payload, $response->status());
        }
        return response()->json([
            'detail' => 'Builder returned a non-JSON response.',
            'raw' => $response->body(),
        ], $response->status());
    }

    public function getAgentContext(Request $request, string $name): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $deviceId = $this->ensureDeviceId($request, $data['device_id']);
        $encodedName = $this->encodeAgentName($name);
        $authHeader = (string) $request->header('Authorization', '');
        $apiBase = $this->apiBaseForValidation($request);

        $response = Http::withHeaders([
            'Authorization' => $authHeader,
        ])->get($this->baseUrl() . "/agents/{$encodedName}/context", [
                    'device_id' => $deviceId,
                    'api_base' => $apiBase,
                ]);

        return response()->json($response->json(), $response->status());
    }

    public function elevenlabsVoices(Request $request): JsonResponse
    {
        $query = $request->query();
        // Forward only the expected query params.
        $forward = array_intersect_key($query, array_flip([
            'all',
            'shared',
            'legacy',
            'search',
            'page_size',
            'page',
            'category',
            'gender',
            'age',
            'accent',
            'language',
            'sort',
        ]));
        $response = Http::get($this->baseUrl() . '/ai/elevenlabs/voices', $forward);
        $payload = $response->json();
        if (!$response->successful() || !is_array($payload)) {
            return response()->json($payload, $response->status());
        }

        $voices = $payload['voices'] ?? null;
        if (!is_array($voices)) {
            return response()->json($payload, $response->status());
        }

        $userId = (int) ($request->user()?->id ?? 0);
        if ($userId <= 0) {
            return response()->json($payload, $response->status());
        }

        $owned = UserVoiceClone::query()
            ->where('user_id', $userId)
            ->pluck('voice_id')
            ->map(fn($v) => (string) $v)
            ->all();
        $ownedSet = array_fill_keys($owned, true);
        if (empty($ownedSet)) {
            return response()->json($payload, $response->status());
        }

        $isPersonalVoice = static function (array $voice): bool {
            $category = strtolower((string) ($voice['category'] ?? ''));
            return in_array($category, ['cloned', 'generated', 'custom'], true);
        };

        $payload['voices'] = array_values(array_filter($voices, function ($voice) use ($ownedSet, $isPersonalVoice) {
            if (!is_array($voice)) {
                return false;
            }
            $voiceId = (string) ($voice['voice_id'] ?? '');
            if ($voiceId === '') {
                return false;
            }
            if (!$isPersonalVoice($voice)) {
                // Shared/premade voices remain visible to everyone.
                return true;
            }
            return isset($ownedSet[$voiceId]);
        }));

        return response()->json($payload, $response->status());
    }

    public function elevenlabsCloneVoice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'files' => ['required'],
            'files.*' => ['file', 'mimes:wav,mp3,m4a,ogg,webm,flac', 'max:51200'],
        ]);

        $payload = [
            'name' => (string) $data['name'],
        ];
        if (!empty($data['description'])) {
            $payload['description'] = (string) $data['description'];
        }

        $http = Http::asMultipart();

        $files = $request->file('files', []);
        if ($files instanceof UploadedFile) {
            $files = [$files];
        }
        if (!is_array($files) || count($files) === 0) {
            return response()->json(['error' => 'At least one audio file is required.'], 422);
        }
        foreach ($files as $file) {
            if (!$file instanceof UploadedFile) {
                continue;
            }
            $http = $http->attach(
                'files',
                file_get_contents($file->getRealPath()),
                $file->getClientOriginalName()
            );
        }

        $response = $http->post($this->baseUrl() . '/ai/elevenlabs/voices/clone', $payload);
        $body = $response->json();

        if ($response->successful() && is_array($body)) {
            $voiceId = trim((string) ($body['voice_id'] ?? ''));
            if ($voiceId !== '') {
                UserVoiceClone::query()->updateOrCreate(
                    [
                        'user_id' => (int) $request->user()->id,
                        'voice_id' => $voiceId,
                    ],
                    [
                        'name' => trim((string) ($body['name'] ?? $payload['name'] ?? '')) ?: null,
                    ]
                );
            }
        }

        return response()->json($body, $response->status());
    }

    public function createAgent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'behavior' => ['nullable', 'string'],
            'services' => ['required', 'string'],
            'flow' => ['required', 'string'],
            'device_id' => ['required', 'integer'],
            'language' => ['nullable', 'string', 'max:50'],
            'disable_design' => ['nullable', 'boolean'],
            'enable_design' => ['nullable', 'boolean'],
            'postman_variables' => ['nullable', 'string'],
            'brand_profile' => ['nullable', 'string'],
            'integrations' => ['nullable', 'string'],
        ]);

        $data['device_id'] = $this->ensureDeviceId($request, $data['device_id']);
        $plan = $this->resolveActivePlan($request->user());
        if (!$plan) {
            return response()->json(['detail' => 'Active subscription required.'], 403);
        }
        $userLimit = $request->user()?->max_agents_override;
        $limit = $userLimit ?: ($plan?->max_agents ?? null);
        if ($limit) {
            $agentCount = Agent::query()
                ->whereIn('device_id', $request->user()->devices()->pluck('id'))
                ->count();
            if ($agentCount >= (int) $limit) {
                return response()->json(['detail' => 'Agent limit reached for current plan.'], 403);
            }
        }
        if ($plan && is_array($plan->allowed_integrations) && count($plan->allowed_integrations) > 0) {
            $integrationsPayload = $this->parseIntegrations($data['integrations'] ?? null);
            $violations = array_diff($this->extractIntegrationIds($integrationsPayload), $plan->allowed_integrations);
            if (!empty($violations)) {
                return response()->json([
                    'detail' => 'Selected integrations are not allowed for this plan.',
                    'blocked' => array_values($violations),
                ], 403);
            }
        }

        $client = $this->builderClient(true);
        $openHandles = [];

        if ($request->hasFile('postman_collection')) {
            $file = $request->file('postman_collection');
            if ($file instanceof UploadedFile) {
                $client = $this->attachOpenFile($client, 'postman_collection', $file, $openHandles);
            }
        }

        $files = $request->file('files', []);
        if ($files instanceof \Illuminate\Http\UploadedFile) {
            $files = [$files];
        }
        if (!is_array($files) || empty($files)) {
            $files = $this->flattenFiles($request->allFiles());
        }
        if (is_array($files) && !empty($files)) {
            foreach ($files as $file) {
                if (!$file instanceof \Illuminate\Http\UploadedFile) {
                    continue;
                }
                $client = $this->attachOpenFile($client, 'files', $file, $openHandles);
            }
        }

        try {
            $response = $client->post($this->baseUrl() . '/agents', $data);
        } finally {
            $this->closeOpenHandles($openHandles);
        }

        if ($response->successful()) {
            $this->syncLocalAgentFromPayload((int) $data['device_id'], (string) $data['name'], $data);
        }

        return response()->json($response->json(), $response->status());
    }

    public function updateAgent(Request $request, string $name): JsonResponse
    {
        $data = $request->validate([
            'description' => ['nullable', 'string'],
            'behavior' => ['nullable', 'string'],
            'services' => ['nullable', 'string'],
            'flow' => ['nullable', 'string'],
            'device_id' => ['required', 'integer'],
            'language' => ['nullable', 'string', 'max:50'],
            'disable_design' => ['nullable', 'boolean'],
            'enable_design' => ['nullable', 'boolean'],
            'postman_variables' => ['nullable', 'string'],
            'brand_profile' => ['nullable', 'string'],
            'integrations' => ['nullable', 'string'],
        ]);

        $deviceId = (int) $data['device_id'];
        $data['device_id'] = $this->ensureDeviceId($request, $deviceId);
        $plan = $this->resolveActivePlan($request->user());
        if (!$plan) {
            return response()->json(['detail' => 'Active subscription required.'], 403);
        }
        if ($plan && is_array($plan->allowed_integrations) && count($plan->allowed_integrations) > 0) {
            $integrationsPayload = $this->parseIntegrations($data['integrations'] ?? null);
            $violations = array_diff($this->extractIntegrationIds($integrationsPayload), $plan->allowed_integrations);
            if (!empty($violations)) {
                return response()->json([
                    'detail' => 'Selected integrations are not allowed for this plan.',
                    'blocked' => array_values($violations),
                ], 403);
            }
        }

        $agent = Agent::where('device_id', (int) $deviceId)->where('name', $name)->first();
        $config = $agent?->config ?? [];
        if (!array_key_exists('disable_design', $data) && array_key_exists('disable_design', $config)) {
            $data['disable_design'] = (bool) $config['disable_design'];
        }
        if (!array_key_exists('enable_design', $data) && array_key_exists('enable_design', $config)) {
            $data['enable_design'] = (bool) $config['enable_design'];
        }

        $client = $this->builderClient(true);
        $openHandles = [];

        if ($request->hasFile('postman_collection')) {
            $file = $request->file('postman_collection');
            if ($file instanceof UploadedFile) {
                $client = $this->attachOpenFile($client, 'postman_collection', $file, $openHandles);
            }
        }

        $files = $request->file('files', []);
        if ($files instanceof \Illuminate\Http\UploadedFile) {
            $files = [$files];
        }
        if (!is_array($files) || empty($files)) {
            $files = $this->flattenFiles($request->allFiles());
        }
        if (is_array($files) && !empty($files)) {
            foreach ($files as $file) {
                if (!$file instanceof \Illuminate\Http\UploadedFile) {
                    continue;
                }
                $client = $this->attachOpenFile($client, 'files', $file, $openHandles);
            }
        }

        $encodedName = $this->encodeAgentName($name);
        try {
            $response = $client->put($this->baseUrl() . "/agents/{$encodedName}", $data);
        } catch (ConnectionException) {
            $this->closeOpenHandles($openHandles);
            return response()->json([
                'detail' => 'AI builder service is temporarily unavailable. Please retry in a few seconds.',
            ], 503);
        }

        if ($response->status() === 404 && $this->ensureBuilderAgent((int) $deviceId, $name)) {
            try {
                $response = $client->put($this->baseUrl() . "/agents/{$encodedName}", $data);
            } catch (ConnectionException) {
                $this->closeOpenHandles($openHandles);
                return response()->json([
                    'detail' => 'AI builder service is temporarily unavailable. Please retry in a few seconds.',
                ], 503);
            }
        }

        $this->closeOpenHandles($openHandles);

        if ($response->successful()) {
            $this->syncLocalAgentFromPayload((int) $data['device_id'], $name, $data);
        }

        return response()->json($response->json(), $response->status());
    }

    public function deleteAgent(Request $request, string $name): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $deviceId = $this->ensureDeviceId($request, $data['device_id']);
        $encodedName = $this->encodeAgentName($name);
        $response = Http::delete($this->baseUrl() . "/agents/{$encodedName}?device_id={$deviceId}");
        if ($response->successful()) {
            Agent::query()->where('device_id', $deviceId)->where('name', $name)->delete();
        }

        return response()->json($response->json(), $response->status());
    }

    public function listAgentKnowledge(Request $request, string $name): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $deviceId = $this->ensureDeviceId($request, $data['device_id']);
        $encodedName = $this->encodeAgentName($name);
        $response = Http::get($this->baseUrl() . "/agents/{$encodedName}/knowledge", [
            'device_id' => $deviceId,
        ]);

        if ($response->status() === 404 && $this->ensureBuilderAgent($deviceId, $name)) {
            $response = Http::get($this->baseUrl() . "/agents/{$encodedName}/knowledge", [
                'device_id' => $deviceId,
            ]);
        }

        return response()->json($response->json(), $response->status());
    }

    public function uploadAgentKnowledge(Request $request, string $name): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'files' => ['nullable'],
        ]);

        $deviceId = $this->ensureDeviceId($request, $data['device_id']);
        $encodedName = $this->encodeAgentName($name);
        $this->ensureBuilderAgent($deviceId, $name);
        $client = Http::asMultipart();
        $openHandles = [];

        $files = $request->file('files', []);
        if ($files instanceof \Illuminate\Http\UploadedFile) {
            $files = [$files];
        }
        if (!is_array($files) || empty($files)) {
            $files = $this->flattenFiles($request->allFiles());
        }
        if (empty($files)) {
            return response()->json(['detail' => 'No files provided.'], 400);
        }

        foreach ($files as $file) {
            if (!$file instanceof \Illuminate\Http\UploadedFile) {
                continue;
            }
            $client = $this->attachOpenFile($client, 'files', $file, $openHandles);
        }

        try {
            $response = $client->post($this->baseUrl() . "/agents/{$encodedName}/knowledge", [
                'device_id' => $deviceId,
            ]);
        } finally {
            $this->closeOpenHandles($openHandles);
        }

        return response()->json($response->json(), $response->status());
    }

    private function flattenFiles(array $files): array
    {
        $flat = [];
        foreach ($files as $value) {
            if ($value instanceof \Illuminate\Http\UploadedFile) {
                $flat[] = $value;
                continue;
            }
            if (is_array($value)) {
                $flat = array_merge($flat, $this->flattenFiles($value));
            }
        }
        return $flat;
    }

    private function attachOpenFile($client, string $field, UploadedFile $file, array &$openHandles)
    {
        $path = $file->getRealPath();
        if (!is_string($path) || $path === '') {
            return $client;
        }

        $contents = @file_get_contents($path);
        if ($contents === false) {
            return $client;
        }

        return $client->attach(
            $field,
            $contents,
            $file->getClientOriginalName()
        );
    }

    private function closeOpenHandles(array &$openHandles): void
    {
        foreach ($openHandles as $handle) {
            if (is_resource($handle)) {
                @fclose($handle);
            }
        }
        $openHandles = [];
    }

    public function deleteAgentKnowledge(Request $request, string $name, string $filename): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $deviceId = $this->ensureDeviceId($request, $data['device_id']);
        $this->ensureBuilderAgent($deviceId, $name);
        $encoded = rawurlencode($filename);
        $encodedName = $this->encodeAgentName($name);
        $response = Http::delete(
            $this->baseUrl() . "/agents/{$encodedName}/knowledge/{$encoded}?device_id={$deviceId}"
        );

        return response()->json($response->json(), $response->status());
    }

    public function inspectPostman(Request $request): JsonResponse
    {
        $request->validate([
            'collection' => ['required', 'file'],
        ]);

        $file = $request->file('collection');
        $raw = file_get_contents($file->getRealPath());
        if ($raw === false) {
            return response()->json(['detail' => 'Unable to read Postman collection.'], 400);
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            return response()->json(['detail' => 'Postman collection must be valid JSON.'], 400);
        }
        $missing = [];
        $variables = $payload['variable'] ?? [];
        if (is_array($variables)) {
            foreach ($variables as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $key = $item['key'] ?? null;
                $value = $item['value'] ?? null;
                if (is_string($key) && (!is_string($value) || trim($value) === '')) {
                    $missing[] = ['key' => $key, 'value' => ''];
                }
            }
        }

        return response()->json(['missing' => $missing]);
    }

    public function generateFlowSteps(Request $request): JsonResponse
    {
        $data = $request->validate([
            'services' => ['required', 'string'],
            'description' => ['nullable', 'string'],
            'flow' => ['nullable', 'string'],
            'edit_notes' => ['nullable', 'string'],
            'language' => ['nullable', 'string', 'max:50'],
        ]);

        if (!$request->user()?->isSuperAdmin() && !$this->billing->hasBalance($request->user())) {
            return response()->json(['detail' => 'Insufficient balance. Please recharge.'], 402);
        }

        $response = Http::post($this->baseUrl() . '/flows/steps', $data);

        return response()->json($response->json(), $response->status());
    }

    public function runAgent(Request $request, string $name): JsonResponse
    {
        $data = $request->validate([
            'input' => ['required', 'string'],
            'messages' => ['nullable', 'array'],
            'device_id' => ['required', 'integer'],
            'attachments' => ['nullable', 'array'],
        ]);

        $data['device_id'] = $this->ensureDeviceId($request, $data['device_id']);
        $data['auth_token'] = $this->ensureEmbedToken($request, (int) $data['device_id']);
        $data['api_base'] = rtrim(config('services.ai_builder.integration_base', rtrim(config('app.url'), '/') . '/api'), '/');

        if (
            !$request->user()?->isSuperAdmin()
            && !$this->billing->useBalance($request->user(), 0, 'text', null, (int) $data['device_id'])
        ) {
            return response()->json(['detail' => 'Insufficient balance. Please recharge.'], 402);
        }

        $plan = $this->resolveActivePlan($request->user());
        if (!$request->user()?->isSuperAdmin() && $plan && is_array($plan->allowed_integrations) && count($plan->allowed_integrations) > 0) {
            $agent = Agent::where('device_id', $data['device_id'])->where('name', $name)->first();
            $agentIntegrations = $this->extractIntegrationsFromConfig($agent?->config);
            $violations = array_diff($agentIntegrations, $plan->allowed_integrations);
            if (!empty($violations)) {
                return response()->json([
                    'detail' => 'Selected integrations are not allowed for this plan.',
                    'blocked' => array_values($violations),
                ], 403);
            }
        }

        $encodedName = $this->encodeAgentName($name);
        $response = Http::timeout(120)->post($this->baseUrl() . "/agents/{$encodedName}/run", $data);
        if ($response->status() === 404 && $this->ensureBuilderAgent($data['device_id'], $name)) {
            $response = Http::timeout(120)->post($this->baseUrl() . "/agents/{$encodedName}/run", $data);
        }

        $this->applyTokenUsage(
            $request,
            $response->header('X-Token-Usage-Text'),
            'text',
            $response->header('X-Token-Usage-Input'),
            $response->header('X-Token-Usage-Output')
        );

        return response()->json($response->json(), $response->status());
    }

    public function realtimeClientSecret(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'assistant_id' => ['required', 'integer'],
            'voice' => ['nullable', 'string'],
        ]);

        $deviceId = $this->ensureDeviceId($request, (int) $data['device_id']);
        $agent = Agent::query()
            ->where('device_id', $deviceId)
            ->whereKey((int) $data['assistant_id'])
            ->firstOrFail();

        $payload = [
            'device_id' => $deviceId,
            'assistant_id' => (int) $agent->id,
            'agent_name' => (string) $agent->name,
            'auth_token' => $this->ensureEmbedToken($request, $deviceId),
            'api_base' => rtrim(config('services.ai_builder.integration_base', rtrim(config('app.url'), '/') . '/api'), '/'),
        ];
        if (!empty($data['voice'])) {
            $payload['voice'] = (string) $data['voice'];
        }

        $response = Http::acceptJson()
            ->retry(2, 150, throw: false)
            ->connectTimeout(3)
            ->timeout(30)
            ->post($this->baseUrl() . '/realtime/client-secret', $payload);

        $body = $response->json();
        if (!is_array($body)) {
            $body = ['detail' => $response->body() ?: 'Failed to create realtime client secret.'];
        }

        return response()->json($body, $response->status());
    }

    public function runAgentStream(Request $request, string $name)
    {
        $data = $request->validate([
            'input' => ['required', 'string'],
            'messages' => ['nullable', 'array'],
            'device_id' => ['required', 'integer'],
            'attachments' => ['nullable', 'array'],
        ]);

        $data['device_id'] = $this->ensureDeviceId($request, $data['device_id']);
        $data['auth_token'] = $this->ensureEmbedToken($request, (int) $data['device_id']);
        $data['api_base'] = rtrim(config('services.ai_builder.integration_base', rtrim(config('app.url'), '/') . '/api'), '/');
        $data['stream'] = true;

        if (
            !$request->user()?->isSuperAdmin()
            && !$this->billing->useBalance($request->user(), 0, 'text', null, (int) $data['device_id'])
        ) {
            return response()->json(['detail' => 'Insufficient balance. Please recharge.'], 402);
        }

        $plan = $this->resolveActivePlan($request->user());
        if (!$request->user()?->isSuperAdmin() && $plan && is_array($plan->allowed_integrations) && count($plan->allowed_integrations) > 0) {
            $agent = Agent::where('device_id', $data['device_id'])->where('name', $name)->first();
            $agentIntegrations = $this->extractIntegrationsFromConfig($agent?->config);
            $violations = array_diff($agentIntegrations, $plan->allowed_integrations);
            if (!empty($violations)) {
                return response()->json([
                    'detail' => 'Selected integrations are not allowed for this plan.',
                    'blocked' => array_values($violations),
                ], 403);
            }
        }

        $encodedName = $this->encodeAgentName($name);
        $response = Http::withOptions(['stream' => true, 'timeout' => 120])->post(
            $this->baseUrl() . "/agents/{$encodedName}/run",
            $data
        );
        if ($response->status() === 404 && $this->ensureBuilderAgent($data['device_id'], $name)) {
            $response = Http::withOptions(['stream' => true, 'timeout' => 120])->post(
                $this->baseUrl() . "/agents/{$encodedName}/run",
                $data
            );
        }

        if (!$response->successful()) {
            return response()->json($response->json(), $response->status());
        }

        $tokenUsage = $response->header('X-Token-Usage-Text');
        $tokenUsageInput = $response->header('X-Token-Usage-Input');
        $tokenUsageOutput = $response->header('X-Token-Usage-Output');
        $psr = $response->toPsrResponse();
        $contentType = strtolower($psr->getHeaderLine('Content-Type'));

        return response()->stream(function () use ($psr, $contentType, $tokenUsage, $tokenUsageInput, $tokenUsageOutput, $request, $data, $encodedName) {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }

            $body = $psr->getBody();
            $buffer = '';
            $streamUsage = null;
            $streamInputUsage = null;
            $streamOutputUsage = null;
            $streamedOutput = '';
            $pendingDone = null;
            $sentChunks = false;

            if (str_contains($contentType, 'text/event-stream')) {
                while (!$body->eof()) {
                    $chunk = $body->read(2048);
                    if ($chunk === '') {
                        usleep(10000);
                        continue;
                    }
                    $buffer .= $chunk;
                    $buffer = str_replace("\r\n", "\n", $buffer);
                    while (($pos = strpos($buffer, "\n\n")) !== false) {
                        $packet = substr($buffer, 0, $pos);
                        $buffer = substr($buffer, $pos + 2);
                        $lines = explode("\n", $packet);
                        $dataLines = [];
                        foreach ($lines as $line) {
                            if (!str_starts_with($line, 'data:')) {
                                continue;
                            }
                            $dataLines[] = trim(substr($line, 5));
                        }
                        $payload = trim(implode("\n", $dataLines));
                        if ($payload === '') {
                            continue;
                        }
                        if ($payload === '[DONE]') {
                            echo "data: [DONE]\n\n";
                            flush();
                            continue;
                        }
                        $decoded = json_decode($payload, true);
                        if (is_array($decoded)) {
                            if (isset($decoded['delta']) && is_string($decoded['delta'])) {
                                $streamedOutput .= $decoded['delta'];
                                $sentChunks = true;
                            } elseif (isset($decoded['token']) && is_string($decoded['token'])) {
                                $streamedOutput .= $decoded['token'];
                                $sentChunks = true;
                            } elseif (isset($decoded['text']) && is_string($decoded['text'])) {
                                $streamedOutput .= $decoded['text'];
                                $sentChunks = true;
                            } elseif (isset($decoded['output']) && is_string($decoded['output'])) {
                                $streamedOutput = $decoded['output'];
                                $sentChunks = true;
                            }

                            if (isset($decoded['usage'])) {
                                $streamUsage = (string) $decoded['usage'];
                            }
                            if (isset($decoded['input_usage'])) {
                                $streamInputUsage = (string) $decoded['input_usage'];
                            }
                            if (isset($decoded['output_usage'])) {
                                $streamOutputUsage = (string) $decoded['output_usage'];
                            }

                            if (!empty($decoded['done'])) {
                                $pendingDone = $decoded;
                                continue;
                            }
                        }
                        echo "data: {$payload}\n\n";
                        flush();
                    }
                }

                $finalOutput = '';
                if (is_array($pendingDone) && isset($pendingDone['output'])) {
                    $finalOutput = trim((string) $pendingDone['output']);
                }
                if ($finalOutput === '' && $streamedOutput !== '') {
                    $finalOutput = trim($streamedOutput);
                }

                $fallbackUsage = null;
                $fallbackInputUsage = null;
                $fallbackOutputUsage = null;
                if ($finalOutput === '' || $finalOutput === 'No response.') {
                    $fallbackData = $data;
                    unset($fallbackData['stream']);
                    $fallbackResponse = Http::timeout(120)->post(
                        $this->baseUrl() . "/agents/{$encodedName}/run",
                        $fallbackData
                    );
                    if ($fallbackResponse->successful()) {
                        $fallbackPayload = $fallbackResponse->json();
                        $finalOutput = is_array($fallbackPayload) && isset($fallbackPayload['output'])
                            ? trim((string) $fallbackPayload['output'])
                            : '';
                        $fallbackUsage = $fallbackResponse->header('X-Token-Usage-Text');
                        $fallbackInputUsage = $fallbackResponse->header('X-Token-Usage-Input');
                        $fallbackOutputUsage = $fallbackResponse->header('X-Token-Usage-Output');
                    }
                }

                if ($finalOutput !== '') {
                    if (!$sentChunks) {
                        $parts = preg_split('/(\\s+)/u', $finalOutput, -1, PREG_SPLIT_DELIM_CAPTURE);
                        foreach ($parts as $part) {
                            if ($part === '') {
                                continue;
                            }
                            $dataPacket = json_encode(['delta' => $part], JSON_UNESCAPED_UNICODE);
                            echo "data: {$dataPacket}\n\n";
                            flush();
                        }
                    }
                    $donePayload = [
                        'done' => true,
                        'output' => $finalOutput,
                    ];
                    if ($fallbackUsage ?: $streamUsage ?: $tokenUsage) {
                        $donePayload['usage'] = (int) ($fallbackUsage ?: $streamUsage ?: $tokenUsage);
                    }
                    if ($fallbackInputUsage ?: $streamInputUsage) {
                        $donePayload['input_usage'] = (int) ($fallbackInputUsage ?: $streamInputUsage);
                    }
                    if ($fallbackOutputUsage ?: $streamOutputUsage) {
                        $donePayload['output_usage'] = (int) ($fallbackOutputUsage ?: $streamOutputUsage);
                    }
                    $donePacket = json_encode($donePayload, JSON_UNESCAPED_UNICODE);
                    echo "data: {$donePacket}\n\n";
                    flush();
                } elseif ($pendingDone !== null) {
                    $donePacket = json_encode($pendingDone, JSON_UNESCAPED_UNICODE);
                    echo "data: {$donePacket}\n\n";
                    flush();
                } else {
                    $donePacket = json_encode(['done' => true, 'output' => 'No response.'], JSON_UNESCAPED_UNICODE);
                    echo "data: {$donePacket}\n\n";
                    flush();
                }

                $this->applyTokenUsage(
                    $request,
                    $fallbackUsage ?: $streamUsage ?: $tokenUsage,
                    'text',
                    $fallbackInputUsage ?: $streamInputUsage,
                    $fallbackOutputUsage ?: $streamOutputUsage
                );
                return;
            }

            while (!$body->eof()) {
                $chunk = $body->read(4096);
                if ($chunk === '') {
                    usleep(10000);
                    continue;
                }
                $buffer .= $chunk;
            }

            $payload = json_decode($buffer, true);
            $output = is_array($payload) && isset($payload['output'])
                ? (string) $payload['output']
                : (string) $buffer;

            if ($output === '') {
                $output = 'No response.';
            }

            $parts = preg_split('/(\\s+)/u', $output, -1, PREG_SPLIT_DELIM_CAPTURE);
            foreach ($parts as $part) {
                if ($part === '') {
                    continue;
                }
                $data = json_encode(['delta' => $part], JSON_UNESCAPED_UNICODE);
                echo "data: {$data}\n\n";
                flush();
            }

            $final = json_encode(['done' => true, 'output' => $output], JSON_UNESCAPED_UNICODE);
            echo "data: {$final}\n\n";
            flush();

            $this->applyTokenUsage($request, $tokenUsage, 'text', $tokenUsageInput, $tokenUsageOutput);
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function applyUsage(Request $request): JsonResponse
    {
        $data = $request->validate([
            'usage' => ['nullable', 'integer', 'min:0'],
            'input_usage' => ['nullable', 'integer', 'min:0'],
            'output_usage' => ['nullable', 'integer', 'min:0'],
            'kind' => ['nullable', 'string', 'in:text,audio'],
            'integration_id' => ['nullable', 'string'],
            'integrationId' => ['nullable', 'string'],
        ]);

        $kind = ($data['kind'] ?? 'text') === 'audio' ? 'audio' : 'text';
        $usage = isset($data['usage']) ? (string) $data['usage'] : null;
        $inputUsage = isset($data['input_usage']) ? (string) $data['input_usage'] : null;
        $outputUsage = isset($data['output_usage']) ? (string) $data['output_usage'] : null;

        $this->applyTokenUsage($request, $usage, $kind, $inputUsage, $outputUsage);

        return response()->json(['status' => 'ok']);
    }

    public function transcribe(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file'],
            'language' => ['nullable', 'string', 'max:20'],
        ]);

        $request->merge(['integration_id' => 'whisper-1']);

        if (
            !$request->user()?->isSuperAdmin()
            && !$this->billing->useBalance(
                $request->user(),
                0,
                'audio',
                null,
                $this->resolveBillingDeviceId($request)
            )
        ) {
            return response()->json(['detail' => 'Insufficient balance. Please recharge.'], 402);
        }

        $file = $request->file('file');

        $payload = [];
        $lang = $this->resolveSttLanguage($request);
        if ($lang !== null) {
            $payload['language'] = $lang;
        }

        $response = Http::asMultipart()
            ->attach(
                'file',
                fopen($file->getRealPath(), 'r'),
                $file->getClientOriginalName()
            )
            ->post($this->baseUrl() . '/speech/transcribe', $payload);

        $this->applyTokenUsage(
            $request,
            $response->header('X-Token-Usage-Audio'),
            'audio',
            $response->header('X-Token-Usage-Input'),
            $response->header('X-Token-Usage-Output')
        );

        $contentType = (string) $response->header('Content-Type', '');
        if (str_contains($contentType, 'application/json')) {
            return response(
                $response->body(),
                $response->status(),
                ['Content-Type' => 'application/json; charset=utf-8']
            );
        }

        return response($response->body(), $response->status())
            ->header('Content-Type', $contentType ?: 'text/plain; charset=utf-8');
    }

    private function resolveSttLanguage(Request $request): ?string
    {
        $explicit = $this->normalizeSttLanguage((string) $request->input('language', ''));
        if ($explicit !== '' && $explicit !== 'auto') {
            return $explicit;
        }

        $device = $this->resolveDeviceForSttLanguage($request);
        if (!$device) {
            return null;
        }

        $config = (array) optional($device->defaultAgent)->config;
        $candidates = [
            $config['stt_language'] ?? null,
            $config['speech_language'] ?? null,
            $config['input_language'] ?? null,
            $config['language'] ?? null,
        ];
        foreach ($candidates as $candidate) {
            $value = $this->normalizeSttLanguage((string) ($candidate ?? ''));
            if ($value !== '' && $value !== 'auto' && $value !== 'detect' && $value !== 'auto-detect') {
                return $value;
            }
        }

        return null;
    }

    private function normalizeSttLanguage(string $value): string
    {
        $raw = trim($value);
        if ($raw === '') {
            return '';
        }

        $lower = mb_strtolower($raw, 'UTF-8');
        $map = [
            'arabic' => 'ar',
            'العربية' => 'ar',
            'عربي' => 'ar',
            'english' => 'en',
            'inglish' => 'en',
            'الانجليزية' => 'en',
            'الإنجليزية' => 'en',
            'انجليزي' => 'en',
            'إنجليزي' => 'en',
            'english (us)' => 'en',
            'english (uk)' => 'en',
            'french' => 'fr',
            'français' => 'fr',
            'الفرنسية' => 'fr',
            'spanish' => 'es',
            'español' => 'es',
            'الاسبانية' => 'es',
            'الإسبانية' => 'es',
            'german' => 'de',
            'deutsch' => 'de',
            'italian' => 'it',
            'italiano' => 'it',
            'turkish' => 'tr',
            'türkçe' => 'tr',
            'التركية' => 'tr',
            'russian' => 'ru',
            'русский' => 'ru',
            'portuguese' => 'pt',
            'português' => 'pt',
            'hindi' => 'hi',
            'हिन्दी' => 'hi',
            'urdu' => 'ur',
            'اردو' => 'ur',
            'auto' => 'auto',
            'detect' => 'detect',
            'auto-detect' => 'auto-detect',
        ];

        if (isset($map[$lower])) {
            return $map[$lower];
        }

        // Keep already-valid language codes untouched: en / en-US / pt-BR, etc.
        if (preg_match('/^[a-z]{2,3}(?:-[a-z]{2})?$/i', $raw)) {
            return strtolower($raw);
        }

        return $lower;
    }

    private function resolveDeviceForSttLanguage(Request $request): ?Device
    {
        $queryById = function (int $id): ?Device {
            return Device::with('defaultAgent')->whereKey($id)->first();
        };

        $deviceId = (int) $request->input('device_id', 0);
        if ($deviceId > 0) {
            $device = $queryById($deviceId);
            if ($device) {
                return $device;
            }
        }

        $tokenCandidates = [
            trim((string) $request->header('X-Auth-Token', '')),
            trim((string) $request->input('auth_token', '')),
            trim((string) $request->query('auth_token', '')),
        ];
        foreach ($tokenCandidates as $token) {
            if ($token === '') {
                continue;
            }
            $device = Device::with('defaultAgent')->where('current_auth_token', $token)->first();
            if ($device) {
                return $device;
            }
        }

        $user = $request->user();
        if ($user) {
            $device = Device::with('defaultAgent')
                ->where('user_id', $user->id)
                ->whereNotNull('default_agent_id')
                ->orderByDesc('last_seen_at')
                ->orderByDesc('id')
                ->first();
            if ($device) {
                return $device;
            }
        }

        return null;
    }

    public function speak(Request $request)
    {
        $data = $request->validate([
            'text' => ['required', 'string'],
            'voice' => ['nullable', 'string'],
        ]);

        if (
            !$request->user()?->isSuperAdmin()
            && !$this->billing->useBalance(
                $request->user(),
                0,
                'audio',
                null,
                $this->resolveBillingDeviceId($request)
            )
        ) {
            return response()->json(['detail' => 'Insufficient balance. Please recharge.'], 402);
        }

        $response = Http::post($this->baseUrl() . '/speech/speak', $data);
        if (in_array($response->status(), [404, 405], true)) {
            $fallbackBase = $this->fallbackBaseUrl();
            if ($fallbackBase) {
                $response = Http::post($fallbackBase . '/speech/speak', $data);
            }
        }

        $this->applyTokenUsage($request, $response->header('X-Token-Usage-Audio'), 'audio');

        return response($response->body(), $response->status())
            ->header('Content-Type', $response->header('Content-Type', 'audio/mpeg'));
    }

    public function speakPublic(Request $request)
    {
        $user = $this->resolveUserFromRequest($request);
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        auth()->setUser($user);

        return $this->speak($request);
    }

    public function realtimeAudioStreamPublic(Request $request, string $stream)
    {
        $stream = trim($stream);
        if ($stream === '' || !preg_match('/^[a-f0-9]{32}$/i', $stream)) {
            return response()->json(['message' => 'audio stream not found'], 404);
        }

        $target = $this->baseUrl() . '/realtime/audio-stream/' . rawurlencode($stream) . '.wav';

        try {
            $response = Http::withOptions([
                'stream' => true,
                'http_errors' => false,
            ])
                ->connectTimeout(3)
                ->timeout(0)
                ->get($target);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'audio stream unavailable',
                'error' => $e->getMessage(),
            ], 502);
        }

        if (!$response->successful()) {
            $body = '';
            try {
                $body = (string) $response->body();
            } catch (\Throwable) {
            }

            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                return response()->json($decoded, $response->status());
            }

            return response()->json([
                'message' => 'audio stream not found',
            ], $response->status() ?: 404);
        }

        $psr = $response->toPsrResponse();
        $streamBody = $psr->getBody();
        $contentType = $response->header('Content-Type', 'audio/wav');

        return new StreamedResponse(
            function () use ($streamBody) {
                while (!$streamBody->eof()) {
                    echo $streamBody->read(8192);
                    if (function_exists('ob_flush')) {
                        @ob_flush();
                    }
                    flush();
                }
            },
            200,
            [
                'Content-Type' => $contentType,
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                'Pragma' => 'no-cache',
                'X-Accel-Buffering' => 'no',
            ]
        );
    }

    private function resolveUserFromRequest(Request $request): ?User
    {
        $token = $request->bearerToken()
            ?: $request->input('auth_token')
            ?: $request->query('auth_token');

        if (!$token) {
            return null;
        }

        $user = User::where('embed_token', $token)->first();
        if ($user) {
            if (!$request->has('device_id')) {
                $legacyDeviceId = $user->devices()->orderBy('id')->value('id');
                if ($legacyDeviceId) {
                    $request->merge(['device_id' => (int) $legacyDeviceId]);
                }
            }
            return $user;
        }

        $device = Device::where('embed_token', $token)->first();
        if ($device) {
            if (!$request->has('device_id')) {
                $request->merge(['device_id' => $device->id]);
            }
            return $device->user;
        }

        $personal = PersonalAccessToken::findToken($token);
        if (!$personal) {
            return null;
        }

        $tokenable = $personal->tokenable;
        return $tokenable instanceof User ? $tokenable : null;
    }

    private function ensureBalance(Request $request): TokenBalance
    {
        return $this->billing->ensureBalance($request->user(), $this->resolveBillingDeviceId($request));
    }

    private function applyTokenUsage(
        Request $request,
        ?string $usageHeader,
        string $kind,
        ?string $inputUsageHeader = null,
        ?string $outputUsageHeader = null
    ): void {
        $inputUsage = (int) ($inputUsageHeader ?? 0);
        $outputUsage = (int) ($outputUsageHeader ?? 0);
        $usage = (int) ($usageHeader ?? 0);
        if ($inputUsage <= 0 && $outputUsage <= 0 && $usage <= 0) {
            return;
        }
        $cost = $this->resolveCostForUsageDetailed($request, $kind, $usage, $inputUsage, $outputUsage);
        $reason = $kind === 'text' ? 'text' : 'audio';
        $this->billing->useBalance(
            $request->user(),
            $cost,
            $reason,
            $this->resolveIntegrationId($request, $kind),
            $this->resolveBillingDeviceId($request)
        );
    }

    private function resolveBillingDeviceId(Request $request): ?int
    {
        $candidate = $request->input('device_id') ?? $request->query('device_id');
        if (!is_numeric($candidate)) {
            return null;
        }
        $deviceId = (int) $candidate;
        if ($deviceId <= 0) {
            return null;
        }
        return $deviceId;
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

    private function resolveIntegrationId(Request $request, ?string $kind = null): ?string
    {
        $integration = $request->header('X-Integration-Id');
        if (is_string($integration) && $integration !== '') {
            return $integration;
        }
        $integration = $request->input('integration_id')
            ?? $request->input('integrationId')
            ?? $request->query('integration_id')
            ?? $request->query('integrationId');
        if (is_string($integration) && $integration !== '') {
            return $integration;
        }
        if ($kind === 'audio') {
            return 'ai-audio';
        }
        return 'ai-text';
    }

    private function bcAvailable(): bool
    {
        return function_exists('bcmul');
    }

    private function bcMul(string $left, int $right): string
    {
        if ($this->bcAvailable()) {
            return bcmul($left, (string) $right, 18);
        }
        return (string) ((float) $left * $right);
    }

    private function bcAdd(string $left, string $right): string
    {
        if ($this->bcAvailable()) {
            return bcadd($left, $right, 18);
        }
        return (string) ((float) $left + (float) $right);
    }

    private function bcCmp(string $left, string $right): int
    {
        if ($this->bcAvailable()) {
            return bccomp($left, $right, 18);
        }
        return ((float) $left) <=> ((float) $right);
    }

    private function resolveCostForUsage(Request $request, string $kind, int $usage): string
    {
        $integrationId = $this->resolveIntegrationId($request, $kind);
        if (!$integrationId) {
            return '0';
        }
        $plan = $request->user()->subscription?->plan;
        if (!$plan || !is_array($plan->integration_costs)) {
            return '0';
        }
        $entry = $plan->integration_costs[$integrationId] ?? null;
        if ($entry === null && in_array($integrationId, ['ai-text', 'ai-audio'], true)) {
            $entry = $plan->integration_costs['ai'] ?? null;
        }
        if (is_numeric($entry)) {
            return $this->bcMul((string) $entry, max($usage, 1));
        }
        if (is_array($entry)) {
            if (($entry['no_balance'] ?? false) === true) {
                return '0';
            }
            $durationMinutes = $this->resolveDurationMinutes($request);
            if (($entry['per_minute'] ?? false) === true && $durationMinutes !== null) {
                $rate = '0';
                if (isset($entry['output']) && is_numeric($entry['output'])) {
                    $rate = (string) $entry['output'];
                } elseif (isset($entry[$kind]) && is_numeric($entry[$kind])) {
                    $rate = (string) $entry[$kind];
                } elseif (isset($entry['input']) && is_numeric($entry['input'])) {
                    $rate = (string) $entry['input'];
                }
                return $this->bcMul($rate, max($durationMinutes, 1));
            }
            $rate = '0';
            if (isset($entry['output']) && is_numeric($entry['output'])) {
                $rate = (string) $entry['output'];
            } elseif (isset($entry[$kind]) && is_numeric($entry[$kind])) {
                $rate = (string) $entry[$kind];
            }
            return $this->bcMul($rate, max($usage, 1));
        }
        return '0';
    }

    private function resolveCostForUsageDetailed(
        Request $request,
        string $kind,
        int $usage,
        int $inputUsage,
        int $outputUsage
    ): string {
        $integrationId = $this->resolveIntegrationId($request, $kind);
        if (!$integrationId) {
            return '0';
        }
        $plan = $request->user()->subscription?->plan;
        if (!$plan || !is_array($plan->integration_costs)) {
            return '0';
        }
        $entry = $plan->integration_costs[$integrationId] ?? null;
        if ($entry === null && in_array($integrationId, ['ai-text', 'ai-audio'], true)) {
            $entry = $plan->integration_costs['ai'] ?? null;
        }
        if (is_numeric($entry)) {
            return $this->bcMul((string) $entry, max($usage, 1));
        }
        if (is_array($entry)) {
            if (($entry['no_balance'] ?? false) === true) {
                return '0';
            }
            $durationMinutes = $this->resolveDurationMinutes($request);
            if (($entry['per_minute'] ?? false) === true && $durationMinutes !== null) {
                $rate = '0';
                if (isset($entry['output']) && is_numeric($entry['output'])) {
                    $rate = (string) $entry['output'];
                } elseif (isset($entry[$kind]) && is_numeric($entry[$kind])) {
                    $rate = (string) $entry[$kind];
                } elseif (isset($entry['input']) && is_numeric($entry['input'])) {
                    $rate = (string) $entry['input'];
                }
                return $this->bcMul($rate, max($durationMinutes, 1));
            }
            $inputRate = isset($entry['input']) && is_numeric($entry['input']) ? (string) $entry['input'] : '0';
            $outputRate = isset($entry['output']) && is_numeric($entry['output']) ? (string) $entry['output'] : '0';
            $inputCount = max($inputUsage, 0);
            $outputCount = max($outputUsage, 0);
            $total = $this->bcAdd($this->bcMul($inputRate, $inputCount), $this->bcMul($outputRate, $outputCount));
            if ($this->bcCmp($total, '0') === 1) {
                return $total;
            }
        }
        return $this->resolveCostForUsage($request, $kind, $usage);
    }

    private function resolveDurationMinutes(Request $request): ?int
    {
        $durationMs = $request->input('duration_ms')
            ?? $request->input('duration')
            ?? $request->header('X-Audio-Duration-Ms');
        if ($durationMs === null || $durationMs === '') {
            return null;
        }
        if (!is_numeric($durationMs)) {
            return null;
        }
        $ms = (float) $durationMs;
        if ($ms <= 0) {
            return null;
        }
        $minutes = (int) ceil($ms / 60000);
        return max($minutes, 1);
    }
}
