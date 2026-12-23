# History of hosting changes

Every change Sahdev makes in a customer's hosting account is one line of the journal `tblsahdevcli_account_ops`
(`lib/AccountTransaction.php`). Since 6.10.39 clients and staff read that history on pages of their own, and the record
behind a change is kept for staff. Nothing here sends an AI request: the record is what the ticket agent's existing
rounds already returned.

## Where it is shown

| Who | Where | Code |
|---|---|---|
| Client | The approval page (`page=approve&id=N`): what we found, what will change, what follows, the PIN | `AccountProposalsPage::approvePage()`, data from `ChangeHistory::forOffer()` |
| Client | Client area, Support > Hosting Access & PIN (`page=access`). `&id=N#change-N` opens one change | `AccountProposalsPage`, data only from `ChangeHistory::forClient()` |
| Staff | Workspace menu > Hosting Changes (`action=account_changes`), needs the settings right | `ChangeHistoryPage` |
| Staff | The ticket's Sahdev panel, "Hosting changes of this ticket", only when there are any | `ChangeHistoryPage::ticketPanel()` |
| Staff | Site fixes, the latest five | `ChangeHistoryPage::table()` |

The reply about a change ends with the exact link to it. `AccountProposals::historyText()` writes it from the WHMCS
System URL; the AI is only told that the link is added.

## Who sees what

| | Client | Staff |
|---|---|---|
| What was changed, site, time, state, time left for Undo | yes | yes |
| Who approved it | their own users by name; staff only as "our support team" | names |
| Ticket link, and the words of the replies about the change | the owner, and users with the right to tickets | yes |
| The exact change: file, old and new text, or the values that are set (6.10.40) | the owner, and users who may approve or undo; passwords and keys hidden | yes, the same view |
| Result | a fixed sentence per state (`CLIENT_STATES`) | the journal's own text, which can hold a server error |
| Tool, inputs, server answers, steps, checks before and after | no | yes, passwords and keys hidden |
| Findings, STAFF NOTE, what was thought between the checks, problems the reply check found | no | yes |
| Model, tokens, cost | no | yes |
| Hosting account name, other sites and tickets | no | yes |
| Offers that were withdrawn, declined or ended | no | yes |

The rule is enforced in the query and in the returned array, not in the markup: `forClient()` filters on the logged-in
client's id, reads named columns, never opens the staff record, and returns a fixed list of fields. A new field for
clients has to be added there, and `scratch/test_account_transaction.php` (section 22b) fails until it is listed.

The exact change comes from the stored step (`ChangeSteps`), never from the summary the AI wrote about it. A step that
saves a file without its new text is shown as not complete and has no approve button. A whole new text says that it
replaces everything in the file; the old text is not read from the server for the page.

## Undo and Redo

- Both work for 48 hours. A client approves each with the PIN, as an offer of its own (`fix` = `undo` or `redo`).
- A client can redo only what a client undid. When staff or the site check undid a change, only staff can make it again.
- An admin logged in as the client sees the history and cannot approve, undo or redo there.
- After 48 hours the line stays and says that it can no longer be undone.

## What is kept, and for how long

- The journal line stays.
- The record behind it is in `tblsahdevcli_change_details`: kinds `look` (before), `run`, `check` (after), `undo`, `redo`.
  Values of passwords, keys and tokens are replaced before it is stored; then it is packed and encrypted. One record is at
  most 200 KB (long texts are cut), and the cron deletes it after 90 days. The limits are constants in `ChangeHistory`.
- The replies a client got about a change are kept with the offer (`said_before`, `said_after`, at most 4000 characters each).
- Changes made before 6.10.39 have no record; both pages show their journal line.
