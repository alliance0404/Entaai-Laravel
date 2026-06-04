<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Services\Billing\BillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BillingController extends Controller
{
    public function __construct(private readonly BillingService $billing)
    {
    }

    public function balance(Request $request): JsonResponse
    {
        $deviceId = $this->resolveDeviceId($request);
        $balance = $this->billing->ensureBalance($request->user(), $deviceId);

        return response()->json([
            'balance_sar' => $balance->balance_sar,
            'device_id' => $deviceId,
        ]);
    }

    public function plans(): JsonResponse
    {
        $plans = Plan::query()->where('is_active', true)->orderBy('price')->get();
        $plans->each(fn(Plan $plan) => $this->normalizeAllowedIntegrations($plan));

        return response()->json($plans);
    }

    public function subscription(Request $request): JsonResponse
    {
        $subscription = $request->user()->subscription()->with('plan')->first();

        if (!$subscription) {
            return response()->json([
                'subscription' => null,
                'plan' => null,
                'is_active' => false,
            ]);
        }
        if ($subscription->plan) {
            $this->normalizeAllowedIntegrations($subscription->plan);
        }

        $isActive = $subscription->status === 'active'
            && (!$subscription->ends_at || $subscription->ends_at->isFuture());

        if (!$isActive) {
            $subscription->update([
                'status' => 'expired',
                'ends_at' => $subscription->ends_at ?? now(),
            ]);
            $this->billing->expireToFree($request->user(), $this->resolveDeviceId($request));
        }

        return response()->json([
            'subscription' => $subscription,
            'plan' => $subscription->plan,
            'is_active' => $isActive,
        ]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'billing_cycle' => ['nullable', 'string', Rule::in(['monthly', 'yearly'])],
            'device_id' => ['nullable', 'integer'],
        ]);

        $user = $request->user();
        $plan = Plan::findOrFail($data['plan_id']);
        $this->normalizeAllowedIntegrations($plan);
        if ((bool) $plan->is_enterprise) {
            return response()->json([
                'detail' => 'Enterprise plans require contacting sales.',
            ], 422);
        }
        $billingCycle = $data['billing_cycle'] ?? 'monthly';

        $existing = $user->subscription;
        if ($existing && $existing->status === 'active') {
            $isActiveWindow = !$existing->ends_at || $existing->ends_at->isFuture();
            if ($isActiveWindow) {
                $currentPlan = $existing->plan;
                $currentPrice = (float) ($currentPlan?->price ?? 0);
                $nextPrice = (float) ($plan->price ?? 0);
                if ($nextPrice <= $currentPrice) {
                    return response()->json([
                        'detail' => 'Current plan is still active. Please upgrade to a higher plan or wait until it ends.',
                        'ends_at' => $existing->ends_at?->toISOString(),
                    ], 409);
                }
            }
        }

        if ($existing && $existing->status === 'active' && !$existing->ends_at) {
            $existing->update([
                'status' => 'expired',
                'ends_at' => now(),
            ]);
        }

        $startsAt = now();
        $endsAt = $billingCycle === 'yearly'
            ? $startsAt->copy()->addYear()
            : $startsAt->copy()->addMonth();

        $subscription = $user->subscription()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'plan_id' => $plan->id,
                'status' => 'active',
                'billing_cycle' => $billingCycle,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ]
        );

        $deviceId = $this->resolveDeviceId($request);
        $balance = $this->billing->applyPlanBalance($user, $plan, $deviceId);

        return response()->json([
            'subscription' => $subscription,
            'plan' => $plan,
            'balance' => [
                'balance_sar' => $balance->balance_sar,
                'device_id' => $deviceId,
            ],
        ]);
    }

    private function normalizeAllowedIntegrations(Plan $plan): void
    {
        $allowed = is_array($plan->allowed_integrations) ? $plan->allowed_integrations : [];
        if (count($allowed) === 0) {
            return;
        }
        $normalized = [];
        foreach ($allowed as $id) {
            $key = $this->normalizeIntegrationId($id);
            if ($key === null || $key === 'whatsapp') {
                continue;
            }
            $normalized[] = $key;
        }
        $allowed = array_values(array_unique($normalized));
        if (in_array('meta', $allowed, true) && !in_array('meta-whatsapp', $allowed, true)) {
            $allowed[] = 'meta-whatsapp';
        }
        if (in_array('meta', $allowed, true) && !in_array('meta-messenger-official', $allowed, true)) {
            $allowed[] = 'meta-messenger-official';
        }
        $plan->allowed_integrations = array_values(array_unique(array_filter(
            array_map(static fn($id) => is_string($id) ? trim($id) : '', $allowed)
        )));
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

        return in_array($slug, $allowed, true) ? $slug : null;
    }

    public function recharge(Request $request): JsonResponse
    {
        $data = $request->validate([
            'balance_sar' => ['required', 'numeric', 'min:0.01'],
            'device_id' => ['nullable', 'integer'],
        ]);
        $amount = (string) $data['balance_sar'];
        $deviceId = $this->resolveDeviceId($request);
        $balance = $this->billing->applyRecharge($request->user(), $amount, null, $deviceId);

        return response()->json([
            'balance_sar' => $balance->balance_sar,
            'device_id' => $deviceId,
        ]);
    }

    private function resolveDeviceId(Request $request): ?int
    {
        $candidate = $request->input('device_id') ?? $request->query('device_id');
        if (is_numeric($candidate)) {
            $id = (int) $candidate;
            if ($request->user()->devices()->whereKey($id)->exists()) {
                return $id;
            }
        }

        $default = $request->user()->devices()
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id')
            ->first();

        return $default ? (int) $default->id : null;
    }

    public function redeemPromo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:255'],
        ]);

        $promo = \App\Models\PromoCode::query()
            ->with('plan')
            ->where('code', $data['code'])
            ->first();

        if (!$promo) {
            return response()->json(['detail' => 'Promo code not found.'], 404);
        }

        $result = $this->billing->redeemPromo($request->user(), $promo);
        if (!$result['ok']) {
            return response()->json(['detail' => $result['detail']], 400);
        }

        return response()->json([
            'plan' => $result['plan'],
            'balance' => ['balance_sar' => $result['balance']->balance_sar],
        ]);
    }

    public function transactionLimit(Request $request, int $currentPage): JsonResponse
    {
        $user = $request->user();
        $transactions = $this->billing->trackTransactionsLimit($user, $currentPage);
        $countTransactions = $this->billing->countTransactions($user);
        return response()->json([
            'items' => $transactions,
            'totalCount' => $countTransactions,
        ]);
    }

    public function transactionAll(Request $request): JsonResponse
    {
        $transactions = $this->billing->trackTransactionsAll();

        return response()->json([
            'message' => 'Success',
            'transaction' => $transactions,
        ]);
    }

}
