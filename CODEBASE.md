# Sahdev — AI Ticket Intelligence Assistant
## Developer Codebase Reference

> **Version:** 2.1.0 — Updated: 2026-03-03
> **Auto-update policy:** This file should be updated whenever a new feature, table, class method, AJAX action, prompt key, or architectural decision is added/changed.
> **Purpose:** Full A-to-Z developer and AI-IDE reference. Covers architecture, data flow, all files, all DB tables, all AJAX endpoints, all prompt keys, and extension guide.

---

## Table of Contents

1. [Project Overview](#1-project-overview)
2. [Directory Structure](#2-directory-structure)
3. [Architecture Overview](#3-architecture-overview)
4. [File-by-File Reference](#4-file-by-file-reference)
   - 4.1 [sahdev.php — Module Bootstrap & DB Schema](#41-sahdevphp--module-bootstrap--db-schema)
   - 4.2 [ajax.php — AJAX Endpoint](#42-ajaxphp--ajax-endpoint)
   - 4.3 [hooks.php — Frontend Panel](#43-hooksphp--frontend-panel)
   - 4.4 [lib/AIProviderInterface.php](#44-libaiproviderinterfacephp)
   - 4.5 [lib/GoogleAIProvider.php](#45-libgoogleaiprovidephp)
   - 4.6 [lib/LMStudioAIProvider.php](#46-liblmstudioaiprovidephp)
   - 4.7 [lib/ReplicateAIProvider.php](#47-libreplicateaiprovidephp)
   - 4.8 [lib/TicketDataExtractor.php](#48-libtickeddataextractorphp)
   - 4.9 [lib/AIController.php](#49-libaicontrollerphp)
   - 4.10 [controllers/AdminController.php](#410-controllersadmincontrollerphp)
5. [Database Schema](#5-database-schema)
6. [AJAX API Reference](#6-ajax-api-reference)
7. [Prompt Template Library](#7-prompt-template-library)
8. [Frontend JavaScript Architecture](#8-frontend-javascript-architecture)
9. [Data Flow Diagrams](#9-data-flow-diagrams)
10. [Settings Reference](#10-settings-reference)
11. [Adding a New AI Provider](#11-adding-a-new-ai-provider)
12. [Adding a New Feature](#12-adding-a-new-feature)
13. [Security Design](#13-security-design)
14. [Version History](#14-version-history)

---

## 1. Project Overview

### Client approval and history pages redesigned (6.10.40, 2026-12-23)

`lib/ChangeSteps.php` turns the stored steps of an offer into file, old and new text, or values, masked; the client's
approval page, the client's history and `ChangeHistoryPage` draw it. `ChangeHistory::forOffer()` decides the state of an
offer (also "Not finished" when one of several steps failed) and what its client may see. The pages take surfaces, buttons
and inputs from the host's theme and lay out by container width. No schema or setting changed. See `docs/change-history.md`.

### History of hosting changes (6.10.39, 2026-12-23)

- `docs/change-history.md` has the rules: where the history is shown, what a client and what staff see, Undo and Redo, what is kept and for how long.
- `lib/ChangeHistory.php`: the staff record (`tblsahdevcli_change_details`, masked, packed, encrypted, 90 days) and `forClient()`, the only source of the client page. `lib/ChangeHistoryPage.php`: Workspace > Hosting Changes (`action=account_changes`, needs the settings right) and the block in the ticket panel.
- `TicketAgent::investigate()` returns `detail` (its rounds as they were); `AutopilotProcessor` keeps it with the offer. No AI request is added.
- New columns `said_before` and `said_after` on `tblsahdevcli_account_proposals`; new proposal `fix` `redo` (`AccountProposals::askRedo()`).

### The client's page in Client memory (6.10.21, 2026-12-22)

- Owner: name, all products and services, everything clickable in a new window, "tracebacks", and ticket summaries in a section apart from how to answer.
- `lib/ClientMemoryDetails.php` `of()`: what the page shows around the memory (who, invoices, services with addons, domains, conversations with gist, mood, advice and note, earlier wording of an item). Read only, one failed query loses only its part, never given to an AI. `ClientMemoryPage::ajax()` adds it to `ClientMemory::view()`, which keeps its shape for Copilot and the staff app.
- `ui/client-memory.js` draws the page (`data-open="1"`), the panel on the client Summary and the one beside a ticket; `ui/client-memory.css` (`ClientMemoryPage::style()`) goes with it wherever the script is printed. Its colours fall back to light values where `ui/admin-theme.css` is not on the page. Links out of the page go through `link()` (new window).
- 6.10.22: the client's picture is `ChatAgentProfile::gravatar()` over the initials; the browser of staff asks gravatar.com with the hash of the address, and the picture removes itself when there is none.
- `tblsahdevcli_client_memory.gist` (nullable, mood rows): the conversation in one sentence, from `moods[].gist` of Cloud's answer. For staff only.
- `style` items are instructions to whoever answers next (Cloud's prompt). The first part of a full profile does not send the AI's old `style` items, and `learn()` with `fresh_style` replaces them when the answer holds new ones. What staff wrote stays.

### Ask Sahdev to profile a client (6.10.16, 2026-12-22)

- Owner: first fill "both": free WHMCS facts, and "add Ask Sahdev to profile it option it will send all tickets, chats and all data point to AI to build it".
- `lib/ClientProfiler.php`: one part per `step()`, about 200 KB, at most 100 conversations (6.10.20; 45 KB and 40 before), and up to 180 s for the answer. After a failure the rest of that profile is read in halves (`half` in the cursor). Tickets, live chats and assistant chats are read in date order over all three (`next()`), then the staff notes. The place is kept in `tblsahdevcli_client_profiles.build_cursor` (`at`, `rank`, `id`, `after` = last message read of a conversation that is split, `notes`, `fails`, `error`), so stopping, a failure or a new release loses nothing and repeats nothing.
- `build_state`: `on` (waiting or being read), `stopped` (staff, or three failures in a row; Continue goes on), empty. One part at a time in the whole WHMCS (`DiagnosticLock` `client_profile`). The open page asks for the next part (`op=step`); the cron does parts for about 45 seconds a run.
- Request: `ticket/summarize`, `purpose` = `client_profile` (contracts/v1 "Learning"), never the Cloud batch queue, which stores the text. A retry after a failure is half the size.
- **Privacy:** staff notes (`tblticketnotes` without Sahdev's drafts, `tblclients.notes`) and money facts go in parts of their own, and everything learned from them is `staff_only`. The other parts get only `OPEN_FACTS`. With "Only the same person" a part never mixes two people. Forget while Cloud is reading: the answer is thrown away.
- Assistant chats: `assistantChats()` (cron) teaches from chats quiet for 10 minutes, one request each, up to `tblsahdevcli_client_ai_chats.learned_upto`. A chat the customer deletes takes what only it taught (`ClientMemory::purge()`).
- Ajax `client_memory`: new `op` queue|count|profile|step|stop, with `client_id` or `ids[]`. Copilot read tool `client_memory` (needs `PERM_CLIENT_MEMORY` and the client in the role's scope). `mobile_ticket_ai_tool` `op=memory` adds `memory.client` for admins with the permission.
- Test: `scratch/test_client_memory.php`, "Full profile" onwards.

### Context Engine 4: client memory over Engine 3 (6.10.16, 2026-12-22)

- Owner: "We want Sahdev to work as a real human ... it profiles the client, product, how tickets went ... It appends! After each chat, ticket ... It takes that in account without offending client ... I want this to be a new ACE 4 built over Engine 3."
- Switch: Sahdev Cloud stores `context_engine` = `v4` and still sends WHMCS `v2`, plus `client_memory` = 1 (`tblsahdevcli_settings.client_memory`, default 0). `ContextEngine::hasClientMemory()` is the only check. Off again: nothing is learned or used, the memory stays.
- `lib/ClientMemory.php`: `tblsahdevcli_client_memory` (the growing list: person, kind, text, score, source, admin_id, staff_only, seen_count, first/last seen, state active|replaced|removed, replaced_by) and `tblsahdevcli_client_profiles` (numbers_json, type, mood_now, mood_trend, paused, forgot_at, build_*; client_id 0 holds the top spender line). InnoDB, additive.
- Learning: `ConversationMemory::summarize()` adds `learn` and `known` (items with ids) to the memory request it already makes, so there is no extra AI request; `teach()` saves the answer through `ClientMemory::learn()`. Every item is checked there: known kind, 200 characters, 5 per conversation, only ids that were sent for this client, secrets hidden. What staff removed or corrected is not learned again, and the AI never replaces an item staff wrote. A broken learning part still saves the note.
- **Privacy rule:** `ClientMemory::forAi()` is the only way to a client-facing request. It returns the kinds in `SAFE`, the mood only as an instruction (`tone`, from the score up), and conversation notes. Never a score, spending, type, habit, moment, note or `staff_only` item. New kinds stay out until they are added to `SAFE` here and to `ClientMemory::HEADINGS` in Sahdev Cloud, which refuses others with 422.
- Carry on: `forAi()` marks at most one conversation `carry_on`: last message within 48 hours, its note does not say "Outcome: resolved", and it became this ticket or shares 2 or more words or facts (`$row->match` from `ConversationMemory::rank()`). A live chat's first message that is only a greeting takes the newest open one.
- Requests carry the list as `client_memory` (`CloudProvider::context()` for tickets, `chat/reply`, `chat/suggest`, `agent/client/step`); Engine 2's CUSTOMER MEMORY text is then left out. Sahdev Cloud picks what fits the question.
- Numbers and types (`numbers()`, `type()`) come from WHMCS core tables, read only, by fixed rules: at risk, reseller, top spender, long-time, new, regular. `cron()` refreshes up to 300 clients or 10 seconds a run, each active client about once a day.
- Kept while they are a client: `ClientDelete` deletes all, `TicketDelete` what only that ticket taught, `purge()` (`DailyCronJob`, on Engine 1 too) cleans up after both. Forget, Pause and a deleted client or ticket win over an answer still on its way: `learn()` and `forget()` lock the profile row, and `learn()` refuses with -1. Staff "Forget" also sets `forgot_at`, so conversations that ended before it teach nothing. Conversation notes keep their own keep age.
- Staff: `lib/ClientMemoryPage.php` (page `client_memory`, `AdminAreaClientSummaryPage` panel, ajax action `client_memory` with `op` view|refresh|add|edit|remove|pause|forget), `ui/client-memory.js` (one panel for all places), all behind `PermissionService::PERM_CLIENT_MEMORY`.
- Test: `scratch/test_client_memory.php` (illuminate/database, SQLite).

### Chat aliases, staff photos, past chats, help links, sound switch (6.10.10, 2026-12-16)

- Owner: "Chat transcript, view past chats as guest and especially for logged in users ... turn on off notification sound ... add option to add WhatsApp numbers page, FAQ/Help/custom link button page from menus ... When agent joins the name of agent should replace AI and vice versa ... create aliases and join as alias, add profile pic options (or use gravatar)."
- `ChatAgentProfile` (new): the admin's chat profile, kept in `AdminPreferences` under `chat_profile` (`photo_mode` initials|gravatar|url, `photo_url` https only, ≤500; up to `MAX_ALIASES` 10 aliases `{id, name 2-40 of letters/digits/space/.-', photo_url, gravatar_email}`; `join_as`). `identities()`, `pick()` (remembers a new pick), `join()` (records the shown name and photo on the session), `nameIn()`, `shown()` (what the visitor sees), `activeAgents()`. Every staff path uses it: `ChatService::takeoverSession/sendStaffReply/claimTakeover/recordStaffMessage`, `MobileApiService::sendMessage/takeoverSession`, `ConsoleGateway`. A Cloud actor's own `name` (and `actor.avatar`) wins over the WHMCS admin's profile.
- Privacy: visitor-facing responses (`client_chat_init`, send, poll, `client_chat_load_session`, `active_agents`, system "joined" messages, transcript and ticket text) carry only the shown name (alias) and photo, never the WHMCS username, real name or email. Staff side: `consolePoll` shows an alias reply as "Alias (Real name)" and `selected_session.shown_as`.
- Schema (`SchemaManager`, additive): sessions `agent_display_name` varchar(120), `agent_photo` varchar(500), `agent_profiles_json` text (admin id → {name, photo}, ≤20); messages `sender_photo` varchar(500). `ChatService::withSenderPhoto()` writes the photo only when the column exists.
- My Preferences > Live chat profile (`ChatProfilePage`, `ui/chat-profile.js`; POST `save_chat_profile` with `check_token`): photo mode, aliases, "Join chats as", live preview of the visitor header. Live Console: "Join as" list (`join_as` on `admin_live_console_takeover`/`_send`, also `chat_takeover`), "Visitor sees you as", AI name from `cfg.aiName` instead of a hard-coded "Sahdev AI".
- Widget (`hooks.php`): header swaps to the agent's name and face (`sdvAgentFaceHtml`, image with initials fallback) and back to the AI name; staff bubbles show the sender photo; past chats list escapes every value (was HTML-injectable); a closed or ticketed chat opens read-only with Download (`.txt`, "You / Support agent / AI name") and Start new chat. History scope unchanged: guests by `visitor_token` (guest sessions only), signed-in clients by `client_id`.
- Setting `client_chat_links` (text, one `kind|label|target` a line, kind faq|help|link, https/mailto/tel, max 8; `ClientChatStyles::links()/linkTarget()/linkHtml()`): every style's ⋯ menu gets WhatsApp and Help & links (a links panel with the KB when on); `sahdev_home` lists them on its start screen and gets a ⋯ button.
- Sound: Live Console sound button persists in `localStorage` `sdv_admin_sound_muted` (shared with `ui/admin-notify.js`, new `SahdevNotify.setMuted()`); the summon alert has Mute/Unmute alerts. `sound_enabled` NULL now means on (console poll and heartbeat).
- Contract: `ConsoleGateway::actorAvatar()` reads optional `actor.avatar` (https, ≤500, else ignored); see `docs/saas/contracts/README.md`.
- Not covered: the staff app has no alias picker (joins with the remembered pick); WHMCS ticket pages (`ClientAreaPageViewTicket`) still show real admin names, as before. Tests: `scratch/test_chat_alias.php`, `scratch/test_chat_links.php`.

### Staff drafts: no invented work, claim warning, repeated automatic messages read once (6.9.69, 2026-12-14)

- Owner, after four drafts on live tickets: "Yes, fix 1 to 4". The drafts said work was done that nobody had done, scored 95, ended with their own sign-off, and read a helpdesk's automatic "assigned to staff" message as four of eight messages.
- Cloud (sahdev-cloud PR 134, live for every connector version): `TicketPrompts::DRAFT_RULES` after the persona and the runbook in `ticket/analyze`; `TicketPrompts::staffDraft()` removes a closing block and, unless the intent is `RESOLVE`, sets `data.CLAIMS_WORK` and caps `data.SCORE` at 60.
- `DraftRefine::repeats(int $ticketId)`: ids of staff replies whose text (tags and spacing aside, 40 characters or more) repeats an earlier staff reply of the same ticket. The first copy stays, so no text is lost. No setting, no stored list: one read of the ticket's staff replies (at most `MAX_REPEAT_SCAN`).
- Readers that leave the repeats out: `TicketDataExtractor` (the draft's messages; older replies fill the places), `ContextEngine::ticket` (Engine 2's digest of older replies), `DraftRefine::messages` ("Messages Sahdev reads", also in the staff app), `CronProcessor` (ticket list insight and `admin_reply_count`). `ConversationMemory` summaries still read every reply.
- Ticket page: `#sahdev-reply-claim` and `#sahdev-snap-reply-claim` show when the result carries `CLAIMS_WORK`. A redraft (`refine_draft`) drops the mark with the old scores. The staff app shows the capped score, not the warning.
- No schema change, no new AJAX action, no new setting. Test: `scratch/test_context_engine.php` section 12.
### Context Engine 2 hardening: summaries in parts, summary queue, batched reads, memory task (6.9.68, 2026-12-14)

- Owner: "Ensure that all of the work of Engine 2 is reliable and optimised, look out for any further improvement. Maybe harvest, and use multi-model processing."
- Summaries in parts: `ConversationMemory::summarize()` reads `messagesAfter($type, $id, $summary_upto, SUMMARY_BATCH + 1)` oldest first and sends at most `SUMMARY_BATCH` (40) messages and `SUMMARY_BYTES` (13,000) bytes, because Cloud's summary prompt reads only the first 15,000 bytes of a conversation. With more left, the row stays `pending` and `summary_upto` is the last message sent; the next call sends the summary so far plus the next part. Before: the newest 40 of the newest 60 messages were sent, Cloud cut that at 15,000 bytes, and `summary_upto` still jumped to the last message.
- Summary queue: `dueForSummary()` has "ended" (closed, or quiet for `TICKET_QUIET_MINUTES` / `CHAT_QUIET_MINUTES`) and "long enough" (ticket 3 messages, chat 2) in the query. Before, it read the newest 20 pending rows and filtered in PHP, so short or active conversations (pending forever) kept due ones out. Rows with nothing new are set `done` in one update.
- Retry: `save()` resets `ai_attempts` and `ai_next_at` when `last_message_id` rises (a row at 5 attempts was never tried again). `cron()` ends its summary loop at the first failure, so a slow Cloud costs one timeout per run.
- Batched reads: `ticketRows(array $ids)` / `chatRows(array $ids)` read counts (one grouped query), the conversations and the stored rows for the whole list, and rebuild only rows whose `sig` changed. `refreshTicket()` / `refreshChat()`, `related()` and `cron()` use them. A prompt's customer memory went from about 50 queries to 8 (`test_context_engine.php` checks at most 10). `cron()` reports `refreshed` = rows rebuilt. Contact scope reads 20 candidates per type (was 6, filtered after the limit).
- Settings: `days()`, `keepDays()` and `scope()` come from one cached read (`settings()`); `ConversationMemory::flush()` and `ContextEngine::reset()` clear it.
- Memory task (needs Cloud with the `memory` task; an older Cloud ignores the field and answers with the staff summary): `summarize()` sends `context.purpose = memory` (`CloudProvider::context()` keeps `purpose`). Cloud then uses `TicketPrompts::MEMORY_PROMPT` (lines Problem, Done, Outcome, Open, Facts; at most 110 words, 180 for long conversations; 500 output tokens) and the task `memory` ("Customer memory" on the portal's AI models page and in the console's recommended models). A workspace that routed only `summarizer` keeps that model for memory notes.
- Tests: `scratch/test_context_engine.php` section 8b (parts, bytes per call, purpose, queue, fresh start, one failure per run, nothing rebuilt when nothing changed, query count).
### Context Engine 2 memory: keep age, scope, linked chats, memory panel, stats (6.9.67, 2026-12-13)

- Owner: "Delete old memory. Allow admin to set max age, while tenant can set their own within. We just recommend what should be age and why, but it's up to them. Implement all other suggestions and make Engine 2 better."
- Settings: `context_memory_keep_days` (default 90, 1–3650; Cloud caps it at the platform-only `context_memory_keep_days_max`, default 365, set on /bhai/defaults) and `context_memory_scope` (`account` default, `contact`). `ConversationMemory::days()` never reaches past the keep age.
- `ConversationMemory::purge()` (cron step 5, on Engine 1 too) deletes rows older than the keep age (`ended_at`, else `updated_at`), rows whose ticket, chat or client is gone, and stats older than 60 days. Hooks `ClientDelete` / `TicketDelete` call `forgetClient()` / `forgetTicket()`.
- Person and link: rows carry `person` (`u<requestor_id>`, `c<contactid>`, `owner`; chats `u<user id>` stamped by `stampUser()` from the WHMCS session, visitor-sent keys dropped) and `link_id` (`linkChat()` on escalation writes `metadata_json.sahdev_ticket`). `related()` filters by person in contact scope (rows without a person are left out) and always keeps the chat linked to the ticket; `rank()` adds +20 linked, +3 shared domain, +3 shared error line, words, open, last 7 days.
- `ContextEngine::record()` / `stats()` in table `tblsahdevcli_context_stats` (day, kind, n, chars before/after): the Sahdev Cloud page card compares Engine 1 (before) with Engine 2 (after). `memoryView()` feeds ajax `ticket_memory` (PERM_TICKET_AI, `ui/ticket-memory.js` panel under the ticket history) and mobile op `memory` (staff app 2.2.20 Memory tab). `kbQuery()` (error lines, latest customer reply, opening message) replaces the first message as the knowledge-base query on Engine 2. `ChatService::suggestContext()` adds customer memory on Engine 2.
- Tests: `scratch/test_context_engine.php` section 9.

### Context Engine 2: cleaned messages, summaries in place of dropped replies, customer memory (6.9.66, 2026-12-13)

- Owner: "Build it as a Context Engine 2. Preserve current as Engine 1. Ensure that if logged in client opens ticket their recent related chats are harvested in summary, so each chat after end is built into nice summary with timestamps. And vice versa for ticket."
- Switch: `tblsahdevcli_settings.context_engine` (`v1` default, `v2`), `context_memory_ai` (default 1), `context_memory_days` (default 30, 1–365); Cloud page Settings > Privacy & AI context > Context Engine. Engine 1 is byte-for-byte the old path: every Engine 2 branch sits behind `ContextEngine::isV2()` (any read error = v1).
- `lib/ContextText.php`: pure helpers. `clean()` cuts quoted replies ("On … wrote:", Original/Forwarded Message, Outlook headers), signatures, phone and disclaimer footers, `>` lines, and squeezes repeated lines; never returns empty when the message had text. `clip()` keeps head and tail. `hideSecrets()`, `facts()` (domains without file names, IPs, emails, error lines), `mergeFacts()`, `factsBlock()`.
- `lib/ConversationMemory.php`: table `tblsahdevcli_conversation_memory` (one row per ticket or client live chat: digest with times, facts, AI summary, `summary_upto`, `ai_state` pending/done/failed with backoff). Only tickets of a client and `client_livechat` sessions with `client_id > 0`; deleted messages and staff notes are never read; Copilot sessions never. `promptBlock()` = CUSTOMER MEMORY, the client's other recent tickets and chats ranked by shared domains and words, then open, then newest, inside a character budget. `cron()` (DiagnosticLock `context-memory-cron`) refreshes rows and writes up to 5 incremental summaries a run through Cloud `ticket/summarize` (earlier summary + new messages only); 401/402/403 pause summaries 24 h, other errors back off.
- `lib/ContextEngine.php`: `ticket()` runs at the end of `TicketDataExtractor::getContext()` (v2): stand-ins with `rid` -1 (ticket summary replacing all but the last 3 messages) or -2 (dated digest of the replies the message limit leaves out), TICKET FACTS, CUSTOMER MEMORY into `services_summary`, extra PII scrub. No summary stand-in when staff left replies out (`excludeReplyIds`) or for `AIController::cloudSummary` (`compactWithMemory = false`). `gateEnrichment()` drops billing sections for technical-only tickets and SSL for billing-only ones. `chatContext()` adds CUSTOMER MEMORY (not for small talk) and "EARLIER IN THIS CHAT" (messages older than the last 8) to the client context in `ChatService::processClientMessage`; guests get nothing.
- Cron: `sahdevcloud_execute_background_cron` step 5 runs `ConversationMemory::cron()` when Engine 2 is on.
- No Cloud prompt change: the blocks travel in fields Cloud already reads (`services_summary`, `client_context`, `messages`).
- Tests: `scratch/test_context_engine.php` (Engine 1 unchanged, cleaning, digest and summary stand-ins, facts, gating, memory both ways with times, isolation from other clients, guests and Copilot, incremental summary, 402 stop, backoff, cron lock, switching back).

### Client area incident banner, status page incidents for the ticket AI, ticked Reply to all (6.9.63, 2026-12-13)

- Owner: "When incident is confirmed. Status page is allowed to show. A Client side ticket page and homepage in Client Area Account (to those who uses server) shows banner about possible incident with link to status page. The ticket AI panel when generating reply should take status of incident into account also. Also, we should be able to add/remove or select tickets when making bulk replies."
- `lib/IncidentPublic.php`: `forClient($userId, $recentHours)` = incidents with a `status_page_state`, not hidden, not `status_page_skip`, not Possible, whose `server_id` or `status_page_seen.components` (`server:N`) is a server of the client's Active/Suspended services; nothing while `StatusPageSync::state()['enabled']` is false. Title = what customers read (`status_page_seen.title`, else `AUTO_TITLE`), never the internal title. `url($inc)` (moved from `replyDrafts`): last `publish` event URL, else the page URL.
- `banner()`: hook `ClientAreaHeaderOutput` (hooks.php), logged-in clients on `clientareahome` and `viewticket` only; open items with a link, at most 3, escaped, inline styles.
- `aiBlock()`: `TicketDataExtractor::getContext()` puts it before `services_summary`: open items and ones ended in the last 24 h (`RECENT_HOURS`), stage, link, last `publish`/`status_page` event text. A published incident is public, so it skips the "Let AI mention it" switch (that still gates the unpublished linked-incident block).
- Reply to all: `broadcastTargets(..., ?array $only)` / `broadcast(..., ?array $only)`; unticked = skip "Left out", empty tick list refused. The preview table sits inside the send form with `ticket_ids[]` boxes and `pick=1` (AdminController: `pick` without ticks sends nothing, never everyone). "Add tickets" (`add_tickets`, comma or space separated, max 50) links each through `IncidentTickets::staffAction('link')` on Preview.
- Tests: `scratch/test_incident_team.php` (banner and AI: own server, portal components, escaped, Possible/hidden/ended left out, recent end for the AI, page off), `scratch/test_incident_center.php` (ticked send, nothing ticked, Left out, preview boxes).

### Ticket drafts: no raw model output or "Array" (6.9.61, 2026-12-11)

- `lib/AnalysisText.php` (new): `analysis()` turns a Cloud ticket analysis into string fields (lists joined, a plan numbered) and
  `CLIENT_REPLY` into the message itself (JSON unwrapped; '' when the JSON holds no message, such as a model's scorer keys only).
- `AIController::cloudAnalysisRun()` / `cloudPayload()`: cached rows are read through it, and a row without a reply is a cache miss;
  a fresh answer without a reply throws and is not cached. `refineReply()` reads its findings through it. `MobileTicketAi::analyze()` too.
- Sahdev Cloud does the same before it answers (`App\Engine\ModelOutput`); this side covers rows cached before that and an older Cloud.
- App 2.2.18: the "Read the whole ticket" switch under Redraft has cream text (it was dark on the dark panel).

### Fix chat: Sahdev's checks first, more fixes, accounts found behind a proxy (6.9.60, 2026-12-09)

- `lib/FixRules.php` (new): `RULES` (error-line signatures: id, pattern, cause, sure, fixes), `findings($s, $lines, $probe)` (up to 6:
  what visitors see, the certificate, the error lines newest first, then every offer's reason), `explains()` (a sure finding), `text()`.
- `AccountFixes::facts()` (survey, `$for === ''`): reads the site's `error_log` too, probes the page once (`s['probe']`), and adds
  `findings`, `suspended`, `reseller`, `docroot`. New fixes, all `kind:'file'` changes with undo: `plugin_off` and `dropin_off`
  (`switchOff()`: a plugin's main file with its `Plugin Name:` header, or a mu-plugin/drop-in, becomes a short note), `wp_memory`
  and `wp_url` (`wpConfigDefine()`: one define changed, or added before the `wp-settings.php` line), `dir_index` (`DIR_INDEX`
  first in `.htaccess`, created when absent). New offers of existing fixes: `php_version` (next newer installed PHP on a parse
  error), `php_ini` post_max_size / upload_max_filesize / max_input_vars, `htaccess` on "not allowed here", `https` off with a
  bad certificate, `index` on a file listing.
- `AccountTransaction::probe()` adds `kind` (`pageKind()`), `loop` (score 1), `redirect_by`, `final_host`; the `$http` seam may
  return `[code, body, final url, loop, X-Redirect-By]`. `CREATABLE` gains `.htaccess`.
- `AccountGateway::ownerOnServer(..., $anywhere)`: with no account found and the DNS on no cPanel server of WHMCS, asks every
  server (one per address, busiest first, `ANYWHERE` = 10); the row is marked `wide` (not on the DNS). A `Suspended` service
  is found too (`suspended` = its reason); `accountOwner()` reports WHM's own suspension for sub-accounts.
- `FixChat::look()`: survey first; `FixRules::explains()` and not `wantsAi()` answers from the checks (`how` = rules, chip
  "Ask the AI to look deeper"). Otherwise `FixAgent::reply()` gets `site['survey']` (brief "Sahdev's own checks…", its cards
  kept, `find_fixes` reuses it) and `site['stop']` (`TURN_SECONDS`). New AI tools: `read_lines` (never `SECRET_FILES`),
  `wordpress`, `disk`. `redact()` hides `'password' => '…'` too.
- Messages table: `how` column (rules, ai, standard); the page footer shows "Sahdev's checks (no AI)" or "Sahdev AI".
- `AccountProposals::DEFAULT_LEVELS`: `wp_url` is staff only until the owner sets it. `FixChat::card()` shows plain content
  lines as well as `[number, text]` pairs.

### Fix chat: hosting card, account kept, one request at a time, steps, Redo (6.9.58, 2026-12-09)

- **Session lock:** `AdminController::account_fixes` now calls `session_write_close()` after `check_token` for `fc_op` requests. Before, a turn held the PHP session for minutes, so the page's own 15 s poll (and every other admin page) waited, a proxy timed out, and the page said "No answer…".
- **One request per chat:** `tblsahdevcli_fix_chats` gains `busy_until`, `busy_what` (also `service_id`, `acct_json`, `acct_at`). `FixChat::claim()` is an atomic update (`busy_until < now`); send, apply, offer, undo, redo and `useAccount` refuse with `busy: true` while it is held, release in `finally`, and `ignore_user_abort(true)` lets the work finish when the browser stops waiting. `FixChat::BUSY_SECONDS` (300) frees a chat whose request died. `doing()` writes what the request does now; `fc_op=get` with `fc_lite=1` (and `FixChat::state($chat, true)`) answers only `busy`/`busy_what`. The page locks its box while busy, polls `fc_lite` every 3 s for progress, and on a dropped request waits (polls) for the answer instead of giving up.
- **Account kept per chat:** `FixChat::ACCOUNT_SECONDS` (6 h). `AccountGateway::cacheOf()` keeps service, server, cPanel user, home folder, DomainInfo record, other copies and DNS facts; never server passwords or keys. `fromCache()` reads the service again with `byService()` and requires the same server and user; `remember()` puts it in the turn's `$memo`, so `resolve()` asks cPanel nothing. Another site, an expired cache, "Use this account" or "find the account again" search anew. Tool reads stay live.
- **Where the site is hosted:** `AccountGateway::lookup()` asks public DNS over HTTPS (1.1.1.1, then 8.8.8.8, by IP, 3 s) before the WHMCS server's resolver; `dnsFacts()` gives A, NS (walking up to the zone) and the source. Seams: `$dns`, `$ns`, `$doh`. `FixChat::siteCard()` is a `type: 'site'` card on each answer: DNS A, name servers, the account in use and every copy (`on_dns`, client, service, `ip`). `AccountGateway::$prefer` (a service id) makes `resolve()` ask and pick that account; `FixChat::useAccount()` sets the chat's `service_id` (only an account the newest site card names). Fix cards carry `do.service_id`; `seed()` sets `$prefer` and the memo for apply and offer. A copy the DNS does not point to gets no "Ask the customer".
- **Site checks pinned:** `AccountTransaction::pin(host, ip)` / `ipOf()` (dedicated IP, else server IP); `probe()` uses `CURLOPT_RESOLVE` for the host and `www.`, so checks reach the account's server even when the WHMCS server cannot resolve the name. `resolve()`, `fromCache()` and `account()` pin.
- **Redo:** `tblsahdevcli_account_ops` gains `after_state` (sealed) and `redo_of`. `run()` saves the changed version; `close()` drops it except for kept/stuck rows and undone rows inside `undo_until`; cron drops it at `undo_until`. `AccountTransaction::redo()` / `redoAs()` re-run an undone change from `after_state` (expect = `before_hash`, label "Again: …", `redo_of`), once, only within the hours, only on the same service and user. `entry()` adds `can_redo`, `redone_as`, `redo_of`, `record_only`. `FixChat::redo()`, op `redo`, mobile `mobile_change_redo`.
- **Steps:** `FixChat::steps()` orders fix cards by `STEP_ORDER` (database fixes before the start page) and numbers them (`step`, `steps`) when there are several. Apply refuses while an earlier step of the same message is `new`; `skip()` (op `skip`, mobile `mobile_fix_skip`) marks one `skipped`. "Fix all in order" in the page applies them one by one and stops at the first failure. After an apply Sahdev probes again; while the site still shows no page it surveys again and offers only fixes not already waiting as steps.
- **AI context:** `FixAgent::reply()` probes the site first (pinned) and `brief()` gets the hosting facts, the DNS-versus-server check, this chat's changes with their state now (`FixChat::changesText()`), and a symptom-to-read guide; the model ends with `Next: a | b`, which `FixAgent::nextLine()` turns into chips.
- **Chips:** each answer carries a `type: 'chips'` card (the AI's items, then fixed ones). The page shows the newest set; a click toggles the text into the message box so several combine. The app ignores `site` and `chips` cards until it renders them.
- **Changes in this chat:** `FixChat::chatChanges()` (every `op_id` in the chat's cards, read live from the journal) feeds `state()['changes']` on `get` and a panel at the top of the page.
- **Also:** `AccountProposals::places()` lists the newest 5 closed tickets after the open ones (`closed: true`); `AccountFixes::missingIndex()` finds an extensionless `index` by sniffing its first bytes (`<?php`/`<?=` → index.php, `<!doctype html`/`<html` → index.html) and lists files only (`AccountGateway::listNames($data, true)`).
- **Mobile:** `mobile_change_redo`, `mobile_fix_skip`, `mobile_fix_use` (POST, `PERM_SETTINGS_MANAGE`); `mobile_fix_chat_get` returns `busy`, `busy_what`, `service_id`, `changes`.

### Ask the customer window, start page fix, slow DNS (6.9.57, 2026-12-09)

- **Start page fix** (`AccountFixes` kind `index`, registered in `AccountProposals::KINDS`): `AccountFixes::missingIndex()` lists the docroot; with no start page (`AccountOps::START_PAGES`) and exactly one renamed copy (`RENAMED_INDEX`, e.g. `index.php.bak`) it offers to copy it to `index.<ext>`; a WordPress docroot with no copy gets WordPress's own start page (`WP_INDEX`). Offered only for `/` when the site answers 403 or 404.
- **Creating a file:** `AccountTransaction` change targets may set `create` for the names in `CREATABLE` only. The before state is `ABSENT` when the listing shows no such file; undo deletes the added file through `Fileman::delete_file`, allowed by `AccountGateway::change()` only for the path in `AccountGateway::$deleting`. `delete_file` is not proven live yet: if the panel refuses it, the undo is marked stuck for a person.
- **Slow DNS:** in `AccountGateway::resolve()` the public DNS wait no longer counts against the time for asking cPanel (the stop time moves by the wait, only when time was left before it), and `dnsAddress()` caches per request. Before, a slow resolver used the whole budget and no account was asked ("asked (0)").
- **Ask the customer:** `FixChatPage` op `places` / app action `mobile_fix_places` (read, Site fixes right) return `FixChat::places()`: the site's client, their tickets not Closed and live chats active or taken over (`AccountProposals::places()`), the bound ticket and live chat, and the departments. `fc_op=offer` (and `mobile_fix_offer`) take `fc_where` (ticket), `fc_live` (live chat code or link, or `client`), `fc_new_ticket` + `fc_dept`, `fc_no_chat`. With nothing chosen and nothing bound, `AccountProposals::openTicket()` opens a ticket (`OpenTicket`, admin) and `clientChat()` picks the client's newest open live chat or starts one. The fix chat remembers the live chat in the new column `tblsahdevcli_fix_chats.livechat_uuid`.
- `AccountProposals::findTicket()` accepts `#ABC-123`, `ABC-123`, the numeric id and ticket links; `findChat()` accepts `chat_` + 32 hex (real live chat codes; before only UUIDs matched, so client chat fix offers failed) and UUIDs, alone or inside a link. A proposal can have a ticket and a live chat; `tell()` posts to both, with chat wording for the chat. `offer()` keeps `db`, `user`, `file`, `from` in the input (a customer's approval of `wp_db` and `index` failed before).
- `FixChatPage` uses one `<dialog class="sdv-fc-modal">` for Apply, Undo and Ask the customer; no `prompt()`/`confirm()`.

### Fix chat page laid out like the live chat (6.9.51, 2026-12-09)

- `lib/FixChatPage.php` `render()`/`assets()` only; the `fc_op` JSON contract is unchanged. Bubbles (admin right, Sahdev left, notes centred), avatars, relative times, a typing row whose text steps through what Sahdev is doing, suggestion chips (`data-fc="chip"`), a composer (Enter sends, Shift+Enter new line, auto-grow), and a 15 s poll with `fc_after` so changes from the app, Cloud or the customer appear.
- The page's own Markdown renderer handles paragraphs, headings, `-`/`1.` lists, inline code and fenced code, escaping first. A trailing "Read on the server: a, b." line becomes tags.
- Colours come from the admin theme variables (`--sdv-border`, `--sdv-bg-surface`, `--sdv-bg-nested`, `--sdv-accent`, `--sdv-link`) with fallbacks; CSS is scoped under `.sdv-fc`.

### Customer AI assistant in the client area (6.9.94, 2026-12-15)

- Page `index.php?m=sahdevcloud&page=ai` (`sahdevcloud_clientarea` routes it before the `action` → ajax.php branch). `lib/ClientAiPage.php` renders a shell plus `#sdai-boot` JSON; `ui/client-ai.js` + `ui/client-ai.css` (scoped `.sdai`, light/dark, accent from `client_ai_accent` or the live chat colour) draw it. Calls: POST `ai_op` = list, open, poll, send, manage (rename/archive/unarchive/delete), service, step, ticket; client area CSRF token; `AccountProposals::who()` for the user; every chat lookup is by uuid **and** client id.
- `lib/ClientAi.php`: settings (`client_ai_*` columns in `tblsahdevcli_settings`, synced with Cloud like every setting; off by default), who may use it (`refusal`: all / active service or domain / products), services and the MCP gate (`mcpServer`: on in MCP connectors and ticked under "Servers it may work on"; staff roles do not apply), tables `tblsahdevcli_client_ai_chats` / `_messages` (roles user, assistant, activity, note) / `_usage` (per client per day), limits (`overLimit`), one answer per chat and per client (`claim`/`release`, 240 s), steps (`step`: PIN via `ClientAccess::check`, owner/ACL via `AccountProposals::may`, order, daily change limit, run through `McpTools::run('client_ai', mcp_call)` and `AccountTransaction::recordMcp` with source `client`, via `client_ai`), "Ask a person" (`ticket`, one per chat), staff lists and `purge()` (AfterCronJob, keep days).
- `lib/ClientAgent.php`: the loop. Rounds go to Cloud `agent/client/step` (customer prompt, `client_ai` AI limits, route `client_ai` else Copilot/MCP model). Tools: `my_account` (this client's services, domains, unpaid invoices, open tickets), `check_website` (own domains only, private addresses refused, pinned to the checked IP), and McpTools' pair with `ctx['client']` (own accounts only, no portal logins, changes proposed, `client_ai_blocked` patterns). Each tool use is an `activity` row written as it happens (the page polls during `send`, which closes the PHP session first). Results through `FixAgent::redact`. Seams `$model`, `$probe`.
- Projects: `tblsahdevcli_client_ai_projects` (name, group `grp`, service, instructions; 50 per client), chats `project_id` and `pinned`; ops `project_save`, `project_delete` (chats stay), manage `move`/`pin`/`unpin`. A new chat in a project takes its account; `ClientAgent::projectText` adds the project and its notes to the context. Sidebar: Your hosting (picks the account), Projects by group, chats (pinned first; project chats only inside their project).
- `lib/ClientAiAdminPage.php`: Workspace > Customer AI Assistant: Settings (settings right), Chats (all clients, deleted too; `&client=` filter), Usage this month. 6.9.95: `mayRead()` (live chat or settings right) opens Chats and Usage read-only; `clientPanel()` on the client Summary (hook AdminAreaClientSummaryPage). The client page empties the client area sidebars (hooks) and `fit()` in client-ai.js lifts the theme container caps (class `sdai-unbound`) and sizes the app to the window. Test: `scratch/test_client_ai.php` (SQLite).

### Fix chat AI and the moved-database fixes (6.9.48, 2026-12-09)

- `lib/FixAgent.php`: staff fix chat messages (admin page and app) go to Cloud's `agent/copilot/step` (`ChatService::cloudCopilot`, now public) with the last 12 chat messages and a brief. Read-only tools run here on the resolved account: `look`, `check_site`, `databases`, `error_log`, `list_files`, `read_file` (only .htaccess, .user.ini, php.ini, error_log, robots.txt, *.log), `find_fixes` (survey offers become the cards). 6 rounds, 10 tool calls, 150 s; tool output through `FixAgent::redact`. No Cloud or an AI error: `FixChat::turn` gives the standard look with a note. Test seam `FixAgent::$model`.
- `AccountOps::wpDb()` (shared by the look, the fixes and the agent): wp-config DB_NAME/DB_USER/DB_HOST against `Mysql::list_databases`, the copy after cPanel's `<account>_` prefix, `own_user` (rights on that one database only). `AccountOps::wpPassword()` reads DB_PASSWORD only for `AccountGateway::act`.
- Fixes: `wp_db` (file change of wp-config.php, both names exactly once, undo 48 h, `AccountFixes::wpDbAfter`) and `db_password` (one-way `Mysql::set_password` to wp-config's password; offered only when the names are right, the probe shows "Error establishing a database connection" (`probe()['db_error']`), and the user has rights on that database only; the password is read at run time and sent only in the POST body).
- `FixChat::apply()` probes the site after a kept change and, while it still errors, adds the next survey offers as cards.
- Proven live by hand on a customer site, 2026-12-09: see `docs/playbooks/moved-wordpress-database.md`.

### Fix chat and one change record for every surface (6.9.47, 2026-12-09)

- `lib/FixChat.php`: one engine. `send()`/`turn()` find the site (`DiagnosticWorkflow::entities`), the account (`AccountGateway::resolve`), run `AccountOps::bundle` looks and `AccountFixes::survey`, and answer in plain text from that evidence (no AI call) with fix cards from the survey's offers. `apply()` (staff, no PIN, `AccountProposals::adminActor` = "admin First Last (#id)"), `offer()` (to the ticket or chat, `AccountProposals::offer`), `undo()` (`AccountTransaction::undoAs`). Tables `tblsahdevcli_fix_chats`, `tblsahdevcli_fix_chat_messages` (SchemaManager). A card's fix details (`do`) never leave WHMCS.
- Admin: Site fixes page = `FixChatPage` (POST `fc_op` get/send/apply/offer/undo with the admin token, `AdminController::account_fixes`, same right as before). The form stays under "Look without chat".
- Client live chat: `ChatService` calls `FixChat::later()` after a reply whose diagnostic ran the account look; after the reply is sent, `clientCards()` offers at most 2 safe-list fixes of levels pin/pin_staff for the client's own site (`ClientAccess::aiAllowed`), as `action_card_json` cards. New client action `client_chat_fix` (ajax.php: POST, same host as the WHMCS SystemURL by Origin/Referer, rate limit 10/min, the card's nonce, `AccountProposals::who()`, the PIN through `AccountProposals::approve(..., 'chat')`). Undo from the receipt card: `askUndo()` with the chat, then the PIN.
- One record: `tblsahdevcli_account_ops` gains `via` and `undone_by`. `AccountTransaction::entries()`/`entry()`/`undoAs()`; `VIA` names the surface. Undo elsewhere writes into the originating fix chat (`FixChat::changed`) and tells the customer (`AccountProposals::undoneByStaff`). Push `event_type` `account_change` (kind `account_changes`).
- App: `mobile_fix_chat_send`, `mobile_fix_chat_get`, `mobile_fix_apply`, `mobile_fix_offer`, `mobile_changes`, `mobile_change_undo` (`FixChat::mobile`; `MobileAccess::RULES`: Sahdev settings right, writes POST).
- Cloud: console gateway actions `changes_list` and `change_undo` (undo only as the WHMCS admin with the Cloud user's email; recorded "Cloud: name as admin ...").
- `AccountGateway::resolve()`: candidates of the client (or, for staff, of the owners of the domain), those on the server the public DNS A record points to first; for staff, WHM `getdomainowner` on that server finds an account of another client. `othersText()` names the other copies. `byDomain()` uses it; `serviceByDomain()` keeps the old first-row pick for "Test this server".
- Tests: `scratch/test_account_transaction.php` §26 (moved site, client scope, admin apply and name, ticket note, app list, Cloud undo refused/allowed, app rules, client card nonce, other client, wrong PIN, PIN not stored). Not proven live: `getdomainowner` on the owner's WHM, the widget cards in a real theme.

### Root helpers: install, update and remove the lane C helper from WHMCS (6.9.43, 2026-12-09)

- `lib/HelperInstaller.php`, Diagnostic Tools table "Root helpers" (`DiagnosticSettings::renderHelpers`), POST `helper_manage=<what>:<server id>` (`AdminController`, same permission as the server test; the root password and key are unset from `$_POST` after the call). `<what>`: `check`, `check_remove`, `install`, `remove_root`, `update`, `remove`, `auto_on`, `auto_off`.
- Install: `check()` connects with phpseclib (`AccountShell::load()`, now public), shows the host key fingerprint and refuses one that differs from `SERVERS.ssh_hostkey` (lane B) or the last install's `helper_hostkey`. `install()` needs the checked key's sha256 back, logs in as root with the password or a private key (`PublicKeyLoader`, optional passphrase), SFTPs `Helper`, `Helper.conf`, `SahdevHelper.pm`, `install.sh` and a new `owner.key` (32 random bytes, hex) to `/root/.sahdev-helper-<random>`, runs `bash install.sh` (which installs `owner.key` 0600 in `/var/cpanel/sahdev-helper/`), removes the folder. The owner key is kept with WHMCS `encrypt()` in `helper_owner_key`. Credentials are never stored, logged or traced. Commands are quoted with `AccountShell::quote()` (now public), never `escapeshellarg` (Windows quoting).
- Only a release-signed helper is sent: `server-helper/helper-manifest.txt` = base64url(JSON `{kind:"helper", version, files:{name: sha256}}`) . base64url(Ed25519), made by `scripts/sign_helper.php` in `release.yml` before packaging (gitignored; a source checkout has none, so Install and Update are off there). `HelperInstaller::manifest()` checks it with `LicenseGuard::signedPayload()` and `ConnectorUpdater::releaseKey()`, the version against `AccountHelper::VERSION` and each file's sha256.
- Helper 1.1.0 (`server-helper/Helper`): new actions `UPDATE` and `UNINSTALL` (`AccountGateway::HELPER_CHANGES`, POST). `UPDATE` checks the manifest's Ed25519 signature with the release key pinned in the helper (`$RELEASE_KEY`, pure-Perl verify with Math::BigInt, GMP when present, about 0.75 s without), `kind` = helper, a strictly newer version, each file's sha256 (gzip + base64, at most 1 MB), `perl -c` of the new Helper and module, then writes `*.sahdev-new` (O_EXCL|O_NOFOLLOW) and renames. `UNINSTALL` takes `nonce.exp.hmac` = HMAC-SHA256(owner key, `uninstall:nonce:exp`), exp within the next hour, nonce above the last one used (`owner.nonce`); without `owner.key` it refuses ("installed by hand"). `ABOUT` adds `owner` (0/1); the connector treats its presence as "can update itself".
- `update()` goes through the account of the last "Test the root helper" (`helper_domain`, saved by `AccountHelper::selfTest()` once the helper answered), checks ABOUT before and after (new version and both files' sha256). `cron()` (from `IncidentDetectionService`, after `AccountTransaction::cron()`): servers with `helper_auto` = 1, a known domain, a version below `AccountHelper::VERSION` and no try in the last 24 h. `remove()` sends the order; `removeAsRoot()` runs `uninstall.sh` over SSH.
- New columns on `tblsahdevcli_account_servers` (in `AccountHelper::ensureSchema()`): `helper_owner_key`, `helper_hostkey`, `helper_installed_at`, `helper_installed_by`, `helper_domain`, `helper_auto` (default 1), `helper_update_at`, `helper_update_note`.
- Tests: `scratch/test_root_helper.pl` 128 checks (RFC 8032 vector, sodium-made signatures and tampering, UPDATE refusals and the rename, UNINSTALL HMAC, expiry, replay, fence); manifests signed with a throwaway key, never the release key. `scratch/test_account_transaction.php` §25 with a fake root SSH server (`FakeRootSsh`) and a key made per run (`SAHDEV_RELEASE_PUBLIC_KEY`). `scratch/test_release_package.php` checks one helper version in all three places and the same release key in the helper. Not proven live: root SSH from the live WHMCS, phpseclib SFTP as root, the size of an UPDATE call through UAPI and AdminBin, Math::BigInt speed on cPanel's Perl.

### Hosting Access & PIN: the standing customer PIN (6.9.41, 2026-12-09)

- Replaces the one-time PIN per proposal (6.9.37) with one PIN per allowed client-area user. `AccountProposals::issue()` is gone; `approve(array $who, string $pin, string $via, int $id)` checks the user's standing PIN (wrong count and cooldown from `ClientPin`, unchanged). `openIn()` finds the one offered change in a ticket or chat (-1 when several wait). The `pin_hash` column stays, unused. The `pin_delivery` policy key is dropped (levels only).
- `lib/ClientAccess.php`, tables (created in `ensureSchema()`, called from `SchemaManager` and the client page):
  - `tblsahdevcli_client_pins` (client_id, user_id, pin_enc = WHMCS `encrypt()`, pin_lookup = `ClientPin::hash(0,0,pin)` **unique across all clients**, show_mode `code`|`always`, seen); unique (client_id, user_id).
  - `tblsahdevcli_client_codes`: one emailed code per user (HMAC only, 10 min, 3 tries, at most 6 an hour via `ClientPin::mayIssue`).
  - `tblsahdevcli_client_consent` (client_id, ai_hosting default 1).
- A right code opens the page for 15 min in `$_SESSION['sahdev_access']`; needed for the first view, a new PIN, the show mode, the access list and the AI consent. In mode `always` the PIN is shown without a code after it was seen once.
- WHMCS `SendEmail` cannot reach a sub-user, so a sub-user's code goes to the client account's email and names the user.
- Emailed ticket reply with a PIN: masked, refused, and `ClientAccess::replace()` gives that user a new PIN. Saving the access list calls `prune()`, which deletes PINs of users no longer allowed.
- `AccountOps::bundle()` returns no looks when `ClientAccess::aiAllowed($clientId)` is false.
- Client page `index.php?m=sahdevcloud&page=access` (`AccountProposalsPage::accessPage`); menu item under Support via `ClientAreaPrimaryNavbar` (own top item when a theme has no Support menu). Markup carries both Bootstrap 4 and 3 classes (`card panel panel-default`) for Six, Twenty-One and Lagom 2; CSS scoped under `.sahdev-access`.
- Tests: `scratch/test_account_transaction.php` §22 (302 checks); the fake schema now applies unique indexes.

### Lane C: the root helper (6.9.40, 2026-12-09)

- `server-helper/` ships in the zip (added to `INCLUDE_DIRS`, `.htaccess` denies web requests, LF line ends forced by `.gitattributes`). The owner copies it to a cPanel server and runs `bash install.sh` as root; `uninstall.sh` removes it. It installs cPanel's documented AdminBin "Call" pair: `/usr/local/cpanel/bin/admin/Sahdev/Helper` (root:root 0700, `Cpanel::AdminBin::Script::Call`, `Helper.conf` `mode=full`) and the UAPI module `/usr/local/cpanel/Cpanel/API/SahdevHelper.pm` (0644, runs as the account). WHMCS reaches it through lane A (`AccountGateway::helper()` → `uapi_cpanel` as the account, module `SahdevHelper`); no new port, key or login.
- Closed list: reads `about logs mail procs limits owners` (`AccountGateway::HELPER_READS`), changes `handback restore stop selftest` (`HELPER_CHANGES`). Every call carries `user=<cPanel username>`; the UAPI module refuses unless it equals `$Cpanel::user`, and the root side refuses unless it equals `get_caller_username()`, is a real cPanel user (`/var/cpanel/users/<user>`), not root, with a non-zero uid and a home it owns.
- Paths are relative to the home, inside the account's web folders only (public_html plus each owned domain's `documentroot` from `/var/cpanel/userdata`). Opened with `O_NOFOLLOW|O_NONBLOCK`, files must have one link, the real path from `/proc/self/fd/N` must be inside a web folder, and owners change through the handle (`fchown`). `handback` only takes entries of root or nobody without setuid/setgid and gives them to the account; it writes a root-only record first (`/var/cpanel/sahdev-helper/<user>.json`, flock, 48 h). `restore` only puts back an owner from that record (same path, device, inode and inode generation, since ext4 reuses a deleted file's inode number at once), so nothing can be given to root otherwise. `stop` needs pid plus start time (`/proc/<pid>/stat` field 22), every uid of the process equal to the account's; TERM, KILL after 3 s. `logs` keeps error log lines naming the home, `APVH_<domain>` or `[hostname "<domain>"]` (ModSecurity counted); `mail` keeps `exim_mainlog` lines with `U=<user>` or `@<domain>`; `limits` runs `lveinfo` (list form, timeout, 64 KB cap). `about` returns the version and sha256 of both installed files.
- WHMCS: `lib/AccountHelper.php` (`ready()`, `shipped()`, `ownerGet/ownerPut`, `stop()`, `looks()`, `selfTest()`); new change kind `owner` (value `user:group`, undo via `restore`) and one-way action `proc_stop` (target pid, value start), both lane `c` in `tblsahdevcli_account_ops` and refused unless the server passed "Test the root helper" (Diagnostic Tools, POST `account_helper_test`, same permission as the server test; 10 steps: about with the shipped hashes, another username refused, procs, logs, selftest make, a journaled `owner` give-back, undo, clean). New columns on `tblsahdevcli_account_servers`: `helper_passed`, `helper_version`, `helper_tested_at`, `helper_detail`. Site Fixes "Look with the root helper" (`af_op=helper`) lists owners with Apply and processes with Stop, both offerable to the customer (`AccountProposals::KINDS` `owner`, `proc_stop`).
- Hybrid servers: a server that did not pass "Test the root helper" (reseller-only WHM access, nothing installed) refuses every lane C call with `AccountHelper::disabled()`: "The <WHMCS CompanyName> team has disabled this feature on this server." It never says why. Site Fixes "Look with the root helper" then sends nothing to the helper and runs the lane A survey instead.
- Left out of the plan on purpose: `PERMS` (lane B does permissions once files are the account's), `MODSEC` (inside `logs`), `VERSION` renamed `about` (a Perl `VERSION` method would shadow `UNIVERSAL::VERSION`).
- Tests: `scratch/test_root_helper.pl` (93 checks, runs as root on Linux with stubs in `scratch/perl-stubs`; CI job step "Root helper"): fence, symlinks at the end and in the middle, hard links, setuid, other users, `..`, absolute paths, the record's expiry and damage, stopping a process of the user only. `scratch/test_account_transaction.php` §24 with a fake helper on the fake WHM. Not proven live: the AdminBin call and custom UAPI module on a real cPanel, `lveinfo` flags, the log formats; the owner installs it on a test server and runs "Test the root helper".

### Lane B: SSH as the customer's own user (6.9.38, 2026-12-09)

- `lib/AccountShell.php`: per request an Ed25519 key made in memory (phpseclib 3.0.59 + paragonie/constant_time_encoding 2.8.2, both MIT, pure PHP, shipped unchanged in `lib/vendor/` with their own autoloader; `lib/vendor/.htaccess` refuses web requests). Its public line goes first in `~/.ssh/authorized_keys`, written through lane A (`Fileman::list_files` decides whether the folder and file exist; a failed read never leads to a write; the file is read back byte for byte), with `from="<address>",no-port-forwarding,no-agent-forwarding,no-X11-forwarding,no-pty` and the comment `sahdev-<row>-<expiry>`. Taken out at the end of the request (`closeAll()`, also on shutdown, after `AccountTransaction::run/undo/resolve` of a `mode` change and at the end of `AccountTransaction::cron`); table `tblsahdevcli_account_keys` (status adding/added/removed/left/gave_up) lets `AccountShell::sweep()` take out lines older than 15 minutes, giving up after a day with a ModuleLogger warning. Lock `account-keys:<server>:<user>` around each read-modify-write of the keys file.
- Only `LOOKS` runs (id, printenv SSH_CONNECTION, php/node/npm -v, npm ls, ls -la, du, tail of a file, stat, find of group/other-writable entries, read-only `wp ... --skip-plugins --skip-themes`), plus `chmod` for the one change. Every word single-quoted, framed as `cd '<dir>' && LC_ALL=C timeout -k 2 10 ... 2>&1`, dir inside the home folder, at most 64 KB kept, `CaseTimeline::redact` on the output. Calls go into `ServerTelemetryService::$trace`.
- Server trust: `AccountGateway::shell()` (WHM `accountsummary`) refuses noshell/nologin/false shells; "Test the customer's shell" (Diagnostic Tools, POST `account_shell_test`, same permission as the server test) learns the WHMCS outgoing address from `SSH_CONNECTION` with a first key without `from=`, keeps the server's SSH host key (trust on first use; a different key later is refused unless the box "changed on purpose" is ticked on a new test) and the port. New columns on `tblsahdevcli_account_servers`: `ssh_passed`, `ssh_port`, `ssh_from`, `ssh_hostkey`, `ssh_tested_at`, `ssh_detail`. `AccountShell::ready()` needs both tests passed.
- New change kind `mode` (lane `b` in `tblsahdevcli_account_ops`): `AccountTransaction::read/write` call `AccountShell::modeGet/modePut` (`stat -c '%a %F'`; links refused; a folder always keeps owner read and open; values `[0-7]{3}` only, so setuid/setgid/sticky are never set or saved). `AccountFixes::plan('mode')` offers only folders → 755 and files → 644 (755 when owner-executable), and only for group/other-writable entries; Site Fixes "Look with the customer's shell" (`af_op=shell`) lists them with Apply and Ask the customer (`AccountProposals::KINDS['mode']`, PIN like every other kind).
- Tests: `scratch/test_account_transaction.php` §23 with a fake SSH server (`FakeSsh`: logs in only with a line in the fake `authorized_keys`, checks `from=` and `no-pty`, parses commands as a shell would). Proven against a real OpenSSH (our Cloud server): host key fingerprint matches `ssh-keygen -lf`, unknown key refused, `timeout` exit 124, a quote in a name stays one word. Not proven live on a cPanel server yet: the owner runs "Test the customer's shell" on a test account.

### Customer PIN: customers approve Site Fixes changes (6.9.37, 2026-12-09)

- Release 2 of "all three lanes with the customer PIN". Owner's design: client-area login is the first lock, a one-time 6-digit PIN the second; 3 wrong tries pause, email the owner and leave an admin record; a PIN in an emailed reply is refused; PINs masked in the ticket, never to the AI or Cloud; undo only within 48 hours, said before the change; other users approve only when the owner allows. PIN delivery is the owner's setting: email (default) or shown on the page.
- `lib/ClientPin.php`: `PATTERN`, `mask()`, `find()`, `make()` (random_int), `hash()` (HMAC-SHA256 of proposal id, user id and PIN; key made once, stored encrypted in `tblsahdevcli_account_settings`), `wrong()`/`lockedUntil()`/`clear()` (per client in `tblsahdevcli_rate_limits`, action `account_pin_wrong`: 3 wrong in 15 minutes pause for 15 minutes), `mayIssue()` (6 PINs an hour, action `account_pin_issue`).
- `lib/AccountProposals.php`: table `tblsahdevcli_account_proposals` (InnoDB; offer, PIN hash, approval, result, events), `tblsahdevcli_client_acl` (client_id, user_id, can_approve, can_undo), `tblsahdevcli_account_settings` (name/value: `policy` JSON with `pin_delivery` and `levels` per kind, `pin_key`). `offer()` (Site Fixes; ticket by its number, chat by its link; same checks as a staff click through `AccountFixes::plan()`, client must own the site, server must have passed the test; posts the offer as the staff member through `AddTicketReply`, or as a Sahdev message in the chat), `who()` (`WHMCS\Authentication\CurrentUser` + `tblusers_clients`; an admin logged in as the client is refused), `issue()` (`SendEmail` custom message to the client account, or returned for the page), `approve()`, `decline()`, `askUndo()`, `ticketReply()`, `chatPin()`, `soon()` (runs after the answer with `fastcgi_finish_request`), `run()` (claims the row, then `AccountFixes::apply` with `client_id`, `source` customer, `source_id` = proposal id, or `AccountTransaction::undo`), `cron()` (expires offers after 24 h; starts approved changes after 2 minutes; closes changes left running 15 minutes from their journal line), receipt in the ticket or chat plus a staff note with the steps.
- Levels per kind (`KINDS` incl. `undo`): `off` (also refuses staff apply), `staff`, `pin` (default), `pin_staff` (approved changes wait in "Customer approvals" for Start it now).
- Client area: `index.php?m=sahdevcloud&page=approve&id=N` and `&page=changes` (`lib/AccountProposalsPage.php`, template `templates/account.tpl`, `requirelogin`, forms post `sp_op` with `check_token('WHMCS.default')`).
- Hooks and glue: `TicketUserReply` priority 0 (masks the stored reply with `UpdateTicketReply`, direct update if the API refuses; voids a PIN that came without a client-area login), `ChatService::processClientMessage` (a message with `PIN:` is stored masked, answered by `chatPin()`, never sent to the AI), `CaseTimeline::redact()` masks PINs, `SchemaManager::ensureAll()`, cron in `IncidentDetectionService`. `AccountTransaction::recent()` takes a client id. Site Fixes: ticket/chat field, "Ask the customer", "Customer approvals", "Who may make each change" (`af_op` offer, run_proposal, withdraw, policy).
- Not proven live: WHMCS 8 `CurrentUser` in the ticket hook and the chat endpoint, `UpdateTicketReply` from a client request, `SendEmail` custom message, chat messages written by Sahdev showing in the widget poll, `fastcgi_finish_request` on the live host (the cron covers it).
- Tests: `scratch/test_account_transaction.php` section 22 (210 checks in all).

### Lane A one-way actions and batched reads (6.9.36, 2026-12-09)

- Release 1 of "all three lanes with the customer PIN" (owner's request 2026-12-09; plan: lane A rest, then PIN, then lane B, then lane C).
- `AccountGateway::CHANGES` gains `PassengerApps::enable_application`, `disable_application`, `ensure_deps`, `SSL::start_autossl_check`, `Mysql::repair_database`; `READ_ONLY` gains `Mysql::list_databases`. Parameters from cPanel's published pages (`name`; `type` + `app_path`; none; `name`). Not proven live.
- `AccountGateway::batch()`: several `READ_ONLY` reads in one `Batch::strict` request (`command-0`, `command-1` … as JSON `[module, function, {params}]`), timeout `BATCH_TIMEOUT` 6 s. A change can never ride in it. `AccountOps::prefetch()` runs it before the first read of the looks: quota, SSL, apps, folder listing, PHP versions, then the file information reads (the ones that fail most, last: cPanel stops at the first failure). The error log stays a request of its own. A refused batch is remembered for the request only (`shortcut:` comment); every read is then made alone. Seen live on 6.10.96: WHM answers the batch request (HTTP 200), but on an account where one batched read fails the whole answer was of no use and every read was sent again. So `batch()` now also takes the reads from a batch cPanel marks as failed (`send()` hands them over as `returned`, for `Batch` only), and "Try it" shows what the server said (`AccountGateway::$batchSaid`). Not proven live: that a failed batch carries its earlier reads, and a batch where every read succeeds.
- `AccountGateway::act()` and `AccountTransaction::act()` for `ONE_WAY` kinds `node_restart`, `node_deps`, `autossl`, `db_repair`: same guards as `run()` (server passed the test, address to check, lock, one unfinished change per account), journal line first with `one_way = 1`, no saved copy, new status `done`. Judged at once for restart and repair (settle, second look, worse → `stuck`); `STARTED` kinds (packages, AutoSSL) are judged by the cron recheck after 5 minutes (worse → `stuck`, never an undo). Interrupted one-way lines are closed from the site's answer.
- New setting kind `node_app` (app on/off) through `run()`, with undo.
- Table `tblsahdevcli_account_ops`: columns `lane` (a/b/c, default a) and `one_way` (default 0), added by `ensureSchema()` to existing tables.
- `AccountFixes`: offers `node_app`, `node_deps` (app's `stderr.log` says "Cannot find module"), `node_restart` (site answers 5xx or not at all while the app is on), `autossl` (no valid certificate), `db_repair` (a crashed table of one of the account's own databases in the error lines). `apply()` takes the app folder and the database from cPanel's lists, never from the form. Site Fixes marks these "This cannot be undone." and posts `af_target`.
- Tests: `scratch/test_account_ops.php` (115 checks), `scratch/test_account_transaction.php` (177 checks).

### The 403 check and LiteSpeed's "Auto Index is disabled" line (6.9.35, 2026-12-08)

- From the owner's first full "Try it" (6.9.34 on the live LiteSpeed + cPanel server: all 11 reads answered, 11 s, so about 1 s per read there). The site had answered 403 that morning, and its log showed `Auto Index is disabled for [<document root>/], access denied` (70 times), not the `Index file is not available in [...]` line that `AccountOps::refused()` knew. Both mean: a folder was asked for, it has no start page, and listing is off.
- `refused()`: `$logged` matches either line for the document root itself. The same line about a subfolder does not count.
- A log line that says "no start page" while a start page is in the folder is no longer a cause. The lines carry no time zone and can be older than the page (the live case: the page was put back hours after the lines). It is now a finding that says so; the "did not find why" finding still follows, and the start page's permissions are still checked.
- Measured, not acted on: at 1 s per read the 8 s budget of a ticket ends the list early on such a server. Several reads in one request (`Batch/strict`, left out of phase 1) is the remedy.
- No table, setting, permission, AJAX action or Cloud call changed.
- Tests: `scratch/test_account_ops.php` (109 checks).

### A slow error log read costs only itself (6.9.34, 2026-12-08)

- From the owner's first "Try it" on 6.9.33 (the same LiteSpeed + cPanel server): `Stats::get_site_errors` got no answer within `AccountGateway::CALL_TIMEOUT` (5 s). `AccountOps::read()` took that for a dead server and set the stop time to 0, so 8 of 10 looks were listed as "not run, time budget used" after 6.6 s of a 25 s budget.
- `read()`: a read with stage `whm` (no answer) is counted in `$ctx['silent']`. Only the second one ends the looks, and the reads skipped after it say "not run, the server stopped answering".
- `AccountOps::LOOKS` order for `web` is now `siteAnswer`, `htaccess`, `siteFolder`, `phpErrorLog`, `siteErrors`, `php`, `nodeApps`, `quota` (`all` adds `ssl` before `quota`). The quick file reads come before the error log, so in the 8 s ticket budget a slow log costs the log only. This replaces the order named in the 6.9.33 section below.
- `AccountOps::ERROR_LINES = 300` (cPanel's own number) replaces 500 in `siteErrors()` and `AccountFixes::survey()`. Not proven: that the number of lines is what made the read slow. The read answered with 300 in the first live run (6.9.26) and not with 500 in this one, at another time of day. The call list under "Try it" shows each read's milliseconds.
- Later (6.10.96 and 6.10.99, the same server and account): the read with 300 lines got no answer in 5 s, twice, while every other read took about 1 s. Cause not known (cPanel does not publish how it reads the log). Two changes: `ERROR_LINES = 100` (the looks show ten distinct lines of the last day; the fix chat uses 25), and the read may take `AccountGateway::LOG_TIMEOUT` 12 s when the caller has more than 15 s left (`AccountGateway::logSeconds($stop)`, passed as `uapi()`'s `$seconds`): "Try it", the Site Fixes survey and the fix chat, never a ticket's 8 s. `ServerTelemetryService::curlGet()` now takes a caller's own give-up time over the 7 s cap. Not proven live: that either change gets an answer.
- No table, setting, permission, AJAX action or Cloud call changed.
- Tests: `scratch/test_account_ops.php` (106 checks: one silent read, two silent reads, the order, the line count).

### Account looks explain a site that answers 403 (6.9.33, 2026-12-08)

- From the first live run of the looks (owner's test account on a LiteSpeed + cPanel server, a real ticket: the site answers 403). The 6.9.26 looks could not explain it: they never asked the site, never listed the site folder, could not read `.htaccess`, and showed the oldest error lines of another site. "Test this server" (6.9.27) passed all 7 steps on that server the same day, so the POST transport and the exact-bytes round trip are proven live.
- `AccountOps::LOOKS` order for `web`: `siteAnswer`, `siteErrors`, `htaccess`, `siteFolder`, `phpErrorLog`, `php`, `nodeApps`, `quota` (`all` adds `ssl`). The time budget may end the list early, so the looks a 403 needs come first.
- `siteAnswer()`: one request to `http://<host>/` through `AccountTransaction::probe($url, $seconds)` (redirects followed, at most 4 s; skipped when fewer than 5 s of the budget are left, so a site that hangs cannot use up the reads). It sets `$ctx['code']`. The name's addresses (`gethostbynamel`, test seam `AccountOps::$dns`) are compared with `ip` from `DomainInfo::single_domain_data`: `$ctx['points']` is `here`, `elsewhere` (a proxy or another host answers first) or empty (private address behind NAT, or no address). `shortcut:` a proxy is not asked around.
- `siteFolder()` runs for code 403 or 404 (always in "Try it"): `Fileman::get_file_information` of the document root (permissions from `nicemode`) and `Fileman::list_files` (new on `AccountGateway::READ_ONLY`), both with `show_hidden=1`; the answer may be `{dirs, files}` or one list, and an answer in an unknown form is "not read", never "empty folder". Start page: the last top-level `DirectoryIndex` of `.htaccess` (a name with a folder in it counts as present), else `START_PAGES`, else any `index.*`, `default.*`, `home.*` (the server's own list cannot be read from inside the account). Names are case-sensitive.
- `refused()` runs only when the code is 403 and returns how many causes it found; each is a finding: folder permissions (owner without r-x, or neither group nor others may enter), no start page (names the page that is there under another name or with a capital letter), LiteSpeed's own line `Index file is not available in [<docroot>/]`, a start page the web server cannot read (a PHP page needs only its owner's read bit), and top-level `.htaccess` rules that refuse everybody: `Deny from all`, `Require all denied`, `Require ip|host` without `Require all granted`, `Order allow,deny` without `Allow from all`, a `RewriteRule` with `[F]` that has no `RewriteCond` and whose pattern matches the empty path (the home page). `topLevel()` skips comments and everything inside a section except `IfModule`/`IfDefine`/`IfVersion`. Rules that refuse some visitors only (`Deny from <address>`, `Require not`, a conditional `[F]`) give one finding and do **not** count as the cause. `shortcut:` only the document root's own `.htaccess` is read.
- No cause, and none of the rule groups `denied`, `htaccess`, `permissions` matched a log line: the finding "Sahdev did not find why the site answers 403", with what was checked and normal, and where a technician looks next (the server's own rules, or the machine in front when `points` is `elsewhere`). The reply must never name a cause nobody saw. A cause found while `points` is `elsewhere` gets the reservation that it counts only when that machine passes visitors on.
- Fixes from the live run: `file()` sends `show_hidden=1` (cPanel refuses every dot file without it); `answered()` takes a read off the "not read" list when cPanel's words are an answer (a file that "is not available", no `multiphp` feature on the package; the PHP look then says the package has no PHP version chooser); `ofSite()` keeps the error lines whose `#APVH_<name>` is the site's address or its `servername` (an addon domain's lines carry that one), since LiteSpeed returns the lines of every site of the account, and `AccountFixes::survey()` uses it for its offers too; `fold()` strips LiteSpeed's line prefix (time, level kept, process, visitor address and site), orders lines without a cPanel time by the time in the line, shows that time as "server time", and drops such a line only when it is older than a day plus `ZONE_SLACK` (the time has no zone). `get_site_errors` is asked for 500 lines.
- `AccountTransaction::probe()` got the `$seconds` parameter and names itself `Mozilla/5.0 (compatible; Sahdev-ChangeCheck/1.0)`: a bare name is refused by many no-bots rules, which would read as a broken site.
- No change is made by any of this: no table, setting, permission, AJAX action or Cloud call added. Not yet: a fix for permissions (cPanel's account functions have no chmod), switching off a deny line, asking the account's own address directly when a proxy is in front.
- Tests: `scratch/test_account_ops.php` (104 checks; sections 10 to 14 are new, and the fake server now answers like the real one for dot files and missing files), `scratch/test_diagnostic_workflow.php` (the site and DNS are played).

### Server check history, incident evidence, status page follows incidents (6.9.32, 2026-12-08)

- Owner (after the status page showed Arjun IND down 19:04 to 19:20 IST with nothing in WHMCS): "For all incidents reported as such shold show in incident than why it didn't, also share logs that confirmed the incidient. we need history and all to be made available to admins!"
- Cause: `StatusPageSync::components()` took `IncidentServersPage::summary()`, which called any unreachable poll "Offline" (`major_outage`) at once, while `MonitorEngine` opens an incident only after the reachability rule's minutes (default 10), measured between polls. With 15-minute polls one failed poll could never open one, and the next good poll overwrote the telemetry row, so WHMCS kept nothing.
- `summary($servers, true)` (status page only) now says Offline only when the stored `reachable` check is alerted (an incident is open; `status_page_skip` honoured). `checkLevels()` now selects `kind` and returns `down`. The admin pages still show Offline at once.
- New table `tblsahdevcli_server_check_log` (`ServerCheckLog`, InnoDB, 90 days, pruned 2000 rows per poll run): server, check key/kind/name, event (problem, failed, warning, incident, recovered, cleared, unknown), value, detail (error text), note (plain words: when an incident opens, why none opened), response_ms (reachability: how long the poll took or waited), incident_id, at. Written by `MonitorEngine::history()` and `incident()`; a failed panel login is logged once as unknown.
- When the server check opens or joins an incident, its timeline gets "Server check log that confirmed it:" with each logged failure (time, error, wait). The incident page has a "Server check log" panel (two hours before it was found until an hour after it closed); each Servers tab card has "Check history" (last 40).
- `ServerTelemetryService::pollActiveServers()`: servers with a check at level incident (confirming or open) are polled again after `RECHECK_MINS` (2) instead of the poll interval. `pollSingleServer()` passes `elapsed_ms` to the engine.
- Tests: `scratch/test_monitor_engine.php` (185 checks: short failure logged with why no incident, confirming rows, incident with evidence, status page only after the incident, recovery, login failure once, escaping, Servers tab history, pruning), `scratch/test_incident_team.php` (status page component for an unconfirmed and a confirmed offline server, incident page check log).

### Cloud balance banner checks often (6.9.31, 2026-12-08)

- Owner: added funds in the Cloud portal (invoice paid), but the WHMCS banner kept "USD 1.59 left at the last check" until a manual License refresh. Cause: the balance lives in the signed license token, renewed only by `LicenseGuard::refreshIfStale()` (12 h, before AI calls) and `ConnectorUpdater::refreshIfDue()` (cron, 3 h).
- `ConnectorUpdater::refreshIfDue()`: `CHECK_EVERY_SECONDS` 3600 (was 10800); `LOW_BALANCE_CHECK_SECONDS` 240 while `CloudBanner::balance()` is under `CloudBanner::LOW_USD`, so every WHMCS cron run (5 min) heartbeats while a balance banner shows.
- `CloudBanner`: `render()` = `problem()` (license/balance banner, private) + `updateNotice()`. Balance banners get a second action, Check now (`['check' => true]` → `<button type="button" data-sdv-cb-check>`, banner carries `data-sdv-cb-token`). `checkNow()`: one `license/heartbeat` unless the last one is under `RECHECK_SECONDS` (15) old, then returns `problem()` html ('' when the balance is fine).
- AJAX `refresh_cloud_balance` (any admin, like `snooze_cloud_banner`: in `$allowedActions`, `$ticketNotRequiredActions`, `AdminPreferences::unguardedActions()`; CSRF token as usual) → `{status, html}`.
- `ui/cloud-banner.js`: Check now swaps the banner for the returned one (keeps `on-dark`, rebinds) or removes it; a click on Add funds (new tab) arms a quiet check on the next `focus`/`visibilitychange` (10 s apart).
- Tests: `scratch/test_cloud_connector.php` (cron intervals, Check now throttle and empty answer), `scratch/test_cloud_banner_ui.cjs` (swap, error, check on return from Add funds).

### Incident alert sounds per kind (6.9.30 + app 2.2.9, 2026-12-08)

- Owner: "ability to set separate notification style, how many times beep and tone, for incident alerts when it first reports, and another for each update". Six kinds, the ones `IncidentTeam::notify()` sends: `opened`, `warning`, `update`, `recovered`, `help`, `reminder`.
- WHMCS admin pages: `lib/IncidentSounds.php` keeps each admin's `{on, tone, times}` per kind in `AdminPreferences` (key `incident_sounds`; `AdminPreferences::save()` keeps it when the My Preferences form saves). Defaults = the tones heard before (on, once). Incident Center tab `sounds` (Alert sounds) renders and saves the form (`incident_sounds_save`, behind the page's `check_token("form")`; personal, so no extra permission). `hooks.php` passes `sounds` in `sahdevHeaderIncidentsConfig`.
- `ui/header-incidents.js`: a kind that is off gets no toast, desktop alert or sound (still marked seen, still in the popover); `times` 1-5 plays the tone that many times in a row; `times` 0 = "Until I look": `SahdevNotify.ring(..., {untilWatched: true})` sounds beat 0 even while the admin looks, then every 5.5 s while away, and stops in every tab once the admin looks at an admin tab (10 minutes at most). The popover's Sound button has a Sounds… link to the tab.
- 6.9.72 "Ring again if nobody answers" (per admin, `IncidentSounds` key `repeat` = {rounds 1-3, gap 1/2/5 min}, default 2 rounds 2 min apart; a row on the Alert sounds tab): `SahdevNotify.ring(..., {rounds, gap, times})` repeats the whole ring after the gap (beat keys `round*1000 + beat`, so round 0 keeps the old keys). Summons (`ui/live-chat-alerts.js`, `ui/live-console.js`, config `repeat` from hooks.php and `LiveConsolePage`) ring in rounds until claimed or dismissed; incident kinds in `REPEAT_KINDS` (opened, warning, help) not set to "Until I look" ring in rounds with `untilWatched`, so they stop once the admin looks. The app (2.2.21) keeps its own choice (`sdv_repeat_rounds`, `sdv_repeat_gap_min`) for the summon ring and incident beeps, stopped when the alert leaves the shade.
- `ui/admin-notify.js`: `tone()`/`sound()`/`test()` take `times`; new tones `beacon`, `pulse`, `siren`, `knock` (`IncidentSounds::TONES` names them; `scratch/test_incident_sounds.php` checks every one exists).
- Phone: app 2.2.9 sends `incident_kinds` (bool per kind) and `channels['incident_<kind>']` (`sahdev_inc_<kind>_s_<sound>`) in `mobile_notify_prefs`. `MobileNotifyPrefs::clean()` keeps them; `route()` drops a push of a kind that is off and sends one that is on over its own channel (else the phone's `system` channel, as before). Older apps send neither: unchanged. `MobileNotifyPrefs::tag()` (used by `FirebasePushService`) now tags a server warning `alert_<id>`, which the app looks for.
- App: `lib/services/incident_sounds.dart` (choices), `AudioService.repeatIncidentAlert()` plays beeps 2..N on a second player after the notification's own first beep, stopping when the alert leaves the shade (`NotificationService.isShowing(tag, title)`), on `stopAlertRing()`, in silent/vibrate/DND, or after 10 minutes. UI: Settings › Notifications › Incident alerts (`lib/screens/incident_alert_sounds.dart`).
- Tests: `scratch/test_incident_sounds.php`, `scratch/test_mobile_notify_prefs.php` [5/5], `scratch/test_header_incidents_ui.cjs` and `scratch/test_admin_notify_ui.cjs` (alert sounds), `mobile/test/incident_sounds_test.dart`.

### Site Fixes: the first fixes, applied by staff, with undo (6.9.29, 2026-12-08)

- Second slice of phase 2 of the account-work plan. Staff apply the first real fixes through the 6.9.27 engine. Sahdev still changes nothing by itself: no ticket or chat starts a change, and the customer PIN is not built yet. 6.9.30 is another session's release (incident alert sounds, first numbered 6.9.28).
- Settings are a second kind of transaction next to files. `AccountTransaction::target()` accepts `kind` `php_version` (`vhost`), `php_ini` (`vhost`, `directive`) and `https` (`domain`, `domains`: at most 4 host names, the site's own among them); without `kind` it is a file as before. The "saved copy" of a setting is its old value. `AccountGateway::settingGet()`/`settingPut()` use `LangPHP::php_get_vhost_versions`/`php_set_vhost_versions`, `php_ini_get_user_basic_directives`/`php_ini_set_user_basic_directives` (type `vhost`) and `DomainInfo::single_domain_data` (`return_https_redirect_status`)/`SSL::toggle_ssl_redirect_for_domains`. `settingAccepts()` is the closed list: a version name of the form `ea-php81`, the six directives in `AccountGateway::DIRECTIVES` with a value pattern each, `0`/`1` for HTTPS. **The old value must pass `settingAccepts()` too**, or nothing is changed: a value that cannot be set again cannot be put back.
- Undo of a setting is value-exact, not file-exact: a PHP version that was inherited comes back as that version set explicitly, and cPanel rewrites its own ini files.
- New in `run()` for every change: after a setting change Sahdev waits `SETTLE_SECONDS` (6) before the second site reading, because cPanel applies PHP settings by restarting the web server. One worse reading is followed by a second after `SECOND_LOOK_SECONDS` (4); only two worse readings undo the change. `putBack()` always gets at least 30 seconds, whatever is left of the request's time.
- Later check: a kept change with an address gets `recheck_at` = now + 300 (new column, added by `ensureSchema()` to 6.9.27 tables). `cron()` reads the site again for up to 5 due lines; a site that then answers worse than before the change, twice, gets the change undone through `undo()` (so a file the customer edited since is not overwritten), with the result "The site answered worse N minutes after the change". The server test books no later check.
- `resolve($id, 'restore'|'leave', $by)`: a person decides on a `stuck` line. `restore` puts the saved copy back; `leave` closes the line and deletes the copy.
- `lib/AccountFixes.php`: `survey($domain, $path)` reads, as the customer's own user, the PHP version and the installed versions, the directives cPanel lists (only those in `DIRECTIVES` are kept), the HTTPS redirect, and the site's error lines of the last day. Offers from those lines: memory exhausted, to the next of 128/256/512 MB; maximum execution time, to the next of 60/120/300 s; `Invalid command 'X'` in an `.htaccess` inside the account's home folder, to switching off the lines that use X (and their continuation lines) with `# Switched off by Sahdev: ` in front, every other byte kept. `apply($domain, $fix, $input, $by, $path)` reads the server again and works the change out itself; the form only names the fix and carries `expect`, the sha256 of the state the survey showed, so a state that changed since is refused by `run()`. The HTTPS redirect is not switched on without `can_https_redirect`. The checked address is `http://<domain><path>`.
- Staff page `?action=account_fixes` ("Site Fixes" under Operations & Automation, `AdminController::account_fixes()` + `lib/AccountFixesPage.php`): admin 1, a super admin or `PERM_SETTINGS_MANAGE`. Forms post `af_op` (`look`, `apply`, `undo`, `restore`, `leave`) with the hidden `token`; no field is named `action`. Buttons are disabled on a server that has not passed "Test this server". The Changes list (`AccountTransaction::recent()`, stuck lines first, the server test's own lines left out) has Undo, and for a stuck line "Put the saved copy back" and "Close, leave it as it is now" (needs a tick, `af_sure`).
- No table added; one column (`recheck_at`). No setting, no new permission, no call to Cloud or to an AI.
- Still not proven on a real cPanel server: everything in the 6.9.27 note, plus the answers of the LangPHP and SSL functions and the `directive` field form (`name:value`). The functions and fields were taken from cPanel's published API description.
- Tests: `scratch/test_account_transaction.php` (148 checks; sections 12 to 18 are new: settings through the gateway, a setting as a transaction, the later check, a person's decision, the survey and its offers, apply and its refusals, the page).

### Account changes: the transaction engine and "Test this server" (6.9.27, 2026-12-08)

- Owner: "Updated, start phase 2". Phase 2 of the account-work plan is changes with undo. This release is its first slice: the engine every change will go through, and the per-server proof. No customer file is changed by it; the change catalog, the staff and customer approval (PIN) and the customer's undo page come next.
- `lib/AccountGateway.php`: `change()` runs a function only when it is in `CHANGES` (`Fileman::save_file_content`, and `Fileman::delete_file` for the file named `SELFTEST_FILE` only). A change is a POST (`ServerTelemetryService::callWhmApi(..., $body)`), so file content is never in a URL, and it is sent once: only a login WHM refused with 401/403 lets the next login try. `fileGet()`/`filePut()` move exact bytes: cPanel is told the file is ISO-8859-1 (one character per byte) and the content travels as UTF-8, `fallback=0`, `update_html_document_encoding=0`. `byService()` finds a journal line's account again.
- `lib/AccountTransaction.php`, `run($acct, $change, $probe)` for one existing file inside the account's home folder (at most 256 KB): read the file; refuse when it differs from what the change was planned on (`expect`, sha256); take a site reading; **insert the journal line (`open`) with the encrypted copy before anything is sent**; write; read back and compare byte for byte; take a second site reading; worse means put the copy back (`undone`), else `kept` with `undo_until` = now + 48 hours. A write that did not arrive as sent puts the copy back (`failed`); when even that fails the line is `stuck`, the copy is kept and `ModuleLogger::error` is written. One unfinished change per account; a file with a `stuck` line is not changed again.
- Deviation from the approved plan, on purpose: the saved copy is kept in WHMCS (`before_state`, WHMCS `encrypt()`), not in `~/.sahdev/` in the customer's account. cPanel's UAPI has no "make folder" function, a copy in the account counts against the customer's disk (disk full is a common fault) and a hacked site could alter it. For the same reason there is no rename-swap: `rename_file` refuses an existing target, so the write is in place and proven by the read-back.
- Site reading (`probe($url)`): 0 no answer, 1 5xx, 2 4xx, 3 a page with a known error text, 4 a page. Kept when the score after is not lower than before. A change without an address to check and without a probe is refused.
- `undo($id, $by)`: only `kept`, only before `undo_until`, and only while the file's hash still equals `after_hash` (newer work is never overwritten). It marks the line `undoing` first.
- `cron()` (called from `IncidentDetectionService::evaluateClusters()`): `kept` past `undo_until` becomes `closed` and the copy is deleted; a line `open` or `undoing` for more than 2 minutes is finished from the file's state (old state: nothing happened; new state: the check is made up for, or the change is put back; neither: `stuck`, file untouched). A server that does not answer is retried for a day.
- `selfTest($domain, $by)`: on a test hosting account, write `~/.sahdev-server-test` and read it back exactly (CRLF, a UTF-8 letter, non-UTF-8 bytes, no last newline), run a kept change, undo it, run a change whose second reading is worse (undone by itself), run one with a wrong `expect` (refused), delete the file. The result is stored per server in `tblsahdevcli_account_servers`; `run()` refuses every non-test change on a server without a pass (`serverReady()`).
- Tables: `tblsahdevcli_account_ops` (journal: account, target, label, `before_state`, hashes, status, readings, steps as JSON, source, who, times as unix integers), `tblsahdevcli_account_servers`.
- Staff page: Diagnostic Tools, under the looks: "Change things in the customer's hosting account (with undo)" with the Test this server box (`account_server_test`, `account_server_test_domain`), each step, each call, and the tested servers. Needs settings rights, not only the tools right.
- Not proven on a real cPanel server yet: POST to `uapi_cpanel` with the fields in the body, and the exact-bytes transport. The server test is that proof; its failure notes give byte positions.
- Tests: `scratch/test_account_transaction.php` (72 checks: closed list, POST once, exact bytes, refusals before any request, kept change, journal without content or keys, undo and its limits, 48 hours, worse site undone, a server that drops or alters a write, interruptions before and after the write, interrupted undo, moved service, readings, the server test on good, byte-altering, charset-ignoring, no-delete and silent servers, the page section).

### Account looks: read-only checks inside the customer's cPanel account (6.9.26, 2026-12-08)

- Owner: fix customer problems (error 500, 503 on Node.js apps, SSL) at server level without root, without leaving the customer's own cPanel account, without touching the customer's login, with undo. Goals in order: reliable, safe, efficient, sellable, solves most. This release is step 1 of that plan: looking only. Changes with undo, the customer PIN and the shell lane come later.
- How it reaches the account: WHM's `uapi_cpanel` runs one cPanel UAPI function as the customer's own cPanel user, with the server key WHMCS already holds (`tblservers`). cPanel keeps the call inside that account. Nothing is installed on the server and no shell is used. The monitoring poller already used this call for `ServerInformation`.
- `lib/AccountGateway.php`: `candidates($host, $clientId)` takes the client's active services on enabled cPanel servers from `tblhosting` (matching domain first, at most 3); who owns an account is never taken from message text. `uapi($acct, $module, $func, $params, $stop)` refuses any function that is not in `READ_ONLY` (8 read functions) before a request is made, and limits one call to 5 seconds through `ServerTelemetryService::$giveUpAt` (new: no request outlasts it and no further login is tried after it; null in polls).
- `lib/AccountOps.php`: `bundle($host, $clientId, $intent, $stop, $settings)`. First `DomainInfo::single_domain_data` for the address on each candidate: cPanel says whether the address is on the account, and gives the site folder. Then the looks of the category (`LOOKS`): web = site error lines (`Stats::get_site_errors`), the site folder's `error_log`, `.htaccess`, PHP version, Application Manager apps and the matching app's `stderr.log`, disk use; ssl = installed certificate; email = disk use. Each finding is one check (`account_*`, shape of the other diagnostic checks), cleaned by `CaseTimeline::outbound()` and cut at 3000 characters.
- Reliability rules in it: a file over 1 MB or a log not written for a day is not fetched; log lines older than a day are left out and counted; repeats are folded with a count; visitor addresses, process ids and stack trace lines are dropped; `SetEnv` and `RequestHeader` values in `.htaccess` are hidden; an app's environment variables are never read; a server that stops answering ends the looks; one failing look does not stop the others.
- `AccountOps::RULES`: 21 known error lines with their meaning in plain words (PHP memory, time limit, syntax, WordPress plugin or theme, `.htaccess`, database, permissions, disk, Node.js module, limits). A match becomes the first check, `account_findings`. Fixed list in the connector for now (`shortcut:` comment), meant to move to Cloud.
- Wiring: `DiagnosticWorkflow::run()` calls the bundle before the Cloud or local checks, with at most 8 seconds or 40% of the diagnostic deadline, when policy key `account_looks` is on (default off), the client is known and the target is not an IP. Its checks come first in the evidence, so the reply AI and the Case Timeline get them with no Cloud change. `DiagnosticWorkflow::intent()` now reads "error 500", "error 503", "internal server error", "service unavailable" and "white screen" as web.
- Staff page: Diagnostic Tools has the switch and a Try it box (`account_test`, `account_test_domain`), which runs every look for one hosted main domain and lists each read sent to the server (no keys). It works while the switch is off.
- Not in this release (from the approved plan's first phase): follow-up looks chosen by the AI through Cloud (`account_op`), the rules list kept in Cloud, several reads in one request, and a remembered per-server check of what each server allows.
- Tests: `scratch/test_account_ops.php` (63 checks: write function refused, another client's domain not read, guest not read, secrets and visitor addresses gone, repeats folded, old lines left out, large and stale logs not fetched, time budget, SSL and email looks, Try it), `scratch/test_diagnostic_workflow.php` (6 more: off by default, findings first when on, another client and a guest read nothing).

### Incident replies: full name, signature, ready replies (6.9.25, 2026-12-08)

- Owner (screenshot of a reply to all tickets showing "dhruval"): "need some fixes, signature and Admin full name, right now sign is missing and admin username is used instead of admin name. also, there is no better way to generate reply within incident center so add it as well to make generic resolved and follow status page replies"
- WHMCS keeps `AddTicketReply`'s `adminusername` text on the reply and shows it (its hooks call it the admin's display name), so `IncidentCenterService::broadcast()`, `MobileApiService::replyTicket()` and `AutopilotProcessor::postReply()` now pass the full name ("First Last", the username when both are empty). `localAPI` still runs as the username. No retry on a refusal (a refused call may have saved the reply).
- `IncidentTeam::signature($adminId)`: the admin's WHMCS signature (My Account), entities decoded. `broadcast()` adds it below each reply (blank line), unless staff already typed it. The app path keeps its own copy (`MobileApiService::adminSignature`).
- `IncidentCenterService::replyDrafts($inc)`: ready replies for Reply to all tickets: Working on it (the incident's `broadcast_template` when set), Resolved, and Follow the status page (only with an address: the last WHMCS publish event's `meta_json.url`, else the page URL from `StatusPageSync::state()`). The page shows them as "Start from" buttons that fill the box (asks before replacing words staff changed).
- Tests: `scratch/test_incident_center.php` (103 checks: full name, signature once, drafts with and without a link, three buttons), `scratch/test_mobile_ticket_writes.php` (full name).

### Status page edits mirror, update times (6.9.25, 2026-12-08)

- Owner: "the ability to edit incident and maintencence at https://sahdev.app/portal/status?tab=updates we given in cloud to tenant should also mirror in connector as well." and "allow us to add timestamp for update in incident updates ... we should be able to set time for updates that shows on status page."
- New column `tblsahdevcli_incidents.status_page_seen` (TEXT, JSON: title, impact, starts_at, ends_at, components): what customers last saw. `publish()` sets title and impact (and components on the first post), the pull sets all of it. `StatusPageSync::seen($inc)` reads it; the WHMCS status page form starts its title and impact from it once published, so a WHMCS post no longer undoes a portal edit.
- Pull, private `edits()`: title, impact, start, end, servers and hidden that differ from `status_page_seen` (or, without it, from the mirrored columns for portal items; the form's defaults for WHMCS items, noted but not alerted) go on the timeline ("Edited on the Sahdev status page: ...") and alert kind `update` when the item changed in the last day and no update alert fired.
- `logUpdates()`: updates of any origin are compared with their last timeline entry by key (`ref`); changed words or time (`meta_json.posted_at`) add "Status page update (Stage) changed in the portal[, now shown at ...]: words", alerted when recent. WHMCS posts now log their `update_key` as `ref`; older ones are found by their stage and words (`claim()`) and keyed. The first time an update's time is seen it is kept as the baseline.
- Update times: `StatusPageSync::postedAt($value, $offset)` reads the WHMCS form's `datetime-local` with the browser's `getTimezoneOffset()` (`sp_time`, `sp_tz`) or ISO 8601; refuses the future (over 2 minutes ahead) and over 30 days back; the last 2 minutes is now. `publish()` sends `posted_at` (UTC) and its timeline entry says "shown at". `MobileStatus` passes `posted_at` for `item_add`, `item_update`, `update_edit` (empty = null). Cloud applies the same rules (sahdev-cloud, status page session).
- Fix: `publish()` sends `components` only on the first post; later posts left a portal item with several servers on one.
- App 2.2.8: time picker on Post an update, on the first update of a new item, and on Fix the update (words or time; sends only what changed).
- Tests: `scratch/test_incident_team.php` (217 checks: publish keeps what customers see, times sent and refused, echoes add nothing, edited words/title/impact/time noted once, old WHMCS posts matched by words, portal items mirrored before 6.9.25), `scratch/test_mobile_status.php` (posted_at passed through).

### Incident alerts for every change (6.9.21, 2026-12-07)

- Owner: "I added incident into status page, connector shows it, but no notification of incident happening came to WHMCS or in app. Both should push and all other notifications such as summoning other staff member for help, who joins to lead and leaves as well as note added updated all should get notification."
- `IncidentCenterService::alert($kind, $inc, $byAdmin, $title, $body)`: one `IncidentTeam::notify()` (row in `tblsahdevcli_staff_alerts` for the browser and header popover, phone push on `sahdev_system_channel` when push and system alerts are on) to everyone with Incident access except `$byAdmin`. Loads IncidentTeam itself and never throws.
- `setStatus(..., int $byAdmin = 0)` and `addNote(..., int $byAdmin = 0)` alert when given the acting admin (Possible to open = kind `opened`, "Confirmed incident"; other changes and notes = `update`). The WHMCS page (`update_incident_status`, `incident_note`) and the app (`IncidentFeed::act` note, confirm, dismiss, reopen, status) pass it; internal calls (join, bulk, auto-close) pass none. `StatusPageSync::publish(..., $client, int $byAdmin = 0)` alerts on WHMCS publishes.
- `IncidentTeam::leave()` alerts the others with who left and who leads now. `remind()` no longer skips `source = status_page` incidents (maintenance and notices still need nobody).
- `IncidentDetectionService::processIncidentCluster()` alerts `opened` on every new incident ("New incident:" or "Possible incident, needs review:").
- `StatusPageSync` pull: a new portal item alerts `opened` ("Incident / Planned maintenance / Notice on your status page: …", body = its last update); a new portal update on a known item alerts `update`; a change of state without an update, and a deletion (own or mirrored), alert `update`. Private `fresh()` skips items (`updated_at`) and updates (`posted_at`) older than a day, so a cursor reset or first read is quiet; a missing time counts as fresh. The 6.8.7 "no alerts for what the tenant wrote" rule is gone.
- Alert kinds stay the ones the app and header know (`opened`, `update`, `help`, `reminder`, `warning`, `recovered`).
- Tests: `scratch/test_incident_team.php` (leave, notes, status by admin, status page items, updates, quiet old feed, reminders for status page incidents) and `scratch/test_incident_center.php` (detection alert).

### Admin notifications rework (6.9.20, 2026-12-07)

- Owner: "the notification system … is not reliable. notification toast/pops are not designed with new Sahdev Design Kit". One module now carries every admin alert: `ui/admin-notify.js` (`window.SahdevNotify`) and `ui/admin-notify.css`, loaded once per page by `AdminTheme::notifyAssets()` (static guard) from the header widget, the live chat alert glue and `LiveConsolePage`.
- `SahdevNotify.seen(key)` → `{at, fresh}`: the first sighting of an alert in this browser, one localStorage key per alert (`sdv_nt_s:<key>` = `at|expires`, one day). The tab that records it holds a Web Lock named after the key for 3 s, because another renderer's localStorage copy can lag behind the write; a tab that finds the lock taken is not fresh. Without Web Locks (plain http, old browsers) a rare double is possible. `once(key)` is `seen('1:'+key).fresh`.
- `sound(key, type)`: one play per key across tabs (`once('snd:'+key)`), only in a tab whose AudioContext is running (unlocked by a click or key in that tab); other tabs ask through `sdv_nt_play` storage events. Tones: chime, bell, ping, alert, warning, recovered. `sdv_admin_sound_muted=1` mutes all.
- `ring(key, type, seconds, startedAt)`: beats every 5.5 s counted from the first sighting, so every tab agrees on beat `k`; `sound('ring:'+key+':'+k)` makes one tab sound each beat; beats are skipped while `watched()` (any admin tab focused, `sdv_nt_focus` stamp refreshed every 2 s). `stopRing(key)` marks `ring:<key>` closed for all tabs. `tick(fn)` runs a 1 s clock from a blob Worker (page timers slow to once a minute in background tabs), falling back to `setInterval` under a CSP without blob workers.
- `desktop(key, title, opts)`: one `Notification` per key (`once('dn:'+key)`), `closeDesktop(key)`; `enableDesktop()` asks for permission and is only called from a click (Desktop alerts action on a summon toast, Turn on in the header popover).
- `toast(o)`: Design Kit card (white panel, hairline, 14px corners, chip-float lift, status pill with dot by `tone` danger/warning/success/brand, Kiln Orange `#e2551b` primary with white text, line and quiet buttons, Geist Mono `meta`, Signal Orange focus ring, reduced motion), updated in place by `key`, hover/focus pauses the timeout, at most 4 (urgent ones kept), Escape closes. Closing with × records `sdv_nt_c:<key>` so it closes in every tab and stays closed; `toast()` returns null for a closed key. `badge(n, text)` prefixes the title and alternates while the tab is hidden.
- `hooks.php` `sahdevcloud_render_admin_live_chat_alert_listener()` is now glue (the same permission gate): `#sdvNotify` with the admin's theme attributes and `window.sahdevChatAlertsConfig` (`ajax`, `console`, `token`, `sound`, `soundType`, `alertDuration`, `icon`) + `ui/live-chat-alerts.js`, which polls `admin_heartbeat` every 7 s on `N.tick` (backs off to 60 s on errors), not on the live console page. Keys: `summon:<uuid>:<summoned_ts>` (sticky red toast, ring while away, one ping if fresh and watched, desktop once while away; Accept posts `admin_claim_summon` then opens `&auto_claim=1`, Dismiss posts `admin_dismiss_summon`, both broadcast `sdv_summon_claimed_or_dismissed`), `visitor:<uuid>` (green toast for the alert duration, ping if fresh), `msg:<message id>` (one toast per chat, ping and desktop if fresh). The old inline listener (≈750 lines, `pollAdminHeartbeat`, `sdv_audio_leader_*`) is gone; the browser no longer posts `admin_ack_new_visitor` (the action stays).
- `ChatService::adminHeartbeat()`: summons add `summoned_ts`; `new_messages` add the message `id`; new `recent_visitors` (open chats from the last 2 minutes, acknowledged or not, limit 10) for the browser; `new_visitors` keeps only unacknowledged ones for the Sahdev Cloud console (`ack_visitor`). `consolePoll()` rows add `summoned_ts` and `last_message_id`.
- `ui/live-console.js` alerts through `SahdevNotify` with the same keys (no own audio or leader lock); `ui/header-incidents.js` toasts, chime and desktop notifications too (`hi:<alert id>`, `once('hi-alert:'+id)` replaces the racy `sdv_hi_alert_last`); its `#sdvHiToasts` styles are gone.
- Tests: `scratch/test_admin_notify_ui.cjs` (new, CI copilot-browser job: two tabs, one sound/desktop per alert across tabs and polls, shared ring beats, no toast wiped, closed everywhere, later page silent, dismiss, re-summon, accept, ring stop, focused ping, Design Kit look, white-theme contrast), `scratch/test_live_console.php` (alert ids, recent visitors), `scratch/test_header_incidents_ui.cjs` and `scratch/test_notification_lifecycle.php` sections 4-5 updated; the fixture query gained `orWhereNull`.

### Update prompt on every admin page (6.9.19, 2026-12-07)

- Owner: "when there is a connector update, prompt in WHMCS like we do for add fund, so admin can update connector". `CloudBanner::updateNotice($settings, $now, $snoozedUntil)` (full administrators, newer release in the stored heartbeat reply) now renders "Sahdev Connector X is ready" with a primary **Update now**: a POST form (`.sdv-cb-form`, WHMCS `token`) to the Sahdev Cloud page with `cloud_op=update_run`, the Updates card's own handler (`CloudSettingsPage::handle`, super-admin check, `ConnectorUpdater::update`). `ui/cloud-banner.js` asks to confirm (`data-sdv-cb-confirm`) and disables the button ("Updating…"). When `ConnectorUpdater::byHand()` names a reason, the primary is **How to update** (link to `#sahdev-updates`, which has the zip and guide).
- `CloudBanner::render()` appends the update prompt under any problem banner (before 6.9.19 a problem banner hid it). `box()` takes POST actions (`[label, url, newTab, ['cloud_op' => …, 'confirm' => …]]`) and a `$kind`; the update prompt is `kind=update` and snoozes under its own preference key `cloud_update_snooze_until` (`snooze_cloud_banner` takes `kind`), so hiding it never hides a balance warning.
- `ConnectorUpdater::refreshIfDue($client, $settings)`, called from `CloudLogShipper::cronTick()`: one license heartbeat when neither the release info (`checked_at`) nor the license heartbeat is newer than 3 h (`CHECK_EVERY_SECONDS`). Before, the release info came only with the 12 h token refresh before AI calls.
- Tests: `scratch/test_cloud_connector.php` section 10 (Update now form and CSRF token or How to update, own snooze, under a problem banner) and the cron release check.

### Monitoring rules: tick, test together, set rules once (6.9.18, 2026-12-07)

- Owner: the Monitoring rules tab was too complex, with no bulk select and no way to test many servers at once. `MonitorRulesPage::render()` now starts with the servers (`serverList()`): one tick box per server (`form="sdvMonBulk"`, `data-role`), a tick-all box, one quick-tick button per role (`sdvMonPick(role)`, inline script, a live "N ticked" count), and one bar with a template select and three submit buttons named `monitor_action`: `test_many`, `assign` (unchanged handler) and `compare`. The old "Build a template from servers" block (`builder()`) and its second tick list are gone.
- `MonitorRules::testAndCompare($serverIds, $templateId, ?callable $test, $budget = 40.0)`: runs `ServerTelemetryService::testServer()` on each ticked active server (saves nothing, opens no incident) until the time budget is spent, then `compare()` on the live answers. A server that fails, is not reachable, or is left out by the budget keeps its last poll and gets a note. `AdminController` raises the time limit to 120 s for this action.
- `MonitorRules::compare()` takes `$live` (server id => `MonitorEngine::preview()` rows, replacing that server's last-poll checks) and `$templateId` (whose rules fill the suggestions instead of the default template's). `suggest()` is the old inline suggestion plus `real` (a rule matched).
- `template_from_servers` takes `target_template`: 0 makes a new template as before (name required); an existing id writes into that template. Either way `unchanged()` skips rows that say what the template already does, so untouched rows add no rules.
- Templates and "Templates by server role" are `<details>` (`sdvMonTpl{id}`, `sdvMonRoles`), closed by default; a small script reopens the `<details>` a form was posted from (sessionStorage `sdvMonOpen`).
- Tests: `scratch/test_monitor_engine.php` sections 5 and 10 updated, section 10b new (fake tester, unreachable/late/broken tests, template suggestions, save into an existing template).
### Closing warnings and keeping false alarms off the status page (6.9.17, 2026-12-07)

- **Bug fixed**: a stored check the panel stopped listing (Virtualizor's `sshd` became `SSH (port 22)` in 6.4.0) kept `level = warning` for ever, and an Ignore rule only took effect at the next poll. `MonitorEngine::apply()` now re-resolves unreported rows against the rules (ignored: cleared at once) and clears a non-alerted one not seen for a day; `MonitorRules::handlePost()` runs `MonitorEngine::refresh()` after every successful rule op (clears non-alerted rows the rules no longer raise; a row whose last answer was `unknown` counts as a problem). `MonitorRulesPage::now()` shows "Not reported since" for such rows.
- **New columns** on `tblsahdevcli_server_checks` (`MonitorRules::ensureSchema()`): `dismissed` (`resolved` | `false_positive`), `dismissed_by`, `status_page_skip`. On `tblsahdevcli_incidents` (`SchemaManager`): `status_page_skip`.
- **Closing a warning**: `monitor_action=check_dismiss` (`server_id`, `check_key`, `how`) on a non-alerted row with a level. The engine keeps a dismissed row at `level = none` while it still fails (not for rows already alerted) and forgets the dismissal (and `status_page_skip`) when the rules no longer raise it. `false_positive` also sets `status_page_skip` and queues a history window. Buttons: Warnings tab (`IncidentCenterPage::warningActions()`, posts to `&tab=warnings`) and each server under Monitoring rules (`MonitorRulesPage::checkActions()`).
- **Status page**: `monitor_action=check_status_page` (`skip` 0/1) and the incident POST `incident_status_page_skip` (`sp_skip`, `StatusPageSync::skip()`, button in the incident's status page box) keep an entry out of `StatusPageSync::components()`. `IncidentServersPage::summary($servers, true)` drops skipped checks; a server with stored checks is judged by them alone (not the poll's flagged text lists), in the admin too. A skipped or false-positive server incident also marks the server's alerted checks `status_page_skip` (`StatusPageSync::skipChecks()`).
- **History reversal**: `StatusPageSync::queueVoid($serverId, $from)` stores `{key, from, to}` (ISO 8601 UTC) in `tbladdonmodules` setting `status_page_voids` (max 50); `cron()` sends them with `POST status/components/void {windows}` after the components PUT and drops the ones sent once Cloud answers 200 success (an older Cloud's 404 keeps them waiting). Queued by: warning false positive, hiding an open warning, leaving out an incident, `IncidentCenterService::dismissFalsePositive()` on a server incident.
- Tests: `scratch/test_monitor_engine.php` section 12, `scratch/test_incident_team.php` (after the status page cron checks).

### Server locations for the status page map (6.9.16, 2026-12-07)

- Cloud contract: `contracts/v1/status.md` "Server locations" (Cloud PR 39, live 2026-12-07). `PUT status/components` items may carry `location: {name, lat, lng, changed_at}` (null or empty name clears it; Cloud fills lat/lng for its known cities and takes it only when `changed_at` is newer than its own); the answer has `locations: [{key, name, lat, lng, changed_at}]`.
- New columns on `tblsahdevcli_server_telemetry` (`ServerTelemetryService::ensureSchema()`): `location_name` (80), `location_lat` / `location_lng` (decimal 7,4), `location_changed_at` (string 20, ISO 8601 UTC; null = never set).
- `StatusPageSync::locations()` (server id => location, for rows with a time), `saveLocations()` (from the Servers page: only a real change gets a new time, so saving the form never overrides a newer portal change; a new name with the old coordinates drops them so Cloud places the new city), `takeLocations()` (from the components answer, only when newer; stored with Cloud's own time so the next sync sends no change). `components()` adds `location` for servers with a time; `cron()` calls `takeLocations()` after a successful components PUT. `CITY_NAMES` copies Cloud's city names for the Servers page `<datalist>`.
- UI: Incident Center > Servers > "Polling and roles" (`IncidentServersPage::settings()`) gains a "Location on the status page" column (`server_location[ID]`, `server_lat[ID]`, `server_lng[ID]`), saved by the existing `save_server_monitoring` handler in `AdminController` after it creates the telemetry rows. The column hides while the columns are missing.
- Tests: `scratch/test_incident_team.php` section 10c, `scratch/test_monitor_engine.php` (columns on a new table).

### Header widget and banners redesign (6.9.11, 2026-12-05)

- **Header widget**: `sahdevcloud_render_header_topbar_widget` (hooks.php) prints markup only (button pill `#sahdevNavPillBtn` with `#sahdevNavDot[data-state=ok|warn|bad|off]`, `hidden` popover `#sahdevPopoverMenu` with a `BrandMark::tile`, `#sahdevWidgetSummary`, `#sahdevWidgetUpdated`, `#sahdevPopoverBody`, `#sahdevPollNowBtn`). All behaviour is in `ui/header-incidents.js`: `place()` puts the widget in the host top bar as its own item before the search box (`.pro-topbar-actions`, `.header-actions`, `navbar-right` lists get an `li.sahdev-header-li`), never inside the search form; `status()` picks the pill text and dot (needs you, incidents, outages, warnings, all clear); `serverRow()` draws a server (online, warning, down, not watched; pinned client server; Log in). Config `sahdevHeaderIncidentsConfig` gains `serviceId`, `ticketId`. Fetches use `cache: 'no-store'`; failures show "Try again". Escape and outside click close it. Styles (`ui/header-incidents.css`) use the `--sdv-*` tokens of the admin's Sahdev theme; the wrap's `.sahdev-ui` page background is cleared.
- `get_header_server_widget` counts only watched servers in `reachable_servers`, outages and warnings (it read "11/5 online" when unwatched servers answered).
- `ui/admin-theme.js` writes "Appearance saved" into the Sahdev page (`.sdv-workspace`, `#sahdev-ai-panel`), never into the header widget.
- **Banners** (`lib/Cloud/CloudBanner.php`): `box($level, $icon, $title, $text, $actions, $snoozable)` prints one `.sdv-cb[data-sdv-banner]`; `ui/cloud-banner.css` / `.js` (inline once per page) move every banner from the top of `<body>` into `#contentarea` (Surat Pro's fixed top bar covered it), switch to dark colours on a dark admin theme, and run "Remind me later". Balance: red under $1 (`CRITICAL_USD`) or used up, yellow under $5 (`LOW_USD`). Yellow banners (low balance, failed license check, stale cron) can be hidden per admin for 4, 24 or 72 hours: ajax `snooze_cloud_banner` (`hours`, CSRF token on the banner, no extra permission) stores `cloud_banner_snooze_until` in the admin's preferences; red banners ignore it. While snoozed, the "Update ready" notice can show. The stale cron alert uses `box()` too.
- Tests: `scratch/test_cloud_connector.php` section 10 (thresholds, snooze), `scratch/test_command_station.php` (preference), `scratch/test_header_incidents_ui.cjs` and `scratch/test_cloud_banner_ui.cjs` (CI, browser).

### Domain renewal watch (6.9.0, 2026-12-05)

Paid domains that are not right at the registrar yet (usually: registrar balance ran out). Soft entries only; nothing changes without a staff click.

- **`lib/DomainWatch.php`** (all logic). Tables (`DomainWatch::ensureSchema()`, called from `SchemaManager::ensureAll()`): `tblsahdevcli_domain_watch` (domain_id, domain, client_id, invoice_id, kind register|renew|transfer, reason, evidence JSON, status investigate|false_positive|resolved, note, history JSON (last 30 events), changed_by, changed_at, first_seen_at, last_seen_at, problem_now, rev, pushed_rev; unique `domain_id`+`reason`) and `tblsahdevcli_domain_lookups` (registry answers per domain, and the RDAP base URL or `whois:<host>` per TLD under `domain = ".tld"`).
- **Detection** (`scan()`, hourly from `DomainWatch::cron()`, which `IncidentDetectionService::evaluateClusters()` calls after `StatusPageSync::cron()`): invoice items `DomainRegister`, `DomainTransfer`, `Domain` (renewal) and `DomainRenew` on Paid invoices paid 45 days ago or less and at least `domain_watch_grace_hours` (default 24) ago; transfers wait at least 7 days; Cancelled, Fraud and Transferred Away domains are skipped; the newest paid invoice per domain counts. Reasons: `whmcs_pending` (status Pending / Pending Registration / Pending Transfer), `registrar_error` (the newest `tblactivitylog` line naming the domain since the payment is a failure), `expiry_not_extended` (renewal: `tbldomains.expirydate` 31+ days before `nextduedate`), `rdap_not_registered` (RDAP 404, or WHOIS "no match"), `rdap_expiry_short` (registry expiry 31+ days before `nextduedate`). RDAP base per TLD from `https://data.iana.org/rdap/dns.json` (https only, kept 7 days); no RDAP: `whois.iana.org` names the WHOIS server. At most 20 registry questions per run, one per second per host; answers cached 12 h (no answer: 1 h). Tests inject `DomainWatch::$http` / `$whois`.
- **Entries**: one row per domain and reason. A hit on a `resolved` row whose check is newer than `changed_at` reopens it (`investigate`, history "Came back…"); resolving drops the cached registry answer so the next check is fresh. `false_positive` rows stay. A check that runs and finds nothing sets `problem_now = 0` (the entry stays).
- **Actions** (`act()`, all through `MobileAccess::runAs()` = WHMCS `localAPI` as that admin): `status`, `note`, `register` (`DomainRegister`), `renew` (`DomainRenew`), `sync` (the registrar module's `Sync` via `\WHMCS\Module\Registrar`, then `UpdateClientDomain` with the expiry and status it reports), `ticket` (`OpenTicket` with `domainid`). Registrar ops need WHMCS "Perform Registrar Operations" plus Sahdev `ops_execute`; tickets need "Open New Ticket". Nothing runs by itself.
- **Admin page** `?action=domain_watch` (`AdminController::domain_watch()`, `lib/DomainWatchPage.php`, Operations menu "Domain Renewal Watch", Sahdev `incidents_manage`). Forms post `dw_op` (never `action`) with `check_token`; filters are links/JS (`dw_status`, `dw_reason`, `dw_q`). Settings (`settings_manage`): `domain_watch_enabled` (default on), `domain_watch_grace_hours`, `domain_watch_digest_hour` (default 9, -1 off), all in `tbladdonmodules`.
- **Daily phone summary** (`digest()`): first cron run from the set hour, once a day (`domain_watch_state.digest_on`), only when something is `investigate`, only when push is on with system alerts; `FirebasePushService::sendToAdmin()` to `IncidentTeam::staffWithAccess()` minus `MobilePresence::awayAdminIds()`, channel `sahdev_system_channel`, data `event_type: domain_watch`, `open`, `new`.
- **Staff app**: `mobile_domain_watch` (list: `entries` with `ticket_draft`, `counts`, `statuses`, `reasons`, `can_registrar`, `can_ticket`, `departments`) and `mobile_domain_watch_action` (`entry_id`, `op` + fields; answers `entry`). `MobileAccess::RULES`: POST only, WHMCS "List Domains", Sahdev `incidents_manage`; errors are HTTP 200 JSON.
- **Cloud mirror** (`sync()`, every cron run when the table has rows; Cloud branch `claude/domain-watch`, `contracts/v1/domain-watch.md`): `PUT domain-watch/entries` with rows where `rev > pushed_rev` (100 per run; `pushed_rev` set to the sent `rev` on success), then `GET domain-watch/entries?since=<cursor>&limit=100` (cursor in `tbladdonmodules` `domain_watch_cursor`, 5 pages a run). Only `origin: portal` items with a `changed_at` newer than ours apply (status, note; actor "<name> (Sahdev portal)"); applying sets `pushed_rev = rev`, so nothing echoes. `bad_cursor` drops the cursor; `not_activated` / `feature_not_in_plan` wait 6 hours. Key: `d<domain id>-<reason>`.
- Tests: `scratch/test_domain_watch.php` (CI diagnostics job, `verify.sh`), `mobile/test/domain_watch_test.dart`.

### Security gates (6.8.9, 2026-12-05)

From the sahdev-main audit; each item names what was open before.

- **Staff app needs its token** — `MobileAccess::tokenDenial()` runs first in the ajax.php mobile block. Without a valid app token (`$mobileAdmin`), every `mobile_*` action answers `error_code: token_required`, except `mobile_login`, `mobile_qr_verify`, `mobile_apk_download` and the admin page's `mobile_qr_generate` / `mobile_qr_status`. Before, the WHMCS login cookie was enough, and the mobile block runs before the CSRF check: a link (`GET …ajax.php?action=mobile_ticket_reply…`) or a form on another site acted as the logged-in admin.
- **CSRF on the alert toast** — `admin_ack_new_visitor`, `admin_dismiss_summon` and `admin_claim_summon` now need the token; the toast in `sahdevcloud_render_admin_live_chat_alert_listener()` sends it. `$isConsoleAction` is gone.
- **`admin_save_firebase_config` removed** — no page or app called it, it skipped CSRF and had no permission entry, and it could point `firebase_gateway_url` (every push alert) at another server.
- **CORS for the chat widget only** — `ChatService::corsOrigin()`; ajax.php sends the CORS headers only for `client_chat_*`. Before, with the defaults (external widget on, origin list blank = any site) every action, admin ones included, answered any site with credentials.
- **Staff app password sign-in** — `MobileApiService::authenticate()`: 10 tries per 15 minutes per IP and per username (`tblsahdevcli_rate_limits`, type `mobile_login`, answer `error_code: rate_limited`); an admin with WHMCS two-factor (`tbladmins.authmodule` set) gets `error_code: two_factor` and pairs by QR instead.
- **Chat limits per IP** — `ChatService::messageLimit()` (used by `client_chat_message`): 20/min per visitor, plus 120/min per IP and, for guests, `client_chat_guest_limit_count` × 20 a day per IP (6.10.12 raised them from 10, 30 and × 10: many visitors share an office or mobile IP). Before, a new `visitor_token` per message skipped both the minute limit and the guest allowance.
- **Chat spam guard (6.10.12)** — `ChatSpam::judge()` runs in `processClientMessage` for AI chats before any Cloud call: nonsense, three identical messages in a row and insults get a fixed warning (no AI). Strikes in `tblsahdevcli_rate_limits`: 3 in a chat mute the AI 30 min, 5 pause the chat 6 h, 15 from one IP pause it 1 h (`ChatSpam::blockedFor`). Same rules as Cloud `App\Services\ChatSpam`. 6.10.13: those numbers, the per-minute limits in `ChatService::messageLimit` (20 a visitor, 120 an IP), an on/off switch and extra abuse words are `client_chat_rate_*` / `client_chat_spam_*` settings read by `ChatSpam::rules()`; Cloud caps each at the super admin maximum (`TenantSettings::CHAT_MAXES`). Test: `scratch/test_chat_spam.php`. `ChatService::clientIp()` uses `CF-Connecting-IP` only when `REMOTE_ADDR` is in Cloudflare's ranges.
- **Visitor bans (6.10.14)** — staff ban (0 h) or suspend a chat's visitor: `ChatService::banVisitor()` from `admin_live_console_ban` (console "Ban visitor" list) and `mobile_chat_ban` (staff app). `ChatSpam::ban/unban/bannedFor` keep `chat_ban` rows in `tblsahdevcli_rate_limits` for the browser (`ban_vt_`), the IP the chat last saw (`ban_ip_`, saved in session `metadata_json.ip` with each message) and the client (`ban_cl_`); a ban for good has reset_at 2147483647. Checked in `processClientMessage` before the spam guard.
- **Schema checks once per version** — `SchemaManager::ensureAll(bool $force = false)` skips when tblconfiguration `SahdevCloudSchemaStamp` holds this `CloudMigrator::VERSION` and is under an hour old; activate and upgrade pass `true`. Before, every admin page ran some 200 information_schema queries.
- **Firebase key encrypted** — `FirebasePushService::getSettings()` reads `firebase_service_account_json` with WHMCS `decrypt()`; a plain JSON value from an older version is stored with `encrypt()` the first time it is read.
- Tests: `scratch/test_security_gates.php` (CI diagnostics job). The SQLite fixture gained `updateOrInsert()` and `increment()`.

### Status page cursor reset (6.8.8, 2026-12-05)

- `StatusPageSync::pull()`: when Cloud answers `422 {"code":"bad_cursor"}` (a `since` it cannot read), the stored `status_page_cursor` row is deleted, so the next run reads the whole feed from the start (`since=`). Re-applying is idempotent, so nothing is duplicated. Before, the bad cursor was sent again every run and portal changes stopped arriving.
- Tests: `scratch/test_incident_team.php` section 10b (bad cursor dropped, next pull sends `since=`).

### Status page 2: incidents mirrored both ways (6.8.7, 2026-12-05)

- Cloud contract: Cloud branch `claude/status-page-2` (`contracts/v1/status.md`): `GET status/incidents?since=<cursor>&limit=100` → `{incidents:[{key, title, kind, impact, status, hidden, origin: whmcs|portal, started_at, resolved_at, starts_at, ends_at, deleted, components, updates:[{key, status, message, posted_at, origin}], updated_at}], cursor, more}`; `PUT status/incidents/{key}` takes `hidden`, `kind`, `starts_at`, `ends_at`, every field optional on an existing incident; components may carry `response_ms`.
- New columns on `tblsahdevcli_incidents` (`SchemaManager::ensureIncidentCenterTables()`, also in `IncidentCenterService::existingColumns()`): `status_page_key` (string 64, indexed; the key of an incident written in the portal, e.g. `p-12`; ours keep using `incident_num`), `status_page_hidden` (bool, default 0), `kind` (string 12, default `incident`; `maintenance`, `notice`), `starts_at` / `ends_at` (datetime). `tblsahdevcli_server_telemetry.response_ms` (int, null; `ServerTelemetryService::ensureSchema()`): `pollSingleServer()` times `collect()` and stores it only when the server answered.
- `StatusPageSync::cron()`: after `PUT status/components` succeeds, `pull()` reads changes since the cursor in `tbladdonmodules` (`sahdevcloud` / `status_page_cursor`), at most 5 pages per run, cursor saved per page. `feature_not_in_plan` / `not_activated` use the 6-hour back-off. Then `autoPublish()` when `status_page_auto` (`tbladdonmodules`, `"1"`, default off) is on.
- `apply()`: a key that is a WHMCS `incident_num` (with no `status_page_key`) updates `status_page_state` / `status_page_hidden`; deleted clears them. Any other key: with `origin: portal`, an incident row is created or updated (`source = status_page`, severity from impact, status resolved/completed → Resolved, monitoring → Monitoring, else Active; a local Investigating stays), with no alerts and no `last_ticket_at` (auto-close skips it); deleted → Resolved with a note, never deleted. An unknown key with `origin: whmcs` (deleted in WHMCS) is ignored. Updates with `origin: portal` become `status_page` events, `ref` = update key, once each; WHMCS-origin updates are skipped, so nothing loops.
- `publish()` / `remove()` / new `hide()` use `status_page_key ?: incident_num`; maintenance uses the stages scheduled, in_progress, completed. `autoPublish()`: open, non-Possible incidents with a server, kind incident, not from the status page, never published before (no `publish` event) are posted with fixed text that names no server; Resolved ones still open on the page get a `resolved` update without a title.
- `IncidentCenterService::needsLead()` and `kindOf()`: maintenance and notices need nobody; `IncidentCenterPage::counts()`, `IncidentFeed::summary()` counts and `IncidentTeam::remind()` skip them (reminders also skip `source = status_page`). Feed rows gain `kind`.
- UI: status page box with Hide / Show again (`incident_status_page_hide`, `sp_hidden`) and "Hidden on your status page"; tags "Planned maintenance · <window>", "Notice", "From the status page"; the Incidents tab settings form (`incident_remind_save`) gains `status_page_auto`.
- Tests: `scratch/test_incident_team.php` section 10b (fake Cloud transport): pull create/update/hide/delete, cursor and `more`, the 5-page cap, no loop on `origin: whmcs`, `response_ms` in the components body, the hide body, autoPublish off/on/once/never again/resolve, counts and reminders ignore maintenance.

### Staff-app tokens stored hashed (6.8.6, 2026-12-05)

- New column `tblsahdevcli_mobile_tokens.token_hash` (CHAR 64, nullable, unique; added by `SchemaManager::ensureMobileTokensTable()`). Login (`authenticate`) and QR pairing (`verifyQrPairingToken`) store only `sha256(token)` there; `token` (unique, NOT NULL, kept) gets a random `hashed_…` placeholder. Pending QR rows keep their `temp_…` marker and no hash, so `checkQrStatus`, `getPairedDevices` and the ajax.php paired count are unchanged.
- `MobileApiService::findTokenRow()` (used by `validateToken` and `revokeToken`) looks up by hash. A pre-6.8.6 raw `sdvm_…` token is found once by the old column and upgraded in place (hash stored, raw value replaced), so paired phones need no re-pairing. Only `sdvm_` values reach that fallback: a placeholder or `temp_` value never signs in.
- Rollback to 6.8.5 signs out every phone that connected under 6.8.6 (their raw tokens are gone); they pair again by QR.
- Tests: `scratch/test_mobile_token_hashing.php` (SQLite).

### Sahdev status page sync (6.8.2, 2026-12-04)

- `lib/StatusPageSync.php` (new) talks to Sahdev Cloud's status page API (`sahdev-cloud/contracts/v1/status.md`) through the signed `CloudClient`.
- `cron()` runs from `IncidentDetectionService::evaluateClusters()` after the reminders: `PUT status/components` with one `server:<id>` per active, polled server (status from `IncidentServersPage::summary()` plus open incidents: offline or Critical = `major_outage`, open = `partial_outage`, warning or Monitoring = `degraded`). Paused, never-polled and disabled servers are left out. `GET status/page` when the address is unknown, then every 6 hours. What Cloud answered is kept in `tbladdonmodules` (`sahdevcloud` / `status_page_state`, JSON). `feature_not_in_plan` or `not_activated` makes it wait 6 hours.
- Staff actions on the incident page ("Tell customers" > "Sahdev status page", `IncidentCenterPage::statusPageBox()`), handled in `AdminController::incidents()`: `incident_status_page` (`sp_title`, `sp_impact`, `sp_status`, `sp_message`) → `publish()` = `PUT status/incidents/<incident_num>` (first call sends `started_at` and the server as its component; `update_key` is a hash of status and text, so a double click adds one update); `incident_status_page_remove` → `remove()` = `DELETE`. New column `tblsahdevcli_incidents.status_page_state` (last public status, null = not published). The WHMCS Network Issue box is now labelled "WHMCS Network Issues".
- Tests: `scratch/test_incident_team.php` section 10 (fake Cloud transport).

### Incident Center redesign (6.8.0, 2026-12-04)

- Look: `ui/incident-center.css`, scoped `.sdv-ic`, built on the admin theme tokens (`--sdv-*`, so black, dark and white work) and the Sahdev Cloud DESIGN.md rules (hairline panels, status pills green/amber/red with a dot, one orange for the main action, Geist Mono only for IDs, times and readings). It also restyles WHMCS `.btn`, `.table`, `.label`, `.form-control` inside `.sdv-ic`. Loaded once by `IncidentCenterPage::assets()`. Every Sahdev admin page now gets the house faces: Inter and Geist Mono as self-hosted variable woff2 in `ui/fonts/` (OFL), declared at the top of `ui/admin-theme.css` with `../modules/addons/sahdevcloud/ui/fonts/` paths (the CSS is printed inline on `<admin>/*.php`).
- `AdminController::incidents()` keeps its POST handlers and queries; its markup is only `IncidentCenterPage::head()` (title, status line, actions), notices, `tabs()`, then `render()` (Overview, Incidents, Warnings, detail), `IncidentServersPage::render()` (Servers) or `MonitorRulesPage::render()` (rules).
- `lib/IncidentServersPage.php` (new): `summary($servers)` (state ok/warn/bad/off per server from telemetry and monitoring checks, problems first), `column()` (the Overview's server column), `render()` (stat strip, "Polling and roles" as `<details id="sdvServerSettings">` posting `save_server_monitoring` with `monitored_servers[]` / `server_roles[]`, replacing the old modal; opened by `&settings=1`; one card per server).
- Overview: stat strip links, then `.ic-split`: incident lists and warnings left, servers right. Lists are panels of rows; the bulk bar (`.ic-bulk`) is `hidden` until a row is ticked (`sdvBulkSync`, `sdvBulkAll`). Detail: `.ic-detail` two columns. `chip()` stays inline-styled for the ticket view; the Incident Center uses `pill()`.
- Monitoring rules: wrapped in an `.ic-panel`; "Build a template from servers" is a closed `<details id="sdvMonBuilder">` that opens when a comparison is shown. Tests: `scratch/test_incident_team.php` section 9.

### Incident clean-up (6.7.1, 2026-12-04)

- `IncidentCenterService::needsLead()`: Active or Investigating with no `lead_admin_id` (rows from before 6.5 included). Used by the overview counts, "Nobody yet", "I'm on it" in lists, and `IncidentFeed` (`nobody_on_it`, `needs_you`).
- `IncidentCenterService::delete()` removes the incident with its events, people, ticket links and staff alerts; a published Network Issue is set to Resolved first; one `ModuleLogger::info` line remains. `bulk($ids, $op, $actor, $reason)`: `false_positive` (dismissFalsePositive), `resolve` (a Possible one becomes Dismissed), `delete`.
- Incident Center: overview number cards are links (`&tab=overview#sdvNeeds`, `&tab=incidents#sdvOpen` / `#sdvReview`, `&tab=warnings`); overview also lists other open incidents and the warnings table. Lists have tick boxes (`incident_ids[]`, `form` attribute) and a "With selected" bar (`incident_bulk`, `bulk_op`, `bulk_reason`); the detail page has a Clean up box (`incident_false_positive` for closed ones, `incident_delete`). Tests: `scratch/test_incident_team.php` section 8.

### Incidents everywhere (6.7.0): header popover, browser alerts, app API (2026-12-04)

- `lib/IncidentFeed.php`: incidents as arrays for every place outside the Incident Center page. `summary($adminId)` = `counts`, `needs_you` (to review, Active with no lead, or this admin invited), `incidents` (rows with label, colour, lead, `can_join`, link), `warnings`, `alerts` (this admin's unseen; `popup` = newer than 60 minutes). `detail($id, $adminId)` adds checks, people, tickets with confidence, timeline, other staff, false-positive rule options and the `actions` that fit the state (`actionsFor`). `act($adminId, $id, $op, $in)` runs join, leave, invite (`admin_ids` as list or "3,5"), note, confirm, dismiss, reopen, status, link, unlink, move, false_positive through IncidentTeam / IncidentTickets / IncidentCenterService. Incident access (`PERM_INCIDENTS_MANAGE`) is required for needs you, alerts and actions.
- Header popover: `get_header_server_widget` adds `incident_feed`; `ui/header-incidents.js` / `.css` (loaded by `sahdevcloud_render_header_topbar_widget`) draw Needs you, incidents, warnings and a folded server list, and turn new alerts into a browser `Notification`, an in-page toast and a short chime (`localStorage` `sdv_incident_sound`, global mute `sdv_admin_sound_muted`). Each alert id is shown once across tabs (`sdv_hi_alert_last`), then marked seen through ajax `incident_feed_op` (`op` seen with `ids`, or join; CSRF token, `PERM_INCIDENTS_MANAGE`). Polls every 30 s while visible, 60 s hidden.
- Mobile API (token auth; `MobileAccess` rules ask for `PERM_INCIDENTS_MANAGE`, `mobile_incident_action` POST only; the handler checks it again): `mobile_incidents` (summary), `mobile_incident_detail` (`incident_id`), `mobile_incident_action` (`incident_id`, `op` and its fields; answers with the updated detail and `message`), `mobile_alerts` (list; `op=seen` with `ids`, empty = all). App screens: `mobile/lib/features/incidents/` (list, detail, alerts; `incidents_entry.dart` holds the menu entry and the push-tap screen, not wired into the shell yet; `flutter test test/incidents_test.dart`). Tests: `scratch/test_incident_team.php` section 7, `scratch/test_header_incidents_ui.cjs` (CI, browser).

### Staff app: WHMCS admin parity (2026-12-04)

- `lib/MobileOpsService.php` serves 13 new `mobile_*` actions, dispatched by one `in_array` branch in the mobile block of `ajax.php` (allowlisted too): `mobile_dashboard`, `mobile_search`, `mobile_orders`, `mobile_order_detail`, `mobile_order_action` (accept/cancel/fraud/pending), `mobile_domains`, `mobile_domain_detail`, `mobile_domain_action` (lock/unlock/nameservers/renew/epp), `mobile_invoice_billing`, `mobile_invoice_add_payment`, `mobile_invoice_apply_credit`, `mobile_service_info`, `mobile_service_command` (create/suspend/unsuspend/terminate/changepw/changepackage).
- Permissions: every action checks the paired admin's own WHMCS role permissions by name (`GetAdminDetails` → `allowedpermissions`, run as that admin) and denies everything when they cannot be read. The names per action are in `MobileOpsService::ACTIONS`; the dashboard and search check one permission per tile/group and list the rest in `hidden`. Writes also need Sahdev `ops_execute` (merged into `$actionPermissionMap` via `sahdevPermissionMap()`) and POST.
- Writes go through `localAPI` as the paired admin (`AcceptOrder`, `CancelOrder`, `FraudOrder`, `PendingOrder`, `DomainUpdateLockingStatus`, `DomainUpdateNameservers`, `DomainRenew`, `DomainRequestEPP`, `AddInvoicePayment`, `ApplyCredit`, `UpdateClientProduct`, `ModuleCreate/Suspend/Unsuspend/Terminate/ChangePw/ChangePackage`) and add a `logActivity` line; EPP codes and passwords are returned once and never logged. Errors are `{"status":"error","error_code":"forbidden|not_found|invalid|failed","message":...}` (HTTP 200, like the other mobile actions). All responses are new, so no existing shape changed.
- Flutter: `mobile/lib/features/` (dashboard, orders, domains, search, billing, services, shared), registered in `features/feature_registry.dart` (`featureEntries` for the More menu, `featureRecordScreens` to open one record by ID, `coreRecordOpener` for clients/tickets). Calls go through `OpsClient` and the one new public helper `ApiService.request()`.
- Tests: `php scratch/test_mobile_ops.php` (SQLite Capsule shim, recorded `localAPI`; in the diagnostics CI job) and `flutter test test/features_test.dart`.
### Staff app: ticket and note writes through WHMCS (2026-12-04)

- `MobileApiService` no longer writes WHMCS core tables for the staff app. Reply (`AddTicketReply`), internal note (`AddTicketNote`), new ticket (`OpenTicket`), ticket update (`UpdateTicket`; flag 0 sends `removeFlag`) and client note (`AddClientNote`) run through `MobileAccess::runAs()` as the paired admin, so WHMCS hooks, client emails and the activity log see that admin.
- A WHMCS refusal answers `{"status":"error","error_code":"failed","message":...}` (reason from `MobileAccess::apiMessage()`); the old direct-insert fallbacks are gone. Success responses keep their keys; `message_id` of a reply or note is read back from WHMCS's table, and `updated` keeps the column names it always listed (`status`, `urgency`, `did`, `flag`, no longer `lastreply`).
- Test: `php scratch/test_mobile_ticket_writes.php` (SQLite Capsule shim that records and refuses writes, scripted `localAPI`; checks each call is made as the admin's username and that no method body writes a table or calls `localAPI` itself).

### Staff app: permissions and real WHMCS writes for the older actions (2026-12-04)

- `lib/MobileAccess.php` decides who may call each `mobile_*` action `MobileApiService` serves. The mobile block of `ajax.php` asks `MobileAccess::denial()` before it dispatches (it exits before `$actionPermissionMap`). WHMCS data needs the paired admin's WHMCS role permissions (`GetAdminDetails` as that admin; unreadable = denied), live chat needs Sahdev `client_chat_manage` like the Live Console, ticket AI `ticket_ai`, control panel sign-in `server_access`. Mark paid and service status also need `ops_execute` and POST, like `MobileOpsService`. Ticket detail/reply/update/AI keep to the admin's support departments, like the ticket list. Rules per action: `MobileAccess::RULES`.
- Denials are HTTP 200 `{"status":"error","error_code":"forbidden","message":...,"missing_permissions":[...]}`: installed apps sign out on 401/403.
- `updateServiceStatus` runs `ModuleSuspend`/`ModuleUnsuspend`/`ModuleCreate`/`ModuleTerminate` through `localAPI` as the admin on module services, `UpdateClientProduct` otherwise; `markInvoicePaid` only uses `AddInvoicePayment` (no direct `tblinvoices` write). Both answer `new_status` as read back from WHMCS.
- The mobile catch block logs the error to the module log and sends the phone a generic message (no file or line).
- Test: `php scratch/test_mobile_access.php` (SQLite Capsule shim, scripted `localAPI`; also checks every dispatched action has a rule and that `ajax.php` passes named arguments in their own positions).

### Incident Center 2 (6.5.0): people, alerts, linked tickets, false positives, publishing (2026-12-04)

- `lib/IncidentTeam.php`: people (`tblsahdevcli_incident_people`: lead / helper / invited). The first "I'm on it" leads and an Active incident becomes Investigating ("Being handled"); `invite()` is "Ask for help"; `leave()` hands the lead to the longest helper. Alerts (`tblsahdevcli_staff_alerts`, one row per admin) through `notify()`: stored for the browser, popover and app, and pushed with `FirebasePushService::sendToAdmin` (`event_type incident`, `incident_id`, `kind`, per-incident tag `incident_<id>`) when push and system alerts are on. Recipients: active admins with `PERM_INCIDENTS_MANAGE`. `remind()` runs with the incident scan: an Active incident nobody leads is reminded every `incident_remind_minutes` (tbladdonmodules, default 15, 0 = off).
- `lib/IncidentTickets.php`: `tblsahdevcli_incident_tickets` (linked / suggested / removed, confidence strong / likely / weak / staff / cluster, reason). `sync()` keeps `ticket_ids_json` equal to the linked rows, so broadcast, the AI gate and Cloud grouping are unchanged. `matchServerProblem()` (called by MonitorEngine) links open tickets since the problem started from clients on the server: strong = names a service on it and matches the topic words or AI tags (`TOPICS`), likely = client's only server and matches; others are suggested; billing is left out; a ticket staff removed is never linked again. `staffAction()` links, unlinks, moves or adds by number; cluster joins (IncidentDetectionService) write rows too.
- MonitorEngine: a warning that lasts its minutes alerts everyone with access once per episode (`server_checks.warned`); a new incident alerts everyone; recovery alerts the people handling it.
- IncidentCenterService: `label()` (Needs review, Open, Being handled, Recovering, Resolved / Dismissed / False positive), `addNote()`, `dismissFalsePositive()` (optional rule change: ignore the check or raise its limit on that server), `publishNetworkIssue()` (tblnetworkissues, status follows the incident), `publishAnnouncement()` (localAPI AddAnnouncement). Staff write all public text.
- UI: Incident Center tabs (Overview, Incidents, Warnings, Servers, Rules; `&tab=`), one detail page per incident (`&incident=ID`), the incident card in the ticket view (`IncidentCenterPage::ticketCard`, ajax `incident_ticket_op`: join, link, unlink; "Draft reply" fills the Sahdev AI technical context and instruction and runs the normal analysis). Tests: `scratch/test_incident_team.php` (CI).

### Monitoring 6.4.0: role templates, custom checks, Test now (2026-12-04)

- 6.4.3: Build a template from servers. `MonitorRules::compare()` lists every check the last polls found on ticked servers (or every server of one role), common first, with states and what the default template does; `handlePost('template_from_servers')` saves a new template (the default template's rules as fallback plus one exact rule per decided row) and can apply it to the compared servers. UI in `MonitorRulesPage::builder()` / `compareTable()`; the compare op is read only (`AdminController::incidents()`).
- 6.4.2: the server's API token from WHMCS (`tblservers.accesshash`) is tried decrypted first, the way WHMCS decrypts the server password, then as stored (`ServerTelemetryService::whmTokens()`, used by polls, WHM SSO and the mobile cPanel login). Monitoring uses only the server details WHMCS already has.
- 6.4.1: monitoring forms post `rule_action`, never `action` (the addon routes on `$_REQUEST['action']`, so saving a rule showed "Invalid action."). `callWhmApi()` remembers the login that worked per server in a run and does not retry a token WHM refused; the cPanel poller adds a note when the token was refused and the password used. CPU count, memory and swap come from UAPI `ServerInformation::get_information` through WHM `uapi_cpanel` as the first cPanel account (`serverInformation()`); WHM API 1 has no `system_information`. Test seam: `ServerTelemetryService::$curl`.
- Templates by role: `tblsahdevcli_monitor_roles` (role → template). `MonitorRules::assignmentDetail()` resolves a server's own template, then its role's (`tblsahdevcli_server_telemetry.server_role`; unknown roles count as `other`), then the default. Assigning template 0 restores the role's template. `detectServerRole()` knows `webuzo`.
- Custom checks: `tblsahdevcli_monitor_custom_checks` (template or server; port, ping, http, dns; target may be `{host}`; own action, minutes, severity). `ServerTelemetryService::collect()` runs them through `lib/MonitorProbes.php` from WHMCS; `MonitorRules::rulesFor()` adds one rule per check (kind `custom`), so per-server choices still apply. Targets on loopback, link-local (cloud metadata), 0.0.0.0 and multicast are refused (state unknown); HTTP checks pin the checked address, do not follow redirects and never show the page.
- What can be read: `callWhmApi()` treats WHM's `metadata.result = 0` ("Access denied", HTTP 200) as a refusal; the cPanel poller calls `myprivs` for the login's level and records `sources`, `access` and `notes` in the stats JSON. Virtualizor "services" are named as the port checks they are; Plesk and DirectAdmin report reachability only (no made-up services).
- Test now: `ServerTelemetryService::testServer()` runs `collect()` with `$trace` on (URLs with keys replaced by `redact()`, never headers) and `MonitorEngine::preview()` (verdicts from stored `level_since`, no writes). Shown at the top of Monitoring rules with per-check choices.

### Monitoring rules and templates 6.3.0 (2026-12-04)

- `lib/MonitorRules.php`: rules held as data. Tables `tblsahdevcli_monitor_templates` (named rule sets, one `is_default`), `tblsahdevcli_monitor_rules` (`template_id` or `server_id`, `kind` service/disk/load/memory/swap/reachable, `pattern` exact name, `category:<name>` or `*`, `comparison` problem/gte, `threshold`, `for_minutes`, `action` incident/warning/ignore, `severity`), `tblsahdevcli_server_checks` (one row per server and check: state ok/problem/off/unknown, value, `level`, `level_since`, `alerted`), and `tblsahdevcli_server_telemetry.monitor_template_id`. The first template, "Standard hosting", is seeded from `DEFAULT_RULES`; service categories come from `CATEGORIES`.
- `MonitorRules::resolve()`: the most specific level with a matching rule wins (this server's exact name, category, `*`; then its template, or the default template, the same way); in it `ignore` wins, else the strongest action whose condition holds. `handlePost()` serves the page's forms (`monitor_action`: templates new/copy/rename/default/delete, rule save/delete, assign a template to servers, a per-server choice).
- `lib/MonitorEngine.php`: `ServerTelemetryService::pollSingleServer()` calls `apply()` after every poll. It turns the poll into checks, stores them, and replaces `flagged_service_outages` (checks at their incident rule for its minutes) and `flagged_system_warnings` from the rules, so the server cards, the header popover and Sahdev Cloud's grouping follow staff's rules. Durations come from `level_since`. Unknown results (failed panel login, missing credentials) and checks the poll did not report keep their last state. A new alert opens the server's incident (`cluster_key server_<id>`, `source server_check`, push alert) or adds to it; recoveries are logged; with no alert left it moves to Monitoring. A stopped service the panel does not watch is `off`, not a problem.
- `lib/HelpPage.php`: the Help page (Start here, Guides, FAQ, What's new, Glossary, About); tabs and search in `ui/help.js`, styles in `ui/help.css`. `lib/Changelog.php` holds the release notes staff read: every release adds its entry at the top in plain words, no internals. Tests: `scratch/test_help_page.php` (fails when the newest entry is not the current version) and `scratch/test_help_page_ui.cjs`.
- `lib/MonitorRulesPage.php`: the "Monitoring rules" section of the Incident Center (templates and rules, apply a template to ticked servers, each server's checks with the rule in force and a per-server choice). Test: `scratch/test_monitor_engine.php` (SQLite, CI).

### Incident Center 6.2.1: possible incidents and the AI switch (2026-12-04)

- 6.2.3: a Possible incident shows "Not confirmed" instead of a severity. A dismissed incident (resolved while Possible, `IncidentCenterService::wasDismissed()`: its latest status event starts "Possible → Resolved") never reopens: new tickets open a fresh incident with a current summary. `ensureIncidentCenterTables()` dismisses, once, Possible incidents left by the older ticket-counting rule (status events from the 6.2.1 migration or the 6.2.2 repair), closed by "Sahdev (older rule)".
- 6.2.2: a cluster with `confirmed_by_check` only joins or reopens an incident with `source = server_check` on the same `cluster_key`, else opens a new one; it never takes over a ticket-counting incident. Unconfirmed tickets join the server's open server-check incident first, else its Possible one, and reopen only ticket-counting incidents. A repair in `ensureIncidentCenterTables()` puts incidents 6.2.1 promoted (event "Possible → Active. Confirmed by the server check.") back to Possible with `source = tickets`. Client and department names WHMCS stored entity-encoded are decoded before escaping.
- New incident status `Possible` (`IncidentCenterService::POSSIBLE`, in `STATUSES`, not in `OPEN`): ticket counting alone opens or reopens an incident as Possible; a cluster whose draft has `confirmed_by_check` opens Active with `source = server_check`, and promotes a Possible one on the same `cluster_key`. Possible incidents never reach the AI, the staff ticket banner or a broadcast ("Confirm the incident before writing to clients."); `autoClose()` dismisses a quiet one after `incident_autoclose_hours`.
- Schema: `tblsahdevcli_incidents.source` (`tickets`, `server_check`, `staff`; default `tickets`) and `share_with_ai` (default 0). When `source` is first added, open incidents become Possible, each with a status event.
- AI gate: `IncidentDetectionService::getActiveIncidentForTicket($id, true)` (used by `TicketDataExtractor`) needs an open incident with `share_with_ai = 1`; `CaseTimeline::promptBlock()` drops incidents and incident events not shared. Staff turn it on per incident with "Let AI mention it" (`set_incident_share`, `IncidentCenterService::setShare()`, logged as a `share` event).
- Page: a Possible incidents section (Confirm → Active, Dismiss → Resolved with a note; no broadcast box); the ticket table starts open with department, opened time and why each ticket is there (service named, client's only server, older rule, AI tags). The header server popover counts Possible incidents.
- Sahdev Cloud v2 grouping leaves billing and sales tickets out of server groups (AI tag, or title words without a technical word) and adds a "Not counted" evidence line.

### Incident Center phase 2: fewer false alarms (2026-12-04)

- `IncidentDetectionService::evaluateClusters()` counts only tickets in an open status (WHMCS's own list: `tblticketstatuses.showactive`) that were opened in the window (`incident_new_tickets_only`, default on; off counts tickets updated in it, as before), and leaves out `incident_ignore_departments` (comma-separated department IDs).
- `serverIdsFor()` gives a ticket the server of the service it names, or the client's only active server; a client with services on several servers gives 0, so one ticket cannot point at the wrong server.
- The request to `incidents/evaluate` is v2 (`CloudProvider::incidents()` `$extra`): per server, `baseline` (average new tickets per window over the 14 days before it; computed only for servers that reach the threshold) and the latest server check (`down`, `error`, `outages`). Left out: telemetry off, monitoring off for the server, a check older than three poll intervals (at least an hour), and a failed panel login (wrong or missing credentials).
- Sahdev Cloud's v2 grouping: a server needs `max(threshold, ceil(baseline × incident_baseline_factor))` tickets (factor default 2), or one ticket while its check reports it down (severity Critical, "confirmed by server check"); a ticket joins one group only; tickets without a server and without AI tags are grouped by title words (email, database, DNS, 500, website plus a problem word). Drafts carry evidence lines, also added to the summary. A Cloud without v2 ignores the new fields and answers as before.

### Incident Center phase 1: working buttons and auto-close (2026-12-04)

- `lib/IncidentCenterService.php` holds the incident actions: `setStatus()` (Active, Investigating, Monitoring, Resolved, with who and a note), `broadcastTargets()` (preview: send or skip, and why) and `broadcast()` (one `localAPI('AddTicketReply')` per ticket, so clients get the WHMCS email; `{{CLIENT_NAME}}` becomes the first name; closed tickets skipped unless included; a ticket never gets the same message twice), `autoClose()` (no new ticket for `incident_quiet_hours`, default 6 → Monitoring; for `incident_autoclose_hours`, default 24 → Resolved, `auto_closed = 1`).
- `IncidentDetectionService::evaluateClusters()` runs once per cron process behind `DiagnosticLock('incident-eval')`, calls `autoClose()` first, keeps tickets once they joined (`last_ticket_at` moves only when a new one joins), reopens an incident resolved within the auto-close period when new tickets arrive, and numbers incidents `INC-<date>-<6 hex>`. One failing cluster no longer stops the others.
- `lib/IncidentCenterPage.php` renders the open incidents (status form, summary, suggested steps, tickets with links, write → preview → send broadcast, activity) and the resolved history (reopen). `AdminController::incidents()` keeps permission checks and glue only. The header popover escapes incident text.
- Schema (`SchemaManager::ensureIncidentCenterTables()`): `tblsahdevcli_incidents.last_ticket_at` (back-filled from `updated_at`, so incidents stuck open by older versions close after the update), `closed_by`, `auto_closed`; new InnoDB table `tblsahdevcli_incident_events` (status changes, notes, opened, tickets added, broadcasts with a message hash in `ref`).
- The two new settings are in `docs/saas/contracts/settings-registry.json` and the Server health page of `scripts/settings_ui_build.php`; until Sahdev Cloud gets the rebuilt contract files, Cloud ignores them and the defaults apply.
- Test: `scratch/test_incident_center.php` (SQLite, needs illuminate/database through `SAHDEV_VENDOR`); CI installs it in the diagnostics workflow. Plan for phases 2 to 4: sahdev-main `docs/incident-center-rework.md`.

### WHMCS as a bridge to Sahdev Cloud (2026-12-01)

- Sahdev Cloud owns the AI settings, prompts, intents, runbooks, providers, usage and billing. The WHMCS settings, AI Providers, Prompts & Personas, Intents, Knowledge Base (runbooks) and Copilot Widget Appearance pages are gone; old links (`AdminController::CLOUD_PAGES`) land on an "Open in Sahdev Cloud" card, and the nav has a **Sahdev Cloud** group of portal links.
- The default page (`?action=settings`) is now **AI Models** (`lib/Cloud/BridgePage.php`): a model and (default, Copilot, live chat, planner) a fallback per AI task, plus "one model for all tasks". Only `ProviderPicker::pickable()` rows are offered: the Cloud model library (`cloud_model_id`) and own providers while Cloud's library `byok` flag (`tblsahdevcli_settings.cloud_byok`) is not 0. Labels show model name and model ID, never the vendor. Saving goes up as Cloud routes through the `sahdevcloud_output` page wrapper; views pull Cloud's routes back.
- `sahdevcloud_output` and the cron (`CloudLogShipper::cronTick`) pull `CloudSync::MIRROR` (settings plus the whole library) so the local copies stay current without the old editor pages.
- Trimmed pages keep what WHMCS owns: Client Live Chat (sessions, website data sources, embed code), Autopilot (run log, test runner, tone/max urgency/draft mode), Diagnostic Tools (diagnostic policy, diagnostic prompts, log cleanup), Cron Center (run/test/status; settings read-only). Install-only settings (attachments dir, scrub flags, hosting context) and the test push sit on AI Models.
- Parity: `php scripts/record_bridge.php` records the removals ("moved to Cloud: <url>") in `docs/saas/parity-manifest.json`.

### Sahdev Cloud picks and runs the diagnostic tests (2026-12-03)

- `DiagnosticWorkflow::run()` still finds the target and the intent and applies the local switches (emergency stop, channel off, disabled tools, target filters). `cloudChecks()` then makes one `diagnostics/run` call: Cloud picks the method (Fast rules, AI check, AI decides, or Auto) and runs the tests at the same time. The result shape is unchanged.
- "Today's way" (`install`) or an older Cloud (404) keeps the local flow. That answer is remembered for 5 minutes per channel in `tblsahdevcli_diagnostic_state`. A timeout or an error from Cloud reports the tests as unavailable; the local flow does not start after the time is spent.
- Channels: `tickets` (panel), `autopilot` (auto-reply and auto-draft, option `automatic`) and `livechat`. Each has its own setting on the Cloud Diagnostics page.
- The address: `pick()` joins the same site written twice and prefers the customer's own domains. A ticket with several sites uses the first and tells the AI which were not checked; live chat asks. A ticket message without an address uses the saved one, then earlier customer messages, the subject and the linked service.
- Ticket panel: the "Test method" list (`#sahdev_diagnostic_method`) is filled by the AJAX action `get_diagnostic_method` (permission `PERM_TOOLS_EXECUTE`). A chosen method applies to that run only, is posted as `diagnostic_method`, and skips the reply cache. `diagnostic_line` in the answer says what happened.
- Customer text goes to Cloud through `CaseTimeline::outbound()` (secrets redacted, personal data scrubbed in compliance mode).
- No schema change. Tests: `scratch/test_diagnostic_workflow.php`.

### Runbook and updates live in Sahdev Cloud (2026-12-02)

- Cloud adds the runbook and the live updates to every prompt. `RagKnowledgeService` no longer searches `knowledgebase/*.txt`, which repeated the runbook in ticket context. The mirrored files stay for the import check only.
- Updates have no local copy. Portal links: `/portal/sahdev/runbook/runbook` and `/portal/sahdev/runbook/updates`.

### Case Timeline broader context (2026-11-29)

- Four optional read-only sources in `lib/CaseTimelineSources.php`, each a policy toggle on `?action=timeline_settings` (off by default): `status_log` (`tblticketlog` status/priority/department/assignment/close/reopen/merge lines only; any line mentioning a note is skipped), `telemetry` (cached `tblsahdevcli_server_telemetry` for the linked service's server: reachability, load, flagged outages/warnings, last poll; never account lists), `incidents` (active `tblsahdevcli_incidents` containing the ticket), `related` (same client's non-closed tickets within `related_days`, default 30: subject/status/date only).
- Each source has its own AI opt-in (`ai_status_log`, `ai_telemetry`, `ai_incidents`, `ai_related`, off by default) that applies only when the existing master `ai` opt-in is on. With all of them off, `CaseTimeline::promptBlock()` output is unchanged. New keys live in the existing JSON policy, so there's no schema change.
- `get_case_timeline` now returns `CaseTimeline::view()`, which is `read()` plus `CaseTimelineInterpreter::decorate()`: per-event `badge {tone,label}`, readable tool titles, and a `state[]` current-state summary (ticket, service, domain expiry, server health with a stale flag, incidents, latest check per tool, related count). The response is additive. `read()`/`promptBlock()` never include badges or state. Live refresh is unchanged: no polling.
- UI (`ui/case-timeline.js/.css`): a "Current state" card grid with tone badges, an other-open-tickets list, raw config under "Recorded configuration", event badges, and Status/Incidents filters when those events exist.
- Tests: `scratch/test_case_timeline.php`, `scratch/test_case_timeline_ui.cjs`.

### Copilot widget appearance (2026-11-29)

- Admin page `?action=copilot_widget_settings` (Operations & Automation → Copilot Widget Appearance), gated by `PERM_COPILOT_USE` + `PERM_SETTINGS_MANAGE`.
- Config lives in the new nullable column `tblsahdevcli_settings.copilot_widget_json` (added by `SchemaManager::ensureSettingsColumns()`), owned by `lib/CopilotWidget.php` (`defaults`, `normalize`, `load`, `save`, `fromPost`, `css`, `handleSettingsPost`, `renderSettingsPage`).
- Global: colors (follow admin theme or custom accent/launcher colors), panel corner radius, launcher label, quick prompt chips, Ctrl/Cmd+Space shortcut on/off.
- Per device (desktop > 1024px, tablet 641–1024px, phone ≤ 640px): launcher shape (pill/circle/hidden), size, corner position, offsets, what the pill shows (label, shortcut hint, visitor badge), and panel mode (popup/side panel/bottom sheet/full screen) with width, height and sheet height.
- `sahdevcloud_render_admin_copilot_drawer()` adds class `sdv-cw` to the launcher and drawer and appends `CopilotWidget::css()`; all values are clamped/whitelisted before reaching CSS. An empty column keeps the previous desktop/tablet look; phones default to a circle launcher and bottom sheet.
- Test: `scratch/test_copilot_widget.php` (in the diagnostics CI job).

### Admin Ops Copilot, database access and rollback (November 2026)

`hooks.php::sahdevcloud_render_admin_copilot_drawer()` and `AdminController::admin_copilot()` post to the existing authenticated, permission-checked AJAX handler with the WHMCS plain CSRF token. `CopilotPresentation` loads the shared DOM-based Markdown, linked record and action-plan renderer in `ui/copilot.js` / `ui/copilot.css`. Both new and restored replies use it. Raw HTML and unsafe URL schemes are never rendered. Copilot requests bypass Ticket AI initialization; the drawer retains the server-issued session UUID. Provider failures preserve completed result cards only while their access policy still matches.

`CopilotDatabasePolicy` enforces explicit, default-deny grants for every WHMCS admin role, including role 1. Configure **Settings → Copilot Database Access** (`action=copilot_access`). The global switch, resource operations, readable/writable fields, client ID scope, exact allowed-value rules and 1–50 record page cap are enforced in PHP independently of prompts. Writes require readable evidence; create/delete require the complete supported record. Existing feature permissions (`copilot_use`, `ops_execute`, `ops_rollback`, `settings_manage`, `audit_manage`) apply in addition. Unknown identities, disabled admins and permission-storage errors fail closed. An admin-area constant or a role name containing “admin” no longer grants authority. Settings saves use CSRF, revision checks, a transaction and an audit event.

`CopilotRecords` provides counted, paged client/invoice/service/product/ticket results with verified WHMCS record URLs and related client/product links. `database_select` supports parameterized equality filters on allowed fields; arbitrary SQL and table names are not accepted. `database_capabilities` reports the current policy. Sensitive credentials and raw gateway payloads are excluded. `ChatService` supports dependent tools (for example, client lookup followed by invoices) within six provider rounds/twelve calls and retains verified record IDs in follow-up context. The SSE path uses the same buffered orchestrator. Prior assistant messages without a matching policy fingerprint are withheld from display and model context; access changes during a provider request also withhold its output.

**Activity log and Trace billing (6.10.19, read only).** Three more select-only resources, off for every role until granted: `transactions` (`tblaccounts`), `invoice_items` and `activity_log` (`tblactivitylog`). A resource may name `optional` columns (left out of reads when this WHMCS lacks them, `missingFields()`) and `redact` columns (`redactRows()` hides passwords, keys and tokens; every read of such a resource must pass it). `activity_search` (`CopilotRecords::activity()`) filters by client, person, text and dates; without a client it covers 30 days. `billing_trace` (`lib/BillingTrace.php`) cross-checks one client (newest 200 invoices) or one invoice and returns findings (Problem / Check / Info), a timeline and `not_checked`; all sums are done in cents in PHP, never by the AI. It needs `invoices` and `transactions` with all fields; clients, credit history and invoice lines are optional and reported as not checked when denied. WHMCS 9 books credit and debit notes as `tblaccounts` rows with a `billingnoteid`, WHMCS 8 lowers the invoice total by the credit used; in both, owed = total - (money in - money out). Checked on a live WHMCS 9 (2026-12-22): credit notes are money in, debit notes money out, the formula equals the Balance WHMCS shows for paid, unpaid, cancelled and refunded invoices, and credit use and overpayments still write credit history lines that name the invoice. The column name `billingnoteid` was not seen directly, so rows whose text starts with "Applied Credit Note" or "Applied Debit Note" count as notes too. Test: `scratch/test_billing_trace.php` (SQLite, and MariaDB in CI).

`SafeOpsService` delegates to `CopilotOperationService` for saved, server-generated proposals. Supported mutations include client/ticket notes (including note CRUD), selected client/ticket metadata, service/invoice notes, cancelling unpaid invoices, and adding client credit. Credit changes include both balance and ledger rows and guard the client's currency. Core-record creation/deletion, payment posting, provisioning and package changes stay in native WHMCS workflows. Direct edits intentionally do not run lifecycle hooks or notifications, as stated on every plan.

Each proposal expires after 30 minutes and is bound to the actor, session, exact parameters and effective policy. The card shows every affected field, old/new value, related record, expiry and rollback behavior before approval. Deletion requires the current admin password; five failed attempts within 15 minutes block further attempts temporarily. Passwords are never journaled. Target tables, parent-reference tables, settings, proposals, journal and event tables must use InnoDB. Existing engines are not converted automatically; unsupported engines block mutations with a specific error.

Execution locks and revalidates the saved plan, policy and target rows; changes, full before/after evidence, proposal consumption and success event commit in one transaction. Duplicate approvals are idempotent. Rollback checks current permissions, scope, allowed values, parent records and saved post-state, and restores all listed rows in one transaction. It removes created rows by exact ID and restores deleted notes under their original IDs. Later edits, reused IDs, missing parents or any journal/audit failure abort the entire transaction. Atomicity applies to one approved card; separate cards are separate transactions. Legacy operations without a verified version-2 database plan require manual review.

`SchemaManager` adds `copilot_database_policy_json`, message columns `result_cards_json` / `copilot_access_fingerprint`, and InnoDB tables `tblsahdevcli_ops_proposals` / `tblsahdevcli_ops_events`. It preserves the existing journal and adds no destructive production-data migration. The Journal tab records queries, plans, approvals, failures, rollback and policy changes with actor/role/time and complete evidence. Audit/settings managers may inspect all evidence; other admins see their own records, with details withheld after access changes. Events are append-only through the application, not tamper-proof against a database administrator.

`financial_metrics` additionally requires `metrics_view` and unscoped read access to its input fields. Queries use a single WHMCS currency (default or explicit `currency_id`). MRR covers active hosting services; paid values are invoice totals including tax, rather than net receipts. `open_tickets` applies the ticket resource policy and paging limit.

Regressions: `php scratch/test_copilot.php`, `php scratch/test_copilot_database.php` (real SQLite transactions), `node scratch/test_copilot_ajax.cjs`, and `node scratch/test_copilot_ui.cjs` (optional `SAHDEV_PLAYWRIGHT` / `SAHDEV_BROWSER_EXECUTABLE`). `scratch/test_copilot_mysql.php` exercises real InnoDB transactions, concurrent processes and injected failures; it accepts only a loopback database named `sahdev_copilot_test` or a suffixed variant via `SAHDEV_COPILOT_MYSQL_DSN`, with test user/password environment variables. CI runs PHP 7.4/8.2, browser flows and a disposable MariaDB service. Fixtures do not validate production provider credentials, installation-specific schema extensions or live WHMCS native workflows.

**Sahdev** is a WHMCS Addon Module that injects AI intelligence directly into the WHMCS admin ticket view. It connects to large language model (LLM) providers (Google Gemini, local LM Studio / OpenAI-compatible endpoints, or Replicate) to:

- Analyze support tickets and generate structured JSON analysis (`ROOT_CAUSE`, `RESPONSIBILITY`, `RISK_LEVEL`, `INTERNAL_ACTION_PLAN`, `CLIENT_REPLY`)
- Generate and manage AI ticket summaries (token optimization)
- Analyze client history for context-aware replies
- Rewrite/expand admin draft replies
- Score reply quality (QA)
- Search and save canned responses and KB articles
- Manage all prompt templates from the backend (Prompt Library)
- Track analytics, token usage, and AI audit trails

**Requirements:** WHMCS 8.x, PHP 7.4+, MySQL

---

## 2. Directory Structure

```
sahdev/                          ← WHMCS module root (modules/addons/sahdevcloud/)
├── CODEBASE.md                  ← This file (developer reference)
├── README.md                    ← End-user setup guide
├── NextUpgradePlan.md           ← Future feature ideas backlog
├── sahdev.php                   ← WHMCS module entry: config, activate, deactivate, output, routing
├── ajax.php                     ← Secured AJAX endpoint (all frontend-to-backend calls)
├── hooks.php                    ← WHMCS hook: injects AI panel HTML+JS into ticket view
├── lib/
│   ├── AIProviderInterface.php  ← Contract interface all AI providers must implement
│   ├── GoogleAIProvider.php     ← Google Gemini (generateContent API) implementation
│   ├── LMStudioAIProvider.php   ← OpenAI-compatible local/remote API implementation
│   ├── ReplicateAIProvider.php  ← Replicate.com Predictions API implementation
│   ├── TicketDataExtractor.php  ← Secure WHMCS ticket context extractor
│   ├── AdminPreferences.php     ← Per-admin feature flags, default provider/tone; used by ajax + hooks
│   └── AIController.php         ← Core orchestrator: all public feature methods
├── controllers/
│   └── AdminController.php      ← Admin backend UI: settings, providers, prompt manager, analytics
└── knowledgebase/               ← .txt rule files appended to system prompt automatically
    └── *.txt
```

---

## 3. Architecture Overview

```
Browser (WHMCS Admin Ticket Page)
         │
         │ hooks.php injects HTML panel + JavaScript
         │
         ▼
┌─────────────────────────────────────────┐
│  sahdev-ai-panel (HTML)                 │
│  + JavaScript in hooks.php              │
│  - Intent selector, tone, intensity      │
│  - Summary panel, History panel          │
│  - Canned/KB search panel                │
└───────────────┬─────────────────────────┘
                │ AJAX POST to ajax.php?sahdev_act=ajax_handler
                ▼
┌─────────────────────────────────────────┐
│  ajax.php                               │
│  - Validates session (admin only)        │
│  - Routes action → AIController method  │
└───────────────┬─────────────────────────┘
                │
                ▼
┌─────────────────────────────────────────┐
│  AIController (lib/AIController.php)    │
│  - loadSettings() → loads DB settings   │
│  - loadPromptTemplates() → prompt lib   │
│  - TicketDataExtractor → ticket context │
│  - Cache check (tblsahdevcli_cache)        │
│  - AI Provider call                      │
│  - Audit + Quality Score logging        │
└────────┬────────────────────────────────┘
         │
         ├── GoogleAIProvider   → Google Gemini REST API
         ├── LMStudioAIProvider → OpenAI-compatible (local or remote)
         └── ReplicateAIProvider → Replicate.com Predictions API

Admin Backend (sahdev.php → AdminController.php)
         │
         └── Settings, Providers, Prompt Manager, Summaries, Audit Trail, Analytics
```

### Key Design Principles

| Principle | Implementation |
|---|---|
| Database-driven prompts | All 7 prompt types stored in `tblsahdevcli_prompt_templates` |
| Response caching | SHA-256 hash of inputs → `tblsahdevcli_cache` |
| Token optimization | AI Summary replaces full message history in prompts |
| Provider abstraction | All providers implement `AIProviderInterface` |
| Inline DB migrations | `ensureSchemaIntegrity()` + `try/catch` column checks |
| CSRF protection | `generate_token()` / `check_token()` on all forms |
| PII scrubbing | Optional compliance mode via `TicketDataExtractor::scrubPII()` |
| Fallback providers | Primary fails → automatic switch to configured fallback |

---

## 4. File-by-File Reference

### 4.1 `sahdev.php` — Module Bootstrap & DB Schema

**Role:** WHMCS addon module entry point. Defines 4 required module functions and handles admin backend routing.

#### Key Functions

| Function | Description |
|---|---|
| `sahdevcloud_config()` | Returns WHMCS module metadata (name, version `2.0.0`, access control) |
| `sahdevcloud_activate()` | Creates ALL database tables on first activation. Also handles inline migrations for updates |
| `sahdevcloud_deactivate()` | Currently a no-op (tables preserved intentionally) |
| `sahdevcloud_output($vars)` | Admin backend entry point — loads `AdminController`. Routes via `$_GET['action']` |

#### Tables Created on Activation (see §5 for full schema)

- `tblsahdevcli_settings`
- `tblsahdevcli_providers`
- `tblsahdevcli_logs`
- `tblsahdevcli_cache`
- `tblsahdevcli_rate_limit`
- `tblsahdevcli_summaries`
- `tblsahdevcli_historical_context`
- `tblsahdevcli_audit_trail`
- `tblsahdevcli_quality_scores`
- `tblsahdevcli_canned_responses`
- `tblsahdevcli_client_context_cache`

#### Admin Backend Routing

`sahdev.php` routes `$_GET['action']` to `AdminController` methods:

```
action (none / '')       → AdminController::index()         [Dashboard]
action=settings          → AdminController::settings()
action=providers         → AdminController::providers()
action=add_provider      → AdminController::addProvider()
action=edit_provider     → AdminController::editProvider()
action=delete_provider   → AdminController::deleteProvider()
action=prompt_manager    → AdminController::prompt_manager()
action=knowledgebase     → AdminController::knowledgebase()
action=summaries         → AdminController::summaries()
action=audit_trail       → AdminController::auditTrail()
action=analytics         → AdminController::analytics()
```

---

### 4.2 `ajax.php` — AJAX Endpoint

**URL:** `addonmodules.php?module=sahdevcloud&sahdev_act=ajax_handler`

**Auth:** Requires `$_SESSION['adminid']` — returns 403 if not set.
**Method:** POST only — returns 405 on GET.
**Output:** Always `Content-Type: application/json`.

#### Input Parameters

| Parameter | Type | Description |
|---|---|---|
| `action` | string | Route selector (see AJAX API Reference §6) |
| `ticket_id` | int | WHMCS ticket ID (required for most actions) |
| `tone` | string | AI tone: Professional, Technical, Friendly, Strict, Custom |
| `instruction` | string | Optional admin override instruction |
| `intensity` | int (1–5) | Dive intensity; 4–5 appends detailed instruction to prompt |
| `intent` | string | Reply intent: AUTO, RESOLVE, INVESTIGATE, MORE_INFO, GUIDE, OUT_OF_SCOPE, DUPLICATE |
| `use_summary` | bool | Whether to use AI summary instead of full history |
| `include_historical_context` | bool | Whether to inject historical client context |
| `force_regenerate` | bool string | Skip cache and regenerate |
| `force_fallback` | bool string | Skip primary provider and use fallback |

#### Auto-migration Guard

`ajax.php` runs a quick `tblsahdevcli_providers/tblsahdevcli_settings` existence check and calls `sahdevcloud_activate()` if tables are missing — ensuring AJAX never crashes after a code update without re-activation.

---

### 4.3 `hooks.php` — Frontend Panel

**Hook:** `AdminAreaViewTicketPage` — injects HTML + JS directly into WHMCS admin ticket pages.

#### Panel Sections

| Section | Element ID | Description |
|---|---|---|
| Main AI Panel | `#sahdev-ai-panel` | Intent buttons, tone, intensity, custom instruction, Analyze button |
| AI Snapshot | `#sahdev-snapshot-outer` | Auto-loads cached analysis on page load (if `auto_analyze_on_load=1`) |
| AI Summarizer | `#sahdev-summarizer-outer` | Generate/view/delete AI ticket summary |
| Canned/KB Search | `#sahdev-canned-outer` | Fuzzy search across canned responses, WHMCS predefined replies, and KB articles |
| Historical Context | `#sahdev-history-outer` | Analysis of client's past N tickets |

#### Key JavaScript Functions

| Function | Description |
|---|---|
| `insertSahdevToTinyMce()` | Inserts generated reply HTML into TinyMCE editor or raw textarea |
| `copySahdevReply()` | Copies reply to clipboard (HTML → plain text) |
| `executeBackendGoogleCall()` | Makes server-side call (`action=analyze_ticket`) for Google/Replicate providers |
| `executeLocalLMStudioCall()` | Makes direct browser-to-LMStudio `fetch()` call — avoids PHP timeout for local models |
| `saveResponseToBackend()` | POSTs LM Studio result to `action=save_response` for caching and logging |
| `renderSahdevResults()` | Populates all output elements with AI response fields |
| `robustJsonParse()` | 5-stage JSON recovery parser: direct → strip fences → brace extract → repair truncated → regex fallback |
| `repairTruncatedJson()` | Stack-based incomplete JSON fixer (closes open strings/arrays/objects) |
| `buildPromptText()` | Replicates server-side prompt building in JavaScript for LM Studio `get_payload` flow |

#### LM Studio Context Window Guard

Before calling LM Studio, the JS enforces a conservative 4096 token context budget:
- Reserves `max_tokens` for output
- Truncates `systemMessage` if > 40% of budget
- Truncates `promptText` if remainder overflows
- Logs a console warning when trimming occurs

---

### 4.4 `lib/AIProviderInterface.php`

**Namespace:** `SahdevCloud\Lib`

**Contract** all AI providers must implement:

```php
interface AIProviderInterface {
    generateResponse(array $context, array $settings, string $tone, string $customInstruction): array
    getLastTokenUsage(): int
    getLastTokenDetails(): array          // ['input' => int, 'output' => int]
    getProviderType(): string             // 'google' | 'lmstudio' | 'replicate'
    getName(): string
    getApiUrl(): string
    getAvailableModels(string $apiKey): array
}
```

**`generateResponse()` contract:** Must return an associative array with at minimum these keys:

```php
[
    'ROOT_CAUSE'           => string,
    'RESPONSIBILITY'       => string,   // Client | Host | 3rd Party
    'RISK_LEVEL'           => string,   // Low | Medium | High | Critical
    'INTERNAL_ACTION_PLAN' => string,
    'CLIENT_REPLY'         => string,
]
```

Optional scoring fields: `SCORE`, `CLARITY`, `TONE_SCORE`, `COMPLETENESS`, `REPLY_NOTES` (all int or string).

---

### 4.5 `lib/GoogleAIProvider.php`

**Class:** `SahdevCloud\Lib\GoogleAIProvider implements AIProviderInterface`

**API:** Google Generative Language REST API
**Endpoint pattern:** `https://generativelanguage.googleapis.com/v1beta/{model}:generateContent?key={apiKey}`

#### Key Behaviors

- Sends `systemInstruction.parts[0].text` as system prompt (Gemini API format)
- Sends `contents[0].parts` as array of text/inline_data items (supports images as base64 inline_data)
- Requests `responseMimeType: "application/json"` for structured output
- Reads `candidates[0].content.parts[0].text` for the response
- Retry loop: 1 retry on failure with 2s sleep
- Strips `<think>...</think>` blocks (DeepSeek model compat)
- Strips markdown code fences from response

#### Model Support

Any `models/gemini-*` identifier. Flash models recommended for speed; Pro models for accuracy.

---

### 4.6 `lib/LMStudioAIProvider.php`

**Class:** `SahdevCloud\Lib\LMStudioAIProvider implements AIProviderInterface`

**API:** OpenAI-compatible chat completions (`/v1/chat/completions`)
**Auth:** `Authorization: Bearer {apiKey}` (defaults to `'local'` if key is empty)
**Timeout:** 120 seconds (local models can be slow)

#### Key Behaviors

- Auto-appends `/v1/chat/completions` if user only provides base URL
- Sends `response_format: {"type": "json_object"}` for LM Studio v1-compatible endpoints
- Reads `choices[0].message.content`
- Strips `<think>...</think>` (DeepSeek-R1 format)
- Strips markdown code fences
- Model discovery via `/v1/models` endpoint

**Important:** For LMStudio type providers, the actual AI call is made **by the browser** (JavaScript `fetch()`), not from the PHP backend, to avoid server-side timeouts on long local model inference. The PHP backend returns a payload via `get_payload`, the browser calls LM Studio directly, then POSTs the result back via `save_response`.

---

### 4.7 `lib/ReplicateAIProvider.php`

**Class:** `SahdevCloud\Lib\ReplicateAIProvider implements AIProviderInterface`

**API:** Replicate Predictions API (`POST /v1/models/{owner}/{model}/predictions`)
**Auth:** `Authorization: Bearer {apiKey}` + `Prefer: wait=60` (sync mode)
**Timeout:** 120s per request; poll interval 2s, max 60 polls (120s max wait)

#### Key Behaviors

- Uses `Prefer: wait=60` header for synchronous response (avoids polling when model responds fast)
- Falls back to polling `result['urls']['get']` if status is `starting` or `processing`
- Gemini models on Replicate: strips `system_prompt` (unsupported), maps `max_tokens` → `max_output_tokens`, prepends system instruction into prompt
- Output can be string, array of string tokens (joined), or structured JSON
- Estimates token usage via character count ÷ 4 (Replicate doesn't always report usage)
- Returns `['__raw_text__' => ...]` if output is not JSON (freeform rewrite mode)

---

### 4.8 `lib/TicketDataExtractor.php`

**Class:** `SahdevCloud\Lib\TicketDataExtractor`
**Namespace:** `SahdevCloud\Lib`

Extracts all ticket context securely using Capsule ORM (no raw SQL).

#### Constructor

```php
__construct(int $ticketId, int $adminId = null)
```

#### Main Method

```php
getContext(bool $scrubPII = false): array
```

Returns:

```php
[
    'subject'             => string,    // tbltickets.title
    'priority'            => string,    // tbltickets.urgency
    'department'          => string,    // tblticketdepartments.name
    'client_name'         => string,    // tblclients.firstname + lastname (or ticket.name)
    'services_summary'    => string,    // Active services (tblhosting JOIN tblproducts), max 5
    'messages'            => array,     // [{date, message, admin: bool}], newest 10, capped 3k chars each
    'attachments_text'    => string,    // Content of .txt/.log/.csv/.json etc. files ≤1MB
    'attachments_images'  => array,     // [{url: base64DataUri, source: string}], max 3
    'admin_signature'     => string,    // tbladmins.signature (sanitized HTML)
]
```

#### Attachment Directory Resolution (5-step fallback)

1. `tblsahdevcli_settings.custom_attachments_dir` (admin override)
2. `$attachments_dir` global PHP variable
3. `configuration.php` include
4. `tblconfiguration WHERE setting = 'Attachments_Dir'`
5. `{whmcs_root}/attachments`

#### Image Extraction

- Parses attachment files for `.png/.jpg/.jpeg/.gif/.webp` — reads and base64-encodes (≤5MB)
- Extracts direct image URLs from message text via regex
- Parses `prnt.sc` screenshot links (fetches the page and extracts the actual image URL)
- Fetches remote URLs via cURL `User-Agent: Chrome` (prevents 403 from CDNs)

#### PII Scrubber (`scrubPII()`)

Controlled by `tblsahdevcli_settings` columns:

| Column | Redacts |
|---|---|
| `scrub_cc` | Credit card numbers (13–16 digits) |
| `scrub_emails` | Email addresses |
| `scrub_ips` | IPv4 addresses |
| `scrub_passwords` | `password: xxx`, `pass: xxx`, `pwd: xxx` patterns |

---

### 4.9 `lib/AIController.php`

**Class:** `SahdevCloud\Lib\AIController`
**Namespace:** `SahdevCloud\Lib`

The core business logic orchestrator. Instantiated per-request in `ajax.php`.

#### Constructor

```php
__construct(int $ticketId, int $adminId)
```

Calls `loadSettings()` which:
1. Runs auto-migration check (calls `sahdevcloud_activate()` if tables are missing)
2. Loads `$this->settings` from `tblsahdevcli_settings` (cast to array)
3. Calls `loadPromptTemplates()` — loads prompt library from DB
4. Initializes primary AI provider from `tblsahdevcli_providers`
5. Initializes optional fallback provider

#### Properties

| Property | Type | Description |
|---|---|---|
| `$ticketId` | int | Current ticket ID |
| `$adminId` | int | Active admin ID |
| `$provider` | AIProviderInterface | Primary AI provider instance |
| `$fallbackProvider` | AIProviderInterface\|null | Fallback provider instance |
| `$settings` | array | Global settings from `tblsahdevcli_settings` + injected provider fields |
| `$promptTemplates` | array | All prompt keys loaded from `tblsahdevcli_prompt_templates` |

#### Public Methods

| Method | Returns | Description |
|---|---|---|
| `getAnalysis(tone, instruction, forceRegen, forceFallback, intent, useSummary, includeHistory)` | array | Full server-side ticket analysis (Google/Replicate). Checks cache, calls provider, saves cache, logs audit |
| `getPayload(tone, instruction, forceRegen, intent, useSummary, includeHistory)` | array | Returns config + context for browser-side LM Studio execution. Cache-first. |
| `saveResponse(hashSignature, response, tokenUsage, execTime, tokenDetails)` | array | Persists LM Studio response (browser-generated) to cache + logs |
| `generateSummary()` | array | AI-summarizes full ticket conversation. Saves to `tblsahdevcli_summaries` |
| `getSummary()` | string\|null | Returns existing summary text for ticket |
| `deleteSummary()` | array | Deletes saved summary |
| `generateHistoricalContext(int $limit)` | array | Analyzes client's past N tickets. Saves to `tblsahdevcli_historical_context` |
| `getHistoricalContext()` | string\|null | Returns saved historical context |
| `deleteHistoricalContext()` | array | Deletes saved historical context |
| `rewriteReply(draft, tone, instruction)` | array | Server-side draft expansion (Google/Replicate only) |
| `getRewritePayload(draft, tone, instruction)` | array | Returns rewrite prompt payload for browser LM Studio call |
| `scoreReply(replyText, isAiGenerated)` | array | QA scoring of a reply — returns JSON with SCORE, CLARITY, TONE_SCORE, COMPLETENESS, REPLY_NOTES |
| `generateCannedTemplate(draftText)` | array | Generalizes a draft into a reusable canned response template |
| `saveCannedResponse(title, templateText)` | array | Saves generalized template to `tblsahdevcli_canned_responses` |
| `saveKbArticle(title, templateText)` | array | Saves template as WHMCS KB article (creates Sahdev-tagged category) |
| `searchCannedResponses(query)` | array | Fuzzy LIKE search across canned responses, WHMCS predefined replies, and KB |
| `getAnalyticsData()` | array | Returns analytics object for dashboard charts |

#### Private Methods

| Method | Description |
|---|---|
| `loadSettings()` | Boots settings + providers. Auto-migrates DB if needed |
| `loadPromptTemplates()` | Loads all 7 prompt types from `tblsahdevcli_prompt_templates` with hardcoded fallback |
| `initializeProvider($providerData)` | Factory — creates GoogleAIProvider, LMStudioAIProvider, or ReplicateAIProvider |
| `checkRateLimit()` | Checks per-admin rate limit (currently soft, logs only) |
| `incrementRateLimit()` | Upserts `tblsahdevcli_rate_limit` counter |
| `buildIntentDirective(string $intent): string` | Returns a text directive block for the given intent (injected as top-priority instruction) |
| `logRequest(context, response, tokens, time, error)` | Inserts row to `tblsahdevcli_logs` |
| `logAuditEntry(type, prompt, response, tokens, time, provider)` | Inserts full prompt+response to `tblsahdevcli_audit_trail` |

#### Intent Directives (built by `buildIntentDirective`)

| Intent | Text Injected |
|---|---|
| `AUTO` | (none — AI decides) |
| `RESOLVE` | "Issue confirmed resolved. CLIENT_REPLY must close the ticket professionally." |
| `INVESTIGATE` | "Currently investigating. CLIENT_REPLY must acknowledge and set expectations." |
| `MORE_INFO` | "CLIENT_REPLY must request specific additional information." |
| `GUIDE` | "CLIENT_REPLY must guide the client step-by-step to self-resolve." |
| `OUT_OF_SCOPE` | "Issue is outside scope. CLIENT_REPLY must decline politely and redirect." |
| `DUPLICATE` | "This is a duplicate ticket. CLIENT_REPLY must note this and reference original." |

#### Caching Logic

Hash inputs: `[subject, messages[], tone, customInstruction, intent, model_name, system_prompt]`
→ SHA-256 → check `tblsahdevcli_cache WHERE ticket_id = X AND hash_signature = Y`

If found and `force_regenerate=false` → return cached `ai_response` JSON.
If not found → call provider → insert new cache row.

---

### 4.10 `controllers/AdminController.php`

**Class:** `AdminController` (no namespace)

Renders all admin backend pages. Loaded and instantiated in `sahdev.php::sahdevcloud_output()`.

#### Constructor

```php
__construct(array $moduleVars)
```

Calls `ensureSchemaIntegrity()` on every page load — runs inline migrations for missing columns/tables.

#### Page Methods

| Method | URL Action | Description |
|---|---|---|
| `index()` | (default) | Dashboard: stats cards, quick settings toggle |
| `settings()` | `action=settings` | General settings: temperature, max tokens, tone default, system prompt, feature toggles |
| `providers()` | `action=providers` | List all AI providers; set primary/fallback |
| `addProvider()` | `action=add_provider` | Add new provider (google, lmstudio, replicate) |
| `editProvider()` | `action=edit_provider` | Edit existing provider config |
| `deleteProvider()` | `action=delete_provider` | Remove provider |
| `prompt_manager()` | `action=prompt_manager` | **Prompt Template Library** — see §7 |
| `knowledgebase()` | `action=knowledgebase` | Manage `.txt` rule files in `knowledgebase/` dir |
| `summaries()` | `action=summaries` | CRUD view of all saved AI summaries |
| `auditTrail()` | `action=audit_trail` | View + delete audit trail entries |
| `analytics()` | `action=analytics` | Charts + stats: token usage, response times, quality scores |

#### Schema Integrity (`ensureSchemaIntegrity()`)

Called on constructor. Uses try/catch to check if critical columns exist and creates them if not. Also creates `tblsahdevcli_prompt_templates` and `tblsahdevcli_prompt_presets` tables if missing, seeding defaults.

---

## 5. Database Schema

### `tblsahdevcli_settings`

Global configuration. Always has exactly 1 row (id=1).

| Column | Type | Default | Description |
|---|---|---|---|
| `id` | int PK | auto | — |
| `primary_provider_id` | int | 1 | FK → tblsahdevcli_providers.id |
| `fallback_provider_id` | int | null | FK → tblsahdevcli_providers.id |
| `temperature` | decimal(3,2) | 0.70 | LLM temperature |
| `max_tokens` | int | 2048 | Max output tokens |
| `tone_default` | varchar | Professional | Default tone |
| `system_prompt` | text | (see sahdevcloud_activate) | Global system persona (synced from prompt library) |
| `user_prompt_template` | longtext | (default template) | Main analysis prompt (synced from prompt library) |
| `max_messages` | int | 10 | Max recent messages to send |
| `max_attachment_chars` | int | 5000 | Max extracted characters from attachments |
| `max_images` | int | 3 | Max images analyzed per ticket |
| `auto_analyze_on_load` | boolean | 0 | Auto-snapshot on ticket open |
| `summarizer_enabled` | boolean | 1 | Feature toggle: AI Summarizer |
| `summarizer_threshold` | int | 20 | Min messages to trigger summarizer |
| `compliance_mode` | boolean | 0 | PII scrubbing before sending to AI |
| `pii_scrub_enabled` | boolean | 0 | Additional PII scrub toggle |
| `scrub_cc` | boolean | 1 | Scrub credit card numbers |
| `scrub_emails` | boolean | 1 | Scrub email addresses |
| `scrub_ips` | boolean | 1 | Scrub IPv4 addresses |
| `scrub_passwords` | boolean | 1 | Scrub password patterns |
| `translation_enabled` | boolean | 0 | (Reserved, not yet implemented) |
| `auto_sentiment` | boolean | 0 | (Reserved) |
| `auto_tagging` | boolean | 0 | (Reserved) |
| `quality_scorer_enabled` | boolean | 1 | Auto-score AI replies |
| `custom_attachments_dir` | varchar(255) | null | Override WHMCS attachments path |
| `context_enrichment_enabled` | boolean | 1 | Global toggle for read-only WHMCS account data enrichment |
| `context_enrichment_max_chars` | int | 2500 | Character cap for the entire services & account enrichment block |
| `context_enrichment_client_profile` | boolean | 1 | Include client status, credit balance, currency, last login, client group |
| `context_enrichment_hosting` | boolean | 1 | Include hosting services, server info, suspend reasons, billing cycles |
| `context_enrichment_domains` | boolean | 1 | Include domains, expiry dates, auto-renew status, DNS add-ons |
| `context_enrichment_addons` | boolean | 1 | Include hosting product addons and status |
| `context_enrichment_ssl` | boolean | 1 | Include SSL certificate orders and issue dates |
| `context_enrichment_invoices` | boolean | 1 | Include recent invoice totals, status, and due dates |
| `context_enrichment_invoice_items` | boolean | 1 | Include line-item breakdown of latest unpaid/recent invoice |
| `context_enrichment_transactions` | boolean | 1 | Include transaction history and lifetime customer spend |
| `context_enrichment_orders` | boolean | 1 | Include recent orders, gateways, linked invoices, fraud check flags |
| `context_enrichment_cancellations` | boolean | 1 | Include active cancellation requests and churn reasons |
| `context_enrichment_quotes` | boolean | 1 | Include active sales quotes, stage, total, and validity dates |
| `context_enrichment_ticket_log` | boolean | 1 | Include ticket journey, department transfers, and status change log |
| `context_enrichment_emails` | boolean | 1 | Include recent system email subjects sent to client |
| `context_enrichment_contacts` | boolean | 1 | Include authorized sub-accounts and portal access contacts |
| `context_enrichment_client_notes` | boolean | 0 | Include internal staff notes on client profile |
| `context_enrichment_activity_log` | boolean | 0 | Include recent client portal activity logs |
| `context_enrichment_custom_fields` | boolean | 1 | Include non-sensitive custom fields on client/product; never the ones marked Admin Only (6.10.20) |
| `context_enrichment_custom_field_allowlist` | text | null | Optional comma-separated allowlist for custom fields |
| `telemetry_enabled` | boolean | 1 | Proactive background polling of server health & account quotas |
| `telemetry_poll_interval_mins` | int | 15 | Polling frequency for server metrics in minutes |
| `incident_detection_enabled` | boolean | 1 | Automatic surge clustering & outage detection |
| `incident_threshold_tickets` | int | 3 | Minimum correlated tickets in window to declare an incident |
| `incident_window_hours` | int | 3 | Rolling time window for ticket surge analysis |
| `incident_new_tickets_only` | boolean | 1 | Count only tickets opened in the window (off: also tickets updated in it) |
| `incident_ignore_departments` | string | '' | Comma-separated department IDs whose tickets never count |
| `incident_baseline_factor` | decimal(4,2) | 2.00 | A server needs this many times its usual ticket count (last 14 days) to count as a surge |
| `rag_knowledge_enabled` | boolean | 1 | Multi-layer RAG search across KBs, runbooks, predefined replies |
| `rag_max_snippets` | int | 3 | Maximum ranked knowledge snippets injected into prompt |
| `created_at`, `updated_at` | timestamps | — | — |

---

### `tblsahdevcli_server_telemetry`

Stores cached server load, reachability status, and per-account disk/quota snapshots fetched using unprivileged / reseller-safe API queries (cPanel/WHM, Plesk, DirectAdmin).

| Column | Type | Description |
|---|---|---|
| `id` | int PK | auto-increment |
| `server_id` | int | FK → `tblservers.id` |
| `server_name` | varchar(128) | Display name of server |
| `server_host` | varchar(255) | Hostname or IP address |
| `server_type` | varchar(32) | cpanel, plesk, directadmin |
| `server_load` | varchar(64) | 1m, 5m, 15m load average string |
| `is_reachable` | boolean | 1 = online and responsive |
| `reachability_error` | varchar(255) | Connection or HTTP error message if unreachable |
| `accounts_data_json` | longtext | JSON array of account quotas, disk usage, and suspension states |
| `server_stats_json` | longtext | JSON object of additional server health indicators |
| `last_polled_at` | timestamp | Timestamp of last poll |

---

### `tblsahdevcli_incidents`

Stores declared outages, server surges, and issue clusters detected by `IncidentDetectionService`.

| Column | Type | Description |
|---|---|---|
| `id` | int PK | auto-increment |
| `incident_num` | varchar(32) | Unique identifier (e.g. `INC-20260902-123`) |
| `title` | varchar(255) | Incident headline |
| `severity` | varchar(16) | `Low`, `Medium`, `High`, `Critical` |
| `status` | varchar(32) | `Possible`, `Active`, `Investigating`, `Monitoring`, `Resolved` |
| `server_id` | int nullable | FK → `tblservers.id` if server-correlated |
| `server_name` | varchar(128) | Associated server display name |
| `cluster_key` | varchar(128) | Deduplication hash / cluster identifier |
| `root_cause_summary` | text | Executive root cause summary |
| `action_plan` | text | Recommended remediation plan for staff |
| `broadcast_template` | text | Ready-to-send broadcast reply template for affected clients |
| `ticket_ids_json` | longtext | JSON array of correlated ticket IDs |
| `detected_at` | timestamp | When the surge was first declared |
| `resolved_at` | timestamp nullable | When marked resolved |
| `source` | varchar(16) | `tickets` (ticket counting), `server_check`, `staff` (6.2.1) |
| `share_with_ai` | boolean | 1 = staff let the ticket AI mention it to clients (6.2.1) |

---

### `tblsahdevcli_knowledge_embeddings`

Stores chunked vector embeddings for multi-layer RAG semantic search.

| Column | Type | Description |
|---|---|---|
| `id` | int PK | auto-increment |
| `source_type` | varchar(32) | `kb`, `runbook`, `predefined`, `golden_ticket` |
| `source_id` | int nullable | ID in source table if applicable |
| `title` | varchar(255) | Title / chunk identifier |
| `content_chunk` | longtext | Text content indexed for retrieval |
| `embedding_vector` | longtext nullable | JSON array of embedding vector floats |

---

### `tblsahdevcli_providers`

One row per AI provider configuration.

| Column | Type | Description |
|---|---|---|
| `id` | int PK | — |
| `name` | varchar | Display name |
| `provider_type` | varchar | `google` \| `lmstudio` \| `replicate` |
| `api_key` | text (encrypted) | API key, stored encrypted via WHMCS `encrypt()` |
| `api_url` | varchar | Base URL for lmstudio/replicate |
| `model_name` | varchar | Model identifier |
| `cost_input_1m` | decimal(10,4) | Cost per 1M input tokens |
| `cost_output_1m` | decimal(10,4) | Cost per 1M output tokens |
| `is_active` | boolean | 1 = active |
| `created_at`, `updated_at` | timestamps | — |

> **Security:** API keys are stored using WHMCS `encrypt()` and decrypted at runtime with `decrypt()`.

---

### `tblsahdevcli_admin_preferences`

Per WHMCS admin (`admin_id` PK → `tbladmins.id`). Stores JSON in `preferences_json`: default AI provider id, optional tone override, and per-feature booleans (see `lib/AdminPreferences.php`). Organization-wide toggles in `tblsahdevcli_settings` are a ceiling — staff cannot enable a feature the org disabled. Enforced in `ajax.php` and reflected on the ticket panel in `hooks.php`. Admin UI: **Addons → Sahdev → My Preferences** (`AdminController::my_preferences`).

| Column | Type | Description |
|---|---|---|
| `admin_id` | int PK | WHMCS admin user id |
| `preferences_json` | longtext | JSON preferences blob |
| `created_at`, `updated_at` | timestamps | — |

---

### `tblsahdevcli_cache`

Stores AI analysis responses keyed by ticket + input hash.

| Column | Type | Description |
|---|---|---|
| `id` | int PK | — |
| `ticket_id` | int (indexed) | — |
| `hash_signature` | varchar(64) | SHA-256 of serialized inputs |
| `ai_response` | mediumtext | JSON-encoded AI response |
| `created_at` | timestamp | — |

---

### `tblsahdevcli_logs`

Request log (lightweight — no full prompt/response, just metadata).

| Column | Type | Description |
|---|---|---|
| `id` | int PK | — |
| `ticket_id` | int (indexed) | — |
| `admin_id` | int (indexed) | — |
| `request_payload` | mediumtext | JSON with subject + message_count |
| `response_payload` | mediumtext | JSON AI response |
| `token_usage` | int | Total tokens consumed |
| `execution_time_ms` | int | Response time |
| `provider_used` | varchar(32) | Provider name string |
| `used_fallback` | boolean | Was fallback provider used? |
| `is_cached` | boolean | Was this a cache hit? |
| `created_at` | timestamp | — |

---

### `tblsahdevcli_audit_trail`

Full prompts + responses for accountability. Admin-deletable by date range.

| Column | Type | Description |
|---|---|---|
| `id` | int PK | — |
| `ticket_id` | int | — |
| `admin_id` | int | — |
| `action_type` | varchar | `analysis`, `frontend_analysis`, `rewrite`, `summary`, `history`, `score`, `canned` |
| `prompt_sent` | longtext | Full prompt (system + user context JSON) |
| `response_received` | longtext | Full AI response |
| `token_usage` | int | — |
| `execution_time_ms` | int | — |
| `provider_used` | varchar | — |
| `created_at` | timestamp | — |

---

### `tblsahdevcli_summaries`

AI-generated ticket summaries (for token optimization).

| Column | Type | Description |
|---|---|---|
| `id` | int PK | — |
| `ticket_id` | int (unique) | One summary per ticket |
| `admin_id` | int | Admin who generated |
| `summary` | longtext | AI summary text |
| `created_at`, `updated_at` | timestamps | — |

---

### `tblsahdevcli_historical_context`

AI-generated client history analysis (cached per ticket).

| Column | Type | Description |
|---|---|---|
| `id` | int PK | — |
| `ticket_id` | int (unique) | — |
| `admin_id` | int | — |
| `context_text` | longtext | Markdown analysis of past tickets |
| `created_at`, `updated_at` | timestamps | — |

---

### `tblsahdevcli_quality_scores`

AI-assigned quality scores for replies.

| Column | Type | Description |
|---|---|---|
| `id` | int PK | — |
| `ticket_id` | int | — |
| `admin_id` | int | — |
| `score` | int | Overall (0–100) |
| `clarity` | int | Clarity score (0–100) |
| `tone_score` | int | Tone score (0–100) |
| `completeness` | int | Completeness (0–100) |
| `notes` | varchar(500) | AI explanation |
| `is_ai_generated` | boolean | AI reply (1) vs admin draft (0) |
| `created_at`, `updated_at` | timestamps | — |

---

### `tblsahdevcli_canned_responses`

Sahdev-specific canned response templates (separate from WHMCS predefined replies).

| Column | Type | Description |
|---|---|---|
| `id` | int PK | — |
| `title` | varchar | Template title |
| `template_text` | longtext | Template body |
| `created_at`, `updated_at` | timestamps | — |

---

### `tblsahdevcli_rate_limit`

Per-admin request counter.

| Column | Type | Description |
|---|---|---|
| `id` | int PK | — |
| `admin_id` | int (unique) | — |
| `requests_count` | int | Lifetime request count |
| `last_request_at` | timestamp | — |

---

### `tblsahdevcli_client_context_cache`

(Reserved for future per-client context caching)

| Column | Type | Description |
|---|---|---|
| `id` | int PK | — |
| `client_id` | int | — |
| `context_data` | longtext | JSON cache |
| `created_at`, `updated_at` | timestamps | — |

---

### `tblsahdevcli_prompt_templates` *(Added v2.1)*

All editable AI prompts. One row per prompt key.

| Column | Type | Description |
|---|---|---|
| `id` | int PK | — |
| `prompt_key` | varchar(100) UNIQUE | Machine key (see §7) |
| `label` | varchar(200) | Human-readable name |
| `description` | text | What this prompt does |
| `default_content` | longtext | Factory default (never overwritten by edits) |
| `content` | longtext | Currently active prompt text |
| `created_at`, `updated_at` | timestamps | — |

---

### `tblsahdevcli_prompt_presets` *(Added v2.1)*

Named snapshots of entire prompt configurations.

| Column | Type | Description |
|---|---|---|
| `id` | int PK | — |
| `name` | varchar(200) | Preset label |
| `prompt_snapshots` | longtext | JSON object: `{prompt_key: content, ...}` |
| `created_at`, `updated_at` | timestamps | — |

---

## 6. AJAX API Reference

**Base URL:** `addonmodules.php?module=sahdevcloud&sahdev_act=ajax_handler`
**Method:** POST

All responses return `{"status": "success"|"error", ...}`.

### `get_payload`

Returns config + context required for browser-side LM Studio call OR serves cache hit.

**Request:** `action=get_payload`, `ticket_id`, `tone`, `intent`, `instruction`, `intensity`, `use_summary`, `include_historical_context`, `force_regenerate`

**Success Response:**
```json
{
  "status": "success",
  "cached": false,
  "hash_signature": "...",
  "provider": "lmstudio|google|replicate",
  "api_url": "http://localhost:1234/v1/chat/completions",
  "api_key": "...",
  "model": "local-model",
  "temperature": 0.7,
  "max_tokens": 2048,
  "system_prompt": "...",
  "user_prompt_template": "...",
  "context": { "subject": "...", "messages": [...], ... },
  "tone": "Professional",
  "custom_instruction": "...",
  "intent": "AUTO",
  "has_fallback": true,
  "summary_used": false,
  "summary_available": true,
  "message_count": 5,
  "summarizer_threshold": 20
}
```

### `analyze_ticket`

Server-side analysis for Google/Replicate providers.

**Request:** `action=analyze_ticket`, same params as `get_payload`

**Success Response:**
```json
{
  "status": "success",
  "cached": false,
  "data": { "ROOT_CAUSE": "...", "RESPONSIBILITY": "...", "RISK_LEVEL": "...", "INTERNAL_ACTION_PLAN": "...", "CLIENT_REPLY": "..." },
  "tokens_used": 1200,
  "execution_time_ms": 3400,
  "tokens_details": { "input": 900, "output": 300 }
}
```

### `save_response`

Persists browser-generated LM Studio response.

**Request:** `action=save_response`, `hash_signature`, `ai_response` (JSON or base64), `token_usage`, `exec_time`, `token_details`

### `auto_analyze`

Same as `analyze_ticket` but cache-first, no rate limit increment on hit. Used for auto-load snapshot.

### `get_payload` (for rewrite)

See `get_rewrite_payload`.

### `rewrite_reply`

Server-side draft expansion (Google/Replicate).

**Request:** `action=rewrite_reply`, `draft_text`, `tone`, `instruction`

### `get_rewrite_payload`

Returns payload for browser-side LM Studio rewrite.

### `generate_summary`

**Request:** `action=generate_summary`, `ticket_id`

### `get_summary`

**Request:** `action=get_summary`, `ticket_id`

### `delete_summary`

**Request:** `action=delete_summary`, `ticket_id`

### `generate_historical_context`

**Request:** `action=generate_historical_context`, `ticket_id`, `limit` (default 7)

### `get_historical_context`

**Request:** `action=get_historical_context`, `ticket_id`

### `delete_historical_context`

**Request:** `action=delete_historical_context`, `ticket_id`

### `score_reply`

**Request:** `action=score_reply`, `ticket_id`, `reply_text`, `is_ai_generated=true|false`

### `search_canned_responses`

**Request:** `action=search_canned_responses`, `query` (min 3 chars)

### `generate_canned_template`

**Request:** `action=generate_canned_template`, `draft_text`

### `save_canned_response`

**Request:** `action=save_canned_response`, `title`, `template_text`

### `save_kb_article`

**Request:** `action=save_kb_article`, `title`, `template_text`

### `delete_audit_entries`

**Request:** `action=delete_audit_entries`, `days` (int > 0)

### `get_analytics`

**Request:** `action=get_analytics`

---

## 7. Prompt Template Library

All AI prompts are managed in `tblsahdevcli_prompt_templates` with the following keys:

| `prompt_key` | Used In | Controls |
|---|---|---|
| `system_default` | All providers via `settings['system_prompt']` | AI identity / persona |
| `user_prompt_template` | `buildPrompt()` in all 3 providers | Main analysis prompt structure. Supports `{{CUSTOM_INSTRUCTION_BLOCK}}`, `{{TONE}}`, `{{CLIENT_NAME}}`, `{{DEPARTMENT}}`, `{{SUBJECT}}`, `{{SERVICES_BLOCK}}`, `{{MESSAGES}}`, `{{ATTACHMENTS_BLOCK}}` |
| `summarizer` | `generateSummary()` | Ticket condensation system prompt |
| `historical_context` | `generateHistoricalContext()` | Client history analysis system prompt |
| `rewrite_reply` | `rewriteReply()`, `getRewritePayload()` | Draft polish prompt. Supports `{{DRAFT}}`, `{{TONE}}`, `{{SUBJECT}}`, `{{CLIENT_NAME}}`, `{{EXTRA_INSTRUCTION}}` |
| `score_reply` | `scoreReply()` | QA scoring system prompt |
| `canned_template` | `generateCannedTemplate()` | Canned response generalization. Supports `{{DRAFT}}` |

### Prompt Loading Priority

1. DB row in `tblsahdevcli_prompt_templates` (if non-empty `content`) — **wins**
2. Hardcoded fallback in `AIController::loadPromptTemplates()` — used on fresh installs or if table missing

### `system_default` / `user_prompt_template` Sync

When either of these is updated in the Prompt Library, `loadPromptTemplates()` pushes the new value into `$this->settings['system_prompt']` and `$this->settings['user_prompt_template']` so all providers receive the correct value without any additional plumbing.

### Preset System

A **preset** is a named snapshot of all 7 prompt keys saved as JSON to `tblsahdevcli_prompt_presets`. Loading a preset applies each key's stored content to `tblsahdevcli_prompt_templates`. Presets allow switching between prompt configurations (e.g., "Conservative Mode" vs "Technical Deep Dive").

---

## 8. Frontend JavaScript Architecture

`hooks.php` outputs all JavaScript inline. There is no external JS file.

### JS Flow for LM Studio Provider

```
User clicks Analyze
  → AJAX: action=get_payload
    ← Response: {provider: "lmstudio", api_url, system_prompt, context, ...}
  → executeLocalLMStudioCall()
    → buildPromptText(context, tone, instruction, template)
    → Context budget guard (truncate if > 4096 tokens)
    → fetch(api_url) with messages = [system, user]
    ← LM Studio JSON response
    → Strip <think>, extract JSON via brace counting
    → robustJsonParse() — 5-stage parser
    → AJAX: action=save_response (base64 encoded)
  → renderSahdevResults()
```

### JS Flow for Google/Replicate Provider

```
User clicks Analyze
  → AJAX: action=get_payload
    ← Response: {provider: "google", cached: false, ...}  OR {cached: true, data: {...}}
  → If cached: renderSahdevResults() immediately
  → executeBackendGoogleCall()
    → AJAX: action=analyze_ticket (full PHP-side call)
    ← Response: {data: {...}, tokens_used, execution_time_ms}
  → renderSahdevResults()
```

---

## 9. Data Flow Diagrams

### Ticket Analysis (Complete Flow)

```
Admin opens ticket → hooks.php injects panel
  [if auto_analyze_on_load=1] → AJAX auto_analyze → cache hit → render snapshot

Admin clicks "Analyze & Generate Reply"
  → AJAX: get_payload(tone, intent, instruction, use_summary, include_history)
    → TicketDataExtractor::getContext()
       ├─ Fetch tbltickets, tblticketreplies, tblclients, tblhosting
       ├─ Extract attachment text
       ├─ Extract/fetch images (base64)
       └─ PII scrub if compliance_mode=1
    → [if use_summary=1 && summary exists] swap messages[] with summary
    → [if include_history=1] append historical context to system_prompt
    → knowledgebase/ .txt files → append to system_prompt
    → SHA-256 hash → check tblsahdevcli_cache
    ← {hash_signature, provider, context, system_prompt, ...}

  [if provider=lmstudio]
    → Browser: fetch(api_url) directly
    → AJAX: save_response → tblsahdevcli_cache + tblsahdevcli_logs + tblsahdevcli_audit_trail

  [if provider=google/replicate]
    → AJAX: analyze_ticket → AIController::getAnalysis()
       → AI Provider::generateResponse()
       → Insert tblsahdevcli_cache
       → [if quality_scorer_enabled] Insert tblsahdevcli_quality_scores
       → Insert tblsahdevcli_audit_trail
       → Insert tblsahdevcli_logs
       ← {data: {...}, tokens_used, execution_time_ms}

→ renderSahdevResults(data) → populate DOM panels
```

---

## 10. Settings Reference

Managed at `Admin → Addons → Sahdev → Settings`:

| Setting | Key | Control |
|---|---|---|
| Primary Provider | `primary_provider_id` | Dropdown of configured providers |
| Fallback Provider | `fallback_provider_id` | Dropdown; used if primary fails |
| Temperature | `temperature` | 0.0–1.0; higher = more creative |
| Max Tokens | `max_tokens` | Max output length in tokens |
| Default Tone | `tone_default` | Professional / Technical / Friendly / Strict / Custom |
| Recent Messages Limit | `max_messages` | Number of most recent ticket replies to send |
| Text Attachment Limits | `max_attachment_chars` | Max characters extracted from .txt/.log |
| Max Images Analyzed | `max_images` | Number of recent images to send |
| Auto-analyze on load | `auto_analyze_on_load` | Loads cached analysis when ticket opens |
| AI Summarizer | `summarizer_enabled` | Toggle feature on/off globally |
| Summarizer Threshold | `summarizer_threshold` | Min messages before summary is useful |
| Quality Scorer | `quality_scorer_enabled` | AI scores every reply 0–100 |
| Compliance Mode | `compliance_mode` | Enables PII scrubbing before AI call |
| Custom Attachments Dir | `custom_attachments_dir` | Override auto-detected attachments path |

---

## 11. Adding a New AI Provider

1. **Create class** `lib/MyProvider.php` implementing `SahdevCloud\Lib\AIProviderInterface`
2. **Implement all 6 interface methods** — especially `generateResponse()` which must return the standard 5-key array
3. **Register in `AIController::initializeProvider()`:**
   ```php
   } elseif ($providerData->provider_type === 'myprovider') {
       return new MyProvider($providerData->api_url, decrypt($providerData->api_key));
   }
   ```
4. **Add to `AdminController::addProvider()` / `editProvider()`** — add option to provider type dropdown in the UI
5. **Add `require_once`** in `ajax.php` if not already auto-loaded
6. **Decide execution path:** Server-side (like Google) or client-side (like LM Studio). If client-side, add a branch in `hooks.php` JS that checks `config.provider === 'myprovider'`

---

## 12. Adding a New Feature

### Pattern (Example: New AI Feature "Auto-Tag")

**Step 1 — DB:** If the feature needs persistent storage, add a table in `sahdevcloud_activate()` with try/catch migration guard. Also add any required `tblsahdevcli_settings` columns.

**Step 2 — AIController:** Add a `public function generateAutoTag(): array` method. Follow the existing pattern:
- Check rate limit
- Extract context
- Build fake context with custom `system_prompt` and `user_prompt_template = '{{MESSAGES}}'`
- Call `$this->provider->generateResponse()`
- Log to audit trail
- Return `['status' => 'success', ...]`

**Step 3 — ajax.php:** Add an `elseif ($action === 'generate_auto_tag')` branch calling the new method.

**Step 4 — hooks.php:** Add a new panel section with button(s), AJAX call, and result rendering.

**Step 5 — AdminController:** Add a backend CRUD view method for the new table.

**Step 6 — Prompt Library:** Add the new prompt key to `tblsahdevcli_prompt_templates` default seeding in `AdminController::getDefaultPromptDefinitions()` and to `AIController::loadPromptTemplates()` hardcoded defaults.

**Step 7 — CODEBASE.md:** Update §6 (AJAX API), §5 (DB Schema), §7 (Prompt keys) and §4.9 (AIController methods).

---

## 13. Security Design

| Layer | Mechanism |
|---|---|
| **Admin session** | `$_SESSION['adminid']` checked in both `ajax.php` and `hooks.php` |
| **CSRF** | `generate_token("form")` in all HTML forms; `check_token("WHMCS.admin.default")` on POST |
| **API key storage** | WHMCS `encrypt()` / `decrypt()` functions |
| **DB queries** | 100% Capsule ORM — no raw SQL injection surface |
| **Attachment reading** | Extension whitelist + 1MB size limit; no binary/executable parsing |
| **PII scrubbing** | Optional regex-based redaction before AI call |
| **JSON output** | `ob_clean()` before `echo json_encode()` to prevent partial HTML bleed |
| **No direct file access** | All files check `!defined("WHMCS")` and die |
| **Base64 transport** | LM Studio responses passed back as base64 to prevent JSON corruption by WHMCS sanitizers |

---

## 14. Version History

| Version | Date | Changes |
|---|---|---|
| 1.0 | ~2025-12 | Initial release: Google Gemini integration, basic ticket analysis |
| 1.5 | 2026-01 | LM Studio local AI support, fallback provider, knowledge base, admin signatures |
| 2.0 | 2026-02 | AI Summarizer, Historical Context, Canned Responses, Quality Scorer, Audit Trail, Analytics, Rewrite Reply, Intent System, Replicate provider, Compliance Mode |
| 2.1 | 2026-03-03 | **Prompt Template Library** — all 7 prompt types editable from backend via `tblsahdevcli_prompt_templates`; Preset save/load/delete system via `tblsahdevcli_prompt_presets`; JSON import/export; Reset to factory defaults; `AIController::loadPromptTemplates()` added |
| 2.1.1 | 2026-03-06 | Added configuration fields for context limits (`max_messages`, `max_attachment_chars`, `max_images`) and AI cost tracking |

---

*End of CODEBASE.md — Sahdev v2.1.1*
*Last updated: 2026-03-06 | Update this file whenever you add tables, methods, AJAX actions, or prompt keys.*
