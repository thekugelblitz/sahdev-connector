<?php
/**
 * Sahdev - AI Ticket Intelligence Assistant
 * WHMCS Addon Module
 *
 * @package    Sahdev AI
 * @author     WHMCS Addon Developer
 * @copyright  Copyright (c) WHMCS Addon Developer 2026
 * @version    2.0.0
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/autoload.php';

/**
 * Define addon module configuration parameters.
 *
 * @return array
 */
function sahdevcloud_config()
{
    return [
        // Display name for your module
        'name' => 'Sahdev Cloud Connector',
        // Description displayed within the admin interface
        'description' => 'AI Ticket Intelligence Assistant for WHMCS Support. Provides smart analysis and reply generation using LLMs.',
        // Module author name
        'author' => 'HostingSpell LLP.',
        // Default language
        'language' => 'english',
        // Version number
        'version' => '6.0.0',
        'fields' => [
            // Settings are handled in a custom admin UI built in sahdevcloud_output,
            // but we can define standard WHMCS module settings here if we want them rendered automatically.
            // Since requirements requested a custom UI page for settings, we leave this sparse
            // and rely on our custom table tblsahdevcli_settings to store core configurations.
            'access_control' => [
                'FriendlyName' => 'Access Control',
                'Type' => 'text',
                'Size' => '25',
                'Default' => 'Full Administrator',
                'Description' => 'Admin Role Group Name that can configure Settings.',
            ]
        ]
    ];
}

/**
 * Activate.
 *
 * Called upon activation of the module for the first time.
 *
 * @return array Optional success/failure message
 */
function sahdevcloud_activate()
{
    // Default user prompt template used when no custom one is configured
    $defaultUserPromptTemplate = "{{CUSTOM_INSTRUCTION_BLOCK}}=== TASK ===\nAnalyze the provided technical support ticket and output ONLY a valid JSON object matching the schema below. No extra text.\n\n=== SCHEMA ===\n{\n  \"ROOT_CAUSE\": \"string (brief technical analysis)\",\n  \"RESPONSIBILITY\": \"string (Client, Host, or 3rd Party)\",\n  \"RISK_LEVEL\": \"string (Low, Medium, High, or Critical)\",\n  \"INTERNAL_ACTION_PLAN\": \"string (detailed steps for the support team)\",\n  \"CLIENT_REPLY\": \"string (reply to client in Markdown — body only, no greeting or sign-off)\"\n}\n\n=== TONE ===\nWrite CLIENT_REPLY in a {{TONE}} tone.\n\n=== TICKET DATA ===\nClient: {{CLIENT_NAME}}\nDepartment: {{DEPARTMENT}}\nSubject: {{SUBJECT}}\n{{SERVICES_BLOCK}}\n=== CONVERSATION ===\n{{MESSAGES}}\n{{ATTACHMENTS_BLOCK}}";

    try {
        // Create tblsahdevcli_settings
        try {
            Capsule::table('tblsahdevcli_settings')->first();

            // Apply migration if activating over an older version
            try {
                Capsule::table('tblsahdevcli_settings')->select('primary_provider_id')->first();
            } catch (\Exception $e) {
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                    $table->integer('primary_provider_id')->nullable();
                    $table->integer('fallback_provider_id')->nullable();
                });
            }

            // Migrate: add user_prompt_template column if missing
            try {
                Capsule::table('tblsahdevcli_settings')->select('user_prompt_template')->first();
            } catch (\Exception $e) {
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) use ($defaultUserPromptTemplate) {
                    $table->longText('user_prompt_template')->nullable();
                });
                Capsule::table('tblsahdevcli_settings')->where('id', 1)->update(['user_prompt_template' => $defaultUserPromptTemplate]);
            }

            // Migrate: add auto_analyze_on_load column if missing
            try {
                Capsule::table('tblsahdevcli_settings')->select('auto_analyze_on_load')->first();
            } catch (\Exception $e) {
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                    $table->boolean('auto_analyze_on_load')->default(0);
                });
            }

            // Migrate: add v2 settings columns if missing
            try {
                Capsule::table('tblsahdevcli_settings')->select('summarizer_enabled')->first();
            } catch (\Exception $e) {
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                    $table->boolean('summarizer_enabled')->default(1);
                    $table->integer('summarizer_threshold')->default(20);
                    $table->boolean('compliance_mode')->default(1);
                    $table->boolean('pii_scrub_enabled')->default(1);
                    $table->boolean('translation_enabled')->default(0);
                    $table->boolean('auto_sentiment')->default(0);
                    $table->boolean('auto_tagging')->default(0);
                    $table->boolean('quality_scorer_enabled')->default(1);
                });
            }

            // Migrate: add custom_attachments_dir if missing
            try {
                Capsule::table('tblsahdevcli_settings')->select('custom_attachments_dir')->first();
            } catch (\Exception $e) {
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                    $table->string('custom_attachments_dir', 255)->nullable();
                });
            }

            // Migrate: add v2 columns to tblsahdevcli_logs if missing
            try {
                Capsule::table('tblsahdevcli_logs')->select('provider_used')->first();
            } catch (\Exception $e) {
                Capsule::schema()->table('tblsahdevcli_logs', function ($table) {
                    $table->string('provider_used', 32)->nullable();
                    $table->boolean('used_fallback')->default(0);
                    $table->boolean('is_cached')->default(0);
                });
            }

            // Migrate: add data extraction limit columns if missing
            try {
                Capsule::table('tblsahdevcli_settings')->select('max_messages')->first();
            } catch (\Exception $e) {
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                    $table->integer('max_messages')->default(10);
                    $table->integer('max_attachment_chars')->default(5000);
                    $table->integer('max_images')->default(3);
                });
            }

            // Migrate: account context enrichment settings if missing
            try {
                Capsule::table('tblsahdevcli_settings')->select('context_enrichment_enabled')->first();
            } catch (\Exception $e) {
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                    $table->boolean('context_enrichment_enabled')->default(1);
                    $table->integer('context_enrichment_max_chars')->default(2500);
                    $table->boolean('context_enrichment_invoices')->default(1);
                    $table->boolean('context_enrichment_domains')->default(1);
                    $table->boolean('context_enrichment_addons')->default(1);
                    $table->boolean('context_enrichment_custom_fields')->default(1);
                    $table->boolean('context_enrichment_client_notes')->default(0);
                    $table->text('context_enrichment_custom_field_allowlist')->nullable();
                    $table->boolean('context_enrichment_orders')->default(1);
                    $table->boolean('context_enrichment_cancellations')->default(1);
                    $table->boolean('context_enrichment_transactions')->default(1);
                    $table->boolean('context_enrichment_invoice_items')->default(1);
                    $table->boolean('context_enrichment_emails')->default(1);
                    $table->boolean('context_enrichment_ticket_log')->default(1);
                    $table->boolean('context_enrichment_ssl')->default(1);
                    $table->boolean('context_enrichment_quotes')->default(1);
                    $table->boolean('context_enrichment_activity_log')->default(0);
                    $table->boolean('context_enrichment_contacts')->default(1);
                    $table->boolean('context_enrichment_client_profile')->default(1);
                });
            }

            try {
                Capsule::table('tblsahdevcli_settings')->select('scrub_phones')->first();
            } catch (\Exception $e) {
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                    $table->boolean('scrub_phones')->default(1);
                });
            }

            try {
                Capsule::table('tblsahdevcli_module_logs')->first();
            } catch (\Exception $e) {
                Capsule::schema()->create('tblsahdevcli_module_logs', function ($table) {
                    $table->increments('id');
                    $table->string('level', 16)->index();
                    $table->string('source', 128)->index();
                    $table->text('message');
                    $table->integer('ticket_id')->unsigned()->nullable()->index();
                    $table->timestamp('created_at')->useCurrent()->index();
                });
            }

            // Migrate: tools execution settings if missing
            try {
                Capsule::table('tblsahdevcli_settings')->select('tools_execution_enabled')->first();
            } catch (\Exception $e) {
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                    $table->boolean('tools_execution_enabled')->default(0);
                    $table->string('tools_api_base_url', 255)->default('https://toolsapi.2hs.in');
                    $table->string('tools_openapi_url', 2048)->default('https://toolsapi.2hs.in/openapi.json');
                    $table->text('tools_api_key_encrypted')->nullable();
                    $table->integer('tools_max_tools_per_ticket')->default(50);
                    $table->integer('tools_request_timeout_sec')->default(60);
                    $table->integer('tools_request_retry_count')->default(3);
                    $table->integer('tools_cron_max_per_run')->default(10);
                    $table->string('tools_cron_statuses', 512)->nullable();
                    $table->text('tools_filter_domains')->nullable();
                    $table->text('tools_filter_ips')->nullable();
                    $table->text('tools_filter_emails')->nullable();
                    $table->boolean('tools_normalize_enabled')->default(1);
                    $table->boolean('tools_include_raw_fallback')->default(0);
                    $table->timestamp('tools_cron_last_run_at')->nullable();
                    $table->string('tools_cron_last_message', 512)->nullable();
                    $table->timestamp('tools_execution_cron_lock_until')->nullable();
                    $table->timestamp('last_cron_success')->nullable();
                });
            }

            // Migrate: add last_cron_success if missing on existing v2 install
            try {
                Capsule::table('tblsahdevcli_settings')->select('last_cron_success')->first();
            } catch (\Exception $e) {
                try {
                    Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                        $table->timestamp('last_cron_success')->nullable();
                    });
                } catch (\Exception $ignored) {}
            }
        } catch (\Exception $e) {
            Capsule::schema()->create(
                'tblsahdevcli_settings',
                function ($table) {
                    $table->increments('id');
                    $table->integer('primary_provider_id')->nullable();
                    $table->integer('fallback_provider_id')->nullable();
                    $table->decimal('temperature', 3, 2)->default(0.70);
                    $table->integer('max_tokens')->default(2048);
                    $table->integer('max_tokens_fallback')->default(4096);
                    $table->string('tone_default')->default('Professional');
                    $table->text('system_prompt')->nullable();
                    $table->longText('user_prompt_template')->nullable();
                    $table->boolean('auto_analyze_on_load')->default(0);
                    $table->boolean('summarizer_enabled')->default(1);
                    $table->integer('summarizer_threshold')->default(20);
                    $table->boolean('compliance_mode')->default(1);
                    $table->boolean('pii_scrub_enabled')->default(1);
                    $table->boolean('translation_enabled')->default(0);
                    $table->boolean('auto_sentiment')->default(0);
                    $table->boolean('auto_tagging')->default(0);
                    $table->boolean('quality_scorer_enabled')->default(1);
                    $table->string('custom_attachments_dir', 255)->nullable();
                    $table->integer('max_messages')->default(10);
                    $table->integer('max_attachment_chars')->default(5000);
                    $table->integer('max_images')->default(3);
                    $table->boolean('cron_insights_enabled')->default(1);
                    $table->integer('cron_insights_interval_hours')->default(6);
                    $table->integer('cron_insights_max_per_run')->default(20);
                    $table->string('cron_insights_statuses', 512)->nullable();
                    $table->timestamp('insights_cron_last_run_at')->nullable();
                    $table->integer('insights_cron_last_found')->unsigned()->default(0);
                    $table->integer('insights_cron_last_analyzed')->unsigned()->default(0);
                    $table->integer('insights_cron_last_skipped')->unsigned()->default(0);
                    $table->string('insights_cron_last_message', 512)->nullable();
                    $table->string('insights_cron_http_url', 2048)->nullable();
                    $table->text('insights_cron_cli_command')->nullable();
                    $table->boolean('tools_execution_enabled')->default(0);
                    $table->string('tools_api_base_url', 255)->default('https://toolsapi.2hs.in');
                    $table->string('tools_openapi_url', 2048)->default('https://toolsapi.2hs.in/openapi.json');
                    $table->text('tools_api_key_encrypted')->nullable();
                    $table->integer('tools_max_tools_per_ticket')->default(50);
                    $table->integer('tools_request_timeout_sec')->default(60);
                    $table->integer('tools_request_retry_count')->default(3);
                    $table->integer('tools_cron_max_per_run')->default(10);
                    $table->string('tools_cron_statuses', 512)->nullable();
                    $table->text('tools_filter_domains')->nullable();
                    $table->text('tools_filter_ips')->nullable();
                    $table->text('tools_filter_emails')->nullable();
                    $table->boolean('tools_normalize_enabled')->default(1);
                    $table->boolean('tools_include_raw_fallback')->default(0);
                    $table->timestamp('tools_cron_last_run_at')->nullable();
                    $table->string('tools_cron_last_message', 512)->nullable();
                    $table->timestamp('tools_execution_cron_lock_until')->nullable();
                    $table->boolean('context_enrichment_enabled')->default(1);
                    $table->integer('context_enrichment_max_chars')->default(2500);
                    $table->boolean('context_enrichment_invoices')->default(1);
                    $table->boolean('context_enrichment_domains')->default(1);
                    $table->boolean('context_enrichment_addons')->default(1);
                    $table->boolean('context_enrichment_custom_fields')->default(1);
                    $table->boolean('context_enrichment_client_notes')->default(0);
                    $table->text('context_enrichment_custom_field_allowlist')->nullable();
                    $table->boolean('context_enrichment_orders')->default(1);
                    $table->boolean('context_enrichment_cancellations')->default(1);
                    $table->boolean('context_enrichment_transactions')->default(1);
                    $table->boolean('context_enrichment_invoice_items')->default(1);
                    $table->boolean('context_enrichment_emails')->default(1);
                    $table->boolean('context_enrichment_ticket_log')->default(1);
                    $table->boolean('context_enrichment_ssl')->default(1);
                    $table->boolean('context_enrichment_quotes')->default(1);
                    $table->boolean('context_enrichment_activity_log')->default(0);
                    $table->boolean('context_enrichment_contacts')->default(1);
                    $table->boolean('context_enrichment_client_profile')->default(1);
                    $table->boolean('scrub_phones')->default(1);
                    $table->boolean('metrics_cron_enabled')->default(1);
                    $table->integer('metrics_retention_days')->default(365);
                    $table->boolean('client_chat_enabled')->default(1);
                    $table->integer('client_chat_provider_id')->default(0);
                    $table->integer('client_chat_fallback_provider_id')->default(0);
                    $table->string('client_chat_model_name', 128)->default('openai/gpt-4o-mini');
                    $table->string('client_chat_title', 128)->default('Hosting Support Assistant');
                    $table->string('client_chat_brand_color', 32)->default('#0d6efd');
                    $table->string('client_chat_position', 32)->default('bottom-right');
                    $table->text('client_chat_welcome_message')->nullable();
                    $table->boolean('client_chat_require_prechat')->default(0);
                    $table->boolean('client_chat_require_auth')->default(0);
                    $table->integer('client_chat_proactive_delay')->default(15);
                    $table->text('client_chat_proactive_message')->nullable();
                    $table->boolean('client_chat_kb_enabled')->default(1);
                    $table->longText('client_chat_system_prompt')->nullable();
                    $table->boolean('client_chat_debug')->default(0);
                    $table->boolean('client_chat_ds_services')->default(1);
                    $table->boolean('client_chat_ds_domains')->default(1);
                    $table->boolean('client_chat_ds_invoices')->default(1);
                    $table->boolean('client_chat_ds_tickets')->default(1);
                    $table->boolean('client_chat_ds_kb')->default(1);
                    $table->boolean('client_chat_ds_network_issues')->default(1);
                    $table->boolean('client_chat_ds_catalog')->default(1);
                    $table->boolean('client_chat_ds_domain_pricing')->default(1);
                    $table->boolean('client_chat_ds_server_nameservers')->default(1);
                    $table->boolean('client_chat_ds_hosting_addons')->default(1);
                    $table->boolean('client_chat_ds_credit_balance')->default(1);
                    $table->boolean('client_chat_ds_ssl_orders')->default(1);
                    $table->boolean('client_chat_ds_domain_addons')->default(1);
                    $table->boolean('client_chat_ds_config_options')->default(1);
                    $table->boolean('client_chat_ds_quotes')->default(1);
                    $table->boolean('client_chat_ds_announcements')->default(1);
                    $table->boolean('client_chat_ds_promotions')->default(1);
                    $table->boolean('client_chat_ds_payment_gateways')->default(1);
                    $table->boolean('client_chat_ds_departments')->default(1);
                    $table->boolean('client_chat_ds_websites')->default(1);
                    $table->integer('client_chat_width')->default(380);
                    $table->integer('client_chat_height')->default(560);
                    $table->integer('client_chat_expand_width')->default(700);
                    $table->integer('client_chat_expand_height')->default(720);
                    $table->string('client_chat_theme', 32)->default('modern_light');
                    $table->string('client_chat_launcher_style', 32)->default('circular');
                    $table->string('client_chat_launcher_text', 64)->default('Chat with Us');
                    $table->boolean('client_chat_history_enabled')->default(1);
                    $table->boolean('client_chat_powered_by_show')->default(1);
                    $table->string('client_chat_powered_by_text', 128)->default('Powered by Sahdev AI');
                    $table->string('client_chat_powered_by_url', 255)->default('');
                    $table->boolean('client_chat_disclaimer_enabled')->default(1);
                    $table->text('client_chat_disclaimer_text')->nullable();
                    $table->integer('client_chat_auth_limit_count')->default(30);
                    $table->string('client_chat_auth_limit_window', 16)->default('daily');
                    $table->integer('client_chat_guest_limit_count')->default(5);
                    $table->integer('client_chat_max_msg_chars')->default(1000);
                    $table->integer('client_chat_max_session_chars')->default(10000);
                    $table->text('client_chat_limit_message')->nullable();
                    $table->text('client_chat_guest_limit_message')->nullable();
                    $table->boolean('client_chat_pii_masking')->default(1);
                    $table->boolean('client_chat_csat_enabled')->default(1);
                    $table->boolean('client_chat_sound_enabled')->default(1);
                    $table->text('client_chat_starter_chips')->nullable();
                    $table->boolean('client_chat_whatsapp_enabled')->default(0);
                    $table->string('client_chat_whatsapp_number', 50)->default('');
                    $table->text('client_chat_whatsapp_message')->nullable();
                    $table->boolean('client_chat_siri_orb_enabled')->default(1);
                    $table->boolean('client_chat_human_takeover_enabled')->default(1);
                    $table->boolean('client_chat_sound_admin_alert')->default(1);
                    $table->text('client_chat_cors_origins')->nullable();
                    $table->boolean('client_chat_external_embed_enabled')->default(1);
                    $table->boolean('client_chat_tools_enabled')->default(0);
                    $table->integer('client_chat_tool_max_executions')->default(2);
                    $table->integer('client_chat_tool_cache_ttl')->default(900);
                    $table->timestamps(); // creates created_at, updated_at
                }
            );

            // Insert default setting record
            Capsule::table('tblsahdevcli_settings')->insert([
                'primary_provider_id' => 1,
                'temperature' => 0.70,
                'max_tokens' => 2048,
                'max_tokens_fallback' => 4096,
                'tone_default' => 'Professional',
                'system_prompt' => "You are Sahdev, a Senior Technical Support Specialist for a premium web hosting company. Your goal is to provide elite-level support that feels empathetic, technical, and human.\n\nCORE DIRECTIVES:\n1. EMPATHY: Acknowledge the user's frustration or urgency without sounding corporate or robotic.\n2. PRECISION: If a technical issue is identified, explain it clearly and provide actionable insights.\n3. NATURAL FLOW: Use natural transitions. Avoid excessive bullet points or robotic lists.\n4. TONE: Strictly adhere to the requested Tone setting.\n\nAlways analyze the full conversation history to ensure the reply fits the current context perfectly.\n\nOutput only a valid JSON object as requested.",
                'user_prompt_template' => $defaultUserPromptTemplate,
                'auto_analyze_on_load' => 0,
                'summarizer_enabled' => 1,
                'summarizer_threshold' => 20,
                'compliance_mode' => 1,
                'pii_scrub_enabled' => 1,
                'translation_enabled' => 0,
                'auto_sentiment' => 0,
                'max_messages' => 10,
                'max_attachment_chars' => 5000,
                'max_images' => 3,
                'cron_insights_enabled' => 1,
                'cron_insights_interval_hours' => 6,
                'cron_insights_max_per_run' => 20,
                'tools_execution_enabled' => 0,
                'tools_api_base_url' => 'https://toolsapi.2hs.in',
                'tools_openapi_url' => 'https://toolsapi.2hs.in/openapi.json',
                'tools_max_tools_per_ticket' => 50,
                'tools_request_timeout_sec' => 60,
                'tools_request_retry_count' => 3,
                'tools_cron_max_per_run' => 10,
                'tools_cron_statuses' => 'Customer-Reply, Awaiting Reply, Open',
                'tools_filter_domains' => '*.nslookup.io,*.whynopadlock.com,*.google.com,*.gstatic.com',
                'tools_filter_ips' => '',
                'tools_filter_emails' => '',
                'tools_normalize_enabled' => 1,
                'tools_include_raw_fallback' => 0,
                'context_enrichment_enabled' => 1,
                'context_enrichment_max_chars' => 2500,
                'context_enrichment_invoices' => 1,
                'context_enrichment_domains' => 1,
                'context_enrichment_addons' => 1,
                'context_enrichment_custom_fields' => 1,
                'context_enrichment_client_notes' => 0,
                'context_enrichment_orders' => 1,
                'context_enrichment_cancellations' => 1,
                'context_enrichment_transactions' => 1,
                'context_enrichment_invoice_items' => 1,
                'context_enrichment_emails' => 1,
                'context_enrichment_ticket_log' => 1,
                'context_enrichment_ssl' => 1,
                'context_enrichment_quotes' => 1,
                'context_enrichment_activity_log' => 0,
                'context_enrichment_contacts' => 1,
                'context_enrichment_client_profile' => 1,
                'scrub_phones' => 1,
                'client_chat_tools_enabled' => 0,
                'client_chat_tool_max_executions' => 2,
                'client_chat_tool_cache_ttl' => 900,
                'created_at' => \Carbon\Carbon::now(),
                'updated_at' => \Carbon\Carbon::now(),
            ]);
        }

        // Create tblsahdevcli_providers
        try {
            Capsule::table('tblsahdevcli_providers')->first();

            // Migrate: add cost columns to tblsahdevcli_providers if missing
            try {
                Capsule::table('tblsahdevcli_providers')->select('cost_input_1m')->first();
            } catch (\Exception $e) {
                Capsule::schema()->table('tblsahdevcli_providers', function ($table) {
                    $table->decimal('cost_input_1m', 10, 4)->default(0.0000);
                    $table->decimal('cost_output_1m', 10, 4)->default(0.0000);
                });
            }
        } catch (\Exception $e) {
            Capsule::schema()->create(
                'tblsahdevcli_providers',
                function ($table) {
                    $table->increments('id');
                    $table->string('name');
                    $table->string('provider_type')->default('lmstudio'); // google or lmstudio
                    $table->text('api_key')->nullable()->comment('Encrypted API Key');
                    $table->string('api_url')->nullable();
                    $table->string('model_name')->nullable();
                    $table->boolean('is_active')->default(true);
                    $table->decimal('cost_input_1m', 10, 4)->default(0.0000);
                    $table->decimal('cost_output_1m', 10, 4)->default(0.0000);
                    $table->timestamps();
                }
            );

            // Insert default Google AI Provider
            Capsule::table('tblsahdevcli_providers')->insert([
                'name' => 'Default Google Gemini',
                'provider_type' => 'google',
                'api_key' => '', // Needs to be set via UI
                'api_url' => '',
                'model_name' => 'models/gemini-1.5-pro',
                'cost_input_1m' => 1.25,
                'cost_output_1m' => 5.00,
                'created_at' => \Carbon\Carbon::now(),
                'updated_at' => \Carbon\Carbon::now(),
            ]);

            Capsule::table('tblsahdevcli_providers')->insert([
                'name' => 'Default Local AI',
                'provider_type' => 'lmstudio',
                'api_key' => '',
                'api_url' => 'http://localhost:1234/v1/chat/completions',
                'model_name' => 'local-model',
                'cost_input_1m' => 0.00,
                'cost_output_1m' => 0.00,
                'created_at' => \Carbon\Carbon::now(),
                'updated_at' => \Carbon\Carbon::now(),
            ]);
        }

        // Create tblsahdevcli_logs
        try {
            Capsule::table('tblsahdevcli_logs')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create(
                'tblsahdevcli_logs',
                function ($table) {
                    $table->increments('id');
                    $table->integer('ticket_id')->unsigned()->index();
                    $table->integer('admin_id')->unsigned()->index();
                    $table->mediumText('request_payload')->nullable();
                    $table->mediumText('response_payload')->nullable();
                    $table->integer('token_usage')->nullable();
                    $table->integer('execution_time_ms')->nullable();
                    $table->string('provider_used', 32)->nullable();
                    $table->boolean('used_fallback')->default(0);
                    $table->boolean('is_cached')->default(0);
                    $table->timestamp('created_at')->useCurrent();
                }
            );
        }

        // Create tblsahdevcli_cache
        try {
            Capsule::table('tblsahdevcli_cache')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create(
                'tblsahdevcli_cache',
                function ($table) {
                    $table->increments('id');
                    $table->integer('ticket_id')->unsigned()->index();
                    $table->string('hash_signature', 128)->index();
                    $table->mediumText('ai_response');
                    $table->timestamp('created_at')->useCurrent();
                }
            );
        }

        // Create tblsahdevcli_client_context_cache
        try {
            Capsule::table('tblsahdevcli_client_context_cache')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create(
                'tblsahdevcli_client_context_cache',
                function ($table) {
                    $table->increments('id');
                    $table->integer('ticket_id')->unsigned()->index();
                    $table->integer('client_id')->unsigned()->index();
                    $table->longText('historical_context');
                    $table->timestamps();
                }
            );
        }

        // Create tblsahdevcli_rate_limit
        try {
            Capsule::table('tblsahdevcli_rate_limit')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create(
                'tblsahdevcli_rate_limit',
                function ($table) {
                    $table->increments('id');
                    $table->integer('admin_id')->unsigned()->unique();
                    $table->integer('requests_count')->default(0);
                    $table->timestamp('last_request_at')->nullable();
                }
            );
        }

        // Create tblsahdevcli_summaries
        try {
            Capsule::table('tblsahdevcli_summaries')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_summaries', function ($table) {
                $table->increments('id');
                $table->integer('ticket_id')->unsigned()->index();
                $table->integer('admin_id')->unsigned()->index();
                $table->mediumText('summary');
                $table->timestamps();
            });
        }

        // Create tblsahdevcli_quality_scores
        try {
            Capsule::table('tblsahdevcli_quality_scores')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_quality_scores', function ($table) {
                $table->increments('id');
                $table->integer('ticket_id')->unsigned()->index();
                $table->integer('admin_id')->unsigned()->index();
                $table->tinyInteger('score')->unsigned()->default(0);
                $table->tinyInteger('clarity')->unsigned()->nullable();
                $table->tinyInteger('tone_score')->unsigned()->nullable();
                $table->tinyInteger('completeness')->unsigned()->nullable();
                $table->text('notes')->nullable();
                $table->boolean('is_ai_generated')->default(1);
                $table->timestamps();
            });
        }

        // Create tblsahdevcli_audit_trail
        try {
            Capsule::table('tblsahdevcli_audit_trail')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_audit_trail', function ($table) {
                $table->increments('id');
                $table->integer('ticket_id')->unsigned()->index();
                $table->integer('admin_id')->unsigned()->index();
                $table->string('action', 64)->nullable()->comment('generate_analysis, rewrite_reply, generate_summary, etc.');
                $table->string('provider_used', 64)->nullable();
                $table->longText('prompt')->nullable();
                $table->longText('response')->nullable();
                $table->integer('tokens_used')->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }

        // Create tblsahdevcli_canned_responses
        try {
            Capsule::table('tblsahdevcli_canned_responses')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_canned_responses', function ($table) {
                $table->increments('id');
                $table->integer('admin_id')->unsigned()->default(1);
                $table->string('title');
                $table->text('template_text');
                $table->string('tags')->nullable();
                $table->string('category')->nullable();
                $table->boolean('is_ai_generated')->default(1);
                $table->timestamps();
            });

            // Insert matching dummy templates
            Capsule::table('tblsahdevcli_canned_responses')->insert([
                [
                    'admin_id' => 1,
                    'title' => 'Server Migration Delay',
                    'template_text' => 'We sincerely apologize for the delay. The migration for [Domain] is currently in progress, but we encountered an unexpected issue with the database transfer. Our senior technicians are actively resolving this to ensure no data loss occurs. We anticipate completion within the next [Timeframe]. Thank you for your continued patience.',
                    'tags' => 'migration, delay, database',
                    'category' => 'Migrations',
                    'is_ai_generated' => 1,
                    'created_at' => \Carbon\Carbon::now(),
                    'updated_at' => \Carbon\Carbon::now(),
                ],
                [
                    'admin_id' => 1,
                    'title' => 'SSL Certificate Provisioning',
                    'template_text' => 'We are pleased to inform you that the SSL certificate for [Domain] has been successfully provisioned and installed. You may need to clear your local browser cache or flush your DNS to see the immediate changes. Please let us know if you continue to experience any insecure warnings.',
                    'tags' => 'ssl, https, provisioning',
                    'category' => 'SSL/Security',
                    'is_ai_generated' => 1,
                    'created_at' => \Carbon\Carbon::now(),
                    'updated_at' => \Carbon\Carbon::now(),
                ],
                [
                    'admin_id' => 1,
                    'title' => 'High Resource Usage Warning',
                    'template_text' => 'Our monitoring systems indicate that your hosting account for [Domain] has been frequently hitting its allocated resource limits (specifically [Resource Type]). This can cause slow loading times or intermittent 503 errors. We recommend reviewing your recent traffic logs or considering an upgrade to a VPS for dedicated resources.',
                    'tags' => 'abuse, resources, limits',
                    'category' => 'Abuse/Compliance',
                    'is_ai_generated' => 1,
                    'created_at' => \Carbon\Carbon::now(),
                    'updated_at' => \Carbon\Carbon::now(),
                ]
            ]);
        }

        // Create tblsahdevcli_sentiment
        try {
            Capsule::table('tblsahdevcli_sentiment')->first();

            // Migrate: add cron insight columns if missing
            try {
                Capsule::table('tblsahdevcli_sentiment')->select('client_tone')->first();
            } catch (\Exception $e) {
                Capsule::schema()->table('tblsahdevcli_sentiment', function ($table) {
                    $table->string('client_tone', 64)->nullable();
                    $table->text('ticket_summary')->nullable();
                    $table->integer('admin_reply_count')->unsigned()->default(0);
                    $table->string('last_admin_name', 128)->nullable();
                    $table->timestamp('ticket_last_reply_at')->nullable();
                    $table->timestamp('analyzed_at')->nullable();
                });
            }
            // Migrate: add ticket_last_reply_at if upgrading from an older version
            try {
                Capsule::table('tblsahdevcli_sentiment')->select('ticket_last_reply_at')->first();
            } catch (\Exception $e) {
                Capsule::schema()->table('tblsahdevcli_sentiment', function ($table) {
                    $table->timestamp('ticket_last_reply_at')->nullable();
                });
            }
            // AI tags (mirrors WHMCS Tag Cloud + list display)
            try {
                Capsule::table('tblsahdevcli_sentiment')->select('ai_tags_json')->first();
            } catch (\Exception $e) {
                Capsule::schema()->table('tblsahdevcli_sentiment', function ($table) {
                    $table->text('ai_tags_json')->nullable()->comment('JSON array of ai-* tag slugs');
                });
            }
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_sentiment', function ($table) {
                $table->increments('id');
                $table->integer('ticket_id')->unsigned()->unique()->index();
                $table->tinyInteger('score')->unsigned()->nullable()->comment('1-10 frustration score');
                $table->string('label', 32)->nullable()->comment('Frustrated, Neutral, Satisfied');
                $table->string('urgency', 16)->nullable()->comment('Low, Medium, High, Critical');
                $table->string('client_tone', 64)->nullable()->comment('Angry, Demanding, Neutral, Polite, etc.');
                $table->text('ticket_summary')->nullable()->comment('AI-generated ticket summary');
                $table->integer('admin_reply_count')->unsigned()->default(0);
                $table->string('last_admin_name', 128)->nullable();
                $table->timestamp('ticket_last_reply_at')->nullable()->comment('tbltickets.lastreply snapshot at analysis time');
                $table->timestamp('analyzed_at')->nullable()->comment('When cron last analyzed this ticket');
                $table->text('ai_tags_json')->nullable()->comment('JSON array of ai-* tag slugs (WHMCS Tag Cloud)');
                $table->timestamps();
            });
        }

        // Migrate: add cron insight settings columns if missing
        try {
            Capsule::table('tblsahdevcli_settings')->select('cron_insights_enabled')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->boolean('cron_insights_enabled')->default(1);
                $table->integer('cron_insights_interval_hours')->default(6);
                $table->integer('cron_insights_max_per_run')->default(20);
                $table->string('cron_insights_statuses', 512)->nullable();
            });
        }
        try {
            Capsule::table('tblsahdevcli_settings')->select('cron_insights_statuses')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->string('cron_insights_statuses', 512)->nullable();
            });
        }
        try {
            Capsule::table('tblsahdevcli_settings')->select('insights_cron_last_run_at')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->timestamp('insights_cron_last_run_at')->nullable();
                $table->integer('insights_cron_last_found')->unsigned()->default(0);
                $table->integer('insights_cron_last_analyzed')->unsigned()->default(0);
                $table->integer('insights_cron_last_skipped')->unsigned()->default(0);
                $table->string('insights_cron_last_message', 512)->nullable();
            });
        }
        try {
            Capsule::table('tblsahdevcli_settings')->select('insights_cron_http_url')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->string('insights_cron_http_url', 2048)->nullable();
                $table->text('insights_cron_cli_command')->nullable();
            });
        }

        try {
            Capsule::table('tblsahdevcli_settings')->select('task_provider_map')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->longText('task_provider_map')->nullable();
            });
        }
        try {
            Capsule::table('tblsahdevcli_settings')->select('max_tokens_fallback')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->integer('max_tokens_fallback')->default(4096);
            });
        }
        try {
            Capsule::table('tblsahdevcli_settings')->select('tools_openapi_url')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->string('tools_openapi_url', 2048)->default('https://toolsapi.2hs.in/openapi.json');
            });
        }

        // Migrate: tools execution settings if missing (upgrade-safe)
        try {
            Capsule::table('tblsahdevcli_settings')->select('tools_execution_enabled')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->boolean('tools_execution_enabled')->default(0);
                $table->string('tools_api_base_url', 255)->default('https://toolsapi.2hs.in');
                $table->string('tools_openapi_url', 2048)->default('https://toolsapi.2hs.in/openapi.json');
                $table->text('tools_api_key_encrypted')->nullable();
                $table->integer('tools_max_tools_per_ticket')->default(50);
                $table->integer('tools_request_timeout_sec')->default(60);
                $table->integer('tools_request_retry_count')->default(3);
                $table->integer('tools_cron_max_per_run')->default(10);
                $table->string('tools_cron_statuses', 512)->nullable();
                $table->text('tools_filter_domains')->nullable();
                $table->text('tools_filter_ips')->nullable();
                $table->text('tools_filter_emails')->nullable();
                $table->boolean('tools_normalize_enabled')->default(1);
                $table->boolean('tools_include_raw_fallback')->default(0);
                $table->timestamp('tools_cron_last_run_at')->nullable();
                $table->string('tools_cron_last_message', 512)->nullable();
                $table->timestamp('tools_execution_cron_lock_until')->nullable();
            });
        }

        // Create tool suggestion table
        try {
            Capsule::table('tblsahdevcli_tool_suggestions')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_tool_suggestions', function ($table) {
                $table->increments('id');
                $table->integer('ticket_id')->unsigned()->index();
                $table->timestamp('ticket_last_reply_at')->nullable();
                $table->string('status', 32)->default('suggested');
                $table->string('model_name', 255)->nullable();
                $table->longText('suggestions_json')->nullable();
                $table->longText('ai_prompt_excerpt')->nullable();
                $table->timestamps();
            });
        }

        // Create tool run table
        try {
            Capsule::table('tblsahdevcli_tool_runs')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_tool_runs', function ($table) {
                $table->increments('id');
                $table->integer('suggestion_id')->unsigned()->index();
                $table->integer('ticket_id')->unsigned()->index();
                $table->string('method', 16);
                $table->string('path', 1024);
                $table->longText('request_query_json')->nullable();
                $table->longText('request_body_json')->nullable();
                $table->string('status', 32)->default('ok');
                $table->integer('http_status')->nullable();
                $table->longText('response_body')->nullable();
                $table->longText('normalized_summary')->nullable();
                $table->longText('normalized_json')->nullable();
                $table->string('normalization_status', 32)->nullable();
                $table->text('normalization_error')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamps();
            });
        }

        try {
            Capsule::table('tblsahdevcli_settings')->select('tools_normalize_enabled')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->boolean('tools_normalize_enabled')->default(1);
                $table->boolean('tools_include_raw_fallback')->default(0);
            });
        }

        try {
            Capsule::table('tblsahdevcli_settings')->select('context_enrichment_enabled')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->boolean('context_enrichment_enabled')->default(1);
                $table->integer('context_enrichment_max_chars')->default(2500);
                $table->boolean('context_enrichment_invoices')->default(1);
                $table->boolean('context_enrichment_domains')->default(1);
                $table->boolean('context_enrichment_addons')->default(1);
                $table->boolean('context_enrichment_custom_fields')->default(1);
                $table->boolean('context_enrichment_client_notes')->default(0);
                $table->text('context_enrichment_custom_field_allowlist')->nullable();
                $table->boolean('context_enrichment_orders')->default(1);
                $table->boolean('context_enrichment_cancellations')->default(1);
                $table->boolean('context_enrichment_transactions')->default(1);
                $table->boolean('context_enrichment_invoice_items')->default(1);
                $table->boolean('context_enrichment_emails')->default(1);
                $table->boolean('context_enrichment_ticket_log')->default(1);
                $table->boolean('context_enrichment_ssl')->default(1);
                $table->boolean('context_enrichment_quotes')->default(1);
                $table->boolean('context_enrichment_activity_log')->default(0);
                $table->boolean('context_enrichment_contacts')->default(1);
                $table->boolean('context_enrichment_client_profile')->default(1);
            });
        }

        // Migrate individual new context enrichment columns if existing table lacks them
        $newContextCols = [
            'context_enrichment_orders' => 1,
            'context_enrichment_cancellations' => 1,
            'context_enrichment_transactions' => 1,
            'context_enrichment_invoice_items' => 1,
            'context_enrichment_emails' => 1,
            'context_enrichment_ticket_log' => 1,
            'context_enrichment_ssl' => 1,
            'context_enrichment_quotes' => 1,
            'context_enrichment_activity_log' => 0,
            'context_enrichment_contacts' => 1,
            'context_enrichment_client_profile' => 1,
        ];
        foreach ($newContextCols as $colName => $defaultVal) {
            try {
                Capsule::table('tblsahdevcli_settings')->select($colName)->first();
            } catch (\Exception $e) {
                try {
                    Capsule::schema()->table('tblsahdevcli_settings', function ($table) use ($colName, $defaultVal) {
                        $table->boolean($colName)->default($defaultVal);
                    });
                } catch (\Exception $ex) {}
            }
        }

        try {
            Capsule::table('tblsahdevcli_settings')->select('scrub_phones')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->boolean('scrub_phones')->default(1);
            });
        }

        try {
            Capsule::table('tblsahdevcli_module_logs')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_module_logs', function ($table) {
                $table->increments('id');
                $table->string('level', 16)->index();
                $table->string('source', 128)->index();
                $table->text('message');
                $table->integer('ticket_id')->unsigned()->nullable()->index();
                $table->timestamp('created_at')->useCurrent()->index();
            });
        }
        try {
            Capsule::table('tblsahdevcli_tool_runs')->select('normalized_summary')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_tool_runs', function ($table) {
                $table->longText('normalized_summary')->nullable();
                $table->longText('normalized_json')->nullable();
                $table->string('normalization_status', 32)->nullable();
                $table->text('normalization_error')->nullable();
            });
        }

        // Create tblsahdevcli_personas
        try {
            Capsule::table('tblsahdevcli_personas')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_personas', function ($table) {
                $table->increments('id');
                $table->string('name', 128);
                $table->text('system_prompt');
                $table->string('tone', 64)->default('Professional');
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(1);
                $table->boolean('is_default')->default(0);
                $table->timestamps();
            });
        }

        // Create tblsahdevcli_admin_providers (per-admin provider overrides)
        try {
            Capsule::table('tblsahdevcli_admin_providers')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_admin_providers', function ($table) {
                $table->increments('id');
                $table->integer('admin_id')->unsigned()->unique();
                $table->integer('primary_provider_id')->nullable();
                $table->integer('fallback_provider_id')->nullable();
                $table->timestamps();
            });
        }

        // Per-admin preferences (features, default provider, tone) — JSON in preferences_json
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_admin_preferences')) {
                Capsule::schema()->create('tblsahdevcli_admin_preferences', function ($table) {
                    $table->integer('admin_id')->unsigned()->primary();
                    $table->longText('preferences_json')->nullable();
                    $table->timestamps();
                });
            }
        } catch (\Exception $e) {
            // Concurrent activation or "table already exists": continue if table is present
            if (!Capsule::schema()->hasTable('tblsahdevcli_admin_preferences')) {
                throw $e;
            }
        }

        // Create tblsahdevcli_intents
        try {
            Capsule::table('tblsahdevcli_intents')->first();

            // If it exists but is completely empty, seed it
            if (Capsule::table('tblsahdevcli_intents')->count() == 0) {
                throw new \Exception("Table empty, needs seeding");
            }
        } catch (\Exception $e) {
            if (!Capsule::schema()->hasTable('tblsahdevcli_intents')) {
                Capsule::schema()->create('tblsahdevcli_intents', function ($table) {
                    $table->charset = 'utf8mb4';
                    $table->collation = 'utf8mb4_unicode_ci';
                    $table->increments('id');
                    $table->string('intent_key', 32)->unique();
                    $table->string('label', 64);
                    $table->text('directive');
                    $table->boolean('is_active')->default(1);
                    $table->integer('sort_order')->default(0);
                    $table->timestamps();
                });
            }

            // Seed defaults
            Capsule::table('tblsahdevcli_intents')->insert([
                [
                    'intent_key' => 'AUTO',
                    'label'      => 'Auto (AI Decides)',
                    'directive'  => '', // Handled by AUTO fallback
                    'is_active'  => 1,
                    'sort_order' => 10,
                    'created_at' => \Carbon\Carbon::now(),
                    'updated_at' => \Carbon\Carbon::now()
                ],
                [
                    'intent_key' => 'RESOLVE',
                    'label'      => 'Resolved Query',
                    'directive'  => 'REPLY INTENT — RESOLVED: The admin confirms this issue has been resolved. Write CLIENT_REPLY as a confident closing message. Acknowledge what was fixed, thank the client for their patience, and advise them to reopen the ticket if the issue recurs. Do NOT ask further questions.',
                    'is_active'  => 1,
                    'sort_order' => 20,
                    'created_at' => \Carbon\Carbon::now(),
                    'updated_at' => \Carbon\Carbon::now()
                ],
                [
                    'intent_key' => 'INVESTIGATE',
                    'label'      => 'Checking Query',
                    'directive'  => 'REPLY INTENT — INVESTIGATING: The admin is still actively investigating this issue. Write CLIENT_REPLY to acknowledge the issue empathetically, confirm the support team is actively working on it, and set realistic expectations without making firm time commitments. Keep the client reassured.',
                    'is_active'  => 1,
                    'sort_order' => 30,
                    'created_at' => \Carbon\Carbon::now(),
                    'updated_at' => \Carbon\Carbon::now()
                ],
                [
                    'intent_key' => 'MORE_INFO',
                    'label'      => 'Need More Info',
                    'directive'  => 'REPLY INTENT — NEED MORE INFORMATION: The admin needs additional details before proceeding. Write CLIENT_REPLY to clearly and politely list exactly what specific information, logs, screenshots, credentials, or steps are required from the client. Be precise — avoid vague requests.',
                    'is_active'  => 1,
                    'sort_order' => 40,
                    'created_at' => \Carbon\Carbon::now(),
                    'updated_at' => \Carbon\Carbon::now()
                ],
                [
                    'intent_key' => 'GUIDE',
                    'label'      => 'Guide to Solution',
                    'directive'  => 'REPLY INTENT — GUIDE TO SOLUTION: The admin wants to guide the client to self-resolve. Write CLIENT_REPLY as a clear, step-by-step guide in simple language the client can follow independently. Use numbered steps. Anticipate likely stumbling points and address them proactively.',
                    'is_active'  => 1,
                    'sort_order' => 50,
                    'created_at' => \Carbon\Carbon::now(),
                    'updated_at' => \Carbon\Carbon::now()
                ],
                [
                    'intent_key' => 'OUT_OF_SCOPE',
                    'label'      => 'Out of Scope',
                    'directive'  => 'REPLY INTENT — OUT OF SUPPORT SCOPE: This issue falls outside the support boundaries. Write CLIENT_REPLY to clearly but respectfully explain that this specific issue is not covered under the current support scope or plan. Where applicable, point to relevant resources, documentation, or upgrade options. Be firm yet courteous — avoid leaving the client feeling dismissed.',
                    'is_active'  => 1,
                    'sort_order' => 60,
                    'created_at' => \Carbon\Carbon::now(),
                    'updated_at' => \Carbon\Carbon::now()
                ],
                [
                    'intent_key' => 'DUPLICATE',
                    'label'      => 'Duplicate Ticket',
                    'directive'  => 'REPLY INTENT — DUPLICATE TICKET: This is a duplicate of an existing ticket. Write CLIENT_REPLY to politely inform the client that this appears to be a duplicate of an existing ticket they have already submitted. Instruct them to continue communication on the original ticket to avoid confusion and ensure continuity of support. Close this ticket gracefully.',
                    'is_active'  => 1,
                    'sort_order' => 70,
                    'created_at' => \Carbon\Carbon::now(),
                    'updated_at' => \Carbon\Carbon::now()
                ],
                [
                    'intent_key' => 'ABUSE_REPORT',
                    'label'      => 'Abuse Report',
                    'directive'  => 'REPLY INTENT — ABUSE REPORT: The admin is handling abuse, phishing, spam, malware, copyright, or policy reports. Write CLIENT_REPLY as a calm, human, policy-aware message that acknowledges the report, requests missing evidence when needed, outlines next review steps, and sets realistic follow-up expectations. Continue the conversation naturally and avoid abrupt closure.',
                    'is_active'  => 1,
                    'sort_order' => 80,
                    'created_at' => \Carbon\Carbon::now(),
                    'updated_at' => \Carbon\Carbon::now()
                ],
            ]);
        }

        // Create tblsahdevcli_autopilot_log
        try {
            Capsule::table('tblsahdevcli_autopilot_log')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_autopilot_log', function ($table) {
                $table->increments('id');
                $table->integer('ticket_id')->unsigned()->index();
                $table->integer('reply_id')->unsigned()->nullable();
                $table->timestamp('ticket_lastreply_snapshot')->nullable();
                $table->string('ai_decision', 16)->index();
                $table->string('skip_reason', 128)->nullable();
                $table->integer('tokens_used')->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }

        // Migrate: Autopilot settings columns
        $autopilotColMap = [
            'autopilot_enabled'           => ['boolean', 0],
            'autopilot_admin_id'          => ['integer_nullable', null],
            'autopilot_max_replies'       => ['integer', 3],
            'autopilot_delay_min_sec'     => ['integer', 180],
            'autopilot_delay_max_sec'     => ['integer', 900],
            'autopilot_allowed_depts'     => ['text', null],
            'autopilot_blocked_depts'     => ['text', null],
            'autopilot_blocked_topics'    => ['text', null],
            'autopilot_max_urgency'       => ['string_col', 'High'],
            'autopilot_max_sentiment'     => ['integer', 7],
            'autopilot_only_first_reply'  => ['boolean', 1],
            'autopilot_tone'              => ['string_col', 'Friendly'],
            'autopilot_cron_max_per_run'  => ['integer', 5],
            'autopilot_tag_skipped'       => ['boolean', 1],
            'autopilot_cron_last_run_at'  => ['timestamp', null],
            'autopilot_cron_last_message' => ['text', null],
        ];
        foreach ($autopilotColMap as $col => [$type, $default]) {
            try {
                Capsule::table('tblsahdevcli_settings')->select($col)->first();
            } catch (\Exception $e) {
                try {
                    Capsule::schema()->table('tblsahdevcli_settings', function ($tbl) use ($col, $type, $default) {
                        switch ($type) {
                            case 'boolean': $tbl->boolean($col)->default($default ?? 0); break;
                            case 'integer': $c = $tbl->integer($col)->nullable(); if ($default !== null) $c->default($default); break;
                            case 'integer_nullable': $tbl->integer($col)->nullable(); break;
                            case 'text': $tbl->text($col)->nullable(); break;
                            case 'timestamp': $tbl->timestamp($col)->nullable(); break;
                            default: $c = $tbl->string($col, 128)->nullable(); if ($default !== null) $c->default($default);
                        }
                    });
                } catch (\Exception $ex) { /* race / already exists */ }
            }
        }


        try {
            Capsule::table('tblsahdevcli_autopilot_log')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_autopilot_log', function ($table) {
                $table->increments('id');
                $table->integer('ticket_id')->unsigned()->index();
                $table->integer('reply_id')->unsigned()->nullable();
                $table->timestamp('ticket_lastreply_snapshot')->nullable();
                $table->string('ai_decision', 16)->index();
                $table->string('skip_reason', 128)->nullable();
                $table->integer('tokens_used')->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }

        // Migrate: Autopilot settings columns
        $autopilotColMap = [
            'autopilot_enabled'           => ['boolean', 0],
            'autopilot_admin_id'          => ['integer_nullable', null],
            'autopilot_max_replies'       => ['integer', 3],
            'autopilot_delay_min_sec'     => ['integer', 180],
            'autopilot_delay_max_sec'     => ['integer', 900],
            'autopilot_allowed_depts'     => ['text', null],
            'autopilot_blocked_depts'     => ['text', null],
            'autopilot_blocked_topics'    => ['text', null],
            'autopilot_max_urgency'       => ['string_col', 'High'],
            'autopilot_max_sentiment'     => ['integer', 7],
            'autopilot_only_first_reply'  => ['boolean', 1],
            'autopilot_tone'              => ['string_col', 'Friendly'],
            'autopilot_cron_max_per_run'  => ['integer', 5],
            'autopilot_tag_skipped'       => ['boolean', 1],
            'autopilot_cron_last_run_at'  => ['timestamp', null],
            'autopilot_cron_last_message' => ['text', null],
        ];
        foreach ($autopilotColMap as $col => [$type, $default]) {
            try {
                Capsule::table('tblsahdevcli_settings')->select($col)->first();
            } catch (\Exception $e) {
                try {
                    Capsule::schema()->table('tblsahdevcli_settings', function ($tbl) use ($col, $type, $default) {
                        switch ($type) {
                            case 'boolean': $tbl->boolean($col)->default($default ?? 0); break;
                            case 'integer': $c = $tbl->integer($col)->nullable(); if ($default !== null) $c->default($default); break;
                            case 'integer_nullable': $tbl->integer($col)->nullable(); break;
                            case 'text': $tbl->text($col)->nullable(); break;
                            case 'timestamp': $tbl->timestamp($col)->nullable(); break;
                            default: $c = $tbl->string($col, 128)->nullable(); if ($default !== null) $c->default($default);
                        }
                    });
                } catch (\Exception $ex) { /* race / already exists */ }
            }
        }

        // Create tblsahdevcli_server_telemetry
        try {
            Capsule::table('tblsahdevcli_server_telemetry')->first();

            // Migrate: add is_monitored and server_role if missing
            try {
                Capsule::table('tblsahdevcli_server_telemetry')->select('is_monitored')->first();
            } catch (\Exception $e) {
                try {
                    Capsule::schema()->table('tblsahdevcli_server_telemetry', function ($table) {
                        $table->boolean('is_monitored')->default(1);
                        $table->string('server_role', 32)->default('auto');
                    });
                } catch (\Exception $ex) {}
            }
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_server_telemetry', function ($table) {
                $table->increments('id');
                $table->integer('server_id')->unsigned()->index();
                $table->string('server_name', 128)->nullable();
                $table->string('server_host', 255)->nullable();
                $table->string('server_type', 32)->default('cpanel');
                $table->string('server_role', 32)->default('auto');
                $table->boolean('is_monitored')->default(1);
                $table->string('server_load', 64)->nullable();
                $table->boolean('is_reachable')->default(1);
                $table->string('reachability_error', 255)->nullable();
                $table->longText('accounts_data_json')->nullable();
                $table->longText('server_stats_json')->nullable();
                $table->timestamp('last_polled_at')->useCurrent()->index();
                $table->timestamps();
            });
        }

        // Create tblsahdevcli_incidents
        try {
            Capsule::table('tblsahdevcli_incidents')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_incidents', function ($table) {
                $table->increments('id');
                $table->string('incident_num', 32)->unique();
                $table->string('title', 255);
                $table->string('severity', 16)->default('Medium');
                $table->string('status', 32)->default('Active');
                $table->integer('server_id')->unsigned()->nullable()->index();
                $table->string('server_name', 128)->nullable();
                $table->string('cluster_key', 128)->nullable()->index();
                $table->text('root_cause_summary')->nullable();
                $table->text('action_plan')->nullable();
                $table->text('broadcast_template')->nullable();
                $table->longText('ticket_ids_json')->nullable();
                $table->timestamp('detected_at')->useCurrent()->index();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();
            });
        }

        // Create tblsahdevcli_knowledge_embeddings
        try {
            Capsule::table('tblsahdevcli_knowledge_embeddings')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_knowledge_embeddings', function ($table) {
                $table->increments('id');
                $table->string('source_type', 32)->index();
                $table->integer('source_id')->unsigned()->nullable()->index();
                $table->string('title', 255);
                $table->longText('content_chunk');
                $table->longText('embedding_vector')->nullable();
                $table->timestamps();
            });
        }

        // Migrate: Next-Gen intelligence settings columns
        $intelColMap = [
            'telemetry_enabled'            => ['boolean', 1],
            'telemetry_poll_interval_mins' => ['integer', 15],
            'incident_detection_enabled'   => ['boolean', 1],
            'incident_threshold_tickets'   => ['integer', 3],
            'incident_window_hours'        => ['integer', 3],
            'rag_knowledge_enabled'        => ['boolean', 1],
            'rag_max_snippets'             => ['integer', 3],
            'header_widget_enabled'        => ['boolean', 1],
            'service_page_widget_enabled'  => ['boolean', 1],
            'metrics_cron_enabled'         => ['boolean', 1],
            'metrics_retention_days'       => ['integer', 365],
        ];
        foreach ($intelColMap as $col => [$type, $default]) {
            try {
                Capsule::table('tblsahdevcli_settings')->select($col)->first();
            } catch (\Exception $e) {
                try {
                    Capsule::schema()->table('tblsahdevcli_settings', function ($tbl) use ($col, $type, $default) {
                        switch ($type) {
                            case 'boolean': $tbl->boolean($col)->default($default ?? 0); break;
                            case 'integer': $tbl->integer($col)->default($default ?? 0); break;
                            default: $tbl->string($col, 128)->nullable();
                        }
                    });
                } catch (\Exception $ex) {}
            }
        }

        // 3.x Schema migrations (Chat, Ops, Metrics)
        try {
            require_once __DIR__ . '/lib/SchemaManager.php';
            \Sahdev\Lib\SchemaManager::ensureAll();
        } catch (\Throwable $ex) {}

        // Parallel Cloud connector build only: copy the production module's data across, once.
        $imported = '';
        try {
            require_once __DIR__ . '/lib/Cloud/ParallelImport.php';
            $imported = \Sahdev\Lib\Cloud\ParallelImport::run();
        } catch (\Throwable $ex) {
            $imported = 'Copying the production data failed: ' . $ex->getMessage();
        }

        return [
            // Supported values here include: success, error or info
            'status' => 'success',
            'description' => trim('Sahdev AI Intelligence module activated successfully. Custom tables created. ' . $imported),
        ];
    } catch (\Exception $e) {
        return [
            // Supported values here include: success, error or info
            'status' => 'error',
            'description' => 'Unable to create sahdev database tables: ' . $e->getMessage(),
        ];
    }
}

/**
 * Deactivate.
 *
 * Called upon deactivation of the module.
 *
 * @return array Optional success/failure message
 */
function sahdevcloud_deactivate()
{
    // We typically do NOT drop tables on deactivate to prevent accidental data loss.
    // If you wish to implement an uninstall that drops tables, it should ideally be
    // done with caution or an explicit uninstall mechanism if WHMCS offered one (v8+ has some module queue but deactivate is the primary hook).
    // For safety, we leave the tables intact.

    return [
        'status' => 'success',
        'description' => 'Sahdev AI Intelligence module deactivated. Custom tables were preserved to prevent data loss.',
    ];
}

/**
 * Upgrade.
 *
 * Called the first time the module is accessed following an update.
 *
 * @param array $vars Module configuration parameters.
 * @return void
 */
function sahdevcloud_upgrade($vars)
{
    $version = $vars['version'];

    // Ensure new tables exist after uploading files (without requiring re-activate)
    try {
        require_once __DIR__ . '/lib/AdminPreferences.php';
        require_once __DIR__ . '/lib/PermissionService.php';
        require_once __DIR__ . '/lib/SchemaManager.php';
        \Sahdev\Lib\AdminPreferences::ensureSchema();
        \Sahdev\Lib\PermissionService::ensureSchema();
        \Sahdev\Lib\SchemaManager::ensureAll();
    } catch (\Throwable $e) {
        // Non-fatal; ticket/ajax/admin paths also run ensureSchema
    }
}

/**
 * Admin Area Output.
 *
 * Called when the WHMCS admin user accesses the module directly via
 * Addons > Sahdev.
 *
 * @param array $vars Module configuration parameters.
 * @return string
 */
function sahdevcloud_output($vars)
{
    // Include custom dispatcher/controller routing if necessary
    $action = isset($_REQUEST['action']) ? $_REQUEST['action'] : 'settings';

    // Basic routing
    try {
        // Handle AJAX requests via Native WHMCS Routing
        // Use a unique parameter 'sahdev_act' to avoid collision with WHMCS/Lagom 'action' param
        if (isset($_REQUEST['sahdev_act']) && $_REQUEST['sahdev_act'] === 'ajax_handler') {
            if (ob_get_length()) ob_clean();
            require_once __DIR__ . '/ajax.php';
            exit;
        }

        // Auto-migration for overwrites without reactivation
        try {
            \WHMCS\Database\Capsule::table('tblsahdevcli_providers')->first();
            \WHMCS\Database\Capsule::table('tblsahdevcli_settings')->select('primary_provider_id')->first();
            \WHMCS\Database\Capsule::table('tblsahdevcli_canned_responses')->first();
        } catch (\Exception $e) {
            sahdevcloud_activate();
        }

        require_once __DIR__ . '/controllers/AdminController.php';

        $controller = new \Sahdev\Controllers\AdminController($vars);

        if (method_exists($controller, $action)) {
            // v6 Phase 8: Sahdev Cloud owns the settings. In Cloud mode every Sahdev page loads them first
            // and sends any setting the page saved back to Cloud.
            $cloudSettings = \Sahdev\Lib\Cloud\CloudSync::forCurrentInstall();
            $content = $cloudSettings
                ? $cloudSettings->aroundPage(['settings'], function () use ($controller, $action) { return $controller->$action(); })
                : $controller->$action();
            echo \Sahdev\Lib\AdminTheme::wrap((string) $content, (int) \Sahdev\Lib\PermissionService::resolveCurrentAdminId());
        } else {
            echo "Invalid action.";
        }
    } catch (\Exception $e) {
        echo "<div class=\"alert alert-danger\">An error occurred: " . htmlspecialchars($e->getMessage()) . "</div>";
    }
}

/**
 * Client Area Output.
 *
 * Called when the WHMCS client or visitor accesses index.php?m=sahdevcloud
 * or sends AJAX requests to index.php?m=sahdevcloud (client-side chat, visitor heartbeat, etc.).
 *
 * @param array $vars Module configuration parameters.
 * @return array
 */
function sahdevcloud_clientarea($vars)
{
    $action = $_REQUEST['action'] ?? '';
    $sahdevAct = $_REQUEST['sahdev_act'] ?? '';

    // ── External Live Chat Embed Widget Serving (WHMCS-Synchronized) ─────────
    if ($action === 'embed_js' || $action === 'embed.js' || $sahdevAct === 'embed_js') {
        require_once __DIR__ . '/hooks.php';
        sahdev_serve_embed_js();
        exit;
    }

    $clientActions = [
        'client_chat_init', 'client_chat_message', 'client_chat_escalate',
        'client_chat_get_history', 'client_chat_load_session', 'client_chat_new_session',
        'client_chat_poll', 'client_chat_feedback', 'visitor_heartbeat',
        'client_chat_kb_search', 'client_chat_typing', 'client_chat_summon',
        'client_chat_link_email', 'client_chat_rate_message'
    ];

    $isMobileAction = (strpos($action, 'mobile_') === 0)
        || (strpos($sahdevAct, 'mobile_') === 0)
        || !empty($_REQUEST['mobile_token'])
        || !empty($_SERVER['HTTP_AUTHORIZATION']);

    if ($isMobileAction || $sahdevAct === 'ajax_handler' || in_array($action, $clientActions, true) || !empty($action)) {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, mobile_token, X-Mobile-Token');
        if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
            http_response_code(200);
            exit;
        }
        require_once __DIR__ . '/ajax.php';
        exit;
    }

    return [
        'pagetitle'    => 'Support Assistant',
        'breadcrumb'   => ['index.php?m=sahdevcloud' => 'Support Assistant'],
        'templatefile' => 'templates/clientarea',
        'requirelogin' => false,
        'vars'         => [
            'modulelink' => $vars['modulelink'] ?? 'index.php?m=sahdevcloud',
        ],
    ];
}

