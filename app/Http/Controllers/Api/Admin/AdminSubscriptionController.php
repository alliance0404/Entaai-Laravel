<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\Billing\BillingService;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminSubscriptionController extends Controller
{
    public function __construct(private readonly BillingService $billing)
    {
    }

    public function index(): JsonResponse
    {
        $subscriptions = Subscription::query()
            ->with(['user:id,name,email,role', 'plan'])
            ->orderByDesc('id')
            ->get();

        return response()->json($subscriptions);
    }

    public function upsert(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'billing_cycle' => ['nullable', 'string', Rule::in(['monthly', 'yearly'])],
        ]);

        $user = User::findOrFail($data['user_id']);
        $plan = Plan::findOrFail($data['plan_id']);
        $billingCycle = $data['billing_cycle'] ?? 'monthly';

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

        $balance = $this->billing->applyPlanBalance($user, $plan);

        return response()->json([
            'subscription' => $subscription,
            'plan' => $plan,
            'balance' => ['balance_sar' => $balance->balance_sar],
        ]);
    }

    public function cancel(Subscription $subscription): JsonResponse
    {
        $subscription->update([
            'status' => 'cancelled',
            'ends_at' => now(),
        ]);
        $this->billing->expireToFree($subscription->user);

        return response()->json(['status' => 'ok']);
    }

    public function destroy(Subscription $subscription): JsonResponse
    {
        $user = $subscription->user;
        $subscription->delete();
        if ($user) {
            $this->billing->expireToFree($user);
        }

        return response()->json(['status' => 'ok']);
    }
}
