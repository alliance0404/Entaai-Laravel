Project Summary - laravel-agent (agent)
Purpose: Laravel API backend for auth, agents, devices, integrations, billing, and admin.

Key paths:
- routes/api.php: public and authenticated API routes.
- app/Http/Controllers/Api/BuilderProxyController.php: proxies requests to the Python AI server.
- app/Services/Integrations/*: integration clients (WhatsApp/Telegram/Google/Meta/Gemini).
- app/Models/*: core DB models (Agent, Device, IntegrationMessage, TokenTransaction, etc.).
- app/Http/Controllers/Api/Integrations/*: integration endpoints and status/connect flows.

Runtime:
- Server path: /home/abdullah/hotels-task/assistant-agent
- Public API base: https://assistant-agent.entaai.net/api

Server access:
- Host: 191.101.80.47
- User: root
- SSH key: /home/mohamed-samer/Downloads/entaai_deploy_key
- Project path: /home/abdullah/hotels-task/assistant-agent

Integration flow (high level):
- UI calls /api/integrations/* endpoints.
- These controllers use Services/Integrations/* to talk to external providers.

AI builder flow (high level):
- UI calls /api/ai/* endpoints.
- BuilderProxyController forwards to the Python AI server and returns results to UI.

Common env/config:
- config/services.php: AI builder URL and third-party keys.
- .env: DB, Redis, queue, integrations, and AI builder URLs.

Build/deploy notes:
- Typical Laravel deploy (composer install, migrate, config cache, etc.).
- PHP-FPM/Apache config served under assistant-agent.entaai.net.

Update (2026-02-07): Template config storage
- `agent_templates` now supports `template_config` (JSON) for full template builder payloads.
- Admin template create/update endpoints accept `template_config` as JSON string or array.

Update (2026-02-07): Super Admin Template/Builder Bypass
- `app/Services/Billing/BillingService.php`: super_admin now always passes `hasBalance()` / `useBalance()` (no 402 insufficient-balance for builder/template operations).
- `app/Http/Controllers/Api/BuilderProxyController.php`: super_admin bypasses plan `allowed_integrations` enforcement in `runAgent()` / `runAgentStream()`, so template/agent builder can test any integration without 403 blocks.

Update (2026-02-07): Admin Integration Catalog Delete Is Idempotent
- `app/Http/Controllers/Api/Admin/AdminIntegrationCatalogController.php`: `destroy()` no longer relies on route-model binding for `GlobalIntegration`; it deletes by id when present and returns `{ok:true}` even if the record is already gone, preventing admin delete from failing with a 404 "No query results...".

Update (2026-02-08): Super Admin Balance Bypass (Image Generation)
- `app/Http/Controllers/Api/Integrations/GeminiImageIntegrationController.php`: super admins no longer get blocked by the pre-check cost/balance gate when generating images. The controller now forces `cost=0` for super_admin so template/builder flows that trigger image tools won't return 402.

Update (2026-02-08): Super Admin Balance Bypass (Builder Proxy)
- `app/Http/Controllers/Api/BuilderProxyController.php`: super_admin now bypasses balance checks for builder proxy operations (`generateFlowSteps`, `runAgent`, `runAgentStream`, `transcribe`, `speak`), preventing template creation / agent builder from failing with 402 “Insufficient balance”.

Update (2026-02-08): Integration Catalog Collection Endpoint Is Idempotent
- `app/Http/Controllers/Api/IntegrationCatalogController.php`: `collection()` no longer uses implicit route-model binding for `GlobalIntegration`, so requests for deleted/missing integrations return a clean 404 instead of throwing a “No query results...” exception.

Update (2026-02-08): Proxy Agent Context For Update Builder
- `routes/api.php`: added `GET /ai/agents/{name}/context` route.
- `app/Http/Controllers/Api/BuilderProxyController.php`: added `getAgentContext()` to proxy the authenticated request to the AI server `/agents/{name}/context` (includes `device_id` and `api_base`) so the dashboard can hydrate older assistants even if DB `agent.config` is empty.
