# Sahdev architecture map

Use this to orient yourself. Line numbers drift, so grep for the names given here instead of trusting fixed positions.

## Contents
1. Entry points and request flows
2. ajax.php gate order
3. hooks.php hook inventory
4. Admin backend (AdminController)
5. lib/ services by area
6. Database tables
7. Permissions
8. Settings, preferences and prompts
9. AI providers
10. Cron and background work

---

## 1. Entry points and request flows

| Entry | Who calls it | Notes |
|---|---|---|
| `sahdev.php::sahdevcloud_output()` | Admin at `addonmodules.php?module=sahdevcloud&action=<method>` | If `sahdev_act=ajax_handler`, it hands off to `ajax.php`. Otherwise it runs an auto-migration probe, instantiates `\SahdevCloud\Controllers\AdminController`, calls `$controller->$action()`, and wraps the output with `AdminTheme::wrap()`. The default action is `settings`. |
| `sahdev.php::sahdevcloud_clientarea()` | Clients and visitors at `index.php?m=sahdevcloud` | Serves `embed_js`, routes client-chat, visitor and mobile actions to `ajax.php` with CORS headers, or renders `templates/clientarea.tpl`. |
| `ajax.php` | Admin JS, client widget, embed on external sites, mobile app | Bootstraps `init.php` when it is hit directly. Always returns JSON. |
| `hooks.php` | WHMCS hook system (auto-loaded from the addon folder) | Panels, widgets, cron hooks, ticket events. |
| `cron/sahdev-cron.php` | System crontab (CLI only) | Standalone runner. Loads `init.php` from `dirname(__DIR__, 4)`. |
| `modules/addons/sahdevcloud/embed.js`, `embed.js` | External websites | Loader for the live-chat widget (the CORS allowlist lives in settings). |

Ticket AI flow (simplified):
`hooks.php` injects the panel → JS POSTs `get_payload` → `AIController` (settings, prompts, `TicketDataExtractor` context, `ClientAccountEnrichment`, RAG, tool evidence, cache check). Server-side providers then call `analyze_ticket`. Browser-side LM Studio calls the model directly, then posts `save_response`. Results are cached in `tblsahdevcli_cache`, logged to `tblsahdevcli_logs` and `tblsahdevcli_audit_trail`, and optionally scored.

Live chat flow: the client widget (`sahdevcloud_render_client_livechat_widget`, embed) → `client_chat_*` actions → `ChatService` / `ClientChatScopeService` / `LiveChatToolService` → the provider routed for chat. Staff take over via the admin live console (`admin_live_console_*`) or the mobile app (`mobile_*`), with FCM push via `FirebasePushService`.

Copilot flow: the drawer (`sahdevcloud_render_admin_copilot_drawer`) or `AdminController::admin_copilot` → `copilot_send_message` / `copilot_stream` → `ChatService` tool rounds → `CopilotRecords` reads gated by `CopilotDatabasePolicy`. Mutations become proposals (`CopilotOperationService` via `SafeOpsService`), followed by approval (`copilot_execute_op`) and rollback (`copilot_rollback_op`). All of this is transactional and journaled.

Diagnostics (v5): `DiagnosticWorkflow`, `DiagnosticPolicy`, `DiagnosticSettings`, `DiagnosticEvidence`, `DiagnosticLock` (MySQL `GET_LOCK`) and `DiagnosticTrace`. These run on top of `modules/ToolsExecution/ToolsExecutionService.php`, which calls the ToolsAPI described in `toolsapi-2hs-in-openapi.json`. See `docs/V5-RELEASE.md`.

## 2. ajax.php gate order

Read this before adding or changing any action:

1. CORS for external embed origins (`client_chat_external_embed_enabled`, `client_chat_cors_origins`) and for mobile.
2. Output buffers are cleared and a JSON content type is set.
3. `$action` is resolved from `action`, falling back to `sahdev_act`.
4. Identity: `PermissionService::resolveCurrentAdminId()`, then `$_SESSION['adminid']`, then a mobile bearer or `mobile_token` via `MobileApiService::validateToken()`.
5. Early special cases: `embed_js`, and the client-chat action family, which has its own visitor/client auth.
6. `$allowedActions = [...]`. Anything missing here gets **400 Unsupported action**.
7. `server_sso` special case (an HTML response).
8. CSRF: `token` must match a session token or `generate_token('plain')`. Console and heartbeat actions are handled as their own group.
9. `$actionPermissionMap = [action => PERM_*]` followed by `hasPermission()`. Missing permission gives **403** JSON.
10. Actions that don't need an AI provider (for example the autopilot draft read and save) exit early.
11. Lib `require_once`s, common input parsing (`ticket_id`, `tone`, `instruction`, flags), then a long `if/elseif` chain of handlers.

## 3. hooks.php hook inventory

| Hook | Purpose |
|---|---|
| `AdminAreaViewTicketPage` | `sahdevcloud_inject_ticket_panel()`: the main AI panel (both layouts, Case Timeline, Autopilot drafts, tools). |
| `AdminSupportTicketPagePreTickets` | Ticket list insights. |
| `AdminAreaHeaderOutput` (×2) | Header server widget and topbar, plus asset injection. |
| `AdminAreaFooterOutput` (×4) | Copilot drawer, ticket-open page helpers, list insights, live-chat alert listener. |
| `ClientAreaFooterOutput` | Client live-chat widget. |
| `ClientAreaPageViewTicket` | Client ticket-view integration. |
| `TicketOpen`, `TicketUserReply` | Queue Autopilot, insights and diagnostics on new customer messages. |
| `CronJob`, `DailyCronJob`, `AfterCronJob` | `sahdevcloud_execute_background_cron()` → `CronProcessor`. |

Helpers such as `sahdevcloud_is_admin_ticket_open_page()` and `sahdevcloud_is_admin_support_tickets_list_page()` detect pages across WHMCS 7/8 URL styles (`supporttickets.php` and routed `index.php?rp=`). Reuse them rather than writing new URL sniffing.

## 4. Admin backend (AdminController)

Each public method is a page: `settings`, `providers`, `my_preferences`, `timeline_settings`, `intents`, `knowledgebase`, `prompt_manager`, `summaries`, `audit_trail`, `module_logs`, `canned_responses`, `analytics`, `analytics_data` (JSON), `ticket_insights`, `tools`, `cron_center`, `autopilot`, `logs_maintenance`, `incidents`, `permissions`, `copilot_access`, `admin_copilot`, `client_chat`, `live_console`, `mobile_app`, `organization_intelligence`, `help`.

- The navigation is built as `$categories[<group>]['tools'][<action>] = [label, icon, url, desc]`. Each entry is gated by `$has*Perm` flags computed from `PermissionService`. The rendered nav sits between `<!--sahdev-navigation-->` markers, which `AdminTheme::wrap()` lifts out.
- Pages that output a `sahdev-page-container` get themed. Data endpoints that return raw JSON must avoid that marker so `wrap()` leaves them alone.
- Settings has eight sections across four groups and **one form**. Hidden sections still submit. Unchecked checkboxes must persist as 0. Field names, the POST route and section IDs are a stable contract (`#tab-ticket` is kept as an alias). See `docs/admin-ui.md`.
- `getDefaultPromptDefinitions()` is the source of truth for prompt keys shown in the Prompt Manager.

## 5. lib/ services by area

- **Core AI:** `AIController` (orchestrator), `AIProviderInterface`, `GoogleAIProvider`, `LMStudioAIProvider`, `OpenRouterAIProvider`, `ReplicateAIProvider`, `TaskProviderResolver` (which provider serves which task).
- **Ticket context:** `TicketDataExtractor` (messages, attachments, images, PII scrub), `ClientAccountEnrichment` (read-only account facts governed by the `context_enrichment_*` toggles), `ProductDomainCatalogService`, `RagKnowledgeService`, `WebsiteDataSourcesService`, `WhmcsTicketTagHelper`.
- **Automation:** `AutopilotProcessor`, `AutopilotDrafts` (private draft notes), `CronProcessor`, `CronUrlHelper`, `IncidentDetectionService`, `ServerTelemetryService` (cPanel/WHM, Plesk, DirectAdmin reseller-safe polling and SSO).
- **Case Timeline:** `CaseTimeline`, `CaseTimelineInterpreter`, `CaseTimelineSettings` (opt-in policy, nine layouts). See `docs/case-timeline.md`.
- **Diagnostics:** `Diagnostic*` classes, `LiveChatToolService`, `modules/ToolsExecution/ToolsExecutionService.php`.
- **Chat and Copilot:** `ChatService`, `ClientChatScopeService` (what a customer may see), `CopilotAdminPages`, `CopilotDatabasePolicy`, `CopilotRecords`, `CopilotOperationService`, `CopilotPresentation`, `SafeOpsService`.
- **Metrics:** `MetricsIntelligenceService`.
- **Mobile:** `MobileApiService` (tokens, QR pairing, mobile endpoints), `FirebasePushService`.
- **Platform:** `SchemaManager`, `PermissionService`, `AdminPreferences`, `AdminTheme`, `ModuleLogger` (best-effort, never throws, to `tblsahdevcli_module_logs`), `DisplayText`.

## 6. Database tables (all prefixed `tblsahdevcli_`)

Settings and config: `settings` (single row, id=1, very wide), `providers` (API keys encrypted), `admin_providers`, `admin_preferences` (JSON per admin), `role_permissions`, `prompt_templates`, `prompt_presets`, `personas`, `intents`, `client_chat_prompts`, `website_datasources`.

AI artefacts: `cache`, `logs`, `audit_trail`, `summaries`, `historical_context`, `quality_scores`, `sentiment`, `canned_responses`, `knowledge_embeddings`, `client_context_cache`.

Automation and ops: `autopilot_log`, `tool_runs`, `tool_suggestions`, `tool_cache`, `diagnostic_state`, `diagnostic_runs`, `server_telemetry`, `incidents`, `ops_journal`, `ops_proposals`, `ops_events` (InnoDB, append-only), `metrics_daily`, `metrics_anomalies`, `module_logs`, `rate_limit`, `rate_limits`.

Chat and mobile: `chat_sessions`, `chat_messages`, `client_chat_visitors`, `admin_presence`, `mobile_tokens`, `mobile_fcm_tokens`.

Base tables are created in `sahdevcloud_activate()`. Everything added since 3.x goes through `SchemaManager::ensure*()` (plus `CaseTimeline::schema()` and `DiagnosticPolicy::migrate()`). New settings columns go in the `$columns` map inside `ensureSettingsColumns()` using the `['type'=>..., 'default'=>...]` format.

## 7. Permissions

`PermissionService::PERM_*` constants: `telemetry_view`, `server_access`, `ticket_ai`, `rewrite_reply`, `summarizer`, `historical_context`, `canned_kb`, `tools_execute`, `incidents_manage`, `knowledge_manage`, `analytics_view`, `audit_manage`, `settings_manage`, `copilot_use`, `ops_execute`, `ops_rollback`, `metrics_view`, `client_chat_manage`.

- `getPermissionDefinitions()` groups them into categories with a label, description and risk level for the Permissions page.
- `getDefaultPermissionsForRole()` supplies defaults. `hasPermission($adminId, $key)` checks, and `enforce()` throws or denies.
- Copilot database access is a separate, default-deny policy (`CopilotDatabasePolicy`, `copilot_access` page). Feature permissions apply in addition to it. Unknown identities fail closed.

## 8. Settings, preferences and prompts

- Org settings: `tblsahdevcli_settings`, one row. Read with `Capsule::table('tblsahdevcli_settings')->first()`.
- Per-admin preferences: `AdminPreferences` (theme, default provider, tone, feature flags). The org setting is the ceiling. Theme inheritance: `null` means use the workspace default, `ui_theme_mode`.
- Prompts: `tblsahdevcli_prompt_templates`, keyed by `prompt_key`. They have `default_content` (factory) and `content` (active). Resolution order is the DB row, then the hardcoded fallback in `AIController::loadPromptTemplates()`. Seeding comes from `AdminController::getDefaultPromptDefinitions()`. v5 added the `diagnostic_planner`, `diagnostic_reply` and `diagnostic_clarification` keys. Existing customisations must survive upgrades, so only insert missing keys.

## 9. AI providers

- Rows in `tblsahdevcli_providers` have `provider_type` (`google`, `lmstudio`, `openrouter`, `replicate`), `purpose` (`ticket`, `chat` or `both`), `custom_headers`, `context_window` and cost columns.
- `generateResponse()` must return the standard keys `ROOT_CAUSE`, `RESPONSIBILITY`, `RISK_LEVEL`, `INTERNAL_ACTION_PLAN` and `CLIENT_REPLY`, or `['__raw_text__' => ...]` for freeform modes.
- LM Studio runs **in the browser** (`get_payload` → `fetch` → `save_response`, base64 transport) to dodge PHP timeouts.
- Each feature has its own provider routes: ticket primary/fallback, chat, copilot, the diagnostics planner. Use `TaskProviderResolver` rather than reading `primary_provider_id` directly.

## 10. Cron and background work

- WHMCS `CronJob` / `AfterCronJob` hooks and the standalone `cron/sahdev-cron.php` both end in `CronProcessor`. Both may run, so every cron task must be idempotent and lock-aware. The tools executor and diagnostics already use locks.
- Bound per-run work (for example, at most 1,000 expired diagnostic rows cleaned per run), so a backlog never blows the cron time limit.
- The Cron Center page (`cron_center`) shows queue health, and `trigger_cron_run` / `test_whmcs_cron_http` are the manual triggers.
