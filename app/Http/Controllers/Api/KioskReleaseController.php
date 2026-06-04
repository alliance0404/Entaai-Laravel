<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KioskRelease;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KioskReleaseController extends Controller
{
    public function latest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'package' => ['required', 'string', 'max:255'],
            'channel' => ['nullable', 'string', 'max:64'],
        ]);

        $package = (string) $data['package'];
        $channel = (string) ($data['channel'] ?? 'stable');

        $release = KioskRelease::query()
            ->where('package', $package)
            ->where('channel', $channel)
            ->orderByDesc('version_code')
            ->first();

        if (!$release) {
            return response()->json([
                'versionCode' => null,
                'versionName' => null,
                'apkUrl' => null,
                'sha256' => null,
            ]);
        }

        return response()->json([
            'versionCode' => (int) $release->version_code,
            'versionName' => (string) $release->version_name,
            'apkUrl' => $this->absolutePublicUrl((string) $release->apk_relative_path, (int) $release->version_code),
            'sha256' => (string) $release->sha256,
        ]);
    }

    private function absolutePublicUrl(string $relativePath, int $versionCode = 0): string
    {
        $url = url('/' . ltrim($relativePath, '/'));
        $base = preg_replace('/^http:\/\//i', 'https://', $url) ?: $url;
        if ($versionCode > 0) {
            return $base . '?v=' . $versionCode;
        }
        return $base;
    }
}
