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

class ProcessAgentVideoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $agentId;
    public string $videoUrl;

    public $timeout = 360;
    public $tries = 2;

    public function __construct(int $agentId, string $videoUrl)
    {
        $this->agentId = $agentId;
        $this->videoUrl = $videoUrl;
        $this->onQueue('media');
    }

    public function handle(): void
    {
        $agent = Agent::find($this->agentId);
        if (!$agent) {
            return;
        }

        $token = env('VMODEL_API_TOKEN');
        $resp = Http::withHeaders($token ? ['Authorization' => 'Bearer '.$token] : [])
            ->timeout(120)
            ->retry(3, 500)
            ->get($this->videoUrl);

        if (!$resp->ok() || strlen($resp->body()) < 10240) {
            $agent->update([
                'video_status' => 'error',
                'video_error' => 'Download video failed',
            ]);
            Log::error('Download video failed', [
                'agent_id' => $agent->id,
                'status' => $resp->status(),
                'url' => $this->videoUrl,
            ]);
            return;
        }

        $videoPath = "agents/{$agent->id}/video.mp4";
        Storage::disk('public')->put($videoPath, $resp->body());

        $agent->video_path = $videoPath;
        $agent->video_status = 'ready';
        $agent->video_error = null;
        $agent->save();
    }
}
