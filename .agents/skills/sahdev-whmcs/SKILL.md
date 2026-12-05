---
name: sahdev-whmcs
description: Project guide for Sahdev, the HostingSpell AI support addon for WHMCS (modules/addons/sahdevcloud, repo E:\MainStream\Code\sahdev-main). Use it for any work on this codebase. That covers new features, bug fixes, AJAX actions, admin pages, settings, DB columns and tables, hooks, cron, prompts, AI providers, live chat, Copilot, diagnostics or the client-area widget. It also covers WHMCS addon, provisioning-module, hook and Smarty template work done for Sahdev, and the Flutter mobile app in mobile/. Use it even when the request just names a file (hooks.php, ajax.php, AdminController.php, SchemaManager) or a feature such as Autopilot, Case Timeline or Ticket Insights, without saying "Sahdev".
---

# Sahdev (WHMCS) development

> Supporting files live in the repo at `.agents/skills/sahdev-whmcs/`: `./.agents/skills/sahdev-whmcs/references/*.md` and `./.agents/skills/sahdev-whmcs/scripts/verify.sh`. Paths below are relative to the repo root. If that folder is missing, the core rules here still apply. Fall back to `CODEBASE.md` and grepping the code.

Sahdev is a large, production WHMCS addon (version in `sahdev.php` → `sahdevcloud_config()['version']`, 5.0.3 at time of writing). It injects AI ticket analysis, reply drafting, a client live-chat widget, an admin Ops Copilot, server telemetry, incident detection and diagnostic tools into WHMCS. Real hosting companies run it, so the guiding question for every change is: **does this keep existing installs working after they upload new files, without re-activating the module?**

The repo root *is* the module folder. It deploys as `<whmcs>/modules/addons/sahdevcloud/`, so `dirname(__DIR__, 3)` from the root reaches WHMCS `init.php`.

## Ignore these folders unless the user asks

- `saas2/`: an abandoned attempt to turn Sahdev into SaaS. Don't read from it, copy patterns from it, or "fix" it.
- `build/`, `design/`, `mobile_apk/`, `.git/`: build output, design mockups and binaries.
- `mobile/` is a separate Flutter Android app for staff live chat. Only touch it for mobile tasks, and then read `./.agents/skills/sahdev-whmcs/references/mobile-app.md`.

## Know where you are before editing

Three files are huge (hundreds of KB to over 1 MB). Never read them whole. Use `grep -n` to find the function or array you need, then read that line range:

| File | What lives there |
|---|---|
| `sahdev.php` | WHMCS contract: `sahdevcloud_config/activate/deactivate/upgrade/output/clientarea`. Base table creation in `sahdevcloud_activate()`. |
| `ajax.php` | The single JSON endpoint for admin, client-chat and mobile calls. Order: CORS → auth (session or mobile token) → `$allowedActions` whitelist → CSRF → `$actionPermissionMap` → handler branches. |
| `hooks.php` | Every `add_hook` call, plus inline HTML, CSS and JS for the ticket panel, Copilot drawer, live-chat widget and embed script. |
| `controllers/AdminController.php` | One public method per admin page (`?action=<method>`), plus nav categories and prompt definitions. |
| `lib/*.php` | Domain services, namespace `SahdevCloud\Lib`, loaded by `autoload.php`. |
| `lib/SchemaManager.php` | Idempotent migrations (`ensureAll()`), called from upgrade, ajax and admin paths. |
| `lib/PermissionService.php` | Feature permission constants and role checks. |
| `ui/*.js, ui/*.css` | Newer extracted admin assets, scoped under `.sahdev-ui`. |
| `scratch/test_*.php / .cjs` | Offline regression fixtures that CI runs. Not throwaway code. |

`./.agents/skills/sahdev-whmcs/references/architecture.md` has the full map: request flows, tables, providers, permissions and settings. Read it before your first non-trivial change in a session. `CODEBASE.md` in the repo is useful, but parts are stale (its body still describes v2.x). Trust the code over it.

### Which repository owns what

This guide was written for sahdev-main, but the product now spans three repositories. Check which one you are in before you edit:

- **sahdev-connector** is the addon that runs on the live WHMCS, as `sahdevcloud`. It is a renamed copy of sahdev-main: `Sahdev` becomes `SahdevCloud`, `tblsahdev_` becomes `tblsahdevcli_`, and `sahdev_` functions become `sahdevcloud_`. When you fix shared logic, check the same code in both copies.
- **sahdev-cloud** is the Laravel service at `/var/www/sahdev-cloud`. Prompts, settings, release copies and status pages live there.
- **sahdev-main** is the original addon. It is legacy.
- **ToolsAPI** is the owner's own service, not an outside vendor. Ask before you change it.

Working notes for these repositories:

- Cloud tests: run `php -d extension=sodium vendor/bin/pest`, never `php artisan test`, which drops the `-d` flag in its child process.
- A new Cloud worktree: copy `vendor`, run `composer dump-autoload` and copy `.env`. Only `node_modules` can be a junction; a junctioned `vendor` loads the other worktree's code.
- Cloud deploys follow `deploy/SERVER-CHECKLIST.md`, over SSH with the Cloud key (`~/.ssh/sahdev_cloud`).
- Connector releases: merge, then push an annotated `vX.Y.Z` tag. `release.yml` builds and publishes the zip. Never upload a zip built on Windows.

## Rules that matter in this codebase

These come from how WHMCS loads addons and from mistakes this project has already designed against. Each says why, so you can apply it sensibly.

1. **Schema changes go in `SchemaManager`, guarded and additive.** Installs upgrade by overwriting files, and `sahdevcloud_upgrade()` / `ensureAll()` run on the next request. Use `hasTable`/`hasColumn` checks, give new columns defaults, and wrap each step in `try/catch (\Throwable)` so one failure can't break the admin area. Never drop, rename or rewrite production data unless the user explicitly asks. Make sure the new `ensure*` method is called from `ensureAll()`. New tables that take part in Copilot operations must be InnoDB.
2. **A new AJAX action has to be registered in three places.** Add it to `$allowedActions` (otherwise the endpoint returns 400 "Unsupported action"). Add it to `$actionPermissionMap` with the right `PermissionService::PERM_*` (otherwise any logged-in admin can call it). Then add its handler branch. Admin calls must send the WHMCS `token` (CSRF). Client-chat and mobile actions have their own auth paths, so read how neighbouring actions in that family authenticate and copy that. Responses are always `{"status":"success"|"error", ...}` JSON. Clear output buffers before echoing, because stray HTML from WHMCS breaks `JSON.parse` in the browser.
3. **Admin pages need a permission check, CSRF on POST, and escaped output.** Use `check_token('WHMCS.admin.default')` on POST, `generate_token('form')` in forms, and `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` on everything echoed. Add the page to the nav categories, gated by the same permission.
4. **Database access is Capsule only.** Use `WHMCS\Database\Capsule` with bindings. Never concatenate request input into SQL or table names. Treat WHMCS core tables (`tbltickets`, `tblclients`, `tblhosting`, ...) as read-only. The exception is code that already writes through an established path, such as `CopilotOperationService` with its proposal, journal and rollback flow. Don't add new direct writes to core tables. Use WHMCS `localAPI()` or the Copilot operation framework instead.
5. **Secrets stay secret.** Provider API keys are stored with WHMCS `encrypt()` and read with `decrypt()`. Never log keys, passwords, full prompts or raw gateway payloads in `ModuleLogger`/`tblsahdevcli_module_logs` unless a debug setting explicitly allows it. The privacy promises in `docs/V5-RELEASE.md` depend on this.
6. **Defaults preserve current behaviour.** New feature toggles default to the behaviour installs have today, or to off for risky automation. Org settings in `tblsahdevcli_settings` are the ceiling, and per-admin preferences (`AdminPreferences`) can only narrow them.
7. **Stay compatible with PHP 7.4 and 8.2.** CI lints on both. Don't use `match`, constructor property promotion, `enum`, `readonly`, the nullsafe `?->`, union types or `str_contains`/`str_starts_with`.
8. **Keep each new piece small, even though the big files are monolithic.** Put new logic in a new `lib/` class and keep `hooks.php` / `ajax.php` / `AdminController.php` edits to thin glue. Don't refactor the giant files as a side effect of an unrelated task. If you want to refactor them, say so and ask.
9. **Every file guards direct access.** Use `if (!defined("WHMCS")) die(...)`, except `ajax.php` and the CLI cron runner, which bootstrap `init.php` themselves.
10. **Front-end code lives inside WHMCS admin and client themes,** including third-party ones such as Lagom. Scope CSS under `.sahdev-ui` or a `sahdev-` prefix, and namespace JS globals. Read the CSRF token from `data-sahdev-token`, and use the `sahdev_act` parameter, never `action`, which collides with WHMCS and Lagom routing.

## Workflow for a change

1. **Locate.** Grep for the action name, setting key, table or function, and read the surrounding code. Find the closest existing feature and copy its pattern. Consistency matters more than elegance here.
2. **Plan the touch points.** Usually some subset of schema, settings column, lib service, ajax registration, admin UI, hook or JS, prompt key, permission, test and docs. `./.agents/skills/sahdev-whmcs/references/recipes.md` has a step-by-step checklist for each common change type (new AJAX action, setting, table, admin page, hook, prompt key, AI provider, permission, cron task, client-area page). Follow the matching recipe so you don't miss a registration point. For a change to what the AI is told, list every block that reaches the prompt on each channel, and which one wins on conflict.
3. **Ask first** when a change would alter a public contract or response shape that the JS, mobile app or embed widget relies on, migrate or rewrite existing production rows, loosen a permission or CSRF check, or enable automation by default.
4. **Implement** the smallest safe change.
5. **Verify.** Run `bash .agents/skills/sahdev-whmcs/scripts/verify.sh [changed files...]` from the repo root. It lints changed PHP on the local PHP (and on 7.4 and 8.2 when available) and runs the scratch regression tests related to the files you touched. If you changed behaviour that a fixture covers, update or extend that fixture. For new features, add a `scratch/test_<feature>.php` in the same style, and add it to `.github/workflows/*.yml` when it should run in CI. `./.agents/skills/sahdev-whmcs/references/testing-and-release.md` explains the fixtures, CI jobs and staging expectations. Before you edit, record each mapped test's result on untouched main, so you know which failures were there already. For a change to AI text, also run a fixed set of invented customer messages on the real model from a temporary copy before deploying: how-to, needs staff, refund, "did you fix it", Hinglish and angry. Expect several rounds.
6. **Document.** Bump `sahdevcloud_config()['version']` only when the user is cutting a release. Add a dated section near the top of `CODEBASE.md` (§1 already uses this style) or a `docs/*.md` page for significant features: tables, AJAX actions, settings, prompt keys and permissions added.
7. **Report** what changed (files and why), compatibility notes (schema, contracts, defaults), what you verified versus what still needs a real WHMCS staging run, and any rollback notes. Before you write rollback steps, run the old code against the new settings and data, and list the order in which settings, data and code go back.

## Wider WHMCS work

The user also builds provisioning (server) modules, standalone hooks and client-area themes or templates for this business. `./.agents/skills/sahdev-whmcs/references/whmcs-platform.md` covers the WHMCS contracts for addon, provisioning and registrar modules, hook points, Smarty template overrides and `localAPI`. It also explains how Sahdev's telemetry relates to server modules (cPanel/WHM, Plesk, DirectAdmin). Read it for anything outside this addon's existing code.

## Environment notes

- The dev machine is Windows (repo on `E:`), while production is Linux. File and class names are case-sensitive in production. `autoload.php` papers over some cases, but name files exactly like their classes.
- On this machine the Bash tool turns `\\` into `\` before bash runs. Edit text that holds a backslash with the Edit tool. Write scripts with the Write tool and run the file. A guard hook (`~/.claude/hooks/backslash-guard.cjs`) refuses a Bash command where the halving would change what bash runs.
- `TODO.md` currently holds a failing Flutter CI log, not a real task list.
- `toolsapi-2hs-in-openapi.json` is the ToolsAPI contract used by `modules/ToolsExecution` and the diagnostics workflow. Validate tool arguments against it instead of guessing.
