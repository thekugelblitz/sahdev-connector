# Sahdev Connector v6: Sahdev Cloud processing (Phases 2 to 7)

The connector side of [MIGRATION-PLAN.md](MIGRATION-PLAN.md) Phases 2 (ticket AI), 3 (automation),
4 (agents and diagnostics), 5 (platform relays) and 7 (migration and release). Ticket AI, the cron
automation, Copilot, live chat, the diagnostics, push notifications and the model list can now run
on Sahdev Cloud. This module keeps every UI surface, table, data-gathering step and local write.
The API it calls is in [contracts/](contracts/), a copy of `sahdev-cloud/contracts/v1`. Upgrade and
release notes are in [V6-RELEASE.md](../V6-RELEASE.md).

## Phase 8 (in progress): Sahdev Cloud owns settings, logs and logic

The owner decided that Cloud is the centre and the plugin is the bridge; see
[PHASE8-CLOUD-NATIVE.md](PHASE8-CLOUD-NATIVE.md).

**Settings (8.1) are done:**
- Cloud stores every setting per tenant and edits them in the portal and console.
- In Cloud mode, each Sahdev admin page loads the settings first (Cloud wins), and every page or
  AJAX save sends its changed keys to Cloud.
- The import sends the full snapshot, and the 1:1 check compares it.
- This install's connection, attachment path and cron run state stay local.

## Live console and settings pages (December 2026)

- **Live console:** `AdminController::live_console()` only checks the permission. The markup is in
  `lib/LiveConsolePage.php`, the behaviour in `ui/live-console.js` and the look in
  `ui/live-console.css` (admin-theme tokens, so all three appearances work).
- **Polling:** the page polls the open thread at the configured interval with `with_list=0`, and the
  conversation list every 5 seconds. `changed_since` brings back edited and deleted messages.
- **AJAX gates:** every `admin_live_console_*` action now needs `client_chat_manage`, and its POSTs
  need the CSRF token. The global alert toast keeps `admin_claim_summon` and `admin_dismiss_summon`.
- **Linking a guest to a client** is `admin_live_console_link_email`. The public
  `client_chat_link_email` is removed: any visitor could attach a chat to any client's email. After a
  link, the visitor must sign in as that client, because chat ownership follows `client_id`.
- **Settings pages:** AI Models (`BridgePage`) refuses to save while no models are loaded, which would
  have cleared every route. Both pages share `ui/connector-settings.js`.
- **Look:** `ui/admin-theme.css` holds the Sahdev Cloud portal palette for all three appearances, so
  every Sahdev page and the ticket panel share it. `ui/remastered.css` is the ticket panel skin; the
  panel markup in `hooks.php` carries no colours. The saved accent `indigo` shows the brand orange.
- **Ticket list:** `ui/ticket-list.js` and `ui/ticket-list.css`. Each row is asked for once, AI text is
  never HTML, and the assets load only for staff with `ticket_ai`.
- **Tests:** `scratch/test_ticket_list_ui.cjs` (Playwright and jQuery), `scratch/test_live_console.php` and `scratch/test_live_console_ui.cjs` (needs Chrome only).

## Phase 7: the v5 → v6 import and the Cloud edition

- **`CloudMigrator`** (`lib/Cloud/CloudMigrator.php`) is the import. It does the full CloudSync
  push (library, providers, routing) and stores a report in `cloud_migration_state`.
  - **When it runs:** on the first switch to Cloud, or on the first activation in the Cloud
    edition. **Run the import again** repeats it safely, because every push is an upsert.
  - **What it changes:** nothing locally.
- **The release package** (`scripts/package_release.php`) is the **Cloud edition**:
  - The four local provider classes are same-name stubs that ask for Sahdev Cloud.
  - `lib/Cloud/cloud-edition.json` marks the build.
  - In that edition the Cloud page has no local mode, activation switches AI to Cloud, and the
    header banner says AI is off until then.
  - The dev tree is unchanged: it keeps the engine and the local/Cloud switch for comparison runs.
- **Tests (in CI):**
  - `scratch/test_cloud_connector.php` section 14 runs the import twice and checks the edition
    banner and page.
  - `scratch/test_release_package.php` builds the package and checks its layout, the stubs and
    the guards.
  - `scratch/test_fcm_cloud_relay.php` checks the push route order.

## Phase 5: push relay, model catalogue and the staff app

| Feature | What stays local | What runs on Cloud |
|---|---|---|
| Push (`FirebasePushService::sendToDevice`) | Who is notified, the notify toggles, the device tokens and pruning dead ones | `push/send`: the v5 FCM message, signed with the **vendor** Firebase service account |
| Admin push test (`admin_test_firebase_push`) | With a device: a real push through whichever route is active | Without a device: `push/send` with `validate_only` checks the vendor credentials |
| Model list (`fetch_openrouter_models`, the Providers page "Fetch Live Models" button) | Picking and saving the model | `providers/models`: the OpenRouter catalogue in the v5 shape, cached 6 hours, with the curated presets as fallback |
| Staff app download (`mobile_apk_download`, the Mobile App page link) | Pairing, the QR code and devices | `GET /app/android`: the vendor-signed APK. The connector redirects there. |

Some notes on these:
- **Which push route is used:**
  1. A custom `firebase_gateway_url` (as in v5).
  2. The install's own service account (the v5 direct route).
  3. Otherwise, in Cloud mode, the Cloud relay.

  An install that keeps its own Firebase project, and its own app build, behaves exactly as in v5.
- **The app and the relay go together.** A device token only works with the Firebase project
  built into the app. So while the Cloud relay is the active route, the download links serve the
  vendor-signed app from Cloud, not a local `mobile/app-release.apk`.
- **Push is free.** It uses no credits, but the plan's request rate limit applies.
- **Fixed (both modes):** "Fetch Live Models" never worked in v5:
  - the server called a missing `fetchModelsFromApi()` with the still-encrypted key;
  - it read `$_POST` while the page sent a GET with the key in the URL;
  - the page checked `data.success`.

  Now the page POSTs with the CSRF token, the key is optional, and the server uses Cloud's
  catalogue in Cloud mode. In local mode it uses the decrypted saved key, or the presets.
- **Not built:** `providers/test` from the plan. v5 has no provider "Test" button to move.

## Phase 4: Copilot, live chat and diagnostics in Cloud mode

| Feature | What stays local | What runs on Cloud |
|---|---|---|
| Copilot (`ChatService::handleAdminMessage`, `streamAdminMessage`) | The whole loop: messages, the access fingerprint checks, the 6-round and 12-call limits, every tool run through `SafeOpsService`, proposals, approve/rollback, and the stored messages | `agent/copilot/step`, once per round: the v5 Copilot system prompt, the `copilot` route, the model call and metering. The tool schemas travel with each round, and Cloud keeps no run state. |
| Live chat (`ChatService::processClientMessage`) | Quotas, takeover, summon and push, diagnostics, intent classification, client scope, KB search, catalog and public context, link normalising, and the stored messages | `chat/reply`: the v5 prompt assembly from the tenant's `chat_*` prompts, the provider call and the live-chat failover |
| Reply drafts (`suggestCoPilotReply`, `MobileApiService::generateAiSuggestion` and `analyzeTicketAi`) | The transcript and ticket context, and the v5 output handling | `chat/suggest` (styles `console`, `mobile_chat`, `mobile_ticket`) with the v5 prompts |
| Diagnostics planner (`DiagnosticWorkflow::plan`) | The intent and entity regexes, the recipe, state, locks, exclusions, service context, and a second `validatePlan()` | `diagnostics/plan`: the planner call with the planner provider and its fallback; an invalid plan fails over |
| ToolsAPI calls (`LiveChatToolService::executeUpstreamHttp`, `ToolsExecutionService::runManualTool`) | The registry and schema checks, the SSRF guard, the tool cache and lock, evidence normalising, and the run rows | `tools/execute`: the HTTP call with the **vendor** ToolsAPI key and the v5 retry rules. A Cloud-mode install needs no ToolsAPI key of its own. |

Some notes on these:
- **Routing keeps the v5 choices.** The connector sends the providers it selected as
  `provider:<id>` overrides, and Cloud resolves them to the synced providers:
  - Copilot uses the Copilot provider, else the primary provider.
  - Live chat and the planner use **only** their own providers (a strict route). With no live-chat
    provider selected, the v5 "Thank you for reaching out!" reply is returned without calling
    Cloud.
  - Reply drafts use the live-chat provider.
- **Client-chat prompts** (`tblsahdevcli_client_chat_prompts`) sync like the Prompt Manager prompts.
  The Client Live Chat page is wrapped by `cloudSynced(['chat_prompts'])`, and the keys are Cloud
  prompt keys (`chat_persona` and the other four).
- **Diagnostic prompts** (`diagnostic_policy_json`) stay in WHMCS. The planner prompt is sent with
  each `diagnostics/plan` call.
- **Fixed in Cloud mode:**
  - The live-console and mobile drafts and the mobile ticket analysis. v5 called a `generateText()`
    that no provider has, so it always returned canned text.
  - Copilot and live chat on OpenRouter, Google and Replicate get the same driver handling as
    ticket AI.
- **Errors:** a Cloud failure gives the v5 failure path for each feature:
  - Copilot: "Copilot Error: …" (completed tool results are kept).
  - Live chat: the "We apologize…" reply.
  - Drafts: the v5 canned or error text.
  - Planner: the local recipe.
  - ToolsAPI: `execution_failed`.

## Phase 3: automation in Cloud mode

| Job | What stays local | What runs on Cloud |
|---|---|---|
| Cron insights (`CronProcessor::analyzeTicket`) | The ticket queue and cooldown, the light context, the tools evidence, the `tblsahdevcli_sentiment` row, the audit row, and WHMCS tags | `insights/analyze`: the cron prompts, the `cron_insights` route and fallback, temperature 0.38, and `parseInsights` |
| Autopilot (`AutopilotProcessor::generateReply`) | Every eligibility rule, the proactive diagnostics run, posting the reply or note, the idempotency log, signatures and status changes | `autopilot/draft`: the persona, raw-reply and technical rules, the `autopilot` route, temperature 0.65, and the text extraction. A failure returns an empty reply, so the ticket is skipped exactly as in v5. |
| Incidents (`IncidentDetectionService::evaluateClusters`) | The ticket-window query, the server mapping, and incident rows (`incident_num`, update vs insert) | `incidents/evaluate`: clustering, severity and the incident texts |
| Metrics anomalies (`MetricsIntelligenceService::detectAnomaliesAndPatterns`) | The aggregates (gateway log, aging debt, first response time, suspensions) and duplicate-free persistence | `metrics/anomalies`: the threshold rules and wording |
| Case timeline (`CaseTimeline::read`, `view`, `capture`) | The policy, every WHMCS query, snapshot storage, the prompt-block budget, and secret redaction (plus PII scrubbing in compliance mode) before anything is sent | `timeline/interpret`: `CaseTimelineInterpreter` (titles, highlights, excerpts, tool facts, badges, current state), in one call per read |

Some notes on these jobs:
- **Cron and cost:** each cron run makes the same number of calls with the same bounds as v5. Calls
  are synchronous and per ticket, so no job queue is needed. Incidents and anomalies cost no
  credits.
- **Local copies of the rules:** `clusters()` and `anomalyRules()` are the v5 code, moved
  unchanged, and they run in local mode. `scratch/test_cloud_connector_e2e.php` proves that Cloud
  returns identical clusters, stored incident rows and anomalies for the same inputs. The local
  copies are dropped from the package in Phase 7.
- **Autopilot fix:** v5 sent `openrouter` providers to `GoogleAIProvider`. Cloud resolves the
  `autopilot` task route with the correct driver. This is recorded as `fix` in the parity ledger.
- **Case timeline (moved at the owner's decision):**
  - `read()` gathers and sorts events exactly as v5. Instead of interpreting each message and
    stored tool result itself, it marks them, then makes **one** `timeline/interpret` call for the
    kept events. The staff view (`view()`) gets badges and the current state in the same call. The
    call uses a 15 s timeout, and it is skipped when nothing needs interpreting.
  - **What leaves WHMCS:** messages go as v5's own plain text (`plainText()`, first 12000
    characters) after `CaseTimeline::redact()` removes bearer tokens, passwords, API keys,
    private keys and URL credentials. In compliance mode they are also PII-scrubbed with the same
    `TicketDataExtractor::scrubPII()` used for AI context. That means staff then see scrubbed
    excerpts in Cloud mode.
  - **`capture()`** asks Cloud for the tool presentation when a check is stored, so long JSON
    evidence is still read in full.
  - **If Cloud is unreachable,** the timeline still renders, with v5's plain labels ("Client
    update", "Staff reply recorded", ...), no highlights or badges, and a notice. Snapshots are
    stored without a presentation and interpreted on a later read. After one failed call, the rest
    of that request or cron run skips Cloud, so an outage costs one timeout.
  - **Timezone:** the call sends the WHMCS timezone, so expiry dates and telemetry staleness
    match v5.
  - **Parity:** the Cloud class is a generated verbatim copy. `test_cloud_connector_e2e.php` runs
    the connector's Cloud path against the real Cloud, in a non-UTC timezone, and gets output
    identical to v5 for HTML, signatures, quoted history, secrets, Unicode, long messages, JSON,
    plain and broken tool output, incidents, and every current-state item.

## Off by default

`tblsahdevcli_settings.processing_mode` defaults to `local`. Until an admin activates a license and
switches to Sahdev Cloud, every code path is the unchanged v5 one, and the provider golden test
proves it. To roll back, switch to Local, or deactivate the license (which also switches to Local).

## What runs where in Cloud mode

| Step | Where |
|---|---|
| Context gathering (`TicketDataExtractor`, PII scrub), tools block (`buildPromptContextBlock`), stored summary and AI-memory text, past-ticket query | Connector, unchanged |
| Prompts, intents, runbooks, instruction composition, provider route and fallback, provider call, parsing, credits | Cloud: `ticket/*`, `reply/*`, `canned/generate` |
| Cache (`tblsahdevcli_cache`, keyed by Cloud's `hash_signature`), quality scores, audit trail, request log, summaries, AI memory | Connector, unchanged |
| LM Studio and other private endpoints | Cloud builds the request; `RelayExecutor` calls it from this server, and Cloud parses the answer |

Cache hits stay free. Before a reply analysis, `ticket/payload` (which isn't metered) returns the
cache key, and the cached result is served locally if one exists.

## New files

- `lib/Cloud/CloudClient.php`: signed outbound HTTPS, with one retry on connection failure (fresh
  nonce) and transparent relay completion.
- `lib/Cloud/CloudProvider.php`: the seam `AIController` calls. It sends raw v5 inputs plus the
  settings subset (temperature, max_tokens, timeout, tone_default). Context is whitelisted to the
  keys the providers read.
- `lib/Cloud/LicenseGuard.php`: activate, heartbeat and deactivate, plus Ed25519 token
  verification bound to the key, instance and domain. Heartbeats are lazy: before AI calls, at
  most every 12 h. The token's 72 h lifetime is the offline grace period.
- `lib/Cloud/RelayExecutor.php`: runs relay requests. It only calls host:port pairs an admin
  allowed: local LM Studio providers, plus `cloud_relay_hosts`. It forwards only Content-Type and
  Authorization headers.
- `lib/Cloud/CloudErrorMapper.php`: maps 402, 403, 401, 409, 429 and unreachable responses to
  staff-facing text.
- `lib/Cloud/CloudSettingsPage.php`: Workspace > **Sahdev Cloud**
  (`action=sahdev_cloud`, `settings_manage`). It covers URL, key, write-only secret, relay hosts,
  activate, test, refresh, deactivate, the processing switch, and "Push everything to Sahdev
  Cloud now". The switch only allows Cloud once a license token is stored, and the first switch
  pushes the whole local library first.
- `lib/Cloud/CloudSync.php`: library sync (see "Library sync" below).
- `lib/Cloud/CloudBanner.php`: one admin header alert in Cloud mode, covering an inactive or
  expired license, used-up or low credits (under 100 at the last heartbeat), and the last license
  error. It reads the stored token only and never calls Cloud.

## Library sync (CloudSync)

The protocol is in [contracts/sync.md](contracts/sync.md). The Prompt Manager, Intents,
Knowledgebase, AI Providers and Settings pages are wrapped by `AdminController::cloudSynced()`.
Their original bodies are now the private `*Page()` methods and are unchanged.

- **On a page view (GET):** prompts, intents and runbooks are pulled from Cloud into the local
  tables and `knowledgebase/*.txt`. Cloud is the source of truth, and the portal can edit the same
  items.
  - Only prompt keys that Cloud manages are touched. The diagnostic prompts stay local until
    Phase 4.
  - Nothing is pulled until the first full push (`cloud_synced_at`).
- **On a save (POST):** the page's own code runs first. Then only the items that changed (added,
  edited or removed) are pushed. Saving a prompt that equals its default resets the Cloud
  override.
- **Providers and routing (primary, fallback, task map):** these flow one way, WHMCS to Cloud,
  keyed by the local provider id. A key is sent only when it changed, and Cloud never returns it.
  - Supported types are Google, OpenRouter, LM Studio (always relayed) and Replicate. Others are
    reported and skipped.
- **The staff provider picker** sends `provider:<id>`, and Cloud resolves it to the synced
  provider (tenant-scoped).
- **When Cloud is unreachable,** a page still renders from the local copy, with a one-line notice.

## Edits

- **`AIController`:** each ticket-AI public method gets a Cloud branch after the v5 data
  gathering, plus private `cloud*` helpers at the end of the class. In Cloud mode,
  `loadSettings()` skips local provider loading. The v5 code paths are not modified.
- **`SchemaManager::ensureSettingsColumns()`:** additive columns only: `processing_mode`,
  `cloud_base_url`, `cloud_key_id`, `cloud_key_secret_encrypted` (WHMCS `encrypt()`),
  `cloud_instance_id`, `cloud_license_token`, `cloud_last_heartbeat`, `cloud_last_error`,
  `cloud_relay_hosts`.
- **`AdminController`:**
  - the `sahdev_cloud()` page and its nav entry
  - the `cloudSynced()` wrapper around the `settings`, `providers`, `intents`, `knowledgebase` and
    `prompt_manager` pages
- **`SchemaManager`:** also adds `cloud_synced_at`.
- **`hooks.php`:** one guarded `CloudBanner::render()` call in the existing `AdminAreaHeaderOutput`
  health-alert hook.
- **`ajax.php` and the JS:** the response shapes are the v5 ones. Phase 5 adds thin Cloud branches
  to `admin_test_firebase_push`, `mobile_apk_download` and `fetch_openrouter_models`, and fixes
  the `fetchLiveModels()` request on the Providers page.

## Not done yet (still local in Cloud mode)

- **Phase 5, vendor steps:**
  - Sign the staff app with the new vendor keystore and the vendor Firebase project, then place it
    at Cloud's `SAHDEV_ANDROID_APK` path (default `storage/app/mobile/sahdev-livechat.apk`).
  - Set `SAHDEV_FCM_CREDENTIALS` on Cloud.
  - Check that a real push arrives on a device.
- **Prompt presets** stay local. Loading one writes into the synced Prompt Manager prompts, so its
  prompts already reach Cloud. `tblsahdevcli_personas` is created but never read in v5.
- **Release:** the staging checklist in [V6-RELEASE.md](../V6-RELEASE.md), on two WHMCS installs.
  The inline v5 prompt defaults in `AIController`, `AutopilotProcessor` and `CronProcessor` still
  ship in the package.

## Tests

- **`scratch/test_cloud_connector.php`** (CI) is offline. It covers:
  - signing that matches Cloud's canonical form
  - the relay hand-off, allow-list and header filtering
  - the retry and error mapping
  - the CloudProvider bridge (clamping, context whitelist)
  - CloudSync: per-item push, key sent only on change, unsupported types reported, routes from
    settings, pull rules (managed keys only, no pull before the first push, unsafe runbook names
    ignored), and failure notices
  - the header banner
  - Phase 4: the Copilot round adapter (no local system prompt, round counter, model settings
    only), the chat, suggest, planner and ToolsAPI calls, and client-chat prompt sync
  - Phase 5: the push/send and providers/models calls, Cloud error wording, and the app URL
  - license token verification and binding
  - the settings page (permission, CSRF, write-only secret, mode gating, escaping)
- **`scratch/test_cloud_connector_e2e.php`** is opt-in and loopback-only. It runs against a real
  local `sahdev-cloud`: real HMAC, a real Ed25519 token, analyze and summarize through a relay to
  a fake LM Studio, a full library and provider sync whose persona, runbook, intent and route
  reach the model, pull-on-view, Phase 3 insights and Autopilot through the relay, incident,
  anomaly and case-timeline parity with the local v5 code, two Copilot rounds (tool call, then the
  answer), live chat, a console draft and the planner through the relay, a ToolsAPI call through
  the Cloud proxy with the vendor key, the real `FirebasePushService` sending through the Cloud
  relay (a dead token is pruned), the model catalogue and the app download, wrong-domain
  rejection, heartbeat and deactivate. The required env vars are in its header. For the ToolsAPI,
  FCM, OAuth and OpenRouter checks, point the local Cloud's `SAHDEV_*_URL` settings at the fake LM
  Studio host, which answers them all.
- **`scratch/test_case_timeline.php`** (CI) also covers Cloud mode offline: secret redaction and
  PII scrubbing before sending, the message marker, and an unreachable Cloud (plain labels, a
  notice, one attempt per request, and snapshots stored without a presentation).

**Not covered offline:** the Cloud branches inside `AIController`, `ChatService`, `MobileApiService`,
`DiagnosticWorkflow`, `LiveChatToolService` and `ToolsExecutionService`, and the push and APK
branches in `ajax.php` and `AdminController`, against a real WHMCS
database (ticket extraction, cache and score rows, chat sessions, Copilot proposals). The e2e
covers the calls they make. Run them on staging before enabling Cloud mode for a customer.
