# Sahdev Cloud API v1 contracts

These JSON Schemas (draft 2020-12) are shared by Sahdev Cloud and the WHMCS connector. A copy
lives in the connector repo at `docs/saas/contracts/`. `tests/Feature/ContractsTest.php` validates
real responses against them.

| Endpoint | Request | 200 response | Errors |
|---|---|---|---|
| `POST /api/v1/license/activate` | `license.request.json` | `license-token.response.json` | `error.response.json` |
| `POST /api/v1/license/heartbeat` | `license.request.json` | `license-token.response.json` | `error.response.json` (409 `not_activated` if the instance was never activated or was deactivated) |
| `POST /api/v1/license/deactivate` | `{}` | `ok.response.json` | `error.response.json` |
| `POST /api/v1/ticket/analyze` | `ticket-analyze.request.json` | `ai-result.response.json` (`data`, `hash_signature`) | 402, 409 `no_route`, 422, 502 `provider_error` |
| `POST /api/v1/ticket/payload` | `ticket-analyze.request.json` | v5 `get_payload` shape: prompt preview and `hash_signature`; no model call, no credits | 409, 422 |
| `POST /api/v1/ticket/summarize` | `{context, settings?}` | `ai-result.response.json` (`summary`, `message_count`) | 422 if there are no messages |
| `POST /api/v1/ticket/historical-context` | `{current_ticket{id,title}, past_tickets[{id,date,status,title,message}], settings?}` | `ai-result.response.json` (`historical_context`, `tickets_analyzed`) | 422 if there are no past tickets |
| `POST /api/v1/reply/rewrite` | `{draft, tone?, instruction?, context{subject,client_name}?}` | `ai-result.response.json` (`reply`) | 422 if the draft is empty |
| `POST /api/v1/reply/score` | `{reply, context{subject,messages}?}` | `ai-result.response.json` (`data`: SCORE, CLARITY, TONE_SCORE, COMPLETENESS, REPLY_NOTES, notes) | 422 |
| `POST /api/v1/canned/generate` | `{draft}` | `ai-result.response.json` (`template`) | 422 |
| `POST /api/v1/insights/analyze` | `{context, settings{max_tokens}}` (CronProcessor light context; tools evidence inside `services_summary`) | `ai-result.response.json` with `insights` (SENTIMENT_SCORE, SENTIMENT_LABEL, URGENCY, CLIENT_TONE, TICKET_SUMMARY, TAGS, plus the provider default keys as in v5) | 402, 409, 502 |
| `POST /api/v1/autopilot/draft` | `{context (with tools_output), tone, settings{max_tokens}}` | `ai-result.response.json` with `reply` (may be empty: the connector skips the ticket) | 402, 409, 502 |
| `POST /api/v1/incidents/evaluate` | `{tickets:[{id,title,server_id,tags[]}], threshold, server_names{id:name}}` | `{status, clusters:[{cluster_key, ticket_ids, draft{title,severity,server_id,server_name,root_cause_summary,action_plan,broadcast_template}}]}`. No AI, no credits. | 422 |
| `POST /api/v1/metrics/anomalies` | `{gateways:[{gateway,total,successes}]\|null, aging{61_to_90_days,90_plus_days}, frt_hours, suspensions_72h\|null}` | `{status, anomalies:[{category,severity,title,description,suggested_action_key,suggested_action_payload}]}`. No AI, no credits. | 422 |
| `POST /api/v1/timeline/interpret` | `{enabled, decorate, timezone, context{…}, events:[{…, __interpret?:{type:"message",text,staff,opening}\|{type:"tool",summary,status}}]}` (≤300 events; `text` is v5 `plainText()` with secrets redacted, ≤24000 chars; `summary` ≤200000) | `{status, events, state\|null}`: each marked event becomes `array_merge(event, message()\|tool())`, as in v5 `CaseTimeline::read()`. With `decorate`, events also get a `badge`, tool titles are made readable, and `state` is the current-state list. Runs in `timezone`. No AI, no credits. | 422 |
| `POST /api/v1/agent/copilot/step` | `{admin{id,name\|null}, page_context{ticket_id?,client_id?,service_id?}, messages:[{role:user\|assistant\|tool, content, tool_calls?, tool_call_id?, name?}] (no system message), tools:[OpenAI function schemas], round 0–5, settings{model_name,temperature,max_tokens}, route_override?}` | `{status, content, tool_calls}` + meta. One model round: Cloud adds the v5 Copilot system prompt and sends the tools while `round < 5`. The connector runs every tool locally and sends the grown transcript for the next round; Cloud holds no run state. Task route `copilot`. | 402, 409, 502 |
| `POST /api/v1/chat/reply` | `{messages (no system), intent{is_conversational,is_presales,is_domain,is_technical,is_billing}, client_context, kb_context, public_context, catalog_context, custom_org_prompt, system_url, diagnostic_block, sender_name, message_text, debug?, settings{model_name}, route_override, fallback_override?}` | `{status, reply, debug?{settings,messages}}` + meta (`fallback_used`). Cloud assembles the v5 live-chat prompt from the tenant `chat_*` prompts. **Strict route:** only the override, its fallback override or the `client_chat` task route; never the default route or platform default. Temperature 0.5, 1024 tokens, 15 s. | 402, 409 `no_route`, 502 |
| `POST /api/v1/chat/suggest` | `{style: console\|mobile_chat\|mobile_ticket, transcript, client_context?, ticket{id,subject,client_name}?, tone?, intent?, intensity?, custom_instruction?, technical_context?, rewrite_draft?, route_override?}` | `{status, text}` + meta: a staff reply draft with the v5 prompt for that style (`mobile_ticket` text is the v5 ROOT_CAUSE/CLIENT_REPLY JSON). | 402, 409, 502 |
| `POST /api/v1/diagnostics/plan` | `{request, target{target,host,kind}, context, available_tools:[schemas], max_checks, planner_prompt, route_override, fallback_override?, settings{timeout}}` | `{status, checks:[{tool,args}]}` + meta. The v5 planner call; the plan is validated (target pinned) and an invalid plan fails over. Strict route `planner`. | 402, 409, 502 |
| `POST /api/v1/tools/execute` | `{method: GET\|POST, path (with query, must match an operation in the ToolsAPI OpenAPI spec), body? (POST), timeout_ms ≤ 15000 effective, retries 0–3}` | `{status, result{status,http_status,body,error,curl_errno,attempts,elapsed_ms}, credits}`: one ToolsAPI call with the vendor key and the v5 retry rules (GET only). Flat fee `SAHDEV_TOOLSAPI_CREDITS`, refunded when the call does not return 2xx. | 422 `tool_not_allowed`, 503 `tools_unavailable` (no vendor key), 402 |
| `POST /api/v1/push/send` | `{device_token, title, body?, data?{string:string}, channel_id? ([a-z0-9_]), priority? high\|normal}`, or `{validate_only: true}` | `{status, sent, unregistered, http_status, error}`: the v5 FCM HTTP v1 message, signed with the vendor Firebase service account (`SAHDEV_FCM_CREDENTIALS`). `unregistered` means the connector should deactivate the token. With `validate_only`: `{status, verified}`. No credits. | 422, 503 `push_unavailable` |
| `GET /api/v1/providers/models` | — | `{status, models{id:{id,name,context,cost_in,cost_out,description}}, count, source: live\|presets}`: the OpenRouter catalogue (USD per 1M tokens), cached 6 h; the curated presets when OpenRouter is down. No credits. | — |
| `GET /app/android` (public, not signed) | — | the vendor-signed APK (`SAHDEV_ANDROID_APK`), as `sahdev-livechat.apk` | 404 before one is published |
| any AI endpoint routed to a relay provider | — | **202** `relay-request.response.json` | — |
| `POST /api/v1/relay/{id}/complete` | `relay-complete.request.json` | the original endpoint's 200 shape | 404 `relay_not_found` |
| `GET library`, `PUT prompts/{key}`, `PUT`/`DELETE intents/{KEY}`, `PUT`/`DELETE runbooks/{name}`, `PUT`/`DELETE providers/{id}`, `PUT routes` | see [sync.md](sync.md) | `{status:"success"}` | 404, 422 |
| `GET /api/v1/intents` | — | `{status, intents:[{key,label,active,sort_order}]}` (the connector's intent picker) | — |

The vendor billing side (the `sahdevlicense` WHMCS module) uses a separate, bearer-key
[Admin API](admin-api.md) under `/api/admin/v1`. Connectors never call it.

### How the ticket AI endpoints divide the work

- **The connector:**
  - gathers and scrubs the context (`TicketDataExtractor`)
  - builds `tools_context`
  - sends the stored summary (as the single summary message) and the stored `historical_context`
  - caches results under `hash_signature`; a cache hit is free because Cloud is never called
- **Cloud:**
  - resolves the prompts, intent directives and runbooks (tenant overrides first, then the v5
    defaults)
  - picks the route (override, then the task route, then the tenant's `default` route, then the
    platform default model) and the fallback
  - calls the provider
  - charges credits from the provider's real input and output token counts

**Message `date` must be present** (it can be null) on every message: the ported providers read it
unconditionally.

## Request signing (every `/api/v1` call)

The connector only makes outbound HTTPS calls. Each one carries these headers:

| Header | Value |
|---|---|
| `X-Sahdev-Key` | license `key_id` (`sk_…`) |
| `X-Sahdev-Domain` | the WHMCS domain. It is normalised server-side (lowercase host, no scheme/port/path, no leading `www.`) and must be one of the license's allowed domains. |
| `X-Sahdev-Instance` | a stable per-install id, `[A-Za-z0-9._-]{1,64}`, generated once by the connector and stored in its settings |
| `X-Sahdev-Timestamp` | Unix seconds |
| `X-Sahdev-Nonce` | random `[A-Za-z0-9_-]{16,64}`, never reused |
| `X-Sahdev-Signature` | lowercase hex `HMAC-SHA256(secret, canonical)` |

```
canonical = METHOD + "|" + PATH + "|" + TIMESTAMP + "|" + NONCE + "|" + hex(sha256(raw body))
example   = POST|/api/v1/license/activate|1764400000|c0ffee…|3f1a…
```

`PATH` is the URL path with a leading `/` and no query string. An empty body hashes as
`sha256("")`.

Cloud checks the request in this order:
1. Required headers are present and well formed (else 401 `bad_auth_headers`).
2. The key is known (401 `unknown_key`).
3. `|now - ts| <= 300 s` (401 `clock_skew`).
4. The signature matches (401 `bad_signature`).
5. The nonce has not been used for this key (401 `replayed_nonce`). Nonces are kept for 15 minutes,
   which is longer than the skew window.
6. The license is active and not expired, and the tenant is active (403 `license_inactive`).
7. The domain is allowed (403 `domain_not_allowed`).
8. The tenant is within its plan's `requests_per_minute`, shared by all of its installs (429
   `rate_limited`, with a `Retry-After` header in seconds).

PHP reference: `App\Http\Middleware\VerifySahdevSignature::canonical()`, and
`tests/Support/ConnectorStub.php` for the client side.

## License token

`token = base64url(payload_json) + "." + base64url(Ed25519_signature(base64url(payload_json)))`,
with base64url unpadded. The payload schema is `license-token.payload.json`. `exp` is `iat + 72 h`.

The connector's `LicenseGuard` must:
1. Verify the signature with the **embedded public key** before reading the payload:
   `sodium_crypto_sign_verify_detached(sig, part1, pubkey)`. On PHP 7.4 without ext-sodium, use
   `paragonie/sodium_compat`.
2. Check that `exp > now` and that `domain`, `instance_id` and `key_id` match its own settings.
3. Treat the token as the source of plan, features and credit balance (cached), and refresh it with a
   heartbeat well before `exp`. If Cloud is unreachable, the token is the 72-hour grace period.

Reference verifier: `App\Services\LicenseToken::verify()`.

### Public key

Generate the production keypair once with `php artisan sahdev:license-keys`:
- `SAHDEV_LICENSE_SIGNING_KEY` goes in the Cloud `.env` only.
- `SAHDEV_LICENSE_PUBLIC_KEY` (32-byte Ed25519 key, base64) is the constant the connector embeds
  in `lib/Cloud/LicenseGuard.php`.

Rotating the key means shipping a connector release that embeds the new public key. During the
overlap, the connector should accept both keys. The key in `phpunit.xml` is for tests only.

## Telegram and Discord bots (connector 6.10.9)

The bots run on Sahdev Cloud; WHMCS keeps the chats, tickets and account links. Cloud's copy of this contract
(`contracts/v1/README.md`, "Telegram and Discord bots for WHMCS (connector 6.10.9+)") is the source of truth;
this is the connector's side. Bots are set up in the Cloud portal at `/portal/chat/bots`.

What a bot user types, and the action Cloud calls:

| In Telegram or Discord | Action |
| --- | --- |
| `/link CODE` (Telegram also `t.me/<bot>?start=CODE`) | `bot_link` |
| `/tickets` | `bot_tickets` |
| `/ticket SUBJECT`, the message on the next lines | `bot_ticket_open` |
| A reply to a ticket message | `bot_ticket_reply` |
| Anything else | `bot_message` |
| Staff bot: a reply to a ticket alert / a chat alert | `ticket_reply` / `send` |

### Cloud -> WHMCS: console actions (`console.php`, signed like every console call)

Every body also carries `actor {name, email}`; bot actions need a WHMCS admin to exist (else 409 `no_admin`).
Connector 6.10.10+ also reads an optional `actor.avatar`: the picture visitors see beside that Cloud user's chat
replies (`send`, `takeover`). Only an `https://` address of at most 500 characters is kept; anything else (or no
field) is ignored without an error, so older Cloud versions keep working and visitors see the user's initials.
`actor.name` is the name visitors see (it may be an alias); staff in WHMCS see it on the message as sent.
`channel` is `telegram` or `discord`; `external_user_id` is the user's id there (1-64 of `A-Za-z0-9_:-`), else 422 `bad_bot_user`.

| Action | Fields | Answer |
| --- | --- | --- |
| `bot_message` | `channel, external_user_id, name, text, request_id?` | `{status, session_uuid, linked, is_takeover, messages[{id, sender_type: assistant\|staff\|system, sender_name, text}]}`: the replies written after the user's message. Empty `messages` while staff hold the chat: their replies come through `bots/send`. 10 messages a minute per bot user (`code: rate_limited`, `retry_after`). |
| `bot_link` | `channel, external_user_id, name, code` | `{status, linked, client_name}` or `code: bad_code` (wrong, used or older than 15 minutes) / `rate_limited` (5 tries per 15 minutes per bot user). Codes come from the client area page `index.php?m=sahdevcloud&page=bots`. |
| `bot_tickets` | `channel, external_user_id` | `{status, tickets[{ticket_id, tid, subject, status, last_reply}]}`: up to 10 active tickets. |
| `bot_ticket_open` | `channel, external_user_id, subject, message, dept_id?` | `{status, ticket_id, tid}`. `dept_id` must be a department clients can see (`departments` now returns `hidden`); none = the first. |
| `bot_ticket_reply` | `channel, external_user_id, ticket_id, message` | `{status, ticket_id}`; 404 `ticket_not_found` unless the ticket is the linked client's. |
| `ticket_reply` | `ticket_id, message` | `{status, ticket_id}`: staff bot reply, as the WHMCS admin of `actor` (same rule as other console actions; Cloud sends it only for linked staff). |

The three `bot_ticket*` actions answer `{status: "error", code: "not_linked", link_url}` for a bot user who has not linked an account.

### WHMCS -> Cloud (signed `/api/v1`, 5 s timeout, sent after WHMCS has answered the page, failures ignored)

| Endpoint | Body | When |
| --- | --- | --- |
| `POST bots/send` | `{channel, external_user_id, text, sender_name, session_uuid}` | Staff wrote in a chat that came from a bot (any console: WHMCS, Cloud, staff app). |
| `POST bots/send` | `{channel, external_user_id, text, sender_name, ticket_id, tid, subject}` | Hook `TicketAdminReply`, once per bot account linked to the ticket's client. |
| `POST bots/notify` | `{event, ...}` | `ticket_open` / `ticket_reply` `{ticket_id, subject, client_name, client_id, dept_id, message}`; `chat_new_visitor` `{session_uuid, name, client_id, source}`; `chat_message` `{session_uuid, name, text, assigned_admin_id}` (staff hold or were summoned to the chat); `chat_summon` `{session_uuid, name, reason}`. |

`bots/send` and `bots/notify` answer HTTP 200 `{"status": "disabled"}` when the bots add-on is off; WHMCS then sends nothing for 10 minutes.
