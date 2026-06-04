<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminSettingsController extends Controller
{
    public function index(): JsonResponse
    {
        $settings = Setting::query()->get()->pluck('value', 'key');
        return response()->json($settings);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'recharge_price_sar' => ['nullable', 'numeric', 'min:0'],
            'recharge_margin_percent' => ['nullable', 'numeric', 'min:0'],
        ]);

        if (array_key_exists('recharge_price_sar', $data)) {
            Setting::updateOrCreate(
                ['key' => 'recharge_price_sar'],
                ['value' => $data['recharge_price_sar'] !== null ? (string) $data['recharge_price_sar'] : null]
            );
        }
        if (array_key_exists('recharge_margin_percent', $data)) {
            Setting::updateOrCreate(
                ['key' => 'recharge_margin_percent'],
                ['value' => $data['recharge_margin_percent'] !== null ? (string) $data['recharge_margin_percent'] : null]
            );
        }

        $settings = Setting::query()->get()->pluck('value', 'key');
        return response()->json($settings);
    }
}
