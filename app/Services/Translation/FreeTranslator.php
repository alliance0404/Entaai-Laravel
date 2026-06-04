<?php

namespace App\Services\Translation;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;

class FreeTranslator
{
    private string $target;
    private array $cache = [];
    private array $skipKeys = [
        'id',
        'slug',
        'code',
        'status',
        'type',
        'role',
        'token',
        'auth_token',
        'api_key',
        'access_token',
        'client_id',
        'webhook_url',
        'url',
        'image_url',
        'image_urls',
        'avatar',
        'avatar_path',
        'video_url',
        'video_path',
        'email',
        'phone',
        'phone_number',
        'owner_phone',
        'owner_number',
        'created_at',
        'updated_at',
        'expires_at',
        'starts_at',
        'ends_at',
        'path',
        'filename',
        'file',
    ];

    public function __construct(string $target)
    {
        $this->target = $target;
    }

    public function translatePayload(array $payload): array
    {
        return $this->translateNode($payload);
    }

    private function translateNode(mixed $value, ?string $key = null): mixed
    {
        if (is_array($value)) {
            $result = [];
            foreach ($value as $itemKey => $itemValue) {
                $result[$itemKey] = $this->translateNode($itemValue, is_string($itemKey) ? $itemKey : $key);
            }
            return $result;
        }

        if (!is_string($value)) {
            return $value;
        }

        if ($key !== null && $this->isSkipKey($key)) {
            return $value;
        }

        if (!$this->shouldTranslate($value)) {
            return $value;
        }

        return $this->translateString($value);
    }

    private function isSkipKey(string $key): bool
    {
        return in_array($key, $this->skipKeys, true);
    }

    private function shouldTranslate(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '' || mb_strlen($trimmed) < 2) {
            return false;
        }
        if (preg_match('/^https?:\\/\\//i', $trimmed)) {
            return false;
        }
        if (!preg_match('/[\\p{L}]/u', $trimmed)) {
            return false;
        }
        if (preg_match('/^[A-Z0-9_\\-]+$/', $trimmed) && !str_contains($trimmed, ' ')) {
            return false;
        }
        return true;
    }

    private function translateString(string $text): string
    {
        if (isset($this->cache[$text])) {
            return $this->cache[$text];
        }

        if (mb_strlen($text) > 500) {
            $translated = $this->translateLongText($text, 480);
            $this->cache[$text] = $translated;
            return $translated;
        }

        $translated = $this->translateSingle($text);
        $this->cache[$text] = $translated;
        return $translated;
    }

    private function translateSingle(string $text): string
    {
        $ttlSeconds = $this->cacheTtlSeconds();
        if ($ttlSeconds > 0) {
            $cacheKey = $this->cacheKey($text);
            $cached = Cache::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        $timeout = (int) env('TRANSLATE_TIMEOUT', 8);
        $baseUrls = $this->resolveLibreTranslateUrls();
        foreach ($baseUrls as $baseUrl) {
            $translated = $this->tryLibreTranslate($baseUrl, $text, $timeout);
            if ($translated !== null) {
                if ($ttlSeconds > 0) {
                    Cache::put($this->cacheKey($text), $translated, $ttlSeconds);
                }
                $this->cache[$text] = $translated;
                return $translated;
            }
        }

        try {
            $response = Http::timeout($timeout)->acceptJson()->get('https://translate.googleapis.com/translate_a/single', [
                'client' => 'gtx',
                'sl' => 'auto',
                'tl' => $this->target,
                'dt' => 't',
                'q' => $text,
            ]);
            if ($response->ok()) {
                $payload = $response->json();
                if (is_array($payload) && isset($payload[0]) && is_array($payload[0])) {
                    $translated = '';
                    foreach ($payload[0] as $piece) {
                        if (is_array($piece) && isset($piece[0])) {
                            $translated .= (string) $piece[0];
                        }
                    }
                    if ($translated !== '' && $translated !== $text) {
                        if ($ttlSeconds > 0) {
                            Cache::put($this->cacheKey($text), $translated, $ttlSeconds);
                        }
                        $this->cache[$text] = $translated;
                        return $translated;
                    }
                }
            }
        } catch (\Throwable $e) {
            // fall through
        }

        $source = $this->detectSource($text);
        if ($source !== $this->target) {
            try {
                $response = Http::timeout($timeout)->acceptJson()->get('https://api.mymemory.translated.net/get', [
                    'q' => $text,
                    'langpair' => $source . '|' . $this->target,
                ]);
                if ($response->ok()) {
                    $status = (int) ($response->json('responseStatus') ?? 0);
                    if ($status === 200) {
                        $translated = (string) ($response->json('responseData.translatedText') ?? '');
                        if ($translated !== '' && !$this->looksLikeMyMemoryError($translated)) {
                            if ($ttlSeconds > 0) {
                                Cache::put($this->cacheKey($text), $translated, $ttlSeconds);
                            }
                            $this->cache[$text] = $translated;
                            return $translated;
                        }
                    }
                }
            } catch (\Throwable $e) {
                // fall through
            }
        }

        return $text;
    }

    private function resolveLibreTranslateUrls(): array
    {
        $envUrls = (string) env('TRANSLATE_BASE_URLS', '');
        if ($envUrls !== '') {
            $urls = array_filter(array_map('trim', explode(',', $envUrls)));
            if (count($urls) > 0) {
                return $urls;
            }
        }
        $single = (string) env('TRANSLATE_BASE_URL', '');
        $defaults = [
            'https://libretranslate.de',
            'https://translate.astian.org',
            'https://libretranslate.com',
        ];
        if ($single !== '') {
            array_unshift($defaults, $single);
        }
        return array_values(array_unique($defaults));
    }

    private function tryLibreTranslate(string $baseUrl, string $text, int $timeout): ?string
    {
        $baseUrl = rtrim($baseUrl, '/');
        try {
            $response = Http::timeout($timeout)->acceptJson()->post($baseUrl . '/translate', [
                'q' => $text,
                'source' => 'auto',
                'target' => $this->target,
                'format' => 'text',
            ]);
            if ($response->ok()) {
                $translated = (string) ($response->json('translatedText') ?? '');
                if ($translated !== '' && $translated !== $text) {
                    return $translated;
                }
            }
        } catch (\Throwable $e) {
            // fall through
        }
        return null;
    }

    private function translateLongText(string $text, int $maxLen): string
    {
        $chunks = $this->splitTextIntoChunks($text, $maxLen);
        $translatedChunks = [];
        foreach ($chunks as $chunk) {
            if ($chunk === '') {
                continue;
            }
            $translatedChunks[] = $this->translateSingle($chunk);
        }
        return implode('', $translatedChunks);
    }

    private function splitTextIntoChunks(string $text, int $maxLen): array
    {
        $chunks = [];
        $offset = 0;
        $length = mb_strlen($text);

        while ($offset < $length) {
            $remaining = mb_substr($text, $offset);
            if (mb_strlen($remaining) <= $maxLen) {
                $chunks[] = $remaining;
                break;
            }

            $slice = mb_substr($text, $offset, $maxLen);
            $breakPos = $this->findLastBreakPosition($slice);
            if ($breakPos === 0) {
                $breakPos = $maxLen;
            }
            $chunks[] = mb_substr($text, $offset, $breakPos);
            $offset += $breakPos;
        }

        return $chunks;
    }

    private function findLastBreakPosition(string $text): int
    {
        $pattern = '/[\.\!\?\n،,;:]\s*$/u';
        $len = mb_strlen($text);
        for ($i = $len; $i > 0; $i--) {
            $candidate = mb_substr($text, 0, $i);
            if (preg_match($pattern, $candidate)) {
                return $i;
            }
        }
        return 0;
    }

    private function looksLikeMyMemoryError(string $text): bool
    {
        $upper = strtoupper($text);
        return str_contains($upper, 'QUERY LENGTH LIMIT EXCEEDED')
            || str_contains($upper, 'INVALID SOURCE LANGUAGE')
            || str_contains($upper, 'BAD REQUEST');
    }

    private function cacheKey(string $text): string
    {
        return 'translation:text:'.$this->target.':'.sha1($text);
    }

    private function cacheTtlSeconds(): int
    {
        return (int) env('TRANSLATION_TEXT_CACHE_TTL', 86400);
    }

    private function detectSource(string $text): string
    {
        if (preg_match('/[\\x{0600}-\\x{06FF}]/u', $text)) {
            return 'ar';
        }
        return 'en';
    }
}
