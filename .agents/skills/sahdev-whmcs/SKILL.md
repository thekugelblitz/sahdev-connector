---
name: sahdev-whmcs
description: Project guide for the Sahdev connector, the AI support addon for WHMCS that runs on live installs as modules/addons/sahdevcloud (repo sahdev-connector; sahdev-main is the legacy copy). Use it for any code change in that addon - features, bug fixes, AJAX actions, admin pages, settings, DB columns and tables, hooks, cron, prompts, AI providers, live chat, Copilot, diagnostics, account work, Incident Center or the client-area widget - and for WHMCS addon, provisioning-module, hook and Smarty work done for Sahdev. Use it even when the request only names a file (hooks.php, ajax.php, AdminController.php, SchemaManager) or a feature (Autopilot, Case Timeline, Ticket Insights). Releases go to sahdev-release, the staff app to sahdev-android-app, Sahdev Cloud to sahdev-cloud, deploys to sahdev-deploy, customer-account access (WHM/cPanel, customer SSH) to sahdev-server-connection, API contracts between the pieces to sahdev-apis.
---

# Sahdev connector (WHMCS) development

> Supporting files live in the repo at `./.agents/skills/sahdev-whmcs/` (`references/*.md`, `scripts/verify.sh`). Paths below are relative to the repo root. If that folder is missing, the rules here still apply; fall back to `CODEBASE.md` and grepping the code.

Sahdev is a production WHMCS addon (version: `lib/Cloud/CloudMigrator.php` `VERSION`). It adds AI ticket analysis, reply drafting, a client live-chat widget, an admin Ops Copilot, server telemetry, Incident Center, account looks and fixes inside cPanel, and diagnostic tools to WHMCS. Real hosting companies run it, so the question for every change is: **does this keep existing installs working after they update the files, without re-activating the module?**

The repo root *is* the module folder. It deploys as `<whmcs>/modules/addons/sahdevcloud/`, so `dirname(__DIR__, 3)` from the root reaches WHMCS `init.php`.

## Which repository owns what

- **sahdev-connector** (`E:\MainStream\Code\sahdev-connector`, origin `thekugelblitz/sahdev-connector`): the live addon. Work here.
- **sahdev-main** (origin `thekugelblitz/sahdev`, private, legacy): the original addon. Names differ: `SahdevCloud` → `Sahdev`, `tblsahdevcli_` → `tblsahdev_`, `sahdevcloud_` → `sahdev_`. When a shared fix matters there too, compare rename-aware: `diff <(sed 's/SahdevCloud/Sahdev/g; s/tblsahdevcli_/tblsahdev_/g' <connector file>) <sahdev-main file>`.
- **sahdev-cloud**: the Laravel service (prompts, settings UI, release mirror, status pages, billing). Load the sahdev-cloud skill for work there.
- **Other skills** (local Claude Code only; if one is missing, the rules here still apply): sahdev-server-connection for account work (looks, Site Fixes, the change engine, the lanes, the PIN); sahdev-apis before changing a request or response another piece reads (Cloud, the staff app) or a hook; sahdev-deploy for getting a release onto the live WHMCS and Cloud.
- **ToolsAPI**: the owner's own service. Ask before changing it; push only to branch `dhruval`.
- Generators that feed Cloud: `scripts/settings_ui_build.php` writes Cloud's `contracts/v1/settings-ui.json`, and `docs/saas/contracts/settings-registry.json` is hand-edited. Merge new keys into these files; never re-run a generator over hand-reviewed output (see `references/recipes.md` B).

## Ignore these folders unless the user asks

- `build/`, `design/`, `mobile_apk/`, `.git/`: build output, mockups, binaries. `saas2/` (sahdev-main only): abandoned.
- `mobile/` is the Flutter staff app: load the sahdev-android-app skill for it.

## Know where you are before editing

Three files are huge (hundreds of KB to over 1 MB). Never read them whole: `grep -n` the function or array, then read that line range.

| File | What lives there |
|---|---|
| `sahdevcloud.php` | WHMCS contract: `sahdevcloud_config/activate/deactivate/upgrade/output/clientarea`. Base table creation in activate. |
| `ajax.php` | The single JSON endpoint for admin, client-chat and mobile calls. Order: CORS → auth (session or mobile token) → `$allowedActions` → CSRF → `$actionPermissionMap` → handler branches. |
| `hooks.php` | Every `add_hook`, plus inline HTML, CSS and JS for the ticket panel, Copilot drawer, live-chat widget and embed script. |
| `controllers/AdminController.php` | One public method per admin page (`?action=<method>`), nav categories (`getNavigationMarkup`), prompt definitions. |
| `lib/*.php` | Domain services, namespace `SahdevCloud\Lib`, loaded by `autoload.php`. `lib/Cloud/` talks to Sahdev Cloud. |
| `lib/SchemaManager.php` | Idempotent migrations (`ensureAll()`), called from upgrade, ajax and admin paths. |
| `lib/PermissionService.php` | Feature permission constants and role checks. |
| `ui/*.js, ui/*.css` | Extracted admin assets, scoped under `.sahdev-ui`; `ui/admin-theme.css` holds the host-theme overrides. |
| `scratch/test_*.php / .cjs` | Offline regression fixtures that CI runs. Not throwaway code. |

Read `references/architecture.md` before your first non-trivial change in a session. `CODEBASE.md` is partly stale; trust the code.

## Rules that matter in this codebase

1. **Schema changes go in `SchemaManager`, guarded and additive.** Use `hasTable`/`hasColumn`, give new columns defaults, wrap each step in `try/catch (\Throwable)` so one failure can't break the admin area, and call the new `ensure*` from `ensureAll()`. Never drop, rename or rewrite production data unless asked. Tables used by Copilot operations are InnoDB. **Rows from before the column exist:** when a status, count or message depends on the new column, list the states old rows can be in, decide what each shows, and add one fixture row per state.
2. **A new AJAX action is registered in three places:** `$allowedActions` (else 400 "Unsupported action"), `$actionPermissionMap` with the right `PermissionService::PERM_*` (else any admin can call it), and its handler branch. Admin calls send the WHMCS `token`. Client-chat and mobile actions have their own auth: copy a neighbouring action. Responses are `{"status":"success"|"error", ...}`; clear output buffers before echoing.
3. **Admin pages: permission check, CSRF on POST, escaped output.** `check_token('WHMCS.admin.default')`, `generate_token('form')`, `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`. Gate the nav entry with the same permission. A page handler must not write on GET (an opened page is not an action).
4. **Database access is Capsule only,** with bindings. WHMCS core tables are read-only except through an established path (`CopilotOperationService` proposal, journal, rollback). Use `localAPI()` or the Copilot operation framework for new writes.
5. **Secrets stay secret.** Keys use WHMCS `encrypt()`/`decrypt()`. Server secrets are read through one helper (`ServerTelemetryService::whmTokens()` / `safeDecrypt()`). Never log keys, passwords, full prompts or raw payloads unless a debug setting allows it.
6. **Defaults preserve current behaviour.** New toggles default to today's behaviour, or off for risky automation. Org settings are the ceiling; per-admin preferences only narrow them.
7. **PHP 7.4 and 8.2.** No `match`, constructor promotion, `enum`, `readonly`, `?->`, union types, `str_contains`/`str_starts_with`. Never name a method, function or constant like a PHP 8 keyword (`match`, `enum`, `readonly`, `mixed`, `never`).
8. **Keep new pieces small.** New logic goes in a new `lib/` class; edits to the giant files stay thin glue. Ask before refactoring them.
9. **Every file guards direct access** (`if (!defined("WHMCS")) die(...)`), except `ajax.php` and the CLI cron runner.
10. **Front-end code runs inside someone else's theme** (WHMCS admin themes, Lagom). Scope CSS under `.sahdev-ui`/`sahdev-`, namespace JS globals, read CSRF from `data-sahdev-token`, use `sahdev_act` not `action`. Form fields never use the names WHMCS or the addon routes on: `module`, `action`, `token`, `a`. Scoping selects but does not win: colours that must hold follow the sahdev-design skill (the `:where()` + `!important` pattern).
11. **A feature that shows only in some state gets an always-visible entry point** (an update offer, an alert, a warning): a row or card that says in words when there is nothing to do.
12. **AI text follows its channel.** Tenant text reused on another channel gets that channel's output format placed after it in the prompt, and the reply is normalised in code (a ticket runbook's "respond in JSON" once leaked raw JSON into live chat).

## Workflow for a change

1. **Start on the real base.** `git fetch origin`, then a new worktree from `origin/main` (local `main` lags by weeks). Re-check each reported defect and each "already failing" test on that base, and say which were already fixed. Grep for the action, setting, table or function and copy the closest existing pattern. When a value from the live system is the evidence, date it (`updated_at`, request time) and find which release was live then before blaming current code.
2. **Plan the touch points.** Some subset of schema, setting, lib service, ajax registration, admin UI, hook or JS, prompt key, permission, test, docs. Follow the matching recipe in `references/recipes.md`. List each runtime capability the feature needs on the customer's server (a PHP extension such as sodium, zip, a writable module folder, outbound HTTPS), check the live install has it, or plan the fallback. For a change to what the AI is told, list every block that reaches the prompt on each channel and which wins on conflict; live chat assembles it in `ChatService::processClientMessage`, `ClientChatScopeService::buildPublicScope` and Cloud's `ChatAi::liveChatSystem` / `PromptLibrary::book` (coupons, announcements, website sources, KB articles and the last 8 messages also reach it).
3. **Ask first** before changing a public contract or response shape (JS, mobile app, embed widget, Cloud `contracts/v1`), migrating production rows, loosening a permission or CSRF check, or enabling automation by default.
4. **Implement** the smallest safe change.
5. **Verify.** Before editing, record each mapped test's result on untouched main. After: `bash .agents/skills/sahdev-whmcs/scripts/verify.sh [changed files...]`. Run it again after any edit made after the last run, right before commit. Extend the fixture a change touches; new features get `scratch/test_<feature>.php` and a line in `.github/workflows/*.yml`. Code inside a `catch (\Throwable)` needs a grep that each called method exists: the catch turns a missing method into silence. Fake tokens, keys and device IDs are visibly fake (`str_repeat('c', 22)`) or built at runtime: GitGuardian scans every commit of a PR. For AI text, run a fixed set of invented customer messages on the real model (how-to, needs staff, refund, "did you fix it", Hinglish, angry) and, with the owner's OK, ask the real widget the customer's own question before and after. UI changes: the sahdev-design skill's checks. `references/testing-and-release.md` covers fixtures, remote-call fakes, browser tests and live checks.
6. **Commit** by name or after `git status --short`: tests that write screenshots or output files must not ride along. Version bumps and changelog entries belong to the sahdev-release skill.
7. **Report** in plain words: what changed and why, compatibility (schema, contracts, defaults), what was verified versus what needs a live WHMCS, rollback order (settings, data, code; run the old code against the new data first). Click paths for the owner are traced from `getNavigationMarkup` to the rendered control and quoted with the labels the owner's version prints; say when a path was not seen live. Say how to see the feature in the owner's current state. Before naming another session's work as pending, probe its live state (route, deployed commit, tag) and quote the probe.

## Wider WHMCS work

Provisioning modules, standalone hooks and client-area templates: read `references/whmcs-platform.md` first. It covers the module contracts, hook points, Smarty overrides, `localAPI`, how WHMCS stores server credentials, and the request names WHMCS routes on.

## Environment notes

- Dev machine is Windows (repo on `E:`), production is Linux: name files exactly like their classes.
- The Bash tool turns `\\` into `\` before bash runs; a guard hook refuses commands the halving would change. Write scripts with the Write tool and run the file. Git Bash rewrites `origin/main:path` arguments: prefix `MSYS_NO_PATHCONV=1` for `git show`.
- Never pipe a secret from PowerShell into a CLI (it changes the bytes): `gh secret set NAME < file`.
- `toolsapi-2hs-in-openapi.json` is the ToolsAPI contract used by `modules/ToolsExecution` and diagnostics. Validate tool arguments against it.
