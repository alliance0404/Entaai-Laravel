<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminPlanController extends Controller
{
    public function index(): JsonResponse
    {
        $plans = Plan::query()->orderByDesc('id')->get();

        return response()->json($plans);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'is_enterprise' => ['nullable', 'boolean'],
            'margin_profit_percent' => ['nullable', 'numeric', 'min:0'],
            'yearly_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'balance_sar' => ['nullable', 'numeric', 'min:0'],
            'recharge_price_sar' => ['nullable', 'numeric', 'min:0'],
            'max_agents' => ['nullable', 'integer', 'min:1'],
            'features' => ['nullable'],
            'allowed_integrations' => ['nullable', 'array'],
            'integration_costs' => ['nullable'],
            'is_free' => ['nullable', 'boolean'],
            'is_default' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $payload = $this->normalizePayload($data, true);
        if (!empty($payload['is_default'])) {
            Plan::query()->where('is_default', true)->update(['is_default' => false]);
        }
        $plan = Plan::create($payload);

        return response()->json(['plan' => $plan], 201);
    }

    public function update(Request $request, Plan $plan): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'is_enterprise' => ['sometimes', 'boolean'],
            'margin_profit_percent' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'yearly_discount_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'balance_sar' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'recharge_price_sar' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'max_agents' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'features' => ['sometimes', 'nullable'],
            'allowed_integrations' => ['sometimes', 'nullable', 'array'],
            'integration_costs' => ['sometimes', 'nullable'],
            'is_free' => ['sometimes', 'boolean'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $payload = $this->normalizePayload($data, false);
        if (!empty($payload['is_default'])) {
            Plan::query()
                ->where('id', '!=', $plan->id)
                ->where('is_default', true)
                ->update(['is_default' => false]);
        }
        $plan->fill($payload)->save();

        return response()->json(['plan' => $plan]);
    }

    public function destroy(Plan $plan): JsonResponse
    {
        $plan->delete();

        return response()->json(['status' => 'ok']);
    }

    private function normalizePayload(array $data, bool $forceFeatures): array
    {
        if (array_key_exists('features', $data)) {
            $data['features'] = $this->normalizeFeatures($data['features']);
        } elseif ($forceFeatures) {
            $data['features'] = [];
        }

        if (array_key_exists('allowed_integrations', $data)) {
            $normalized = [];
            foreach ((array) $data['allowed_integrations'] as $item) {
                $id = $this->normalizeIntegrationId($item);
                if ($id === null || $id === 'whatsapp') {
                    continue;
                }
                $normalized[] = $id;
            }
            $data['allowed_integrations'] = array_values(array_unique($normalized));
        }

        if (array_key_exists('integration_costs', $data)) {
            $data['integration_costs'] = $this->normalizeIntegrationCosts($data['integration_costs']);
        } elseif ($forceFeatures) {
            $data['integration_costs'] = [];
        }

        if (array_key_exists('is_active', $data)) {
            $data['is_active'] = (bool) $data['is_active'];
        }
        if (array_key_exists('is_free', $data)) {
            $data['is_free'] = (bool) $data['is_free'];
        }
        if (array_key_exists('is_enterprise', $data)) {
            $data['is_enterprise'] = (bool) $data['is_enterprise'];
        }
        if (($data['is_enterprise'] ?? false) === true) {
            // DB column is non-null; for create default to 0, for update preserve existing price.
            if (!array_key_exists('price', $data)) {
                if ($forceFeatures) {
                    $data['price'] = 0;
                }
            } elseif ($data['price'] === null) {
                if ($forceFeatures) {
                    $data['price'] = 0;
                } else {
                    unset($data['price']);
                }
            }
        }
        if (array_key_exists('is_default', $data)) {
            $data['is_default'] = (bool) $data['is_default'];
        }

        return $data;
    }

    private function normalizeIntegrationCosts(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = $decoded;
        }
        if (!is_array($value)) {
            return [];
        }

        $normalized = [];
        foreach ($value as $key => $entry) {
            $normalizedKey = $this->normalizeIntegrationId($key);
            if (!$normalizedKey) {
                continue;
            }
            if (is_numeric($entry)) {
                $normalized[$normalizedKey] = (string) $entry;
                continue;
            }
            if (is_array($entry)) {
                $input = $entry['input'] ?? null;
                $output = $entry['output'] ?? null;
                $text = $entry['text'] ?? null;
                $audio = $entry['audio'] ?? null;
                $noBalance = $entry['no_balance'] ?? null;
                $perMinute = $entry['per_minute'] ?? null;
                $payload = [];
                if (is_numeric($input)) {
                    $payload['input'] = (string) $input;
                }
                if (is_numeric($output)) {
                    $payload['output'] = (string) $output;
                }
                if (is_numeric($text) && !isset($payload['output'])) {
                    $payload['output'] = (string) $text;
                }
                if (is_numeric($audio) && !isset($payload['output'])) {
                    $payload['output'] = (string) $audio;
                }
                if (is_bool($noBalance)) {
                    $payload['no_balance'] = $noBalance;
                }
                if (is_bool($perMinute)) {
                    $payload['per_minute'] = $perMinute;
                }
                if (!empty($payload)) {
                    $normalized[$normalizedKey] = $payload;
                }
            }
        }

        return $normalized;
    }

    private function normalizeFeatures(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (is_array($value)) {
            return array_values(array_filter(array_map('trim', $value), fn ($item) => $item !== ''));
        }

        if (is_string($value)) {
            $parts = preg_split('/[\r\n,]+/', $value) ?: [];
            return array_values(array_filter(array_map('trim', $parts), fn ($item) => $item !== ''));
        }

        return [];
    }

    private function normalizeIntegrationId(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $raw = trim($value);
        if ($raw === '') {
            return null;
        }

        $exactMap = [
            'جوجل جوجل' => 'google-gmail',
            'صورة الجوزاء' => 'gemini-image',
            'google gmail' => 'google-gmail',
            'google calendar' => 'google-calendar',
            'google sheets' => 'google-sheets',
            'google drive' => 'google-drive',
            'facebook page' => 'facebook-page',
            'instagram page' => 'instagram-page',
            'instagram messaging' => 'instagram-messaging',
            'speech to text' => 'whisper-1',
        ];

        $lower = mb_strtolower($raw);
        if (isset($exactMap[$lower])) {
            return $exactMap[$lower];
        }

        $slug = preg_replace('/[\s_]+/u', '-', $lower);
        $slug = preg_replace('/-+/u', '-', (string) $slug);
        $slug = trim((string) $slug, '-');

        $allowed = [
            'ai-text',
            'ai-audio',
            'image-analysis',
            'gemini-image',
            'nano-banan-pro',
            'telegram',
            'google-calendar',
            'google-drive',
            'google-sheets',
            'google-gmail',
            'hotels-task',
            'hotels-task-calendar',
            'hotels-task-crm',
            'hotels-task-accounting',
            'global-hotels-task-accounting',
            'global-hotels-task-crm',
            'global-hotels-task-calendar',
            'global-hotels-task-booking-management',
            'whisper-1',
            'global-hotels-task-housekeeping',
            'global-hotels-task-guest-order',
            'meta-whatsapp',
            'meta',
            'facebook-page',
            'instagram-messaging',
            'instagram-page',
            'tiktok',
            'meta-messenger-official',
            'veo',
            'veo3',
            'openrouter-veo',
        ];

        if (in_array($slug, $allowed, true)) {
            return $slug;
        }

        return null;
    }
}
