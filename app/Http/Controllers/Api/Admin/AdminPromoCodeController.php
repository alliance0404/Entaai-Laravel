<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\PromoCode;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AdminPromoCodeController extends Controller
{
    public function index(): JsonResponse
    {
        $codes = PromoCode::query()->with('plan')->orderByDesc('id')->get();
        return response()->json($codes);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:255'],
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'balance_override_sar' => ['nullable', 'numeric', 'min:0'],
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'expires_at' => ['nullable', 'date'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $code = $data['code'] ?? strtoupper(Str::random(10));
        while (PromoCode::where('code', $code)->exists()) {
            $code = strtoupper(Str::random(10));
        }

        $promo = PromoCode::create([
            'code' => $code,
            'plan_id' => $data['plan_id'],
            'balance_override_sar' => $data['balance_override_sar'] ?? null,
            'max_uses' => $data['max_uses'] ?? 1,
            'uses_count' => 0,
            'expires_at' => $data['expires_at'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json(['promo' => $promo], 201);
    }

    public function update(Request $request, PromoCode $promo): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['sometimes', 'integer', 'exists:plans,id'],
            'balance_override_sar' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'max_uses' => ['sometimes', 'integer', 'min:1'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $promo->fill($data)->save();

        return response()->json(['promo' => $promo]);
    }

    public function destroy(PromoCode $promo): JsonResponse
    {
        $promo->delete();
        return response()->json(['status' => 'ok']);
    }
}
