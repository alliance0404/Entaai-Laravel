<?php

use App\Models\Agent;
use App\Support\AgentNameNormalizer;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Normalize names in-place to prevent filesystem mismatches (e.g., "موسي" vs "موسى").
        // If a conflict occurs (two agents normalize to the same name on the same device),
        // we keep the existing one and suffix the other with its ID to remain unique.
        Agent::query()
            ->orderBy('id')
            ->chunkById(200, function ($agents): void {
                foreach ($agents as $agent) {
                    $current = (string) ($agent->name ?? '');
                    $normalized = AgentNameNormalizer::normalize($current);
                    if ($normalized === '' || $normalized === $current) {
                        continue;
                    }

                    $exists = Agent::query()
                        ->where('device_id', $agent->device_id)
                        ->where('name', $normalized)
                        ->where('id', '!=', $agent->id)
                        ->exists();

                    $final = $exists ? ($normalized . '-' . $agent->id) : $normalized;
                    if ($final !== $current) {
                        Agent::query()->whereKey($agent->id)->update(['name' => $final]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Non-reversible.
    }
};

