<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Support\AgentNameNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class AgentController extends Controller
{
    private function hasActiveSubscription(Request $request): bool
    {
        $subscription = $request->user()?->subscription;
        return $subscription
            && $subscription->status === 'active'
            && (!$subscription->ends_at || $subscription->ends_at->isFuture());
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $deviceId = $request->query('device_id');

        if ($deviceId) {
            $device = $user->devices()->whereKey($deviceId)->first();
            if ($device) {
                return response()->json($device->agents()->latest()->get());
            }
        }

        $agents = Agent::query()
            ->whereIn('device_id', $user->devices()->pluck('id'))
            ->latest()
            ->get();

        return response()->json($agents);
    }

    public function store(Request $request): JsonResponse
    {
        if (!$this->hasActiveSubscription($request)) {
            return response()->json(['detail' => 'Active subscription required.'], 403);
        }

        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'config' => ['nullable', 'array'],
        ]);
        $device = $request->user()->devices()->whereKey($data['device_id'])->firstOrFail();

        $normalizedName = AgentNameNormalizer::normalize((string) ($data['name'] ?? ''));
        if ($normalizedName === '') {
            return response()->json(['detail' => 'Assistant name is required.'], 422);
        }

        $agent = Agent::updateOrCreate(
            ['device_id' => $device->id, 'name' => $normalizedName],
            [
                'description' => $data['description'] ?? null,
                'config' => $data['config'] ?? null,
            ]
        );

        return response()->json(['agent' => $agent], 201);
    }

    public function update(Request $request, Agent $agent): JsonResponse
    {
        if (!$this->hasActiveSubscription($request)) {
            return response()->json(['detail' => 'Active subscription required.'], 403);
        }

        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'config' => ['nullable', 'array'],
        ]);

        $device = $request->user()->devices()->whereKey($data['device_id'])->firstOrFail();
        if ($agent->device_id !== $device->id) {
            abort(404);
        }

        $newName = AgentNameNormalizer::normalize((string) ($data['name'] ?? ''));
        if ($newName === '') {
            return response()->json(['detail' => 'Assistant name is required.'], 422);
        }

        $nameTaken = Agent::where('device_id', $device->id)
            ->where('name', $newName)
            ->where('id', '!=', $agent->id)
            ->exists();
        if ($nameTaken) {
            return response()->json(['detail' => 'Assistant name already exists.'], 409);
        }

        if ($agent->name !== $newName) {
            $proxyResponse = Http::asForm()->post(
                rtrim(config('services.ai_builder.url', 'http://localhost:8000'), '/')
                . "/agents/" . rawurlencode($agent->name) . "/rename",
                [
                    'device_id' => $device->id,
                    'new_name' => $newName,
                ]
            );

            if (!$proxyResponse->successful()) {
                $detail = $proxyResponse->json('detail') ?? 'Unable to rename agent.';
                return response()->json(['detail' => $detail], $proxyResponse->status());
            }
        }

        $updates = ['name' => $newName];
        if (array_key_exists('description', $data)) {
            $updates['description'] = $data['description'];
        }
        if (array_key_exists('config', $data)) {
            $updates['config'] = $data['config'];
        }

        $agent->update($updates);

        return response()->json(['agent' => $agent]);
    }

    public function destroy(Request $request, string $name): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $plan = $request->user()?->subscription?->plan;
        if ($plan && ($plan->is_free || $plan->is_default)) {
            return response()->json(['detail' => 'Deleting agents is not available on the free plan.'], 403);
        }

        $device = $request->user()->devices()->whereKey($data['device_id'])->firstOrFail();
        $normalizedName = AgentNameNormalizer::normalize($name);
        $agent = Agent::where('device_id', $device->id)
            ->whereIn('name', array_values(array_unique([$name, $normalizedName])))
            ->firstOrFail();

        $agent->chatMessages()->delete();
        $agent->delete();

        $proxyResponse = Http::delete(
            rtrim(config('services.ai_builder.url', 'http://localhost:8000'), '/')
            . "/agents/" . rawurlencode($agent->name) . "?device_id={$device->id}"
        );

        if (!$proxyResponse->successful()) {
            return response()->json([
                'detail' => 'Deleted from database but failed to remove agent files.',
            ], 502);
        }

        return response()->json(['status' => 'deleted']);
    }
}
