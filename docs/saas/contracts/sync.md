# Connector CloudSync API (v1)

These endpoints keep the WHMCS Prompt Manager, Intents, Knowledgebase and Providers pages in step
with Cloud. They are signed like every `/api/v1` call (see README.md), and every request and
response is JSON. Success is `{"status":"success"}`; errors use `error.response.json`.

## Ownership

| Data | Source of truth | Direction |
|---|---|---|
| Prompt overrides, intents, runbooks | Cloud (the portal and the WHMCS pages both edit it) | The connector pulls on page view and pushes each changed item on save. The last write wins per item. |
| BYOK providers and task routes | WHMCS | WHMCS to Cloud only. API keys are sent over TLS and never returned. Synced providers carry `external_id` = the WHMCS `tblsahdevcli_providers.id`. |

The connector never pulls before its first full push (`cloud_synced_at`), so switching an
install to Cloud never replaces its local library with an empty one.

Runbook pages also carry a channel (tickets, live chats or both), set in the portal only. The platform
runbook is a placeholder: `GET library` returns it until the tenant has an active page of its own.
Updates (short-term notes with a channel, dates and a condition) live only in Cloud and are never
synced: Cloud reads them when it builds each prompt, so they start and expire on time everywhere.

Website sources are Cloud's too (fetched every 6 hours). Cloud drops the website and, unless
`client_chat_ds_promotions` is on, the coupon block older connectors send with `chat/reply`.

## Endpoints

| Method and path | Body | Notes |
|---|---|---|
| `GET library` | — | Returns `{prompt_keys:[…], prompts:[{key,content}], intents:[{key,label,directive,is_active,sort_order}], runbooks:[{name,content,is_active}]}`. `prompts` holds overrides only. `intents` is the built-in set merged with the tenant's rows, sorted by `sort_order`. `prompt_keys` lists the keys Cloud manages; the connector leaves any other local prompt alone. For the connector's 1:1 import check (`CloudMigrator::verify`) it also returns `prompt_default_hashes{key: sha1(default)}`, `providers:[{external_id,name,driver,model,base_url,active,has_key}]` (never a key) and `routes{task:{primary,fallback}}` as `provider:<external_id>` refs. |
| `PUT prompts/{key}` | `{content}` | Empty content, or content equal to the built-in default, removes the override. An unknown key returns 404. |
| `PUT intents/{KEY}` | `{label, directive, is_active, sort_order}` | Upsert. The key is upper-cased; `^[A-Z][A-Z0-9_]{1,59}$`. |
| `DELETE intents/{KEY}` | — | A built-in intent is switched off (an inactive tenant row); a custom one is removed. |
| `PUT runbooks/{name}.txt` | `{content, is_active?, channel?}` | Without `channel` the page keeps the one it has. Names match `[A-Za-z0-9_-]{1,100}\.txt`, the same as the WHMCS knowledgebase files. |
| `DELETE runbooks/{name}.txt` | — | |
| `POST sources/import` | `{sources:[{name, url?, content?}]}` (≤50) | Website sources saved in WHMCS before Cloud owned them. They arrive switched off; an existing name and url is left alone. |
| `PUT providers/{external_id}` | `{name, driver, base_url?, api_key?, model?, active}` | `driver` is one of google, openrouter, lmstudio or replicate. `lmstudio` is always `relay`. Other drivers with a `base_url` need https. If `api_key` is omitted, the stored key is kept. |
| `DELETE providers/{external_id}` | — | Task routes pointing at it are cleared. |
| `GET settings` | — | Phase 8: `{settings:{key:value}, stored:[keys]}`, every setting in `settings-registry.json` (stored value, else its default), typed. It includes secrets, because only the tenant's own connector can call it. The connector writes them into `tblsahdevcli_settings` (Cloud wins), skipping its connection, path and cron-state columns, and only after its first import. |
| `PUT settings` | `{settings:{key:scalar\|null}}` | Upserts registered keys, cast to their type. Unknown keys are returned in `ignored`. Returns `{updated, ignored}`. The connector sends its full snapshot on import and only the changed keys after a WHMCS save. |
| `POST logs` | `{source, rows:[{local_id, occurred_at?, level?, event?, message?, ticket_id?, admin_id?, context?{…}}]}` (≤500 rows) | Phase 8.2: one WHMCS log table's rows. `source` is one of module, ai, audit, quality, autopilot, tool_run, copilot, copilot_event. Metadata only: the connector maps an allowlist per table and never sends ticket or chat text, prompts, AI responses, payloads, tool bodies or Copilot parameters/states. Idempotent per install, source and local id. Returns `{received, accepted}`. 409 `not_activated` if this install is not activated. |
| `PUT routes` | `{default:{primary,fallback}, tasks:{task: ref\|null}}` | Replaces all tenant routes. `ref` is `provider:<external_id>` and must already be synced (else 422). Tasks without a route use `default`. Returns `{routes: n}`. |
