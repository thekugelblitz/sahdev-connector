# Testing, CI and release

## The test style used here

There's no PHPUnit in the module. Regression tests are plain scripts in `scratch/`:

- `scratch/test_*.php` run offline. They stub WHMCS (`Capsule`, `generate_token`, `check_token`, `localAPI`, ...) with in-memory or SQLite fixtures, `require` the **real** production classes and controller, and assert with a small `expect($cond, $msg)` helper that throws. They end by printing one `PASS: ...` line. Fixtures such as `render_settings_fixture.php`, `copilot_fixture.php`, `copilot_database_fixture.php` and `diagnostic_fixtures.php` hold the shared stubs, so reuse them instead of writing new stubs.
- `scratch/test_*_ui.cjs` / `test_command_workspaces.cjs` render the real PHP output to a localhost fixture and drive it in headless Chromium with Playwright. They respect `SAHDEV_PLAYWRIGHT` (package path), `SAHDEV_BROWSER_EXECUTABLE` and `SAHDEV_SCREENSHOTS`. Synthetic data only.
- `scratch/test_copilot_mysql.php` uses a real MariaDB/InnoDB database. It only accepts a loopback DSN whose database name is `sahdev_copilot_test` (or a suffixed variant), via `SAHDEV_COPILOT_MYSQL_DSN`, `SAHDEV_COPILOT_MYSQL_USER` and `SAHDEV_COPILOT_MYSQL_PASSWORD`. Never point it anywhere else.
- Files like `check_run.php`, `get_live_log.php`, `inspect_live_payload.php` and `test_live_suite.php` touch a live install. Don't run them unless the user asks.

When you add a feature, add `scratch/test_<feature>.php` in the same style. Exercise the real class, the persistence boundary, a failure or rollback path and the disabled-setting path. Add it to the relevant workflow.

## CI (.github/workflows)

- `diagnostics.yml` (every PR): lints `lib/`, `controllers/`, `modules/`, `hooks.php` and `ajax.php` on **PHP 7.4 and 8.2**, runs the offline contract, lifecycle and Incident Center tests, the Copilot browser flow and the MariaDB concurrency test. `release.yml` calls it on the tagged commit before it builds.
- `case-timeline.yml`: Case Timeline, diagnostic workflow and autopilot draft tests, plus the timeline, command-workspace and autopilot browser tests.
- `build_apk.yml`: builds the Flutter app (Flutter `3.50.1`) on push. See `mobile-app.md`.
- `release.yml`: on a `v*` tag, runs the diagnostics, then builds, signs and publishes the connector zip.

`main` is protected: a merge needs `php (7.4)`, `php (8.2)`, `copilot-browser`, `copilot-innodb`, `case-timeline` and `GitGuardian Security Checks`, admins included. Branch from `origin/main`.

## Fakes for code that calls a remote server

For code that makes a sequence of remote calls (account reads over cPanel, ToolsAPI, Cloud):
- The fake can fail or delay **one named call** while the others answer, and one test does that for the slowest call. A fake with one global failure switch only proves the all-or-nothing case; real servers fail one call at a time, by being slow.
- A parameter that changes how much work the remote side does (line count, page size, time range) is unproven after it is raised. The release report says so and names the live run that will prove it.
- A rule that gives up on the whole sequence needs more than one signal.

## Browser tests

verify.sh lists the browser fixtures (`*_ui.cjs` and any `.cjs` that requires Playwright) for the changed files. Run them with an existing Playwright package and Chromium: set `SAHDEV_PLAYWRIGHT` (package path) and `SAHDEV_BROWSER_EXECUTABLE`; look in a local `node_modules`, the npx cache and `ms-playwright` before calling a test unrunnable, and report a missing dependency as SKIPPED with its cause, never as a pass or fail. Screenshots are written only when `SAHDEV_SCREENSHOTS`/`SAHDEV_SHOT` asks, outside the tracked tree.

## Live checks on the owner's WHMCS

- Read-only means what the server does, not which controls you touch: before crawling admin pages, grep each page's handler for writes on GET (`insertGetId`, `->insert`, `->update`, `getOrCreate*`) and leave such URLs out or give them the parameter that makes them read-only.
- Colour changes: run `scratch/contrast_audit_live.js` (pasted into the signed-in admin tab; client-side, saves nothing) on all Workspace pages in all three themes, before and after, against a baseline of main.
- A value seen on the live install is evidence about the release that wrote it: date it before blaming current code.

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

## Release steps

The full procedure (choosing the next free version, the four version places, `lib/Changelog.php`, merge, tag, Cloud mirror, the owner's Update) is the sahdev-release skill. In short:

1. Version in `lib/Cloud/CloudMigrator.php` `VERSION`, `sahdevcloud.php` `'version'`, `README.md`, and a new top entry in `lib/Changelog.php` (plain words for staff; `scratch/test_help_page.php` checks it matches).
2. Every schema change is in `SchemaManager::ensureAll()`, so updating the files and loading any admin page is enough.
3. Merge after the six checks pass, then push an annotated `vX.Y.Z` tag on the merge commit. `release.yml` packages, signs and publishes; never upload a zip built on Windows.
4. Rollback: restore the previous files (the Updates card offers "Roll back to <previous>") and disable new automation. Additive tables and columns can stay.
