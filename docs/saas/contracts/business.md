# Business reports (Cloud -> connector)

Business reports (recurring revenue, money in, "Money to act on") are computed and stored only in the
tenant's WHMCS (`tblsahdevcli_bi_*`). The portal page `/portal/business` reads them live and stores
nothing in Cloud. A copy of this file lives in the connector repo at `docs/saas/contracts/business.md`.

Transport, signing and the `actor` are the live chat console's (see [README.md](README.md),
"Live chat console"): one signed `POST {system_url}/modules/addons/sahdevcloud/console.php` per call,
handled by the connector's `lib/Cloud/ConsoleGateway` (actions `bi_read` and `bi_write`, connector
6.10.24 and later). An older connector answers `400 bad_action`; the portal then asks for an update.

The same operations serve the WHMCS page (`ajax.php`, action `business`) and, later, the staff app.
Every answer carries `"v": 1`. Changes are additive: a client ignores keys, section kinds, chart types
and cell keys it does not know.

## Who may call

- Portal: `tenant_owner` and `tenant_admin` read; the same roles write, never while impersonating.
- WHMCS: the admin's role needs "View Business reports" (`metrics_view`).
- The paid part needs the add-on `business_reports`. Cloud tells WHMCS with the boolean setting
  `business_reports` in `GET /api/v1/settings` (see [sync.md](sync.md)); the connector answers locked
  reports with `locked` (below). The Overview and "Support and Sahdev" reports are free.

## Shared pieces

**Money and other cells.** The connector formats every amount with the WHMCS currency's prefix and
suffix. A cell, tile value or amount is either a plain string or number, or an object:

```json
{"d": "₹850.00", "v": 850, "href": "clientsservices.php?userid=3&id=77", "tone": "bad"}
```

- `d` display text (always present in an object), `v` the number behind it (for sorting and CSV),
- `href` a link **relative to the WHMCS admin folder** (join it to `admin_url` from `catalog`),
- `tone`: `good` | `bad` | `warn` | `muted`. Tone is status only; it is never the brand colour.
- `links` (optional): several links in one cell, `[{"d": "#101", "href": "supporttickets.php?action=view&id=101"}]`.
  Each `href` is built like the cell's own (relative to the WHMCS admin folder). The client shows them inline, one
  after another; `d` may then be `""`. The "Support and Sahdev" table `top_problems`, column `examples`, uses it.

**View.** Every `report` and `findings` request may carry:

- `view`: `actual` (each amount at the exchange rate of its own day; the default), `fixed` (every
  period at today's rate, so only real change shows) or `native` (one currency's clients, in that
  currency, no conversion),
- `currency`: a WHMCS currency id. For `actual` and `fixed` it is the display currency (default: the
  WHMCS default currency). For `native` it picks the currency (default: the one with most recurring revenue),
- `period`: `30`, `90` or `365` days (default 30).

## `bi_read`

### op `catalog`

Request: `{"action": "bi_read", "actor": {...}, "op": "catalog"}`

```json
{
  "status": "success", "v": 1,
  "unlocked": true,
  "ready": true,
  "as_of": "2026-12-23 04:05:11",
  "admin_url": "https://whmcs.example.test/admin/",
  "currencies": [{"id": 1, "code": "USD", "prefix": "$", "suffix": " USD", "default": true},
                 {"id": 2, "code": "INR", "prefix": "₹", "suffix": " INR", "default": false}],
  "views": [{"key": "actual", "label": "Actual rates"}, {"key": "fixed", "label": "Fixed rate"},
            {"key": "native", "label": "Per currency"}],
  "periods": [30, 90, 365],
  "tabs": [
    {"key": "overview", "title": "Overview", "kind": "report", "locked": false},
    {"key": "inbox", "title": "Money to act on", "kind": "inbox", "locked": false, "count": 37},
    {"key": "team", "title": "Support and Sahdev", "kind": "report", "locked": false}
  ],
  "run": {"state": "idle", "last": "2026-12-23 04:05:11", "step": "", "percent": 100}
}
```

- `unlocked`: the add-on is on for this WHMCS. `ready`: the first snapshot exists. While `ready` is
  false the client shows "collecting your numbers" and may call `bi_write` op `refresh` until `done`.
  A report asked for before then answers with no tiles and one `info` notice; the client shows that notice
  beside the progress, not an empty grid.
- `tabs`: the client draws exactly these, in this order. `kind` is `report` (call op `report` with the
  tab's `key`) or `inbox` (call op `findings`). `locked` tabs are shown with a lock; opening one shows
  the `locked` answer. Later releases add tabs here without a portal or app release.
- `run.state`: `never` | `running` | `idle`.
- Tabs come in any order and a later connector adds more (6.10.26: `brief`, `clients`, `renewals`, `leaving`); the
  client opens the first one when none is chosen.
- A tab of kind `inbox` may carry `"scope": "clients"` (connector 6.10.26 and later; letters only, at most 20). The client
  then sends that `scope` with every `findings` request for the tab. A tab without it is the first inbox ("Money to act on").

### op `report`

Request: `{"action": "bi_read", "op": "report", "key": "overview", "view": "actual", "currency": 1,
"period": 30, "params": {}}`. `key` is a tab key or the `key` of a `why` link (a drill-down);
`params` are that link's `params`, sent back unchanged.

```json
{
  "status": "success", "v": 1,
  "report": {
    "key": "overview", "title": "Overview", "as_of": "2026-12-23 04:05:11",
    "view": {"mode": "actual", "currency": {"id": 1, "code": "USD"}, "period": 30},
    "notices": [{"tone": "info", "text": "History starts on 20 Dec 2026. Trends fill in day by day."}],
    "tiles": [
      {"key": "mrr", "label": "Recurring revenue", "value": {"d": "$4,210.50", "v": 4210.5},
       "sub": "per month, all services, addons and domains",
       "delta": {"d": "+3.2%", "dir": "up", "tone": "good", "label": "in 30 days"},
       "why": {"key": "mrr_change", "params": {}}}
    ],
    "sections": [
      {"kind": "chart", "key": "mrr_trend", "title": "Recurring revenue", "width": "half",
       "chart": {"type": "line", "unit": {"prefix": "$", "suffix": "", "decimals": 0},
                 "x": ["2026-12-20", "2026-12-21"], "series": [{"name": "Recurring revenue", "values": [4190.1, 4210.5]}]},
       "note": "One point per day."},
      {"kind": "chart", "key": "movement", "title": "What changed in 30 days", "width": "half",
       "chart": {"type": "waterfall", "unit": {"prefix": "$", "suffix": "", "decimals": 0},
                 "steps": [{"label": "Start", "value": 4080, "kind": "total"},
                           {"label": "New", "value": 160, "kind": "delta"},
                           {"label": "Exchange rate", "value": -12.4, "kind": "delta"},
                           {"label": "Now", "value": 4210.5, "kind": "total"}]}},
      {"kind": "table", "key": "by_currency", "title": "By currency", "width": "full",
       "columns": [{"key": "code", "label": "Currency", "type": "text"},
                   {"key": "mrr", "label": "Recurring revenue", "type": "money"},
                   {"key": "share", "label": "Share", "type": "percent"}],
       "rows": [{"code": "INR", "mrr": {"d": "₹85,000.00", "v": 85000}, "share": {"d": "24%", "v": 24}}],
       "empty": "No recurring income yet."},
      {"kind": "text", "key": "how", "title": "How this is counted", "width": "full",
       "lines": ["Active services, addons and domains, each as a monthly amount."]}
    ]
  }
}
```

- `notices[].tone`: `info` | `warn` | `good`.
- `tiles[]`: `value` is a cell; `sub`, `delta` and `why` are optional. `delta.dir`: `up` | `down` |
  `flat`; `delta.tone`: `good` | `bad` | `neutral` (a falling number can be good). A tile with `why`
  opens that report as a drill-down. A tile may carry `"state": "collecting"` with `sub` saying since
  when: the client shows the value as "—".
- `sections[]` are drawn in order. `width`: `half` | `full` (two halves share a row on wide screens).
  - `chart.type` `line` and `bars`: `x` labels and one or more `series` (`name`, `values`, same length
    as `x`; a `null` value is a gap). `bars` with several series is stacked. Dates in `x` are
    `YYYY-MM-DD` or `YYYY-MM`; other labels are shown as they are. Optional `marks`:
    `[{"x": "2026-12-21", "label": "Price change"}]`.
  - `chart.type` `waterfall`: `steps` (`label`, `value`, `kind` `total` | `delta`). A positive delta is
    an increase. A step may carry `"tone": "muted"` (the exchange rate step does).
  - `unit` formats axis ticks and tooltips: `prefix`, `suffix`, `decimals`.
  - `table`: `columns[].type` is `text` | `money` | `number` | `percent` | `date` | `mono`; numbers
    align right. `rows[]` map column keys to cells. Optional `total` (all rows on the server), `page`,
    `per_page` when the table is paged: ask again with `params.page`.
  - `text`: `lines` of plain text. Optional `by` (connector 6.10.26 and later) says who wrote them, such as
    `"Written by AI from the numbers on this page"`; the client shows it small under the lines.

**Controls** (connector 6.10.29 and later). A report may carry `controls`, the choices a person can change on
the page, drawn in one row above the tiles in the order given:

```json
"controls": [
  {"key": "show", "label": "Show", "type": "choice", "value": "clients",
   "options": [{"value": "clients", "label": "Clients"}, {"value": "products", "label": "Products"}]},
  {"key": "scope", "label": "Applies to", "type": "select", "value": "all",
   "options": [{"value": "all", "label": "Everything"}, {"value": "g3", "label": "Shared hosting"}]},
  {"key": "percent", "label": "Price rise", "type": "number", "value": 10, "min": 1, "max": 100, "step": 1, "suffix": "%"},
  {"key": "from", "label": "From", "type": "date", "value": "2027-02-01"}
]
```

- `type`: `choice` (a row of buttons, at most 5 options), `select` (a dropdown), `number` (with optional `min`,
  `max`, `step` and a `suffix` shown after the field) or `date` (`YYYY-MM-DD`). `hint` (optional) is a short line
  under the field.
- When a value changes, the client asks for the same report again with `params` holding **every** control's
  value by its `key` (and no `page`). A number or date applies when the field loses focus or on Enter, not on
  every key. The connector clamps what it gets and answers with the values it used, so the client draws the
  controls from each answer. A control set may change with the answer (the first `choice` often picks which
  other controls exist).
- A paged table of such a report is asked for with the control values plus `params.page`.
- A client that does not know `controls` shows the report with its default values.

**Actions** (connector 6.10.29 and later). A report may carry `actions`, buttons drawn after the controls:
`[{"kind": "draft", "label": "Draft the price notice", "params": {"scope": "all", "percent": 10, "from": "2027-02-01"}}]`.
`kind` `draft` asks `bi_write` op `draft` for that report (below) and shows the answer in the same dialog as a
finding's draft, titled with `label`. Unknown kinds are not drawn.

A locked report:

```json
{"status": "success", "v": 1,
 "locked": {"feature": "business_reports", "title": "Money to act on",
            "text": "Find accounts you host but do not bill, billing mistakes and lost income.",
            "points": ["Server and billing match", "Billing mistake watch", "Lost money finder"]}}
```

### op `findings`

Request: `{"action": "bi_read", "op": "findings", "group": "", "state": "open", "page": 1,
"per_page": 25, "currency": 1}`, plus `"scope": "clients"` for a tab that carries one. `group`: `""` (all) or a group key. `state`: `open` | `done` |
`dismissed` | `cleared`. `per_page` at most 50.

```json
{
  "status": "success", "v": 1,
  "summary": {
    "open": 37,
    "monthly": {"d": "$420.50", "v": 420.5},
    "once": {"d": "$1,950.00", "v": 1950},
    "fixed": {"count": 4, "monthly": {"d": "$61.00", "v": 61}, "once": {"d": "$0.00", "v": 0}, "days": 30},
    "checked_at": "2026-12-23 04:05:40"
  },
  "groups": [{"key": "server", "title": "Server and billing match", "open": 12},
             {"key": "billing", "title": "Billing mistakes", "open": 9},
             {"key": "lost", "title": "Lost money", "open": 16}],
  "state": "open", "group": "", "total": 37, "page": 1, "per_page": 25,
  "items": [{
    "id": 15, "group": "server", "kind": "srv_after_cancel",
    "title": "Cancelled in WHMCS, still on the server",
    "client": {"d": "Example Co", "href": "clientssummary.php?userid=3"},
    "subject": "example.com (exampleu) on web1",
    "amount": {"d": "₹850.00", "v": 850, "per": "month"},
    "reasons": ["Cancelled in WHMCS", "The account is still active on web1 and uses 2.1 GB"],
    "next": "Terminate the account on the server, or bill it again.",
    "links": [{"label": "Open service", "href": "clientsservices.php?userid=3&id=77"}],
    "why": null,
    "state": "open", "first_seen": "2026-12-20", "last_seen": "2026-12-23",
    "note": "", "by": "", "can_set": true
  }]
}
```

- `summary.monthly` and `summary.once` add the open findings in the display currency at today's rate;
  `fixed` counts findings that were open and are no longer found in the last `days` days.
- `items[].amount.per`: `month` (lost every month), `once` (one amount) or `""` (no amount known; then
  `d` is `""`). `client` and `why` may be `null`. `why` is a drill-down link (`key`, `params`) as on a tile.
- `state`: `open`; `done` (staff fixed it; it returns to `open` when it is still found a week later);
  `dismissed` ("Not a problem": never shown as open again); `cleared` (no longer found).
- `notes` (optional, may be empty): plain sentences about what could not be checked this time, such as
  `"web3: 7 of 8 billed accounts were not in the server's list, so that list was not trusted this time."`.
  The client shows them as quiet information above the list, never as errors.
- Answers `locked` (as above) without the add-on.

Connector 6.10.26 and later may add (a client ignores what it does not know):

- `items[].outcome`: `{"d": "Renewed, ₹12,000.00 kept", "tone": "good"}` or `null`. What came of the finding, measured
  later by WHMCS. Shown as a quiet line on the row. `tone` as on a cell; no link.
- `items[].draft`: `true` when WHMCS can draft a message to this client (`bi_write` op `draft`). The client shows
  "Draft a message" to those who may write.
- `scope` at the top level: the inbox the answer is for, `"money"` or `"clients"`.
- `summary.labels`: the inbox's own words for the summary tiles, any of `open`, `monthly`, `monthly_sub`, `once`,
  `once_sub` (each at most 80 characters), such as `{"monthly": "Monthly income at risk"}`. Without them the client
  says "Lost every month" and "One-time amounts".

## `bi_write`

### op `finding_set`

Request: `{"action": "bi_write", "op": "finding_set", "id": 15, "state": "done", "note": "Terminated today"}`.
`state`: `open` | `done` | `dismissed`; `note` at most 500 characters.

Answer: `{"status": "success", "v": 1, "item": { ...the finding as in `findings`... }}`. The WHMCS admin
the actor maps to is saved as `by`. Nothing in WHMCS's own tables changes: a finding is a note to staff.

### op `refresh`

Request: `{"action": "bi_write", "op": "refresh"}`. Runs the next part of the nightly work for at most
about 15 seconds (Cloud calls with a 40 second timeout).

Answer: `{"status": "success", "v": 1, "done": false, "step": "Reading services", "percent": 40}`.
Call again while `done` is false. At most one run works at a time; a second caller gets
`"done": false, "step": "Another run is working"`.

### op `draft`

Connector 6.10.26 and later. Request: `{"action": "bi_write", "op": "draft", "id": 15}` for a finding with `"draft": true`.
WHMCS collects that finding's facts, asks Sahdev Cloud's AI for the text (`POST /api/v1/business/insight`, kind
`draft`, below) and puts the client's real name back. Cloud waits up to 60 seconds. It is an AI call, charged to the
workspace like every other one, so the portal lets only owners and admins ask, at most 12 times a minute.

Answer: `{"status": "success", "v": 1, "draft": {"subject": "...", "body": "...", "model": "Claude Haiku 5.5"}}`.
`draft.note` (optional, at most 300 characters) is set when the text holds a figure that was not in the facts WHMCS
sent, such as `"Check these figures before you send: 20."`. The client shows it as a warning above the text.
Nothing is sent to the client and nothing is saved: staff copy the text into their own email or ticket.

Connector 6.10.29 and later, for a report's `draft` action: `{"action": "bi_write", "op": "draft", "report": "pricing",
"params": {...the action's params, unchanged...}}` with no `id`. The answer has the same shape. It may also carry
`draft.hint` (at most 300 characters), a plain line the client shows under the text, such as what a merge field
in the text stands for. A price notice names the client as `{$client_name}`, the merge field WHMCS fills in when
the text is sent as a mass mail.

Refusals: `ai_unavailable` (the AI did not answer, or the workspace has no credits; `message` says which),
`bad_request` (unknown finding, or one without `draft`; unknown report or one without a draft), `locked` (no add-on).

## AI text: `POST /api/v1/business/insight`

Connector to Cloud, signed like every `/api/v1` call (see [README.md](README.md)), connector 6.10.26 and later.
Needs the add-on `business_reports` (`403 feature_not_in_plan` without it). Runs as AI task `business`: the
workspace picks its model under Portal > AI models, else the super admin's recommended model (Claude Haiku 5.5),
else the platform default. It is metered and charged like every AI call, and a workspace's own model or an
LM Studio relay works as for the other AI endpoints (`202` with a relay request).

The connector computes every figure in WHMCS and sends them as short **facts**. Cloud adds nothing about the
workspace to the prompt: only the request's own fields reach the model. The model words the answer and never
supplies a figure; the connector still drops a sentence that holds a number it did not send. Client names
travel as tokens (`Client 1`) unless the WHMCS setting allows real names.

Every request may carry `language` (default `English`, at most 40 characters). Every answer carries
`"status": "success"`, `model` (the model's display name) and the usual meta (`provider`, `credits`, ...).

| `kind` | Request | Answer |
|---|---|---|
| `brief` | `{"kind": "brief", "day": "2026-12-23", "facts": ["Recurring revenue: $4,210.50 per month, up 3.2% in 30 days", ...]}`: 1 to 40 facts, each at most 300 characters; `day` optional (`YYYY-MM-DD`) | `{"lines": ["...", "..."]}`: 1 to 5 plain sentences (the model is asked for 2 to 5), each at most 400 characters, most important first |
| `reasons` | `{"kind": "reasons", "items": [{"id": "c12", "text": "Reason given: too expensive. Last tickets: ..."}]}`: 1 to 20 items; `id` a string of letters, digits and `_ . : -` (at most 40); `text` at most 1,200 characters | `{"items": [{"id": "c12", "category": "price"}]}`: every id that was asked, once, in the same order |
| `draft` | `{"kind": "draft", "purpose": "renewal", "client": "Client 1", "facts": ["..."]}`: `purpose` is `renewal`, `winback`, `upgrade`, `risk` or (connector 6.10.29 and later) `price`, a notice that prices will rise; `client` at most 60 characters; 1 to 20 facts | `{"subject": "...", "body": "..."}`: plain text, subject at most 200 and body at most 2,000 characters, the client named exactly as `client` |

- `reasons` categories, fixed: `price`, `moved_host`, `no_longer_needed`, `support`, `downtime`, `performance`,
  `missing_feature`, `payment_trouble`, `business_closed`, `other`. Anything else the model says, and an id it
  leaves out, is answered as `other`.
- Errors, in the house shape `{"status": "error", "code": "...", "message": "..."}`: `422` for a request outside
  these limits, `403 feature_not_in_plan`, `402 insufficient_credits`, `502` when no model gave a usable answer.

## Errors

`{"status": "error", "code": "...", "message": "..."}` with HTTP 200 for a refusal the user can read:
`bad_request` (unknown `op`, report `key`, finding `id`), `locked` is **not** an error (see above).
Transport errors are the console's (`bad_action`, `unreachable`, ...).
