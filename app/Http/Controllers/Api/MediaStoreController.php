<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MediaStoreController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'data_url' => ['required', 'string'],
            'filename' => ['nullable', 'string'],
        ]);

        $dataUrl = $data['data_url'];
        if (!preg_match('/^data:(image\\/[a-zA-Z0-9.+-]+);base64,(.+)$/', $dataUrl, $matches)) {
            return response()->json(['detail' => 'Invalid image data URL.'], 422);
        }

        $mime = strtolower($matches[1]);
        $binary = base64_decode($matches[2], true);
        if ($binary === false) {
            return response()->json(['detail' => 'Invalid base64 payload.'], 422);
        }

        $ext = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => 'png',
        };
        $filename = ($data['filename'] ?? Str::uuid()->toString()).'.'.$ext;
        $path = "generated-images/{$request->user()->id}/{$filename}";
        Storage::disk('public')->put($path, $binary);

        $url = $this->absoluteMediaUrl(Storage::disk('public')->url($path));

        return response()->json(['url' => $url]);
    }

    private function absoluteMediaUrl(string $path): string
    {
        $path = trim($path);
        if (preg_match('~^https?://~i', $path)) {
            return preg_replace('/^http:\\/\\//i', 'https://', $path);
        }

        $base = rtrim((string) config('media.public_base_url', config('app.url')), '/');
        if (!str_starts_with($base, 'https://')) {
            $base = preg_replace('/^http:\\/\\//i', 'https://', $base);
        }
        $path = '/'.ltrim($path, '/');
        return $base.$path;
    }
}
