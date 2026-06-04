<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\AgentTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Storage;

class AdminAgentTemplateController extends Controller
{
    public function index(): JsonResponse
    {
        $templates = AgentTemplate::query()->orderByDesc('id')->get();

        return response()->json($templates);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:agent_templates,name'],
            'description' => ['required', 'string'],
            'services' => ['required'],
            'template_config' => ['sometimes'],
            'image' => ['nullable', 'image', 'max:4096'],
        ]);

        $payload = $this->normalizePayload($data, true);
        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('agent-templates', 'public');
            $payload['image_url'] = Storage::url($path);
        }
        $template = AgentTemplate::create($payload);

        return response()->json(['template' => $template], 201);
    }

    public function update(Request $request, AgentTemplate $agentTemplate): JsonResponse
    {
        $data = $request->validate([
            'name' => [
                'sometimes',
                'string',
                'max:255',
                Rule::unique('agent_templates', 'name')->ignore($agentTemplate->id),
            ],
            'description' => ['sometimes', 'string'],
            'services' => ['sometimes'],
            'template_config' => ['sometimes'],
            'image' => ['sometimes', 'nullable', 'image', 'max:4096'],
        ]);

        $payload = $this->normalizePayload($data, false);
        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('agent-templates', 'public');
            $payload['image_url'] = Storage::url($path);
        }
        $agentTemplate->fill($payload)->save();

        return response()->json(['template' => $agentTemplate]);
    }

    public function destroy(AgentTemplate $agentTemplate): JsonResponse
    {
        $agentTemplate->delete();

        return response()->json(['status' => 'ok']);
    }

    private function normalizePayload(array $data, bool $forceServices): array
    {
        if (array_key_exists('services', $data)) {
            $data['services'] = $this->normalizeServices($data['services']);
        } elseif ($forceServices) {
            $data['services'] = [];
        }
        if (array_key_exists('template_config', $data)) {
            $data['template_config'] = $this->normalizeTemplateConfig($data['template_config']);
        }

        return $data;
    }

    private function normalizeServices(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (is_array($value)) {
            $items = $value;
        } elseif (is_string($value)) {
            $items = preg_split('/[\r\n,;]+/', $value) ?: [];
        } else {
            return [];
        }

        return array_values(array_filter(array_map('trim', $items), fn ($item) => $item !== ''));
    }

    private function normalizeTemplateConfig(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : null;
        }
        return null;
    }
}
