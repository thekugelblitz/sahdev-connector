<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

/**
 * SchemaManager
 *
 * Manages database migrations and self-healing table definitions for Sahdev AI 3.x
 * including Chat Copilot, Ops Journal, Atomic Rollbacks, MetricsCube-style aggregations,
 * and OpenRouter/Chat AI Providers.
 */
class SchemaManager
{
    /** Stock live chat macros: seeded into tblsahdevcli_canned_responses, and served read-only when that table cannot be read. */
    public const CANNED_DEFAULTS = [
        ['title' => 'Standard Greeting', 'shortcut' => '/hi', 'category' => 'General', 'template_text' => 'Hello! Thank you for reaching out to support. How may I assist you today?'],
        ['title' => 'Investigating Account', 'shortcut' => '/wait', 'category' => 'General', 'template_text' => 'I am reviewing your account and service configuration right now. Please allow me just 1-2 minutes.'],
        ['title' => 'DNS Propagation', 'shortcut' => '/dns', 'category' => 'Technical', 'template_text' => 'DNS changes typically take 1 to 24 hours to propagate globally. You can monitor the status at whatsmydns.net.'],
        ['title' => 'Ticket Escalation', 'shortcut' => '/escalate', 'category' => 'Support', 'template_text' => 'I have opened a priority ticket with our engineering team for this. You will receive an email update shortly.'],
        ['title' => 'Closing & Follow-up', 'shortcut' => '/bye', 'category' => 'General', 'template_text' => 'Is there anything else I can help you with today? Thank you for choosing us!'],
    ];

    /** tblconfiguration setting: "<version>|<unix time>" of the last full ensureAll() run. */
    private const STAMP_SETTING = 'SahdevCloudSchemaStamp';

    /** @var bool|null per request: has this version's ensureAll() run (its stamp)? null = not read yet */
    private static $current = null;

    /** @var bool true while ensureAll() runs, so its own steps never skip their checks */
    private static $running = false;

    /**
     * True when this version's ensureAll() has run. The ensure*() steps that every app poll, chat
     * message and console call reaches return early then, instead of 2-6 information_schema queries
     * each; a new version (or no stamp) checks again, and ensureAll() still re-checks hourly.
     */
    private static function current(): bool
    {
        if (self::$running) {
            return false;
        }
        if (self::$current === null) {
            require_once __DIR__ . '/Cloud/CloudMigrator.php';
            $stamp = self::schemaStamp();
            self::$current = $stamp !== null && $stamp[0] === Cloud\CloudMigrator::VERSION;
        }

        return self::$current;
    }

    /**
     * Ensure all tables, columns, and indexes exist. Safe to run repeatedly. Every admin page calls
     * this and the checks are some 200 information_schema queries, so they run once per version and
     * then at most hourly, which also retries a step that failed. $force runs them now (activate, upgrade).
     */
    public static function ensureAll(bool $force = false): void
    {
        require_once __DIR__ . '/Cloud/CloudMigrator.php';
        $stamp = self::schemaStamp();
        if (!$force && $stamp !== null && $stamp[0] === Cloud\CloudMigrator::VERSION && time() - (int) $stamp[1] < 3600) {
            return;
        }

        self::$running = true;
        self::ensureProviderColumns();
        self::ensureSettingsColumns();
        self::ensureAutopilotStatusColumns();
        self::ensureSentimentColumns();
        self::ensureChatSessionsTable();
        self::ensureChatMessagesTable();
        self::ensureOpsJournalTable();
        self::ensureCopilotOperationTables();
        self::ensureMetricsTables();
        self::ensureVisitorTable();
        self::ensureClientChatPromptsTable();
        self::ensureRateLimitsTable();
        self::ensureWebsiteDataSourcesTable();
        self::ensureAdminPresenceTable();
        self::ensureMobileTokensTable();
        self::ensureMobileFcmTokensTable();
        self::ensureCannedResponsesTable();
        self::ensureToolCacheTable();
        self::ensureMcpBindingsTable();
        self::ensureCloudNoncesTable();
        self::ensureIncidentCenterTables();
        require_once __DIR__ . '/MonitorRules.php';
        MonitorRules::ensureSchema();
        require_once __DIR__ . '/ServerCheckLog.php';
        ServerCheckLog::ensureSchema();
        require_once __DIR__ . '/DomainWatch.php';
        DomainWatch::ensureSchema();
        require_once __DIR__ . '/AccountTransaction.php';
        AccountTransaction::ensureSchema();
        require_once __DIR__ . '/AccountProposals.php';
        AccountProposals::ensureSchema();
        // 6.10.39: what staff see behind a change.
        ChangeHistory::ensureSchema();
        require_once __DIR__ . '/ClientAccess.php';
        ClientAccess::ensureSchema();
        require_once __DIR__ . '/FixChat.php';
        FixChat::ensureSchema();
        require_once __DIR__ . '/AccountShell.php';
        AccountShell::ensureSchema();
        require_once __DIR__ . '/AccountHelper.php';
        AccountHelper::ensureSchema();
        require_once __DIR__ . '/ConversationMemory.php';
        ConversationMemory::ensureSchema();
        require_once __DIR__ . '/ClientMemory.php';
        ClientMemory::ensureSchema();
        require_once __DIR__ . '/BotLinks.php';
        BotLinks::ensureSchema();
        require_once __DIR__ . '/Bi.php';
        Bi::ensureSchema();
        try { CaseTimeline::schema(); } catch (\Throwable $e) { /* Optional timeline remains disabled until its storage is available. */ }
        require_once __DIR__ . '/DiagnosticPolicy.php';
        try { DiagnosticPolicy::migrate(); } catch (\Throwable $e) { error_log('Sahdev diagnostic migration failed: ' . $e->getMessage()); }
        require_once __DIR__ . '/ChatServerModule.php';
        try { ChatServerModule::installLoader(); } catch (\Throwable $e) { /* WHMCS cannot write modules/servers: INSTALL.md says to upload it. */ }
        self::$running = false;

        if (class_exists('\WHMCS\Config\Setting')) {
            try {
                \WHMCS\Config\Setting::setValue(self::STAMP_SETTING, Cloud\CloudMigrator::VERSION . '|' . time());
            } catch (\Throwable $e) { /* No stamp: the checks run again on the next call. */ }
        }
        self::$current = null;
    }

    /** @return string[]|null [version, unix time] of the last full run, or null when unknown */
    private static function schemaStamp(): ?array
    {
        if (!class_exists('\WHMCS\Config\Setting')) {
            return null;
        }
        try {
            $parts = explode('|', (string) \WHMCS\Config\Setting::getValue(self::STAMP_SETTING), 2);
            return count($parts) === 2 ? $parts : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Ticket statuses after Autopilot acts, synced with Sahdev Cloud. 6.0.6 kept them in two local columns:
     * their values move over once and are sent to Cloud before Cloud's (empty) values could replace them.
     */
    public static function ensureAutopilotStatusColumns(): void
    {
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_settings')) {
                return;
            }
            foreach (['autopilot_status_handover' => 'autopilot_handover_status', 'autopilot_status_reply' => 'autopilot_reply_status'] as $new => $old) {
                if (Capsule::schema()->hasColumn('tblsahdevcli_settings', $new)) {
                    continue;
                }
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) use ($new) {
                    $table->string($new, 128)->nullable();
                });
                $value = Capsule::schema()->hasColumn('tblsahdevcli_settings', $old) ? (string) Capsule::table('tblsahdevcli_settings')->value($old) : '';
                if ($value !== '') {
                    Capsule::table('tblsahdevcli_settings')->update([$new => $value]);
                    Cloud\CloudSync::addPending([$new]);
                }
            }
            // 6.10.23: look into the ticket before a reply and check the reply before it goes out (TicketAgent). Off until switched on.
            if (!Capsule::schema()->hasColumn('tblsahdevcli_settings', 'autopilot_agent')) {
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                    $table->boolean('autopilot_agent')->default(0);
                });
            }
            // More statuses Autopilot answers, for this WHMCS only (JSON list; empty = the built-in ones).
            if (!Capsule::schema()->hasColumn('tblsahdevcli_settings', 'autopilot_statuses')) {
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                    $table->text('autopilot_statuses')->nullable();
                });
            }
        } catch (\Throwable $e) {
            error_log('Sahdev Autopilot status columns: ' . $e->getMessage()); // defaults apply
        }
    }

    /** The insights decision Autopilot follows: 'guide' or 'human' (null = not decided). */
    public static function ensureSentimentColumns(): void
    {
        try {
            if (Capsule::schema()->hasTable('tblsahdevcli_sentiment') && !Capsule::schema()->hasColumn('tblsahdevcli_sentiment', 'autopilot_route')) {
                Capsule::schema()->table('tblsahdevcli_sentiment', function ($table) {
                    $table->string('autopilot_route', 16)->nullable();
                });
            }
        } catch (\Throwable $e) {
            // Autopilot then decides in the reply call alone
        }
    }

    /**
     * Extend tblsahdevcli_providers with purpose ('ticket', 'chat', 'both') and custom headers.
     */
    public static function ensureProviderColumns(): void
    {
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_providers')) {
                return;
            }

            if (!Capsule::schema()->hasColumn('tblsahdevcli_providers', 'purpose')) {
                Capsule::schema()->table('tblsahdevcli_providers', function ($table) {
                    $table->string('purpose', 32)->default('both')->after('provider_type');
                });
            }

            if (!Capsule::schema()->hasColumn('tblsahdevcli_providers', 'custom_headers')) {
                Capsule::schema()->table('tblsahdevcli_providers', function ($table) {
                    $table->text('custom_headers')->nullable()->after('model_name');
                });
            }

            if (!Capsule::schema()->hasColumn('tblsahdevcli_providers', 'context_window')) {
                Capsule::schema()->table('tblsahdevcli_providers', function ($table) {
                    $table->integer('context_window')->default(32768)->after('model_name');
                });
            }

            // A Sahdev Cloud library model shown in the provider pickers (CloudSync::pullModels); null = a WHMCS provider.
            if (!Capsule::schema()->hasColumn('tblsahdevcli_providers', 'cloud_model_id')) {
                Capsule::schema()->table('tblsahdevcli_providers', function ($table) {
                    $table->unsignedInteger('cloud_model_id')->nullable()->default(null);
                });
            }
        } catch (\Throwable $e) {
            // Ignore benign duplicate or existing column
        }
    }

    /**
     * Extend tblsahdevcli_settings with copilot and client chat configuration.
     */
    public static function ensureSettingsColumns(): void
    {
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_settings')) {
                return;
            }

            $columns = [
                'ui_theme_mode'                => ['type' => 'string', 'length' => 32, 'default' => 'black'],
                // Admin Ops Copilot
                'copilot_enabled'              => ['type' => 'boolean', 'default' => 1],
                'copilot_primary_provider_id'  => ['type' => 'integer', 'default' => 0],
                'copilot_fallback_provider_id' => ['type' => 'integer', 'default' => 0],
                'copilot_system_prompt'        => ['type' => 'longtext'],
                'copilot_database_policy_json' => ['type' => 'longtext'],
                'copilot_temperature'          => ['type' => 'decimal', 'precision' => 3, 'scale' => 2, 'default' => 0.70],
                'copilot_max_tokens'           => ['type' => 'integer', 'default' => 2048],
                'copilot_stream_enabled'       => ['type' => 'boolean', 'default' => 1],
                'copilot_shortcut_key'         => ['type' => 'string', 'length' => 32, 'default' => 'Ctrl+Space'],
                'copilot_widget_json'          => ['type' => 'longtext'],
                // 6.9.80: MCP connectors (hosting panels through Sahdev Cloud) as AI tools. Off until turned on;
                // the AI only looks until mcp_tools_changes is on (McpTools).
                'mcp_tools_enabled'            => ['type' => 'boolean', 'default' => 0],
                'mcp_tools_copilot'            => ['type' => 'boolean', 'default' => 1],
                'mcp_tools_fix_chat'           => ['type' => 'boolean', 'default' => 1],
                'mcp_tools_changes'            => ['type' => 'boolean', 'default' => 0],
                // 6.9.94: the customer AI assistant in the client area (ClientAi). Off until turned on.
                'mcp_tools_client_ai'          => ['type' => 'boolean', 'default' => 1],
                'client_ai_enabled'            => ['type' => 'boolean', 'default' => 0],
                'client_ai_name'               => ['type' => 'string', 'length' => 64, 'default' => 'AI Assistant'],
                'client_ai_tagline'            => ['type' => 'string', 'length' => 255, 'default' => null, 'nullable' => true],
                'client_ai_accent'             => ['type' => 'string', 'length' => 16, 'default' => null, 'nullable' => true],
                'client_ai_access'             => ['type' => 'string', 'length' => 16, 'default' => 'active'],
                'client_ai_products'           => ['type' => 'text', 'nullable' => true],
                'client_ai_hosting'            => ['type' => 'string', 'length' => 16, 'default' => 'look'],
                'client_ai_servers'            => ['type' => 'text', 'nullable' => true],
                'client_ai_blocked'            => ['type' => 'text', 'nullable' => true],
                'client_ai_day_messages'       => ['type' => 'integer', 'default' => 30],
                'client_ai_month_messages'     => ['type' => 'integer', 'default' => 300],
                'client_ai_day_changes'        => ['type' => 'integer', 'default' => 10],
                'client_ai_max_chars'          => ['type' => 'integer', 'default' => 4000],
                'client_ai_keep_days'          => ['type' => 'integer', 'default' => 365],
                'client_ai_day_usd'            => ['type' => 'string', 'length' => 16, 'default' => '0'],
                'client_ai_month_usd'          => ['type' => 'string', 'length' => 16, 'default' => '0'],
                'client_ai_images_day'         => ['type' => 'integer', 'default' => 20],
                'client_ai_max_failed'         => ['type' => 'integer', 'default' => 5],  // 6.10.59: failed changes in one chat before staff take over
                'client_ai_chat_cents'         => ['type' => 'integer', 'default' => 50], // 6.10.59: most AI credit for one chat (US cents)
                'client_ai_limits'             => ['type' => 'text', 'nullable' => true], // 6.10.59: the maximums from Cloud (ClientAi::CAPS), JSON
                'client_ai_instructions'       => ['type' => 'text', 'nullable' => true],
                'client_ai_disclaimer'         => ['type' => 'string', 'length' => 255, 'default' => null, 'nullable' => true],
                'client_ai_terms_url'          => ['type' => 'string', 'length' => 255, 'default' => null, 'nullable' => true],
                'client_ai_privacy_url'        => ['type' => 'string', 'length' => 255, 'default' => null, 'nullable' => true],
                'client_ai_starters_json'      => ['type' => 'text', 'nullable' => true],
                // 6.9.81: WHMCS servers and block templates for MCP (McpServers), and the hours a bound account key lives.
                'mcp_servers_json'             => ['type' => 'longtext'],
                'mcp_templates_json'           => ['type' => 'longtext'],
                'mcp_token_hours'              => ['type' => 'integer', 'default' => 2],

                // Client Live Chat
                'client_chat_enabled'          => ['type' => 'boolean', 'default' => 1],
                'client_chat_provider_id'      => ['type' => 'integer', 'default' => 0],
                'client_chat_fallback_provider_id' => ['type' => 'integer', 'default' => 0],
                'client_chat_admin_id'         => ['type' => 'integer', 'default' => null, 'nullable' => true],
                'client_chat_admin_username'   => ['type' => 'string', 'length' => 64, 'default' => null, 'nullable' => true],
                'client_chat_department_id'    => ['type' => 'integer', 'default' => null, 'nullable' => true],
                'client_chat_model_name'       => ['type' => 'string', 'length' => 128, 'default' => 'openai/gpt-4o-mini'],
                'client_chat_title'            => ['type' => 'string', 'length' => 128, 'default' => 'Hosting Support Assistant'],
                'client_chat_logo'             => ['type' => 'string', 'length' => 500, 'default' => null, 'nullable' => true],
                'client_chat_brand_color'      => ['type' => 'string', 'length' => 32, 'default' => '#0d6efd'],
                'client_chat_position'         => ['type' => 'string', 'length' => 32, 'default' => 'bottom-right'],
                'client_chat_welcome_message'  => ['type' => 'text'],
                'client_chat_require_prechat'  => ['type' => 'boolean', 'default' => 0],
                'client_chat_require_auth'     => ['type' => 'boolean', 'default' => 0],
                // 6.10.88: who may attach a picture in the live chat: off, clients (signed-in customers) or everyone.
                'client_chat_images'           => ['type' => 'string', 'length' => 16, 'default' => 'clients'],
                'client_chat_proactive_delay'   => ['type' => 'integer', 'default' => 15],
                'client_chat_proactive_message' => ['type' => 'text'],
                'client_chat_kb_enabled'        => ['type' => 'boolean', 'default' => 1],
                'client_chat_system_prompt'    => ['type' => 'longtext'],
                'client_chat_debug'            => ['type' => 'boolean', 'default' => 0],

                // Client Live Chat Data Sources (Granular Self-Help & Presales Scope)
                'client_chat_ds_services'           => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_domains'            => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_invoices'           => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_tickets'            => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_kb'                 => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_network_issues'     => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_catalog'            => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_domain_pricing'     => ['type' => 'boolean', 'default' => 1],
                // Client-Isolated Scope Additions
                'client_chat_ds_server_nameservers' => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_hosting_addons'     => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_credit_balance'     => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_ssl_orders'         => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_domain_addons'      => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_config_options'     => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_quotes'             => ['type' => 'boolean', 'default' => 1],
                // Public Scope Additions
                'client_chat_ds_announcements'      => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_promotions'         => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_payment_gateways'   => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_departments'        => ['type' => 'boolean', 'default' => 1],
                'client_chat_ds_websites'           => ['type' => 'boolean', 'default' => 1],

                // Client Live Chat Widget Dimensions & Themes
                'client_chat_width'             => ['type' => 'integer', 'default' => 380],
                'client_chat_height'            => ['type' => 'integer', 'default' => 560],
                'client_chat_expand_width'      => ['type' => 'integer', 'default' => 700],
                'client_chat_expand_height'     => ['type' => 'integer', 'default' => 720],
                'client_chat_theme'             => ['type' => 'string', 'length' => 32, 'default' => 'modern_light'],
                'client_chat_launcher_style'    => ['type' => 'string', 'length' => 32, 'default' => 'circular'],
                'client_chat_launcher_text'     => ['type' => 'string', 'length' => 64, 'default' => 'Chat with Us'],
                'client_chat_history_enabled'   => ['type' => 'boolean', 'default' => 1],

                // Client Live Chat Branding & AI Compliance
                'client_chat_powered_by_show'    => ['type' => 'boolean', 'default' => 1],
                'client_chat_powered_by_text'    => ['type' => 'string', 'length' => 128, 'default' => 'Powered by Sahdev AI'],
                'client_chat_powered_by_url'     => ['type' => 'string', 'length' => 255, 'default' => ''],
                'client_chat_disclaimer_enabled' => ['type' => 'boolean', 'default' => 1],
                'client_chat_disclaimer_text'    => ['type' => 'text'],

                // Client Live Chat Quotas, Rate Limits & Token Protection
                'client_chat_auth_limit_count'   => ['type' => 'integer', 'default' => 100],
                'client_chat_auth_limit_window'  => ['type' => 'string', 'length' => 16, 'default' => 'daily'],
                'client_chat_guest_limit_count'  => ['type' => 'integer', 'default' => 30],
                'client_chat_max_msg_chars'      => ['type' => 'integer', 'default' => 1000],
                'client_chat_max_session_chars'  => ['type' => 'integer', 'default' => 30000],
                'client_chat_limit_message'      => ['type' => 'text'],
                'client_chat_guest_limit_message'=> ['type' => 'text'],
                // 6.10.13: message speed and the spam guard, read by ChatSpam rules; Cloud caps each at the super admin ceiling
                'client_chat_rate_visitor_minute'   => ['type' => 'integer', 'default' => 20],
                'client_chat_rate_ip_minute'        => ['type' => 'integer', 'default' => 120],
                'client_chat_spam_guard'            => ['type' => 'boolean', 'default' => 1],
                'client_chat_spam_mute_at'          => ['type' => 'integer', 'default' => 3],
                'client_chat_spam_mute_minutes'     => ['type' => 'integer', 'default' => 30],
                'client_chat_spam_block_at'         => ['type' => 'integer', 'default' => 5],
                'client_chat_spam_block_minutes'    => ['type' => 'integer', 'default' => 360],
                'client_chat_spam_ip_block_at'      => ['type' => 'integer', 'default' => 15],
                'client_chat_spam_ip_block_minutes' => ['type' => 'integer', 'default' => 60],
                'client_chat_spam_words'            => ['type' => 'text'],

                // Enterprise AI Features: PII Redaction, CSAT, Audio Chimes & Starter Prompts
                'client_chat_pii_masking'        => ['type' => 'boolean', 'default' => 1],
                'client_chat_csat_enabled'       => ['type' => 'boolean', 'default' => 1],
                'client_chat_sound_enabled'      => ['type' => 'boolean', 'default' => 1],
                'client_chat_starter_chips'      => ['type' => 'text'],
                'client_chat_whatsapp_enabled'   => ['type' => 'boolean', 'default' => 0],
                'client_chat_whatsapp_number'    => ['type' => 'string', 'default' => ''],
                'client_chat_whatsapp_message'   => ['type' => 'text'],
                'client_chat_whatsapp_departments' => ['type' => 'text'],
                'client_chat_wa_verified_label'  => ['type' => 'text'],
                'client_chat_wa_live_label'      => ['type' => 'text'],
                'client_chat_wa_hero_title'      => ['type' => 'text'],
                'client_chat_wa_hero_subtitle'   => ['type' => 'text'],
                'client_chat_wa_dept_heading'    => ['type' => 'text'],
                'client_chat_wa_speed_label'     => ['type' => 'text'],
                'client_chat_siri_orb_enabled'   => ['type' => 'boolean', 'default' => 1],
                // 6.10.10: FAQ, help and custom link buttons (kind|label|https address, one a line, at most 8)
                'client_chat_links'              => ['type' => 'text'],

                // Live Agent Console, Real-Time Takeover & External Embedding
                'client_chat_human_takeover_enabled' => ['type' => 'boolean', 'default' => 1],
                'client_chat_sound_admin_alert'      => ['type' => 'boolean', 'default' => 1],
                'client_chat_sound_type'             => ['type' => 'string', 'length' => 32, 'default' => 'chime'],
                'client_chat_alert_duration'         => ['type' => 'integer', 'default' => 15],
                'client_chat_console_poll_interval'  => ['type' => 'integer', 'default' => 2],
                'client_chat_cors_origins'           => ['type' => 'text'],
                'client_chat_external_embed_enabled' => ['type' => 'boolean', 'default' => 1],

                // Safe Ops & Rollback Governance
                'ops_journal_retention_days'   => ['type' => 'integer', 'default' => 90],
                'ops_require_password_tier3'   => ['type' => 'boolean', 'default' => 1],

                // Organization Intelligence & Metrics
                'metrics_cron_enabled'         => ['type' => 'boolean', 'default' => 1],
                'metrics_retention_days'       => ['type' => 'integer', 'default' => 365],

                // Firebase Cloud Messaging (FCM HTTP v1) Push Notifications
                'firebase_enabled'              => ['type' => 'boolean', 'default' => 0],
                'firebase_project_id'           => ['type' => 'string', 'length' => 128, 'default' => ''],
                'firebase_service_account_json' => ['type' => 'longtext'],
                'firebase_gateway_url'          => ['type' => 'string', 'length' => 255, 'default' => ''],
                'firebase_notify_new_visitor'   => ['type' => 'boolean', 'default' => 1],
                'firebase_notify_summons'       => ['type' => 'boolean', 'default' => 1],
                'firebase_notify_chat_messages' => ['type' => 'boolean', 'default' => 1],
                'firebase_notify_tickets'       => ['type' => 'boolean', 'default' => 1],
                'firebase_notify_system_alerts' => ['type' => 'boolean', 'default' => 1],

                // Granular Live Chat Notification & Multi-Staff Deduplication
                'client_chat_notify_new_visitor'       => ['type' => 'boolean', 'default' => 1],
                'client_chat_notify_human_summon'      => ['type' => 'boolean', 'default' => 1],
                'client_chat_alert_focus_mode'         => ['type' => 'boolean', 'default' => 1],
                'client_chat_alert_dedup_active_staff' => ['type' => 'boolean', 'default' => 1],

                // Client Live Chat Tool Calling Automation
                'client_chat_tools_enabled'            => ['type' => 'boolean', 'default' => 0],
                'client_chat_tool_max_executions'      => ['type' => 'integer', 'default' => 2],
                'client_chat_tool_cache_ttl'           => ['type' => 'integer', 'default' => 900],

                // UI Theme Mode: white, dark, black (Charcoal Black #222222 & #000000)
                'ui_theme_mode'                        => ['type' => 'string', 'length' => 32, 'default' => 'black'],

                // Created by the v5 settings page until it moved to Sahdev Cloud; still read here.
                'scrub_emails'                         => ['type' => 'boolean', 'default' => 1],
                'scrub_cc'                             => ['type' => 'boolean', 'default' => 1],
                'scrub_ips'                            => ['type' => 'boolean', 'default' => 1],
                'scrub_passwords'                      => ['type' => 'boolean', 'default' => 1],
                'context_enrichment_hosting'           => ['type' => 'boolean', 'default' => 1],
                'telemetry_enabled'                    => ['type' => 'integer', 'default' => 1],
                'telemetry_poll_interval_mins'         => ['type' => 'integer', 'default' => 15],
                'incident_detection_enabled'           => ['type' => 'integer', 'default' => 1],
                'incident_threshold_tickets'           => ['type' => 'integer', 'default' => 3],
                'incident_window_hours'                => ['type' => 'integer', 'default' => 3],
                'incident_quiet_hours'                 => ['type' => 'integer', 'default' => 6],
                'incident_autoclose_hours'             => ['type' => 'integer', 'default' => 24],
                'incident_new_tickets_only'            => ['type' => 'boolean', 'default' => 1],
                'incident_ignore_departments'          => ['type' => 'string', 'length' => 255, 'default' => ''],
                'incident_baseline_factor'             => ['type' => 'decimal', 'precision' => 4, 'scale' => 2, 'default' => 2.00],
                'rag_knowledge_enabled'                => ['type' => 'integer', 'default' => 1],
                'rag_max_snippets'                     => ['type' => 'integer', 'default' => 3],
                'header_widget_enabled'                => ['type' => 'integer', 'default' => 1],
                'service_page_widget_enabled'          => ['type' => 'integer', 'default' => 1],

                // v6 Sahdev Cloud connector. 'local' keeps v5 processing until an admin switches.
                'processing_mode'                      => ['type' => 'string', 'length' => 16, 'default' => 'local'],
                'cloud_base_url'                       => ['type' => 'string', 'length' => 255, 'nullable' => true],
                'cloud_key_id'                         => ['type' => 'string', 'length' => 64, 'nullable' => true],
                'cloud_key_secret_encrypted'           => ['type' => 'text'], // WHMCS encrypt()
                'cloud_instance_id'                    => ['type' => 'string', 'length' => 64, 'nullable' => true],
                'cloud_license_token'                  => ['type' => 'text'],
                'cloud_last_heartbeat'                 => ['type' => 'string', 'length' => 32, 'nullable' => true],
                'cloud_last_error'                     => ['type' => 'string', 'length' => 500, 'nullable' => true],
                'cloud_latest_release'                 => ['type' => 'text'], // JSON: newest connector and app release Cloud holds (ConnectorUpdater)
                'cloud_relay_hosts'                    => ['type' => 'text'],
                'cloud_synced_at'                      => ['type' => 'string', 'length' => 32, 'nullable' => true], // first full push done; pulls start after it
                'cloud_routes_synced_at'               => ['type' => 'string', 'length' => 32, 'nullable' => true], // Copilot, live chat and planner routes first pushed; after that the Cloud routes win
                'cloud_byok'                           => ['type' => 'integer', 'nullable' => true], // Cloud library "byok" flag: own (BYOK) providers are offered only while it is not 0
                'cloud_tlds'                           => ['type' => 'text'], // Cloud library "tlds": top-level domains an address may end in; empty = built-in list
                'cloud_agent_name'                     => ['type' => 'string', 'length' => 64, 'nullable' => true], // Cloud library "agent_name": the name the workspace gave its AI; chats show it (ChatService::assistantName)
                'cloud_pending_settings'               => ['type' => 'text'], // JSON list of settings saved here that Cloud has not received yet
                'cloud_log_cursors'                    => ['type' => 'text'], // Phase 8.2: last shipped id per log source
                'cloud_migration_state'                => ['type' => 'text'], // v6: CloudMigrator report (JSON)
                // 6.9.66 Context Engine: v1 = the context Sahdev always built; v2 = cleaned messages, summaries, facts, customer memory (ContextEngine)
                'context_engine'                       => ['type' => 'string', 'length' => 8, 'default' => 'v1'],
                'context_memory_ai'                    => ['type' => 'boolean', 'default' => 1], // Engine 2: AI summaries of quiet tickets and ended chats (Sahdev Cloud ticket/summarize)
                'context_memory_days'                  => ['type' => 'integer', 'default' => 30], // Engine 2: how far back customer memory looks
                // 6.9.67: memory older than this is deleted (Cloud caps it at the platform maximum); account or contact memory
                'context_memory_keep_days'             => ['type' => 'integer', 'default' => 90],
                'context_memory_scope'                 => ['type' => 'string', 'length' => 16, 'default' => 'account'],
                'client_memory'                        => ['type' => 'boolean', 'default' => 0], // Context Engine 4: learn and use client memory (ClientMemory); Sahdev Cloud sets it
                'business_reports'                     => ['type' => 'boolean', 'default' => 0], // 6.10.24: the Business reports add-on is on (Bi::unlocked); Sahdev Cloud sets it
                'abis'                                 => ['type' => 'boolean', 'default' => 0], // the Advance Business Intelligence Suite add-on is on (Abis::unlocked); Sahdev Cloud sets it
                'autopilot_ticket_cents'               => ['type' => 'integer', 'default' => 50], // 6.10.52: most AI credit for one ticket; Cloud keeps to it
                'autopilot_limits'                     => ['type' => 'text', 'nullable' => true], // 6.10.52: the maximums from Cloud for the Ticket Autopilot page (AutopilotSettings), JSON
            ];

            foreach ($columns as $name => $spec) {
                if (!Capsule::schema()->hasColumn('tblsahdevcli_settings', $name)) {
                    Capsule::schema()->table('tblsahdevcli_settings', function ($table) use ($name, $spec) {
                        switch ($spec['type']) {
                            case 'boolean':
                                $table->boolean($name)->default($spec['default'] ?? 0);
                                break;
                            case 'integer':
                                $col = $table->integer($name);
                                if (!empty($spec['nullable'])) {
                                    $col->nullable();
                                } else {
                                    $col->default($spec['default'] ?? 0);
                                }
                                break;
                            case 'decimal':
                                $table->decimal($name, $spec['precision'], $spec['scale'])->default($spec['default'] ?? 0.0);
                                break;
                            case 'text':
                                $table->text($name)->nullable();
                                break;
                            case 'longtext':
                                $table->longText($name)->nullable();
                                break;
                            case 'string':
                            default:
                                $col = $table->string($name, $spec['length'] ?? 255);
                                if (!empty($spec['nullable'])) {
                                    $col->nullable();
                                } else {
                                    $col->default($spec['default'] ?? '');
                                }
                                break;
                        }
                    });
                }
            }

            try {
                if (Capsule::table('tblsahdevcli_settings')->count() === 0) {
                    Capsule::table('tblsahdevcli_settings')->insert([
                        'copilot_enabled'     => 1,
                        'client_chat_enabled' => 1,
                        'client_chat_kb_enabled' => 1,
                        'client_chat_brand_color' => '#0d6efd',
                        'client_chat_tools_enabled' => 0,
                        'created_at'          => \Carbon\Carbon::now(),
                        'updated_at'          => \Carbon\Carbon::now(),
                    ]);
                } else {
                    Capsule::table('tblsahdevcli_settings')
                        ->whereNull('copilot_enabled')
                        ->orWhere('copilot_enabled', 0)
                        ->update(['copilot_enabled' => 1]);

                    // Self-heal: ensure client_chat_kb_enabled is enabled and restore client_chat_enabled if wiped by settings bug
                    $currentSettings = Capsule::table('tblsahdevcli_settings')->first();
                    if ($currentSettings) {
                        $heal = [];
                        if (empty($currentSettings->client_chat_kb_enabled)) {
                            $heal['client_chat_kb_enabled'] = 1;
                        }
                        if (empty($currentSettings->client_chat_enabled)) {
                            $heal['client_chat_enabled'] = 1;
                        }
                        if (empty($currentSettings->client_chat_brand_color)) {
                            $heal['client_chat_brand_color'] = '#0d6efd';
                        }
                        if (!empty($heal)) {
                            Capsule::table('tblsahdevcli_settings')->where('id', $currentSettings->id)->update($heal);
                        }
                    }
                }
            } catch (\Throwable $e) {}
        } catch (\Throwable $e) {
            // Benign column migration
        }
    }

    /**
     * Chat Sessions: covers both Admin Ops Copilot threads and Visitor/Client Live Chats.
     */
    public static function ensureChatSessionsTable(): void
    {
        if (self::current()) {
            return;
        }
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_chat_sessions')) {
                Capsule::schema()->create('tblsahdevcli_chat_sessions', function ($table) {
                    $table->increments('id');
                    $table->string('session_uuid', 64)->unique();
                    $table->string('session_type', 32)->index(); // admin_copilot, client_livechat
                    $table->integer('admin_id')->unsigned()->default(0)->index();
                    $table->integer('client_id')->unsigned()->default(0)->index();
                    $table->string('visitor_token', 64)->nullable()->index();
                    $table->string('status', 32)->default('active')->index(); // active, taken_over, escalated_ticket, closed
                    $table->string('title', 255)->nullable();
                    $table->integer('assigned_admin_id')->unsigned()->default(0)->index();
                    $table->longText('metadata_json')->nullable();
                    $table->text('typing_preview')->nullable();
                    $table->timestamp('typing_at')->nullable();
                    $table->string('summon_status', 32)->default('none')->index();
                    $table->timestamp('summoned_at')->nullable()->index();
                    $table->string('source_domain', 255)->nullable()->index();
                    $table->text('source_page')->nullable();
                    $table->integer('takeover_timeout_mins')->default(0);
                    $table->timestamp('last_staff_message_at')->nullable();
                    $table->timestamp('last_message_at')->nullable()->index();
                    $table->timestamps();
                });
            }

            // Ensure columns exist if table was previously created
            $sessionCols = [
                'typing_preview'         => function ($table) { $table->text('typing_preview')->nullable(); },
                'typing_at'              => function ($table) { $table->timestamp('typing_at')->nullable(); },
                'summon_status'          => function ($table) { $table->string('summon_status', 32)->default('none')->index(); },
                'summoned_at'            => function ($table) { $table->timestamp('summoned_at')->nullable()->index(); },
                'source_domain'          => function ($table) { $table->string('source_domain', 255)->nullable()->index(); },
                'source_page'            => function ($table) { $table->text('source_page')->nullable(); },
                'takeover_timeout_mins'  => function ($table) { $table->integer('takeover_timeout_mins')->default(0); },
                'last_staff_message_at'  => function ($table) { $table->timestamp('last_staff_message_at')->nullable(); },
                'new_visitor_alerted'    => function ($table) { $table->boolean('new_visitor_alerted')->default(0)->index(); },
                'active_admin_ids'       => function ($table) { $table->text('active_admin_ids')->nullable(); },
                // 6.10.10: the name and photo the visitor sees for staff (an alias hides the real name), per admin
                'agent_display_name'     => function ($table) { $table->string('agent_display_name', 120)->nullable(); },
                'agent_photo'            => function ($table) { $table->string('agent_photo', 500)->nullable(); },
                'agent_profiles_json'    => function ($table) { $table->text('agent_profiles_json')->nullable(); },
            ];
            foreach ($sessionCols as $col => $fn) {
                if (!Capsule::schema()->hasColumn('tblsahdevcli_chat_sessions', $col)) {
                    Capsule::schema()->table('tblsahdevcli_chat_sessions', $fn);
                }
            }

            // Ensure utf8mb4 collation for full emoji and multilingual support
            try {
                Capsule::statement("ALTER TABLE tblsahdevcli_chat_sessions CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            } catch (\Throwable $e) {}
        } catch (\Throwable $e) {
            // Benign table creation
        }
    }

    /**
     * Chat Messages: stored conversation turn, action cards, tool calls.
     */
    public static function ensureChatMessagesTable(): void
    {
        if (self::current()) {
            return;
        }
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_chat_messages')) {
                Capsule::schema()->create('tblsahdevcli_chat_messages', function ($table) {
                    $table->increments('id');
                    $table->integer('session_id')->unsigned()->index();
                    $table->string('sender_type', 32)->index(); // user, assistant, system, staff
                    $table->integer('sender_id')->unsigned()->default(0);
                    $table->string('sender_name', 128)->nullable();
                    $table->longText('message_text')->nullable();
                    $table->longText('action_card_json')->nullable();
                    $table->longText('tool_calls_json')->nullable();
                    $table->longText('result_cards_json')->nullable();
                    $table->string('copilot_access_fingerprint', 64)->nullable();
                    $table->integer('tokens_used')->default(0);
                    $table->tinyInteger('rating')->nullable()->index(); // 1 = up, -1 = down
                    $table->text('rating_feedback')->nullable();
                    $table->tinyInteger('is_edited')->default(0)->index();
                    $table->timestamp('edited_at')->nullable();
                    $table->tinyInteger('is_deleted')->default(0)->index();
                    $table->timestamp('deleted_at')->nullable();
                    $table->tinyInteger('is_silent')->default(0);
                    $table->string('sender_photo', 500)->nullable();
                    $table->text('images_json')->nullable();
                    $table->timestamp('created_at')->useCurrent()->index();
                    $table->timestamp('updated_at')->nullable();
                });
            } else {
                // Migrate existing tables
                $msgCols = [
                    'result_cards_json' => function ($table) { $table->longText('result_cards_json')->nullable(); },
                    'copilot_access_fingerprint' => function ($table) { $table->string('copilot_access_fingerprint', 64)->nullable(); },
                    'rating'          => function ($table) { $table->tinyInteger('rating')->nullable()->index(); },
                    'rating_feedback' => function ($table) { $table->text('rating_feedback')->nullable(); },
                    'is_edited'       => function ($table) { $table->tinyInteger('is_edited')->default(0)->index(); },
                    'edited_at'       => function ($table) { $table->timestamp('edited_at')->nullable(); },
                    'is_deleted'      => function ($table) { $table->tinyInteger('is_deleted')->default(0)->index(); },
                    'deleted_at'      => function ($table) { $table->timestamp('deleted_at')->nullable(); },
                    'is_silent'       => function ($table) { $table->tinyInteger('is_silent')->default(0); },
                    'updated_at'      => function ($table) { $table->timestamp('updated_at')->nullable(); },
                    // 6.10.10: the photo the visitor sees beside a staff message
                    'sender_photo'    => function ($table) { $table->string('sender_photo', 500)->nullable(); },
                    // 6.10.80: the screenshots a staff member added to a Copilot message (CopilotImages)
                    'images_json'     => function ($table) { $table->text('images_json')->nullable(); },
                ];
                foreach ($msgCols as $col => $fn) {
                    if (!Capsule::schema()->hasColumn('tblsahdevcli_chat_messages', $col)) {
                        Capsule::schema()->table('tblsahdevcli_chat_messages', $fn);
                    }
                }
            }

            // Ensure utf8mb4 collation for full emoji and multilingual support
            try {
                Capsule::statement("ALTER TABLE tblsahdevcli_chat_messages CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            } catch (\Throwable $e) {}
        } catch (\Throwable $e) {
            // Benign table creation
        }
    }

    /**
     * Canned Responses & Shortcuts: quick macros and snippets for staff.
     */
    public static function ensureCannedResponsesTable(): void
    {
        if (self::current()) {
            return;
        }
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_canned_responses')) {
                Capsule::schema()->create('tblsahdevcli_canned_responses', function ($table) {
                    $table->increments('id');
                    $table->integer('admin_id')->unsigned()->default(1);
                    $table->string('title');
                    $table->string('shortcut', 64)->nullable()->index();
                    $table->text('template_text');
                    $table->string('tags')->nullable();
                    $table->string('category')->nullable();
                    $table->boolean('is_ai_generated')->default(0);
                    $table->timestamps();
                });
            } else {
                if (!Capsule::schema()->hasColumn('tblsahdevcli_canned_responses', 'shortcut')) {
                    Capsule::schema()->table('tblsahdevcli_canned_responses', function ($table) {
                        $table->string('shortcut', 64)->nullable()->index();
                    });
                }
            }

            // Seed default shortcuts if missing
            foreach (self::CANNED_DEFAULTS as $def) {
                $exists = Capsule::table('tblsahdevcli_canned_responses')->where('shortcut', $def['shortcut'])->exists();
                if (!$exists) {
                    Capsule::table('tblsahdevcli_canned_responses')->insert(array_merge($def, [
                        'admin_id'        => 1,
                        'is_ai_generated' => 0,
                        'created_at'      => \Carbon\Carbon::now(),
                        'updated_at'      => \Carbon\Carbon::now(),
                    ]));
                }
            }

            try {
                Capsule::statement("ALTER TABLE tblsahdevcli_canned_responses CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            } catch (\Throwable $e) {}
        } catch (\Throwable $e) {
            // Benign table creation
        }
    }

    /**
     * Ops Journal: Immutable 90-day execution log with pre-state snapshots and 1-click rollback.
     */
    public static function ensureOpsJournalTable(): void
    {
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_ops_journal')) {
                Capsule::schema()->create('tblsahdevcli_ops_journal', function ($table) {
                    $table->engine = 'InnoDB';
                    $table->increments('id');
                    $table->integer('session_id')->unsigned()->default(0)->index();
                    $table->integer('admin_id')->unsigned()->index();
                    $table->string('action_key', 64)->index();
                    $table->string('target_entity_type', 64)->index(); // client, service, invoice, ticket, domain, server, system
                    $table->integer('target_entity_id')->unsigned()->default(0)->index();
                    $table->string('description', 255);
                    $table->longText('parameters_json')->nullable();
                    $table->longText('state_before_json')->nullable();
                    $table->longText('state_after_json')->nullable();
                    $table->longText('compensation_recipe_json')->nullable();
                    $table->tinyInteger('risk_tier')->unsigned()->default(2)->index(); // 1 = read, 2 = reversible, 3 = destructive
                    $table->string('status', 32)->default('executed')->index(); // executed, rolled_back, failed
                    $table->timestamp('executed_at')->useCurrent()->index();
                    $table->timestamp('rolled_back_at')->nullable()->index();
                    $table->integer('rollback_admin_id')->unsigned()->default(0);
                    $table->text('rollback_error')->nullable();
                    $table->timestamps();
                });
            }
        } catch (\Throwable $e) {
            // Benign table creation
        }
    }

    /** Additive, durable proposals and append-only events for confirmed Copilot changes. */
    public static function ensureCopilotOperationTables(): void
    {
        if (self::current()) {
            return;
        }
        if (!Capsule::schema()->hasTable('tblsahdevcli_ops_proposals')) {
            Capsule::schema()->create('tblsahdevcli_ops_proposals', function ($table) {
                $table->engine = 'InnoDB';
                $table->increments('id');
                $table->string('proposal_uuid', 64)->unique();
                $table->integer('admin_id')->unsigned()->index();
                $table->integer('session_id')->unsigned()->index();
                $table->string('action_key', 64);
                $table->longText('card_json');
                $table->string('status', 32)->default('pending');
                $table->integer('journal_id')->unsigned()->nullable();
                $table->timestamp('expires_at');
                $table->timestamps();
            });
        }
        if (!Capsule::schema()->hasTable('tblsahdevcli_ops_events')) {
            Capsule::schema()->create('tblsahdevcli_ops_events', function ($table) {
                $table->engine = 'InnoDB';
                $table->increments('id');
                $table->string('proposal_uuid', 64)->nullable()->index();
                $table->integer('journal_id')->unsigned()->nullable()->index();
                $table->integer('admin_id')->unsigned()->index();
                $table->string('event', 40)->index();
                $table->text('message');
                $table->longText('details_json')->nullable();
                $table->timestamp('created_at')->useCurrent()->index();
            });
        }
    }

    /**
     * MetricsCube-Style Daily Rollups & AI Anomaly Tables.
     */
    public static function ensureMetricsTables(): void
    {
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_metrics_daily')) {
                Capsule::schema()->create('tblsahdevcli_metrics_daily', function ($table) {
                    $table->increments('id');
                    $table->date('metric_date')->index();
                    $table->string('metric_category', 32)->index(); // financial, clients, support, gateways, servers
                    $table->string('metric_key', 64)->index();
                    $table->decimal('metric_value', 14, 4)->default(0.0000);
                    $table->longText('metadata_json')->nullable();
                    $table->timestamps();
                    $table->unique(['metric_date', 'metric_category', 'metric_key'], 'metric_daily_unique');
                });
            }

            if (!Capsule::schema()->hasTable('tblsahdevcli_metrics_anomalies')) {
                Capsule::schema()->create('tblsahdevcli_metrics_anomalies', function ($table) {
                    $table->increments('id');
                    $table->timestamp('detected_at')->useCurrent()->index();
                    $table->string('category', 32)->index();
                    $table->string('severity', 16)->default('warning')->index(); // info, warning, critical
                    $table->string('title', 255);
                    $table->text('description');
                    $table->string('suggested_action_key', 64)->nullable();
                    $table->longText('suggested_action_payload')->nullable();
                    $table->string('status', 32)->default('active')->index(); // active, acknowledged, resolved, dismissed
                    $table->timestamp('resolved_at')->nullable();
                    $table->timestamps();
                });
            }
        } catch (\Throwable $e) {
            // Benign table creation
        }
    }

    /**
     * Client Chat Visitors: presence heartbeat, page tracking, and proactive invitations.
     */
    public static function ensureVisitorTable(): void
    {
        if (self::current()) {
            return;
        }
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_client_chat_visitors')) {
                Capsule::schema()->create('tblsahdevcli_client_chat_visitors', function ($table) {
                    $table->increments('id');
                    $table->string('visitor_token', 64)->unique();
                    $table->integer('client_id')->unsigned()->default(0)->index();
                    $table->string('visitor_name', 128)->nullable();
                    $table->string('visitor_email', 128)->nullable();
                    $table->string('ip_address', 45)->nullable();
                    $table->text('user_agent')->nullable();
                    $table->string('current_page', 512)->nullable();
                    $table->string('status', 32)->default('browsing')->index(); // browsing, chatting, invited
                    $table->timestamp('last_seen_at')->nullable()->index();
                    $table->timestamps();
                });
            }
        } catch (\Throwable $e) {
            // Benign table creation
        }
    }

    /**
     * Client Chat Prompt Library: modular prompts for persona, guardrails, context, grounding, and escalation.
     */
    public static function ensureClientChatPromptsTable(): void
    {
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_client_chat_prompts')) {
                Capsule::schema()->create('tblsahdevcli_client_chat_prompts', function ($table) {
                    $table->increments('id');
                    $table->string('prompt_key', 64)->unique();
                    $table->string('label', 128);
                    $table->text('description')->nullable();
                    $table->longText('default_content');
                    $table->longText('content');
                    $table->timestamps();
                });
            }
        } catch (\Throwable $e) {
            // Benign table creation
        }
    }

    /**
     * Ensure rate limits table exists for high-performance active throttling.
     */
    public static function ensureRateLimitsTable(): void
    {
        if (self::current()) {
            return;
        }
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_rate_limits')) {
                Capsule::schema()->create('tblsahdevcli_rate_limits', function ($table) {
                    $table->increments('id');
                    $table->string('rate_key', 128)->index();
                    $table->string('action_type', 32)->index();
                    $table->integer('hits')->default(1);
                    $table->integer('reset_at')->index();
                    $table->timestamps();
                });
            }
        } catch (\Throwable $e) {
            // Benign failure if table exists
        }
    }

    /**
     * Ensure website data sources table exists for public website AI summary grounding.
     */
    public static function ensureWebsiteDataSourcesTable(): void
    {
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_website_datasources')) {
                Capsule::schema()->create('tblsahdevcli_website_datasources', function ($table) {
                    $table->increments('id');
                    $table->string('name', 128);
                    $table->string('source_type', 32)->default('url'); // 'url' or 'custom'
                    $table->string('source_url', 255)->nullable();
                    $table->longText('custom_content')->nullable();
                    $table->longText('cached_content')->nullable();
                    $table->timestamp('last_synced_at')->nullable();
                    $table->string('sync_status', 32)->default('pending'); // 'pending', 'success', 'error'
                    $table->text('sync_error')->nullable();
                    $table->boolean('is_enabled')->default(1);
                    $table->timestamps();
                });
            }
        } catch (\Throwable $e) {
            // Benign failure
        }
    }

    /**
     * Ensure admin presence table exists for live chat operator monitoring and assignment.
     */
    public static function ensureAdminPresenceTable(): void
    {
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_admin_presence')) {
                Capsule::schema()->create('tblsahdevcli_admin_presence', function ($table) {
                    $table->increments('id');
                    $table->integer('admin_id')->unsigned()->unique();
                    $table->string('admin_name', 128)->nullable();
                    $table->timestamp('last_seen_at')->nullable()->index();
                    $table->boolean('is_online')->default(1)->index();
                    $table->integer('active_session_id')->unsigned()->default(0);
                    $table->timestamps();
                });
            }
            // 6.7.2: "away" in the staff app for a set time (MobilePresence); NULL = not away.
            if (!Capsule::schema()->hasColumn('tblsahdevcli_admin_presence', 'app_away_until')) {
                Capsule::schema()->table('tblsahdevcli_admin_presence', function ($table) {
                    $table->dateTime('app_away_until')->nullable();
                });
            }
        } catch (\Throwable $e) {
            // Benign failure
        }
    }

    /**
     * Nonces of signed Sahdev Cloud -> connector requests (the Cloud live chat console), for replay protection.
     */
    public static function ensureCloudNoncesTable(): void
    {
        if (self::current()) {
            return;
        }
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_cloud_nonces')) {
                Capsule::schema()->create('tblsahdevcli_cloud_nonces', function ($table) {
                    $table->increments('id');
                    $table->string('nonce', 64)->unique();
                    $table->integer('created_at')->unsigned()->index();
                });
            }
        } catch (\Throwable $e) {
            // Benign failure: ConsoleGateway refuses Cloud requests while the table is missing.
        }
    }

    /**
     * Incident Center (6.1): tracking columns on tblsahdevcli_incidents and the incident event log.
     * last_ticket_at starts from updated_at so incidents left open by older versions can close after their quiet period.
     */
    public static function ensureIncidentCenterTables(): void
    {
        $toPossible = false;
        try {
            if (Capsule::schema()->hasTable('tblsahdevcli_incidents')) {
                $columns = [
                    'last_ticket_at' => function ($t) { $t->timestamp('last_ticket_at')->nullable(); },
                    'closed_by' => function ($t) { $t->string('closed_by', 128)->nullable(); },
                    'auto_closed' => function ($t) { $t->boolean('auto_closed')->default(0); },
                    // 6.2.1: where the incident came from (tickets, server_check, staff) and whether the AI may mention it.
                    'source' => function ($t) { $t->string('source', 16)->default('tickets'); },
                    'share_with_ai' => function ($t) { $t->boolean('share_with_ai')->default(0); },
                    // 6.5.0: who leads it, false positives, and what staff published to customers.
                    'lead_admin_id' => function ($t) { $t->integer('lead_admin_id')->unsigned()->nullable(); },
                    'false_positive' => function ($t) { $t->boolean('false_positive')->default(0); },
                    'network_issue_id' => function ($t) { $t->integer('network_issue_id')->unsigned()->nullable(); },
                    'announcement_id' => function ($t) { $t->integer('announcement_id')->unsigned()->nullable(); },
                    // 6.8.2: the last status posted on the Sahdev status page (null: not published there).
                    'status_page_state' => function ($t) { $t->string('status_page_state', 16)->nullable(); },
                    // 6.8.7: incidents mirrored both ways with the status page. The key of one written in the portal
                    // ("p-12"; ours use the incident number), whether customers see it, and planned maintenance or notices.
                    'status_page_key' => function ($t) { $t->string('status_page_key', 64)->nullable()->index(); },
                    'status_page_hidden' => function ($t) { $t->boolean('status_page_hidden')->default(0); },
                    'kind' => function ($t) { $t->string('kind', 12)->default('incident'); },
                    'starts_at' => function ($t) { $t->dateTime('starts_at')->nullable(); },
                    'ends_at' => function ($t) { $t->dateTime('ends_at')->nullable(); },
                    // 6.9.17: staff keep this incident out of the server's status on the status page.
                    'status_page_skip' => function ($t) { $t->boolean('status_page_skip')->default(0); },
                    // 6.9.25: what customers last saw (title, impact, times, servers; JSON), so edits made in the portal show here.
                    'status_page_seen' => function ($t) { $t->text('status_page_seen')->nullable(); },
                ];
                foreach ($columns as $name => $add) {
                    if (!Capsule::schema()->hasColumn('tblsahdevcli_incidents', $name)) {
                        Capsule::schema()->table('tblsahdevcli_incidents', $add);
                        if ($name === 'last_ticket_at') {
                            Capsule::table('tblsahdevcli_incidents')->whereNull('last_ticket_at')
                                ->update(['last_ticket_at' => Capsule::raw('COALESCE(updated_at, detected_at)')]);
                        }
                        $toPossible = $toPossible || $name === 'source';
                    }
                }
            }
        } catch (\Throwable $e) {
            // Benign failure: IncidentCenterService skips auto-close while last_ticket_at is missing.
        }

        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_incident_events')) {
                Capsule::schema()->create('tblsahdevcli_incident_events', function ($table) {
                    $table->engine = 'InnoDB';
                    $table->increments('id');
                    $table->integer('incident_id')->unsigned()->index();
                    $table->string('kind', 32);
                    $table->string('actor', 128)->nullable();
                    $table->integer('ticket_id')->unsigned()->nullable();
                    $table->string('ref', 64)->nullable();
                    $table->text('body')->nullable();
                    $table->text('meta_json')->nullable();
                    $table->timestamp('created_at')->nullable();
                    $table->index(['incident_id', 'kind', 'ticket_id']);
                });
            }
        } catch (\Throwable $e) {
            // Benign failure: IncidentCenterService refuses broadcasts while this table is missing, since it guards resends.
        }

        // Once, when the source column arrives: every open incident so far came from ticket counting alone,
        // so it becomes a Possible incident that staff confirm or dismiss.
        if ($toPossible) {
            try {
                $now = date('Y-m-d H:i:s');
                foreach (Capsule::table('tblsahdevcli_incidents')->whereIn('status', ['Active', 'Investigating', 'Monitoring'])->get(['id', 'status']) as $inc) {
                    Capsule::table('tblsahdevcli_incidents')->where('id', $inc->id)->update(['status' => 'Possible', 'updated_at' => $now]);
                    Capsule::table('tblsahdevcli_incident_events')->insert(['incident_id' => $inc->id, 'kind' => 'status', 'actor' => 'Sahdev',
                        'body' => "{$inc->status} → Possible. Opened by ticket counting only: check the tickets, then confirm or dismiss.", 'created_at' => $now]);
                }
            } catch (\Throwable $e) {
                // Benign failure: the incidents stay as they were.
            }
        }

        // 6.2.2 repair: 6.2.1 made a Possible incident Active when a server check confirmed a problem on its server,
        // keeping the ticket-counting title, summary and tickets (billing questions among them). Those go back to
        // Possible; the next scan opens the server problem as its own incident. Repaired rows lose the server_check
        // source, so this runs once per row.
        try {
            if (Capsule::schema()->hasColumn('tblsahdevcli_incidents', 'source') && Capsule::schema()->hasTable('tblsahdevcli_incident_events')) {
                foreach (Capsule::table('tblsahdevcli_incidents')->where('source', 'server_check')->whereIn('status', ['Active', 'Investigating', 'Monitoring'])->get(['id', 'status']) as $inc) {
                    if (!Capsule::table('tblsahdevcli_incident_events')->where('incident_id', $inc->id)->where('kind', 'status')
                        ->where('body', 'Possible → Active. Confirmed by the server check.')->exists()) {
                        continue;
                    }
                    $now = date('Y-m-d H:i:s');
                    Capsule::table('tblsahdevcli_incidents')->where('id', $inc->id)->update(['status' => 'Possible', 'source' => 'tickets', 'updated_at' => $now]);
                    Capsule::table('tblsahdevcli_incident_events')->insert(['incident_id' => $inc->id, 'kind' => 'status', 'actor' => 'Sahdev',
                        'body' => "{$inc->status} → Possible. This incident came from ticket counting; a server check problem now opens its own incident.", 'created_at' => $now]);
                }
            }
        } catch (\Throwable $e) {
            // Benign failure: the incident stays as it is and staff can resolve it.
        }

        // 6.2.3: Possible incidents left by the older ticket-counting rule (moved to Possible by the 6.2.1 migration or
        // the 6.2.2 repair) are dismissed: today's rules decide again from new tickets and server checks. Once per row,
        // since a dismissed incident is Resolved; one staff confirmed is no longer Possible and stays.
        try {
            $possible = Capsule::schema()->hasTable('tblsahdevcli_incident_events')
                ? Capsule::table('tblsahdevcli_incidents')->where('status', 'Possible')->pluck('id')->all() : [];
            if ($possible) {
                $legacy = Capsule::table('tblsahdevcli_incident_events')->whereIn('incident_id', $possible)->where('kind', 'status')
                    ->where(function ($q) {
                        $q->where('body', 'like', '%→ Possible. Opened by ticket counting only%')
                            ->orWhere('body', 'like', '%→ Possible. This incident came from ticket counting%');
                    })->pluck('incident_id')->all();
                if ($legacy) {
                    $columns = ['status' => 'Resolved', 'resolved_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')];
                    foreach (['closed_by' => 'Sahdev (older rule)', 'auto_closed' => 0] as $col => $val) {
                        if (Capsule::schema()->hasColumn('tblsahdevcli_incidents', $col)) {
                            $columns[$col] = $val;
                        }
                    }
                    foreach (Capsule::table('tblsahdevcli_incidents')->whereIn('id', array_values(array_unique(array_map('intval', $legacy))))->where('status', 'Possible')->pluck('id')->all() as $id) {
                        Capsule::table('tblsahdevcli_incidents')->where('id', $id)->update($columns);
                        Capsule::table('tblsahdevcli_incident_events')->insert(['incident_id' => $id, 'kind' => 'status', 'actor' => 'Sahdev',
                            'body' => 'Possible → Resolved. Dismissed automatically: opened by the older ticket-counting rule (before 6.2.1).', 'created_at' => date('Y-m-d H:i:s')]);
                    }
                }
            }
        } catch (\Throwable $e) {
            // Benign failure: the incidents stay Possible and staff can dismiss them.
        }
        self::ensureIncidentTeamTables();
    }

    /**
     * 6.5.0: the people handling an incident, the tickets linked to it (with how sure and why) and the alerts each
     * admin gets. ticket_ids_json stays the list of linked tickets (IncidentTickets::sync), so older readers work.
     */
    public static function ensureIncidentTeamTables(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable('tblsahdevcli_incident_people')) {
                $schema->create('tblsahdevcli_incident_people', function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('incident_id')->unsigned();
                    $t->integer('admin_id')->unsigned();
                    $t->string('role', 16)->default('invited');
                    $t->integer('invited_by')->unsigned()->nullable();
                    $t->timestamp('joined_at')->nullable();
                    $t->timestamp('created_at')->nullable();
                    $t->unique(['incident_id', 'admin_id']);
                });
            }
            if (!$schema->hasTable('tblsahdevcli_incident_tickets')) {
                $schema->create('tblsahdevcli_incident_tickets', function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('incident_id')->unsigned();
                    $t->integer('ticket_id')->unsigned()->index();
                    $t->string('state', 12)->default('linked');
                    $t->string('confidence', 12)->default('staff');
                    $t->string('reason', 255)->nullable();
                    $t->string('by', 128)->nullable();
                    $t->timestamps();
                    $t->unique(['incident_id', 'ticket_id']);
                });
                // Tickets linked before 6.5 keep their place.
                if ($schema->hasTable('tblsahdevcli_incidents')) {
                    $now = date('Y-m-d H:i:s');
                    foreach (Capsule::table('tblsahdevcli_incidents')->get(['id', 'ticket_ids_json']) as $inc) {
                        $ids = json_decode((string) $inc->ticket_ids_json, true);
                        foreach (is_array($ids) ? array_unique(array_map('intval', $ids)) : [] as $tid) {
                            if ($tid > 0) {
                                Capsule::table('tblsahdevcli_incident_tickets')->insertOrIgnore(['incident_id' => $inc->id, 'ticket_id' => $tid, 'state' => 'linked',
                                    'confidence' => 'cluster', 'reason' => 'Linked before 6.5', 'by' => 'Sahdev', 'created_at' => $now, 'updated_at' => $now]);
                            }
                        }
                    }
                }
            }
            if (!$schema->hasTable('tblsahdevcli_staff_alerts')) {
                $schema->create('tblsahdevcli_staff_alerts', function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('admin_id')->unsigned()->index();
                    $t->integer('incident_id')->unsigned()->nullable();
                    $t->integer('server_id')->unsigned()->nullable();
                    $t->string('kind', 16);
                    $t->string('title', 255);
                    $t->text('body')->nullable();
                    $t->string('link', 255)->nullable();
                    $t->timestamp('created_at')->nullable();
                    $t->timestamp('seen_at')->nullable();
                    $t->timestamp('pushed_at')->nullable();
                    $t->index(['admin_id', 'seen_at']);
                });
            }
            if ($schema->hasTable('tblsahdevcli_server_checks') && !$schema->hasColumn('tblsahdevcli_server_checks', 'warned')) {
                $schema->table('tblsahdevcli_server_checks', function ($t) {
                    $t->boolean('warned')->default(0);
                });
            }
        } catch (\Throwable $e) {
            // Benign failure: incidents work without people, links and alerts until the next try.
        }
    }

    /**
     * Ensure mobile tokens table exists for mobile app staff authentication and QR pairing.
     */
    public static function ensureMobileTokensTable(): void
    {
        if (self::current()) {
            return;
        }
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_mobile_tokens')) {
                Capsule::schema()->create('tblsahdevcli_mobile_tokens', function ($table) {
                    $table->increments('id');
                    $table->integer('admin_id')->unsigned()->index();
                    $table->string('token', 128)->unique();
                    $table->string('qr_pairing_code', 64)->nullable()->index();
                    $table->timestamp('qr_expires_at')->nullable();
                    $table->string('device_name', 128)->nullable();
                    $table->string('device_id', 128)->nullable();
                    $table->string('last_ip', 64)->nullable();
                    $table->timestamp('last_active_at')->nullable();
                    $table->timestamp('expires_at')->nullable();
                    $table->boolean('is_revoked')->default(0)->index();
                    $table->timestamps();
                });
            }
            // 6.8.6: tokens are stored only as a SHA-256 hash; `token` keeps a random placeholder (it is unique and NOT NULL).
            if (!Capsule::schema()->hasColumn('tblsahdevcli_mobile_tokens', 'token_hash')) {
                Capsule::schema()->table('tblsahdevcli_mobile_tokens', function ($table) {
                    $table->char('token_hash', 64)->nullable()->unique();
                });
            }
        } catch (\Throwable $e) {
            // Benign failure
        }
    }

    /**
     * Ensure mobile FCM tokens table exists for Firebase Cloud Messaging push dispatch.
     */
    public static function ensureMobileFcmTokensTable(): void
    {
        if (self::current()) {
            return;
        }
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_mobile_fcm_tokens')) {
                Capsule::schema()->create('tblsahdevcli_mobile_fcm_tokens', function ($table) {
                    $table->increments('id');
                    $table->integer('admin_id')->unsigned()->index();
                    $table->string('fcm_token', 512)->unique();
                    $table->string('device_name', 128)->nullable();
                    $table->string('device_id', 128)->nullable();
                    $table->string('platform', 32)->default('android');
                    $table->string('app_version', 32)->nullable();
                    $table->timestamp('last_seen_at')->nullable()->index();
                    $table->boolean('is_active')->default(1)->index();
                    $table->timestamps();
                });
            }
            // 6.9.2: the phone's notification choices and channels (MobileNotifyPrefs).
            if (!Capsule::schema()->hasColumn('tblsahdevcli_mobile_fcm_tokens', 'prefs_json')) {
                Capsule::schema()->table('tblsahdevcli_mobile_fcm_tokens', function ($table) {
                    $table->text('prefs_json')->nullable();
                });
            }
        } catch (\Throwable $e) {
            // Benign failure
        }
    }

    /**
     * Ensure ToolsAPI result cache and concurrency deduplication table exists.
     */
    /** 6.9.81: the hosting accounts bound to MCP connectors (McpBinding): the name of each short-lived key and when it ends, never the key. */
    public static function ensureMcpBindingsTable(): void
    {
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_mcp_bindings')) {
                Capsule::schema()->create('tblsahdevcli_mcp_bindings', function ($table) {
                    $table->engine = 'InnoDB';
                    $table->increments('id');
                    $table->unsignedInteger('service_id');
                    $table->string('cp_user', 64)->default('');
                    $table->unsignedInteger('connection_id')->default(0);
                    $table->string('token_name', 64)->default('');
                    $table->string('rules_hash', 32)->default('');
                    $table->timestamp('expires_at')->nullable()->index();
                    $table->timestamps();
                    $table->unique(['service_id', 'cp_user']);
                });
            }
            // 6.9.88: one cPanel user of one service (a reseller's sub-accounts share its service id). 6.9.81 made
            // service_id unique alone: its rows (no user) are dropped, they only name keys that end within hours.
            if (!Capsule::schema()->hasColumn('tblsahdevcli_mcp_bindings', 'cp_user')) {
                Capsule::table('tblsahdevcli_mcp_bindings')->delete();
                Capsule::schema()->table('tblsahdevcli_mcp_bindings', function ($table) {
                    $table->dropUnique(['service_id']);
                });
                Capsule::schema()->table('tblsahdevcli_mcp_bindings', function ($table) {
                    $table->string('cp_user', 64)->default('');
                    $table->unique(['service_id', 'cp_user']);
                });
            }
        } catch (\Throwable $e) {
            // MCP tools then cannot bind an account; Copilot and the fix chat work without them
        }
    }

    public static function ensureToolCacheTable(): void
    {
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_tool_cache')) {
                Capsule::schema()->create('tblsahdevcli_tool_cache', function ($table) {
                    $table->increments('id');
                    $table->string('cache_key', 64)->unique();
                    $table->string('tool_name', 64)->index();
                    $table->string('target', 255)->nullable()->index();
                    $table->text('normalized_args_json')->nullable();
                    $table->mediumText('response_data')->nullable();
                    $table->text('normalized_summary')->nullable();
                    $table->string('status', 32)->default('success');
                    $table->integer('http_status')->default(200);
                    $table->boolean('is_locked')->default(0)->index();
                    $table->timestamp('locked_until')->nullable();
                    $table->timestamp('expires_at')->index();
                    $table->timestamps();
                });
            }
        } catch (\Throwable $e) {
            // Benign failure
        }
    }
}
