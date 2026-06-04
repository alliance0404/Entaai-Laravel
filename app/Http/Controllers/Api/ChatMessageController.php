<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\ChatMessage;
use App\Services\AgentBehaviorLearningService;
use App\Services\AgentLearningFileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChatMessageController extends Controller
{
    public function __construct(
        private readonly AgentLearningFileService $learning,
        private readonly AgentBehaviorLearningService $behaviorLearning
    )
    {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['nullable', 'integer'],
            'agent_id' => ['nullable', 'integer'],
        ]);

        $user = $request->user();
        $deviceIds = $user->devices()->pluck('id');

        $query = ChatMessage::query()->whereIn('device_id', $deviceIds);

        if (!empty($data['device_id'])) {
            $query->where('device_id', $data['device_id']);
        }
        if (!empty($data['agent_id'])) {
            $query->where('agent_id', $data['agent_id']);
        }

        return response()->json($query->latest('id')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['nullable', 'integer'],
            'agent_id' => ['required', 'integer'],
            'role' => ['required', 'string', 'max:50'],
            'content' => ['required', 'string'],
            'metadata' => ['nullable', 'array'],
        ]);

        $user = $request->user();
        $device = null;
        if (!empty($data['device_id'])) {
            $device = $user->devices()->whereKey($data['device_id'])->first();
        }
        $agent = Agent::query()
            ->where('id', $data['agent_id'])
            ->whereIn('device_id', $user->devices()->pluck('id'))
            ->firstOrFail();
        if (!$device || $device->id !== $agent->device_id) {
            $device = $user->devices()->whereKey($agent->device_id)->firstOrFail();
        }

        $message = ChatMessage::create([
            'device_id' => $device->id,
            'agent_id' => $agent->id,
            'role' => $data['role'],
            'content' => $data['content'],
            'metadata' => $data['metadata'] ?? null,
        ]);

        $isUserMessage = strtolower((string) $data['role']) === 'user' && trim((string) $data['content']) !== '';

        // Behavior learning mode: append user instructions directly to agent behavior.
        if (($device->behavior_learning_mode ?? false) && $isUserMessage) {
            $raw = (string) $data['content'];
            $result = $this->behaviorLearning->appendBehaviorForAgent($agent, $raw);
            $updated = (bool) ($result['updated'] ?? false);

            return response()->json([
                'message' => $message,
                'behavior_learning' => [
                    'enabled' => true,
                    'updated' => $updated,
                    'line' => $result['line'] ?? null,
                    'detail' => $result['detail'] ?? null,
                    'prompt' => $updated
                        ? 'Behavior learning mode is enabled. Behavior updated successfully.'
                        : 'Behavior learning mode is enabled. Instruction already exists in behavior.',
                    'prompt_ar' => $updated
                        ? 'وضع تعلم السلوك مفعل. تم تحديث سلوك المساعد بنجاح.'
                        : 'وضع تعلم السلوك مفعل. هذه التعليمات موجودة بالفعل في السلوك.',
                ],
            ], 201);
        }

        // Knowledge learning mode: capture user messages, create a knowledge file,
        // and upload it to the builder knowledge base.
        if (
            ($device->learning_mode ?? false)
            && $isUserMessage
        ) {
            $raw = (string) $data['content'];
            $rephrased = $this->learning->rephrase($raw);
            $filename = 'learning-' . now()->format('Ymd-His') . '.txt';
            $contents = $this->learning->buildKnowledgeFileContents($raw, $rephrased);
            $upload = $this->learning->uploadKnowledgeFileForAgent($agent, $filename, $contents);

            return response()->json([
                'message' => $message,
                'learning' => [
                    'enabled' => true,
                    'uploaded' => (bool) ($upload['ok'] ?? false),
                    'filename' => $filename,
                    'rephrased' => $rephrased,
                    'upload_status' => $upload['status'] ?? null,
                    'upload_response' => $upload['body'] ?? null,
                    'prompt' => 'Learning mode is enabled. Data added to your knowledge base successfully.',
                    'prompt_ar' => 'وضع التعلم مفعل. تم إضافة البيانات إلى قاعدة المعرفة بنجاح.',
                ],
            ], 201);
        }

        return response()->json(['message' => $message], 201);
    }
}
