<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AgentLearningModeController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $user = $request->user();
        $device = $user->devices()->whereKey($data['device_id'])->firstOrFail();
        $enabled = (bool) ($device->learning_mode ?? false);

        return response()->json([
            'enabled' => $enabled,
            'status' => $enabled ? 'enabled' : 'disabled',
            'device_id' => $device->id,
            'behavior_enabled' => (bool) ($device->behavior_learning_mode ?? false),
            'behavior_status' => ($device->behavior_learning_mode ?? false) ? 'enabled' : 'disabled',
        ]);
    }

    public function enable(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $user = $request->user();
        $device = $user->devices()->whereKey($data['device_id'])->firstOrFail();
        $device->learning_mode = true;
        $device->save();

        return response()->json([
            'status' => 'enabled',
            'enabled' => true,
            'device_id' => $device->id,
        ]);
    }

    public function disable(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $user = $request->user();
        $device = $user->devices()->whereKey($data['device_id'])->firstOrFail();
        $device->learning_mode = false;
        $device->save();

        return response()->json([
            'status' => 'disabled',
            'enabled' => false,
            'device_id' => $device->id,
        ]);
    }

    public function showBehavior(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $user = $request->user();
        $device = $user->devices()->whereKey($data['device_id'])->firstOrFail();
        $enabled = (bool) ($device->behavior_learning_mode ?? false);

        return response()->json([
            'enabled' => $enabled,
            'status' => $enabled ? 'enabled' : 'disabled',
            'device_id' => $device->id,
        ]);
    }

    public function enableBehavior(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $user = $request->user();
        $device = $user->devices()->whereKey($data['device_id'])->firstOrFail();
        $device->behavior_learning_mode = true;
        $device->save();

        return response()->json([
            'status' => 'enabled',
            'enabled' => true,
            'device_id' => $device->id,
        ]);
    }

    public function disableBehavior(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $user = $request->user();
        $device = $user->devices()->whereKey($data['device_id'])->firstOrFail();
        $device->behavior_learning_mode = false;
        $device->save();

        return response()->json([
            'status' => 'disabled',
            'enabled' => false,
            'device_id' => $device->id,
        ]);
    }
}
