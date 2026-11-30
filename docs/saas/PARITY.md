# SaaS migration parity ledger

Sahdev v5 is being split into **Sahdev Cloud**, which does all the processing, and the
**WHMCS Connector v6**, which keeps the UI, the data and the pipelines. See
[MIGRATION-PLAN.md](MIGRATION-PLAN.md). The requirement is that nothing is left unmigrated. This
ledger is how we prove it.

## Files

| File | Role |
|---|---|
| `docs/saas/parity-manifest.json` | One entry for every code item, giving its migration disposition. This is the source of truth. |
| `scratch/saas_parity_inventory.php` | A static extractor. It reads the real code (tokenizer plus brace-matched migration closures) with no WHMCS, database or network. |
| `scratch/test_saas_parity.php` | The CI gate (`diagnostics.yml`). It fails whenever the code and the manifest disagree. |

## What is inventoried

| Category | Id format | Source |
|---|---|---|
| `ajax_action` | `ajax_action:<name>` | `$allowedActions`, `$getAllowedActions`, `$ticketNotRequiredActions`, every `$action === '…'` and `in_array($action, [...])` branch in `ajax.php`, plus `$clientActions` in `sahdev.php` |
| `admin_page` | `admin_page:<method>` | Public `AdminController` methods (the `?action=` routes) |
| `hook` | `hook:<Hook>@<priority>#<n>` | `add_hook()` in `hooks.php` |
| `method` / `function` | `method:<Class>::<name>`, `function:<name>` | Every PHP function and method in `sahdev.php`, `ajax.php`, `hooks.php`, `autoload.php`, `controllers/`, `lib/`, `modules/ToolsExecution/`, `cron/` |
| `file` | `file:<path>` | Every module PHP file |
| `table` / `column` | `table:<t>`, `column:<t>.<c>` | Every `tblsahdevcli_*` reference; columns come from every `create()`/`table()` closure, including loop-driven migrations (for example `ensureSettingsColumns`), and from raw `ALTER TABLE … ADD` |
| `prompt_key` | `prompt_key:<key>` | `AIController::loadPromptTemplates`, `AdminController::getDefaultPromptDefinitions`, `DiagnosticPolicy::prompts`, `prompt_key` literals |
| `client_chat_prompt` | `client_chat_prompt:<key>` | Seeded live-chat prompt modules in `SchemaManager` |
| `permission` | `permission:<key>` | `PermissionService::PERM_*` |
| `copilot_tool` | `copilot_tool:<name>` | `SafeOpsService::getOperationCatalog()` and `databaseCatalog()` |
| `diagnostic_tool` | `diagnostic_tool:<name>` | `LiveChatToolService` `toolsapi_*` registry |
| `task_route` | `task_route:<task>` | `TaskProviderResolver::TASK_*` |
| `cron_step` | `cron_step:<Class>::<method>@hook\|cli` | `sahdevcloud_execute_background_cron()` and `cron/sahdev-cron.php` |
| `asset` | `asset:<path>` | `ui/`, `templates/`, `modules/addons/`, `embed.js`, `knowledgebase/`, the ToolsAPI OpenAPI file |
| `js_function` | `js_function:<file>:<name>[#n]` | Named JS functions in inline `<script>` blocks and in `ui/*.js` |
| `mobile_call` | `mobile_call:<action>` | `mobile_*` action names in `mobile/lib/**/*.dart` |

Not inventoried item by item: CSS rules, Smarty template internals, and anonymous JS callbacks. They
are covered at the asset or file level, and all of them stay in the connector.

## Dispositions

| Disposition | Meaning | Required fields |
|---|---|---|
| `connector` | Stays in the WHMCS connector unchanged: UI, data gathering, persistence, `localAPI` writes. | none |
| `cloud` | Moves to Sahdev Cloud and is removed from the distributed connector package. | `target` |
| `split` | The connector keeps gathering and persistence; the processing step moves to `target`. | `target` |
| `retired` | Dead in v5 (no callers). Recorded, not ported. | `note` |
| `fix` | Broken in v5. Ported with the intended behaviour fixed. | `note` |

`"auto": true` means the entry comes from the default rules in `sahdev_parity_default()` and has not
yet been reviewed by a person. Each migration phase reviews the entries it touches, tightens the
`target`, and removes `auto`. Release (Phase 7) requires zero `auto` entries.

## Gate checks

1. Every inventoried item is in the manifest.
2. There are no stale manifest entries.
3. Every disposition is valid, `cloud` and `split` entries have a `target`, and `fix` and `retired`
   entries have a `note`.
4. **AJAX reachability.** No handler sits after the `$allowedActions` gate without being allowlisted.
   This is the 5.0.3 bug where nine live-console and summon actions returned 400. Every allowlisted
   action has a handler. Any action that is referenced but has no handler must be marked `fix` or
   `retired`.
5. Every action the mobile app calls exists in `ajax.php`.

## Workflow

```bash
php scratch/saas_parity_inventory.php --stats   # counts per category
php scratch/saas_parity_inventory.php --sync    # after a code change: add new items (auto), drop removed ones
php scratch/test_saas_parity.php                # the gate CI runs
```

`--sync` never overwrites an existing entry, so reviewed dispositions are safe. It prints every
entry it removes. Check those before committing.

## Golden baseline: provider layer

`scratch/test_saas_golden_providers.php` pins the exact v5 behaviour of the four provider classes,
which move to Cloud. For each scenario it records:
- every HTTP request the class builds (URL, method, headers, decoded body; the time-dependent
  Replicate `Prefer` header is left out)
- the parsed result or error
- token usage and details
- the provider type

Coverage is 16 scenarios:
- `ticket_reply`, `raw_reply` and `malformed` for Google, OpenRouter, LM Studio and Replicate
- `chat_text` and `chat_tool_call` for OpenRouter and LM Studio

The baseline lives in `docs/saas/golden/provider-contracts.json`. The ported Cloud engine must
reproduce it, except for `fix` items, which are re-recorded deliberately with `--record`. Golden
baselines for the controller-level flows (AIController, Copilot loop, live chat, diagnostics,
cron/autopilot) are added in the phase that ports each one. Their existing `scratch/test_*`
fixtures already pin the connector-side contracts.

## Baseline (5.0.3, Phase 0)

The baseline has 1,945 items: 1,368 connector, 449 split, 109 cloud, 13 fix and 6 retired.

### Known defects recorded as `fix`

- **Unhandled chat actions.** `visitor_heartbeat` and `client_chat_feedback` are proxied by
  `sahdevcloud_clientarea`, but there is no handler for them.
- **Calls to `generateText()`, which does not exist.**
  - `admin_live_console_suggest_reply` and `ChatService::suggestCoPilotReply`.
  - `mobile_ai_suggest`, `MobileApiService::generateAiSuggestion` and `analyzeTicketAi`. These also
    build the provider without config.
- **OpenRouter model list.** `fetch_openrouter_models` calls `fetchModelsFromApi`, which does not
  exist, and passes the key still encrypted.
- **`OpenRouterAIProvider::generateResponse`.**
  - It drops `SCORE*`, `SENTIMENT_*` and `TAGS`.
  - It ignores `user_prompt_template`, the services summary, attachments, images and tools output.
  - It labels staff messages `[User]`.
  - In autopilot raw mode it returns `CLIENT_REPLY` instead of `__raw_text__`.
  - The golden file below pins all of this, so the fix shows up as a deliberate re-record.
- **OpenRouter provider resolution.** `AutopilotProcessor::resolveAutopilotProvider` maps
  `openrouter` to `GoogleAIProvider`. `ToolsExecutionService::initPrimaryProvider` throws for
  `openrouter`.
- **Token accounting.** `AIController::logRequest` never stores the input/output token split.
- **Copilot telemetry tool.** `copilot_tool:server_telemetry_query` calls `ServerTelemetryService`
  methods that do not exist.

### Retired

- **LM Studio browser path.** `executeLocalLMStudioCall`, `executeRewriteLMStudio`,
  `executeSnapLMStudio`, `saveResponseToBackend` and `buildPromptText` in `hooks.php` have no
  callers, because LM Studio runs server-side. In v6 it becomes the connector relay.
- **`ToolsExecutionService::generateSuggestions`.** It is private and never called.

### Fixed in Phase 0

- **Mobile signing secrets removed from tracking.**
  - `mobile/android/app/sahdev-release.jks` is untracked and git-ignored.
  - `build.gradle` reads signing values from `mobile/android/key.properties` (git-ignored) or from
    `SAHDEV_*` environment variables. CI restores them from GitHub secrets, and builds debug-signed
    when the secrets are absent.
  - The old keystore and its passwords are still in git history, so they must be **rotated** before
    the app is distributed to other companies.
  - `google-services.json` stays tracked. It is a Firebase client identifier, not a secret;
    restrict its API key to the `com.sahdev.ai` package in Google Cloud.

- **AJAX allowlist.** `admin_claim_summon`, `admin_dismiss_summon`,
  `admin_live_console_dismiss_summon`, `admin_live_console_edit_msg` / `delete_msg`, and
  `admin_live_console_canned_responses` / `create` / `update` / `delete` are now allowlisted.
  - Edit, delete and canned CRUD require `client_chat_manage`, the same permission as the
    `live_console` page.
  - Claim and dismiss stay unmapped, like `admin_live_console_takeover`, because the summon toast is
    also shown to `ticket_ai` and `settings_manage` admins.

## Review status (2026-11-30)

Every entry is reviewed. The gate now fails on any `auto` entry, so new code must be classified
before it merges. `scripts/parity_review.php` recorded the evidence on each entry (`reviewed`):

- **connector**: the code ships unchanged in the Cloud edition (`test_release_package.php`), and the
  gate's step 7 proves no local AI call runs without taking the Cloud branch first.
- **split / cloud**: every `target` was resolved against the Sahdev Cloud routes and classes.
- **fix / retired**: each note was confirmed in the code.

Corrections made in the review: the three diagnostic prompts are `split` (the connector keeps them
and sends their text to Cloud), and `OpenRouterAIProvider::generateChatStream` is `retired` (no caller).
