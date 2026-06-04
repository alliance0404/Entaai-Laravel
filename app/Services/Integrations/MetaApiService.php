<?php

namespace App\Services\Integrations;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class MetaApiService
{
    public function buildAuthUrl(string $state, array $scopes): string
    {
        $params = [
            'client_id' => config('services.meta.app_id'),
            'redirect_uri' => config('services.meta.redirect'),
            'response_type' => 'code',
            'state' => $state,
            'scope' => implode(',', $scopes),
        ];

        return 'https://www.facebook.com/'.config('services.meta.version', 'v20.0').'/dialog/oauth?'
            .http_build_query($params);
    }

    public function exchangeCode(string $code): array
    {
        $response = Http::get($this->baseUrl().'/oauth/access_token', [
            'client_id' => config('services.meta.app_id'),
            'client_secret' => config('services.meta.app_secret'),
            'redirect_uri' => config('services.meta.redirect'),
            'code' => $code,
        ]);

        return [
            'ok' => $response->successful(),
            'data' => $response->json(),
            'status' => $response->status(),
        ];
    }

    public function exchangeLongLivedToken(string $shortToken): array
    {
        $response = Http::get($this->baseUrl().'/oauth/access_token', [
            'grant_type' => 'fb_exchange_token',
            'client_id' => config('services.meta.app_id'),
            'client_secret' => config('services.meta.app_secret'),
            'fb_exchange_token' => $shortToken,
        ]);

        return [
            'ok' => $response->successful(),
            'data' => $response->json(),
            'status' => $response->status(),
        ];
    }

    public function get(string $token, string $path, array $params = []): Response
    {
        $params['access_token'] = $token;

        return Http::get($this->baseUrl().'/'.ltrim($path, '/'), $params);
    }

    public function post(string $token, string $path, array $params = []): Response
    {
        $params['access_token'] = $token;

        return Http::asForm()->post($this->baseUrl().'/'.ltrim($path, '/'), $params);
    }

    public function postJson(string $token, string $path, array $body = []): Response
    {
        return Http::asJson()->post(
            $this->baseUrl().'/'.ltrim($path, '/'),
            $body + ['access_token' => $token]
        );
    }

    private function baseUrl(): string
    {
        return 'https://graph.facebook.com/'.config('services.meta.version', 'v20.0');
    }
}
