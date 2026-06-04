<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AgentTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;

class AgentTemplateController extends Controller
{
    public function index(): JsonResponse
    {
        $templates = AgentTemplate::query()
            ->orderBy('name')
            ->get()
            ->map(fn (AgentTemplate $template) => $this->transformTemplate($template))
            ->values();

        return response()->json($templates);
    }

    private function transformTemplate(AgentTemplate $template): array
    {
        $payload = $template->toArray();
        $config = is_array($template->template_config) ? $template->template_config : [];
        $integrationsRaw = $config['integrations'] ?? null;
        if (!is_array($integrationsRaw)) {
            return $payload;
        }

        $catalog = $this->integrationCredentialCatalog();
        $merged = [];
        foreach ($integrationsRaw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $row = $item;
            $rawId = (string) ($row['id'] ?? $row['integration_id'] ?? $row['key'] ?? '');
            if ($rawId === '') {
                continue;
            }
            $id = $this->normalizeIntegrationId($rawId);
            $row['id'] = $id;

            $mode = strtolower(trim((string) ($row['credential_mode'] ?? $row['credentialMode'] ?? '')));
            $defer = filter_var($row['defer_credentials_to_agent_builder'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $isAgentBuilder = ($mode === 'agent_builder') || ($defer === true);
            if ($isAgentBuilder) {
                $row['credentials'] = $this->normalizeCredentials($row['credentials'] ?? []);
                $defs = $this->normalizeCredentialFields(
                    $row['credential_fields']
                        ?? $row['credential_schema']
                        ?? $row['credentials_schema']
                        ?? $row['fields']
                        ?? []
                );
                if (empty($defs) && array_key_exists($id, $catalog)) {
                    $defs = $catalog[$id];
                }
                if (!empty($defs)) {
                    $row['credential_fields'] = $this->mergeDefaultsIntoFields(
                        $defs,
                        $row['credentials']
                    );
                }
            }

            if (!array_key_exists($id, $merged)) {
                $merged[$id] = $row;
                continue;
            }
            $merged[$id] = $this->mergeIntegrationRows($merged[$id], $row);
        }

        $config['integrations'] = array_values($merged);
        $payload['template_config'] = $config;

        return $payload;
    }

    private function normalizeIntegrationId(string $id): string
    {
        $value = strtolower(trim($id));
        return match ($value) {
            'whatsapp', 'apichat' => 'meta-whatsapp',
            'meta-messenger', 'meta-messenger-official' => 'meta',
            default => $value,
        };
    }

    private function normalizeCredentials(mixed $credentials): array
    {
        if (is_array($credentials)) {
            return Arr::undot($credentials);
        }
        if (is_string($credentials)) {
            $decoded = json_decode($credentials, true);
            if (is_array($decoded)) {
                return Arr::undot($decoded);
            }
        }
        return [];
    }

    private function normalizeCredentialFields(mixed $source): array
    {
        if (is_string($source) && $source !== '') {
            $decoded = json_decode($source, true);
            if (is_array($decoded)) {
                $source = $decoded;
            }
        }
        if (!is_array($source)) {
            return [];
        }

        $rows = [];
        foreach ($source as $key => $value) {
            if (is_array($value)) {
                $row = $value;
                $fieldKey = (string) ($row['key'] ?? $row['id'] ?? (is_string($key) ? $key : ''));
                if ($fieldKey === '') {
                    continue;
                }
                $row['key'] = $fieldKey;
                if (!isset($row['label']) || trim((string) $row['label']) === '') {
                    $row['label'] = $this->prettify($fieldKey);
                }
                $rows[] = $row;
                continue;
            }
            if (!is_string($key) || trim($key) === '') {
                continue;
            }
            $rows[] = [
                'key' => $key,
                'label' => $this->prettify($key),
                'default' => $value,
            ];
        }

        return $rows;
    }

    private function mergeDefaultsIntoFields(array $fields, array $credentials): array
    {
        $result = [];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $key = trim((string) ($field['key'] ?? $field['id'] ?? ''));
            if ($key === '') {
                continue;
            }
            $next = $field;
            if (array_key_exists($key, $credentials)) {
                $next['default'] = $credentials[$key];
            }
            $result[] = $next;
        }
        return $result;
    }

    private function mergeIntegrationRows(array $left, array $right): array
    {
        $out = $left;
        foreach (['name', 'requirements', 'flow_steps', 'behavior'] as $key) {
            $incoming = trim((string) ($right[$key] ?? ''));
            if ($incoming !== '') {
                $out[$key] = $incoming;
            }
        }
        foreach (['credential_mode', 'defer_credentials_to_agent_builder', 'enabled'] as $key) {
            if (array_key_exists($key, $right)) {
                $out[$key] = $right[$key];
            }
        }

        $outCredentials = $this->normalizeCredentials($out['credentials'] ?? []);
        $rightCredentials = $this->normalizeCredentials($right['credentials'] ?? []);
        $out['credentials'] = array_replace($outCredentials, $rightCredentials);

        $leftFields = $this->normalizeCredentialFields(
            $out['credential_fields']
                ?? $out['credential_schema']
                ?? $out['credentials_schema']
                ?? $out['fields']
                ?? []
        );
        $rightFields = $this->normalizeCredentialFields(
            $right['credential_fields']
                ?? $right['credential_schema']
                ?? $right['credentials_schema']
                ?? $right['fields']
                ?? []
        );
        $fieldMap = [];
        foreach ($leftFields as $row) {
            $key = (string) ($row['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $fieldMap[$key] = $row;
        }
        foreach ($rightFields as $row) {
            $key = (string) ($row['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $fieldMap[$key] = $row;
        }
        if (!empty($fieldMap)) {
            $out['credential_fields'] = $this->mergeDefaultsIntoFields(
                array_values($fieldMap),
                $out['credentials']
            );
        }

        return $out;
    }

    private function prettify(string $key): string
    {
        $clean = trim(str_replace(['_', '-'], ' ', $key));
        if ($clean === '') {
            return $key;
        }
        return collect(preg_split('/\s+/', $clean) ?: [])
            ->map(fn (string $part) => ucfirst(strtolower($part)))
            ->implode(' ');
    }

    private function integrationCredentialCatalog(): array
    {
        return [
            'meta-whatsapp' => [
                ['key' => 'waba_id', 'label' => 'WABA ID', 'type' => 'text', 'required' => true],
                ['key' => 'phone_number_id', 'label' => 'Phone number ID', 'type' => 'text', 'required' => true],
                ['key' => 'access_token', 'label' => 'Access token (optional)', 'type' => 'text', 'required' => false],
                ['key' => 'owner_phone', 'label' => 'Owner phone (E.164)', 'type' => 'text', 'required' => false],
                ['key' => 'receive_messages', 'label' => 'Receive messages', 'type' => 'toggle', 'default' => true, 'required' => false],
            ],
            'facebook-page' => [
                ['key' => 'page_id', 'label' => 'Page ID', 'type' => 'text', 'required' => true],
                ['key' => 'access_token', 'label' => 'Access token (optional)', 'type' => 'text', 'required' => false],
            ],
            'google-drive' => [
                ['key' => 'service_account_json', 'label' => 'Service account JSON', 'type' => 'textarea', 'required' => true],
                ['key' => 'impersonate_email', 'label' => 'Impersonate email', 'type' => 'text', 'required' => false],
                ['key' => 'scopes', 'label' => 'Scopes', 'type' => 'textarea', 'required' => false],
            ],
            'google-sheets' => [
                ['key' => 'service_account_json', 'label' => 'Service account JSON', 'type' => 'textarea', 'required' => true],
                ['key' => 'impersonate_email', 'label' => 'Impersonate email', 'type' => 'text', 'required' => false],
                ['key' => 'scopes', 'label' => 'Scopes', 'type' => 'textarea', 'required' => false],
            ],
            'google-calendar' => [
                ['key' => 'service_account_json', 'label' => 'Service account JSON', 'type' => 'textarea', 'required' => true],
                ['key' => 'impersonate_email', 'label' => 'Impersonate email', 'type' => 'text', 'required' => false],
                ['key' => 'scopes', 'label' => 'Scopes', 'type' => 'textarea', 'required' => false],
                ['key' => 'calendar_id', 'label' => 'Calendar ID (optional)', 'type' => 'text', 'required' => false],
            ],
            'google-gmail' => [
                ['key' => 'service_account_json', 'label' => 'Service account JSON', 'type' => 'textarea', 'required' => true],
                ['key' => 'impersonate_email', 'label' => 'Impersonate email', 'type' => 'text', 'required' => false],
                ['key' => 'scopes', 'label' => 'Scopes', 'type' => 'textarea', 'required' => false],
            ],
            'instagram-page' => [
                ['key' => 'instagram_user_id', 'label' => 'Instagram business user ID', 'type' => 'text', 'required' => true],
                ['key' => 'access_token', 'label' => 'Access token (optional)', 'type' => 'text', 'required' => false],
            ],
            'instagram-messaging' => [
                ['key' => 'instagram_user_id', 'label' => 'Instagram business user ID', 'type' => 'text', 'required' => true],
                ['key' => 'access_token', 'label' => 'Access token (optional)', 'type' => 'text', 'required' => false],
                ['key' => 'recipient_id', 'label' => 'Recipient ID (optional default)', 'type' => 'text', 'required' => false],
            ],
            'meta' => [
                ['key' => 'page_id', 'label' => 'Page ID', 'type' => 'text', 'required' => true],
                ['key' => 'access_token', 'label' => 'Access token', 'type' => 'text', 'required' => true],
                ['key' => 'recipient_psid', 'label' => 'Recipient PSID', 'type' => 'text', 'required' => false],
            ],
            'meta-messenger-official' => [
                ['key' => 'page_id', 'label' => 'Page ID', 'type' => 'text', 'required' => true],
                ['key' => 'access_token', 'label' => 'Access token', 'type' => 'text', 'required' => true],
                ['key' => 'recipient_psid', 'label' => 'Recipient PSID', 'type' => 'text', 'required' => false],
            ],
            'tiktok' => [
                ['key' => 'access_token', 'label' => 'Access token', 'type' => 'text', 'required' => true],
                ['key' => 'open_id', 'label' => 'Open ID (optional)', 'type' => 'text', 'required' => false],
                ['key' => 'publish_api_base', 'label' => 'Publish API base (optional)', 'type' => 'text', 'required' => false],
            ],
            'telegram' => [
                ['key' => 'auto_reply', 'label' => 'Auto-reply to incoming messages', 'type' => 'toggle', 'default' => true, 'required' => false],
                ['key' => 'bot_token', 'label' => 'Bot token', 'type' => 'text', 'required' => true],
                ['key' => 'webhook_url', 'label' => 'Webhook Url', 'type' => 'text', 'required' => false],
                ['key' => 'chat_id', 'label' => 'Chat ID', 'type' => 'text', 'required' => false],
            ],
        ];
    }
}
