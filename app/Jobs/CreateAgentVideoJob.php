<?php

namespace App\Jobs;

use App\Models\Agent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class CreateAgentVideoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $agentId;
    public string $speechUrl;
    public ?string $modelKey;

    public $tries = 2;
    public $timeout = 120;

    public function __construct(int $agentId, string $speechUrl, ?string $modelKey = null)
    {
        $this->agentId = $agentId;
        $this->speechUrl = $speechUrl;
        $this->modelKey = $modelKey;
        $this->onQueue('media');
    }

    public function handle(): void
    {
        $agent = Agent::find($this->agentId);
        if (!$agent) {
            return;
        }

        if (!$agent->avatar_path || !Storage::disk('public')->exists($agent->avatar_path)) {
            $this->markError($agent, 'Avatar image missing for VModel request.');
            return;
        }

        $token = env('VMODEL_API_TOKEN');
        if (!$token) {
            $this->markError($agent, 'VMODEL_API_TOKEN missing.');
            return;
        }

        $avatarUrl = $this->absoluteMediaUrl(Storage::disk('public')->url($agent->avatar_path));
        if (!$avatarUrl) {
            $this->markError($agent, 'Unable to build public avatar URL.');
            return;
        }

        $speechUrl = $this->absoluteMediaUrl($this->speechUrl)
            ?: $this->absoluteMediaUrl(config('services.vmodel.default_speech_url') ?? '')
            ?: 'https://upload.wikimedia.org/wikipedia/commons/5/59/Silence_64kb.mp3';

        $backendBase = $this->backendBaseUrl();
        if (!$backendBase) {
            $this->markError($agent, 'APP_URL / MEDIA_PUBLIC_BASE_URL missing for webhook callback.');
            return;
        }

        $apiBase = rtrim(config('services.vmodel.api_base', 'https://api.vmodel.ai'), '/');
        $modelKey = $this->modelKey ?: config('services.vmodel.talking_model', 'talking-photo-turbo');
        $versionMap = config('services.vmodel.talking_models', []);
        $version = $versionMap[$modelKey] ?? config('services.vmodel.talking_version');
        $webhook = $backendBase.'/api/webhooks/vmodel?agent_id='.$agent->id.'&step=video';

        $input = $this->buildVModelInput($modelKey, $avatarUrl, $speechUrl);
        if (!$input) {
            $this->markError($agent, 'VModel input could not be built for model.');
            return;
        }

        $payload = [
            'version' => $version,
            'webhook_url' => $webhook,
            'input' => $input,
        ];

        $resp = Http::withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Content-Type' => 'application/json',
        ])->post($apiBase.'/api/tasks/v1/create', $payload);

        if (!$resp->successful()) {
            $details = $this->summarizeVModelError($resp->json());
            $message = $details ? "VModel create failed: {$details}" : 'VModel create failed';
            $this->markError($agent, $message, ['status' => $resp->status(), 'body' => $resp->body()]);
            return;
        }

        $taskId = data_get($resp->json(), 'result.task_id');
        if (!$taskId) {
            $details = $this->summarizeVModelError($resp->json());
            $message = $details
                ? "VModel response missing task_id ({$details})"
                : 'VModel response missing task_id';
            $this->markError($agent, $message, ['json' => $resp->json()]);
            return;
        }

        $agent->vmodel_task_id = $taskId;
        $agent->video_status = 'video_queued';
        $agent->save();

        PollVModelTaskJob::dispatch($agent->id, $taskId)->onQueue('media');
    }

    private function markError(Agent $agent, string $message, array $context = []): void
    {
        $agent->video_status = 'error';
        $agent->video_error = $message;
        $agent->save();

        Log::error($message, array_merge(['agent_id' => $agent->id], $context));
    }

    private function absoluteMediaUrl(string $path): ?string
    {
        if (preg_match('~^https?://~i', $path)) {
            return $path;
        }

        $base = $this->mediaBaseUrl();
        if (!$base) {
            return null;
        }

        return rtrim($base, '/').'/'.ltrim($path, '/');
    }

    private function mediaBaseUrl(): ?string
    {
        $candidates = [
            config('media.public_base_url'),
            config('app.asset_url'),
            config('app.url'),
            env('APP_URL'),
        ];

        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate === '') {
                continue;
            }

            if (!preg_match('~^https?://~i', $candidate)) {
                $scheme = str_contains($candidate, 'localhost') || str_contains($candidate, '127.0.0.1')
                    ? 'http://'
                    : 'https://';
                $candidate = $scheme.ltrim($candidate, '/');
            }

            return rtrim($candidate, '/');
        }

        return null;
    }

    private function backendBaseUrl(): ?string
    {
        $candidates = [
            config('app.url'),
            env('APP_URL'),
            config('media.public_base_url'),
            $this->mediaBaseUrl(),
        ];

        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate === '') {
                continue;
            }

            if (!preg_match('~^https?://~i', $candidate)) {
                $scheme = str_contains($candidate, 'localhost') || str_contains($candidate, '127.0.0.1')
                    ? 'http://'
                    : 'https://';
                $candidate = $scheme.ltrim($candidate, '/');
            }

            return rtrim($candidate, '/');
        }

        return null;
    }

    private function buildVModelInput(string $modelKey, string $avatarUrl, string $speechUrl): ?array
    {
        if ($modelKey === 'talking-photo-sonic') {
            return [
                'image' => $avatarUrl,
                'audio' => $speechUrl,
                'min_resolution' => 512,
                'disable_safety_checker' => false,
            ];
        }

        return [
            'avatar' => $avatarUrl,
            'speech' => $speechUrl,
            'disable_safety_checker' => false,
        ];
    }

    private function summarizeVModelError(?array $payload): ?string
    {
        if (!$payload) {
            return null;
        }

        $code = data_get($payload, 'code');
        $message = data_get($payload, 'message.en')
            ?? data_get($payload, 'message.zh')
            ?? data_get($payload, 'message')
            ?? data_get($payload, 'error');

        $parts = [];
        if ($code !== null && $code !== '') {
            $parts[] = "code {$code}";
        }
        if (is_string($message) && trim($message) !== '') {
            $parts[] = trim($message);
        }

        return $parts ? implode(' - ', $parts) : null;
    }
}
