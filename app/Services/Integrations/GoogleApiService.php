<?php

namespace App\Services\Integrations;

use App\Models\DeviceIntegration;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

class GoogleApiService
{
    private ?LoggerInterface $logger = null;

    public function __construct(private GoogleServiceAccountService $serviceAccount)
    {
    }

    public function request(
        DeviceIntegration $integration,
        string $method,
        string $baseKey,
        string $path,
        array $query = [],
        ?array $body = null,
        array $headers = []
    ): Response {
        $accessToken = $this->resolveAccessToken($integration);
        $url = $this->buildUrl($baseKey, $path);
        $query = $this->normalizeQueryBooleans($query);

        $options = ['query' => $query];
        if ($body !== null) {
            $options['json'] = $body;
        }

        $requestId = (string) Str::uuid();
        $start = microtime(true);
        $logger = $this->logger();

        $logger->info('google_api_request', [
            'request_id' => $requestId,
            'device_id' => $integration->device_id,
            'provider' => $integration->provider,
            'auth_mode' => $integration->metadata['auth_mode'] ?? ($integration->access_token ? 'token' : null),
            'impersonate' => $integration->metadata['impersonate'] ?? null,
            'scopes' => $this->resolveScopes($integration),
            'method' => strtoupper($method),
            'url' => $url,
            'query' => $query,
            'headers' => $this->sanitizeHeaders($headers),
            'body' => $this->sanitizePayload($body),
        ]);

        try {
            $response = Http::withToken($accessToken)
                ->withHeaders($headers)
                ->send(strtoupper($method), $url, $options);
        } catch (\Throwable $exc) {
            $logger->error('google_api_request_failed', [
                'request_id' => $requestId,
                'elapsed_ms' => (int) round((microtime(true) - $start) * 1000),
                'error' => $exc->getMessage(),
            ]);
            throw $exc;
        }

        $logger->info('google_api_response', [
            'request_id' => $requestId,
            'status' => $response->status(),
            'elapsed_ms' => (int) round((microtime(true) - $start) * 1000),
            'headers' => $this->sanitizeHeaders($response->headers()),
            'body' => $this->sanitizeResponseBody($response->body()),
        ]);

        return $response;
    }

    private function normalizeQueryBooleans(array $query): array
    {
        $normalize = function (mixed $value) use (&$normalize): mixed {
            if (is_bool($value)) {
                return $value ? 'true' : 'false';
            }
            if (is_array($value)) {
                $out = [];
                foreach ($value as $key => $item) {
                    $out[$key] = $normalize($item);
                }
                return $out;
            }
            return $value;
        };

        return $normalize($query);
    }

    public function uploadDriveMultipart(
        DeviceIntegration $integration,
        string $filename,
        string $mimeType,
        string $content,
        array $metadata = []
    ): Response {
        $accessToken = $this->resolveAccessToken($integration);
        $boundary = 'batch_'.Str::random(16);

        $meta = array_merge(['name' => $filename], $metadata);
        $metaJson = json_encode($meta);

        $body = "--{$boundary}\r\n";
        $body .= "Content-Type: application/json; charset=UTF-8\r\n\r\n";
        $body .= $metaJson."\r\n";
        $body .= "--{$boundary}\r\n";
        $body .= "Content-Type: {$mimeType}\r\n\r\n";
        $body .= $content."\r\n";
        $body .= "--{$boundary}--";

        $url = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart';

        $requestId = (string) Str::uuid();
        $start = microtime(true);
        $logger = $this->logger();

        $logger->info('google_drive_upload_request', [
            'request_id' => $requestId,
            'device_id' => $integration->device_id,
            'provider' => $integration->provider,
            'auth_mode' => $integration->metadata['auth_mode'] ?? ($integration->access_token ? 'token' : null),
            'impersonate' => $integration->metadata['impersonate'] ?? null,
            'scopes' => $this->resolveScopes($integration),
            'url' => $url,
            'filename' => $filename,
            'mime_type' => $mimeType,
            'metadata' => $this->sanitizePayload($metadata),
            'content_bytes' => strlen($content),
        ]);

        try {
            $response = Http::withToken($accessToken)
            ->withHeaders([
                'Content-Type' => "multipart/related; boundary={$boundary}",
            ])
            ->send('POST', $url, ['body' => $body]);
        } catch (\Throwable $exc) {
            $logger->error('google_drive_upload_failed', [
                'request_id' => $requestId,
                'elapsed_ms' => (int) round((microtime(true) - $start) * 1000),
                'error' => $exc->getMessage(),
            ]);
            throw $exc;
        }

        $logger->info('google_drive_upload_response', [
            'request_id' => $requestId,
            'status' => $response->status(),
            'elapsed_ms' => (int) round((microtime(true) - $start) * 1000),
            'headers' => $this->sanitizeHeaders($response->headers()),
            'body' => $this->sanitizeResponseBody($response->body()),
        ]);

        return $response;
    }

    private function resolveAccessToken(DeviceIntegration $integration): string
    {
        if ($integration->access_token && !$this->tokenExpired($integration)) {
            return $integration->access_token;
        }

        $credentials = $this->resolveServiceAccountCredentials($integration);
        if ($credentials) {
            $scopes = $this->resolveScopes($integration);
            $metadata = $integration->metadata;
            $subject = is_array($metadata) ? ($metadata['impersonate'] ?? null) : null;

            return $this->serviceAccount->getAccessTokenForCredentials($credentials, $scopes, $subject);
        }

        if ($this->serviceAccount->isConfigured()) {
            $scopes = $this->resolveScopes($integration);
            $metadata = $integration->metadata;
            $subject = is_array($metadata) ? ($metadata['impersonate'] ?? null) : null;

            return $this->serviceAccount->getAccessToken($scopes, $subject);
        }

        throw new InvalidArgumentException('Missing or expired Google access token.');
    }

    private function buildUrl(string $baseKey, string $path): string
    {
        $baseKey = strtolower($baseKey);
        $base = match ($baseKey) {
            'calendar' => 'https://www.googleapis.com/calendar/v3',
            'drive' => 'https://www.googleapis.com/drive/v3',
            'sheets' => 'https://sheets.googleapis.com/v4',
            'gmail' => 'https://gmail.googleapis.com/gmail/v1',
            'googleapis' => 'https://www.googleapis.com',
            default => null,
        };

        if (!$base) {
            throw new InvalidArgumentException('Unsupported Google API base.');
        }

        return rtrim($base, '/').'/'.ltrim($path, '/');
    }

    private function tokenExpired(DeviceIntegration $integration): bool
    {
        if (!$integration->expires_at) {
            return false;
        }

        return $integration->expires_at->copy()->subMinutes(1)->isPast();
    }

    private function resolveScopes(DeviceIntegration $integration): array
    {
        $integrationScopes = $this->parseScopesValue($integration->scopes);
        if ($integrationScopes) {
            return $integrationScopes;
        }

        $configScopes = $this->parseScopesValue(config('services.google.scopes'));
        if ($configScopes) {
            return $configScopes;
        }

        return $this->defaultScopesForProvider($integration->provider);
    }

    private function parseScopesValue(mixed $scopes): array
    {
        if (is_array($scopes)) {
            return array_values(array_filter($scopes));
        }

        if (!is_string($scopes)) {
            return [];
        }

        $scopes = trim($scopes);
        if ($scopes === '') {
            return [];
        }

        $decoded = json_decode($scopes, true);
        if (is_array($decoded)) {
            return array_values(array_filter($decoded));
        }

        return preg_split('/[,\s]+/', $scopes, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private function defaultScopesForProvider(string $provider): array
    {
        $provider = strtolower($provider);

        return match ($provider) {
            'google_calendar' => ['https://www.googleapis.com/auth/calendar'],
            'google_drive' => ['https://www.googleapis.com/auth/drive'],
            'google_sheets' => ['https://www.googleapis.com/auth/spreadsheets'],
            'google_gmail' => ['https://mail.google.com/'],
            default => $this->defaultScopes(),
        };
    }

    private function defaultScopes(): array
    {
        return [
            'https://www.googleapis.com/auth/calendar',
            'https://www.googleapis.com/auth/spreadsheets',
            'https://www.googleapis.com/auth/drive',
            'https://mail.google.com/',
        ];
    }

    private function resolveServiceAccountCredentials(DeviceIntegration $integration): ?array
    {
        $metadata = $integration->metadata;
        if (!is_array($metadata)) {
            return null;
        }

        $encrypted = $metadata['service_account_json'] ?? null;
        if (!$encrypted || !is_string($encrypted)) {
            return null;
        }

        try {
            $json = Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            return null;
        }

        $credentials = json_decode($json, true);
        if (!is_array($credentials) || empty($credentials['client_email']) || empty($credentials['private_key'])) {
            return null;
        }

        return $credentials;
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

    private function sanitizeHeaders(array $headers): array
    {
        $sanitized = [];
        foreach ($headers as $key => $value) {
            $lower = strtolower((string) $key);
            if ($lower === 'authorization') {
                $sanitized[$key] = 'REDACTED';
                continue;
            }
            $sanitized[$key] = $value;
        }
        return $sanitized;
    }

    private function sanitizePayload(mixed $payload): mixed
    {
        if (!is_array($payload)) {
            return $payload;
        }

        $redactedKeys = [
            'access_token',
            'refresh_token',
            'id_token',
            'token',
            'private_key',
            'assertion',
        ];

        $clean = [];
        foreach ($payload as $key => $value) {
            if (in_array((string) $key, $redactedKeys, true)) {
                $clean[$key] = 'REDACTED';
                continue;
            }
            $clean[$key] = $value;
        }
        return $clean;
    }

    private function sanitizeResponseBody(string $body): string|array
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return '';
        }

        $decoded = json_decode($trimmed, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $this->sanitizePayload($decoded);
        }

        return Str::limit($body, 20000, '...[truncated]');
    }
}
