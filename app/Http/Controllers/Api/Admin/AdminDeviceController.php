<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\User;
use App\Services\Billing\BillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AdminDeviceController extends Controller
{
    public function __construct(private readonly BillingService $billing)
    {
    }

    public function index(): JsonResponse
    {
        $devices = Device::query()
            ->with(['user:id,name,email,role'])
            ->orderByDesc('id')
            ->get();

        return response()->json($devices);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'name' => ['nullable', 'string', 'max:255'],
            'owner_enabled' => ['sometimes', 'boolean'],
            'admin_enabled' => ['sometimes', 'boolean'],
        ]);

        $generatedIdentifier = sprintf(
            'assigned-%d-%s',
            (int) $data['user_id'],
            Str::lower(Str::random(12))
        );

        $device = Device::create([
            'user_id' => $data['user_id'],
            'name' => $data['name'] ?? null,
            'platform' => 'assigned',
            'device_identifier' => $generatedIdentifier,
            'embed_token' => $this->generateUniqueEmbedToken(),
            'owner_enabled' => array_key_exists('owner_enabled', $data) ? (bool) $data['owner_enabled'] : true,
            'admin_enabled' => array_key_exists('admin_enabled', $data) ? (bool) $data['admin_enabled'] : true,
            'last_seen_at' => now(),
        ]);
        $user = $device->user()->first();
        if ($user) {
            $this->billing->ensureBalance($user, (int) $device->id);
        }

        return response()->json(['device' => $device], 201);
    }

    public function update(Request $request, Device $device): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'owner_enabled' => ['sometimes', 'boolean'],
            'admin_enabled' => ['sometimes', 'boolean'],
        ]);

        $device->fill($data)->save();

        return response()->json(['device' => $device]);
    }

    public function accessStatus(Device $device): JsonResponse
    {
        return response()->json([
            'device_id' => $device->id,
            'owner_enabled' => (bool) $device->owner_enabled,
            'admin_enabled' => (bool) $device->admin_enabled,
        ]);
    }

    public function updateAccessStatus(Request $request, Device $device): JsonResponse
    {
        $data = $request->validate([
            'owner_enabled' => ['sometimes', 'boolean'],
            'admin_enabled' => ['sometimes', 'boolean'],
        ]);

        if (empty($data)) {
            return response()->json([
                'message' => 'At least one of owner_enabled or admin_enabled is required.',
            ], 422);
        }

        $device->fill($data)->save();

        return response()->json([
            'device_id' => $device->id,
            'owner_enabled' => (bool) $device->owner_enabled,
            'admin_enabled' => (bool) $device->admin_enabled,
        ]);
    }

    public function destroy(Device $device): JsonResponse
    {
        $device->delete();

        return response()->json(['status' => 'ok']);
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
}
