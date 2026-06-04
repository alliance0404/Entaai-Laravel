<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceIntegration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HotelsTaskAccountingIntegrationController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $integration = DeviceIntegration::where('device_id', $device->id)
            ->where('provider', 'hotels_task_accounting')
            ->first();

        return response()->json([
            'connected' => (bool) $integration,
            'base_url' => $integration?->metadata['base_url'] ?? null,
            'db' => $integration?->metadata['db'] ?? null,
        ]);
    }

    public function connect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'base_url' => ['required', 'string'],
            'db' => ['required', 'string'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $baseUrl = rtrim($data['base_url'], '/');

        DeviceIntegration::updateOrCreate(
            ['device_id' => $device->id, 'provider' => 'hotels_task_accounting'],
            [
                'metadata' => [
                    'base_url' => $baseUrl,
                    'db' => $data['db'],
                ],
            ]
        );

        return response()->json([
            'status' => 'connected',
            'base_url' => $baseUrl,
            'db' => $data['db'],
        ]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        DeviceIntegration::where('device_id', $device->id)
            ->where('provider', 'hotels_task_accounting')
            ->delete();

        return response()->json(['status' => 'disconnected']);
    }

    private function resolveDevice(Request $request, int $deviceId): Device
    {
        return $request->user()->devices()->whereKey($deviceId)->firstOrFail();
    }
}
