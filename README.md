# Sahdev - AI Ticket Intelligence Assistant

Sahdev is a powerful, production-ready WHMCS Addon Module that integrates Google Gemini (or equivalent LLMs) to analyze your WHMCS support tickets, extract client context securely, and propose professional replies.

**Website:** [sahdev.fivecron.com](https://sahdev.fivecron.com/) · [Install guide](https://sahdev.fivecron.com/docs/install) · [Docs](https://sahdev.fivecron.com/docs) · [Changelog](https://sahdev.fivecron.com/changelog) · [WHMCS guides](https://sahdev.fivecron.com/guides) · [Free DNS, email and SSL tools](https://sahdev.fivecron.com/tools)

## Version
Current Version: 6.9.14

Case Timeline adds nine staff layouts, configurable read-only context sources, dated tool observations, and editor-only Rewrite / Polish. See [setup and prompt guidance](docs/case-timeline.md). Existing layouts and saved prompts are preserved; timeline collection and AI inclusion require an active opt-in policy.

See [the v5 release and upgrade notes](docs/V5-RELEASE.md) for shared ticket/live-chat diagnostics, provider controls, validation and staging requirements.

## Features
- **Smart Analysis:** Provides Root Cause, Responsibility, Risk Level, and an Internal Action Plan.
- **AI Suggested Replies:** Click a button to generate a fully contextual reply based on previous ticket messages and attachments.
- **Autopilot Draft Actions:** Edit private Autopilot drafts using the ticket theme's inline Edit/Save/Cancel controls, or insert the saved Markdown above the existing reply and signature.
- **Secure Context Extraction:** Strictly read-only queries against WHMCS core tables via Capsule ORM. Safe fallback parsing for `txt`, `log`, `csv` attachments.
- **Performance Optimized:** Hashes AI responses so reloading the ticket doesn't waste tokens. Async AJAX ensures zero impact on admin page load speeds.
- **Data Privacy:** Parses minimal context (client first name, active packages) without loading full user payloads. Limits attachment text scanning to 1MB max.

## Requirements
- WHMCS 8.x or later
- PHP 7.4 or later
- A Sahdev Cloud license

## Installation

Follow [docs/INSTALL.md](docs/INSTALL.md). The latest zip is on the
[releases page](https://github.com/thekugelblitz/sahdev-connector/releases/latest) and in the Sahdev portal under **Connector setup**.

To release, set the version in `sahdevcloud.php` and `lib/Cloud/CloudMigrator.php`, add an entry at the top of
`lib/Changelog.php` (shown to staff under Help > What's new, so plain words and no internals), then push a
matching tag (`v6.0.0`). `scratch/test_help_page.php` fails when the changelog misses the current version. GitHub Actions builds the zip
and publishes it with `docs/INSTALL.md` as the release notes.

## Usage
- Open any support ticket in the WHMCS Admin area.
- Scroll down slightly and you will see the **Sahdev AI Ticket Intelligence** panel just below the ticket body (or above the replies).
- Select your desired tone, provide any optional custom instructions like "Ask for the domain name", and click **Analyze & Generate Reply**.
- Click **Insert to Editor** to throw the finalized reply right into TinyMCE.

Autopilot draft notes have **Edit** and **Insert to Editor** beside Delete. Edit saves
the private draft; Insert to Editor copies only the reply body into the WHMCS reply
composer, retaining Markdown in Markdown editors and formatting in TinyMCE. Existing
reply text and the signature are preserved. Review and send using WHMCS's Reply button.
No database migration or admin theme file changes are required.

## Security Notes
Do NOT alter the core `ajax.php` to bypass the session check (`$_SESSION['adminid']`). The endpoint is strictly locked down to administrators only to prevent token hijacking.
