# Sahdev 6.0: AI on Sahdev Cloud

In Sahdev 6, the WHMCS module becomes a connector: AI runs on Sahdev Cloud.
- **Stays in WHMCS:** tickets, live chat, the Copilot, diagnostics, caches, summaries and logs. The
  module still gathers and PII-scrubs ticket data locally.
- **Moves to Cloud:** the AI work itself (prompts, the provider call, fallback, parsing and
  credits). Ticket text is processed per request and not stored on Cloud.

The release package is the **Cloud edition**. It ships without the local AI engine, so AI turns on
when a Sahdev Cloud license is activated. A v5 install upgraded to 6.0 keeps every ticket, chat,
setting and table, but **AI features are off until the license is activated**. A red banner in
the WHMCS admin says so.

## What runs where

| Feature | WHMCS (connector) | Sahdev Cloud |
|---|---|---|
| Ticket analysis, open context, summaries, history, rewrite, quality score, canned templates | Context gathering, PII scrub, cache, scores, audit, logs | Prompts, intents, runbooks, routing, provider call, parsing |
| Cron insights, Autopilot | Queues, eligibility, posting, idempotency | The insights and draft calls |
| Incidents, metrics anomalies, case timeline | Queries, storage | Clustering, rules, interpretation (no AI, no credits) |
| Copilot | The loop, every tool run, proposals, approve and rollback | One model round per step |
| Live chat, reply drafts (console and mobile) | Quotas, takeover, summon, context, storage | Prompt assembly, provider call, failover |
| Diagnostics | Intent regexes, recipe, locks, the SSRF guard, cache | The planner call; ToolsAPI calls with the vendor key |
| Push notifications | Recipients, toggles, device tokens | FCM send with the vendor Firebase project, unless you keep your own |
| Model list ("Fetch Live Models") | Picking the model | The OpenRouter catalogue |

The details per phase are in [docs/saas/CONNECTOR.md](saas/CONNECTOR.md), and the API is in
[docs/saas/contracts/](saas/contracts/).

## Try it beside production (parallel install)

The trial edition installs as its own addon, so the production module and its data stay untouched.

1. Build it: `php scripts/package_release.php --parallel`. This gives `sahdevcloud-<version>.zip` with
   `modules/addons/sahdevcloud/` (addon **Sahdev Cloud Connector**, tables `tblsahdevcli_*`).
2. Upload it to the WHMCS root. In **System Settings > Addon Modules**, deactivate **Sahdev AI
   Intelligence** (production) and activate **Sahdev Cloud Connector**. The two cannot be active at
   once, because their code shares class names.
3. On first activation it copies every production table into its own `tblsahdevcli_*` tables, once
   (`lib/Cloud/ParallelImport.php`). Production tables are only read. The Cloud connection is not
   copied: open **Sahdev Cloud** in the new addon and activate with the same license. It registers
   as a second installation.
4. While you test, point anything that calls the addon by path at the new folder:
   - the website live chat embed snippet (`modules/addons/sahdevcloud/embed.js`);
   - a server crontab that runs `modules/addons/sahdevcloud/cron/sahdev-cron.php`.
   The staff app (from this build on) tries `sahdevcloud` first and falls back to `sahdev`.
5. To go back, deactivate the connector and reactivate production. Production data is as you left
   it. Chats and changes made during the trial stay in `tblsahdevcli_*` only.

The production module's `ajax.php` still answers direct requests while its addon is deactivated,
so an old embed snippet keeps serving production. Update the snippet in step 4.

## Upgrade from 5.x

1. Back up the WHMCS database and the `modules/addons/sahdevcloud` folder.
2. Upload the release zip over the existing module. Do **not** deactivate the addon, because that
   runs the v5 deactivate path. Loading any Sahdev admin page runs the additive schema update.
   It adds `processing_mode`, the `cloud_*` settings columns and `cloud_migration_state`. Nothing
   is dropped or rewritten.
3. Open **Addons → Sahdev → Sahdev Cloud**. Enter the Cloud URL, license key and secret (from your
   Sahdev order or portal), then click **Save & activate**.
4. The first activation runs the **v5 → v6 import** (`CloudMigrator`):
   - **Imported:** prompt overrides, client-chat prompts, intents, knowledgebase runbooks, AI
     providers and task routing. Provider keys go over TLS and are stored encrypted on Cloud.
   - **Not imported:** prompt presets (loading one already writes synced prompts), the unused
     personas table, and the diagnostic prompts, which stay in WHMCS and travel with each planner
     call.
   - **Afterwards:** AI switches to Cloud.
   - **Repeating it:** the page shows the import report. **Run the import again** is safe to
     repeat, because every push is an upsert.
5. The import itself never changes local rows. Later, in Cloud mode, opening the Prompt Manager,
   Intents, Knowledgebase or Client Live Chat pages copies Cloud's version into the local tables
   (Cloud wins). Providers, settings and all ticket and chat data are never overwritten.

If the import fails (for example Cloud is unreachable), activation still succeeds, but AI stays
off and the page shows what failed. Run the import again.

## Push notifications and the staff app

There are three ways to send pushes, tried in this order:
1. **A custom gateway URL** (`firebase_gateway_url`), as in v5.
2. **Your own Firebase service account**, as in v5. You also need your own app build, with your
   `google-services.json`.
3. **The Sahdev Cloud relay**, the default in 6.0. Use it with the Sahdev-signed app, which the
   Mobile App page downloads from Cloud.

To move from your own Firebase project to the relay, empty the service-account field on the
Settings page, save, and install the Sahdev-signed app on the staff phones.

## Selling Sahdev (vendor)

The vendor's WHMCS uses the `sahdevlicense` provisioning module (in the sahdev-cloud repo,
`integrations/whmcs-sahdevlicense/`) to create, suspend, unsuspend, terminate and re-package
licenses. It also grants credit packs on `InvoicePaid`.

## Building the release

```
php scripts/package_release.php
```

It writes `build/release/sahdev-<version>/`, `sahdev-<version>.zip` and `release.json` (with the
sha256).
- **Contents:** only the module files. Repo tooling, `saas2/`, `scratch/`, `docs/`, `mobile/` and
  `design/` are left out.
- **Engine stubs:** the four local AI provider classes become same-name stubs that ask for Sahdev
  Cloud.
- **Edition marker:** the build is marked with `lib/Cloud/cloud-edition.json`.
- **Guards:** the build fails on a lint error, a `require` of a file that is not in the package, a
  key or keystore file, or private-key material. `scratch/test_release_package.php` (in CI)
  rebuilds it and checks all of this.

Known limit: the v5 prompt defaults inside `AIController`, `AutopilotProcessor` and
`CronProcessor` still ship. They are inline in large files, and stripping them needs a refactor.

## Before production enablement

Run the 5.0 checklist on two staging WHMCS installs, plus these 6.0 checks:
- **Upgrade and import:** upgrade 5.0.3 → 6.0 twice; run the import twice and confirm the Cloud
  library is unchanged.
- **License and domain failures:**
  - A wrong domain is refused.
  - With a revoked or suspended license, AI actions fail with a clear message while human chat,
    tickets and replies keep working.
  - Credits run out mid-session.
- **Cloud outage:**
  - The 72-hour token grace period holds.
  - Live chat stays responsive during the outage. Push gives up after the first failure in a
    request.
- **Providers and relay:** the LM Studio relay works; BYOK and platform fallback both work.
- **Copilot:** propose → approve → rollback.
- **Embed and mobile:**
  - The external embed works with CORS.
  - QR pairing works, and a real push arrives through the Cloud relay on the Sahdev-signed app.
- **Diagnostics:** the ToolsAPI SSRF guard holds, parallel diagnostics release their lock, and
  cron completes.
- **Theme:** Lagom renders correctly.
- **Vendor billing:** on the vendor staging WHMCS, run create, suspend, unsuspend, change package
  and terminate, and pay a credit-pack invoice, including paying for a pack before any license
  exists.

## Rollback

Re-upload the 5.0.3 module files. Every 6.0 schema change is additive. The 5.0.3 files ignore the
Cloud columns and run the v5 engine on the local providers and library:
- **Library:** the prompts, intents and runbooks as last mirrored from Cloud by the library pages.
  Portal edits made after that last page view are not in WHMCS.
- **Providers and their keys:** untouched.

Deactivate the install in the Sahdev portal if it should stop using the license.
