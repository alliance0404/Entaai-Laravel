<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeviceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $devices = $request->user()->devices()->latest()->get();

        return response()->json($devices);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'platform' => ['nullable', 'string', 'max:255'],
            'device_identifier' => ['nullable', 'string', 'max:255'],
            'force_new' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();
        $identifier = $data['device_identifier'] ?? null;
        $name = $data['name'] ?? null;
        $platform = $data['platform'] ?? null;
        $forceNew = (bool) ($data['force_new'] ?? false);

        if ($forceNew && !$user->isSuperAdmin()) {
            return response()->json([
                'detail' => 'Only admin can assign additional devices.',
            ], 403);
        }

        if ($identifier && !$forceNew) {
            $device = Device::where('user_id', $user->id)
                ->where('device_identifier', $identifier)
                ->first();
            if ($device) {
                $device->fill([
                    'name' => $name ?? $device->name,
                    'platform' => $platform ?? $device->platform,
                    'last_seen_at' => now(),
                ])->save();

                return response()->json([
                    'device' => $device,
                    'created' => false,
                ]);
            }
        }

        $existing = $user->devices()->orderBy('id')->first();
        if ($existing && !$forceNew) {
            $existing->fill([
                'name' => $name ?? $existing->name,
                'platform' => $platform ?? $existing->platform,
                'device_identifier' => $existing->device_identifier ?: $identifier,
                'last_seen_at' => now(),
            ])->save();

            return response()->json([
                'device' => $existing,
                'created' => false,
            ]);
        }

        $nextIndex = (int) $user->devices()->count() + 1;
        $device = Device::create([
            'user_id' => $user->id,
            'name' => $name ?? "Device {$nextIndex}",
            'platform' => $platform ?? null,
            'device_identifier' => $identifier ?: null,
            'last_seen_at' => now(),
        ]);

        return response()->json([
            'device' => $device,
            'created' => true,
        ], 201);
    }
}
