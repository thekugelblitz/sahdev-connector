# Change recipes

Checklists for the common kinds of change. Each one exists because forgetting a step breaks something non-obvious, so the consequence is noted next to the step. Grep the named anchors to find the current location.

## Contents
- A. New AJAX action
- B. New setting (org-wide)
- C. New table or column
- D. New admin page
- E. New or changed hook / injected UI
- F. New prompt key
- G. New AI provider type
- H. New permission
- I. New cron task
- J. Client-area / widget change
- K. Writing to WHMCS core data

---

## A. New AJAX action

1. Pick a name that matches its family's prefix: `client_chat_*` for visitors and clients, `mobile_*` for the app, `admin_live_console_*` for the console, `copilot_*` for Copilot. Plain names are for ticket and admin features.
2. Add it to `$allowedActions` in `ajax.php`. Without this the call returns 400.
3. Add it to `$actionPermissionMap` with the narrowest fitting `PERM_*`. Without this any admin can call it.
4. Confirm the CSRF branch covers it. Admin JS sends `token` from `data-sahdev-token` or `generate_token('plain')`.
5. Put the logic in a `lib/` class method and keep only a thin `elseif ($action === '...')` branch in `ajax.php`. Validate and cast every input (`(int)`, whitelist enums, length caps).
6. Return `json_encode(['status' => 'success', ...])`. On failure, use a proper HTTP code (403, 404, 409 or 422) and a user-safe message. Don't leak exception text for 500s. Always `exit`.
7. JS caller: POST to the module URL with `sahdev_act=ajax_handler&action=<name>&token=...` and handle both `status` values.
8. Test: extend the closest `scratch/test_*` fixture, or add one.

## B. New setting (org-wide)

1. Add the column to `$columns` in `SchemaManager::ensureSettingsColumns()` with a default that keeps today's behaviour.
2. Add the field to the right section of `AdminController::settings()`. Keep it inside the single settings form. For checkboxes, make sure the save path writes 0 when the box is unchecked; `test_settings_theme.php` asserts this pattern.
3. Read it with a fallback, for example `!empty($settings->my_flag)` or `(int) ($settings->my_limit ?? 10)`. A just-upgraded install may not have run the migration yet.
4. If staff may override it, add it to `AdminPreferences`, capped by the org value.
5. Clamp numeric ranges on save and on read.
6. Document it in `CODEBASE.md` or the feature's `docs/` page.
7. If Sahdev Cloud shows or syncs the setting: add the key to `docs/saas/contracts/settings-registry.json` by hand (merge, never overwrite), add it to a section in `scripts/settings_ui_build.php`, run `php scripts/settings_ui_build.php <sahdev-cloud>/contracts/v1/settings-ui.json`, check the diff keeps every hand-reviewed entry, and copy the registry to Cloud's `contracts/v1/settings-registry.json`. A generator whose output was edited by hand is merged into, never re-run over.

## C. New table or column

1. Add a `public static function ensureXTable(): void` to `SchemaManager` that checks `hasTable`, then runs `Capsule::schema()->create(...)` inside `try/catch (\Throwable)`.
2. Call it from `ensureAll()`.
3. Use `$table->engine = 'InnoDB';` for anything transactional or touched by Copilot operations. Index the columns you filter by (`ticket_id`, `admin_id`, `session_id`, `created_at`).
4. For columns on existing tables, add each one individually behind `hasColumn`, with a default or `nullable()`.
5. No destructive changes. To retire a column, stop reading it and leave it in place.
6. If the table grows without bound, add bounded cleanup through cron and a retention setting.
7. Check that it runs twice cleanly. "Upgrade twice" is part of the staging checklist.
8. Pre-upgrade rows: when a count, status or message reads the new column, list the states rows made before it can be in, decide what each shows, and add one fixture row per state. Word messages so they stay true for those rows.

## D. New admin page

1. Add `public function my_page()` to `AdminController`. It is reachable as `addonmodules.php?module=sahdevcloud&action=my_page`. Every public method is routable, so make helpers `private`.
2. Start with the permission check. On denial, return an alert rather than throwing.
3. On POST, call `check_token('WHMCS.admin.default')`, validate, save in a transaction when you write more than one row, then show a success or error alert.
4. Escape all output. Use the existing `.sahdev-ui` / `sdv-*` classes from `ui/admin-theme.css` so the Black, Dark and White palettes work. Wrap the page in `sahdev-page-container`.
5. Register it in the nav `$categories[...]['tools'][...]`, gated by the same `$has*Perm`.
6. Page-specific JS and CSS go in `ui/` and load the way `AdminTheme::assets()` loads them, not as new inline blobs.

## E. New or changed hook / injected UI

1. Find the existing `add_hook` for that hook point before adding another. Several hooks already return concatenated HTML, so extend the existing render function if that fits.
2. Return early unless you're on the right page (reuse the `sahdev_is_*_page()` helpers) and the admin is permitted.
3. Hooks run on every page load, so keep them cheap. No AI or remote calls. Defer heavy work to AJAX after load.
4. Guard against duplicate side effects for `TicketOpen` and `TicketUserReply`, since WHMCS can fire them through API imports and piping. Queue work idempotently, keyed by ticket and reply ID.
5. For injected HTML, give root elements and IDs a `sahdev-` prefix, scope CSS, and never break the host page if the JS throws: wrap init code in `try`.
6. If you change markup that has a UI test (`scratch/test_*_ui.cjs`), update the selectors in the test as well.

## F. New prompt key

1. Add a definition in `AdminController::getDefaultPromptDefinitions()` (key, label, description, default content).
2. Add the same hardcoded fallback in `AIController::loadPromptTemplates()`.
3. Seeding only inserts missing keys. Never overwrite `content` that an admin customised.
4. Document the placeholders (`{{...}}`) it supports in the description.
5. Prompts must not be able to grant permissions or tools. Enforce gating in PHP.

## G. New AI provider type

1. Create `lib/<Name>AIProvider.php` implementing `AIProviderInterface`, with timeouts, one bounded retry, `<think>` stripping and code-fence stripping, matching the existing providers.
2. Register it in `AIController::initializeProvider()` and wherever `TaskProviderResolver` builds providers.
3. Add it to the provider type options in `AdminController::providers()` (the add and edit forms).
4. Encrypt the key on save and decrypt on use.
5. Decide whether it runs server-side or in the browser (like LM Studio). Browser-side needs a JS branch in `hooks.php`.
6. Report token usage through `getLastTokenDetails()` so analytics and cost tracking keep working.

## H. New permission

1. Add a `PERM_*` constant, an entry in `getPermissionDefinitions()` (category, label, description, risk) and defaults in `getDefaultPermissionsForRole()`. Default high-risk permissions to off for non-super roles.
2. Use it in `$actionPermissionMap`, in page checks and in the nav gating.
3. Existing roles have stored permission rows, so decide and state whether existing roles get it. Defaulting to off is safest for risky features.

## I. New cron task

1. Implement it in a lib service. Call it from `CronProcessor`, which serves both the hook-driven cron and `cron/sahdev-cron.php`.
2. Make it idempotent and lock-protected, and bound the work per run (rows, time).
3. Gate it behind a setting, and show its status in Cron Center if operators need visibility.
4. Log a summary through `ModuleLogger` (no secrets). With `--verbose`, print the JSON summary.

## J. Client-area / widget change

1. The client widget and embed are rendered from `hooks.php` (`sahdevcloud_render_client_livechat_widget`, `sahdevcloud_serve_embed_js`) and served cross-origin. Never trust visitor input, and never expose another customer's data. Go through `ClientChatScopeService`.
2. Keep the widget working with no login (guest visitors) and on external sites under the CORS allowlist.
3. The client-area page is `templates/clientarea.tpl` (Smarty). Use `{$modulelink}`, escape with `|escape`, and leave layout to the active theme.
4. Respect the existing replay keys and typing and polling intervals. Faster polling multiplies server load across every visitor.

## K. Writing to WHMCS core data

Prefer, in order:
1. `localAPI('AddTicketNote', [...])` and its relatives, which run WHMCS hooks and logging.
2. The Copilot proposal, approval, journal and rollback framework (`CopilotOperationService`) for staff-approved mutations.
3. Direct Capsule writes only where that pattern already exists. State clearly that direct writes skip WHMCS hooks and notifications.
