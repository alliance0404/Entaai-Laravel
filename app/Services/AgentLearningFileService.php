<?php

namespace App\Services;

use App\Models\Agent;
use Illuminate\Support\Facades\Http;

class AgentLearningFileService
{
    public function rephrase(string $text): string
    {
        $clean = trim($text);
        if ($clean === '') {
            return '';
        }

        // Deterministic cleanup (no external LLM dependency here).
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;
        $clean = preg_replace('/\s+([،,.!?؛:])\s*/u', '$1 ', $clean) ?? $clean;

        return trim($clean);
    }

    public function buildKnowledgeFileContents(string $rawText, string $rephrasedText): string
    {
        $lines = [];
        $lines[] = "[Learning Mode Knowledge Item]";
        $lines[] = "Date: " . now()->toDateTimeString();
        $lines[] = '';
        $lines[] = 'Raw:';
        $lines[] = $rawText;
        $lines[] = '';
        $lines[] = 'Rephrased:';
        $lines[] = $rephrasedText;
        $lines[] = '';

        return implode("\n", $lines);
    }

    public function uploadKnowledgeFileForAgent(Agent $agent, string $filename, string $contents): array
    {
        $baseUrl = rtrim(config('services.ai_builder.url', 'http://localhost:8000'), '/');
        $encodedName = rawurlencode((string) $agent->name);

        $tmpPath = tempnam(sys_get_temp_dir(), 'agent_kb_');
        if (!$tmpPath) {
            return ['ok' => false, 'detail' => 'Failed to create temp file.'];
        }
        file_put_contents($tmpPath, $contents);

        $contentsBytes = @file_get_contents($tmpPath);
        if ($contentsBytes === false) {
            @unlink($tmpPath);
            return ['ok' => false, 'detail' => 'Failed to open temp file for upload.'];
        }

        $client = Http::asMultipart()->attach('files', $contentsBytes, $filename);
        $response = $client->post($baseUrl . "/agents/{$encodedName}/knowledge", [
            'device_id' => $agent->device_id,
        ]);

        @unlink($tmpPath);

        return [
            'ok' => $response->successful(),
            'status' => $response->status(),
            'body' => $response->json(),
        ];
    }
}
