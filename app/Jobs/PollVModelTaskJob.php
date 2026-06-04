<?php

namespace App\Jobs;

use App\Models\Agent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Throwable;

class PollVModelTaskJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $agentId;
    public string $taskId;

    public $tries = 60; // ~10 minutes with 10s delay

    public function __construct(int $agentId, string $taskId)
    {
        $this->agentId = $agentId;
        $this->taskId = $taskId;
        $this->onQueue('media');
    }

    public function handle(): void
    {
        $agent = Agent::find($this->agentId);
        if (!$agent) {
            return;
        }

        // Already processed?
        if ($agent->video_status === 'ready' && $agent->video_path) {
            return;
        }

        $token = env('VMODEL_API_TOKEN');
        if (!$token) {
            $agent->update([
                'video_status' => 'error',
                'video_error' => 'Poller: VMODEL_API_TOKEN missing',
            ]);
            return;
        }

        $apiBase = rtrim(config('services.vmodel.api_base', 'https://api.vmodel.ai'), '/');

        $resp = Http::withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Content-Type' => 'application/json',
        ])->get($apiBase."/api/tasks/v1/get/{$this->taskId}");

        if (!$resp->successful()) {
            $this->release(10);
            return;
        }

        $result = data_get($resp->json(), 'result', []);
        $status = $result['status'] ?? null;
        $errorDetail = $this->extractErrorDetail($result);

        if ($status === 'succeeded') {
            $out = $result['output'] ?? null;
            $videoUrl = null;
            if (is_array($out)) {
                $videoUrl = $out[0] ?? null;
            } elseif (is_string($out)) {
                $videoUrl = $out;
            }

            if (!$videoUrl) {
                $agent->update([
                    'video_status' => 'error',
                    'video_error' => 'Poller: succeeded but no output URL',
                ]);
                return;
            }

            ProcessAgentVideoJob::dispatch($agent->id, $videoUrl)->onQueue('media');
            return;
        }

        if (in_array($status, ['failed', 'error', 'canceled'], true)) {
            $agent->update([
                'video_status' => 'error',
                'video_error' => $errorDetail
                    ? "Poller: task {$status} ({$errorDetail})"
                    : "Poller: task {$status}",
            ]);
            return;
        }

        $this->release(10);
    }

    public function failed(Throwable $exception): void
    {
        $agent = Agent::find($this->agentId);
        if (!$agent) {
            return;
        }

        $agent->update([
            'video_status' => 'error',
            'video_error' => 'Poller: timed out while waiting for VModel result',
        ]);
    }

    private function extractErrorDetail(array $result): ?string
    {
        $candidates = [
            data_get($result, 'error'),
            data_get($result, 'error.message'),
            data_get($result, 'message'),
            data_get($result, 'detail'),
            data_get($result, 'err_msg'),
            data_get($result, 'reason'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }
}
