# Testing, CI and release

## The test style used here

There's no PHPUnit in the module. Regression tests are plain scripts in `scratch/`:

- `scratch/test_*.php` run offline. They stub WHMCS (`Capsule`, `generate_token`, `check_token`, `localAPI`, ...) with in-memory or SQLite fixtures, `require` the **real** production classes and controller, and assert with a small `expect($cond, $msg)` helper that throws. They end by printing one `PASS: ...` line. Fixtures such as `render_settings_fixture.php`, `copilot_fixture.php`, `copilot_database_fixture.php` and `diagnostic_fixtures.php` hold the shared stubs, so reuse them instead of writing new stubs.
- `scratch/test_*_ui.cjs` / `test_command_workspaces.cjs` render the real PHP output to a localhost fixture and drive it in headless Chromium with Playwright. They respect `SAHDEV_PLAYWRIGHT` (package path), `SAHDEV_BROWSER_EXECUTABLE` and `SAHDEV_SCREENSHOTS`. Synthetic data only.
- `scratch/test_copilot_mysql.php` uses a real MariaDB/InnoDB database. It only accepts a loopback DSN whose database name is `sahdev_copilot_test` (or a suffixed variant), via `SAHDEV_COPILOT_MYSQL_DSN`, `SAHDEV_COPILOT_MYSQL_USER` and `SAHDEV_COPILOT_MYSQL_PASSWORD`. Never point it anywhere else.
- Files like `check_run.php`, `get_live_log.php`, `inspect_live_payload.php` and `test_live_suite.php` touch a live install. Don't run them unless the user asks.

When you add a feature, add `scratch/test_<feature>.php` in the same style. Exercise the real class, the persistence boundary, a failure or rollback path and the disabled-setting path. Add it to the relevant workflow.

## CI (.github/workflows)

- `diagnostics.yml` (push to `v5.0`, and all PRs): lints `lib/`, `controllers/`, `modules/`, `hooks.php` and `ajax.php` on **PHP 7.4 and 8.2**. Runs the diagnostic, settings, command-station and copilot offline tests, `test_copilot_ajax.cjs`, the Copilot browser flow, and the MariaDB concurrency test.
- `case-timeline.yml`: Case Timeline, diagnostic workflow and autopilot draft tests, plus the timeline, command-workspace and autopilot browser tests.
- `build_apk.yml`: builds the Flutter app on Flutter `3.22.x`. See `mobile-app.md`. It is currently failing on `CardThemeData`.

The active development branch is `v5.0`.

## scripts/verify.sh

Run it from the repo root:

- `scripts/verify.sh` checks files changed against git HEAD.
- `scripts/verify.sh path...` checks specific files.
- `scripts/verify.sh --ci` runs the full offline CI set.

It lints with every PHP binary it finds (`php`, `php7.4`, `php8.2`), runs `node --check` on JS, runs the offline tests mapped to the changed files, and lists the browser tests you should also run. On the Windows dev box, run it from Git Bash or WSL. If PHP isn't installed locally, say so in your report, and note that the user can rely on CI.

Exit code 0 is not proof that a PHP test ran: the `lib/` guards end the process with 0 when `WHMCS` is not defined. So verify.sh passes a PHP test only when it exits 0, never prints the guard's "cannot be accessed directly", and its last line (separator lines such as `=====` aside) is its own pass line (`PASS`, `passed` or `SUCCESS`). A last line starting with `SKIP` is reported as skipped, not passed. A new test defines `WHMCS` (`defined('WHMCS') || define('WHMCS', true);`) before it loads `lib/` files, and ends with its pass line. verify.sh adds `-d extension=sodium` when the local PHP has the extension file but has not loaded it (XAMPP).

## What local tests can't prove

State this explicitly in your report when it applies. Fixtures don't validate:
- the deployed WHMCS admin or client theme (including Lagom), or the real WHMCS version's markup;
- real MySQL `GET_LOCK` and engine behaviour, beyond the MariaDB test;
- production provider credentials, ToolsAPI behaviour or live DNS;
- restricted staff roles against real `tblsahdevcli_role_permissions` data.

The staging checklist in `docs/V5-RELEASE.md` ("Before production enablement") is the bar for release: upgrade twice, missing-target and follow-up flows, unrelated-customer isolation, provider timeouts or malformed JSON, tool timeouts, parallel requests and lock release, emergency stop, and cron completion.

## Release steps (only when the user asks to cut a release)

1. Bump `sahdevcloud_config()['version']` and the version in `README.md`.
2. Add release notes: a `docs/V<x>-RELEASE.md`, or a dated section in `CODEBASE.md` §1. Cover new tables, columns, settings, actions, prompt keys and permissions, the defaults chosen, the upgrade path and rollback.
3. Confirm that every schema change is in `SchemaManager::ensureAll()`, so uploading the files and loading any admin page is enough. No re-activation required.
4. Package only the module files. Exclude `saas2/`, `build/`, `design/`, `scratch/` (unless shipping tests), `mobile/`, `mobile_apk/`, `.git*`, `.agents`, `.cursor` and other tooling folders. Earlier packages live under `build/moduleV1-package-*`, so check one if you need the expected layout.
5. Rollback guidance: restore the previous files and disable the new automation. Additive tables and columns can stay.
