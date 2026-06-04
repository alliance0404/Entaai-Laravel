<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\TokenBalance;
use App\Models\TokenTransaction;
use App\Services\Billing\BillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class MobileDeviceController extends Controller
{
    public function __construct(private readonly BillingService $billing)
    {
    }

    private function ensureDeviceOwner(Request $request, Device $device): ?JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['detail' => 'Unauthenticated.'], Response::HTTP_UNAUTHORIZED);
        }

        if ((int) $device->user_id !== (int) $user->id) {
            return response()->json(['detail' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    private function ensureDeviceOwnerOrSuperAdmin(Request $request, Device $device): ?JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['detail' => 'Unauthenticated.'], Response::HTTP_UNAUTHORIZED);
        }

        if ((int) $device->user_id !== (int) $user->id && !$user->isSuperAdmin()) {
            return response()->json(['detail' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    public function getDeviceAccessStatus(Request $request, Device $device): JsonResponse
    {
        if ($resp = $this->ensureDeviceOwnerOrSuperAdmin($request, $device)) {
            return $resp;
        }

        return response()->json([
            'device_id' => $device->id,
            'owner_enabled' => (bool) $device->owner_enabled,
            'admin_enabled' => (bool) $device->admin_enabled,
        ]);
    }

    public function setDeviceAccessStatus(Request $request, Device $device): JsonResponse
    {
        if ($resp = $this->ensureDeviceOwnerOrSuperAdmin($request, $device)) {
            return $resp;
        }

        $data = $request->validate([
            'owner_enabled' => ['sometimes', 'boolean'],
            'admin_enabled' => ['sometimes', 'boolean'],
        ]);

        if (empty($data)) {
            return response()->json([
                'message' => 'At least one of owner_enabled or admin_enabled is required.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $device->fill($data)->save();

        return response()->json([
            'device_id' => $device->id,
            'owner_enabled' => (bool) $device->owner_enabled,
            'admin_enabled' => (bool) $device->admin_enabled,
        ]);
    }

    public function getCurrentAuthToken(Request $request, Device $device): JsonResponse
    {
        if ($resp = $this->ensureDeviceOwner($request, $device)) {
            return $resp;
        }

        $token = $device->current_auth_token;
        if (!$token) {
            $token = Str::random(64);
            $device->update(['current_auth_token' => $token]);
        }

        return response()->json([
            'data' => ['token' => $token],
            'current_auth_token' => $token,
            'token' => $token,
            'auth_token' => $token,
        ]);
    }

    public function setCurrentAuthToken(Request $request, Device $device): JsonResponse
    {
        if ($resp = $this->ensureDeviceOwner($request, $device)) {
            return $resp;
        }

        $data = $request->validate([
            'current_auth_token' => ['required', 'string', 'max:255'],
        ]);

        $device->update([
            'current_auth_token' => $data['current_auth_token'],
            'last_seen_at' => now(),
        ]);

        return response()->json(['ok' => true]);
    }

    public function getDeviceIdByAuthToken(Request $request): JsonResponse
    {
        $token = $request->query('auth_token');
        if (!$token || !is_string($token)) {
            return response()->json(['detail' => 'auth_token is required.'], 400);
        }

        $device = Device::where('current_auth_token', $token)->first();
        if (!$device) {
            $device = Device::where('embed_token', $token)->first();
        }
        if (!$device) {
            return response()->json(['detail' => 'Device not found.'], 404);
        }

        return response()->json([
            'device_id' => $device->id,
            'id' => $device->id,
        ]);
    }

    public function getAssistantDevices(Request $request): JsonResponse
    {
        $user = $request->user();
        $devices = $user->devices()->with('agents')->latest()->get();
        $subscription = $user->subscription;

        $payload = $devices->map(function (Device $device) use ($user, $subscription) {
            $balance = $this->billing->ensureBalance($user, (int) $device->id);
            $isOnline = $device->last_seen_at && $device->last_seen_at->gt(now()->subMinutes(5));
            return [
                'id' => $device->id,
                'name' => $device->name,
                'model' => $device->platform,
                'status' => $isOnline ? 'online' : 'offline',
                'is_online' => $isOnline,
                'last_seen' => $device->last_seen_at?->toISOString(),
                'current_auth_token' => $device->current_auth_token,
                'subscription_status' => $subscription?->status ?? 'inactive',
                'usage' => [
                    'balance_sar' => $balance->balance_sar,
                ],
                'assistants' => $device->agents->map(function ($agent) use ($device) {
                    return [
                        'assistant_device_id' => $agent->id,
                        'assistant_auth_token' => $device->current_auth_token,
                        'assistant' => [
                            'id' => $agent->id,
                            'name' => $agent->name,
                        ],
                    ];
                })->values(),
            ];
        })->values();

        return response()->json(['devices' => $payload]);
    }

    public function getDefaultAgent(Request $request, Device $device): JsonResponse
    {
        $user = $request->user();
        $device = $user->devices()->whereKey($device->id)->firstOrFail();
        $agent = $device->defaultAgent;
        if (!$agent) {
            $agent = $device->agents()->inRandomOrder()->first();
        }

        return response()->json([
            'agent_id' => $agent?->id,
            'agent' => $agent ? [
                'id' => $agent->id,
                'name' => $agent->name,
            ] : null,
        ]);
    }

    public function setDefaultAgent(Request $request, Device $device): JsonResponse
    {
        $user = $request->user();
        $device = $user->devices()->whereKey($device->id)->firstOrFail();

        $data = $request->validate([
            'agent_id' => ['nullable', 'integer'],
        ]);

        $agentId = $data['agent_id'] ?? null;
        if ($agentId !== null) {
            $agent = $device->agents()->whereKey($agentId)->first();
            if (!$agent) {
                return response()->json(['detail' => 'Agent not found for this device.'], 404);
            }
        }

        $device->default_agent_id = $agentId;
        $device->save();

        return response()->json(['ok' => true, 'agent_id' => $agentId]);
    }

    public function createDeviceCommand(Request $request, Device $device): JsonResponse
    {
        $token = $this->extractDeviceToken($request);
        if (!$this->deviceTokenMatches($device, $token)) {
            return response()->json(['detail' => 'Unauthorized device token.'], 403);
        }

        $data = $request->validate([
            'type' => ['required', 'string', 'max:255'],
            'payload' => ['nullable', 'array'],
        ]);

        DeviceCommand::create([
            'device_id' => $device->id,
            'type' => $data['type'],
            'payload' => $data['payload'] ?? null,
            'status' => 'pending',
        ]);

        return response()->json(['ok' => true], 201);
    }

    public function pollDeviceCommands(Request $request, Device $device): JsonResponse
    {
        $token = $this->extractDeviceToken($request);
        if (!$this->deviceTokenMatches($device, $token)) {
            return response()->json(['detail' => 'Unauthorized device token.'], 403);
        }

        $data = $request->validate([
            'wait_ms' => ['sometimes', 'integer', 'min:0', 'max:30000'],
        ]);

        $waitMs = (int) ($data['wait_ms'] ?? 0);
        $pollSleepMs = 250;
        $deadline = microtime(true) + ($waitMs / 1000);
        $command = null;

        do {
            $command = DeviceCommand::where('device_id', $device->id)
                ->where('status', 'pending')
                ->orderBy('id')
                ->first();
            if ($command) {
                break;
            }
            if ($waitMs <= 0 || microtime(true) >= $deadline) {
                break;
            }
            usleep($pollSleepMs * 1000);
        } while (true);

        return response()->json([
            'command' => $command ? [
                'id' => $command->id,
                'type' => $command->type,
                'payload' => $command->payload,
                'status' => $command->status,
            ] : null,
        ]);
    }

    public function updateDeviceCommand(Request $request, DeviceCommand $command): JsonResponse
    {
        $token = $this->extractDeviceToken($request);
        if (!$this->deviceTokenMatches($command->device, $token)) {
            return response()->json(['detail' => 'Unauthorized device token.'], 403);
        }

        $data = $request->validate([
            'status' => ['required', 'string', 'in:executed,failed'],
            'failure_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $command->status = $data['status'];
        $command->failure_reason = $data['failure_reason'] ?? null;
        $command->executed_at = $data['status'] === 'executed' ? now() : null;
        $command->save();

        return response()->json(['ok' => true]);
    }

    public function getDeviceCommandState(Request $request, Device $device): JsonResponse
    {
        $token = $this->extractDeviceToken($request);
        if (!$this->deviceTokenMatches($device, $token)) {
            return response()->json(['detail' => 'Unauthorized device token.'], 403);
        }

        $latestMuteCommand = DeviceCommand::where('device_id', $device->id)
            ->whereIn('type', ['mute', 'unmute'])
            ->whereIn('status', ['pending', 'executed'])
            ->orderByDesc('id')
            ->first();

        $muted = false;
        if ($latestMuteCommand) {
            $muted = strtolower((string) $latestMuteCommand->type) === 'mute';
        }

        return response()->json([
            'device_id' => $device->id,
            'muted' => $muted,
            'source' => $latestMuteCommand ? [
                'id' => $latestMuteCommand->id,
                'type' => $latestMuteCommand->type,
                'status' => $latestMuteCommand->status,
                'executed_at' => $latestMuteCommand->executed_at?->toISOString(),
                'created_at' => $latestMuteCommand->created_at?->toISOString(),
            ] : null,
        ]);
    }

    public function tokenUsage(Request $request): JsonResponse
    {
        $device = $this->resolveDeviceFromToken($request);
        if (!$device) {
            return response()->json(['detail' => 'Unauthorized device token.'], 403);
        }

        $transactions = TokenTransaction::where('user_id', $device->user_id)
            ->latest()
            ->limit(200)
            ->get();
        $transactions = $transactions->filter(function (TokenTransaction $txn) use ($device) {
            $metadata = is_array($txn->metadata) ? $txn->metadata : [];
            $txnDeviceId = $metadata['device_id'] ?? null;
            if ($txnDeviceId === null) {
                return true;
            }
            return (int) $txnDeviceId === (int) $device->id;
        })->take(100);

        $payload = $transactions->map(function (TokenTransaction $txn) {
            $amount = (float) ($txn->balance_delta ?? 0);
            return [
                'action' => $txn->type,
                'type' => $txn->type,
                'tokens' => $amount,
                'amount' => $amount,
                'total' => $amount,
                'created_at' => $txn->created_at?->toISOString(),
                'timestamp' => $txn->created_at?->toISOString(),
            ];
        });

        return response()->json($payload);
    }

    public function entitlements(Request $request): JsonResponse
    {
        $deviceId = $request->input('device_id');
        $deviceId = is_numeric($deviceId) ? (int) $deviceId : null;
        if ($deviceId !== null && !$request->user()->devices()->whereKey($deviceId)->exists()) {
            $deviceId = null;
        }
        $balance = $this->billing->ensureBalance($request->user(), $deviceId);

        return response()->json([
            'balance_sar' => $balance->balance_sar,
            'device_id' => $deviceId,
        ]);
    }

    public function rechargeCredits(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'device_id' => ['nullable', 'integer'],
        ]);

        $deviceId = isset($data['device_id']) ? (int) $data['device_id'] : null;
        if ($deviceId !== null && !$request->user()->devices()->whereKey($deviceId)->exists()) {
            return response()->json(['detail' => 'Invalid device_id.'], 422);
        }
        $this->billing->applyRecharge($request->user(), (float) $data['amount'], 'mobile', $deviceId);

        return response()->json(['ok' => true]);
    }

    private function extractDeviceToken(Request $request): ?string
    {
        $token = $request->bearerToken();
        if ($token) {
            return $token;
        }

        $header = $request->header('X-Device-Token');
        if ($header) {
            return trim((string) $header);
        }
        $authHeader = $request->header('X-Auth-Token');
        if ($authHeader) {
            return trim((string) $authHeader);
        }

        $query = $request->query('auth_token');
        if (is_string($query) && trim($query) !== '') {
            return trim($query);
        }

        $input = $request->input('auth_token');
        if (is_string($input) && trim($input) !== '') {
            return trim($input);
        }

        return null;
    }

    private function deviceTokenMatches(Device $device, ?string $token): bool
    {
        if (!$token) {
            return false;
        }

        $current = (string) ($device->current_auth_token ?? '');
        if ($current !== '' && hash_equals($current, $token)) {
            return true;
        }

        $embed = (string) ($device->embed_token ?? '');
        if ($embed !== '' && hash_equals($embed, $token)) {
            return true;
        }

        return false;
    }

    private function resolveDeviceFromToken(Request $request): ?Device
    {
        $token = $this->extractDeviceToken($request);
        if (!$token) {
            return null;
        }

        return Device::query()
            ->where('current_auth_token', $token)
            ->orWhere('embed_token', $token)
            ->first();
    }
}
