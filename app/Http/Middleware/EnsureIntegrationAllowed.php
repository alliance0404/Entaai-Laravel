<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureIntegrationAllowed
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isStatusRequest($request)) {
            return $next($request);
        }
        $user = $request->user();
        if (!$user) {
            return $next($request);
        }

        $plan = $user->subscription?->plan;
        if (!$plan || !is_array($plan->allowed_integrations) || count($plan->allowed_integrations) === 0) {
            return $next($request);
        }

        $integrationIds = $this->resolveIntegrationIds($request);
        if (count($integrationIds) === 0) {
            return $next($request);
        }

        $allowed = (array) $plan->allowed_integrations;
        $hasAccess = false;
        foreach ($integrationIds as $integrationId) {
            if (in_array($integrationId, $allowed, true)) {
                $hasAccess = true;
                break;
            }
        }
        if (!$hasAccess) {
            return response()->json([
                'detail' => 'Integration is not allowed for the current plan.',
                'blocked' => array_values($integrationIds),
            ], 403);
        }

        return $next($request);
    }

    private function isStatusRequest(Request $request): bool
    {
        if (strtoupper($request->getMethod()) !== 'GET') {
            return false;
        }
        $path = trim($request->path(), '/');
        if (str_starts_with($path, 'api/')) {
            $path = substr($path, 4);
        }
        return str_starts_with($path, 'integrations/') && str_ends_with($path, '/status');
    }

    private function resolveIntegrationIds(Request $request): array
    {
        $path = trim($request->path(), '/');
        if (str_starts_with($path, 'api/')) {
            $path = substr($path, 4);
        }
        if (!str_starts_with($path, 'integrations/')) {
            return [];
        }
        $parts = explode('/', $path);
        $provider = $parts[1] ?? null;
        if (!$provider) {
            return [];
        }
        if ($provider === 'google') {
            $service = $parts[2] ?? null;
            $mapped = match ($service) {
                'calendar' => 'google-calendar',
                'drive' => 'google-drive',
                'sheets' => 'google-sheets',
                'gmail' => 'google-gmail',
                default => null,
            };
            return $mapped ? [$mapped] : [];
        }
        if ($provider === 'meta') {
            $channel = $parts[2] ?? null;
            if ($channel === 'whatsapp') {
                return ['meta-whatsapp', 'meta'];
            }
            if ($channel === 'messenger') {
                return ['meta', 'meta-messenger', 'meta-messenger-official'];
            }
            return ['meta'];
        }
        if ($provider === 'tiktok') {
            $action = $parts[2] ?? null;
            if ($action === 'message') {
                return ['tiktok-messaging', 'tiktok'];
            }
            return ['tiktok'];
        }
        return [$provider];
    }
}
