# Advance Business Intelligence Suite (connector -> Cloud)

The suite is a one-way copy of a tenant's WHMCS in a warehouse on the tenant's own MySQL server (its own
database, or its own tables in the WHMCS database), with dashboards, questions in plain words, what-ifs
and content drafts on top. The copy, every dashboard figure and every query result are computed and
stored only on the tenant's server. Cloud stores none of them. A copy of this file lives in the connector
repo at `docs/saas/contracts/abis.md`.

It is its own add-on, `abis`, and has nothing to do with Business reports (`business_reports`,
[business.md](business.md)). Connector 6.10.89 and later; the WHMCS page is Workspace > Intelligence Suite
(`ajax.php`, action `abis`). There is no portal page and no console action in this version.

Transport and signing are those of every connector call (see [README.md](README.md)). Changes are
additive: each side ignores keys it does not know.

## Who may call

- Every call but `GET abis/usage` needs the add-on `abis`; without it Cloud answers
  `403 feature_not_in_plan` before any AI work.
- Cloud tells WHMCS that the workspace has the add-on with the boolean setting `abis` in
  `GET /api/v1/settings` (see [sync.md](sync.md)). A connector that sends the key back is ignored.
- All AI work runs and is charged under the task `abis` (a workspace can pick its model under AI models;
  the recommended one is Claude Haiku 5.5).

## What leaves the tenant's server

| Call | Leaves WHMCS | Never leaves |
|---|---|---|
| `batch/summaries`, purpose `abis_card` | One support ticket: subject, the client's and staff's messages, staff notes. Each message cut to 2,000 characters, the ticket to 12,000. No client name, email address or id. | Anything else of the client. |
| `abis/insight`, kind `plan` | The owner's question, today's date, the warehouse's table and column names, fixed notes on what columns mean. | Every record. The query the model writes runs in WHMCS and its rows are shown there; they are not sent anywhere. |
| `abis/insight`, kinds `answer`, `draft` | Up to 20 ticket notes the model itself wrote earlier (topic, problem, cause, fix), each with its ticket id and day. | Ticket text, client records, figures. |
| `abis/usage` | Nothing but an optional time. | — |

Cloud keeps a ticket's text only until its note is written or could not be written; the scheduler then
removes `subject` and `messages` from the stored item (`App\Engine\BatchSummaries::run`).

## `POST /api/v1/abis/insight`

Request: `kind` and the fields of that kind.

| kind | Request | Answer (`status: "success"` + meta, `model` = the model's display name) |
|---|---|---|
| `plan` | `question` (≤300), `schema` (≤12,000: one `table(col, col)` per line, then notes), `today?` (`Y-m-d`), `sql?` (boolean, default true) | `{type: "sql", title, sql}` or `{type: "cards", search}` or `{type: "none"}` |
| `answer` | `question` (≤300), `facts[]` (1 to 20, each ≤2,200) | `{lines: [..]}`: 1 to 5 sentences, one per item |
| `draft` | `as`: `article`, `reply` or `blog`; `topic` (≤120); `facts[]` (1 to 20) | `{title, body}`: plain text, `body` ≤6,000 |

Rules both sides rely on:

- `type: "sql"` is a proposal, never trusted. The connector's guard (`lib/AbisGuard.php`) lets through
  one `SELECT` on warehouse tables only, rewrites table names, caps rows at 200 and time at 8 seconds, and
  runs it in a read-only transaction. Cloud never answers `sql` when the request said `sql: false`.
- The connector drops a sentence of an `answer` that holds a number not found in the facts.
- A model answer that cannot be read as the kind's shape is `502` and the fallback model gets its turn.
- Errors: `422` (does not fit the table above), `403 feature_not_in_plan`, and those of every AI call
  (no credit, no route, `502` when no model gave a usable answer), in the shape of `error.response.json`.

## `GET /api/v1/abis/usage`

`?since=` an optional UTC time (`Y-m-d H:i:s`). Needs no add-on: the free size check in WHMCS quotes with it.

```json
{"status": "success", "currency": "USD", "rate_usd_per_1000": 3.2, "spent_usd": 1.2345,
 "model": "Claude Haiku 5.5", "basis": "batch"}
```

- `rate_usd_per_1000`: an estimate of what the AI reading of 1,000 tickets is charged on the model the
  task `abis` resolves to for this workspace, from average ticket sizes (`AbisAi::CARD_TOKENS`) and the
  platform's price rule. `basis` is `batch` (a platform Claude model: half the token price), `standard`
  (another platform model) or `byok` (the workspace's own provider: the BYOK fee per call).
- `spent_usd`: what the task `abis` was charged since `since` (all of it without `since`). The real charge
  is by what each ticket takes; the connector stops queuing when `spent_usd` plus the tickets still at
  Cloud, at the rate, reaches the amount the owner approved in WHMCS.

## Ticket notes: `batch/summaries` with purpose `abis_card`

The endpoints of [README.md](README.md) ("batch/summaries"), with:

- `POST`: items `{ref: "abis:<ticket id>", purpose: "abis_card", context: {subject, messages: [{admin, date, message}]}}`.
  A staff note is a message with `admin: true` whose text starts with `[Staff note] `. Needs the add-on.
- `GET /api/v1/batch/summaries?purpose=abis_card`: the finished notes, each returned once. Without
  `purpose` the answer holds chat memories only, as before purposes existed, so an older connector never
  takes a note for a chat memory.
- `summary` of a `done` item is a JSON object as text:
  `{"topic": "email not sending", "problem": "...", "cause": "...", "fix": "...", "mood": "calm|worried|upset|angry|happy|", "solved": true}`.
  An answer of the model that has no `problem` is `failed` (and still billed: the vendor did the work).
- On a platform Claude model the notes are written in an Anthropic Message Batch, billed at half the
  tokens, with a credit reservation per item made before the vendor is asked; on another model, the
  normal way. An item whose workspace lost the add-on while it waited is `failed` and costs nothing.
