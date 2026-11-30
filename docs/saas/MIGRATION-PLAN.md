# Sahdev → SaaS: Sahdev Cloud + WHMCS Connector v6 — Migration Plan

## Context

Sahdev 5.0.3 is a self-contained WHMCS addon. Every AI call, prompt, parser, agent loop and automation
decision runs inside the customer's WHMCS, so it cannot be sold to other hosting companies: the full
code and prompt IP ship with it, there is no licensing (nothing in the code today), and AI cost cannot
be metered.

The goal is to split Sahdev into two products:
- **Sahdev Cloud** (new, Laravel 11 / PHP 8.3). It holds all core processing, licensing,
  metering and credits, the AI-provider registry, a tenant portal and a super-admin console.
- **Sahdev Connector** (this repo, WHMCS addon v6.0, same `modules/addons/sahdevcloud/` folder).
  - It keeps every UI surface, every `tblsahdevcli_*` table, every data-gathering pipeline, hooks, cron,
    live chat, the mobile API and the Copilot write path (proposals, journal, rollback).
  - It sends context to Cloud, then persists and renders what comes back.
  - WHMCS installs are authorised by **license key + allowed domain(s)**.

Hard requirements:
- No feature, flow or code path is left unmigrated.
- Staff, clients and the mobile app see the same behaviour and the same JSON contracts.

Decisions made:
- **Stack:** Laravel 11 + PHP 8.3. Port `lib/` close to verbatim.
- **AI keys:** platform providers paid with credits, **plus BYOK** (tenant keys and LM Studio) for a platform fee per request.
- **Billing:** sold through the vendor's own WHMCS, via a new `sahdevlicense` provisioning module.
- **Data split:** prompts, personas, intents, client-chat prompts, diagnostic prompts and KB runbooks
  live on Cloud. Operational data stays in WHMCS. Cloud keeps request metadata, the usage ledger and,
  only if the tenant opts in, AI audit bodies.
- **`saas2/` is ignored.** It was an abandoned Laravel + Postgres attempt, and only runtime artefacts were committed, so we start clean.

Defaults I chose (change them before execution if you want):
- Cloud lives in a **sibling repo** `E:\MainStream\Code\sahdev-cloud`, because this repo's root is the deployable module folder.
- The connector is shipped unencoded. Enforcement comes from processing being server-side; ionCube is optional later.
- AI paths that are already broken are **fixed during the port** (list in §8). Parity means the intended behaviour.

---

## 1. Target architecture

```
 Admin browser / client widget / external embed        Flutter staff app
      │ same sahdev_act + JSON contracts                     │ same mobile_* contracts
      ▼                                                      ▼
┌──────────── WHMCS + Sahdev Connector v6 (modules/addons/sahdevcloud) ─────────────┐
│ hooks.php UI · AdminController pages · ajax.php gate (same order/RBAC/CSRF)  │
│ All 44 tblsahdevcli_* tables · cache · rate limits · chat quotas                │
│ Context gatherers (unchanged): TicketDataExtractor (+PII scrub),             │
│   ClientAccountEnrichment, CopilotRecords/DatabasePolicy, ClientChatScope,   │
│   ProductDomainCatalog, RAG candidate fetch, WebsiteDataSources, telemetry   │
│ Writes (unchanged): CopilotOperationService, localAPI calls                  │
│ NEW lib/Cloud/: CloudClient, CloudProvider, LicenseGuard, AgentStepRunner,   │
│   RelayExecutor, CloudJobs, CloudErrorMapper, CloudSync                      │
└───────────────────────────────┬──────────────────────────────────────────────┘
          outbound HTTPS only, HMAC-signed (WHMCS never needs to be reachable)
                                ▼
┌──────────────────────────── Sahdev Cloud (Laravel 11) ───────────────────────┐
│ /api/v1 gateway: license+domain → tenant rate limit → credit reserve/settle  │
│ AI Engine (ported): prompt library + overrides, provider classes, fallback   │
│   stacks, parsers, scorers, insights, autopilot decisioning, Copilot loop,   │
│   live-chat reply, diagnostics planner+recipes, incident/timeline/anomaly    │
│ Relays: ToolsAPI proxy (vendor key), FCM push relay (vendor Firebase),       │
│   OpenRouter model catalogue                                                 │
│ Ledger · provider/model/pricing registry · Horizon jobs · audit/request logs │
│ Filament 3: Tenant portal · Super-admin console · Admin API (billing module) │
└──────────────────────────────────────────────────────────────────────────────┘
```

### Boundary rule: context in, decision out
- **Stays in the Connector:** anything that reads or writes the WHMCS DB, calls `localAPI`, uses
  `tblservers` credentials, or touches the browser or session.
- **Moves to Cloud:** anything that resolves prompts, calls a model, parses, scores, classifies,
  plans or decides, or that needs vendor credentials (ToolsAPI key, Firebase project, the
  OpenRouter referer `sahdev.hostingspell.com`).
- **Interpretation logic moves; data aggregation stays.** Interpretation means
  IncidentDetectionService clustering, CaseTimelineInterpreter and MetricsIntelligenceService anomaly
  detection. Aggregation stays as connector SQL.
- **Cache first.** Connector caches (`tblsahdevcli_cache`, `tool_cache`) are checked **before** calling
  Cloud, so cache hits stay free, as they are today.
- **PII scrubbing** (`TicketDataExtractor` :863, compliance toggles) stays in the connector, before any
  data leaves WHMCS. Cloud runs a second redaction pass before it writes any log.

### The seam: swap at the provider interface
- Add `lib/Cloud/CloudProvider` implementing `AIProviderInterface` plus `generateChat`.
  - It sends `{task, context, settings_subset, tone, instruction, route}` to Cloud.
  - Cloud resolves the prompt, the provider stack and the fallback.
- `AIController`, `CronProcessor`, `AutopilotProcessor`, `ChatService`, `DiagnosticWorkflow` and
  `MobileApiService` keep their public method signatures. Only provider construction and prompt loading
  (`getProviderStackForTask`, `loadPromptTemplates`, `resolveChatProvider`, `initProvider`,
  `resolveAutopilotProvider`, `initPrimaryProvider`) are replaced with Cloud calls.
- `ajax.php`, `hooks.php` and the JS stay untouched apart from the new license and credit UI.

### Agent loops (Copilot), connector-driven
1. The connector sends `POST /v1/agent/copilot/step {run_id?, message | tool_results, context, fingerprint}`.
2. Cloud replies with either `{type:"tool_calls", calls:[{id,name,args}]}` or
   `{type:"final", text, cards, proposals}`.
3. The connector runs each tool locally through the existing `SafeOpsService::handleOperationRequest`
   (`CopilotRecords`, `CopilotDatabasePolicy::fingerprint`, RBAC). Limits stay as today: 6 rounds,
   12 calls (ChatService.php:300-312).
4. Cloud holds run state in Redis with a TTL. Proposals, approvals (`copilot_execute_op`) and rollback
   stay 100% local.
5. `copilot_stream` keeps its current single-chunk behaviour. Real streaming is out of scope for parity.

### Live chat
- The connector keeps quotas, takeover, summon, the FCM trigger, intent regex and scope gathering.
- It sends one `/v1/chat/reply` call, which carries the chat route and the live-chat fallback.
- Diagnostics: the connector sends entity, service and timeline context to `/v1/diagnostics/plan`.
  Cloud runs the recipe and the optional LLM planner, then executes ToolsAPI checks itself (it holds the
  vendor key, does SSRF validation, and keeps the shared public-results cache that V5-RELEASE allows).
  Results go back for the local `diagnostic_runs/state`, lock and trace tables.

### LM Studio and other private BYOK endpoints (relay mode)
- Cloud cannot reach a tenant's LAN, so for providers flagged `relay` the call is split:
  1. Cloud returns `{type:"relay_request", http:{url_path, body}, relay_id}`.
  2. The connector's `RelayExecutor` sends it to the locally configured base URL. This reuses
     `LMStudioAIProvider::makeRequest` logic, including URL auto-completion and `<think>` stripping.
  3. The connector posts the raw output to `/v1/relay/{id}/complete`. Cloud parses, scores and settles
     the platform fee.
- This keeps today's server-side LM Studio behaviour. The dead browser-side functions
  (`executeLocalLMStudioCall` and its siblings in hooks.php) are recorded in the parity ledger as
  "dead, retired".

### Licensing and failure mode
- **Request signing:** header `X-Sahdev-Key: <key_id>` plus
  `X-Sahdev-Signature = HMAC-SHA256(secret, method|path|ts|nonce|sha256(body))`, along with
  `X-Sahdev-Domain` and `X-Sahdev-Instance`.
- **Server checks:** Cloud verifies the domain against the license's allowed domains, rejects nonces
  older than 5 minutes, and registers each installation.
- **Activation:** `/v1/license/activate` and `heartbeat` return an Ed25519-signed license token
  carrying plan, features, credit balance and an expiry 72 hours out. `LicenseGuard` verifies it with
  a public key that ships with the connector.
- **When Cloud is down, the license is invalid, or credits are exhausted:**
  - AI actions return the existing `{"status":"error","message":…}` shape. `CloudErrorMapper` maps
    402, 403 and 503 to friendly text.
  - Human live chat, takeover, the mobile app, tickets, telemetry, logs and Copilot approve/rollback
    keep working.

---

## 2. Sahdev Cloud: modules and data

Repo: `sahdev-cloud/` (Laravel 11, MySQL 8, Redis, Horizon, Filament 3, Pest).
- **Tenancy and licensing:**
  - Tables: `tenants`, `users` (tenant staff and super admins, with roles), `licenses` (key_id,
    hashed secret, plan, status, expires_at, max_domains), `license_domains`, `installations`
    (domain, instance_id, WHMCS and connector versions, last_heartbeat), `api_nonces`.
  - Global tenant scope on every model.
- **Provider registry:**
  - `platform_providers`: added by the super admin, keys encrypted with Laravel `Crypt`.
  - `platform_models`: model id, context window, cost per 1M input/output tokens, credit price per
    1M tokens, active flag.
  - `tenant_providers`: BYOK, imported from `tblsahdevcli_providers` and `admin_providers`, keys
    encrypted, `relay` flag for LM Studio.
  - `tenant_routes`: holds `task_provider_map`, primary and fallback, `copilot_primary_provider_id`,
    `client_chat_provider_id` and its fallback, and planner/planner_fallback.
- **Engine:** port the 4 provider classes as-is: Google, OpenRouter, LM Studio, Replicate.
  - Also port the parsers and scorers: provider `validateStructure`, `AIController::scoreReply` regex
    parse, and the `CronProcessor` insight parsing.
  - Port the fallback logic from `AIController::getProviderStackForTask`.
  - Port the DiagnosticWorkflow recipe, planner and `validatePlan`.
  - Port the incident clustering, timeline interpretation and metrics anomaly logic.
  - Port the Copilot system prompt (`buildAdminSystemPrompt`), history compression
    (`formatOpenAIMessages`), the tool schema list (the 22 SafeOps tools from SafeOpsService.php:27-212),
    and the live-chat modular prompt assembly.
- **Prompt library:**
  - `prompt_defaults` is seeded from `AdminController::getDefaultPromptDefinitions()`, the
    `AIController::loadPromptTemplates` fallbacks, `autopilot_system`, `cron_insights(_system)` and
    `DiagnosticPolicy` prompts.
  - Tenant override tables: `tenant_prompts`, `tenant_presets`, `tenant_personas`, `tenant_intents`,
    `tenant_client_chat_prompts`, `tenant_runbooks` (the `knowledgebase/*.txt|md` rules).
- **Metering:**
  - Tables: `credit_ledger` (append-only: grant, purchase, reserve, settle, refund, expire),
    `credit_balances`, `usage_events` (tenant, installation, task, provider, model, input/output
    tokens, latency, cache flag, cost_usd, credits, status). This fixes today's gap where the
    input/output split is never stored.
  - Flow: reserve against an estimate from `max_tokens`, then settle with actual usage.
  - BYOK and relay requests charge a flat platform fee, configurable per plan.
  - Insufficient balance returns 402.
- **Logs:**
  - `request_logs` (metadata only by default) and `ai_audit` (prompt and response bodies only when the
    tenant enables "mirror audit", with retention).
  - All of it is redacted. Keys, passwords and gateway payloads are never logged, per the existing
    rule 5 and the promises in `docs/V5-RELEASE.md`.
- **Relays:**
  - `/v1/tools/*`: ToolsAPI proxy, with the allowlist from `toolsapi-2hs-in-openapi.json` and SSRF checks.
  - `/v1/push/send`: FCM relay with the vendor Firebase service account. The connector already supports
    `firebase_gateway_url`, so this becomes the default; a tenant-owned service account still works.
  - `/v1/providers/models`: model catalogue.
- **Tenant portal (Filament):**
  - Overview: credits, usage and spend charts.
  - Request and AI logs with filters and export.
  - License management: key reveal and rotate, allowed domains add/remove, installations, deactivate.
  - BYOK providers, and team users.
  - Data handling: retention, export, delete all cloud data.
- **Super-admin console:**
  - Tenants and users (suspend, impersonate read-only), licenses and plans.
  - AI providers, models and pricing (margin view).
  - Credit packs and manual grants.
  - Global logs and errors, data handling (retention policies, GDPR export/erasure per tenant).
  - Full analytics: usage by tenant, model and task; revenue vs provider cost; latency and error rates;
    fallback rate; cache-hit rate reported by connectors.
  - Default prompt library versions, a per-tenant kill switch, and feature flags.
- **Admin API, plus the vendor billing module** `sahdev-cloud/integrations/whmcs-sahdevlicense/`
  (a WHMCS provisioning module):
  - `CreateAccount`, `Suspend`, `Unsuspend` and `Terminate` drive the license lifecycle.
  - `ChangePackage` changes the plan.
  - Configurable options control the allowed-domain count.
  - An `InvoicePaid` hook on credit-pack products grants credits.
  - A client-area tab shows the key and usage.

### `/api/v1` endpoints (connector → Cloud)

| Endpoint | Replaces (connector call site) |
|---|---|
| `license/activate`, `heartbeat`, `deactivate` | new |
| `ticket/analyze` (modes: reply, open_context, autopilot_raw) | `AIController::getAnalysis`, `getOpenContextAnalysis`; `mobile_ticket_ai_analyze` |
| `ticket/payload` | `getPayload`, `getOpenContextPayload` (prompt preview for the `get_payload` contract) |
| `ticket/summarize`, `ticket/historical-context` | `generateSummary`, `generateHistoricalContext` |
| `reply/rewrite`, `reply/score` | `rewriteReply`, `scoreReply` |
| `canned/generate` | `generateCannedTemplate` |
| `insights/analyze` (batch) | `CronProcessor::analyzeTicket` |
| `autopilot/draft` | `AutopilotProcessor::generateReply`, `autopilot_test_run` |
| `agent/copilot/step` | `ChatService::handleAdminMessage` / `streamAdminMessage` |
| `chat/reply`, `chat/suggest` | ChatService live-chat reply (:964/1029), `suggestCoPilotReply`, `admin_live_console_suggest_reply`, `mobile_ai_suggest` |
| `diagnostics/plan`, `tools/execute` | `DiagnosticWorkflow::plan`/recipe, `LiveChatToolService::executeUpstreamHttp`, `ToolsExecutionService::runManualTool/executeHttp` |
| `incidents/evaluate`, `timeline/interpret`, `metrics/anomalies` | IncidentDetectionService, CaseTimelineInterpreter, MetricsIntelligenceService logic |
| `relay/{id}/complete` | LM Studio / private BYOK relay |
| `providers/models`, `providers/test` | `fetch_openrouter_models`, provider "Test" buttons, `getAvailableModels` |
| `push/send` | `FirebasePushService::sendToDevice` (relay default) |
| CRUD `prompts`, `presets`, `personas`, `intents`, `client-chat-prompts`, `runbooks`, `providers`, `routes` | Prompt Manager, Intents, Knowledgebase, client_chat prompts, Providers pages in AdminController |
| `usage`, `logs` (read) | analytics, audit and module-log pages gain a "Cloud" tab |
| `migrate/import` | one-time v5 → v6 import |

Shared JSON Schemas for every request and response live in `sahdev-cloud/contracts/v1/`, with a
copy in this repo at `docs/saas/contracts/`. CI on both sides validates against them.

---

## 3. Connector v6 changes (this repo)

New files (small classes, per rule 8):
- `lib/Cloud/CloudClient.php`: signed curl, timeouts per task, retry on 5xx and idempotency keys,
  output-buffer safe, PHP 7.4 and 8.2 compatible.
- `lib/Cloud/CloudProvider.php`: the seam described above.
- `lib/Cloud/LicenseGuard.php`: verifies the signed token, caches it in a settings column, enforces
  the 72-hour grace period, and gates features by plan.
- `lib/Cloud/AgentStepRunner.php`: the Copilot step loop around `SafeOpsService`.
- `lib/Cloud/RelayExecutor.php`: runs relay requests for LM Studio and private endpoints.
- `lib/Cloud/CloudJobs.php`: submits cron insight, autopilot and incident batches and pulls their
  results within each cron run, bounded and lock-aware.
- `lib/Cloud/CloudSync.php`: pushes the settings snapshot (by hash) and the prompt, persona and
  provider CRUD to Cloud.
- `lib/Cloud/CloudErrorMapper.php`.
- `lib/Cloud/CloudMigrator.php`: v5 import.

Edits (thin glue only):
- `AIController.php`: replace provider-stack and prompt-loading internals with `CloudProvider`. Keep
  the cache, quality_scores, audit_trail, logs and summaries persistence local.
- `CronProcessor.php`, `AutopilotProcessor.php`, `ChatService.php`, `DiagnosticWorkflow.php`,
  `LiveChatToolService.php`, `ToolsExecutionService.php`, `MobileApiService.php`,
  `FirebasePushService.php`, `IncidentDetectionService.php`, `CaseTimelineInterpreter.php`,
  `MetricsIntelligenceService.php`: swap the processing call for a Cloud call. Gathering and
  persistence stay as they are.
- `AdminController.php`:
  - Add a **Sahdev Cloud** page (license key, domain status, credits, plan, connection test,
    migration status). Add it to the nav under Workspace, gated by `settings_manage`.
  - The Providers, Prompt Manager, Intents, Knowledgebase and client-chat prompt sections read and
    write through `CloudSync`, with the same forms and field names.
  - Analytics gains Cloud usage and cost from `/usage`.
- `SchemaManager::ensureAll()`: additive settings columns only: `cloud_base_url`, `cloud_key_id`,
  `cloud_key_secret_encrypted` (encrypted with WHMCS `encrypt()`), `cloud_license_token`,
  `cloud_last_heartbeat`, `cloud_migration_state`, `cloud_settings_hash`. No drops.
- `ajax.php`: add `cloud_test_connection`, `cloud_activate` and `cloud_migration_run` in all three
  places (`$allowedActions`, `$actionPermissionMap` → `PERM_SETTINGS_MANAGE`, and the handler).
- `hooks.php`: a single header banner for license or credit problems, reusing the stale-cron alert
  pattern at :2740.

Removed from the **distributed package** (the parity ledger records where each one moved):
- The provider classes `Google/OpenRouter/Replicate AIProvider`.
- The prompt defaults inside `AIController`, `AutopilotProcessor` and `CronProcessor`.
- The `getDefaultPromptDefinitions()` bodies.
- The diagnostic planner and recipe code.
- `knowledgebase/` runbooks.
- The FCM signing code (only kept for the tenant-owned service-account path).
- `LMStudioAIProvider` shrinks to the `RelayExecutor` transport.

During development a hidden `processing_mode=local|cloud` setting allows A/B diffing. It is
stripped from release builds.

---

## 4. Data migration (v5 → v6)

When the connector is upgraded (files uploaded, `ensureAll()` runs) and a license key is entered,
`CloudMigrator` runs **idempotently**:
1. **Prompts and libraries:** pushes `prompt_templates` (only rows whose `content` differs from
   `default_content`), `prompt_presets`, `personas`, `intents`, `client_chat_prompts`, the
   diagnostic prompts from `diagnostic_policy_json`, and the `knowledgebase/*` files.
2. **Providers:** pushes `providers` and `admin_providers` as BYOK (decrypting locally, sending over
   TLS, re-encrypting on Cloud), maps the old ids to new ids, and rewrites routing into `tenant_routes`.
3. **Settings:** pushes the settings snapshot.
4. **Local rows stay as they are, as a rollback source.** No production data is dropped or rewritten.
   An admin may later purge local provider keys from the Cloud page.

Rollback: re-upload the v5.0.3 files. Every v6 change is additive.

---

## 5. Parity guarantee: nothing left behind

- **`docs/saas/PARITY.md` plus the machine-readable `docs/saas/parity-manifest.json`.** Every item
  has a disposition: `connector-local`, `cloud:<endpoint>`, `connector→cloud`, or
  `dead-retired` / `broken-fixed`. The inventory covers:
  - ~130 AJAX actions, including the pre-gate `mobile_*` and `client_chat_*` extras.
  - 28 admin pages, 13 hooks, 6 cron steps, 44 tables, ~250 settings columns.
  - 13+ prompt keys, 18 permissions, 22 Copilot tools, 25 diagnostic tools, 8 task routes.
  - Every public method in `lib/*.php` and `modules/ToolsExecution`, plus `ui/*` assets and
    mobile endpoints.
- **`scratch/test_saas_parity.php`.** It parses the real code, failing CI if any item is missing
  from the manifest or has no disposition. The code it parses: `$allowedActions`, the pre-gate action
  branches, `public function` in AdminController and lib, `add_hook`, `ensure*` and `activate`
  `create` calls, `ensureSettingsColumns` keys, prompt keys, `PERM_*` constants, SafeOps tool names,
  and LiveChatToolService tool names. Add the test to `diagnostics.yml`.
- **Golden-output contract tests.**
  - Record v5 outputs for the existing fixtures (`copilot_fixture`, `diagnostic_fixtures`,
    `render_settings_fixture`, and others) using a deterministic fake provider.
  - Replay the same inputs through the v6 connector with a `FakeCloudClient`, backed by the ported
    Cloud engine running the same fake provider.
  - Assert identical ajax JSON shapes and persisted rows.
  - All existing `scratch/test_*` and `.cjs` UI tests must keep passing unchanged. They are the
    proof that the JS contracts did not move.

---

## 6. Phases and exit criteria

| # | Phase | Exit criteria |
|---|---|---|
| 0 | **Prep**: build the parity manifest and checker; record golden outputs; rotate the committed mobile secrets (`mobile/android/app/sahdev-release.jks`, the passwords in `build.gradle:57-59`, `google-services.json`) and drop them from git going forward; fix the ajax gate bug (live-console and summon actions missing from `$allowedActions`, `ajax.php:2208-2250`) | Parity checker green with every item having a disposition; secrets rotated |
| 1 | **Cloud foundation**: Laravel skeleton, tenancy, licenses/domains/installations, HMAC auth, license token, provider/model/pricing registry, credit ledger and metering middleware, request logs, Filament shells | Pest suite green; a connector stub can activate, heartbeat and be rejected for a wrong domain or replayed nonce |
| 2 | **Ticket AI**: port the providers, prompts and parsers; `ticket/*`, `reply/*`, `canned/*`; `CloudProvider`, `CloudSync`, `LicenseGuard`, the connector Cloud page; Prompt Manager, Providers and Intents pages via Cloud; relay mode for LM Studio | Golden tests match for analyze, open-context, summarize, historical, rewrite, score and canned; credits are charged correctly; cache hits are free |
| 3 | **Automation**: cron insights, autopilot, incidents, timeline interpretation, metrics anomalies via `CloudJobs` | `test_autopilot_drafts`, `test_case_timeline` and the cron fixtures are green; cron runs stay bounded and idempotent |
| 4 | **Agents and diagnostics**: the Copilot step loop; live-chat reply and suggest (including the mobile one); the diagnostics planner; the ToolsAPI proxy | `test_copilot*`, `test_copilot_mysql`, `test_diagnostic_*`, `test_livechat_tools`, `test_embed_takeover_widget` and `test_mobile_api` are green |
| 5 | **Platform relays**: FCM relay as the default, the model catalogue; the mobile APK distributed from Cloud, vendor-signed with the new keystore | `test_fcm_dispatch` and `test_notification_lifecycle` are green; a real push arrives on a device |
| 6 | **Dashboards and billing**: complete the tenant portal and super-admin console; the `sahdevlicense` provisioning module and the credit-pack `InvoicePaid` hook | A full provisioning lifecycle on the vendor's staging WHMCS: create, suspend, unsuspend, terminate, package change and credit top-up |
| 7 | **Migration and release**: `CloudMigrator`, the packaging script (excluding the removed engine files), the docs `docs/V6-RELEASE.md` and `docs/saas/*`, the version bump to 6.0.0 | The staging checklist below passes on two WHMCS installs (yours as tenant #1 plus a clean second tenant) |

Steps that can run in parallel once Phase 1 lands: phases 2, 3 and 4 on the Cloud side, and the
Phase 6 dashboards.

---

## 7. Verification

- **Connector:** `bash .agents/skills/sahdev-whmcs/scripts/verify.sh --ci`, which covers PHP 7.4 and
  8.2 lint, all offline fixtures, `test_saas_parity.php` and the golden contract tests. Add the
  `.cjs` Playwright UI tests too.
- **Cloud:** Pest unit and feature tests per module, contract-schema validation, a tenant-isolation
  test (tenant A's key can never read tenant B's logs, prompts or routes), a ledger invariant test
  (balance = sum of ledger entries), and HMAC replay/skew tests.
- **End-to-end staging:** staging Cloud plus two staging WHMCS installs, run against the
  `docs/V5-RELEASE.md` "Before production enablement" checklist. Additional checks:
  - Upgrade v5 → v6 twice and confirm the import is idempotent.
  - Wrong domain is rejected; a revoked license degrades gracefully with human chat still working.
  - Credits run out mid-session.
  - Cloud outage, including the 72-hour grace period.
  - LM Studio relay; BYOK and platform provider fallback.
  - The Copilot propose → approve → rollback round trip.
  - External embed with CORS.
  - Mobile QR pairing, push notifications and ticket AI.
  - The ToolsAPI SSRF guard; parallel diagnostics and lock release; cron completion.
  - Lagom theme rendering.

## 8. Known defects found during mapping (fixed during the port, recorded as `broken-fixed`)

- **Live-console and summon actions.** `admin_claim_summon`, `admin_dismiss_summon` and
  `admin_live_console_edit_msg/delete_msg/canned_*` are missing from `$allowedActions`, so the UI
  gets 400 responses.
- **Missing chat handlers.** `visitor_heartbeat` and `client_chat_feedback` are proxied by
  `sahdev.php:1426` but have no handler.
- **Calls to a method that doesn't exist.** `ChatService::suggestCoPilotReply` (:3816) and the
  MobileApiService AI suggest paths (:687, :1818) call `generateText()`, which doesn't exist.
- **OpenRouter model list.** `fetch_openrouter_models` (ajax.php:2047) calls a method that doesn't
  exist and passes the key still encrypted.
- **OpenRouter `generateResponse`.** It drops `SCORE*`, `SENTIMENT_*` and `TAGS`, and ignores the
  template and images.
- **Autopilot provider mapping.** Autopilot and `autopilot_test_run` map `openrouter` to
  GoogleAIProvider, and `ToolsExecutionService::initPrimaryProvider` throws for openrouter.
- **Copilot telemetry tool.** `server_telemetry_query` calls telemetry methods that don't exist.
- **Token accounting.** The input/output token split is never stored; `chat_messages.tokens_used` is
  never written; the autopilot token count reads the wrong provider. The Cloud ledger fixes all of
  these.
- **Out of scope, noted only:** telemetry `curlGet` turns off TLS verification and Virtualizor
  credentials go in the query string. These stay connector-local, unchanged in behaviour, and are
  flagged in the docs.
