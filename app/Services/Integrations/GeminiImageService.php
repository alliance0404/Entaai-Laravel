<?php

namespace App\Services\Integrations;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class GeminiImageService
{
    public function generate(string $apiKey, string $model, string $prompt, ?array $inlineImage = null): Response
    {
        $parts = [];
        if ($inlineImage && !empty($inlineImage['data'])) {
            $parts[] = [
                'inline_data' => [
                    'mime_type' => $inlineImage['mime_type'] ?? 'image/png',
                    'data' => $inlineImage['data'],
                ],
            ];
        }
        $parts[] = ['text' => $prompt];

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        ...$parts,
                    ],
                ],
            ],
            'generationConfig' => [
                'responseModalities' => ['TEXT', 'IMAGE'],
            ],
        ];

        $primary = $this->postGenerateContent($this->baseUrl(), $apiKey, $model, $payload);
        if ($primary->status() === 404) {
            $fallback = $this->fallbackBaseUrl($this->baseUrl());
            if ($fallback) {
                return $this->postGenerateContent($fallback, $apiKey, $model, $payload);
            }
        }

        return $primary;
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
    }

    public function inlineImageFromUrl(?string $url): ?array
    {
        if (!$url) {
            return null;
        }
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $response = Http::withOptions(['decode_content' => false])
            ->timeout(20)
            ->get($url);
        if (!$response->successful()) {
            return null;
        }

        $mime = (string) $response->header('Content-Type');
        if ($mime === '') {
            $mime = 'image/png';
        }
        if (!str_starts_with($mime, 'image/')) {
            return null;
        }

        $binary = $response->body();
        if ($binary === '') {
            return null;
        }
        $maxBytes = (int) config('services.gemini.max_inline_bytes', 4 * 1024 * 1024);
        if ($maxBytes > 0 && strlen($binary) > $maxBytes) {
            return null;
        }

        return [
            'mime_type' => $mime,
            'data' => base64_encode($binary),
        ];
    }

    private function postGenerateContent(string $baseUrl, string $apiKey, string $model, array $payload): Response
    {
        $path = $this->normalizeModelPath($model);

        return Http::withHeaders([
            'x-goog-api-key' => $apiKey,
            'Accept' => 'application/json',
        ])->timeout($this->timeout())
            ->post(rtrim($baseUrl, '/').'/'.$path.':generateContent', $payload);
    }

    private function normalizeModelPath(string $model): string
    {
        $model = trim($model);
        if ($model === '') {
            $model = 'gemini-2.5-flash-image';
        }
        if (str_contains($model, '/')) {
            return ltrim($model, '/');
        }
        return 'models/'.$model;
    }

    private function fallbackBaseUrl(string $baseUrl): ?string
    {
        if (str_contains($baseUrl, '/v1beta')) {
            return str_replace('/v1beta', '/v1', $baseUrl);
        }
        if (str_contains($baseUrl, '/v1')) {
            return str_replace('/v1', '/v1beta', $baseUrl);
        }
        return null;
    }

    private function timeout(): int
    {
        return (int) config('services.gemini.timeout', 45);
    }
}
