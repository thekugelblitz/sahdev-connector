# WHMCS platform reference (addons, provisioning, hooks, templates)

General WHMCS 8.x knowledge for work around Sahdev. Verify version-specific details against developers.whmcs.com when precision matters (exact parameter keys, new hook names). WHMCS changes between minor versions.

## Contents
1. Addon modules
2. Provisioning (server) modules
3. Hooks
4. Templates and themes (Smarty)
5. localAPI and internal APIs
6. Logging, security and compatibility

---

## 1. Addon modules (`modules/addons/<name>/<name>.php`)

| Function | Returns / notes |
|---|---|
| `<name>_config()` | `['name','description','author','language','version','fields'=>[...]]`. Field types: `text`, `password`, `yesno`, `dropdown` (`Options`), `radio`, `textarea`. |
| `<name>_activate()` | `['status'=>'success'|'error'|'info','description'=>'...']`. Create tables here. |
| `<name>_deactivate()` | Same shape. Sahdev deliberately preserves its data. |
| `<name>_upgrade($vars)` | `$vars['version']` is the **previously installed** version. Runs the first time the module loads after the version number changes. |
| `<name>_output($vars)` | Admin page body (echo). `$vars['modulelink']`, `$vars['_lang']` and the config fields are available. |
| `<name>_sidebar($vars)` | Optional admin sidebar HTML. |
| `<name>_clientarea($vars)` | `['pagetitle','breadcrumb'=>[url=>label],'templatefile'=>'<tpl without .tpl>','requirelogin'=>bool,'forcessl'=>bool,'vars'=>[...]]`. URL: `index.php?m=<name>`. |
| `hooks.php` in the module folder | Loaded automatically when the addon is active. |
| `lang/<language>.php` | `$_ADDONLANG` strings. |

Access control: the admin role checkboxes on the addon's Configure screen decide who sees `_output`. Sahdev layers its own `PermissionService` on top of that.

## 2. Provisioning (server) modules (`modules/servers/<name>/<name>.php`)

Core functions all receive `$params`. Return the string `'success'` on success, or an error message string on failure (WHMCS shows it and logs it):

- `<name>_MetaData()`: `['DisplayName','APIVersion'=>'1.1','RequiresServer'=>true,'DefaultNonSSLPort','DefaultSSLPort','ServiceSingleSignOnLabel','AdminSingleSignOnLabel']`.
- `<name>_ConfigOptions()`: product-level options. They come back as `$params['configoption1..24']`; the keys can be named (`'Package Name' => ['Type'=>'text', ...]`). Optional `Loader` for dynamic dropdowns.
- Lifecycle: `_CreateAccount`, `_SuspendAccount` (`$params['suspendreason']`), `_UnsuspendAccount`, `_TerminateAccount`, `_ChangePassword`, `_ChangePackage`, `_Renew`.
- `_TestConnection($params)`: `['success'=>bool,'error'=>'']`, wired to the server config "Test Connection" button.
- Admin UI: `_AdminCustomButtonArray()` (`['Label'=>'functionSuffix']`), `_ClientAreaCustomButtonArray()`, `_AdminServicesTabFields()` and `_AdminServicesTabFieldsSave()`.
- Client area: `_ClientArea($params)` returns `['tabOverviewReplacementTemplate'=>'tpl','templateVariables'=>[...]]`, or HTML.
- SSO: `_ServiceSingleSignOn($params)` / `_AdminSingleSignOn($params)` return `['success'=>bool,'redirectTo'=>url,'errorMsg'=>'']`.
- Usage: `_UsageUpdate($params)` runs from the daily cron and updates `tblhosting` disk and bandwidth (`diskusage`, `disklimit`, `bwusage`, `bwlimit`, `lastupdate`) per server.

Useful `$params` keys: `serviceid`, `pid`, `serverid`, `userid`, `domain`, `username`, `password`, `serverhostname`, `serverip`, `serverusername`, `serverpassword`, `serveraccesshash`, `serversecure`, `serverport`, `configoptions` (configurable options), `customfields`, `clientsdetails`, `model` (the Eloquent service model).

Rules:
- Wrap the remote API in a small client class with timeouts, and log every call with `logModuleCall('<name>', __FUNCTION__, $request, $response, $processed, [$secretsToMask])`. Always pass the passwords, tokens and access hashes as the mask list.
- Catch everything and return a message. An uncaught exception in `_CreateAccount` leaves orders stuck in Pending.
- Make lifecycle calls idempotent where the panel allows it. For example, a repeat Create when the account already exists should fail clearly, not create a second account.
- For cPanel/WHM, use WHM API 1 over HTTPS with an API token (`Authorization: whm user:token`) or the access hash. Reseller-safe calls matter when the WHM user isn't root. Sahdev's `ServerTelemetryService` already does reseller-safe polling and SSO for cPanel/WHM, Plesk and DirectAdmin, so reuse its patterns or helpers rather than duplicating them. Sahdev reads `tblservers`, and server passwords there are decrypted with `decrypt()`.
- Stored server secrets: `password` is encrypted; how `accesshash` is stored is not yet confirmed on a real install. Every reader goes through one helper (`ServerTelemetryService::whmTokens()` / `safeDecrypt()`). When WHMCS works with a stored credential and our call with the same credential fails, check our read (encryption, whitespace, which field) before asking the owner to change it.

## 3. Hooks

`add_hook('HookName', $priority, function (array $vars) { ... });`. A lower priority runs first. Output hooks return HTML strings, and WHMCS concatenates them.

Commonly used points:
- Admin output: `AdminAreaHeaderOutput`, `AdminAreaFooterOutput`, `AdminAreaHeadOutput`, `AdminAreaViewTicketPage`, `AdminSupportTicketPagePreTickets`, `AdminAreaClientSummaryPage`, `AdminClientServicesTabFields`.
- Client output: `ClientAreaHeadOutput`, `ClientAreaFooterOutput`, `ClientAreaPage` (return an array to add template vars), `ClientAreaPageViewTicket`, `ClientAreaPrimarySidebar` / `ClientAreaSecondarySidebar` (menu objects), `ClientAreaHomepagePanels`.
- Tickets: `TicketOpen`, `TicketUserReply`, `TicketAdminReply`, `TicketStatusChange`, `TicketPiping`.
- Billing and services: `InvoicePaid`, `InvoiceCreated`, `AfterModuleCreate`, `AfterModuleSuspend`, `AfterModuleTerminate`, `PreModuleCreate` (can abort), `ServiceRecurringCompleted`.
- Clients: `ClientAdd`, `ClientEdit`, `ClientLogin`.
- Cron: `PreCronJob`, `CronJob` (every run), `AfterCronJob`, `DailyCronJob`.
- Emails: `EmailPreSend` (can modify or abort), `EmailTplMergeFields`.

Hook rules: keep them fast and side-effect safe (they fire on imports, API calls and piping). Check the context before doing anything. Never echo inside non-output hooks.

## 4. Templates and themes (Smarty)

- System client themes: `templates/<theme>/` (`twenty-one`, `six`, or third-party themes such as Lagom). **Don't edit a system theme directly**, because WHMCS updates overwrite it. Create a child theme with `theme.yaml` containing `parent: twenty-one` (WHMCS 8.1+), or copy the theme to a custom folder.
- Order forms: `templates/orderforms/<name>/`, child order forms work the same way.
- Module template overrides: `templates/<theme>/modules/addons/<addon>/<file>.tpl` overrides the addon's own `templates/<file>.tpl`. The same applies to `modules/servers/<module>/` client-area templates.
- In templates: escape output with `{$var|escape}` (or `escape:'html'`), use `{$WEB_ROOT}`, `{$LANG.key}` and `{$token}` for forms, and `{if}`/`{foreach}`. Put logic in hooks (`ClientAreaPage` to add vars), not in templates. `{php}` tags are disabled by default and must not be used.
- Admin templates (`admin/templates/`) are rarely customised. Inject through hooks instead, the way Sahdev does.
- After template changes, clear the template cache (`templates_c/`) if changes don't show.
- Reserved request names: WHMCS routes admin and client pages on `module`, `action`, `a` and `token`, and the addon dispatches on `action`. A form field with one of these names silently re-routes the POST, and tests that call the handler directly cannot see it. Never name a field after them; a page fixture can assert no `name="action"` (and the others) in the rendered form.

## 5. localAPI and internal APIs

- Call `localAPI('Command', $params, $adminUsername)` from inside WHMCS. Commands include `AddTicketNote`, `AddTicketReply`, `UpdateTicket`, `OpenTicket`, `GetClientsDetails`, `GetClientsProducts`, `GetInvoices`, `ModuleCreate`, `ModuleSuspend`, `SendEmail` and `LogActivity`. It returns an array with `result` set to `success` or `error`. Prefer it to direct writes, because it fires hooks, emails and logging.
- Use `WHMCS\Database\Capsule` for reads and for the module's own tables.
- Eloquent models exist under `WHMCS\User\Client`, `WHMCS\Service\Service`, `WHMCS\Domain\Domain`, `WHMCS\Billing\Invoice` and `WHMCS\Support\Ticket`, but they vary by version, and Sahdev mostly uses Capsule for compatibility.
- `encrypt()` / `decrypt()` handle stored secrets. `generate_token('plain'|'form')` and `check_token('WHMCS.admin.default')` handle CSRF.

## 6. Logging, security and compatibility

- `logActivity($message, $userId)` writes the admin Activity Log. `logModuleCall()` writes the Module Debug Log, which shows only when module logging is enabled.
- Sahdev-specific logging is `SahdevCloud\Lib\ModuleLogger::log($level, $source, $message, $ticketId)` into `tblsahdevcli_module_logs`. It never throws.
- Every PHP file needs `if (!defined('WHMCS')) die('This file cannot be accessed directly');`.
- Target WHMCS 8.x on PHP 7.4 to 8.x, so avoid PHP 8-only syntax. Some older hosts still run WHMCS 7.x (the repo links a WHMCS 7.5.3 source mirror for reference), and the page detectors handle both URL styles.
- ionCube-encoded core: you can't patch WHMCS core files, so everything must go through modules, hooks and templates.
