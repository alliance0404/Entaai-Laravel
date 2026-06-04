<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessAgentVideoJob;
use App\Models\Agent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class VModelWebhookController extends Controller
{
    public function handle(Request $request)
    {
        $payload = $request->json()->all();
        $status = data_get($payload, 'status');
        $output = data_get($payload, 'output');
        $step = $request->query('step');
        $agentId = (int) $request->query('agent_id');

        Log::info('VModel webhook received', [
            'agent_id' => $agentId,
            'step' => $step,
            'status' => $status,
        ]);

        if (!$agentId) {
            return response()->json(['ok' => true]);
        }

        $agent = Agent::find($agentId);
        if (!$agent) {
            return response()->json(['ok' => true]);
        }

        if ($status !== 'succeeded') {
            $errorDetail = $this->extractErrorDetail($payload);
            $agent->update([
                'video_status' => 'error',
                'video_error' => $errorDetail
                    ? "VModel task not succeeded ({$errorDetail})"
                    : 'VModel task not succeeded',
            ]);
            return response()->json(['ok' => true]);
        }

        if ($step === 'video') {
            $vmodelVideoUrl = null;
            if (is_array($output)) {
                $vmodelVideoUrl = $output[0] ?? null;
            } elseif (is_string($output)) {
                $vmodelVideoUrl = $output;
            } else {
                $vmodelVideoUrl = data_get($payload, 'output.video');
            }

            if (!$vmodelVideoUrl) {
                $agent->update([
                    'video_status' => 'error',
                    'video_error' => 'Webhook missing video URL',
                ]);
                return response()->json(['ok' => true]);
            }

            if ($agent->video_path && $agent->video_status === 'ready') {
                return response()->json(['ok' => true]);
            }

            ProcessAgentVideoJob::dispatch($agent->id, $vmodelVideoUrl)->onQueue('media');
        }

        return response()->json(['ok' => true]);
    }

    private function extractErrorDetail(array $payload): ?string
    {
        $candidates = [
            data_get($payload, 'error'),
            data_get($payload, 'error.message'),
            data_get($payload, 'message'),
            data_get($payload, 'detail'),
            data_get($payload, 'err_msg'),
            data_get($payload, 'reason'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }
}
