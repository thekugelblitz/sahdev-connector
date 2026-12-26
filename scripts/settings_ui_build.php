<?php
/**
 * Builds sahdev-cloud/contracts/v1/settings-ui.json: the WHMCS Sahdev menu (groups → pages →
 * sections → fields) for Cloud's tenant settings pages. Labels, help and options come from the
 * WHMCS admin forms (docs/saas/settings-ui.extract.json, made by settings_ui_extract.php); the page
 * layout and the fixes below are curated by hand. Fails if any registry setting is left unplaced.
 *
 *   php scripts/settings_ui_build.php [path/to/sahdev-cloud/contracts/v1/settings-ui.json]
 */
$root = dirname(__DIR__);
$out = $argv[1] ?? $root.'/docs/saas/contracts/settings-ui.json';
$registry = json_decode(file_get_contents($root.'/docs/saas/contracts/settings-registry.json'), true)['settings'];
$extract = [];
foreach (json_decode(file_get_contents($root.'/docs/saas/settings-ui.extract.json'), true)['methods'] as $method => $fields) {
    foreach ($fields as $k => $f) {
        $extract[$k] = ($extract[$k] ?? []) + $f; // first form wins (settingsPage before client_chatPage)
    }
}

$opts = fn (array $pairs) => array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys($pairs), $pairs);
$ds = fn (string $label, string $help) => ['label' => $label, 'help' => $help];

/** Hand fixes: labels the extractor could not read or read wrong, options built in PHP loops, help for fields WHMCS never explains. */
$fix = [
    // 6.9.5: a site allowed only by "*" chats as a guest (ChatService::originMayIdentify).
    'client_chat_cors_origins' => ['label' => 'Websites allowed to show the chat', 'help' => 'Comma-separated, e.g. https://www.example.com, *.example.com. Enter * to allow any website: visitors there chat as guests. Websites listed by name also recognise clients who are logged in to WHMCS.'],
    'ui_theme_mode' =>['label' => 'Workspace color scheme', 'help' => 'Default for Sahdev admin pages and ticket panels. Staff can override it in My Preferences.', 'options' => $opts(['black' => 'Charcoal Black', 'dark' => 'Dark', 'white' => 'White'])],
    'tone_default' => ['label' => 'Organization default tone', 'options' => $opts(['Professional' => 'Professional', 'Technical' => 'Technical', 'Friendly' => 'Friendly', 'Strict' => 'Strict', 'Custom' => 'Custom'])],
    'scrub_phones' => ['label' => 'Redact phone numbers'],
    'compliance_mode' => ['label' => 'Master compliance mode (PII scrubber)'],
    'pii_scrub_enabled' => ['label' => 'PII scrubbing in AI requests', 'help' => 'Masks emails, phone numbers and secrets before ticket text is sent to an AI provider.'],
    'incident_detection_enabled' => ['label' => 'Ticket surge (incident) detection', 'help' => 'Raises an incident when more tickets than the threshold arrive inside the rolling window.'],
    'incident_quiet_hours' => ['label' => 'Move to Monitoring after this many quiet hours', 'help' => 'An open incident that no new ticket joined for this long moves to Monitoring.', 'min' => 1],
    'incident_autoclose_hours' => ['label' => 'Close after this many quiet hours', 'help' => 'An open incident that no new ticket joined for this long is closed automatically.', 'min' => 1],
    'incident_new_tickets_only' => ['label' => 'Count only new tickets', 'help' => 'Counts tickets opened inside the window. Off: an old ticket that gets a new reply counts too.'],
    'incident_ignore_departments' => ['label' => 'Ignore these departments', 'help' => 'Comma-separated WHMCS department IDs whose tickets never count, e.g. Billing or Sales. Empty counts every department.', 'control' => 'text'],
    'incident_baseline_factor' => ['label' => 'Busy-server factor', 'help' => 'A server needs this many times its usual number of tickets (the last 14 days) before it counts as a surge, and never fewer than the threshold. 2 means twice as many as usual.', 'step' => 0.5, 'min' => 1, 'max' => 10],
    'autopilot_enabled' => ['label' => 'Autopilot auto-reply', 'help' => 'When on, Sahdev answers eligible tickets during each cron run. Draft mode decides whether the customer sees the answer.'],
    'autopilot_draft_mode' => ['label' => 'Draft mode', 'help' => 'On: Autopilot writes a private staff note for you to review. Off: it sends the reply to the customer.'],
    'autopilot_admin_id' => ['label' => 'Reply as admin account (WHMCS admin ID)', 'control' => 'number'],
    'autopilot_allowed_depts' => ['label' => 'Allow only these departments', 'help' => 'Comma-separated WHMCS department IDs. Empty allows every department.', 'control' => 'text'],
    'autopilot_blocked_depts' => ['label' => 'Always block these departments', 'help' => 'Comma-separated WHMCS department IDs, e.g. Abuse or Legal.', 'control' => 'text'],
    // "__none__" is the portal's value for "no choice". Cloud adds the statuses the connector sent (autopilot_ticket_statuses, never shown itself).
    'autopilot_status_handover' => ['label' => '1. The AI cannot solve it: your team must act', 'control' => 'select', 'options' => $opts(['__none__' => 'Customer-Reply (default)']),
        'help' => 'Example: "My IP is blocked, please unblock it." The AI asks for details and passes the ticket to your team. Recommended: a status such as Escalated. Used in live mode and in Draft Mode.'],
    'autopilot_status_reply' => ['label' => '2. The AI answered the customer', 'control' => 'select', 'options' => $opts(['__none__' => 'Answered (default)']),
        'help' => 'Example: "How do I forward my email?" The AI sends the steps. To check every AI answer, choose a status such as "AI Review" that shows in Awaiting Reply, and set the ticket to Answered after your check. Otherwise leave it on Answered. The customer already has this answer. To check before the customer sees it, turn on Draft Mode: drafts wait in Reply-Drafting and this box is not used.'],
    'autopilot_client_choice' => ['label' => 'Ask the client', 'help' => 'Shows the box on the new ticket page and the switch in each ticket. While Draft mode is on, chosen tickets are drafts too. Every change on the hosting still needs the client\'s PIN.', 'control' => 'switch'],
    'autopilot_choice_clients' => ['label' => 'Only for these clients', 'help' => 'WHMCS client numbers with a comma between them, for a first test. Empty: every client.', 'control' => 'text'],
    'autopilot_client_daily' => ['label' => 'Tickets one client may switch on per day', 'help' => 'After this many, new tickets go to your team until the next day.', 'control' => 'number', 'min' => 1, 'max' => 100],
    'autopilot_terms_url' => ['label' => 'Your own terms page', 'help' => 'The address the box links to, starting with https://. Empty: the terms page that Sahdev brings with it.', 'control' => 'text'],
    'autopilot_ticket_statuses' => ['hidden' => true],
    'autopilot_tag_skipped' => ['label' => 'Tag skipped tickets', 'help' => 'Adds a WHMCS tag to tickets Autopilot skipped, so staff can find them.'],
    'cron_insights_interval_hours' => ['options' => $opts([1 => '1 hour', 3 => '3 hours', 6 => '6 hours', 12 => '12 hours', 24 => '24 hours'])],
    'cron_insights_statuses' => ['help' => 'Comma-separated WHMCS ticket statuses the insights cron analyzes.'],
    'client_chat_theme' => ['label' => 'Widget theme', 'options' => $opts([
        'apple_siri' => 'Apple Siri (animated orb)', 'modern_light' => 'Intercom Modern', 'crisp_bubbly' => 'Crisp Playful', 'drift_bold' => 'Drift Conversational',
        'zendesk_clean' => 'Zendesk Enterprise', 'notion_paper' => 'Notion Editorial', 'linear_geist' => 'Linear / Geist Dev', 'cyber_dark' => 'Cyber Slate OLED',
        'terminal_cli' => 'Retro Terminal CLI', 'glassmorphism' => 'Frosted Glassmorphism', 'neumorphism_soft' => 'Neumorphic Soft 3D', 'midnight_indigo' => 'Midnight Indigo',
        'emerald_clean' => 'Emerald SaaS', 'sunset_amber' => 'Sunset Amber', 'high_contrast' => 'Enterprise High Contrast', 'brand_gradient' => 'Brand Gradient',
        'sahdev_paper' => 'Sahdev Paper', 'sahdev_ink' => 'Sahdev Ink', 'sahdev_transcript' => 'Sahdev Transcript', 'sahdev_home' => 'Sahdev Home screen',
        'sahdev_drawer' => 'Sahdev Side drawer', 'sahdev_askbar' => 'Sahdev Ask bar',
    ])],
    'client_chat_sound_type' => ['label' => 'Alert sound', 'options' => $opts(['chime' => 'Modern chime', 'bell' => 'Support bell', 'ping' => 'Electronic ping'])],
    'client_chat_alert_duration' => ['label' => 'Alert ring duration', 'help' => 'Audio rings this long when a summon or unread message arrives, then stops.', 'options' => $opts([5 => '5 seconds', 10 => '10 seconds', 15 => '15 seconds (recommended)', 20 => '20 seconds', 30 => '30 seconds', 45 => '45 seconds', 60 => '60 seconds'])],
    'client_chat_console_poll_interval' => ['label' => 'Console refresh polling (seconds)', 'control' => 'number', 'min' => 1, 'max' => 5],
    'client_chat_launcher_style' => ['options' => $opts(['circular' => 'Circular button', 'pill' => 'Pill with text'])],
    'client_chat_position' => ['options' => $opts(['bottom-right' => 'Bottom right', 'bottom-left' => 'Bottom left'])],
    'client_chat_auth_limit_window' => ['options' => $opts(['daily' => 'Daily (resets at midnight)', 'weekly' => 'Weekly (rolling 7 days)', 'monthly' => 'Monthly (rolling 30 days)'])],
    'client_chat_admin_id' => ['label' => 'Admin account for ticket conversion (WHMCS admin ID)', 'help' => 'The WHMCS admin that opens tickets when a visitor converts a chat.', 'control' => 'number'],
    'client_chat_department_id' => ['label' => 'Default escalation department (WHMCS department ID)', 'help' => '0 auto-detects the general or technical support department.', 'control' => 'number'],
    'client_chat_require_auth' => ['label' => 'Require client login to chat'],
    'client_chat_images' => ['label' => 'Pictures in the chat', 'help' => 'Who may attach a picture (a screenshot or a photo). Pictures are checked, redrawn and shrunk before staff or the AI see them. Off also stops staff from sending pictures.',
        'control' => 'select', 'options' => $opts(['clients' => 'Signed-in customers only (recommended)', 'everyone' => 'Every visitor', 'off' => 'Off'])],
    'client_chat_history_enabled' => ['label' => 'Past chats tab'],
    // 6.10.10: ClientChatStyles::links()
    'client_chat_links' => ['label' => 'Help & links buttons', 'control' => 'textarea', 'help' => 'One button a line: type|label|address. Type is faq, help or link; the address starts with https://, mailto: or tel:. At most 8, e.g. faq|Billing questions|https://www.example.com/faq. Every style shows them under the ⋯ menu > Help & links; the Home screen style also lists them on its start screen.'],
    'client_chat_kb_enabled' => ['label' => 'Knowledge base tab'],
    'client_chat_csat_enabled' => ['label' => 'CSAT ratings after a chat'],
    'client_chat_sound_enabled' => ['label' => 'Message chime for visitors'],
    'client_chat_siri_orb_enabled' => ['label' => 'Animated orb avatar'],
    'client_chat_ds_services' => $ds('Active hosting & cloud services', 'Package names, domains, statuses, billing cycles and renewal dates. Server passwords are never read.'),
    'client_chat_ds_server_nameservers' => $ds('Assigned server nameservers & hostname', 'Only servers hosting the client\'s services. Access hashes and root credentials are never read.'),
    'client_chat_ds_hosting_addons' => $ds('Hosting addons & extra subscriptions', 'Active addons on the client\'s services, e.g. dedicated IP or backups.'),
    'client_chat_ds_config_options' => $ds('Configurable options & upgrades', 'RAM, CPU, storage and bandwidth chosen for the client\'s services.'),
    'client_chat_ds_ssl_orders' => $ds('SSL certificate orders', 'Certificate type, status and expiry. Private keys and CSRs are never read.'),
    'client_chat_ds_domains' => $ds('Registered domains & renewal status', 'Status, expiry, registration period and auto-renew of the client\'s domains.'),
    'client_chat_ds_domain_addons' => $ds('Domain privacy & DNS addons', 'ID protection, DNS management and email forwarding flags.'),
    'client_chat_ds_invoices' => $ds('Recent invoices & due status', 'Invoice numbers, amounts and due dates, with links to pay in the client area.'),
    'client_chat_ds_credit_balance' => $ds('Account credit balance', 'Available credit in the client\'s currency.'),
    'client_chat_ds_tickets' => $ds('Recent support tickets', 'Ticket masks, subjects and statuses. Staff-only ticket notes are never read.'),
    'client_chat_ds_quotes' => $ds('Sales quotes', 'Quote subject, total and status.'),
    'client_chat_ds_kb' => $ds('Public knowledge base', 'Keyword search of public knowledge base articles.'),
    'client_chat_ds_catalog' => $ds('Products & services catalog', 'Active, visible plans with order links, for presales questions.'),
    'client_chat_ds_domain_pricing' => $ds('Domain pricing & TLDs', 'Registration and transfer prices with cart links.'),
    'client_chat_ds_network_issues' => $ds('Network & server incidents', 'Open WHMCS network issues, so the AI can reassure visitors during outages.'),
    'client_chat_ds_announcements' => $ds('Company announcements', 'Published announcements.'),
    'client_chat_ds_promotions' => $ds('Public promo codes', 'Off by default: offers come from Updates and the Runbook. On, the AI may also share unexpired WHMCS promotions shown on the order form.'),
    'client_chat_ds_payment_gateways' => $ds('Accepted payment gateways', 'Gateway display names only. Merchant IDs and keys are never read.'),
    'client_chat_ds_departments' => $ds('Support departments', 'Public department names and descriptions, for routing.'),
    'client_chat_ds_websites' => $ds('Website sources', 'Lets live chat use the pages under Runbook & Updates, Website sources.'),
    'client_chat_require_prechat' => ['label' => 'Require a pre-chat form', 'help' => 'Asks guests for name and email before the first message.'],
    'client_chat_debug' => ['label' => 'Live chat debug logging', 'help' => 'Writes extra live chat detail to the module log. Leave off in production.'],
    'client_chat_model_name' => ['label' => 'Legacy live chat model name', 'help' => 'Used only when no live chat provider is chosen above.'],
    'client_chat_system_prompt' => ['label' => 'Legacy live chat system prompt', 'help' => 'Older installs only. The prompt library now holds the live chat persona.'],
    'client_chat_admin_username' => ['label' => 'Admin username for ticket conversion', 'help' => 'Filled in by WHMCS from the admin ID above.'],
    'copilot_enabled' => ['label' => 'Admin Ops Copilot', 'help' => 'Shows the Copilot drawer to permitted staff in WHMCS admin.'],
    // 6.9.80: MCP connectors as AI tools (McpTools).
    'mcp_tools_enabled' => ['label' => 'Let Sahdev AI use your MCP connectors', 'help' => 'The hosting panels connected under Portal > MCP connectors become tools for the AI. Off: the AI never calls them.'],
    'mcp_tools_copilot' => ['label' => 'In Ops Copilot', 'help' => 'The Copilot drawer in WHMCS admin may look in the connected panels.'],
    'mcp_tools_fix_chat' => ['label' => 'In the fix chat', 'help' => 'The fix chat on a ticket may look in the connected panels.'],
    'mcp_tools_changes' => ['label' => 'Allow changes', 'help' => 'On: the AI may also change things, but only on logins set to full mode. Every change is listed under Portal > MCP connectors for 48 hours, with undo. Off: the AI only looks, even on full-mode logins.'],
    // 6.9.81: WHMCS servers and block templates for MCP (McpServers); edited on the MCP connectors pages.
    'mcp_token_hours' => ['label' => 'Hours an account key lives', 'help' => 'When Sahdev works on a customer\'s hosting account, WHMCS makes a cPanel key for that one account that stops working by itself after this many hours (1 to 24). Sahdev makes a new one when it needs it again.', 'min' => 1, 'max' => 24],
    'mcp_servers_json' => ['label' => 'WHMCS servers (raw)', 'help' => 'Edit these on Portal > MCP connectors or in WHMCS > MCP connectors.', 'control' => 'json'],
    'mcp_templates_json' => ['label' => 'Block templates (raw)', 'help' => 'Edit these on Portal > MCP connectors or in WHMCS > MCP connectors.', 'control' => 'json'],
    'copilot_temperature' => ['label' => 'Copilot creativity temperature (0.00 - 1.00)', 'step' => 0.05, 'min' => 0, 'max' => 1],
    'copilot_max_tokens' => ['label' => 'Copilot max response tokens'],
    'copilot_stream_enabled' => ['label' => 'Stream Copilot replies'],
    'copilot_shortcut_key' => ['label' => 'Copilot keyboard shortcut', 'help' => 'For example Ctrl+Space.'],
    'copilot_system_prompt' => ['label' => 'Copilot system prompt override', 'help' => 'Empty uses the built-in Copilot persona.'],
    'copilot_database_policy_json' => ['label' => 'Copilot database access policy', 'help' => 'JSON. Which WHMCS tables and columns Copilot may read or change. Empty uses the safe built-in policy.', 'control' => 'json'],
    'copilot_widget_json' => ['label' => 'Copilot widget appearance (per device)', 'help' => 'JSON. Position, size and colors of the Copilot launcher on desktop, tablet and mobile.', 'control' => 'json'],
    'header_widget_enabled' => ['label' => 'Header Copilot widget', 'help' => 'Shows the Copilot launcher in the WHMCS admin header.'],
    'service_page_widget_enabled' => ['label' => 'Service page Copilot widget', 'help' => 'Shows the Copilot launcher on client service pages in WHMCS admin.'],
    'ops_require_password_tier3' => ['label' => 'Require password for high-risk Copilot operations', 'help' => 'Tier 3 operations (deletes, refunds, suspensions) ask for the admin password again.'],
    'ops_journal_retention_days' => ['label' => 'Copilot operation journal retention (days)'],
    'metrics_retention_days' => ['label' => 'Server metrics retention (days)', 'min' => 30],
    'metrics_cron_enabled' => ['label' => 'Collect server metrics in cron'],
    'auto_sentiment' => ['label' => 'Sentiment scoring in cron', 'help' => 'Scores frustration on new tickets during the insights cron.'],
    'insights_cron_cli_command' => ['label' => 'CLI cron command (shown for copy only)', 'help' => 'Filled in by WHMCS with the path of its cron runner.'],
    'translation_enabled' => ['label' => 'Ticket translation', 'help' => 'Lets staff translate a ticket into English and the reply back.'],
    'system_prompt' => ['label' => 'Legacy system prompt column', 'help' => 'Older installs only. Use "System Prompt (AI Persona)" above.'],
    'user_prompt_template' => ['label' => 'Legacy user prompt column', 'help' => 'Older installs only. Use "User Prompt Template" above.'],
    'task_provider_map' => ['label' => 'Per-task provider map (WHMCS fallback)', 'help' => 'JSON map of task to WHMCS provider ID. Cloud routes by Task routes; this is what WHMCS uses when Cloud is unreachable.', 'control' => 'json'],
    'tools_api_key_encrypted' => ['label' => 'Tools API key', 'help' => 'Write-only. Leave empty to keep the stored key.'],
    'firebase_service_account_json' => ['label' => 'Firebase service account JSON (FCM HTTP v1)', 'help' => 'Write-only. Leave empty to keep the stored key.'],
    'firebase_gateway_url' => ['label' => 'Push relay gateway URL (optional)'],
    'firebase_notify_system_alerts' => ['label' => 'Critical system notices'],
    'temperature' => ['step' => 0.05, 'min' => 0, 'max' => 1],
    'max_messages' => ['help' => 'How many of a ticket\'s messages the AI reads: the first message plus the newest replies. Default: 10.', 'min' => 1, 'max' => 100],
    'primary_provider_id' => ['label' => 'Support ticket AI provider'],
    'copilot_primary_provider_id' => ['label' => 'Admin Ops Copilot provider', 'help' => 'None uses the ticket AI provider.'],
    'fallback_provider_id' => ['label' => 'Ticket fallback provider'],
    'copilot_fallback_provider_id' => ['label' => 'Copilot fallback provider', 'help' => 'None uses the ticket fallback provider.'],
    'client_chat_provider_id' => ['label' => 'Live chat AI provider'],
    'client_chat_fallback_provider_id' => ['label' => 'Live chat failover provider (optional)'],
    // 6.9.66 Context Engine 2 (ContextEngine, ConversationMemory). Engine 1 stays the default and unchanged.
    'context_engine' => ['label' => 'Context engine', 'control' => 'select', 'options' => $opts(['v1' => 'Engine 1 (current)', 'v2' => 'Engine 2']),
        'help' => 'Engine 2 cleans quoted replies and signatures, keeps the end of long logs, sums up the older replies Engine 1 leaves out and adds the customer\'s memory: their recent tickets and live chats, with times. Engine 1 builds the context exactly as before.'],
    'context_memory_ai' => ['label' => 'AI summaries of past conversations', 'help' => 'Engine 2 only. During cron, Sahdev sums up quiet tickets and ended live chats of logged-in clients (one Cloud summary each, updated when new messages arrive). Off: memory uses short dated digests, no AI.'],
    'context_memory_days' => ['label' => 'Remember conversations from the last (days)', 'help' => 'Engine 2 only. How far back customer memory reaches, 1 to 365 days.', 'min' => 1, 'max' => 365],
    // 6.9.67. Cloud also shows its platform-only cap context_memory_keep_days_max here (hand-kept in Cloud's settings-ui.json).
    'context_memory_keep_days' => ['label' => 'Delete memory after (days)', 'min' => 1, 'max' => 3650,
        'help' => 'How long Sahdev keeps its notes of each customer\'s tickets and live chats (summaries, digests and facts) before deleting them. Memory also never reaches further back than this. We recommend 90 days: long enough to cover a billing cycle and to spot a problem that comes back, short enough to hold little personal data, as privacy laws such as the GDPR ask (keep personal data no longer than you need it). The choice is yours. Memory of a ticket or client deleted in WHMCS is deleted at once.'],
    'context_memory_scope' => ['label' => 'Whose conversations memory holds', 'control' => 'select', 'options' => $opts(['account' => 'The whole client account', 'contact' => 'Only the same person']),
        'help' => 'A client account can have several people. The whole account helps the AI most: it sees everything the company asked. Only the same person keeps one person\'s tickets and chats away from another\'s, for accounts shared by people who should not see each other\'s issues. When WHMCS does not record who wrote a ticket or chat, it is left out.'],
];

/** The WHMCS menu, in its order. A page has sections (setting keys or a library), or is a WHMCS-only screen, or links to a Cloud list. */
$whmcs = fn (string $note) => ['whmcs' => $note];
$s = fn (string $title, array $keys, ?string $description = null) => array_filter(['title' => $title, 'description' => $description, 'keys' => $keys]);
$adv = fn (array $keys) => ['title' => 'Advanced', 'description' => 'Settings WHMCS keeps without a screen of their own.', 'keys' => $keys, 'advanced' => true];
$menu = [
    ['key' => 'runbook', 'label' => 'Runbook & Updates', 'icon' => 'megaphone', 'pages' => [
        ['key' => 'runbook', 'label' => 'Runbook', 'description' => 'Your company\'s own book: the rules, flows and facts the AI always follows.', 'sections' => [['title' => 'Runbook', 'library' => 'runbooks']]],
        ['key' => 'updates', 'label' => 'Updates', 'description' => 'Short-term news and offers for the AI, by channel, date and condition.', 'sections' => [['title' => 'Updates', 'library' => 'updates']]],
        ['key' => 'websites', 'label' => 'Website sources', 'description' => 'Websites and AI summary files the AI reads for facts about your company.', 'sections' => [['title' => 'Website sources', 'library' => 'sources']]],
    ]],
    ['key' => 'live_support', 'label' => 'Live Support', 'icon' => 'messages-square', 'pages' => [
        ['key' => 'live_console', 'label' => 'Live Console'] + $whmcs('Watch and join live chats from your WHMCS admin or the mobile staff app.'),
        ['key' => 'client_chat', 'label' => 'Widget & Customizer', 'description' => 'The client live chat widget on your WHMCS client area and website.', 'sections' => [
            $s('Widget', ['client_chat_enabled', 'client_chat_theme', 'client_chat_position', 'client_chat_launcher_style', 'client_chat_launcher_text', 'client_chat_siri_orb_enabled', 'client_chat_sound_enabled']),
            $s('Size', ['client_chat_width', 'client_chat_height', 'client_chat_expand_width', 'client_chat_expand_height']),
            $s('Branding', ['client_chat_title', 'client_chat_brand_color', 'client_chat_logo', 'client_chat_powered_by_show', 'client_chat_powered_by_text', 'client_chat_powered_by_url', 'client_chat_disclaimer_enabled', 'client_chat_disclaimer_text']),
            $s('Messages & conversation starters', ['client_chat_welcome_message', 'client_chat_proactive_delay', 'client_chat_proactive_message', 'client_chat_starter_chips']),
            $s('WhatsApp tab', ['client_chat_whatsapp_enabled', 'client_chat_whatsapp_number', 'client_chat_whatsapp_message', 'client_chat_whatsapp_departments', 'client_chat_wa_hero_title', 'client_chat_wa_hero_subtitle', 'client_chat_wa_dept_heading', 'client_chat_wa_verified_label', 'client_chat_wa_live_label', 'client_chat_wa_speed_label']),
            $s('Help & links', ['client_chat_links']),
            $s('External website embed', ['client_chat_external_embed_enabled', 'client_chat_cors_origins']),
            $adv(['client_chat_require_prechat', 'client_chat_debug', 'client_chat_model_name', 'client_chat_system_prompt', 'client_chat_admin_username']),
        ]],
        ['key' => 'chat_access', 'label' => 'Access & limits', 'description' => 'Who may chat, what they see, and how much they may send.', 'sections' => [
            $s('Visitor access & tabs', ['client_chat_require_auth', 'client_chat_images', 'client_chat_history_enabled', 'client_chat_kb_enabled', 'client_chat_csat_enabled']),
            $s('Authenticated client limits', ['client_chat_auth_limit_count', 'client_chat_auth_limit_window', 'client_chat_limit_message']),
            $s('Guest visitor limits', ['client_chat_guest_limit_count', 'client_chat_guest_limit_message']),
            $s('Message & session size limits', ['client_chat_max_msg_chars', 'client_chat_max_session_chars']),
            $s('Spam guard & message speed', ['client_chat_rate_visitor_minute', 'client_chat_rate_ip_minute', 'client_chat_spam_guard', 'client_chat_spam_mute_at', 'client_chat_spam_mute_minutes', 'client_chat_spam_block_at', 'client_chat_spam_block_minutes', 'client_chat_spam_ip_block_at', 'client_chat_spam_ip_block_minutes', 'client_chat_spam_words']),
            $s('Sensitive data redaction', ['client_chat_pii_masking']),
        ]],
        ['key' => 'chat_ai', 'label' => 'AI & data access', 'description' => 'What the live chat AI may run and read.', 'sections' => [
            $s('AI provider & diagnostic tools', ['client_chat_provider_id', 'client_chat_fallback_provider_id', 'client_chat_tools_enabled', 'client_chat_tool_max_executions', 'client_chat_tool_cache_ttl']),
            $s('Data the AI may read', array_values(array_filter(array_keys($registry), fn ($k) => str_starts_with($k, 'client_chat_ds_'))), 'Customer-isolated: only signed-in clients, only their own records.'),
        ]],
        ['key' => 'chat_alerts', 'label' => 'Takeover & alerts', 'description' => 'When staff step in, and how they hear about it.', 'sections' => [
            $s('Human takeover', ['client_chat_human_takeover_enabled', 'client_chat_console_poll_interval']),
            $s('Ticket escalation', ['client_chat_admin_id', 'client_chat_department_id']),
            $s('Live support alerts & audio', ['client_chat_notify_new_visitor', 'client_chat_notify_human_summon', 'client_chat_alert_focus_mode', 'client_chat_alert_dedup_active_staff', 'client_chat_sound_admin_alert', 'client_chat_sound_type', 'client_chat_alert_duration']),
        ]],
        ['key' => 'mobile_app', 'label' => 'Mobile App', 'description' => 'The Android staff app and its push notifications.', 'links' => [['label' => 'Download the Android staff app', 'href' => '/app/android']], 'sections' => [
            $s('Firebase push notifications', ['firebase_enabled', 'firebase_project_id', 'firebase_service_account_json', 'firebase_gateway_url', 'firebase_notify_new_visitor', 'firebase_notify_summons', 'firebase_notify_chat_messages', 'firebase_notify_tickets', 'firebase_notify_system_alerts']),
        ]] + $whmcs('Pair staff phones from your WHMCS admin.'),
    ]],
    ['key' => 'ticket_ai', 'label' => 'Ticket AI', 'icon' => 'ticket', 'pages' => [
        ['key' => 'autopilot', 'label' => 'Autopilot', 'description' => 'Automatic AI replies to eligible tickets, posted by the cron.', 'sections' => [
            $s('Autopilot mode', ['autopilot_enabled', 'autopilot_draft_mode']),
            $s('The client chooses', ['autopilot_client_choice', 'autopilot_choice_clients', 'autopilot_client_daily', 'autopilot_terms_url'], 'The client ticks a box on a new ticket and can switch Sahdev on or off in the ticket. Only those tickets get a reply sent by Autopilot; every other ticket stays a draft for your team.'),
            $s('Ticket status after the AI acts', ['autopilot_status_handover', 'autopilot_status_reply', 'autopilot_ticket_statuses'], 'Autopilot does one of two things with a ticket. Choose where each one goes. To add a status, for example Escalated, open System Settings > Support Ticket Statuses in WHMCS and tick the options for Active Tickets and Awaiting Reply.'),
            $s('Reply identity', ['autopilot_admin_id']),
            $s('Reply limits', ['autopilot_max_replies', 'autopilot_cron_max_per_run', 'autopilot_only_first_reply']),
            $s('Reply delay', ['autopilot_delay_min_sec', 'autopilot_delay_max_sec'], 'Simulates a human response time.'),
            $s('Department filters', ['autopilot_allowed_depts', 'autopilot_blocked_depts', 'autopilot_blocked_topics']),
            $s('Safety thresholds', ['autopilot_max_sentiment', 'autopilot_tag_skipped']),
        ]],
        ['key' => 'ticket_insights', 'label' => 'Ticket Insights'] + $whmcs('Insight results are shown on your WHMCS install. The insights cron is set up under Operations → Cron Center.'),
        ['key' => 'summaries', 'label' => 'Summaries'] + $whmcs('Ticket summaries are shown on your WHMCS install. The summarizer is switched on under Settings → Global feature switches.'),
        ['key' => 'timeline_settings', 'label' => 'Case Timeline'] + $whmcs('Case Timeline sources are still set on your WHMCS install.'),
    ]],
    ['key' => 'knowledge', 'label' => 'Knowledge', 'icon' => 'book-open', 'pages' => [
        ['key' => 'knowledgebase', 'label' => 'Knowledgebase', 'sections' => [
            $s('Knowledge snippets in replies', ['rag_knowledge_enabled', 'rag_max_snippets']),
        ]] + $whmcs('Articles come from your WHMCS knowledge base.'),
        ['key' => 'canned_responses', 'label' => 'Canned Responses'] + $whmcs('Canned responses live in WHMCS.'),
        ['key' => 'prompt_manager', 'label' => 'Prompts & Personas', 'description' => 'The prompts Sahdev sends to the AI. Edit one to override it for this workspace; reset to go back to the default.', 'sections' => [
            ['title' => 'Prompts', 'library' => 'prompts'],
            $adv(['system_prompt', 'user_prompt_template']),
        ]],
        ['key' => 'intents', 'label' => 'Intents', 'description' => 'Reply intents staff pick when drafting, each with its directive to the AI.', 'sections' => [['title' => 'Intents', 'library' => 'intents']]],
    ]],
    ['key' => 'operations', 'label' => 'Operations', 'icon' => 'wrench', 'pages' => [
        ['key' => 'admin_copilot', 'label' => 'Admin Copilot', 'description' => 'The Ops Copilot drawer in WHMCS admin.', 'sections' => [
            $s('Copilot', ['copilot_enabled', 'copilot_temperature', 'copilot_max_tokens', 'copilot_stream_enabled', 'copilot_shortcut_key', 'copilot_system_prompt']),
            $s('Operation safety', ['ops_require_password_tier3', 'copilot_database_policy_json']),
        ]],
        ['key' => 'mcp_tools', 'label' => 'MCP tools', 'description' => 'What Sahdev AI may do with the hosting panels you connected under Portal > MCP connectors.', 'sections' => [
            $s('MCP connectors for Sahdev AI', ['mcp_tools_enabled', 'mcp_tools_copilot', 'mcp_tools_fix_chat', 'mcp_tools_changes']),
            $s('Account keys', ['mcp_token_hours']),
            $adv(['mcp_servers_json', 'mcp_templates_json']),
        ]],
        ['key' => 'copilot_widget_settings', 'label' => 'Copilot Widget', 'sections' => [
            $s('Where the Copilot launcher shows', ['header_widget_enabled', 'service_page_widget_enabled']),
            $s('Appearance', ['copilot_widget_json']),
        ]],
        ['key' => 'server_health', 'label' => 'Server health', 'description' => 'Server telemetry and ticket-surge detection.', 'sections' => [
            $s('Server telemetry', ['telemetry_enabled', 'telemetry_poll_interval_mins']),
            $s('Ticket surge (incident) detection', ['incident_detection_enabled', 'incident_threshold_tickets', 'incident_window_hours', 'incident_new_tickets_only', 'incident_ignore_departments', 'incident_baseline_factor', 'incident_quiet_hours', 'incident_autoclose_hours']),
        ]],
        ['key' => 'incidents', 'label' => 'Incidents'] + $whmcs('Incidents are listed on your WHMCS install. Detection is set up under Operations → Server health.'),
        ['key' => 'tools', 'label' => 'Diagnostic Tools', 'description' => 'Server diagnostics through ToolsAPI.', 'sections' => [
            $s('Tools execution', ['tools_execution_enabled', 'tools_normalize_enabled', 'tools_include_raw_fallback']),
            $s('ToolsAPI connection', ['tools_api_base_url', 'tools_openapi_url', 'tools_api_key_encrypted']),
            $s('Limits', ['tools_max_tools_per_ticket', 'tools_request_timeout_sec', 'tools_request_retry_count', 'tools_cron_max_per_run', 'tools_cron_statuses']),
            $s('Target filters', ['tools_filter_domains', 'tools_filter_ips', 'tools_filter_emails'], 'Wildcard patterns of targets tools may never run against.'),
        ]],
        ['key' => 'cron_center', 'label' => 'Cron Center', 'sections' => [
            $s('Ticket insights cron', ['cron_insights_enabled', 'cron_insights_interval_hours', 'cron_insights_max_per_run', 'cron_insights_statuses', 'auto_sentiment']),
            $s('Other cron jobs', ['metrics_cron_enabled']),
            $s('Cron URLs', ['insights_cron_http_url', 'insights_cron_cli_command']),
        ]],
    ]],
    ['key' => 'analytics_logs', 'label' => 'Analytics & Logs', 'icon' => 'chart-column', 'pages' => [
        ['key' => 'organization_intelligence', 'label' => 'Organization Intelligence'] + $whmcs('Shown on your WHMCS install.'),
        ['key' => 'analytics', 'label' => 'Analytics'] + $whmcs('Shown on your WHMCS install. AI usage and credits are under Credits → Usage.'),
        ['key' => 'audit_trail', 'label' => 'Audit Trail', 'links' => [['label' => 'WHMCS logs in Cloud', 'href' => '/portal/whmcs-logs']]] + $whmcs('Copied to Cloud as WHMCS logs.'),
        ['key' => 'module_logs', 'label' => 'Module Logs', 'links' => [['label' => 'WHMCS logs in Cloud', 'href' => '/portal/whmcs-logs'], ['label' => 'Cloud request logs', 'href' => '/portal/request-logs']]] + $whmcs('Copied to Cloud as WHMCS logs.'),
        ['key' => 'logs_maintenance', 'label' => 'Logs & Maintenance', 'sections' => [
            $s('Retention', ['metrics_retention_days', 'ops_journal_retention_days']),
        ]],
    ]],
    ['key' => 'settings', 'label' => 'Settings', 'icon' => 'sliders', 'pages' => [
        ['key' => 'settings', 'label' => 'Global feature switches', 'sections' => [
            $s('Appearance', ['ui_theme_mode']),
            $s('AI response', ['temperature', 'max_tokens', 'max_tokens_fallback']),
            $s('Autonomous ticket features', ['tone_default', 'auto_analyze_on_load', 'summarizer_enabled', 'summarizer_threshold', 'quality_scorer_enabled', 'auto_tagging', 'translation_enabled']),
        ]],
        ['key' => 'privacy', 'label' => 'Privacy & AI context', 'description' => 'How much ticket and account data the AI sees, and what is masked first.', 'sections' => [
            $s('Context Engine', ['context_engine', 'context_memory_ai', 'context_memory_days', 'context_memory_keep_days', 'context_memory_scope'], 'Which engine builds what the AI reads about a ticket or chat. Engine 2 also remembers each customer\'s recent tickets and live chats.'),
            $s('Context extraction boundaries', ['max_messages', 'max_attachment_chars', 'max_images']),
            $s('PII scrubber & data protection', ['compliance_mode', 'pii_scrub_enabled', 'scrub_phones']),
            $s('Account Context 360 (read-only)', array_values(array_filter(array_keys($registry), fn ($k) => str_starts_with($k, 'context_enrichment_')))),
        ]],
        ['key' => 'sahdev_cloud', 'label' => 'Sahdev Cloud'] + $whmcs('The Cloud connection is set on each WHMCS install. Installs are listed under Licensing → Installations.'),
        ['key' => 'providers', 'label' => 'AI Providers', 'description' => 'Which AI provider each Sahdev feature uses on your WHMCS install.', 'links' => [['label' => 'BYOK providers', 'href' => '/portal/tenant-providers'], ['label' => 'Task routes', 'href' => '/portal/tenant-routes']], 'sections' => [
            $s('Provider roles', ['primary_provider_id', 'fallback_provider_id', 'copilot_primary_provider_id', 'copilot_fallback_provider_id']),
            $adv(['task_provider_map']),
        ]],
        ['key' => 'permissions', 'label' => 'Permissions'] + $whmcs('Staff permissions are WHMCS admin roles.'),
        ['key' => 'copilot_access', 'label' => 'Copilot Access'] + $whmcs('Copilot access is per WHMCS admin.'),
        ['key' => 'my_preferences', 'label' => 'My Preferences'] + $whmcs('Personal preferences belong to each WHMCS admin.'),
    ]],
];

$clean = fn (?string $t) => $t === null ? null : trim(preg_replace('/\s+/', ' ', rtrim(trim(html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8'), "> \t\n"), ' *:')));
$field = function (string $key) use ($registry, $extract, $fix, $clean): array {
    $r = $registry[$key] ?? throw new RuntimeException("Unknown setting {$key}");
    $e = $extract[$key] ?? [];
    $f = ['key' => $key, 'label' => $clean($e['label'] ?? null) ?: $r['label'], 'help' => $clean($e['help'] ?? null)];
    $control = match (true) {
        $r['secret'] => 'secret',
        str_ends_with($key, '_provider_id') => 'provider',
        $r['type'] === 'boolean' => 'switch',
        in_array($e['type'] ?? '', ['select', 'radio'], true) => 'select',
        ($e['type'] ?? '') === 'color' => 'color',
        in_array($r['type'], ['integer', 'number'], true) => 'number',
        ($e['type'] ?? '') === 'textarea' || ($r['type'] === 'text' && ! in_array($e['type'] ?? '', ['text', 'url'], true)) => 'textarea',
        default => 'text',
    };
    $f['control'] = $control;
    $f = array_merge($f, $fix[$key] ?? []);
    if ($f['control'] === 'select' && empty($f['options'])) {
        $f['options'] = array_values(array_filter(array_map(fn ($o) => ['value' => (string) $o['value'], 'label' => $clean(preg_replace('/^.*>>/', '', $o['label']))], $e['options'] ?? []), fn ($o) => ! str_contains($o['value'], '<?')));
        if (! $f['options']) {
            throw new RuntimeException("Select {$key} has no options");
        }
    }
    if ($f['control'] === 'select') {
        $f['options'] = array_map(fn ($o) => ['value' => (string) $o['value'], 'label' => $o['label']], $f['options']);
    }

    return array_filter($f, fn ($v) => $v !== null && $v !== '');
};

$placed = [];
foreach ($menu as $g => $group) {
    foreach ($group['pages'] as $p => $page) {
        foreach ($page['sections'] ?? [] as $i => $section) {
            if (isset($section['keys'])) {
                $menu[$g]['pages'][$p]['sections'][$i]['fields'] = array_map($field, $section['keys']);
                $placed += array_flip($section['keys']);
                unset($menu[$g]['pages'][$p]['sections'][$i]['keys']);
            }
        }
    }
}
$missing = array_diff(array_keys($registry), array_keys($placed));
if ($missing) {
    fwrite(STDERR, 'Not placed on any page: '.implode(', ', $missing)."\n");
    exit(1);
}
file_put_contents($out, json_encode(['version' => 1, 'source' => 'WHMCS Sahdev admin menu (controllers/AdminController.php)', 'groups' => $menu], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
echo 'Wrote '.$out.': '.count($placed).' settings on '.array_sum(array_map(fn ($g) => count($g['pages']), $menu))." pages\n";
