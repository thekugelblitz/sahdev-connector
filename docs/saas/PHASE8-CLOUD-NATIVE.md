# Phase 8: Cloud-native Sahdev (owner decision, 2026-12-01)

**Decision:** Cloud is the centre. It owns every setting, the logic and the logs.

**The WHMCS plugin becomes a bridge:**
- WHMCS admin UI and UX;
- reading and writing the WHMCS database (tickets, clients, services);
- the live-chat embed and widget;
- the Copilot and diagnostics tool runner. These tools must run next to WHMCS and its servers.

Phases 2–5 already moved the AI work (prompts, providers, routing, model calls, parsing, metering,
interpretation). This phase moves the rest.

## 8.1 Settings live on Cloud

- **Cloud:**
  - A `tenant_settings` store, typed by a registry generated from the WHMCS `tblsahdevcli_settings`
    columns (about 250). Each setting has a type, default and group, and the groups match the
    WHMCS Settings page: General, Ticket AI, Tones, Autopilot, Live chat, Diagnostics,
    Notifications, Appearance and so on.
  - Secrets (the Firebase JSON, keys) are stored encrypted and are write-only in the UI.
  - **Portal:** a Settings area per workspace, edited in Cloud.
  - **Console:** the same view per tenant, for support.
- **Connector:**
  - `PUT settings` pushes a full snapshot. This is part of the import, so the move is 1:1 including
    settings and tones.
  - Cloud is the source of truth. The connector pulls settings on every Sahdev admin page view and
    on each cron run, and writes them into `tblsahdevcli_settings`. So every existing PHP code path
    keeps reading local columns unchanged.
  - Saving the WHMCS Settings page pushes the changed keys to Cloud, the same pattern as
    prompts and intents today.
- **Stays install-local:** the `cloud_*` connection columns, the instance id and machine paths.

## 8.2 Logs live on Cloud

- **What the connector ships**, in batches (on write, plus cron catch-up):
  - module logs;
  - the AI audit trail;
  - quality scores;
  - diagnostics and ToolsAPI runs;
  - the Copilot operation journal;
  - live-chat session metadata.
- **Cloud:** a per-tenant log viewer with filters, export and retention. The console sees every
  tenant.
- **Privacy:** ticket and chat text is not shipped unless the tenant turns on "mirror audit" (see
  `docs/V5-RELEASE.md`). The default stays metadata only.
- **Optional:** a one-time history upload during the import, for a chosen period.

## 8.3 Remaining local logic → Cloud

These move behind Cloud endpoints. WHMCS keeps only data access and execution:
- Diagnostic intent and recipe rules.
- Autopilot eligibility rules.
- Cron insights selection and cooldowns.
- Incident thresholds.
- Live-chat quotas, scope rules and intent classification.

Each one gets a parity test against its v5 behaviour, as in Phases 3–4.

## 8.4 WHMCS admin pages

- **Settings, Tones, Autopilot, Live chat and Diagnostics pages:** read from and save to Cloud
  through the same `cloudSynced()` wrapper the Prompt Manager uses.
- **Analytics and logs pages:** read from Cloud, adding a "Cloud" view next to the local one during
  the transition.

## 8.5 Delivery

1. **Cloud:** the settings registry, store, API and portal/console UI, with tests.
2. **Connector v6:** settings sync, log shipping and the moved logic, with fixtures.
3. **v5.1.1:** the import also sends the settings snapshot and, optionally, log history. The
   "Check 1:1" view then covers settings too.
4. **Staging:** the v6 checklist, plus settings round-trips and log completeness.

## Done in this step

- **Provider promotion:**
  - Console → BYOK providers → **Promote to platform provider**: copies the provider and its key
    into AI providers, with a model and credit prices.
  - The tenant's routes and the WHMCS provider picker then run on the platform model,
    credit-metered.
  - LM Studio providers stay per tenant.
  - "Stop using the platform model" reverts it.
- **Per-tenant library:** each tenant's imported prompts, intents and runbooks are visible in the
  console, read-only there.

## 8.1 done (settings)

- **Registry:** `scripts/settings_registry.php` generates `docs/saas/contracts/settings-registry.json`
  (copied to `sahdev-cloud/contracts/v1/`). It covers 194 settings with type, default, group and a
  secret flag, read from `sahdevcloud_activate()` and `SchemaManager`. Re-run it after adding a settings
  column.
- **Cloud:**
  - `tenant_settings` (JSON values; secrets Crypt-encrypted) and the `TenantSettings` service.
  - `GET` and `PUT settings` for the connector.
  - **Portal:** Settings → Sahdev settings, grouped and searchable. Only changed values are saved;
    secrets are write-only; viewers are read-only.
  - **Console:** Tenants → row menu → Sahdev settings, for any tenant.
- **Connector v6:**
  - CloudSync has a `settings` kind: the full snapshot on import, and changed keys after any save.
    `sahdevcloud_output()` wraps every Sahdev admin page, and `ajax.php` wraps the admin actions.
  - Every page view pulls (Cloud wins), but only after the first import.
  - Connection, path and cron-state columns stay local. `*_encrypted` columns travel as plain values
    and are encrypted again locally.
  - The 1:1 check compares settings too.
- **v5.1.1:** the import copies settings and the check compares them. Settings are never pulled
  back into 5.1, because WHMCS stays the source until v6.
- **Tests:**
  - Cloud: `TenantSettingsTest`.
  - Connector: section 15 of `scratch/test_cloud_connector.php`, and the e2e import check, which
    now covers settings.

**Next: 8.2, logs on Cloud.**

## 8.2 done (logs)

- **Cloud:**
  - `tenant_logs`: one row per WHMCS log row, unique per install, source and local id.
  - `POST logs` accepts batches of up to 500 rows.
  - **WHMCS logs** list in the portal (own workspace) and the console (all tenants). It is
    searchable by source, level, event and text, with CSV export.
  - Retention `SAHDEV_TENANT_LOG_DAYS` (180), applied by the daily `sahdev:prune-logs`.
  - The tenant export includes the logs and the settings (secrets as "(stored)"). "Erase cloud
    data" removes the logs but never the settings: Cloud owns them, and erasing would push defaults
    over the live WHMCS.
- **Connector (`lib/Cloud/CloudLogShipper.php`):**
  - Eight sources. Each row ships its summary fields plus the whole row in `details` (see
    "8.2b" below). Debug module rows ship too.
  - Bookmarks in `cloud_log_cursors`, saved after every batch.
  - Up to 2,000 rows per source per run, within 20 s.
  - In Cloud mode, every cron run (the cron script and the WHMCS cron hook) pulls the settings and
    sends new rows. "Send logs now" is on the Cloud page.
- **v5.1.2:** a "4. Copy logs" panel copies the history from production.
- **Tests:**
  - Cloud: `TenantLogsTest`.
  - Connector: section 16 of `scratch/test_cloud_connector.php` (no secret leaves, resume,
    failure), and e2e section 4h against a real Cloud.

## 8.2b Full log detail, Cloud's own log, per-tenant views (owner decision, 2026-12-01)

Logs were too thin to support anyone. They now carry everything the v5 plugin kept locally.

- **Privacy change:** this replaces the "metadata only / mirror audit" rule above. Ticket text,
  prompts, AI responses, tool bodies and Copilot parameters/state now reach Cloud. Keys and
  passwords are masked twice: by the connector before sending (`CloudLogShipper::redact`) and by
  Cloud on arrival (`App\Logging\Redactor`). The portal's Data & privacy page and the landing page
  say so.
- **Connector:** `details` = the whole local row, JSON columns decoded, values over 200 KB cut.
  POSTs are split at about 2 MB. The bookmark moves only past rows Cloud accepted.
- **Cloud, `tenant_logs.details`:** JSON, up to 1 MB per row. Click a row in **WHMCS logs** to see
  the full entry (`GET /{area}/whmcs-logs/{id}`).
- **Cloud's own log, `system_logs`:**
  - The `database` log channel (`App\Logging\DatabaseHandler`) is in the default stack. It records
    every application error with its stack trace, tagged with the current tenant and request id.
  - `Engine::attempt` logs every AI attempt: task, provider, model, target, fallback, relay,
    tokens, credits, latency and error.
  - **Cloud logs** list: in the portal (own rows) and the console (all, platform rows as
    "Platform").
  - Retention `SAHDEV_SYSTEM_LOG_DAYS` (90). Included in the tenant export and erase.
- **Per tenant in the console:**
  - Every tenant-owned list has a tenant picker (`?tenant=id`). The CSV export follows it.
  - Tenant row menu: WHMCS logs, Cloud logs, Request logs.
  - A request log entry shows the Cloud log lines of that request.
- **Tests:** Cloud `DetailedLogsTest`. Connector section 16 (full detail, secrets masked).

**Next: 8.3, remaining local logic → Cloud.**
