<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminAgentController extends Controller
{
    public function index(): JsonResponse
    {
        $agents = Agent::query()
            ->with(['device.user:id,name,email,role'])
            ->orderByDesc('id')
            ->get();

        return response()->json($agents);
    }

    public function destroy(Agent $agent): JsonResponse
    {
        $agent->delete();

        return response()->json(['status' => 'ok']);
    }

    public function update(Request $request, Agent $agent): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'device_id' => ['sometimes', 'integer', 'exists:devices,id'],
            'config' => ['sometimes', 'array'],
            'config.wake_word' => ['sometimes', 'nullable', 'string', 'max:255'],
            'config.quick_mode' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('config', $data)) {
            $incomingConfig = is_array($data['config']) ? $data['config'] : [];
            $currentConfig = is_array($agent->config) ? $agent->config : [];
            $normalizedWakeWord = trim((string) ($incomingConfig['wake_word'] ?? ''));
            $incomingConfig['wake_word'] = $normalizedWakeWord !== '' ? $normalizedWakeWord : 'enta';
            $data['config'] = array_merge($currentConfig, $incomingConfig);
        }

        $agent->fill($data)->save();

        return response()->json(['agent' => $agent]);
    }
}
