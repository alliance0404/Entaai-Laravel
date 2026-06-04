<?php

namespace App\Services;

use App\Models\Agent;
use Illuminate\Support\Facades\Http;

class AgentBehaviorLearningService
{
    public function normalizeBehaviorLine(string $text): string
    {
        $clean = trim($text);
        if ($clean === '') {
            return '';
        }
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;
        return trim($clean, " \t\n\r\0\x0B-•");
    }

    public function appendBehaviorForAgent(Agent $agent, string $input): array
    {
        $line = $this->normalizeBehaviorLine($input);
        if ($line === '') {
            return ['ok' => false, 'updated' => false, 'detail' => 'Empty behavior input.'];
        }

        $config = is_array($agent->config) ? $agent->config : [];
        $existingBehavior = trim((string) ($config['behavior'] ?? ''));

        // Avoid duplicate behavior lines.
        $existingLines = preg_split('/\r\n|\r|\n/u', $existingBehavior) ?: [];
        foreach ($existingLines as $existingLine) {
            $normalizedExisting = $this->normalizeBehaviorLine((string) $existingLine);
            if ($normalizedExisting !== '' && mb_strtolower($normalizedExisting) === mb_strtolower($line)) {
                return [
                    'ok' => true,
                    'updated' => false,
                    'behavior' => $existingBehavior,
                    'line' => $line,
                    'detail' => 'Behavior line already exists.',
                ];
            }
        }

        $appendedLine = '- ' . $line;
        $newBehavior = trim($existingBehavior === '' ? $appendedLine : ($existingBehavior . "\n" . $appendedLine));

        $payload = [
            'device_id' => $agent->device_id,
            'behavior' => $newBehavior,
        ];

        $baseUrl = rtrim(config('services.ai_builder.url', 'http://localhost:8000'), '/');
        $encodedName = rawurlencode((string) $agent->name);
        $response = Http::asForm()
            ->retry(2, 200, throw: false)
            ->connectTimeout(3)
            ->timeout(60)
            ->put($baseUrl . "/agents/{$encodedName}", $payload);

        if (!$response->successful()) {
            return [
                'ok' => false,
                'updated' => false,
                'status' => $response->status(),
                'body' => $response->json(),
                'detail' => 'Failed to update behavior in builder.',
            ];
        }

        $config['behavior'] = $newBehavior;
        $agent->config = $config;
        $agent->save();

        return [
            'ok' => true,
            'updated' => true,
            'behavior' => $newBehavior,
            'line' => $line,
            'status' => $response->status(),
        ];
    }
}
