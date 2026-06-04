<?php

namespace App\Http\Middleware;

use App\Services\Translation\FreeTranslator;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class TranslateResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (!$response instanceof JsonResponse) {
            return $response;
        }

        $target = $this->resolveLanguage($request);
        if ($target === 'en' || $target === '') {
            return $response;
        }

        $data = $response->getData(true);
        if (!is_array($data)) {
            return $response;
        }

        $cacheKey = $this->buildCacheKey($request, $target, $data);
        $ttlSeconds = (int) env('TRANSLATION_CACHE_TTL', 43200);
        if ($ttlSeconds > 0) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                $response->setData($cached);
                $response->headers->set('X-Translated-Language', $target);
                $response->headers->set('X-Translation-Cache', 'hit');
                return $response;
            }
        }

        $translator = new FreeTranslator($target);
        $translated = $translator->translatePayload($data);
        $response->setData($translated);
        $response->headers->set('X-Translated-Language', $target);
        if ($ttlSeconds > 0) {
            Cache::put($cacheKey, $translated, $ttlSeconds);
            $response->headers->set('X-Translation-Cache', 'miss');
        }
        return $response;
    }

    private function resolveLanguage(Request $request): string
    {
        $lang = (string) $request->header('X-Language', '');
        if ($lang === '') {
            $accept = (string) $request->header('Accept-Language', '');
            $lang = explode(',', $accept)[0] ?? '';
        }
        $lang = strtolower(trim($lang));
        if ($lang === '') {
            return '';
        }
        if (str_contains($lang, '-')) {
            $lang = explode('-', $lang)[0];
        }
        return $lang;
    }

    private function buildCacheKey(Request $request, string $target, array $data): string
    {
        $path = $request->getPathInfo();
        $query = http_build_query($request->query());
        $payload = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        $hash = sha1($payload);
        return 'translation:payload:'
            .$target.':'
            .sha1($path.'?'.$query.'|'.$hash);
    }
}
