<?php

namespace App\Services\Integrations;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;

class GoogleServiceAccountService
{
    private ?array $credentials = null;
    private ?LoggerInterface $logger = null;

    public function isConfigured(): bool
    {
        return (bool) $this->credentials();
    }

    public function getAccessToken(array $scopes, ?string $subject = null): string
    {
        $credentials = $this->credentials();
        if (!$credentials) {
            throw new InvalidArgumentException('Google service account credentials are missing.');
        }

        return $this->getAccessTokenForCredentials($credentials, $scopes, $subject);
    }

    public function getAccessTokenForCredentials(array $credentials, array $scopes, ?string $subject = null): string
    {
        if (empty($credentials['client_email']) || empty($credentials['private_key'])) {
            throw new InvalidArgumentException('Google service account credentials are invalid.');
        }

        $scopes = array_values(array_filter($scopes));
        if (!$scopes) {
            throw new InvalidArgumentException('Google scopes are missing.');
        }

        $subject = $subject ?: config('services.google.impersonate');
        $cacheKey = $this->cacheKey($credentials['client_email'], $scopes, $subject);
        $cached = Cache::get($cacheKey);
        if ($cached) {
            return $cached;
        }

        $tokenUri = $credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token';
        $assertion = $this->buildJwtAssertion($credentials, $scopes, $subject, $tokenUri);
        $requestId = (string) Str::uuid();
        $start = microtime(true);
        $logger = $this->logger();

        $logger->info('google_sa_token_request', [
            'request_id' => $requestId,
            'client_email' => $credentials['client_email'],
            'subject' => $subject,
            'token_uri' => $tokenUri,
            'scopes' => $scopes,
        ]);

        $response = Http::asForm()->post($tokenUri, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion,
        ]);

        $logger->info('google_sa_token_response', [
            'request_id' => $requestId,
            'status' => $response->status(),
            'elapsed_ms' => (int) round((microtime(true) - $start) * 1000),
            'body' => $this->sanitizeTokenResponse($response->json()),
        ]);

        if (!$response->successful()) {
            throw new RuntimeException('Failed to fetch Google service account token.');
        }

        $token = $response->json('access_token');
        if (!$token) {
            throw new RuntimeException('Google service account token missing.');
        }

        $expiresIn = (int) ($response->json('expires_in') ?? 3600);
        $ttl = max(60, $expiresIn - 60);
        Cache::put($cacheKey, $token, now()->addSeconds($ttl));

        return $token;
    }

    private function buildJwtAssertion(array $credentials, array $scopes, ?string $subject, string $tokenUri): string
    {
        $now = time();
        $payload = [
            'iss' => $credentials['client_email'],
            'scope' => implode(' ', $scopes),
            'aud' => $tokenUri,
            'iat' => $now,
            'exp' => $now + 3600,
        ];

        if ($subject) {
            $payload['sub'] = $subject;
        }

        $header = ['alg' => 'RS256', 'typ' => 'JWT'];

        $segments = [
            $this->base64UrlEncode(json_encode($header)),
            $this->base64UrlEncode(json_encode($payload)),
        ];

        $signingInput = implode('.', $segments);
        $privateKey = $this->normalizePrivateKey($credentials['private_key']);
        $signature = '';
        $success = openssl_sign($signingInput, $signature, $privateKey, 'sha256');

        if (!$success) {
            throw new RuntimeException('Failed to sign Google service account JWT.');
        }

        $segments[] = $this->base64UrlEncode($signature);

        return implode('.', $segments);
    }

    private function credentials(): ?array
    {
        if ($this->credentials !== null) {
            return $this->credentials;
        }

        $json = config('services.google.service_account_json');
        $path = config('services.google.service_account_path');

        $data = null;
        if ($json) {
            $data = json_decode($json, true);
        } elseif ($path && is_readable($path)) {
            $data = json_decode(file_get_contents($path), true);
        }

        if (!is_array($data) || empty($data['client_email']) || empty($data['private_key'])) {
            $this->credentials = null;
            return null;
        }

        $this->credentials = $data;

        return $this->credentials;
    }

    private function normalizePrivateKey(string $privateKey): string
    {
        if (!str_contains($privateKey, "\n")) {
            $privateKey = str_replace('\\n', "\n", $privateKey);
        }

        return $privateKey;
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function cacheKey(string $clientEmail, array $scopes, ?string $subject): string
    {
        $keyParts = [
            $clientEmail,
            $subject ?? '',
            implode(' ', $scopes),
        ];

        return 'google_sa_token:'.md5(implode('|', $keyParts));
    }

    private function logger(): LoggerInterface
    {
        if ($this->logger) {
            return $this->logger;
        }

        $this->logger = Log::build([
            'driver' => 'single',
            'path' => storage_path('logs/google_api.log'),
            'level' => 'debug',
        ]);

        return $this->logger;
    }

    private function sanitizeTokenResponse(mixed $payload): mixed
    {
        if (!is_array($payload)) {
            return $payload;
        }

        foreach (['access_token', 'refresh_token', 'id_token', 'token'] as $key) {
            if (array_key_exists($key, $payload)) {
                $payload[$key] = 'REDACTED';
            }
        }

        return $payload;
    }
}
