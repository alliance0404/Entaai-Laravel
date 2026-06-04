<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserPreferenceController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'preferences' => [
                'preferred_language' => $user?->preferred_language,
                'preferred_theme' => $user?->preferred_theme,
                'preferred_currency' => $user?->preferred_currency,
            ],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'preferred_language' => ['sometimes', 'string', Rule::in(['en', 'ar'])],
            'preferred_theme' => ['sometimes', 'string', Rule::in(['light', 'dark'])],
            'preferred_currency' => ['sometimes', 'string', 'max:10'],
        ]);

        $user = $request->user();
        $user?->fill($data)->save();

        return response()->json([
            'user' => $user,
        ]);
    }
}
