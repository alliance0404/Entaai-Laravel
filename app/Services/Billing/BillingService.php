<?php

namespace App\Services\Billing;

use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\Subscription;
use App\Models\TokenBalance;
use App\Models\TokenTransaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Number;

class BillingService
{
    private int $scale = 18;

    private function bcAvailable(): bool
    {
        return function_exists('bcadd');
    }

    private function toDecimalString(float|int|string|null $value): string
    {
        if ($value === null) {
            return '0';
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            return $trimmed === '' ? '0' : $trimmed;
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (!is_finite($value)) {
            return '0';
        }
        return rtrim(rtrim(number_format($value, $this->scale, '.', ''), '0'), '.');
    }

    private function bcAdd(string $left, string $right): string
    {
        if ($this->bcAvailable()) {
            return bcadd($left, $right, $this->scale);
        }
        return $this->toDecimalString(((float) $left) + ((float) $right));
    }

    private function bcSub(string $left, string $right): string
    {
        if ($this->bcAvailable()) {
            return bcsub($left, $right, $this->scale);
        }
        return $this->toDecimalString(((float) $left) - ((float) $right));
    }

    private function bcCmp(string $left, string $right): int
    {
        if ($this->bcAvailable()) {
            return bccomp($left, $right, $this->scale);
        }
        return ((float) $left) <=> ((float) $right);
    }

    public function hasBalance(User $user, float $minimum = 0.01, ?int $deviceId = null): bool
    {
        if ($user->role === 'super_admin') {
            return true;
        }
        $balance = $this->ensureBalance($user, $deviceId);
        return $this->bcCmp($this->toDecimalString($balance->balance_sar), $this->toDecimalString($minimum)) >= 0;
    }

    public function ensureBalance(User $user, ?int $deviceId = null): TokenBalance
    {
        $defaults = [
            'balance_sar' => $this->toDecimalString(config('billing.default_balance_sar')),
        ];

        if ($deviceId === null) {
            return TokenBalance::firstOrCreate(['user_id' => $user->id], $defaults);
        }

        $scoped = TokenBalance::query()
            ->where('user_id', $user->id)
            ->where('device_id', $deviceId)
            ->first();
        if ($scoped) {
            return $scoped;
        }

        $legacy = TokenBalance::query()
            ->where('user_id', $user->id)
            ->whereNull('device_id')
            ->first();
        if ($legacy) {
            $legacy->device_id = $deviceId;
            $legacy->save();
            return $legacy;
        }

        return TokenBalance::create([
            ...$defaults,
            'user_id' => $user->id,
            'device_id' => $deviceId,
        ]);
    }

    public function applyPlanBalance(User $user, Plan $plan, ?int $deviceId = null): TokenBalance
    {
        $balance = $this->ensureBalance($user, $deviceId);
        $amount = $this->toDecimalString($plan->balance_sar ?? '0');
        $next = $this->bcAdd($this->toDecimalString($balance->balance_sar), $amount);
        $balance->update(['balance_sar' => $next]);

        TokenTransaction::create([
            'user_id' => $user->id,
            'balance_delta' => $amount,
            'currency' => 'SAR',
            'type' => 'plan',
            'reason' => $plan->name,
            'metadata' => array_filter([
                'plan_id' => $plan->id,
                'device_id' => $deviceId,
            ]),
        ]);

        return $balance;
    }

    public function applyRecharge(User $user, float|string $amount, ?string $reason = null, ?int $deviceId = null): TokenBalance
    {
        $balance = $this->ensureBalance($user, $deviceId);
        $next = $this->bcAdd($this->toDecimalString($balance->balance_sar), $this->toDecimalString($amount));
        $balance->update(['balance_sar' => $next]);

        TokenTransaction::create([
            'user_id' => $user->id,
            'balance_delta' => $this->toDecimalString($amount),
            'currency' => 'SAR',
            'type' => 'recharge',
            'reason' => $reason ?: 'manual',
            'metadata' => $deviceId ? ['device_id' => $deviceId] : null,
        ]);

        return $balance;
    }

    public function useBalance(
        User $user,
        float|string $amount,
        string $reason,
        ?string $integrationId = null,
        ?int $deviceId = null
    ): bool {
        if ($user->role === 'super_admin') {
            return true;
        }
        $amountValue = $this->toDecimalString($amount);
        if ($this->bcCmp($amountValue, '0') <= 0) {
            return true;
        }
        $balance = $this->ensureBalance($user, $deviceId);
        if ($this->bcCmp($this->toDecimalString($balance->balance_sar), $amountValue) < 0) {
            return false;
        }
        $next = $this->bcSub($this->toDecimalString($balance->balance_sar), $amountValue);
        $balance->update(['balance_sar' => $next]);

        TokenTransaction::create([
            'user_id' => $user->id,
            'balance_delta' => $this->bcSub('0', $amountValue),
            'currency' => 'SAR',
            'integration_id' => $integrationId,
            'type' => 'usage',
            'reason' => $reason,
            'metadata' => array_filter([
                'integration_id' => $integrationId,
                'device_id' => $deviceId,
            ]),
        ]);

        return true;
    }

    public function subscribe(User $user, Plan $plan, string $billingCycle = 'monthly'): Subscription
    {
        $startsAt = CarbonImmutable::now();
        $endsAt = $billingCycle === 'yearly'
            ? $startsAt->addYear()
            : $startsAt->addMonth();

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

        $this->applyPlanBalance($user, $plan);

        return $subscription;
    }

    public function expireToFree(User $user, ?int $deviceId = null): ?Plan
    {
        $freePlan = Plan::query()->where('is_default', true)->first();
        if (!$freePlan) {
            $freePlan = Plan::query()
                ->where('is_free', true)
                ->where('is_active', true)
                ->orderBy('price')
                ->first();
        }
        if (!$freePlan) {
            $freePlan = Plan::query()
                ->where('is_active', true)
                ->orderBy('price')
                ->first();
        }
        if (!$freePlan) {
            return null;
        }

        $user->subscription()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'plan_id' => $freePlan->id,
                'status' => 'active',
                'billing_cycle' => 'monthly',
                'starts_at' => now(),
                'ends_at' => now()->addMonth(),
            ]
        );

        if (!$user->free_balance_used) {
            $this->applyPlanBalance($user, $freePlan, $deviceId);
            $user->free_balance_used = true;
            $user->save();
        }

        return $freePlan;
    }

    public function redeemPromo(User $user, PromoCode $promo): array
    {
        $subscription = $user->subscription;
        if (!$subscription || $subscription->status !== 'active') {
            return ['ok' => false, 'detail' => 'You must have an active subscription to redeem this promo code.'];
        }

        if (!$promo->is_active) {
            return ['ok' => false, 'detail' => 'Promo code is inactive.'];
        }
        if ($promo->expires_at && $promo->expires_at->isPast()) {
            return ['ok' => false, 'detail' => 'Promo code expired.'];
        }
        if ($promo->uses_count >= $promo->max_uses) {
            return ['ok' => false, 'detail' => 'Promo code already used.'];
        }
        if ($promo->redeemed_by_user_id) {
            return ['ok' => false, 'detail' => 'Promo code already redeemed.'];
        }

        $plan = $promo->plan;
        if (!$plan) {
            return ['ok' => false, 'detail' => 'Promo code plan not found.'];
        }

        if ((int) $subscription->plan_id !== (int) $plan->id) {
            return ['ok' => false, 'detail' => 'Promo code is only valid for the subscribed plan.'];
        }

        $balanceAmount = $this->toDecimalString($promo->balance_override_sar ?? $plan->balance_sar ?? '0');
        if ($this->bcCmp($balanceAmount, '0') <= 0) {
            return ['ok' => false, 'detail' => 'Promo code has no balance amount.'];
        }

        $balance = $this->ensureBalance($user);
        $balance->update([
            'balance_sar' => $this->bcAdd($this->toDecimalString($balance->balance_sar), $balanceAmount),
        ]);

        TokenTransaction::create([
            'user_id' => $user->id,
            'balance_delta' => $balanceAmount,
            'currency' => 'SAR',
            'type' => 'promo',
            'reason' => $promo->code,
            'metadata' => ['promo_code' => $promo->code, 'plan_id' => $plan->id],
        ]);

        $promo->increment('uses_count');
        $promo->update([
            'redeemed_by_user_id' => $user->id,
            'redeemed_at' => now(),
            'is_active' => false,
        ]);

        return ['ok' => true, 'plan' => $plan, 'balance' => $balance];
    }

    public function countTransactions(User $user): int
    {
        return TokenTransaction::where('user_id', $user->id)->count();
    }

    public function trackTransactionsLimit(User $user, int $currentPage): array
    {
        $skip = ($currentPage - 1) * 10;
        $transactions = TokenTransaction::where('user_id', $user->id)
            ->latest()
            ->skip($skip)
            ->take(10)
            ->get();
        return [$transactions];
    }

    public function trackTransactionsAll(): array
    {
        $transactionsAll = TokenTransaction::all();
        return $transactionsAll;
    }


}
