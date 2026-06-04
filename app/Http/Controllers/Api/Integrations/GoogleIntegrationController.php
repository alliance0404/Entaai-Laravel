<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceIntegration;
use App\Services\Integrations\GoogleApiService;
use App\Services\Integrations\GoogleServiceAccountService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class GoogleIntegrationController extends Controller
{
    public function connect(
        Request $request,
        GoogleServiceAccountService $serviceAccount,
        ?string $service = null
    ): JsonResponse {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'access_token' => ['nullable', 'string'],
            'refresh_token' => ['nullable', 'string'],
            'expires_in' => ['nullable', 'integer'],
            'expires_at' => ['nullable', 'date'],
            'scopes' => ['nullable'],
            'impersonate' => ['nullable', 'string'],
            'service_account_json' => ['nullable'],
            'metadata' => ['nullable', 'array'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $provider = $this->resolveProvider($service);

        $integration = DeviceIntegration::firstOrNew([
            'device_id' => $device->id,
            'provider' => $provider,
        ]);

        $metadata = $integration->metadata;
        if (!is_array($metadata)) {
            $metadata = [];
        }

        if (array_key_exists('access_token', $data)) {
            $integration->access_token = $data['access_token'] ?: null;
        }
        if (array_key_exists('refresh_token', $data)) {
            $integration->refresh_token = $data['refresh_token'] ?: null;
        }

        $expiresAt = $data['expires_at'] ?? null;
        if (!$expiresAt && !empty($data['expires_in'])) {
            $expiresAt = now()->addSeconds((int) $data['expires_in']);
        }
        if ($expiresAt || array_key_exists('expires_at', $data)) {
            $integration->expires_at = $expiresAt;
        }

        if (array_key_exists('scopes', $data)) {
            $scopesValue = $this->normalizeScopes($data['scopes']);
            if ($scopesValue !== null) {
                $integration->scopes = $scopesValue;
            }
        }

        $serviceAccountRaw = null;
        if (array_key_exists('service_account_json', $data) || $request->has('service_account_json')) {
            $serviceAccountRaw = $data['service_account_json'] ?? $request->input('service_account_json');
            $decoded = null;

            if (is_string($serviceAccountRaw)) {
                $serviceAccountJson = trim($serviceAccountRaw);
                if ($serviceAccountJson === '') {
                    unset($metadata['service_account_json'], $metadata['service_account_source']);
                } else {
                    $serviceAccountJson = ltrim($serviceAccountJson, "\xEF\xBB\xBF");
                    $decoded = json_decode($serviceAccountJson, true);
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        return response()->json([
                            'detail' => 'Invalid Google service account JSON: '.json_last_error_msg(),
                        ], 422);
                    }
                }
            } elseif (is_array($serviceAccountRaw)) {
                $decoded = $serviceAccountRaw;
            } elseif ($serviceAccountRaw === null) {
                unset($metadata['service_account_json'], $metadata['service_account_source']);
            } else {
                return response()->json(['detail' => 'Invalid Google service account JSON.'], 422);
            }

            if ($decoded !== null) {
                if (
                    !is_array($decoded) ||
                    empty($decoded['client_email']) ||
                    empty($decoded['private_key'])
                ) {
                    return response()->json(['detail' => 'Invalid Google service account JSON.'], 422);
                }

                $metadata['service_account_json'] = Crypt::encryptString(json_encode($decoded));
                $metadata['service_account_source'] = 'device';
            }
        }

        $extraMetadata = $data['metadata'] ?? [];
        if (is_array($extraMetadata)) {
            $metadata = array_merge($metadata, $extraMetadata);
        }
        if (array_key_exists('impersonate', $data) || $request->has('impersonate')) {
            $impersonate = $data['impersonate'] ?? $request->input('impersonate');
            if ($impersonate) {
                $metadata['impersonate'] = $impersonate;
            } else {
                unset($metadata['impersonate']);
            }
        }

        $serviceAccountReady = $serviceAccount->isConfigured() || !empty($metadata['service_account_json']);

        if (empty($integration->access_token) && !$serviceAccountReady) {
            $rawValue = $serviceAccountRaw ?? ($data['service_account_json'] ?? null);
            $rawType = gettype($rawValue);
            $rawLength = is_string($rawValue) ? strlen($rawValue) : null;
            Log::warning('Google integration missing service account credentials.', [
                'device_id' => $data['device_id'] ?? null,
                'provider' => $provider,
                'service' => $service,
                'has_service_account_json' => array_key_exists('service_account_json', $data)
                    || $request->has('service_account_json'),
                'service_account_type' => $rawType,
                'service_account_length' => $rawLength,
                'request_keys' => array_keys($request->all()),
                'content_type' => $request->header('Content-Type'),
            ]);
            return response()->json(['detail' => 'Google service account is not configured.'], 422);
        }

        $metadata['auth_mode'] = !empty($integration->access_token) ? 'token' : 'service_account';
        $integration->metadata = $metadata;
        $integration->save();

        return response()->json(['status' => 'connected']);
    }

    public function status(
        Request $request,
        GoogleServiceAccountService $serviceAccount,
        ?string $service = null
    ): JsonResponse {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $provider = $this->resolveProvider($service);
        $integration = DeviceIntegration::where('device_id', $device->id)
            ->where('provider', $provider)
            ->first();

        $serviceAccountConfigured = $serviceAccount->isConfigured();
        if (!$serviceAccountConfigured && $integration) {
            $serviceAccountConfigured = $this->deviceHasServiceAccount($integration);
        }

        $authMode = $integration?->metadata['auth_mode'] ?? ($integration?->access_token ? 'token' : null);

        return response()->json([
            'connected' => (bool) $integration,
            'auth_mode' => $authMode,
            'expires_at' => $integration?->expires_at,
            'scopes' => $integration?->scopes,
            'service_account_configured' => $serviceAccountConfigured,
        ]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $provider = $this->resolveProvider($request->route('service'));
        DeviceIntegration::where('device_id', $device->id)
            ->where('provider', $provider)
            ->delete();

        return response()->json(['status' => 'disconnected']);
    }

    public function request(Request $request, GoogleApiService $api)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'base' => ['required', 'string'],
            'path' => ['required', 'string'],
            'method' => ['nullable', 'string'],
            'query' => ['nullable', 'array'],
            'body' => ['nullable', 'array'],
            'headers' => ['nullable', 'array'],
        ]);

        $device = $this->resolveDevice($request, $data['device_id']);
        $integration = $this->requireIntegration($device, 'google');

        $method = strtoupper($data['method'] ?? 'GET');
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return response()->json(['detail' => 'Unsupported HTTP method.'], 422);
        }

        try {
            $resp = $api->request(
                $integration,
                $method,
                $data['base'],
                $data['path'],
                $data['query'] ?? [],
                $data['body'] ?? null,
                $data['headers'] ?? []
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return $this->proxyResponse($resp);
    }

    public function listCalendars(Request $request, GoogleApiService $api)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
        ]);

        $integration = $this->requireServiceIntegration($request, $data['device_id'], 'calendar');

        return $this->proxyResponse(
            $api->request($integration, 'GET', 'calendar', '/users/me/calendarList')
        );
    }

    public function listEvents(Request $request, GoogleApiService $api)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'calendar_id' => ['required', 'string'],
            'time_min' => ['nullable', 'string'],
            'time_max' => ['nullable', 'string'],
            'max_results' => ['nullable', 'integer'],
        ]);

        $query = [
            'singleEvents' => true,
            'orderBy' => 'startTime',
        ];

        if (!empty($data['time_min'])) {
            $query['timeMin'] = $data['time_min'];
        }
        if (!empty($data['time_max'])) {
            $query['timeMax'] = $data['time_max'];
        }
        if (!empty($data['max_results'])) {
            $query['maxResults'] = $data['max_results'];
        }

        $integration = $this->requireServiceIntegration($request, $data['device_id'], 'calendar');

        $path = '/calendars/'.rawurlencode($data['calendar_id']).'/events';

        return $this->proxyResponse(
            $api->request($integration, 'GET', 'calendar', $path, $query)
        );
    }

    public function createEvent(Request $request, GoogleApiService $api)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'calendar_id' => ['required', 'string'],
            'event' => ['required', 'array'],
        ]);

        $integration = $this->requireServiceIntegration($request, $data['device_id'], 'calendar');

        $path = '/calendars/'.rawurlencode($data['calendar_id']).'/events';

        return $this->proxyResponse(
            $api->request($integration, 'POST', 'calendar', $path, [], $data['event'])
        );
    }

    public function getSheetValues(Request $request, GoogleApiService $api)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'spreadsheet_id' => ['required', 'string'],
            'range' => ['required', 'string'],
        ]);

        $integration = $this->requireServiceIntegration($request, $data['device_id'], 'sheets');

        $path = '/spreadsheets/'.rawurlencode($data['spreadsheet_id']).'/values/'.rawurlencode($data['range']);

        return $this->proxyResponse(
            $api->request($integration, 'GET', 'sheets', $path)
        );
    }

    public function appendSheetValues(Request $request, GoogleApiService $api)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'spreadsheet_id' => ['required', 'string'],
            'range' => ['required', 'string'],
            'values' => ['required', 'array'],
            'value_input_option' => ['nullable', 'string'],
            'insert_data_option' => ['nullable', 'string'],
        ]);

        $query = [
            'valueInputOption' => $data['value_input_option'] ?? 'RAW',
        ];

        if (!empty($data['insert_data_option'])) {
            $query['insertDataOption'] = $data['insert_data_option'];
        }

        $body = [
            'values' => $data['values'],
        ];

        $integration = $this->requireServiceIntegration($request, $data['device_id'], 'sheets');

        $path = '/spreadsheets/'.rawurlencode($data['spreadsheet_id']).'/values/'.rawurlencode($data['range']).':append';

        return $this->proxyResponse(
            $api->request($integration, 'POST', 'sheets', $path, $query, $body)
        );
    }

    public function sendGmail(Request $request, GoogleApiService $api)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'to' => ['required', 'string'],
            'subject' => ['required', 'string'],
            'body' => ['required', 'string'],
            'from' => ['nullable', 'string'],
            'cc' => ['nullable', 'string'],
            'bcc' => ['nullable', 'string'],
        ]);

        $raw = $this->buildRawEmail($data);

        $integration = $this->requireServiceIntegration($request, $data['device_id'], 'gmail');

        return $this->proxyResponse(
            $api->request($integration, 'POST', 'gmail', '/users/me/messages/send', [], [
                'raw' => $raw,
            ])
        );
    }

    public function listDriveFiles(Request $request, GoogleApiService $api)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'q' => ['nullable', 'string'],
            'page_size' => ['nullable', 'integer'],
        ]);

        $query = [
            'pageSize' => $data['page_size'] ?? 100,
            'fields' => 'files(id,name,mimeType,modifiedTime,webViewLink)',
        ];

        if (!empty($data['q'])) {
            $query['q'] = $data['q'];
        }

        $integration = $this->requireServiceIntegration($request, $data['device_id'], 'drive');

        return $this->proxyResponse(
            $api->request($integration, 'GET', 'drive', '/files', $query)
        );
    }

    public function uploadDriveFile(Request $request, GoogleApiService $api)
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'file' => ['required', 'file'],
            'name' => ['nullable', 'string'],
            'parents' => ['nullable', 'array'],
            'parents.*' => ['string'],
        ]);

        $integration = $this->requireServiceIntegration($request, $data['device_id'], 'drive');

        $file = $request->file('file');
        $filename = $data['name'] ?? $file->getClientOriginalName() ?? 'upload';
        $mime = $file->getClientMimeType() ?: 'application/octet-stream';
        $content = file_get_contents($file->getRealPath());

        $metadata = [];
        if (!empty($data['parents'])) {
            $metadata['parents'] = $data['parents'];
        }

        $response = $api->uploadDriveMultipart(
            $integration,
            $filename,
            $mime,
            $content,
            $metadata
        );

        return $this->proxyResponse($response);
    }

    private function resolveDevice(Request $request, int $deviceId): Device
    {
        return $request->user()->devices()->whereKey($deviceId)->firstOrFail();
    }

    private function resolveProvider(?string $service): string
    {
        $service = strtolower((string) $service);

        return match ($service) {
            'calendar' => 'google_calendar',
            'drive' => 'google_drive',
            'sheets' => 'google_sheets',
            'gmail' => 'google_gmail',
            '', 'workspace', 'google' => 'google',
            default => 'google',
        };
    }

    private function requireServiceIntegration(
        Request $request,
        int $deviceId,
        string $service
    ): DeviceIntegration {
        $device = $this->resolveDevice($request, $deviceId);
        $provider = $this->resolveProvider($service);

        return $this->requireIntegration($device, $provider);
    }

    private function requireIntegration(Device $device, string $provider): DeviceIntegration
    {
        return DeviceIntegration::where('device_id', $device->id)
            ->where('provider', $provider)
            ->firstOrFail();
    }

    private function buildRawEmail(array $data): string
    {
        $lines = [
            'To: '.$data['to'],
            'Subject: '.$data['subject'],
        ];

        if (!empty($data['from'])) {
            $lines[] = 'From: '.$data['from'];
        }
        if (!empty($data['cc'])) {
            $lines[] = 'Cc: '.$data['cc'];
        }
        if (!empty($data['bcc'])) {
            $lines[] = 'Bcc: '.$data['bcc'];
        }

        $lines[] = 'MIME-Version: 1.0';
        $lines[] = 'Content-Type: text/plain; charset=UTF-8';
        $lines[] = '';
        $lines[] = $data['body'];

        $raw = implode("\r\n", $lines);

        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function proxyResponse($response)
    {
        $contentType = (string) $response->header('Content-Type', '');
        if (str_contains($contentType, 'application/json')) {
            return response()->json($response->json(), $response->status());
        }

        return response($response->body(), $response->status())
            ->header('Content-Type', $contentType ?: 'text/plain');
    }

    private function normalizeScopes(mixed $scopes): ?string
    {
        if (is_array($scopes)) {
            $scopes = array_values(array_filter($scopes));
            return $scopes ? implode(' ', $scopes) : null;
        }

        if (is_string($scopes)) {
            $scopes = trim($scopes);
            return $scopes !== '' ? $scopes : null;
        }

        return null;
    }

    private function deviceHasServiceAccount(DeviceIntegration $integration): bool
    {
        $metadata = $integration->metadata;
        if (!is_array($metadata)) {
            return false;
        }

        $encrypted = $metadata['service_account_json'] ?? null;
        if (!$encrypted || !is_string($encrypted)) {
            return false;
        }

        try {
            $json = Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            return false;
        }

        $decoded = json_decode($json, true);
        return is_array($decoded) && !empty($decoded['client_email']) && !empty($decoded['private_key']);
    }
}
