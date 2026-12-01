<?php

namespace SahdevCloud\Controllers;

use WHMCS\Database\Capsule;
use SahdevCloud\Lib\ProviderPicker;

require_once dirname(__DIR__) . '/autoload.php';

class AdminController
{
    protected $moduleVars;

    public function __construct($vars)
    {
        $this->moduleVars = $vars;
        $this->ensureSchemaIntegrity();
    }

    /**
     * Hot-fixes schema for users updating the module without deactivating/reactivating.
     */
    private function ensureSchemaIntegrity()
    {
        \SahdevCloud\Lib\AdminPreferences::ensureSchema();
        require_once dirname(__DIR__) . '/lib/SchemaManager.php';
        \SahdevCloud\Lib\SchemaManager::ensureAll();

        // 1. Ensure Summaries Table Exists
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

        // 2. Ensure Audit Trail Table Exists with corrected schema
        try {
            Capsule::table('tblsahdevcli_audit_trail')->first();
        } catch (\Exception $e) {
            $errMessage = $e->getMessage();
            if (strpos($errMessage, 'Base table or view not found') !== false || strpos($errMessage, 'doesn\'t exist') !== false) {
                Capsule::schema()->create('tblsahdevcli_audit_trail', function ($table) {
                    $table->increments('id');
                    $table->integer('ticket_id')->unsigned()->index();
                    $table->integer('admin_id')->unsigned()->index();
                    $table->string('action_type', 64)->nullable();
                    $table->string('provider_used', 64)->nullable();
                    $table->longText('prompt_text')->nullable();
                    $table->longText('response_text')->nullable();
                    $table->integer('tokens_used')->nullable();
                    $table->integer('execution_time_ms')->nullable();
                    $table->timestamp('created_at')->useCurrent();
                });
            }
        }

        // 3. Ensure Quality Scores Table Exists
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
        
        // 4. Ensure Client Context Cache Table Exists for AI Memory
        try {
            Capsule::table('tblsahdevcli_client_context_cache')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_client_context_cache', function ($table) {
                $table->increments('id');
                $table->integer('ticket_id')->unsigned()->index();
                $table->integer('client_id')->unsigned()->index();
                $table->longText('historical_context');
                $table->timestamps();
            });
        }

        // Ensure execution_time_ms exists in case of an older schema
        try {
            Capsule::table('tblsahdevcli_audit_trail')->select('execution_time_ms')->first();
        } catch (\Exception $e) {
            if (strpos($e->getMessage(), 'Unknown column') !== false) {
                Capsule::schema()->table('tblsahdevcli_audit_trail', function ($table) {
                    $table->integer('execution_time_ms')->nullable();
                });
                
                // Safe raw-SQL renames for WHMCS environments lacking Doctrine/DBAL
                try {
                    Capsule::statement("ALTER TABLE tblsahdevcli_audit_trail CHANGE `action` `action_type` VARCHAR(64) NULL");
                    Capsule::statement("ALTER TABLE tblsahdevcli_audit_trail CHANGE `prompt` `prompt_text` LONGTEXT NULL");
                    Capsule::statement("ALTER TABLE tblsahdevcli_audit_trail CHANGE `response` `response_text` LONGTEXT NULL");
                } catch (\Exception $renameEx) {
                    // Ignore if already renamed or other constraint
                }
            }
        }

        // 5. Ensure Prompt Templates Table Exists (Prompt Library)
        try {
            Capsule::table('tblsahdevcli_prompt_templates')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_prompt_templates', function ($table) {
                $table->increments('id');
                $table->string('prompt_key', 64)->index();
                $table->string('label', 128);
                $table->text('description')->nullable();
                $table->longText('default_content');
                $table->longText('content');
                $table->timestamps();
            });
            // Seed defaults
            $this->seedDefaultPromptTemplates();
        }

        // 6. Ensure Prompt Presets Table Exists
        try {
            Capsule::table('tblsahdevcli_prompt_presets')->first();
        } catch (\Exception $e) {
            Capsule::schema()->create('tblsahdevcli_prompt_presets', function ($table) {
                $table->increments('id');
                $table->string('name', 128);
                $table->longText('prompt_snapshots'); // JSON blob of all prompt keys
                $table->timestamps();
            });
        }

        // 7. Ensure Limits and Cost columns exist
        try {
            Capsule::table('tblsahdevcli_settings')->select('max_messages')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->integer('max_messages')->default(10);
                $table->integer('max_attachment_chars')->default(5000);
                $table->integer('max_images')->default(3);
            });
        }
        try {
            Capsule::table('tblsahdevcli_providers')->select('cost_input_1m')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_providers', function ($table) {
                $table->decimal('cost_input_1m', 10, 4)->default(0.0000);
                $table->decimal('cost_output_1m', 10, 4)->default(0.0000);
            });
        }

        // 8. Ensure Intents Table Exists (its rows come from Sahdev Cloud's library)
        try {
            Capsule::table('tblsahdevcli_intents')->first();
        } catch (\Exception $e) {
            // Create table if it doesn't exist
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
        }

        // 9. Ensure missing prompt templates exist (migration for existing installs)
        try {
            $defs = $this->promptCatalog();
            foreach (array_keys(\SahdevCloud\Lib\DiagnosticPolicy::prompts()) as $pkey) { // the rest come from Sahdev Cloud
                $exists = Capsule::table('tblsahdevcli_prompt_templates')
                    ->where('prompt_key', $pkey)
                    ->exists();
                if (!$exists && isset($defs[$pkey])) {
                    $def = $defs[$pkey];
                    Capsule::table('tblsahdevcli_prompt_templates')->insert([
                        'prompt_key'      => $pkey,
                        'label'           => $def['label'],
                        'description'     => $def['description'],
                        'default_content' => $def['content'],
                        'content'         => $def['content'],
                        'created_at'      => \Carbon\Carbon::now(),
                        'updated_at'      => \Carbon\Carbon::now(),
                    ]);
                }
            }
        } catch (\Exception $e) {
            // Non-fatal
        }

        // 10. Ensure cron insights settings columns exist (migration for existing installs)
        try {
            Capsule::table('tblsahdevcli_settings')->select('cron_insights_enabled')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->boolean('cron_insights_enabled')->default(1);
                $table->integer('cron_insights_interval_hours')->default(6);
                $table->integer('cron_insights_max_per_run')->default(20);
            });
        }
        try {
            Capsule::table('tblsahdevcli_settings')->select('cron_insights_statuses')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->string('cron_insights_statuses', 512)->nullable();
            });
        }

        // 11. Ensure expanded tblsahdevcli_sentiment columns exist (migration for existing installs)
        try {
            Capsule::table('tblsahdevcli_sentiment')->select('client_tone')->first();
        } catch (\Exception $e) {
            if (Capsule::schema()->hasTable('tblsahdevcli_sentiment')) {
                Capsule::schema()->table('tblsahdevcli_sentiment', function ($table) {
                    $table->string('client_tone', 64)->nullable();
                    $table->text('ticket_summary')->nullable();
                    $table->integer('admin_reply_count')->unsigned()->default(0);
                    $table->string('last_admin_name', 128)->nullable();
                    $table->timestamp('ticket_last_reply_at')->nullable();
                    $table->timestamp('analyzed_at')->nullable();
                });
            }
        }
        // Add ticket_last_reply_at for installs that had the older schema without it
        try {
            Capsule::table('tblsahdevcli_sentiment')->select('ticket_last_reply_at')->first();
        } catch (\Exception $e) {
            if (Capsule::schema()->hasTable('tblsahdevcli_sentiment')) {
                Capsule::schema()->table('tblsahdevcli_sentiment', function ($table) {
                    $table->timestamp('ticket_last_reply_at')->nullable();
                });
            }
        }
        try {
            Capsule::table('tblsahdevcli_sentiment')->select('ai_tags_json')->first();
        } catch (\Exception $e) {
            if (Capsule::schema()->hasTable('tblsahdevcli_sentiment')) {
                Capsule::schema()->table('tblsahdevcli_sentiment', function ($table) {
                    $table->text('ai_tags_json')->nullable();
                });
            }
        }
    }

    /**
     * The prompts this install shows on Prompts & Personas: label, description and default text.
     * Sahdev Cloud sends the catalog (CloudSync::pull fills tblsahdevcli_prompt_templates); only the
     * diagnostic workflow prompts, which travel with the diagnostic policy, are defined here.
     */
    private function promptCatalog(): array
    {
        $catalog = [];
        foreach (\SahdevCloud\Lib\DiagnosticPolicy::prompts() as $key => $content) $catalog[$key] = ['label'=>ucwords(str_replace('_', ' ', $key)), 'description'=>'Shared v5 diagnostic workflow instructions. Execution policy is enforced separately.', 'content'=>$content];
        try {
            foreach (Capsule::table('tblsahdevcli_prompt_templates')->orderBy('id')->get() as $row) {
                if (!isset($catalog[$row->prompt_key])) {
                    $catalog[$row->prompt_key] = ['label' => (string) $row->label, 'description' => (string) $row->description, 'content' => (string) $row->default_content];
                }
            }
        } catch (\Exception $e) {
            // Table not created yet: only the diagnostic prompts.
        }

        return $catalog;
    }

    /**
     * Seeds the tblsahdevcli_prompt_templates table with default values.
     * Called once when the table is first created.
     */
    private function seedDefaultPromptTemplates(): void
    {
        $now = \Carbon\Carbon::now();
        foreach ($this->promptCatalog() as $key => $def) {
            Capsule::table('tblsahdevcli_prompt_templates')->insert([
                'prompt_key'      => $key,
                'label'           => $def['label'],
                'description'     => $def['description'],
                'default_content' => $def['content'],
                'content'         => $def['content'],
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);
        }
    }

    /**
     * Generates a standardized, beautifully styled navigation menu for the Admin UI.
     * 
     * @param string $activeTab The key of the currently active tab.
     * @return string
     */
    private function getNavigationMarkup(string $activeTab = 'settings'): string
    {
        $base = htmlspecialchars($this->moduleVars['modulelink']);
        require_once dirname(__DIR__) . '/lib/PermissionService.php';
        require_once dirname(__DIR__) . '/lib/AdminPreferences.php';
        \SahdevCloud\Lib\PermissionService::ensureSchema();
        $adminId = \SahdevCloud\Lib\PermissionService::resolveCurrentAdminId();
        $themeMode = \SahdevCloud\Lib\AdminPreferences::getThemeMode((int) $adminId);
        $isSuper = ($adminId === 1) || \SahdevCloud\Lib\PermissionService::isSuperAdmin($adminId);

        $hasSettingsPerm = $isSuper || \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_SETTINGS_MANAGE);
        $hasIncidentsPerm = $isSuper || \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_INCIDENTS_MANAGE) || \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_TELEMETRY_VIEW);
        $hasToolsPerm = $isSuper || \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_TOOLS_EXECUTE);
        $hasKbPerm = $isSuper || \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_KNOWLEDGE_MANAGE);
        $hasCannedPerm = $isSuper || \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_CANNED_KB) || $hasKbPerm;
        $hasAnalyticsPerm = $isSuper || \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_ANALYTICS_VIEW);
        $hasAuditPerm = $isSuper || \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_AUDIT_MANAGE);
        $hasCopilotPerm = $isSuper || \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_COPILOT_USE);
        $hasMetricsPerm = $isSuper || \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_METRICS_VIEW);
        $hasClientChatPerm = $isSuper || \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE);

        $categories = [
            'live_support' => [
                'title' => 'Live Support',
                'icon'  => 'fas fa-headset',
                'tools' => []
            ],
            'ticket_ai' => [
                'title' => 'Ticket AI',
                'icon'  => 'fas fa-ticket-alt',
                'tools' => []
            ],
            'knowledge' => [
                'title' => 'Knowledge & Content',
                'icon'  => 'fas fa-book',
                'tools' => []
            ],
            'operations' => [
                'title' => 'Operations & Automation',
                'icon'  => 'fas fa-tools',
                'tools' => []
            ],
            'analytics_logs' => [
                'title' => 'Analytics & Logs',
                'icon'  => 'fas fa-chart-line',
                'tools' => []
            ],
            'settings' => [
                'title' => 'Workspace',
                'icon'  => 'fas fa-cog',
                'tools' => []
            ],
            'cloud' => [
                'title' => 'Sahdev Cloud',
                'icon'  => 'fas fa-cloud',
                'tools' => []
            ],
            'help_about' => [
                'title' => 'Help & About',
                'icon'  => 'fas fa-question-circle',
                'tools' => []
            ],
        ];

        // 1. Live Support (Console, Widget Customizer, Mobile Staff App)
        if ($hasClientChatPerm) {
            $categories['live_support']['tools']['live_console'] = [
                'label' => 'Live Console',
                'icon'  => 'fas fa-satellite-dish',
                'url'   => $base . '&action=live_console',
                'desc'  => 'Real-time operator dashboard & visitor sneak-peek'
            ];
            $categories['live_support']['tools']['client_chat'] = [
                'label' => 'Widget & Customizer',
                'icon'  => 'fas fa-palette',
                'url'   => $base . '&action=client_chat',
                'desc'  => 'Customer chat widget, design, appearance & rules'
            ];
            $categories['live_support']['tools']['mobile_app'] = [
                'label' => 'Mobile Staff App',
                'icon'  => 'fas fa-mobile-alt',
                'url'   => $base . '&action=mobile_app',
                'desc'  => 'Android Live Chat App pairing, QR code & push'
            ];
        }

        // 2. Ticket AI (Autopilot, Ticket Insights, Summaries)
        if ($hasSettingsPerm) {
            $categories['ticket_ai']['tools']['autopilot'] = [
                'label' => 'Ticket Autopilot',
                'icon'  => 'fas fa-robot',
                'url'   => $base . '&action=autopilot',
                'desc'  => 'Autonomous ticket triage, auto-drafting & replies'
            ];
        }
        $categories['ticket_ai']['tools']['ticket_insights'] = [
            'label' => 'Ticket Insights',
            'icon'  => 'fas fa-brain',
            'url'   => $base . '&action=ticket_insights',
            'desc'  => 'Real-time classification, triage badges & sentiment'
        ];
        $categories['ticket_ai']['tools']['summaries'] = [
            'label' => 'Ticket Summaries',
            'icon'  => 'fas fa-file-alt',
            'url'   => $base . '&action=summaries',
            'desc'  => 'AI interaction summaries & resolution digest'
        ];
        if ($hasSettingsPerm) {
            $categories['ticket_ai']['tools']['timeline_settings'] = [
                'label'=>'Case Timeline & Context', 'icon'=>'fas fa-history',
                'url'=>$base.'&action=timeline_settings',
                'desc'=>'Source policies, tool snapshots and retention',
            ];
        }

        // 3. Knowledge & Content (Canned Responses). Prompts, intents and runbooks are edited in Sahdev Cloud.
        if ($hasCannedPerm) {
            $categories['knowledge']['tools']['canned_responses'] = [
                'label' => 'Canned Responses',
                'icon'  => 'fas fa-save',
                'url'   => $base . '&action=canned_responses',
                'desc'  => 'Quick macros, canned snippets & templates'
            ];
        }

        // 4. Operations & Automation (Admin Copilot, Incidents, Diagnostic Tools, Cron)
        if ($hasCopilotPerm) {
            $categories['operations']['tools']['admin_copilot'] = [
                'label' => 'Admin Ops Copilot',
                'icon'  => 'fas fa-terminal',
                'url'   => $base . '&action=admin_copilot',
                'desc'  => 'Autonomous operations & command dispatcher'
            ];
        }
        if ($hasIncidentsPerm) {
            $categories['operations']['tools']['incidents'] = [
                'label' => 'Server & Incident Watch',
                'icon'  => 'fas fa-server',
                'url'   => $base . '&action=incidents',
                'desc'  => 'Server health, outage detection & client alerts'
            ];
        }
        if ($hasToolsPerm) {
            $categories['operations']['tools']['tools'] = [
                'label' => 'Diagnostic Tools',
                'icon'  => 'fas fa-wrench',
                'url'   => $base . '&action=tools',
                'desc'  => 'Diagnostic server commands & network tests'
            ];
        }
        if ($hasSettingsPerm) {
            $categories['operations']['tools']['cron_center'] = [
                'label' => 'Automation Cron Center',
                'icon'  => 'fas fa-clock',
                'url'   => $base . '&action=cron_center',
                'desc'  => 'Scheduled tasks, background workers & queue health'
            ];
        }

        // 5. Analytics & Logs (Org Intelligence, Usage ROI, Audit Trail, System Logs)
        if ($hasMetricsPerm) {
            $categories['analytics_logs']['tools']['organization_intelligence'] = [
                'label' => 'Org Intelligence',
                'icon'  => 'fas fa-chart-pie',
                'url'   => $base . '&action=organization_intelligence',
                'desc'  => 'Executive KPIs, department metrics & trends'
            ];
        }
        if ($hasAnalyticsPerm) {
            $categories['analytics_logs']['tools']['analytics'] = [
                'label' => 'Usage & ROI',
                'icon'  => 'fas fa-chart-bar',
                'url'   => $base . '&action=analytics',
                'desc'  => 'Token usage, costs, efficiency & time saved'
            ];
        }
        if ($hasAuditPerm) {
            $categories['analytics_logs']['tools']['audit_trail'] = [
                'label' => 'Security Audit Trail',
                'icon'  => 'fas fa-history',
                'url'   => $base . '&action=audit_trail',
                'desc'  => 'Security audit log, tokens & prompt inspection'
            ];
            $categories['analytics_logs']['tools']['module_logs'] = [
                'label' => 'System & Debug Logs',
                'icon'  => 'fas fa-clipboard-list',
                'url'   => $base . '&action=module_logs',
                'desc'  => 'System debug logger & API communications'
            ];
            $categories['analytics_logs']['tools']['logs_maintenance'] = [
                'label' => 'Maintenance & Cleanup',
                'icon'  => 'fas fa-database',
                'url'   => $base . '&action=logs_maintenance',
                'desc'  => 'Table sizes, archiving & retention cleanup'
            ];
        }

        // 6. Configuration (AI Models, Sahdev Cloud, Permissions, Preferences)
        if ($hasSettingsPerm) {
            $categories['settings']['tools']['settings'] = [
                'label' => 'AI Models',
                'icon'  => 'fas fa-microchip',
                'url'   => $base,
                'desc'  => 'The model for each AI task, from the Sahdev Cloud library'
            ];
            $categories['settings']['tools']['sahdev_cloud'] = [
                'label' => 'Sahdev Cloud',
                'icon'  => 'fas fa-cloud',
                'url'   => $base . '&action=sahdev_cloud',
                'desc'  => 'License, connection and where AI processing runs'
            ];
            $categories['settings']['tools']['permissions'] = [
                'label' => 'Role Permissions',
                'icon'  => 'fas fa-user-shield',
                'url'   => $base . '&action=permissions',
                'desc'  => 'WHMCS admin group role-based access controls'
            ];
            $categories['settings']['tools']['copilot_access'] = [
                'label' => 'Copilot Database Access',
                'icon' => 'fas fa-database',
                'url' => $base . '&action=copilot_access',
                'desc' => 'Role, resource, field and client-scope rules for Copilot queries and database changes'
            ];
        }
        $categories['settings']['tools']['my_preferences'] = [
            'label' => 'My Preferences',
            'icon'  => 'fas fa-user-cog',
            'url'   => $base . '&action=my_preferences',
            'desc'  => 'Personal tone, default model & notification options'
        ];

        // 7. Sahdev Cloud: settings, prompts, providers, usage and billing live there (opens a new tab).
        if ($hasSettingsPerm) {
            foreach (\SahdevCloud\Lib\Cloud\BridgePage::CLOUD_LINKS as $label => $path) {
                $categories['cloud']['tools']['cloud:' . $path] = [
                    'label' => $label,
                    'icon'  => 'fas fa-external-link-alt',
                    'url'   => htmlspecialchars(\SahdevCloud\Lib\Cloud\BridgePage::cloudUrl($path), ENT_QUOTES, 'UTF-8'),
                    'desc'  => 'Open in Sahdev Cloud',
                    'external' => true,
                ];
            }
        }

        $categories['help_about']['tools']['help'] = [
            'label' => 'Help, FAQ & About',
            'icon'  => 'fas fa-question-circle',
            'url'   => $base . '&action=help',
            'desc'  => 'Version details, developer credits, changelogs, FAQ & AI glossary'
        ];

        // Filter out any categories that have no accessible tools for current admin
        $categories = array_filter($categories, function($c) {
            return !empty($c['tools']);
        });

        // Resolve active category
        $activeCat = 'settings';
        foreach ($categories as $catKey => $cat) {
            if (isset($cat['tools'][$activeTab])) {
                $activeCat = $catKey;
                break;
            }
        }
        if (!isset($categories[$activeCat])) {
            $catKeys = array_keys($categories);
            $activeCat = $catKeys[0] ?? 'settings';
        }

        // Real, permission-filtered links remain usable without JavaScript.
        $html = '<!--sahdev-navigation--><nav class="sdv-workspace-nav" aria-label="Sahdev workspace">';
        $html .= '<a class="sdv-brand" href="' . $base . '"><span class="sdv-brand-mark" aria-hidden="true">S</span> SAHDEV</a>';
        $html .= '<button type="button" class="sdv-menu-toggle" aria-expanded="false" aria-controls="sdv-nav-content">Browse workspace</button><div id="sdv-nav-content" class="sdv-nav-content"><label class="sr-only" for="sdv-menu-search">Find a page</label><input id="sdv-menu-search" class="sdv-menu-search" type="search" placeholder="Find a page…" autocomplete="off"><div class="sdv-nav-groups">';
        foreach ($categories as $catKey => $cat) {
            $html .= '<details class="sdv-nav-group"' . ($catKey === $activeCat ? ' open data-current-group' : '') . '><summary>' . htmlspecialchars($cat['title']) . '</summary>';
            foreach ($cat['tools'] as $toolKey => $tool) {
                $current = $toolKey === $activeTab ? ' aria-current="page"' : '';
                $html .= '<a href="' . $tool['url'] . '" title="' . htmlspecialchars($tool['desc'], ENT_QUOTES, 'UTF-8') . '"' . $current . (!empty($tool['external']) ? ' target="_blank" rel="noopener"' : '') . '><i class="' . $tool['icon'] . '" aria-hidden="true"></i><span>' . htmlspecialchars($tool['label']) . '</span></a>';
            }
            $html .= '</details>';
        }
        $html .= '</div><p class="sdv-menu-empty" role="status" hidden>No matching pages.</p></div></nav><!--/sahdev-navigation-->';
        $activeCategory = $categories[$activeCat];
        $activeLabel = $activeCategory['tools'][$activeTab]['label'] ?? $activeCategory['title'];
        $html .= '<header class="sdv-workspace-toolbar"><div class="sdv-breadcrumb">' . htmlspecialchars($activeCategory['title']) . ' &nbsp;/&nbsp; <strong>' . htmlspecialchars($activeLabel) . '</strong></div>';
        if ($activeTab !== 'settings' && $activeTab !== 'my_preferences') {
            $html .= '<div class="sdv-appearance-switch" role="group" aria-label="Your appearance">';
            foreach (['black' => 'Black', 'dark' => 'Dark', 'white' => 'White'] as $mode => $label) {
                $selected = $themeMode === $mode;
                $html .= '<button type="button" data-sahdev-mode="' . $mode . '" aria-pressed="' . ($selected ? 'true' : 'false') . '" class="' . ($selected ? 'active' : '') . '">' . $label . '</button>';
            }
            $html .= '</div>';
        }
        $html .= '</header>';

        // Auto-render copilot drawer on all Sahdev module pages if not yet rendered
        if (function_exists('sahdevcloud_render_admin_copilot_drawer')) {
            $html .= sahdevcloud_render_admin_copilot_drawer();
        } else {
            $hooksFile = dirname(__DIR__) . '/hooks.php';
            if (file_exists($hooksFile) && function_exists('add_hook')) {
                require_once $hooksFile;
                if (function_exists('sahdevcloud_render_admin_copilot_drawer')) {
                    $html .= sahdevcloud_render_admin_copilot_drawer();
                }
            }
        }

        return $html;
    }

    /**
     * Per-admin preferences (default model, tone, feature opt-outs). Own row only.
     *
     * @return string
     */
    public function timeline_settings()
    {
        return $this->getNavigationMarkup('timeline_settings') . \SahdevCloud\Lib\CaseTimelineSettings::render();
    }

    public function sahdev_cloud()
    {
        require_once dirname(__DIR__) . '/lib/Cloud/CloudSettingsPage.php';
        // Handle the POST first so the navigation reflects the saved state.
        $page = \SahdevCloud\Lib\Cloud\CloudSettingsPage::render();

        return $this->getNavigationMarkup('sahdev_cloud') . $page;
    }

    public function my_preferences()
    {
        $adminId = (int) ($_SESSION['adminid'] ?? 0);
        if ($adminId <= 0) {
            return '<div class="alert alert-danger">Not logged in.</div>';
        }

        \SahdevCloud\Lib\AdminPreferences::ensureSchema();
        $settings = Capsule::table('tblsahdevcli_settings')->first();
        $settingsArr = $settings ? (array) $settings : [];
        $prefs = \SahdevCloud\Lib\AdminPreferences::load($adminId);

        $successMessage = '';
        $errorMessage = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_my_preferences'])) {
            check_token('WHMCS.admin.default');
            try {
                $toneRaw = trim((string) ($_POST['tone_default'] ?? ''));
                $toneDefault = $toneRaw === '' ? null : $toneRaw;

                $incoming = [
                    'default_provider_id' => (int) ($_POST['default_provider_id'] ?? 0),
                    'tone_default'        => $toneDefault,
                    'ui_theme'            => strtolower(trim((string) ($_POST['ui_theme'] ?? 'remastered'))),
                    'theme_mode'          => strtolower(trim((string) ($_POST['theme_mode'] ?? ''))),
                    'panel_density'       => (string) ($_POST['panel_density'] ?? 'comfortable'),
                    'panel_accent'        => (string) ($_POST['panel_accent'] ?? 'indigo'),
                    'panel_show_server'   => !empty($_POST['panel_show_server']),
                    'panel_show_appearance' => !empty($_POST['panel_show_appearance']),
                    'features'            => [],
                ];
                foreach (\SahdevCloud\Lib\AdminPreferences::allFeatureKeys() as $k) {
                    $incoming['features'][$k] = \SahdevCloud\Lib\AdminPreferences::globalAllowsFeature($k, $settingsArr)
                        ? !empty($_POST['feature_' . $k])
                        : false;
                }
                \SahdevCloud\Lib\AdminPreferences::save($adminId, $incoming);
                $successMessage = 'Your preferences have been saved.';
                $prefs = \SahdevCloud\Lib\AdminPreferences::load($adminId);
            } catch (\Throwable $e) {
                $errorMessage = $e->getMessage();
            }
        }

        $providers = \SahdevCloud\Lib\ProviderPicker::pickable(); // the Sahdev Cloud library (and BYOK with the add-on)

        $csrfToken = generate_token('form');
        $actionUrl = htmlspecialchars($this->moduleVars['modulelink']) . '&action=my_preferences';

        $featureLabels = [
            \SahdevCloud\Lib\AdminPreferences::FEATURE_TICKET_AI          => 'Ticket analysis & reply (main panel, snapshot)',
            \SahdevCloud\Lib\AdminPreferences::FEATURE_SUMMARIZER         => 'AI ticket summarizer',
            \SahdevCloud\Lib\AdminPreferences::FEATURE_HISTORICAL_CONTEXT  => 'Historical client context (memory)',
            \SahdevCloud\Lib\AdminPreferences::FEATURE_REWRITE             => 'Expand & polish draft (rewrite)',
            \SahdevCloud\Lib\AdminPreferences::FEATURE_QUALITY_SCORE       => 'Score admin draft (quality)',
            \SahdevCloud\Lib\AdminPreferences::FEATURE_CANNED_KB          => 'Canned responses & KB search',
            \SahdevCloud\Lib\AdminPreferences::FEATURE_TOOLS               => 'Tools execution (diagnostics)',
            \SahdevCloud\Lib\AdminPreferences::FEATURE_TICKET_INSIGHTS     => 'Ticket insights (list badges / bulk fetch)',
            \SahdevCloud\Lib\AdminPreferences::FEATURE_ANALYTICS          => 'Analytics page data',
            \SahdevCloud\Lib\AdminPreferences::FEATURE_AUDIT_DELETE        => 'Deleting audit trail entries (bulk cleanup)',
        ];

        ob_start();
        ?>
        <?php echo $this->getNavigationMarkup('my_preferences'); ?>
        <div class="sahdev-page-container">
            <h2 style="margin-bottom:10px;"><i class="fas fa-user-cog"></i> My Sahdev preferences</h2>
            <p class="text-muted" style="margin-bottom:20px;">
                Organization-wide settings under <strong>General Settings</strong> must enable a feature before you can use it.
                Here you can choose your default AI model and tone, and turn off Sahdev features you do not need for your own account.
            </p>

            <?php if ($successMessage !== ''): ?>
                <div class="alert alert-success"><?php echo htmlspecialchars($successMessage); ?></div>
            <?php endif; ?>
            <?php if ($errorMessage !== ''): ?>
                <div class="alert alert-danger"><?php echo htmlspecialchars($errorMessage); ?></div>
            <?php endif; ?>

            <form method="post" action="<?php echo $actionUrl; ?>">
                <?php echo $csrfToken; ?>
                <input type="hidden" name="save_my_preferences" value="1">

                <div class="panel panel-default" style="margin-bottom:20px;">
                    <div class="panel-heading"><strong>Defaults on ticket view</strong></div>
                    <div class="panel-body">
                        <div class="form-group">
                            <label>Default AI model for ticket analysis</label>
                            <select name="default_provider_id" class="form-control" style="max-width:520px;">
                                <option value="0"<?php echo ((int) ($prefs['default_provider_id'] ?? 0) <= 0) ? ' selected' : ''; ?>>Use the task models (AI Models page)</option>
                                <?php foreach ($providers as $p): ?>
                                    <option value="<?php echo (int) $p->id; ?>"<?php echo ((int) ($prefs['default_provider_id'] ?? 0) === (int) $p->id) ? ' selected' : ''; ?>>
                                        <?php echo htmlspecialchars(\SahdevCloud\Lib\ProviderPicker::label($p)); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="help-block">Pre-selects the model dropdown on support tickets. You can still change it per request.</p>
                        </div>
                        <div class="form-group">
                            <label>Default tone</label>
                            <select name="tone_default" class="form-control" style="max-width:320px;">
                                <option value=""<?php echo ($prefs['tone_default'] === null || $prefs['tone_default'] === '') ? ' selected' : ''; ?>>Inherit organization default</option>
                                <option value="Professional"<?php echo (($prefs['tone_default'] ?? '') === 'Professional') ? ' selected' : ''; ?>>Professional</option>
                                <option value="Technical"<?php echo (($prefs['tone_default'] ?? '') === 'Technical') ? ' selected' : ''; ?>>Technical</option>
                                <option value="Friendly"<?php echo (($prefs['tone_default'] ?? '') === 'Friendly') ? ' selected' : ''; ?>>Friendly</option>
                                <option value="Strict"<?php echo (($prefs['tone_default'] ?? '') === 'Strict') ? ' selected' : ''; ?>>Strict</option>
                                <option value="Custom"<?php echo (($prefs['tone_default'] ?? '') === 'Custom') ? ' selected' : ''; ?>>Custom</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Ticket panel UI theme</label>
                            <p><a href="addonmodules.php?module=sahdevcloud&amp;action=timeline_settings">Case Timeline &amp; context policies</a></p>
                            <select name="ui_theme" class="form-control" style="max-width:320px;">
                            <?php foreach (\SahdevCloud\Lib\CaseTimeline::layouts() as $key=>$label): ?>
                                <option value="<?php echo htmlspecialchars($key, ENT_QUOTES, 'UTF-8'); ?>"<?php echo ($prefs['ui_theme'] ?? '') === $key ? ' selected' : ''; ?>><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                                <option value="remastered"<?php echo (($prefs['ui_theme'] ?? 'remastered') === 'remastered') ? ' selected' : ''; ?>>✨ Remastered (compact tabs)</option>
                                <option value="classic"<?php echo (($prefs['ui_theme'] ?? '') === 'classic') ? ' selected' : ''; ?>>📋 Classic (stacked panels)</option>
                                <option value="focus"<?php echo (($prefs['ui_theme'] ?? '') === 'focus') ? ' selected' : ''; ?>>Focus — reply-first writing desk</option>
                                <option value="canvas"<?php echo (($prefs['ui_theme'] ?? '') === 'canvas') ? ' selected' : ''; ?>>Canvas — controls and results side by side</option>
                                <option value="console"<?php echo (($prefs['ui_theme'] ?? '') === 'console') ? ' selected' : ''; ?>>Console — operations rail and dense evidence</option>
                            </select>
                            <p class="help-block">Choose your ticket Command Station layout. Save preferences, then reload a ticket page to apply it.</p>
                        </div>
                        <div class="form-group">
                            <label>Command Station spacing</label>
                            <select name="panel_density" class="form-control" style="max-width:320px;">
                                <?php foreach (['compact'=>'Compact', 'comfortable'=>'Comfortable', 'featured'=>'Featured'] as $value=>$label): ?>
                                <option value="<?php echo $value; ?>"<?php echo ($prefs['panel_density'] ?? 'comfortable') === $value ? ' selected' : ''; ?>><?php echo $label; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Command Station accent</label>
                            <select name="panel_accent" class="form-control" style="max-width:320px;">
                                <?php foreach (['indigo'=>'Indigo', 'teal'=>'Teal', 'amber'=>'Amber'] as $value=>$label): ?>
                                <option value="<?php echo $value; ?>"<?php echo ($prefs['panel_accent'] ?? 'indigo') === $value ? ' selected' : ''; ?>><?php echo $label; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="checkbox"><label><input type="checkbox" name="panel_show_server" value="1"<?php echo !empty($prefs['panel_show_server']) ? ' checked' : ''; ?>> Show server status in Command Station</label></div>
                        <div class="checkbox"><label><input type="checkbox" name="panel_show_appearance" value="1"<?php echo !empty($prefs['panel_show_appearance']) ? ' checked' : ''; ?>> Show quick appearance switcher</label></div>
                        <div class="form-group">
                            <label>Color scheme &amp; theme mode</label>
                            <select name="theme_mode" class="form-control" style="max-width:320px;" data-workspace-theme="<?php echo htmlspecialchars(\SahdevCloud\Lib\AdminPreferences::getThemeMode(), ENT_QUOTES, 'UTF-8'); ?>" onchange="if(typeof sahdevCloudGlobalSetTheme==='function'){sahdevCloudGlobalSetTheme(this.value || this.dataset.workspaceTheme, false);}">
                                <option value=""<?php echo empty($prefs['theme_mode']) ? ' selected' : ''; ?>>Use workspace default</option>
                                <option value="black"<?php echo (($prefs['theme_mode'] ?? '') === 'black') ? ' selected' : ''; ?>>🖤 Charcoal Black (#222222 &amp; #000000)</option>
                                <option value="dark"<?php echo (($prefs['theme_mode'] ?? '') === 'dark') ? ' selected' : ''; ?>>🌙 Modern Slate Dark</option>
                                <option value="white"<?php echo (($prefs['theme_mode'] ?? '') === 'white') ? ' selected' : ''; ?>>☀️ Crisp Studio White</option>
                            </select>
                            <p class="help-block">Select your preferred color scheme for Sahdev UI elements across WHMCS.</p>
                        </div>
                    </div>
                </div>

                <div class="panel panel-default">
                    <div class="panel-heading"><strong>Features visible to me</strong></div>
                    <div class="panel-body">
                        <p class="text-muted" style="margin-bottom:15px;">Uncheck to hide a capability from your ticket UI and block its AJAX actions. Does not affect other staff or background cron jobs.</p>
                        <table class="table table-striped" style="max-width:900px;">
                            <thead>
                                <tr>
                                    <th>Feature</th>
                                    <th style="width:120px;">Enabled for me</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach (\SahdevCloud\Lib\AdminPreferences::allFeatureKeys() as $key): ?>
                                    <?php
                                    $globOn = \SahdevCloud\Lib\AdminPreferences::globalAllowsFeature($key, $settingsArr);
                                    $checked = !empty($prefs['features'][$key]);
                                    $disabled = !$globOn ? ' disabled' : '';
                                    ?>
                                    <tr>
                                        <td>
                                            <?php echo htmlspecialchars($featureLabels[$key] ?? $key); ?>
                                            <?php if (!$globOn): ?>
                                                <br><span class="label label-default">Disabled organization-wide — enable under General Settings first</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center">
                                            <input type="hidden" name="feature_<?php echo htmlspecialchars($key); ?>" value="0">
                                            <input type="checkbox" name="feature_<?php echo htmlspecialchars($key); ?>" value="1"<?php echo $checked ? ' checked' : ''; ?><?php echo $disabled; ?>>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <p class="help-block text-muted" style="margin-top:12px;">
                            <i class="fas fa-info-circle"></i> Cron-based ticket insights and tools queue are not controlled here.
                        </p>
                        <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save preferences</button>
                    </div>
                </div>
            </form>
        </div>
        <?php

        return ob_get_clean();
    }

    /**
     * Default view: the model for each AI task and links to what Sahdev Cloud manages (lib/Cloud/BridgePage).
     * The page wrapper in sahdevcloud_output pulls Cloud's routes on view and pushes changed picks on save.
     *
     * @return string
     */
    public function settings()
    {
        $page = \SahdevCloud\Lib\Cloud\BridgePage::render();

        return $this->getNavigationMarkup('settings') . $page;
    }

    /** Pages that moved to Sahdev Cloud: old action => [title, portal path]. Old links land on an "Open in Sahdev Cloud" card. */
    const CLOUD_PAGES = [
        'providers'               => ['AI Providers & Models', '/portal/tenant-providers'],
        'prompt_manager'          => ['Prompts & Personas', '/portal/sahdev/knowledge/prompt_manager'],
        'intents'                 => ['Intents & Actions', '/portal/sahdev/knowledge/intents'],
        'knowledgebase'           => ['Runbooks', '/portal/sahdev/operations/tools'],
        'copilot_widget_settings' => ['Copilot Widget Appearance', '/portal/sahdev/operations/copilot_widget_settings'],
    ];

    /** sahdevcloud_output routes an action in CLOUD_PAGES here. */
    public function moved_to_cloud()
    {
        $action = (string) ($_REQUEST['action'] ?? '');
        $page = self::CLOUD_PAGES[$action] ?? ['Sahdev Cloud', '/portal'];

        return $this->getNavigationMarkup('settings') . \SahdevCloud\Lib\Cloud\BridgePage::movedCard($page[0], $page[1]);
    }

    /**
     * Ticket Summaries Manager View
     */
    public function summaries()
    {
        $successMessage = '';
        $errorMessage = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            check_token("WHMCS.admin.default");
            $action = $_POST['summary_action'] ?? '';

            if ($action === 'delete') {
                $id = (int) $_POST['summary_id'];
                Capsule::table('tblsahdevcli_summaries')->where('id', $id)->delete();
                $successMessage = "Summary deleted successfully.";
            }
        }

        // Fetch summaries with ticket and admin info
        $summaries = Capsule::table('tblsahdevcli_summaries')
            ->leftJoin('tbltickets', 'tblsahdevcli_summaries.ticket_id', '=', 'tbltickets.id')
            ->leftJoin('tbladmins', 'tblsahdevcli_summaries.admin_id', '=', 'tbladmins.id')
            ->select(
                'tblsahdevcli_summaries.*',
                'tbltickets.tid as ticket_mask',
                'tbltickets.title as ticket_title',
                'tbladmins.username as admin_username'
            )
            ->orderBy('tblsahdevcli_summaries.id', 'desc')
            ->get();

        $csrfToken = generate_token("form");
        $actionUrl = htmlspecialchars($this->moduleVars['modulelink']) . '&action=summaries';
        $settingsUrl = htmlspecialchars($this->moduleVars['modulelink']);

        ob_start();
        ?>
        
        <?php echo $this->getNavigationMarkup('summaries'); ?>
        <div class="sahdev-page-container">

            <h2 style="margin-bottom:5px;">✨ Adaptive Ticket Summaries</h2>
            <p class="text-muted" style="margin-bottom:20px;">Manage AI-generated conversation summaries. These summaries replace the full message history in AI prompts for long tickets, saving massive amounts of input tokens.</p>

            <?php if (!empty($successMessage)): ?>
                <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($successMessage); ?></div>
            <?php endif; ?>
            
            <table class="table table-striped table-bordered text-center" style="font-size:13px;">
                <thead style="background: var(--sdv-bg-nested, #f8f9fa);">
                    <tr>
                        <th width="80" class="text-center">ID</th>
                        <th width="120" class="text-center">Ticket</th>
                        <th>AI Condensed Summary</th>
                        <th width="150" class="text-center">Generated By</th>
                        <th width="150" class="text-center">Date Date</th>
                        <th width="100" class="text-center">Manage</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($summaries->isEmpty()): ?>
                        <tr><td colspan="6" class="text-muted py-4">No AI summaries have been generated yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($summaries as $s): ?>
                            <tr>
                                <td><?php echo $s->id; ?></td>
                                <td>
                                    <a href="supporttickets.php?action=view&id=<?php echo $s->ticket_id; ?>" target="_blank">
                                        #<?php echo htmlspecialchars($s->ticket_mask ?? $s->ticket_id); ?>
                                    </a>
                                </td>
                                <td class="text-left">
                                    <div style="max-height:80px; overflow-y:auto; font-size:12px; white-space:pre-wrap; color: var(--sdv-text-primary, #333);"><?php echo htmlspecialchars($s->summary); ?></div>
                                </td>
                                <td><?php echo htmlspecialchars($s->admin_username ?? 'System'); ?></td>
                                <td><span class="text-muted" style="font-size:11px;"><?php echo $s->updated_at; ?></span></td>
                                <td>
                                    <form method="post" action="<?php echo $actionUrl; ?>" style="display:inline;">
                                        <?php echo $csrfToken; ?>
                                        <input type="hidden" name="summary_action" value="delete">
                                        <input type="hidden" name="summary_id" value="<?php echo $s->id; ?>">
                                        <button type="submit" class="btn btn-xs btn-danger" onclick="return confirm('Delete this summary?');"><i class="fas fa-trash"></i></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * AI Audit Trail Manager View
     */
    public function audit_trail()
    {
        $successMessage = '';
        $errorMessage = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            check_token("WHMCS.admin.default");
            $action = $_POST['audit_action'] ?? '';

            if ($action === 'delete_range') {
                $days = (int) $_POST['delete_days'];
                if ($days > 0) {
                    $cutoffDate = \Carbon\Carbon::now()->subDays($days);
                    $deleted = Capsule::table('tblsahdevcli_audit_trail')
                        ->where('created_at', '<', $cutoffDate)
                        ->delete();
                    $successMessage = "Successfully deleted {$deleted} audit log entries older than {$days} days.";
                }
            } elseif ($action === 'delete_single') {
                $id = (int) $_POST['log_id'];
                Capsule::table('tblsahdevcli_audit_trail')->where('id', $id)->delete();
                $successMessage = "Audit log entry deleted.";
            }
        }

        // Fetch recent audit logs
        $logs = Capsule::table('tblsahdevcli_audit_trail')
            ->leftJoin('tbltickets', 'tblsahdevcli_audit_trail.ticket_id', '=', 'tbltickets.id')
            ->leftJoin('tbladmins', 'tblsahdevcli_audit_trail.admin_id', '=', 'tbladmins.id')
            ->select(
                'tblsahdevcli_audit_trail.*',
                'tbltickets.tid as ticket_mask',
                'tbltickets.title as ticket_title',
                'tbladmins.username as admin_username'
            )
            ->orderBy('tblsahdevcli_audit_trail.id', 'desc')
            ->limit(500) // Hard limit to prevent memory exhaustion, should implement real pagination later
            ->get();

        $csrfToken = generate_token("form");
        $actionUrl = htmlspecialchars($this->moduleVars['modulelink']) . '&action=audit_trail';
        $settingsUrl = htmlspecialchars($this->moduleVars['modulelink']);

        ob_start();
        ?>
        <style>
            .audit-code-block { background: #1e1e2e; color: #cdd6f4; padding: 10px; border-radius: 4px; font-family: monospace; font-size: 11px; max-height: 200px; overflow-y: auto; white-space: pre-wrap; word-break: break-all; margin: 0; }
        </style>
        <?php echo $this->getNavigationMarkup('audit_trail'); ?>
        <div class="sahdev-page-container">

            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 20px;">
                <div>
                    <h2 style="margin-bottom:5px; margin-top:0;">🕵️ AI Audit Trail</h2>
                    <p class="text-muted" style="margin-bottom:0px;">Complete record of what is sent to and received from the AI models. Showing last 500 entries.</p>
                </div>
                <div style="background: #f8d7da; padding:10px 15px; border-radius:6px; border: 1px solid #f5c6cb;">
                    <form method="post" action="<?php echo $actionUrl; ?>" class="form-inline" style="margin:0;" onsubmit="return confirm('WARNING: This will permanently delete old audit logs. Proceed?');">
                        <?php echo $csrfToken; ?>
                        <input type="hidden" name="audit_action" value="delete_range">
                        <label style="color: #721c24; margin-right:10px; font-weight:600;"><i class="fas fa-trash-alt"></i> Auto-Prune Logs:</label>
                        <select name="delete_days" class="form-control input-sm" style="margin-right:10px;">
                            <option value="7">Older than 7 days</option>
                            <option value="15">Older than 15 days</option>
                            <option value="30" selected>Older than 30 days</option>
                            <option value="90">Older than 90 days</option>
                        </select>
                        <button type="submit" class="btn btn-sm btn-danger">Prune Now</button>
                    </form>
                </div>
            </div>

            <?php if (!empty($successMessage)): ?>
                <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($successMessage); ?></div>
            <?php endif; ?>
            
            <table class="table table-bordered table-striped" style="font-size:12px; table-layout: fixed;">
                <thead style="background: var(--sdv-bg-nested, #f8f9fa);">
                    <tr>
                        <th width="80" class="text-center">ID / Date</th>
                        <th width="120" class="text-center">Context</th>
                        <th width="35%">Raw Prompt Sent to AI</th>
                        <th width="35%">Raw AI Response</th>
                        <th width="120" class="text-center">Action / Metrics</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($logs->isEmpty()): ?>
                        <tr><td colspan="5" class="text-center py-4 text-muted">No audit trail logs found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($logs as $log): ?>
                            <tr>
                                <td class="text-center">
                                    <strong>#<?php echo $log->id; ?></strong><br>
                                    <span class="text-muted" style="font-size:10px;"><?php echo $log->created_at; ?></span>
                                </td>
                                <td>
                                    <?php if ($log->ticket_id): ?>
                                        <a href="supporttickets.php?action=view&id=<?php echo $log->ticket_id; ?>" target="_blank" style="font-weight:600;">
                                            Ticket #<?php echo htmlspecialchars($log->ticket_mask ?? $log->ticket_id); ?>
                                        </a><br>
                                    <?php else: ?>
                                        <span class="text-muted">No Ticket</span><br>
                                    <?php endif; ?>
                                    <span style="font-size:11px;">Admin: <?php echo htmlspecialchars($log->admin_username ?? 'System'); ?></span>
                                </td>
                                <td>
                                    <pre class="audit-code-block"><?php echo htmlspecialchars($log->prompt_text ?? ''); ?></pre>
                                </td>
                                <td>
                                    <pre class="audit-code-block" style="background: #1e3a2e;"><?php echo htmlspecialchars($log->response_text ?? ''); ?></pre>
                                </td>
                                <td class="text-center">
                                    <span class="label label-primary" style="display:block; margin-bottom:4px;"><?php echo strtoupper($log->action_type); ?></span>
                                    <span class="label label-info" style="display:block; margin-bottom:4px;"><?php echo htmlspecialchars($log->provider_used ?? 'Unknown'); ?></span>
                                    <div style="font-size:10px; margin-top:6px; color: var(--sdv-text-muted, #555);">
                                        Tokens: <?php echo number_format($log->tokens_used); ?><br>
                                        Time: <?php echo number_format($log->execution_time_ms); ?>ms
                                    </div>
                                    <form method="post" action="<?php echo $actionUrl; ?>" style="margin-top:8px;">
                                        <?php echo $csrfToken; ?>
                                        <input type="hidden" name="audit_action" value="delete_single">
                                        <input type="hidden" name="log_id" value="<?php echo $log->id; ?>">
                                        <button type="submit" class="btn btn-xs btn-default" onclick="return confirm('Delete this specific log entry?');"><i class="fas fa-trash text-danger"></i> Remove</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Sahdev module diagnostic log (enrichment failures, etc.).
     */
    public function module_logs()
    {
        $successMessage = '';
        $diagnosticsOnly = !empty($_GET['diagnostics_only']);

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            check_token("WHMCS.admin.default");
            $action = $_POST['module_log_action'] ?? '';

            if ($action === 'delete_range') {
                $days = (int) ($_POST['delete_days'] ?? 0);
                if ($days > 0 && Capsule::schema()->hasTable('tblsahdevcli_module_logs')) {
                    $cutoffDate = \Carbon\Carbon::now()->subDays($days);
                    $query = Capsule::table('tblsahdevcli_module_logs')->where('created_at', '<', $cutoffDate);
                    if ($diagnosticsOnly) $query->whereIn('source', \SahdevCloud\Lib\DiagnosticTrace::SOURCES);
                    $deleted = $query->delete();
                    $successMessage = "Deleted {$deleted} module log entries older than {$days} days.";
                }
            } elseif ($action === 'delete_single') {
                $id = (int) ($_POST['log_id'] ?? 0);
                if ($id > 0 && Capsule::schema()->hasTable('tblsahdevcli_module_logs')) {
                    $query = Capsule::table('tblsahdevcli_module_logs')->where('id', $id);
                    if ($diagnosticsOnly) $query->whereIn('source', \SahdevCloud\Lib\DiagnosticTrace::SOURCES);
                    $query->delete();
                    $successMessage = 'Log entry deleted.';
                }
            }
        }

        $logs = null;
        if (Capsule::schema()->hasTable('tblsahdevcli_module_logs')) {
            $logsQuery = Capsule::table('tblsahdevcli_module_logs')
                ->leftJoin('tbltickets', 'tblsahdevcli_module_logs.ticket_id', '=', 'tbltickets.id')
                ->select(
                    'tblsahdevcli_module_logs.*',
                    'tbltickets.tid as ticket_mask'
                )
                ->orderBy('tblsahdevcli_module_logs.id', 'desc');
            if ($diagnosticsOnly) $logsQuery->whereIn('tblsahdevcli_module_logs.source', \SahdevCloud\Lib\DiagnosticTrace::SOURCES);
            $logs = $logsQuery->limit(500)->get();
        }

        $csrfToken = generate_token("form");
        $actionUrl = htmlspecialchars($this->moduleVars['modulelink']) . '&action=module_logs' . ($diagnosticsOnly ? '&diagnostics_only=1' : '');

        ob_start();
        ?>
        <?php echo $this->getNavigationMarkup('module_logs'); ?>
        <div class="sahdev-page-container">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom: 20px;">
                <div>
                    <h2 style="margin:0 0 6px 0;">Module diagnostic log</h2>
                    <p class="text-muted" style="margin:0; font-size:13px;">
                        Diagnostic events follow Tools Execution logging controls. Full AI payloads use the separate Live Chat Debug setting.
                    </p>
                </div>
                <div style="background: #fff3cd; padding:10px 15px; border-radius:6px; border: 1px solid #ffc107;">
                    <form method="post" action="<?php echo $actionUrl; ?>" class="form-inline" style="margin:0;" onsubmit="return confirm('Permanently delete old module log rows?');">
                        <?php echo $csrfToken; ?>
                        <input type="hidden" name="module_log_action" value="delete_range">
                        <label style="margin-right:10px; font-weight:600;">Prune:</label>
                        <select name="delete_days" class="form-control input-sm" style="margin-right:10px;">
                            <option value="7">Older than 7 days</option>
                            <option value="15">Older than 15 days</option>
                            <option value="30" selected>Older than 30 days</option>
                        </select>
                        <button type="submit" class="btn btn-sm btn-danger"><i class="fas fa-trash"></i> Prune logs</button>
                    </form>
                </div>
            </div>

            <?php if (!empty($successMessage)): ?>
                <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($successMessage); ?></div>
            <?php endif; ?>

            <?php if (!Capsule::schema()->hasTable('tblsahdevcli_module_logs')): ?>
                <div class="alert alert-info">Table <code>tblsahdevcli_module_logs</code> is not present yet. Save module settings or re-run module activation to create it.</div>
            <?php else: ?>
            <table class="table table-striped table-bordered" style="background: var(--sdv-bg-surface, #fff);">
                <thead>
                    <tr>
                        <th width="70">ID</th>
                        <th width="110">Level</th>
                        <th width="200">Source</th>
                        <th width="120">Ticket</th>
                        <th>Message</th>
                        <th width="160">Time</th>
                        <th width="90"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($logs === null || $logs->isEmpty()): ?>
                        <tr><td colspan="7" class="text-center text-muted py-4">No module log entries yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($logs as $log): ?>
                            <?php
                            $isPayload = ($log->source === 'client_chat_payload');
                            $levelClass = ($log->level === 'error') ? 'label-danger' : (($isPayload) ? 'label-info' : 'label-warning');
                            $levelLabel = $isPayload ? 'debug (payload)' : ($log->level ?? '');
                            ?>
                            <tr>
                                <td><?php echo (int) $log->id; ?></td>
                                <td><span class="label <?php echo $levelClass; ?>" <?php echo $isPayload ? 'style="background: #6366f1;color: #fff;"' : ''; ?>><?php echo htmlspecialchars($levelLabel); ?></span></td>
                                <td style="word-break:break-all;"><?php echo htmlspecialchars($log->source ?? ''); ?></td>
                                <td>
                                    <?php if (!empty($log->ticket_id)): ?>
                                        <a href="supporttickets.php?action=view&id=<?php echo (int) $log->ticket_id; ?>" target="_blank">#<?php echo htmlspecialchars($log->ticket_mask ?? $log->ticket_id); ?></a>
                                    <?php else: ?>
                                        <span class="text-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td style="word-break:break-word; white-space:pre-wrap; font-family:monospace; font-size:11px;">
                                    <?php if ($isPayload): ?>
                                        <div style="margin-bottom:6px; display:flex; justify-content:space-between; align-items:center;">
                                            <span style="font-weight:600; color: #4f46e5; font-size:11.5px;"><i class="fas fa-microchip"></i> Full LLM Dispatched Payload</span>
                                            <button type="button" class="btn btn-xs btn-default" onclick="navigator.clipboard.writeText(this.parentNode.nextElementSibling.textContent).then(function(){alert('Payload JSON copied to clipboard!');});"><i class="fas fa-copy"></i> Copy JSON</button>
                                        </div>
                                        <div style="max-height:300px; overflow-y:auto; background: var(--sdv-bg-nested, #f8fafc); border: 1px solid var(--sdv-border, #e2e8f0); border-radius:4px; padding:8px;"><?php echo htmlspecialchars($log->message ?? ''); ?></div>
                                    <?php else: ?>
                                        <?php echo htmlspecialchars($log->message ?? ''); ?>
                                    <?php endif; ?>
                                </td>
                                <td class="text-muted" style="font-size:11px;"><?php echo htmlspecialchars((string) ($log->created_at ?? '')); ?></td>
                                <td>
                                    <form method="post" action="<?php echo $actionUrl; ?>" style="display:inline;">
                                        <?php echo $csrfToken; ?>
                                        <input type="hidden" name="module_log_action" value="delete_single">
                                        <input type="hidden" name="log_id" value="<?php echo (int) $log->id; ?>">
                                        <button type="submit" class="btn btn-xs btn-default" onclick="return confirm('Delete this row?');"><i class="fas fa-trash text-danger"></i></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Canned Responses Manager View
     *
     * @return string
     */
    public function canned_responses()
    {
        $successMessage = '';
        $errorMessage = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            check_token("WHMCS.admin.default");

            $action = $_POST['canned_action'] ?? '';

            if ($action === 'create' || $action === 'update') {
                $id = (int) ($_POST['canned_id'] ?? 0);
                $title = trim($_POST['title'] ?? '');
                $templateText = trim($_POST['template_text'] ?? '');
                $category = trim($_POST['category'] ?? '');
                $tags = trim($_POST['tags'] ?? '');
                $adminId = $_SESSION['adminid'] ?? 1;

                if (empty($title) || empty($templateText)) {
                    $errorMessage = "Title and Template text are required.";
                } else {
                    $data = [
                        'title' => $title,
                        'template_text' => $templateText,
                        'category' => $category,
                        'tags' => $tags,
                        'updated_at' => \Carbon\Carbon::now(),
                    ];

                    if ($action === 'create') {
                        $data['admin_id'] = $adminId;
                        $data['created_at'] = \Carbon\Carbon::now();
                        Capsule::table('tblsahdevcli_canned_responses')->insert($data);
                        $successMessage = "Canned response created successfully.";
                    } else {
                        Capsule::table('tblsahdevcli_canned_responses')->where('id', $id)->update($data);
                        $successMessage = "Canned response updated successfully.";
                    }
                }
            } elseif ($action === 'delete') {
                $id = (int) $_POST['canned_id'];
                Capsule::table('tblsahdevcli_canned_responses')->where('id', $id)->delete();
                $successMessage = "Canned response deleted.";
            }
        }

        $responses = Capsule::table('tblsahdevcli_canned_responses')
            ->orderBy('id', 'desc')
            ->get();

        $csrfToken = generate_token("form");
        $actionUrl = htmlspecialchars($this->moduleVars['modulelink']) . '&action=canned_responses';
        $settingsUrl = htmlspecialchars($this->moduleVars['modulelink']);

        ob_start();
        ?>
        <style>
            .canned-card { border: 1px solid var(--sdv-border, #ddd); border-radius: 6px; padding: 15px; margin-bottom: 15px; background: var(--sdv-bg-nested, #fafafa); }
            .canned-header { margin-bottom: 15px; border-bottom: 1px solid var(--sdv-border, #eee); padding-bottom: 10px; }
        </style>
        <?php echo $this->getNavigationMarkup('canned_responses'); ?>
        <div class="sahdev-page-container">

            <h2 style="margin-bottom:10px;">💾 Canned Responses Manager</h2>
            <p class="text-muted" style="margin-bottom:25px;">Manage AI-generated or manual canned response templates. These are immediately searchable in the ticket view panel.</p>

            <?php if (!empty($successMessage)): ?>
                <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($successMessage); ?></div>
            <?php endif; ?>
            <?php if (!empty($errorMessage)): ?>
                <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($errorMessage); ?></div>
            <?php endif; ?>

            <!-- Add New Form -->
            <div class="canned-card" style="border-left: 4px solid #f0ad4e; background: #fffdfa;">
                <div class="canned-header">
                    <h4 style="margin:0;"><i class="fas fa-plus-circle"></i> Add New Response</h4>
                </div>
                <form method="post" action="<?php echo $actionUrl; ?>">
                    <?php echo $csrfToken; ?>
                    <input type="hidden" name="canned_action" value="create">
                    
                    <div class="row">
                        <div class="col-md-4">
                            <div class="form-group mb-2">
                                <label>Title</label>
                                <input type="text" name="title" class="form-control" placeholder="e.g. Server Restart Instructions" required>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-group mb-2">
                                <label>Category</label>
                                <input type="text" name="category" class="form-control" placeholder="e.g. Sales, Technical, Billing">
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-group mb-2">
                                <label>Tags (Comma separated)</label>
                                <input type="text" name="tags" class="form-control" placeholder="e.g. restart, down, emergency">
                            </div>
                        </div>
                    </div>
                    <div class="form-group mb-2">
                        <label>Template Text / HTML</label>
                        <textarea name="template_text" class="form-control" rows="5" placeholder="Insert your generalized response here... HTML is allowed." required></textarea>
                    </div>
                    <div style="text-align: right;">
                        <button type="submit" class="btn btn-sm btn-warning"><i class="fas fa-save"></i> Save Template</button>
                    </div>
                </form>
            </div>

            <hr style="margin:30px 0;">
            <h4 style="margin-bottom:15px;">Existing Responses</h4>

            <?php foreach ($responses as $r): ?>
                <div class="canned-card">
                    <form method="post" action="<?php echo $actionUrl; ?>">
                        <?php echo $csrfToken; ?>
                        <input type="hidden" name="canned_id" value="<?php echo $r->id; ?>">
                        
                        <div class="row">
                            <div class="col-md-4">
                                <div class="form-group mb-2">
                                    <label>Title</label>
                                    <input type="text" name="title" class="form-control" value="<?php echo \SahdevCloud\Lib\DisplayText::label($r->title); ?>" required>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-group mb-2">
                                    <label>Category</label>
                                    <input type="text" name="category" class="form-control" value="<?php echo htmlspecialchars($r->category ?? ''); ?>">
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-group mb-2">
                                    <label>Tags (Comma separated)</label>
                                    <input type="text" name="tags" class="form-control" value="<?php echo htmlspecialchars($r->tags ?? ''); ?>">
                                </div>
                            </div>
                        </div>
                        <div class="form-group mb-2">
                            <label>Template Text / HTML</label>
                            <textarea name="template_text" class="form-control" rows="5" required><?php echo htmlspecialchars($r->template_text); ?></textarea>
                        </div>
                        
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 15px;">
                            <button type="submit" name="canned_action" value="delete" class="btn btn-sm btn-danger" onclick="return confirm('Delete this canned response?');"><i class="fas fa-trash"></i> Delete</button>
                            <button type="submit" name="canned_action" value="update" class="btn btn-sm btn-primary"><i class="fas fa-save"></i> Save Changes</button>
                        </div>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Dashboard view for AI Performance Analytics (Feature 8).
     *
     * @return string
     */
    public function analytics()
    {
        $adminId = (int) ($_SESSION['adminid'] ?? 0);
        $settings = Capsule::table('tblsahdevcli_settings')->first();
        if ($adminId > 0 && !\SahdevCloud\Lib\AdminPreferences::featureEnabled(
            \SahdevCloud\Lib\AdminPreferences::FEATURE_ANALYTICS, $adminId, $settings
        )) {
            return $this->getNavigationMarkup('analytics')
                . '<div class="sahdev-page-container"><div class="alert alert-warning">You have disabled Analytics for your account under <a href="'
                . htmlspecialchars($this->moduleVars['modulelink']) . '&action=my_preferences">My Preferences</a>.</div></div>';
        }

        // ── Schema migrations ──────────────────────────────────────────────────
        foreach (['avg_handle_minutes' => 'integer', 'autopilot_draft_mode' => 'boolean'] as $col => $type) {
            try {
                Capsule::table('tblsahdevcli_settings')->select($col)->first();
            } catch (\Exception $e) {
                try {
                    Capsule::schema()->table('tblsahdevcli_settings', function ($t) use ($col, $type) {
                        if ($type === 'boolean') $t->boolean($col)->default(0);
                        else $t->integer($col)->default(8)->nullable();
                    });
                } catch (\Throwable $ex) {}
            }
        }

        $actionUrl  = htmlspecialchars($this->moduleVars['modulelink']) . '&action=analytics';

        // ── Handle settings save ───────────────────────────────────────────────
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['roi_save'])) {
            check_token('WHMCS.admin.default');
            $newMin = max(1, min(120, (int) ($_POST['avg_handle_minutes'] ?? 8)));
            Capsule::table('tblsahdevcli_settings')->where('id', 1)->update([
                'avg_handle_minutes' => $newMin,
                'updated_at'         => \Carbon\Carbon::now(),
            ]);
            header('Location: ' . $actionUrl);
            exit;
        }

        $settings     = Capsule::table('tblsahdevcli_settings')->first();
        $avgHandleMin = max(1, (int) ($settings->avg_handle_minutes ?? 8));

        // ── AIController analytics ─────────────────────────────────────────────
        if (!class_exists('\SahdevCloud\Lib\AIController')) {
            require_once dirname(__DIR__) . '/lib/AIController.php';
        }
        $aiController  = new \SahdevCloud\Lib\AIController(0, $_SESSION['adminid'] ?? 1);
        $analytics     = $aiController->getAnalyticsData();
        $analyticsData = $analytics['data'] ?? [];

        $totalActions  = $analyticsData['total_actions'] ?? 0;
        $totalTokens   = $analyticsData['total_tokens']  ?? 0;
        $avgExecMs     = $analyticsData['avg_exec_time_ms'] ?? 0;
        $actionsByType = $analyticsData['action_breakdown'] ?? [];
        $scores        = $analyticsData['quality'] ?? [];
        $roiOld        = $analyticsData['roi'] ?? ['time_saved_string' => '0h 0m', 'estimated_cost_usd' => 0.00];
        $toolsNorm     = $analyticsData['tools_normalization'] ?? [];

        // ── Token & Cost: source of truth is tblsahdevcli_audit_trail ──────────────
        $nowTs = \Carbon\Carbon::now();
        $week  = $nowTs->copy()->subDays(7); // kept for time-saved KPI sub-stat only

        // ── Period filter ───────────────────────────────────────────────────────
        $validPeriods = ['day' => '1 Day', 'week' => '1 Week', 'month' => '1 Month', 'year' => '1 Year', 'lifetime' => 'Lifetime'];
        $selectedPeriod = in_array($_GET['period'] ?? '', array_keys($validPeriods)) ? $_GET['period'] : 'lifetime';
        if ($selectedPeriod === 'day') {
            $since = $nowTs->copy()->subDay()->startOfDay();
        } elseif ($selectedPeriod === 'week') {
            $since = $nowTs->copy()->subDays(7)->startOfDay();
        } elseif ($selectedPeriod === 'month') {
            $since = $nowTs->copy()->subDays(30)->startOfDay();
        } elseif ($selectedPeriod === 'year') {
            $since = $nowTs->copy()->subDays(365)->startOfDay();
        } else {
            $since = null; // lifetime = no date filter
        }
        $periodLabel = $validPeriods[$selectedPeriod];

        // Build provider cost-rate map: provider_type => avg_cost_per_1m_tokens
        $providerCostMap = []; // e.g. ['google' => 1.25, 'lmstudio' => 0.0]
        $providerNameMap = []; // e.g. ['google' => 'My Gemini Provider']
        foreach (Capsule::table('tblsahdevcli_providers')->where('is_active', 1)->get() as $p) {
            $pt = strtolower(trim($p->provider_type));
            $rate = (float) (($p->cost_input_1m + $p->cost_output_1m) / 2);
            if (!isset($providerCostMap[$pt]) || $rate > $providerCostMap[$pt]) {
                $providerCostMap[$pt] = $rate;
                $providerNameMap[$pt] = $p->name;
            }
        }
        // Keyword → type resolver for getName() strings
        $resolveType = function ($name) {
            $n = strtolower((string)$name);
            if (strpos($n, 'google') !== false || strpos($n, 'gemini') !== false) return 'google';
            if (strpos($n, 'lm studio') !== false || strpos($n, 'lmstudio') !== false) return 'lmstudio';
            if (strpos($n, 'replicate') !== false) return 'replicate';
            return $n; // fallback: use as-is
        };

        // Aggregate audit_trail for the selected period
        $auditQ = Capsule::table('tblsahdevcli_audit_trail')
            ->whereNotNull('tokens_used')->where('tokens_used', '>', 0);
        if ($since) $auditQ->where('created_at', '>=', $since);
        $auditByProvider = (clone $auditQ)
            ->selectRaw('provider_used, SUM(tokens_used) as tokens, COUNT(*) as calls')
            ->groupBy('provider_used')->get();
        $auditPeriod = (clone $auditQ)
            ->selectRaw('SUM(tokens_used) as tokens, COUNT(*) as calls')->first();

        // Autopilot tokens for the period
        $apQ = Capsule::table('tblsahdevcli_autopilot_log')
            ->whereNotNull('tokens_used')->where('tokens_used', '>', 0);
        if ($since) $apQ->where('created_at', '>=', $since);
        $apPeriod = (clone $apQ)->selectRaw('SUM(tokens_used) as tokens, COUNT(*) as calls')->first();

        // Autopilot replied/drafted for the period (time-saved calc)
        $apRepliesQ = Capsule::table('tblsahdevcli_autopilot_log')->whereIn('ai_decision', ['replied', 'drafted']);
        if ($since) $apRepliesQ->where('created_at', '>=', $since);
        $apRepliesPeriod = (clone $apRepliesQ)->count();
        // Also need all-time replied count for the Autopilot Processed card sub-stat
        $apRepliesAll  = Capsule::table('tblsahdevcli_autopilot_log')->whereIn('ai_decision', ['replied', 'drafted'])->count();

        // Unique tickets touched in the period
        $atQ = Capsule::table('tblsahdevcli_audit_trail')->whereNotNull('ticket_id');
        if ($since) $atQ->where('created_at', '>=', $since);
        $logsTicketsPeriod = (clone $atQ)->distinct()->pluck('ticket_id')->toArray();

        $apTQ = Capsule::table('tblsahdevcli_autopilot_log');
        if ($since) $apTQ->where('created_at', '>=', $since);
        $apTicketsPeriod = (clone $apTQ)->distinct()->pluck('ticket_id')->toArray();
        $ticketsPeriod = count(array_unique(array_merge($logsTicketsPeriod, $apTicketsPeriod)));

        // Autopilot all processing runs for the period
        $apProcQ = Capsule::table('tblsahdevcli_autopilot_log');
        if ($since) $apProcQ->where('created_at', '>=', $since);
        $apProcessedPeriod = (clone $apProcQ)->count();


        // Build provider rows + period totals
        $totalTokensAll  = 0;
        $totalCallsAll   = 0;
        $totalCostAll    = 0.0;
        $providerRows    = [];

        foreach ($auditByProvider as $row) {
            $tok   = (int) $row->tokens;
            $calls = (int) $row->calls;
            $totalTokensAll += $tok;
            $totalCallsAll  += $calls;
            $type      = $resolveType($row->provider_used);
            $rate      = $providerCostMap[$type] ?? 0.0;
            $cost      = round($tok / 1_000_000 * $rate, 6);
            $totalCostAll += $cost;
            $providerRows[] = [
                'name'   => htmlspecialchars($row->provider_used),
                'type'   => $type,
                'tokens' => $tok,
                'calls'  => $calls,
                'rate'   => $rate,
                'cost'   => $cost,
            ];
        }
        $totalTokensAll += (int) ($apPeriod->tokens ?? 0);
        $totalCallsAll  += (int) ($apPeriod->calls ?? 0);

        // Period cost via direct per-provider query
        $totalCostPeriod = $totalCostAll; // audit rows already filtered to period
        // Add autopilot tokens cost (estimate via blended rate)
        if ($totalTokensAll > 0) {
            $apBlendedRate = $totalTokensAll > 0 ? ($totalCostAll / max(1, $totalTokensAll - (int)($apPeriod->tokens ?? 0))) : 0;
            $totalCostPeriod += round((int)($apPeriod->tokens ?? 0) / 1_000_000 * $apBlendedRate, 6);
        }
        $totalCostAll   = $totalCostPeriod; // rename to single variable for display
        $totalTokensWeek = (int)(($auditPeriod->tokens ?? 0) + ($apPeriod->tokens ?? 0)); // period tokens

        $timeSavedAllH = round(($apRepliesPeriod * $avgHandleMin) / 60, 1);
        // "Replied" sub-stat: keep all-time replied for context on the Autopilot card

        // 30-day daily chart — use audit_trail as source of truth
        $dailyData = [];
        for ($d = 29; $d >= 0; $d--) {
            $dayStart = $nowTs->copy()->subDays($d)->startOfDay();
            $dayEnd   = $nowTs->copy()->subDays($d)->endOfDay();
            $tok  = (int) Capsule::table('tblsahdevcli_audit_trail')->whereBetween('created_at', [$dayStart, $dayEnd])->sum('tokens_used');
            $tok += (int) Capsule::table('tblsahdevcli_autopilot_log')->whereBetween('created_at', [$dayStart, $dayEnd])->sum('tokens_used');
            $dailyData[] = ['label' => $dayStart->format('d'), 'tokens' => $tok, 'date' => $dayStart->format('d M')];
        }
        $maxDayTokens = max(1, max(array_column($dailyData, 'tokens')));

        ob_start();
        ?>
        <?php echo $this->getNavigationMarkup('analytics'); ?>
        <div class="sahdev-page-container">
        <style>
        .sad-card{background: var(--sdv-bg-surface, #fff);border-radius:12px;box-shadow:0 2px 14px rgba(0,0,0,.07);padding:24px 28px;margin-bottom:22px;border: 1px solid #f0f2f7}
        .sad-section{font-size:1rem;font-weight:700;color: #1a2035;margin-bottom:16px;display:flex;align-items:center;gap:10px}
        .sad-kpi-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(185px,1fr));gap:16px;margin-bottom:24px}
        .sad-kpi{border-radius:12px;padding:20px 18px;position:relative;overflow:hidden;border: 1px solid transparent}
        .sad-kpi .kpi-val{font-size:2rem;font-weight:800;line-height:1;margin:6px 0 2px}
        .sad-kpi .kpi-lbl{font-size:.72rem;font-weight:600;text-transform:uppercase;letter-spacing:.06em;opacity:.75}
        .sad-kpi .kpi-sub{font-size:.7rem;opacity:.55;margin-top:2px}
        .sad-kpi .kpi-icon{position:absolute;right:14px;top:14px;font-size:1.6rem;opacity:.13}
        /* Color themes */
        .kpi-blue{background: linear-gradient(135deg,#e8f0fe,var(--sdv-bg-surface, #fff));border-color: #c5d8ff}.kpi-blue .kpi-val{color: #1a56db}
        .kpi-purple{background: linear-gradient(135deg,#f5f0ff,var(--sdv-bg-surface, #fff));border-color: #d4c5ff}.kpi-purple .kpi-val{color: #7c3aed}
        .kpi-green{background: linear-gradient(135deg,#e9fdf4,var(--sdv-bg-surface, #fff));border-color: #b6f0cf}.kpi-green .kpi-val{color: #059669}
        .kpi-teal{background: linear-gradient(135deg,#e0fafb,var(--sdv-bg-surface, #fff));border-color: #9aeaef}.kpi-teal .kpi-val{color: #0891b2}
        .kpi-amber{background: linear-gradient(135deg,#fffbeb,var(--sdv-bg-surface, #fff));border-color: #fde68a}.kpi-amber .kpi-val{color: #d97706}
        .kpi-red{background: linear-gradient(135deg,#fef2f2,var(--sdv-bg-surface, #fff));border-color: #fecaca}.kpi-red .kpi-val{color: #dc2626}
        .kpi-indigo{background: linear-gradient(135deg,#eef2ff,var(--sdv-bg-surface, #fff));border-color: #c7d2fe}.kpi-indigo .kpi-val{color: #4f46e5}
        .kpi-slate{background: linear-gradient(135deg,var(--sdv-bg-nested, #f8fafc),var(--sdv-bg-surface, #fff));border-color: var(--sdv-border, #e2e8f0)}.kpi-slate .kpi-val{color: var(--sdv-text-muted, #475569)}
        /* bar chart */
        .sad-bar-chart{display:flex;align-items:flex-end;gap:3px;height:100px;margin-top:10px;padding:0 4px}
        .sad-bar-wrap{flex:1;display:flex;flex-direction:column;align-items:center;gap:2px;min-width:0}
        .sad-bar{width:100%;background: linear-gradient(180deg,#3b82f6,#93c5fd);border-radius:3px 3px 0 0;min-height:2px;transition:height .3s}
        .sad-bar-lbl{font-size:.55rem;color: var(--sdv-text-muted, #94a3b8);white-space:nowrap}
        /* pills */
        .sad-pill{display:inline-block;padding:5px 12px;border-radius:999px;font-size:.8rem;font-weight:600}
        /* progress bar */
        .sad-prog-row{margin-bottom:12px}
        .sad-prog-header{display:flex;justify-content:space-between;font-size:.82rem;font-weight:600;margin-bottom:4px}
        .sad-prog-track{background: var(--sdv-bg-nested, #e2e8f0);height:10px;border-radius:5px;overflow:hidden}
        .sad-prog-fill{height:100%;border-radius:5px}
        /* tag grid */
        .sad-tag-grid{display:flex;gap:10px;flex-wrap:wrap}
        /* table */
        .sad-table th{font-size:.75rem;color: var(--sdv-text-muted, #64748b);border: none;background: var(--sdv-bg-nested, #f8fafc);font-weight:600;text-transform:uppercase;letter-spacing:.04em}
        .sad-table td{font-size:.85rem;vertical-align:middle}
        /* tabs */
        .sad-tabs{display:flex;gap:6px;margin-bottom:20px;flex-wrap:wrap}
        .sad-tab{padding:6px 16px;border-radius:99px;font-size:.82rem;font-weight:600;cursor:pointer;border: 1.5px solid var(--sdv-border, #e2e8f0);background: var(--sdv-bg-nested, #f8fafc);color: var(--sdv-text-muted, #475569);transition:all .15s}
        .sad-tab.active{background: #3b82f6;color: #fff;border-color: #3b82f6}
        /* settings form */
        .sad-settings-row{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
        .sad-badge{display:inline-block;padding:2px 8px;border-radius:99px;font-size:.68rem;font-weight:700;letter-spacing:.04em}
        .badge-live{background: #dcfce7;color: #16a34a}
        .badge-draft{background: #fef9c3;color: #ca8a04}
        .badge-skip{background: var(--sdv-bg-nested, #f1f5f9);color: var(--sdv-text-muted, #64748b)}
        @media(max-width:700px){.sad-kpi-grid{grid-template-columns:1fr 1fr}}
        </style>

        <h2 style="margin-bottom:4px">📊 AI Performance &amp; ROI Analytics</h2>
        <p class="text-muted" style="margin-bottom:22px;font-size:.9rem">Unified view of AI performance, token spend, cost, and time saved.</p>

        <!-- ── Period Selector (AJAX) ── -->
        <?php
        // Route through the sahdev_act=ajax_handler bypass so WHMCS does NOT wrap the output in admin page HTML
        $ajaxUrl = htmlspecialchars($this->moduleVars['modulelink']) . '&sahdev_act=ajax_handler&action=get_analytics_period';
        ?>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:20px">
            <span style="font-size:.8rem;color: var(--sdv-text-muted, #64748b);font-weight:600;margin-right:4px">Period:</span>
            <?php
            $validPeriods = ['day' => '1 Day', 'week' => '1 Week', 'month' => '1 Month', 'year' => '1 Year', 'lifetime' => 'Lifetime'];
            foreach ($validPeriods as $pk => $pl):
            ?>
            <button class="sad-period-btn" data-period="<?= $pk ?>"
               style="padding:5px 16px;border-radius:99px;font-size:.8rem;font-weight:600;cursor:pointer;border: 1.5px solid var(--sdv-border, #e2e8f0);background: var(--sdv-bg-nested, #f8fafc);color: var(--sdv-text-muted, #475569);transition:all .15s" id="sadbtn-<?= $pk ?>">
                <?= $pl ?>
            </button>
            <?php endforeach; ?>
            <span id="sad-period-loading" style="display:none;font-size:.8rem;color: #3b82f6"><i class="fas fa-circle-notch fa-spin"></i></span>
        </div>

        <!-- ── KPI Stat Grid ── -->
        <div class="sad-kpi-grid">
            <div class="sad-kpi kpi-blue">
                <i class="fas fa-bolt kpi-icon"></i>
                <div class="kpi-lbl">Total AI Actions</div>
                <div class="kpi-val" id="sad-k-actions"><?= number_format($totalActions) ?></div>
                <div class="kpi-sub">All time (audit trail)</div>
            </div>
            <div class="sad-kpi kpi-purple">
                <i class="fas fa-coins kpi-icon"></i>
                <div class="kpi-lbl">Tokens Used</div>
                <div class="kpi-val" id="sad-k-tokens">—</div>
                <div class="kpi-sub" id="sad-k-tokens-sub">Loading…</div>
            </div>
            <div class="sad-kpi kpi-red">
                <i class="fas fa-dollar-sign kpi-icon"></i>
                <div class="kpi-lbl">Estimated Cost</div>
                <div class="kpi-val" id="sad-k-cost">—</div>
                <div class="kpi-sub" id="sad-k-cost-sub">Loading…</div>
            </div>
            <div class="sad-kpi kpi-teal">
                <i class="fas fa-tachometer-alt kpi-icon"></i>
                <div class="kpi-lbl">Avg Generation</div>
                <div class="kpi-val"><?= number_format($avgExecMs) ?> <small style="font-size:.9rem">ms</small></div>
                <div class="kpi-sub">Per AI call · All time</div>
            </div>
            <div class="sad-kpi kpi-indigo">
                <i class="fas fa-ticket-alt kpi-icon"></i>
                <div class="kpi-lbl">Tickets Handled</div>
                <div class="kpi-val" id="sad-k-tickets">—</div>
                <div class="kpi-sub" id="sad-k-tickets-sub">Loading…</div>
            </div>
            <div class="sad-kpi kpi-amber">
                <i class="fas fa-robot kpi-icon"></i>
                <div class="kpi-lbl">Autopilot Processed</div>
                <div class="kpi-val" id="sad-k-ap">—</div>
                <div class="kpi-sub" id="sad-k-ap-sub">Loading…</div>
            </div>
            <div class="sad-kpi kpi-green">
                <i class="fas fa-clock kpi-icon"></i>
                <div class="kpi-lbl">Time Saved</div>
                <div class="kpi-val" id="sad-k-time">—</div>
                <div class="kpi-sub" id="sad-k-time-sub">Loading…</div>
            </div>
            <div class="sad-kpi kpi-slate">
                <i class="fas fa-hourglass-half kpi-icon"></i>
                <div class="kpi-lbl">ROI Time Saved</div>
                <div class="kpi-val"><?= htmlspecialchars($roiOld['time_saved_string'] ?? '—') ?></div>
                <div class="kpi-sub">From quality scorer data</div>
            </div>
        </div>

        <script>
        (function(){
            var ajaxUrl = <?= json_encode($ajaxUrl) ?>;
            var activePeriod = 'lifetime';

            function setActive(period) {
                document.querySelectorAll('.sad-period-btn').forEach(function(btn) {
                    var isActive = btn.dataset.period === period;
                    btn.style.background = isActive ? '#3b82f6' : '#f8fafc';
                    btn.style.color      = isActive ? '#fff'    : '#475569';
                    btn.style.borderColor= isActive ? '#3b82f6' : '#e2e8f0';
                });
            }

            function fmt(n) { return Number(n).toLocaleString(); }

            function loadPeriod(period) {
                activePeriod = period;
                setActive(period);
                document.getElementById('sad-period-loading').style.display = 'inline';

                fetch(ajaxUrl + '&period=' + period, {credentials:'same-origin'})
                    .then(function(r){ return r.json(); })
                    .then(function(d) {
                        document.getElementById('sad-period-loading').style.display = 'none';
                        if (!d || d.error) { console.error('Analytics data error', d); return; }
                        var lbl = d.period_label;
                        function up(id, val) {
                            var el = document.getElementById(id);
                            if (!el) return;
                            el.style.opacity = '0';
                            el.textContent = val;
                            el.style.transition = 'opacity .25s';
                            el.style.opacity = '1';
                        }
                        up('sad-k-tokens',      fmt(d.tokens));
                        up('sad-k-tokens-sub',  lbl);
                        up('sad-k-cost',        '$' + Number(d.cost).toFixed(4));
                        up('sad-k-cost-sub',    lbl);
                        up('sad-k-tickets',     fmt(d.tickets));
                        up('sad-k-tickets-sub', lbl);
                        up('sad-k-ap',          fmt(d.ap_processed));
                        up('sad-k-ap-sub',      lbl + ' · ' + fmt(d.ap_replied) + ' replied/drafted');
                        up('sad-k-time',        d.time_saved + 'h');
                        up('sad-k-time-sub',    lbl + ' · ' + d.avg_handle_min + 'min/ticket avg');
                    })
                    .catch(function(e){
                        document.getElementById('sad-period-loading').style.display = 'none';
                        console.error('Fetch error', e);
                    });
            }

            document.querySelectorAll('.sad-period-btn').forEach(function(btn){
                btn.addEventListener('click', function(){ loadPeriod(this.dataset.period); });
            });

            // Load lifetime on page init
            loadPeriod('lifetime');
        })();
        </script>

        <!-- ── 30-Day Token Trend (SVG area chart) ── -->
        <div class="sad-card">
            <div class="sad-section"><i class="fas fa-chart-area" style="color: #3b82f6"></i> 30-Day Token Usage Trend</div>
            <?php
            $svgW = 900; $svgH = 130; $padL = 8; $padR = 8; $padT = 10; $padB = 26;
            $iW   = $svgW - $padL - $padR;
            $iH   = $svgH - $padT - $padB;
            $pts  = array_values($dailyData);
            $n    = count($pts);
            $coords = [];
            for ($i = 0; $i < $n; $i++) {
                $x = $padL + ($n > 1 ? $i / ($n - 1) : 0) * $iW;
                $y = $padT + $iH - ($maxDayTokens > 0 ? ($pts[$i]['tokens'] / $maxDayTokens) * $iH : 0);
                $coords[] = [$x, $y];
            }
            $polyline = implode(' ', array_map(function($c) { return round($c[0],1).','.round($c[1],1); }, $coords));
            $svgBottom = $padT + $iH;
            $area = 'M ' . $coords[0][0] . ',' . $coords[0][1];
            foreach (array_slice($coords, 1) as $c) $area .= ' L ' . $c[0] . ',' . $c[1];
            $area .= ' L ' . $coords[$n-1][0] . ',' . $svgBottom . ' L ' . $coords[0][0] . ',' . $svgBottom . ' Z';
            ?>
            <div style="position:relative;width:100%;overflow:hidden">
            <svg viewBox="0 0 <?= $svgW ?> <?= $svgH ?>" preserveAspectRatio="none"
                 style="width:100%;height:140px;display:block" id="sadTokenChart">
                <defs>
                    <linearGradient id="sadGrad" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%"   stop-color="#3b82f6" stop-opacity="0.35"/>
                        <stop offset="100%" stop-color="#3b82f6" stop-opacity="0.03"/>
                    </linearGradient>
                </defs>
                <?php for ($g = 0; $g <= 4; $g++): $gy = $padT + ($g/4)*$iH; ?>
                <line x1="<?= $padL ?>" y1="<?= round($gy,1) ?>" x2="<?= $svgW-$padR ?>" y2="<?= round($gy,1) ?>"
                      stroke="#e2e8f0" stroke-width="1"/>
                <?php endfor; ?>
                <path d="<?= $area ?>" fill="url(#sadGrad)"/>
                <polyline points="<?= $polyline ?>" fill="none" stroke="#3b82f6" stroke-width="2" stroke-linejoin="round"/>
                <?php foreach ($coords as $i => $c):
                    if ($i % 5 !== 0 && $i !== $n-1) continue; ?>
                <text x="<?= round($c[0],1) ?>" y="<?= $svgH - 4 ?>" text-anchor="middle"
                      font-size="7" fill="#94a3b8"><?= htmlspecialchars($pts[$i]['label']) ?></text>
                <?php endforeach; ?>
                <?php foreach ($coords as $i => $c):
                    if ($pts[$i]['tokens'] <= 0) continue; ?>
                <circle cx="<?= round($c[0],1) ?>" cy="<?= round($c[1],1) ?>" r="3"
                        fill="#3b82f6" opacity="0.6" style="cursor:pointer">
                    <title><?= htmlspecialchars($pts[$i]['date']) ?>: <?= number_format($pts[$i]['tokens']) ?> tokens</title>
                </circle>
                <?php endforeach; ?>
            </svg>
            </div>
            <div style="font-size:.72rem;color: var(--sdv-text-muted, #94a3b8);margin-top:4px;text-align:right">Last 30 days &middot; Hover dots for daily totals</div>
        </div>

        <!-- ── AI Action Breakdown ── -->
        <div class="sad-card">
            <div class="sad-section"><i class="fas fa-layer-group" style="color: #7c3aed"></i> AI Action Breakdown</div>
            <div class="sad-tag-grid">
                <?php if (empty($actionsByType)): ?>
                    <span class="text-muted" style="font-size:.88rem">No actions recorded yet.<br>Generate an AI response to see data here.</span>
                <?php else: ?>
                    <?php
                    $palette = ['#3b82f6','#7c3aed','#059669','#d97706','#dc2626','#0891b2','#db2777','#65a30d'];
                    $i = 0;
                    foreach ($actionsByType as $type => $count):
                        $col = $palette[$i++ % count($palette)];
                    ?>
                    <span class="sad-pill" style="background:<?= $col ?>18;color:<?= $col ?>;border: 1px solid <?= $col ?>44">
                        <?= ucwords(str_replace('_', ' ', $type)) ?>: <strong><?= number_format($count) ?></strong>
                    </span>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- ── Quality Metrics + Tool Evidence Side-by-Side ── -->
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;" class="sad-two-col">
            <div class="sad-card" style="margin-bottom:0">
                <div class="sad-section"><i class="fas fa-star-half-alt" style="color: #d97706"></i> Quality Scores</div>
                <?php
                $metricsToGraph = ['overall','clarity','tone','completeness','ai_avg','manual_avg'];
                $labels = ['overall'=>'Overall','clarity'=>'Clarity','tone'=>'Tone','completeness'=>'Completeness','ai_avg'=>'AI Replies Avg','manual_avg'=>'Human Replies Avg'];
                $hasMetrics = false;
                foreach ($metricsToGraph as $mk):
                    if (!isset($scores[$mk]) || $scores[$mk] <= 0) continue;
                    $hasMetrics = true;
                    $val = $scores[$mk];
                    $pct = ($val / 10) * 100;
                    $fillCol = $pct >= 80 ? '#22c55e' : ($pct >= 60 ? '#f59e0b' : '#ef4444');
                ?>
                <div class="sad-prog-row">
                    <div class="sad-prog-header">
                        <span><?= $labels[$mk] ?></span>
                        <span><?= number_format($val, 1) ?>/10</span>
                    </div>
                    <div class="sad-prog-track">
                        <div class="sad-prog-fill" style="width:<?= $pct ?>%;background:<?= $fillCol ?>"></div>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php if (!$hasMetrics): ?>
                    <span class="text-muted" style="font-size:.85rem">No quality scores recorded yet. Have users rate AI responses to see data.</span>
                <?php endif; ?>
            </div>

            <div class="sad-card" style="margin-bottom:0">
                <div class="sad-section"><i class="fas fa-tools" style="color: #0891b2"></i> Tools Evidence Quality</div>
                <div class="sad-tag-grid">
                    <?php
                    $toolPills = [
                        ['Total Runs', $toolsNorm['total_tool_runs'] ?? 0, '#f8fafc', '#334155'],
                        ['Readable Extracted', $toolsNorm['normalized_runs'] ?? 0, '#e0fafb', '#0891b2'],
                        ['Raw Fallback', $toolsNorm['raw_fallback_runs'] ?? 0, '#fff7ed', '#d97706'],
                        ['Extraction Errors', $toolsNorm['normalization_errors'] ?? 0, '#fef2f2', '#dc2626'],
                    ];
                    foreach ($toolPills as [$label, $val, $bg, $col]): ?>
                    <span class="sad-pill" style="background:<?= $bg ?>;color:<?= $col ?>;border: 1px solid <?= $col ?>30">
                        <?= $label ?>: <strong><?= number_format((int) $val) ?></strong>
                    </span>
                    <?php endforeach; ?>
                </div>

                <hr style="margin:16px 0">
                <div class="sad-section" style="margin-bottom:12px"><i class="fas fa-robot" style="color: #7c3aed"></i> Autopilot Outcome Split</div>
                <?php
                $apSplit = Capsule::table('tblsahdevcli_autopilot_log')
                    ->selectRaw('ai_decision, COUNT(*) as cnt')
                    ->groupBy('ai_decision')->get();
                $splitMap = [];
                foreach ($apSplit as $s) $splitMap[$s->ai_decision] = $s->cnt;
                $splitTotal = max(1, array_sum($splitMap));
                $splitDefs = [
                    'replied' => ['Replied', '#16a34a', 'badge-live'],
                    'drafted' => ['Drafted (Notes)', '#ca8a04', 'badge-draft'],
                    'skipped' => ['Skipped', '#64748b', 'badge-skip'],
                ];
                foreach ($splitDefs as $key => [$label, $col, $badgeCls]):
                    $cnt = $splitMap[$key] ?? 0;
                    $pct = $cnt > 0 ? round($cnt / $splitTotal * 100) : 0;
                ?>
                <div class="sad-prog-row">
                    <div class="sad-prog-header">
                        <span><span class="sad-badge <?= $badgeCls ?>"><?= $label ?></span></span>
                        <span><?= number_format($cnt) ?> (<?= $pct ?>%)</span>
                    </div>
                    <div class="sad-prog-track">
                        <div class="sad-prog-fill" style="width:<?= $pct ?>%;background:<?= $col ?>"></div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <style>@media(max-width:700px){.sad-two-col{grid-template-columns:1fr!important}}</style>

        <!-- ── Per-Provider Cost Breakdown ── -->
        <div class="sad-card">
            <div class="sad-section"><i class="fas fa-microchip" style="color: #7c3aed"></i> Per-Provider Cost Breakdown</div>
            <?php if (empty($providerRows)): ?>
                <p style="color: #aaa;font-size:.88rem">No token data yet. Costs appear once AI calls are made and providers have <code>cost_input_1m</code>/<code>cost_output_1m</code> configured.</p>
            <?php else: ?>
            <table class="table table-sm sad-table">
                <thead><tr>
                    <th>Provider (as logged)</th><th>Type</th>
                    <th>Rate / 1M tokens</th><th>Total Tokens</th>
                    <th>API Calls</th><th>Est. Cost (USD)</th>
                </tr></thead>
                <tbody>
                    <?php foreach ($providerRows as $r): ?>
                    <tr>
                        <td><i class="fas fa-circle" style="color: #3b82f6;font-size:.4em;vertical-align:middle;margin-right:6px"></i><?= $r['name'] ?></td>
                        <td><code style="font-size:.75rem"><?= htmlspecialchars($r['type']) ?></code></td>
                        <td><?= $r['rate'] > 0 ? '$'.number_format($r['rate'],4) : '<span style="color: #aaa">—</span>' ?></td>
                        <td><?= number_format($r['tokens']) ?></td>
                        <td><?= number_format($r['calls']) ?></td>
                        <td><?= $r['cost'] > 0 ? '<strong>$'.number_format($r['cost'],6).'</strong>' : '<span style="color: #aaa">$0.000000</span>' ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot><tr style="font-weight:700;background: var(--sdv-bg-nested, #f8fafc)">
                    <td colspan="3">Total</td>
                    <td><?= number_format($totalTokensAll) ?></td>
                    <td><?= number_format($totalCallsAll) ?></td>
                    <td>$<?= number_format($totalCostAll, 6) ?></td>
                </tr></tfoot>
            </table>
            <p style="color: var(--sdv-text-muted, #94a3b8);font-size:.75rem;margin-top:8px">Rate matched via provider type keyword. Model prices are set in Sahdev Cloud (AI models).</p>
            <?php endif; ?>
        </div>

        <!-- ── ROI Settings ── -->
        <div class="sad-card">
            <div class="sad-section"><i class="fas fa-sliders-h" style="color: #059669"></i> ROI Calculation Settings</div>
            <p style="color: var(--sdv-text-muted, #64748b);font-size:.85rem;margin-bottom:16px">Configure how Sahdev estimates the human time saved per autopilot reply. Adjust to your team's real average handle time.</p>
            <form method="post" action="<?= $actionUrl ?>">
                <?php echo function_exists('generate_token') ? generate_token() : ''; ?>
                <input type="hidden" name="roi_save" value="1">
                <div class="sad-settings-row">
                    <label style="font-weight:600;font-size:.88rem;margin:0">Avg. Handle Time per Ticket</label>
                    <div style="display:flex;align-items:center;gap:8px">
                        <input type="number" name="avg_handle_minutes" class="form-control" style="width:90px" value="<?= (int) $avgHandleMin ?>" min="1" max="120">
                        <span style="font-size:.85rem;color: var(--sdv-text-muted, #64748b)">minutes</span>
                    </div>
                    <button type="submit" class="btn btn-sm btn-success"><i class="fas fa-save"></i> Save</button>
                    <span style="font-size:.78rem;color: var(--sdv-text-muted, #94a3b8)">Used to compute <em>time saved = autopilot replies × avg handle time</em></span>
                </div>
            </form>
        </div>

        </div><!-- /sahdev-page-container -->
        <?php
        return ob_get_clean();
    }

    /**
     * AJAX endpoint: returns JSON with period-filtered analytics KPI data.
     * Called by the period switcher JS in analytics().
     */
    public function analytics_data(): string
    {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');

        try {
            $settings     = Capsule::table('tblsahdevcli_settings')->first();
            $avgHandleMin = max(1, (int) ($settings->avg_handle_minutes ?? 8));

            $nowTs = \Carbon\Carbon::now();
            $validPeriods = ['day' => '1 Day', 'week' => '1 Week', 'month' => '1 Month', 'year' => '1 Year', 'lifetime' => 'Lifetime'];
            $selectedPeriod = isset($_REQUEST['period']) && isset($validPeriods[$_REQUEST['period']]) ? $_REQUEST['period'] : 'lifetime';
            $periodLabel    = $validPeriods[$selectedPeriod];

            if ($selectedPeriod === 'day') {
                $since = $nowTs->copy()->subDay()->startOfDay();
            } elseif ($selectedPeriod === 'week') {
                $since = $nowTs->copy()->subDays(7)->startOfDay();
            } elseif ($selectedPeriod === 'month') {
                $since = $nowTs->copy()->subDays(30)->startOfDay();
            } elseif ($selectedPeriod === 'year') {
                $since = $nowTs->copy()->subDays(365)->startOfDay();
            } else {
                $since = null;
            }

            // Provider cost-rate map
            $providerCostMap = [];
            foreach (Capsule::table('tblsahdevcli_providers')->where('is_active', 1)->get() as $p) {
                $pt   = strtolower(trim($p->provider_type));
                $rate = (float) (($p->cost_input_1m + $p->cost_output_1m) / 2);
                if (!isset($providerCostMap[$pt]) || $rate > $providerCostMap[$pt]) {
                    $providerCostMap[$pt] = $rate;
                }
            }
            $resolveType = function ($name) {
                $n = strtolower((string)$name);
                if (strpos($n, 'google') !== false || strpos($n, 'gemini') !== false) return 'google';
                if (strpos($n, 'lm studio') !== false || strpos($n, 'lmstudio') !== false) return 'lmstudio';
                if (strpos($n, 'replicate') !== false) return 'replicate';
                return $n;
            };

            // Audit trail tokens + cost
            $auditQ = Capsule::table('tblsahdevcli_audit_trail')->whereNotNull('tokens_used')->where('tokens_used', '>', 0);
            if ($since) $auditQ->where('created_at', '>=', $since);
            $auditByProvider = (clone $auditQ)->selectRaw('provider_used, SUM(tokens_used) as tokens')->groupBy('provider_used')->get();

            $totalTokens = 0;
            $totalCost   = 0.0;
            foreach ($auditByProvider as $row) {
                $tok  = (int) $row->tokens;
                $type = $resolveType($row->provider_used);
                $rate = $providerCostMap[$type] ?? 0.0;
                $totalTokens += $tok;
                $totalCost   += round($tok / 1_000_000 * $rate, 6);
            }

            // Autopilot tokens
            $apQ = Capsule::table('tblsahdevcli_autopilot_log')->whereNotNull('tokens_used')->where('tokens_used', '>', 0);
            if ($since) $apQ->where('created_at', '>=', $since);
            $apTok = (int) (clone $apQ)->sum('tokens_used');
            $totalTokens += $apTok;
            // Estimate autopilot cost via blended rate
            if ($totalTokens > 0 && $totalCost > 0) {
                $blendedRate = $totalCost / max(1, $totalTokens - $apTok);
                $totalCost   = round($totalCost + ($apTok / 1_000_000 * $blendedRate), 6);
            }

            // Replied/drafted count
            $apRepliesQ = Capsule::table('tblsahdevcli_autopilot_log')->whereIn('ai_decision', ['replied', 'drafted']);
            if ($since) $apRepliesQ->where('created_at', '>=', $since);
            $apReplied = (clone $apRepliesQ)->count();

            // Autopilot processed
            $apProcQ = Capsule::table('tblsahdevcli_autopilot_log');
            if ($since) $apProcQ->where('created_at', '>=', $since);
            $apProcessed = (clone $apProcQ)->count();

            // Unique tickets
            $atQ = Capsule::table('tblsahdevcli_audit_trail')->whereNotNull('ticket_id');
            if ($since) $atQ->where('created_at', '>=', $since);
            $auditTickets = (clone $atQ)->distinct()->pluck('ticket_id')->toArray();
            $apTQ = Capsule::table('tblsahdevcli_autopilot_log');
            if ($since) $apTQ->where('created_at', '>=', $since);
            $apTickets = (clone $apTQ)->distinct()->pluck('ticket_id')->toArray();
            $tickets   = count(array_unique(array_merge($auditTickets, $apTickets)));

            $timeSaved = round(($apReplied * $avgHandleMin) / 60, 1);

            return json_encode([
                'period'         => $selectedPeriod,
                'period_label'   => $periodLabel,
                'tokens'         => $totalTokens,
                'cost'           => round($totalCost, 6),
                'tickets'        => $tickets,
                'ap_processed'   => $apProcessed,
                'ap_replied'     => $apReplied,
                'time_saved'     => $timeSaved,
                'avg_handle_min' => $avgHandleMin,
            ]);
        } catch (\Exception $e) {
            return json_encode(['error' => $e->getMessage()]);
        }
    }

    // =========================================================================
    // Ticket Insights Tab
    // =========================================================================

    /**
     * Ticket Insights — settings, manual trigger, and paginated insights table.
     */
    public function ticket_insights()
    {
        $successMessage = '';
        $errorMessage   = '';

        // --- Inline schema migration ---
        try {
            Capsule::table('tblsahdevcli_settings')->select('cron_insights_enabled')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->boolean('cron_insights_enabled')->default(1);
                $table->integer('cron_insights_interval_hours')->default(6);
                $table->integer('cron_insights_max_per_run')->default(20);
            });
        }
        try {
            Capsule::table('tblsahdevcli_sentiment')->select('client_tone')->first();
        } catch (\Exception $e) {
            if (Capsule::schema()->hasTable('tblsahdevcli_sentiment')) {
                Capsule::schema()->table('tblsahdevcli_sentiment', function ($table) {
                    $table->string('client_tone', 64)->nullable();
                    $table->text('ticket_summary')->nullable();
                    $table->integer('admin_reply_count')->unsigned()->default(0);
                    $table->string('last_admin_name', 128)->nullable();
                    $table->timestamp('ticket_last_reply_at')->nullable();
                    $table->timestamp('analyzed_at')->nullable();
                });
            }
        }
        try {
            Capsule::table('tblsahdevcli_sentiment')->select('ticket_last_reply_at')->first();
        } catch (\Exception $e) {
            if (Capsule::schema()->hasTable('tblsahdevcli_sentiment')) {
                Capsule::schema()->table('tblsahdevcli_sentiment', function ($table) {
                    $table->timestamp('ticket_last_reply_at')->nullable();
                });
            }
        }
        try {
            Capsule::table('tblsahdevcli_sentiment')->select('ai_tags_json')->first();
        } catch (\Exception $e) {
            if (Capsule::schema()->hasTable('tblsahdevcli_sentiment')) {
                Capsule::schema()->table('tblsahdevcli_sentiment', function ($table) {
                    $table->text('ai_tags_json')->nullable();
                });
            }
        }

        // --- Handle clear all action (must run before data fetch) ---
        if (isset($_GET['clear_insights']) && $_GET['clear_insights'] == '1') {
            Capsule::table('tblsahdevcli_sentiment')->truncate();
            header('Location: ' . $this->moduleVars['modulelink'] . '&action=ticket_insights');
            exit;
        }

        // --- Ensure cron_insights_statuses column exists ---
        try {
            Capsule::table('tblsahdevcli_settings')->select('cron_insights_statuses')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->string('cron_insights_statuses', 512)->nullable()->comment('Comma-separated ticket statuses to analyze');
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

        // --- Fetch settings ---
        $settings          = Capsule::table('tblsahdevcli_settings')->first();
        $cronEnabled       = $settings ? (int) ($settings->cron_insights_enabled ?? 1) : 1;
        $cronInterval      = $settings ? (int) ($settings->cron_insights_interval_hours ?? 6) : 6;
        $cronMax           = $settings ? (int) ($settings->cron_insights_max_per_run ?? 20) : 20;
        $cronStatuses      = ($settings && !empty($settings->cron_insights_statuses))
                             ? $settings->cron_insights_statuses
                             : 'Customer-Reply, Awaiting Reply, Open';

        $insightsCronLastAt = $settings && !empty($settings->insights_cron_last_run_at)
            ? $settings->insights_cron_last_run_at
            : null;
        $insightsCronFound    = $settings ? (int) ($settings->insights_cron_last_found ?? 0) : 0;
        $insightsCronAnalyzed = $settings ? (int) ($settings->insights_cron_last_analyzed ?? 0) : 0;
        $insightsCronSkipped  = $settings ? (int) ($settings->insights_cron_last_skipped ?? 0) : 0;
        $insightsCronMsg      = $settings && !empty($settings->insights_cron_last_message)
            ? (string) $settings->insights_cron_last_message
            : '';

        $cronStaleHours = 48;
        $cronLastCarbon = null;
        if ($insightsCronLastAt) {
            try {
                $cronLastCarbon = \Carbon\Carbon::parse($insightsCronLastAt);
            } catch (\Exception $e) {
                $cronLastCarbon = null;
            }
        }
        $cronIsStale = $cronEnabled && $cronLastCarbon && $cronLastCarbon->lt(\Carbon\Carbon::now()->subHours($cronStaleHours));
        $cronNeverRan = $cronEnabled && !$cronLastCarbon;

        require_once __DIR__ . '/../lib/CronUrlHelper.php';
        $whmcsCronDefaultHttp = \SahdevCloud\Lib\CronUrlHelper::whmcsDefaultCronHttpUrl();
        $cronHttpSaved       = ($settings && !empty($settings->insights_cron_http_url))
            ? trim((string) $settings->insights_cron_http_url)
            : '';
        $cronCliSaved        = ($settings && !empty($settings->insights_cron_cli_command))
            ? (string) $settings->insights_cron_cli_command
            : '';
        $cronHttpEffective   = \SahdevCloud\Lib\CronUrlHelper::effectiveHttpUrl($cronHttpSaved ?: null);
        $cronUrlHint         = $cronHttpEffective !== ''
            ? $cronHttpEffective
            : '/crons/cron.php (set SystemURL in WHMCS or paste URL below)';

        // Fetch WHMCS ticket statuses from its own table for the helper hint
        $whmcsStatuses = [];
        try {
            $whmcsStatuses = Capsule::table('tblticketstatuses')
                ->orderBy('sortorder', 'asc')
                ->pluck('title')
                ->toArray();
        } catch (\Exception $e) {
            // tblticketstatuses may not exist on very old WHMCS versions — ignore
        }

        // --- Pagination ---
        $page    = max(1, (int) ($_GET['ipage'] ?? 1));
        $perPage = 20;
        $offset  = ($page - 1) * $perPage;

        $total   = Capsule::table('tblsahdevcli_sentiment')->count();
        $pages   = max(1, (int) ceil($total / $perPage));

        $rows = Capsule::table('tblsahdevcli_sentiment')
            ->orderBy('analyzed_at', 'desc')
            ->offset($offset)
            ->limit($perPage)
            ->get();

        // Enrich with ticket subject & client name
        $enriched = [];
        foreach ($rows as $row) {
            $ticket = Capsule::table('tbltickets')
                ->select('id', 'tid', 'userid', 'name', 'title', 'status')
                ->where('id', $row->ticket_id)
                ->first();

            $clientName = $ticket ? ($ticket->name ?? 'Unknown') : 'Unknown';
            if ($ticket && $ticket->userid) {
                $client = Capsule::table('tblclients')
                    ->select('firstname', 'lastname')
                    ->where('id', $ticket->userid)
                    ->first();
                if ($client) {
                    $clientName = trim($client->firstname . ' ' . $client->lastname) ?: $clientName;
                }
            }

            $enriched[] = [
                'row'         => $row,
                'ticket'      => $ticket,
                'client_name' => $clientName,
            ];
        }

        $csrfToken  = generate_token("form");
        $actionUrl  = htmlspecialchars($this->moduleVars['modulelink'] . '&action=ticket_insights');
        $ajaxUrlBase = htmlspecialchars($this->moduleVars['modulelink']);

        $intervalOptions = [1 => '1 hour', 3 => '3 hours', 6 => '6 hours', 12 => '12 hours', 24 => '24 hours'];

        ob_start();
        ?>

        <?php if (!empty($successMessage)): ?>
            <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($successMessage); ?></div>
        <?php endif; ?>
        <?php if (!empty($errorMessage)): ?>
            <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($errorMessage); ?></div>
        <?php endif; ?>

        <?php echo $this->getNavigationMarkup('ticket_insights'); ?>

        <div class="sahdev-page-container">

            <div style="display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid var(--sdv-border, #eee); padding-bottom: 15px; margin-bottom: 25px;">
                <div>
                    <h2 style="margin: 0 0 4px 0;"><i class="fas fa-brain" style="color: #0d6efd;"></i> Ticket Insights</h2>
                    <p class="text-muted" style="margin:0; font-size:13px;">AI-powered sentiment, urgency, and tone analysis for configured ticket statuses.</p>
                </div>
            </div>
            <div class="alert alert-info" style="margin-bottom:22px;">
                Cron configuration, setup instructions, and cron testing have been moved to
                <a href="<?php echo htmlspecialchars($this->moduleVars['modulelink'] . '&action=cron_center'); ?>"><strong>Separate Cron</strong></a>.
            </div>

            <!-- Insights Table -->
            <div style="background: var(--sdv-bg-surface, #fff); border: 1px solid #e9ecef; border-radius:8px; padding:24px; box-shadow:0 1px 4px rgba(0,0,0,0.05);">
                <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:18px;">
                    <h4 style="margin:0; font-size:16px;"><i class="fas fa-table" style="color: #6c757d;"></i> Analyzed Tickets
                        <span style="font-size:13px; font-weight:400; color: #6c757d; margin-left:8px;"><?php echo number_format($total); ?> total</span>
                    </h4>
                    <?php if ($total > 0): ?>
                        <a href="<?php echo $actionUrl; ?>&clear_insights=1" class="btn btn-outline-danger btn-sm"
                            onclick="return confirm('Clear all sentiment analysis data? This cannot be undone.');">
                            <i class="fas fa-trash"></i> Clear All
                        </a>
                    <?php endif; ?>
                </div>

                <?php if (empty($enriched)): ?>
                    <div style="text-align:center; padding:40px; color: #6c757d;">
                        <i class="fas fa-inbox" style="font-size:36px; margin-bottom:12px; display:block; opacity:0.4;"></i>
                        <p style="margin:0;">No tickets have been analyzed yet.</p>
                        <p style="font-size:13px; margin-top:6px;">Run cron from the <strong>Separate Cron</strong> section, or wait for your scheduled server cron run.</p>
                    </div>
                <?php else: ?>
                    <div style="overflow-x:auto;">
                        <table class="table table-hover" style="font-size:13px; margin-bottom:0;">
                            <thead style="background: var(--sdv-bg-nested, #f8f9fa);">
                                <tr>
                                    <th style="width:70px;">Ticket</th>
                                    <th>Client</th>
                                    <th>Subject</th>
                                    <th style="width:90px;">Urgency</th>
                                    <th style="width:100px;">Sentiment</th>
                                    <th style="width:120px;">Client Tone</th>
                                    <th style="width:80px; text-align:center;">Admin Replies</th>
                                    <th style="width:140px;">Last Admin</th>
                                    <th style="width:130px;">Analyzed</th>
                                    <th>Summary</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($enriched as $entry): ?>
                                    <?php
                                    $row = $entry['row'];
                                    $ticket = $entry['ticket'];
                                    $clientName = $entry['client_name'];

                                    $urgencyColors = [
                                        'critical' => ['bg' => '#dc3545', 'text' => '#fff'],
                                        'high'     => ['bg' => '#fd7e14', 'text' => '#fff'],
                                        'medium'   => ['bg' => '#ffc107', 'text' => '#343a40'],
                                        'low'      => ['bg' => '#198754', 'text' => '#fff'],
                                    ];
                                    $urg = strtolower($row->urgency ?? 'medium');
                                    $urgStyle = $urgencyColors[$urg] ?? $urgencyColors['medium'];
                                    $scoreColor = '#6c757d';
                                    $score = (int)($row->score ?? 5);
                                    if ($score >= 8) $scoreColor = '#dc3545';
                                    elseif ($score >= 6) $scoreColor = '#fd7e14';
                                    elseif ($score <= 3) $scoreColor = '#198754';
                                    ?>
                                    <tr>
                                        <td>
                                            <?php if ($ticket): ?>
                                                <a href="supporttickets.php?action=view&id=<?php echo (int)$row->ticket_id; ?>" target="_blank" style="font-weight:600;">
                                                    #<?php echo htmlspecialchars($ticket->tid ?? $row->ticket_id); ?>
                                                </a>
                                            <?php else: ?>
                                                <span class="text-muted">#<?php echo (int)$row->ticket_id; ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo htmlspecialchars($clientName); ?></td>
                                        <td>
                                            <?php if ($ticket): ?>
                                                <a href="supporttickets.php?action=view&id=<?php echo (int)$row->ticket_id; ?>" target="_blank">
                                                    <?php echo htmlspecialchars(mb_substr($ticket->title ?? '', 0, 60)); ?>
                                                </a>
                                            <?php else: ?>
                                                <span class="text-muted">(ticket deleted)</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span style="display:inline-block; padding:3px 10px; border-radius:20px; font-size:11px; font-weight:700;
                                                background:<?php echo $urgStyle['bg']; ?>; color:<?php echo $urgStyle['text']; ?>;">
                                                <?php echo htmlspecialchars(ucfirst($row->urgency ?? 'Medium')); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span style="font-weight:700; color:<?php echo $scoreColor; ?>;">
                                                <?php echo $score; ?>/10
                                            </span>
                                            <br><small class="text-muted" style="font-size:11px;"><?php echo htmlspecialchars($row->label ?? ''); ?></small>
                                        </td>
                                        <td>
                                            <?php
                                            $toneIcons = [
                                                'Angry' => '😡', 'Threatening' => '⚠️', 'Demanding' => '😤',
                                                'Impatient' => '⏳', 'Neutral' => '😐', 'Confused' => '😕',
                                                'Polite' => '🙂', 'Appreciative' => '😊'
                                            ];
                                            $tone = $row->client_tone ?? '';
                                            $icon = $toneIcons[$tone] ?? '';
                                            ?>
                                            <?php echo $icon ? $icon . ' ' : ''; ?><?php echo htmlspecialchars($tone ?: '—'); ?>
                                        </td>
                                        <td style="text-align:center; font-weight:600;">
                                            <?php echo (int)($row->admin_reply_count ?? 0); ?>
                                        </td>
                                        <td>
                                            <small><?php echo htmlspecialchars($row->last_admin_name ?? '—'); ?></small>
                                        </td>
                                        <td>
                                            <small class="text-muted">
                                                <?php echo $row->analyzed_at ? date('M j, H:i', strtotime($row->analyzed_at)) : '—'; ?>
                                            </small>
                                        </td>
                                        <td>
                                            <?php if (!empty($row->ticket_summary)): ?>
                                                <details>
                                                    <summary style="cursor:pointer; font-size:12px; color: #0d6efd; user-select:none;">View summary</summary>
                                                    <p style="margin:6px 0 0; font-size:12px; line-height:1.6; color: #495057; max-width:380px; white-space:pre-wrap;"><?php echo htmlspecialchars($row->ticket_summary); ?></p>
                                                </details>
                                            <?php else: ?>
                                                <span class="text-muted" style="font-size:11px;">—</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Pagination -->
                    <?php if ($pages > 1): ?>
                        <div style="display:flex; justify-content:center; margin-top:20px; gap:4px;">
                            <?php for ($p = 1; $p <= $pages; $p++): ?>
                                <a href="<?php echo $actionUrl . '&ipage=' . $p; ?>"
                                    style="padding:5px 12px; border-radius:4px; border: 1px solid <?php echo ($p == $page) ? '#0d6efd' : '#dee2e6'; ?>;
                                        background:<?php echo ($p == $page) ? '#0d6efd' : '#fff'; ?>;
                                        color:<?php echo ($p == $page) ? '#fff' : '#0d6efd'; ?>;
                                        text-decoration:none; font-size:13px;">
                                    <?php echo $p; ?>
                                </a>
                            <?php endfor; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <script>
        (function() {
            var btn    = document.getElementById('sahdev-trigger-cron');
            var msgBox = document.getElementById('sahdev-cron-msg');
            var dbgOut = document.getElementById('sahdev-cron-debug-out');

            var AJAX = '<?php echo htmlspecialchars($this->moduleVars['modulelink']); ?>&sahdev_act=ajax_handler';

            function showMsg(html, type) {
                if (!msgBox) return;
                msgBox.style.display = 'block';
                msgBox.className = 'alert alert-' + type;
                msgBox.innerHTML = html;
            }

            function post(action, extra) {
                var fd = new FormData();
                fd.append('action', action);
                if (extra) { Object.keys(extra).forEach(function(k) { fd.append(k, extra[k]); }); }
                return fetch(AJAX, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function(r) {
                        // Guard: ensure response is JSON (not an HTML error/timeout page)
                        var ct = r.headers.get('content-type') || '';
                        if (!ct.includes('application/json') && !ct.includes('text/plain')) {
                            throw new Error('Server returned non-JSON (possible timeout or PHP error). Status: ' + r.status);
                        }
                        return r.json();
                    });
            }

            var testHttpBtn = document.getElementById('sahdev-test-cron-http');
            if (testHttpBtn) {
                testHttpBtn.addEventListener('click', function() {
                    var urlField = document.querySelector('[name="insights_cron_http_url"]');
                    var testUrl = urlField ? urlField.value.trim() : '';
                    if (dbgOut) { dbgOut.style.display = 'block'; dbgOut.textContent = 'Requesting…'; }
                    post('test_whmcs_cron_http', { test_url: testUrl })
                        .then(function(d) { if (dbgOut) dbgOut.textContent = JSON.stringify(d, null, 2); })
                        .catch(function(e) { if (dbgOut) dbgOut.textContent = 'Error: ' + e.message; });
                });
            }

            var dbgBtn = document.getElementById('sahdev-debug-insights-cron');
            if (dbgBtn) {
                dbgBtn.addEventListener('click', function() {
                    dbgBtn.disabled = true;
                    if (dbgOut) { dbgOut.style.display = 'block'; dbgOut.textContent = 'Running batch…'; }
                    post('trigger_cron_run')
                        .then(function(d) {
                            dbgBtn.disabled = false;
                            if (dbgOut) dbgOut.textContent = JSON.stringify(d, null, 2);
                        })
                        .catch(function(e) {
                            dbgBtn.disabled = false;
                            if (dbgOut) dbgOut.textContent = 'Error: ' + e.message;
                        });
                });
            }

            if (!btn) return;

            btn.addEventListener('click', function() {
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Getting queue...';
                showMsg('<i class="fas fa-spinner fa-spin"></i> Fetching tickets that need analysis...', 'info');

                post('get_insights_queue')
                .then(function(data) {
                    if (data.status !== 'success') {
                        throw new Error(data.message || 'Could not fetch queue');
                    }
                    var queue = data.queue || [];
                    if (!queue.length) {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="fas fa-play-circle"></i> Run Analysis Now';
                        showMsg('<i class="fas fa-info-circle"></i> No tickets need analysis right now — all up to date.', 'info');
                        return;
                    }
                    // Process tickets one at a time so each request stays under timeout
                    processQueue(queue, 0, 0, []);
                })
                .catch(function(err) {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-play-circle"></i> Run Analysis Now';
                    showMsg('<i class="fas fa-exclamation-triangle"></i> ' + err.message, 'danger');
                });
            });

            function processQueue(queue, index, doneCount, errors) {
                var total = queue.length;
                if (index >= total) {
                    // All done
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-check-circle"></i> Done!';
                    var msg = '<i class="fas fa-check-circle"></i> Analysis complete: <strong>' + doneCount + ' of ' + total + '</strong> ticket(s) analyzed.';
                    if (errors.length) {
                        msg += ' <strong>' + errors.length + '</strong> error(s):<br><small>' + errors.join('<br>') + '</small>';
                    }
                    showMsg(msg, doneCount > 0 ? 'success' : 'warning');
                    if (doneCount > 0) { setTimeout(function() { window.location.reload(); }, 2000); }
                    return;
                }

                var tid   = queue[index];
                var pct   = Math.round(((index) / total) * 100);
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> ' + index + '/' + total;
                showMsg(
                    '<i class="fas fa-spinner fa-spin"></i> Analyzing ticket <strong>#' + tid + '</strong> &nbsp;(' + (index + 1) + ' of ' + total + ')' +
                    '<div style="background: #dee2e6;border-radius:4px;height:6px;margin-top:8px;">' +
                    '<div style="background: #0d6efd;height:6px;border-radius:4px;width:' + pct + '%;transition:width .3s;"></div></div>',
                    'info'
                );

                post('analyze_single_insight', { ticket_id: tid })
                .then(function(data) {
                    if (data.status === 'success') {
                        processQueue(queue, index + 1, doneCount + 1, errors);
                    } else {
                        errors.push('Ticket #' + tid + ': ' + (data.message || 'unknown error'));
                        processQueue(queue, index + 1, doneCount, errors);
                    }
                })
                .catch(function(err) {
                    errors.push('Ticket #' + tid + ': ' + err.message);
                    processQueue(queue, index + 1, doneCount, errors);
                });
            }
        })();
        </script>

        <?php
        return ob_get_clean();
    }

    /**
     * Tools Execution settings tab.
     */
    public function tools()
    {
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
                $table->boolean('tools_include_raw_fallback')->default(1);
            });
        }

        // Upgrade-safe: ensure newer filter columns exist even on partially migrated installs
        try {
            Capsule::table('tblsahdevcli_settings')->select('tools_filter_domains')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->text('tools_filter_domains')->nullable();
            });
        }
        try {
            Capsule::table('tblsahdevcli_settings')->select('tools_filter_ips')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->text('tools_filter_ips')->nullable();
            });
        }
        try {
            Capsule::table('tblsahdevcli_settings')->select('tools_filter_emails')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->text('tools_filter_emails')->nullable();
            });
        }
        try {
            Capsule::table('tblsahdevcli_settings')->select('tools_normalize_enabled')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->boolean('tools_normalize_enabled')->default(1);
                $table->boolean('tools_include_raw_fallback')->default(1);
            });
        }
        try {
            Capsule::table('tblsahdevcli_settings')->select('tools_openapi_url')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->string('tools_openapi_url', 2048)->default('https://toolsapi.2hs.in/openapi.json');
            });
        }

        $successMessage = '';
        $errorMessage = '';
        try {
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['diagnostic_log_cleanup'])) {
                check_token("WHMCS.admin.default");
                $cleanup = (string) $_POST['diagnostic_log_cleanup'];
                if (!in_array($cleanup, ['expired', 'all'], true)) throw new \RuntimeException('Unknown diagnostic cleanup action.');
                $deleted = \SahdevCloud\Lib\DiagnosticTrace::cleanup($cleanup === 'all', 5000);
                $successMessage = "Removed {$deleted} diagnostic log entries. Other module logs and unsaved settings were not changed.";
            } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_tools_settings'])) {
                check_token("WHMCS.admin.default");
                // ToolsAPI connection, limits and filters are Sahdev Cloud settings; the diagnostic policy and its prompts stay here.
                Capsule::connection()->transaction(function () {
                    \SahdevCloud\Lib\DiagnosticSettings::save($_POST);
                    foreach (\SahdevCloud\Lib\DiagnosticPolicy::prompts() as $key => $default) {
                        if (!isset($_POST['diagnostic_prompt'][$key])) continue;
                        $content = trim((string) $_POST['diagnostic_prompt'][$key]);
                        $row = ['content' => $content !== '' ? $content : $default, 'updated_at' => \Carbon\Carbon::now()];
                        if (Capsule::table('tblsahdevcli_prompt_templates')->where('prompt_key', $key)->exists()) {
                            Capsule::table('tblsahdevcli_prompt_templates')->where('prompt_key', $key)->update($row);
                        } else {
                            Capsule::table('tblsahdevcli_prompt_templates')->insert($row + ['prompt_key' => $key, 'label' => ucwords(str_replace('_', ' ', $key)), 'description' => 'Diagnostic workflow instructions.', 'default_content' => $default, 'created_at' => \Carbon\Carbon::now()]);
                        }
                    }
                });
                $successMessage = 'Diagnostic settings saved.';
            }
        } catch (\RuntimeException $e) {
            $errorMessage = $e->getMessage();
        }
        $csrfToken = generate_token("form");
        $actionUrl = htmlspecialchars($this->moduleVars['modulelink'] . '&action=tools');
        ob_start();
        if ($successMessage !== '') {
            echo '<div class="alert alert-success"><i class="fas fa-check-circle"></i> ' . htmlspecialchars($successMessage) . '</div>';
        }
        if ($errorMessage !== '') {
            echo '<div class="alert alert-danger">' . htmlspecialchars($errorMessage) . '</div>';
        }
        echo $this->getNavigationMarkup('tools');
        ?>
        <div class="sahdev-page-container">
            <h2 style="margin-top:0;"><i class="fas fa-tools" style="color: #0d6efd;"></i> Diagnostic Tools</h2>
            <p class="text-muted">The diagnostic policy and its prompts for this install. The ToolsAPI connection, key, limits, target filters and runbooks are set in Sahdev Cloud.
                <?php echo \SahdevCloud\Lib\Cloud\BridgePage::cloudButton('Tools & runbooks in Sahdev Cloud', '/portal/sahdev/operations/tools'); ?></p>
            <div class="alert alert-info" style="margin-bottom:14px;">
                <strong><i class="fas fa-clock"></i> Separate Sahdev Cron (recommended)</strong><br>
                Run this command from server cron:
                <code>php /path/to/whmcs/modules/addons/sahdevcloud/cron/sahdev-cron.php</code><br>
                Suggested frequency: <strong>every 5 minutes</strong> (default), or <strong>every 1 minute</strong> for high-volume queues.
            </div>
            <form method="post" action="<?php echo $actionUrl; ?>">
                <?php echo $csrfToken; ?>
                <?php \SahdevCloud\Lib\DiagnosticSettings::render($this->moduleVars['modulelink']); ?>
                <div class="panel panel-default"><div class="panel-heading"><strong>Diagnostic prompts</strong></div><div class="panel-body">
                    <p class="help-block">These instructions stay on this install (they are not in the Sahdev Cloud prompt library). Empty restores the default.</p>
                    <?php foreach (\SahdevCloud\Lib\DiagnosticPolicy::prompts() as $key => $default): ?>
                        <div class="form-group">
                            <label for="sdv-dp-<?php echo $key; ?>"><?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $key))); ?></label>
                            <textarea id="sdv-dp-<?php echo $key; ?>" class="form-control" rows="4" name="diagnostic_prompt[<?php echo $key; ?>]"><?php echo htmlspecialchars(\SahdevCloud\Lib\DiagnosticPolicy::prompt($key)); ?></textarea>
                        </div>
                    <?php endforeach; ?>
                </div></div>
                <button type="submit" name="save_tools_settings" value="1" class="btn btn-primary"><i class="fas fa-save"></i> Save Diagnostic Settings</button>
            </form>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Dedicated cron setup + testing page.
     */
    public function cron_center()
    {
        $successMessage = '';
        $errorMessage = '';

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
            Capsule::table('tblsahdevcli_settings')->select('insights_cron_http_url')->first();
        } catch (\Exception $e) {
            Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                $table->string('insights_cron_http_url', 2048)->nullable();
                $table->text('insights_cron_cli_command')->nullable();
            });
        }

        $settings = Capsule::table('tblsahdevcli_settings')->first();
        $cronEnabled = $settings ? (int) ($settings->cron_insights_enabled ?? 1) : 1;
        $cronInterval = $settings ? (int) ($settings->cron_insights_interval_hours ?? 6) : 6;
        $cronMax = $settings ? (int) ($settings->cron_insights_max_per_run ?? 20) : 20;
        $cronStatuses = ($settings && !empty($settings->cron_insights_statuses))
            ? (string) $settings->cron_insights_statuses
            : 'Customer-Reply, Awaiting Reply, Open';
        $cronHttpSaved = ($settings && !empty($settings->insights_cron_http_url)) ? (string) $settings->insights_cron_http_url : '';

        $insightsCronLastAt = $settings ? (string) ($settings->insights_cron_last_run_at ?? '') : '';
        $insightsCronFound = $settings ? (int) ($settings->insights_cron_last_found ?? 0) : 0;
        $insightsCronAnalyzed = $settings ? (int) ($settings->insights_cron_last_analyzed ?? 0) : 0;
        $insightsCronSkipped = $settings ? (int) ($settings->insights_cron_last_skipped ?? 0) : 0;
        $insightsCronMsg = $settings && !empty($settings->insights_cron_last_message) ? (string) $settings->insights_cron_last_message : '';

        $csrfToken = generate_token("form");
        $ajaxUrlBase = htmlspecialchars($this->moduleVars['modulelink']);
        $intervalOptions = [1 => '1 hour', 3 => '3 hours', 6 => '6 hours', 12 => '12 hours', 24 => '24 hours'];

        ob_start();
        if ($successMessage !== '') {
            echo '<div class="alert alert-success"><i class="fas fa-check-circle"></i> ' . htmlspecialchars($successMessage) . '</div>';
        }
        if ($errorMessage !== '') {
            echo '<div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> ' . htmlspecialchars($errorMessage) . '</div>';
        }
        echo $this->getNavigationMarkup('cron_center');
        ?>
        <div class="sahdev-page-container">
            <h2 style="margin-top:0;"><i class="fas fa-clock" style="color: #0d6efd;"></i> Separate Cron</h2>
            <p class="text-muted">Configure, test, and monitor Sahdev cron execution from one place.</p>

            <div id="sahdev-cron-msg" class="alert" style="display:none; margin-bottom:16px;"></div>

            <div class="alert alert-info">
                <strong>Recommended server cron</strong><br>
                <code>*/5 * * * * /usr/bin/php -q /path/to/whmcs/modules/addons/sahdevcloud/cron/sahdev-cron.php >/dev/null 2>&1</code><br>
                Use every <strong>1 minute</strong> only for high-volume queues.
            </div>

            <div style="margin-bottom:12px;">
                <button type="button" id="sahdev-trigger-cron" class="btn btn-primary">
                    <i class="fas fa-play-circle"></i> Run Analysis Now
                </button>
                <button type="button" id="sahdev-debug-insights-cron" class="btn btn-info" style="margin-left:6px;">
                    <i class="fas fa-bug"></i> Debug Ticket Insights Batch
                </button>
                <button type="button" id="sahdev-test-cron-http" class="btn btn-default" style="margin-left:6px;">
                    <i class="fas fa-vial"></i> Test HTTP Cron URL
                </button>
            </div>
            <pre id="sahdev-cron-debug-out" style="display:none; max-height:280px; overflow:auto; font-size:11px; padding:12px; background: #212529; color: #f8f9fa; border-radius:6px; white-space:pre-wrap;"></pre>

            <div style="background: var(--sdv-bg-surface, #fff); border: 1px solid #e9ecef; border-radius:8px; padding:18px; margin-top:14px;">
                <table class="table table-condensed" style="margin-bottom:0;">
                    <tbody>
                        <tr><td style="width:240px;"><strong>Last run</strong></td><td><?php echo $insightsCronLastAt !== '' ? htmlspecialchars($insightsCronLastAt) : '—'; ?></td></tr>
                        <tr><td><strong>Tickets in batch</strong></td><td><?php echo (int) $insightsCronFound; ?></td></tr>
                        <tr><td><strong>Analyzed OK</strong></td><td><?php echo (int) $insightsCronAnalyzed; ?></td></tr>
                        <tr><td><strong>Failed in batch</strong></td><td><?php echo (int) $insightsCronSkipped; ?></td></tr>
                        <tr><td><strong>Summary</strong></td><td><?php echo $insightsCronMsg !== '' ? htmlspecialchars($insightsCronMsg) : '—'; ?></td></tr>
                    </tbody>
                </table>
            </div>

            <div style="background: var(--sdv-bg-surface, #fff); border: 1px solid #e9ecef; border-radius:8px; padding:24px; margin-top:16px;">
                <h4 style="margin-top:0;">Cron Settings</h4>
                <?php echo $csrfToken; ?>
                <p>Ticket insights cron: <strong><?php echo $cronEnabled ? 'on' : 'off'; ?></strong>, re-analyze every <strong><?php echo htmlspecialchars($intervalOptions[$cronInterval] ?? ($cronInterval . ' hours')); ?></strong>, up to <strong><?php echo (int) $cronMax; ?></strong> tickets per run, statuses <code><?php echo htmlspecialchars($cronStatuses); ?></code><?php echo $cronHttpSaved !== '' ? ', HTTP cron URL <code>' . htmlspecialchars($cronHttpSaved) . '</code>' : ''; ?>.</p>
                <p class="text-muted">These are set in Sahdev Cloud and reach this install on the next page view or cron run. <?php echo \SahdevCloud\Lib\Cloud\BridgePage::cloudButton('Cron settings in Sahdev Cloud', '/portal/sahdev/operations/cron_center'); ?></p>
            </div>
        </div>
        <script>
        (function(){
            var ajaxUrl = <?php echo json_encode($ajaxUrlBase . '&sahdev_act=ajax_handler'); ?>;
            var tokenEl = document.querySelector('input[name="token"]');
            var token = tokenEl ? tokenEl.value : '';
            var msg = document.getElementById('sahdev-cron-msg');
            var out = document.getElementById('sahdev-cron-debug-out');
            function post(action, extra){
                var data = Object.assign({ action: action, token: token }, extra || {});
                return jQuery.post(ajaxUrl, data, null, 'json');
            }
            function show(kind, text){
                if (!msg) return;
                msg.style.display = 'block';
                msg.className = 'alert ' + (kind === 'ok' ? 'alert-success' : 'alert-danger');
                msg.textContent = text;
            }
            jQuery(document).on('click', '#sahdev-trigger-cron', function(){
                post('trigger_cron_run').done(function(res){
                    show((res && res.status === 'success') ? 'ok' : 'err', (res && (res.message || 'Cron trigger completed.')) || 'Cron trigger failed.');
                }).fail(function(xhr){
                    show('err', 'Cron trigger failed: HTTP ' + (xhr && xhr.status ? xhr.status : 'error'));
                });
            });
            jQuery(document).on('click', '#sahdev-test-cron-http', function(){
                var urlField = document.querySelector('[name="insights_cron_http_url"]');
                var testUrl = urlField ? urlField.value : '';
                post('test_whmcs_cron_http', { test_url: testUrl }).done(function(res){
                    var ok = res && res.status === 'success';
                    show(ok ? 'ok' : 'err', (res && (res.message || res.status)) || 'HTTP cron test finished.');
                    if (out) { out.style.display = 'block'; out.textContent = JSON.stringify(res, null, 2); }
                }).fail(function(xhr){
                    show('err', 'HTTP cron test failed: HTTP ' + (xhr && xhr.status ? xhr.status : 'error'));
                });
            });
            jQuery(document).on('click', '#sahdev-debug-insights-cron', function(){
                post('get_insights_queue').done(function(res){
                    if (out) { out.style.display = 'block'; out.textContent = JSON.stringify(res, null, 2); }
                    show((res && res.status === 'success') ? 'ok' : 'err', (res && res.status === 'success') ? 'Queue fetched.' : 'Queue fetch failed.');
                }).fail(function(xhr){
                    show('err', 'Queue debug failed: HTTP ' + (xhr && xhr.status ? xhr.status : 'error'));
                });
            });
        })();
        </script>
        <?php
        return ob_get_clean();
    }

    // =========================================================================
    // Autopilot Mode settings tab
    // =========================================================================

    public function autopilot(): string
    {
        // Ensure schema exists for new installs without reactivation
        require_once dirname(__DIR__) . '/lib/AutopilotProcessor.php';

        // Hot-migrate autopilot columns & table
        $autopilotCols = [
            'autopilot_enabled' => ['boolean', 0], 'autopilot_admin_id' => ['integer_nullable', null],
            'autopilot_max_replies' => ['integer', 3], 'autopilot_delay_min_sec' => ['integer', 180],
            'autopilot_delay_max_sec' => ['integer', 900], 'autopilot_allowed_depts' => ['text', null],
            'autopilot_blocked_depts' => ['text', null], 'autopilot_blocked_topics' => ['text', null],
            'autopilot_max_urgency' => ['string_col', 'High'], 'autopilot_max_sentiment' => ['integer', 7],
            'autopilot_only_first_reply' => ['boolean', 1], 'autopilot_tone' => ['string_col', 'Friendly'],
            'autopilot_cron_max_per_run' => ['integer', 5], 'autopilot_tag_skipped' => ['boolean', 1],
            'autopilot_draft_mode'       => ['boolean', 0],
            'autopilot_cron_last_run_at' => ['timestamp', null], 'autopilot_cron_last_message' => ['text', null],
        ];
        foreach ($autopilotCols as $col => [$type, $default]) {
            try { Capsule::table('tblsahdevcli_settings')->select($col)->first(); } catch (\Exception $e) {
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
                } catch (\Exception $ex) {}
            }
        }
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_autopilot_log')) {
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
        } catch (\Throwable $e) {}

        $settings = (array) Capsule::table('tblsahdevcli_settings')->first();
        $successMsg = '';
        $errorMsg = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_autopilot'])) {
            check_token('WHMCS.admin.default');
            try {
                // Mode, identity, limits, delay, department filters and safety thresholds are Sahdev Cloud settings.
                Capsule::table('tblsahdevcli_settings')->where('id', 1)->update([
                    'autopilot_max_urgency'       => in_array($_POST['autopilot_max_urgency'] ?? '', ['Low','Medium','High','Critical']) ? $_POST['autopilot_max_urgency'] : 'High',
                    'autopilot_tone'              => in_array($_POST['autopilot_tone'] ?? '', ['Professional','Technical','Friendly','Strict']) ? $_POST['autopilot_tone'] : 'Friendly',
                    'autopilot_draft_mode'        => !empty($_POST['autopilot_draft_mode']) ? 1 : 0,
                    'updated_at'                  => \Carbon\Carbon::now(),
                ]);
                $successMsg = 'Autopilot settings saved successfully.';
                $settings = (array) Capsule::table('tblsahdevcli_settings')->first();
            } catch (\Throwable $e) {
                $errorMsg = $e->getMessage();
            }
        }

        // Recent autopilot log
        $recentLog = Capsule::table('tblsahdevcli_autopilot_log as al')
            ->leftJoin('tbltickets as t', 't.id', '=', 'al.ticket_id')
            ->select('al.*', 't.tid as ticket_tid', 't.title as ticket_title')
            ->orderBy('al.id', 'desc')
            ->limit(50)
            ->get();

        $actionUrl = htmlspecialchars($this->moduleVars['modulelink']) . '&action=autopilot';
        $csrfToken = generate_token('form');

        ob_start();
        ?>
        <?php echo $this->getNavigationMarkup('autopilot'); ?>

        <style>
            .autopilot-card { background: var(--sdv-bg-surface, #fff); border-radius:8px; box-shadow:0 2px 8px rgba(0,0,0,.06); padding:22px 28px; margin-bottom:22px; }
            .autopilot-card h4 { margin-top:0; margin-bottom:16px; color: var(--sdv-text-primary, #333); font-size:15px; font-weight:700; border-bottom: 1px solid #f0f0f0; padding-bottom:10px; }
            .autopilot-card h4 i { margin-right:7px; }
            .ap-master-switch { display:flex; align-items:center; gap:14px; padding:18px 22px; background: linear-gradient(90deg,#0d6efd10,#0d6efd05); border-radius:8px; margin-bottom:22px; border: 1px solid #0d6efd30; }
            .ap-master-switch .ap-toggle-label { font-size:17px; font-weight:700; color: #0d6efd; }
            .ap-badge-on  { background: #198754; color: #fff; padding:3px 10px; border-radius:12px; font-size:12px; }
            .ap-badge-off { background: #6c757d; color: #fff; padding:3px 10px; border-radius:12px; font-size:12px; }
            .ap-dept-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(200px,1fr)); gap:8px; max-height:220px; overflow-y:auto; padding:8px; background: var(--sdv-bg-nested, #f8f9fa); border-radius:6px; border: 1px solid #dee2e6; }
            .ap-dept-check { display:flex; align-items:center; gap:6px; font-size:13px; padding:4px 0; }
            .ap-log-table { font-size:12px; }
            .ap-log-replied { color: #198754; font-weight:600; }
            .ap-log-skipped { color: #6c757d; }
        </style>

        <div class="sahdev-page-container">
            <h2 style="margin-bottom:4px;"><i class="fas fa-robot"></i> Autopilot Mode</h2>
            <p class="text-muted" style="margin-bottom:20px;">Automatically reply to qualifying tickets via the cron job. Reuses the existing insights analysis — no extra AI credits are spent on analysis.</p>

            <?php if ($successMsg): ?><div class="alert alert-success"><?php echo htmlspecialchars($successMsg); ?></div><?php endif; ?>
            <?php if ($errorMsg): ?><div class="alert alert-danger"><?php echo htmlspecialchars($errorMsg); ?></div><?php endif; ?>

            <?php $apOn = !empty($settings['autopilot_enabled']); ?>
            <div class="ap-master-switch">
                <div>
                    <div class="ap-toggle-label"><i class="fas fa-robot"></i> Autopilot Auto-Reply <span class="<?php echo $apOn ? 'ap-badge-on':'ap-badge-off'; ?>"><?php echo $apOn ? 'ENABLED':'DISABLED'; ?></span></div>
                    <div class="text-muted" style="font-size:13px;">The mode, reply identity, limits, delay, department filters and safety thresholds are set in Sahdev Cloud.</div>
                </div>
                <div style="margin-left:auto;"><?php echo \SahdevCloud\Lib\Cloud\BridgePage::cloudButton('Autopilot in Sahdev Cloud', '/portal/sahdev/ticket_ai/autopilot'); ?></div>
            </div>

            <form method="post" action="<?php echo $actionUrl; ?>">
                <?php echo $csrfToken; ?>
                <input type="hidden" name="save_autopilot" value="1">
                <div class="autopilot-card">
                    <h4><i class="fas fa-sliders-h"></i> This install</h4>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label>Reply tone</label>
                                <select name="autopilot_tone" class="form-control">
                                    <?php foreach (['Professional','Technical','Friendly','Strict'] as $t): ?>
                                        <option <?php echo (($settings['autopilot_tone'] ?? 'Friendly') === $t) ? 'selected' : ''; ?>><?php echo $t; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label>Maximum allowed urgency level</label>
                                <select name="autopilot_max_urgency" class="form-control">
                                    <?php foreach (['Low','Medium','High','Critical'] as $u): ?>
                                        <option <?php echo (($settings['autopilot_max_urgency'] ?? 'High') === $u) ? 'selected' : ''; ?>><?php echo $u; ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="help-block">Tickets at higher urgency than this will be skipped and left for human support.</p>
                            </div>
                        </div>
                    </div>
                    <div class="form-group">
                        <label style="margin:0;display:flex;align-items:flex-start;gap:10px;cursor:pointer;">
                            <input type="checkbox" name="autopilot_draft_mode" value="1" <?php echo !empty($settings['autopilot_draft_mode']) ? 'checked' : ''; ?> style="margin-top:3px">
                            <div>
                                <strong><i class="fas fa-edit" style="color: #f39c12"></i> Draft Mode — Post Internal Notes Instead of Public Replies</strong><br>
                                <small class="text-muted">When enabled, Autopilot will create a private admin note prefixed with <code>🤖 Sahdev Autopilot Draft</code> instead of sending a live reply to the client. Use this to review AI responses before publishing.</small>
                            </div>
                        </label>
                    </div>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save</button>
                </div>
            </form>

            <hr style="margin:40px 0;">

            <!-- Manual Test Runner -->
            <div class="autopilot-card" style="border-left: 4px solid #f39c12;">
                <h4><i class="fas fa-vial"></i> Manual Autopilot Test Runner</h4>
                <p class="text-muted" style="margin-bottom:15px;">Force Autopilot to attempt a reply on a specific ticket right now. This skips the cron job and replies immediately if eligible.</p>
                <div class="form-inline" style="display:flex; gap:10px; align-items:center;">
                    <input type="number" id="ap_test_ticket_id" class="form-control" placeholder="Ticket ID (e.g. 1234)" style="width:200px;">
                    <div class="checkbox" style="margin:0; padding-top:4px;">
                        <label>
                            <input type="checkbox" id="ap_test_bypass" value="1"> Bypass Safety Rules (urgency/sentiment)
                        </label>
                    </div>
                    <button type="button" class="btn btn-warning" id="btn_run_ap_test"><i class="fas fa-play"></i> Run Test</button>
                </div>
                <div id="ap_test_result" style="display:none; margin-top:15px; padding:12px; border-radius:6px; font-size:13px; background: var(--sdv-bg-nested, #f8f9fa); border: 1px solid var(--sdv-border, #ddd);"></div>
            </div>

            <!-- Status & Run Log -->
            <div class="autopilot-card" style="margin-top:28px;">
                <h4><i class="fas fa-history"></i> Autopilot Run Log
                    <?php if (!empty($settings['autopilot_cron_last_run_at'])): ?>
                        <small class="text-muted" style="font-weight:400;font-size:12px;"> — Last run: <?php echo htmlspecialchars($settings['autopilot_cron_last_run_at']); ?> | <?php echo htmlspecialchars($settings['autopilot_cron_last_message'] ?? ''); ?></small>
                    <?php endif; ?>
                </h4>

                <?php if ($recentLog->count() === 0): ?>
                    <p class="text-muted">No autopilot activity yet. Enable autopilot and run the cron job.</p>
                <?php else: ?>
                    <div style="overflow-x:auto;">
                    <table class="table table-condensed table-striped ap-log-table">
                        <thead><tr><th>Time</th><th>Ticket</th><th>Decision</th><th>Reason</th><th>Tokens</th></tr></thead>
                        <tbody>
                        <?php foreach ($recentLog as $log): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($log->created_at); ?></td>
                                <td>
                                    <?php if ($log->ticket_tid): ?>
                                        <a href="<?php echo $GLOBALS['CONFIG']['SystemURL'] ?? ''; ?>/admin/supporttickets.php?action=view&id=<?php echo htmlspecialchars($log->ticket_id); ?>" target="_blank">
                                            #<?php echo htmlspecialchars($log->ticket_tid); ?>
                                        </a>
                                        <?php echo $log->ticket_title ? ' — ' . htmlspecialchars(substr($log->ticket_title, 0, 50)) : ''; ?>
                                    <?php else: ?>
                                        ID #<?php echo (int)$log->ticket_id; ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($log->ai_decision === 'replied'): ?>
                                        <span class="ap-log-replied"><i class="fas fa-check-circle"></i> replied</span>
                                    <?php else: ?>
                                        <span class="ap-log-skipped"><i class="fas fa-minus-circle"></i> <?php echo htmlspecialchars($log->ai_decision); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($log->skip_reason ?? '—'); ?></td>
                                <td><?php echo $log->tokens_used ? number_format((int)$log->tokens_used) : '—'; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <script>
        document.getElementById('btn_run_ap_test').addEventListener('click', function() {
            var tid = document.getElementById('ap_test_ticket_id').value;
            var bypass = document.getElementById('ap_test_bypass').checked ? '1' : '0';
            var out = document.getElementById('ap_test_result');
            
            if (!tid) {
                alert('Please enter a Ticket ID.');
                return;
            }

            this.disabled = true;
            this.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Running...';
            out.style.display = 'block';
            out.innerHTML = 'Executing test run...';
            out.style.borderLeft = '4px solid #ddd';

            var data = new URLSearchParams();
            data.append('action', 'autopilot_test_run');
            data.append('force_ticket_id', tid);
            data.append('bypass_safety', bypass);

            fetch('<?php echo htmlspecialchars($this->moduleVars['modulelink']); ?>&sahdev_act=ajax_handler', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: data.toString()
            })
            .then(r => r.json())
            .then(res => {
                let html = '';
                if (res.status === 'success') {
                    out.style.borderLeft = '4px solid #198754';
                    html = '<strong style="color: #198754;"><i class="fas fa-check-circle"></i> Success:</strong> ' + res.message;
                    if (res.preview) {
                        html += '<hr style="margin:10px 0;"><pre style="margin:0; background: transparent; border: none; padding:0; white-space:pre-wrap; font-family:inherit;">' + res.preview + '</pre>';
                    }
                } else {
                    out.style.borderLeft = '4px solid #dc3545';
                    html = '<strong style="color: #dc3545;"><i class="fas fa-times-circle"></i> Error/Skipped:</strong> ' + (res.message || 'Unknown error');
                }
                out.innerHTML = html;
            })
            .catch(err => {
                out.style.borderLeft = '4px solid #dc3545';
                out.innerHTML = '<strong style="color: #dc3545;"><i class="fas fa-times-circle"></i> Exception:</strong> ' + err;
            })
            .finally(() => {
                this.disabled = false;
                this.innerHTML = '<i class="fas fa-play"></i> Run Test';
            });
        });
        </script>

        <?php
        return ob_get_clean();
    }

    public function logs_maintenance()
    {
        $adminId = (int) ($_SESSION['adminid'] ?? 0);
        if ($adminId <= 0) {
            return '<div class="alert alert-danger">Not logged in.</div>';
        }

        $successMessage = '';
        $errorMessage = '';

        $logTables = [
            'tblsahdevcli_tool_runs' => 'Tool Execution Raw Logs',
            'tblsahdevcli_audit_trail' => 'AI Audit Trail (General)',
            'tblsahdevcli_autopilot_log' => 'Autopilot Run Logs',
            'tblsahdevcli_tool_suggestions' => 'Tool Suggestions AI Checks'
        ];

        $selectedTable = $_GET['log_table'] ?? $_POST['log_table'] ?? 'tblsahdevcli_tool_runs';
        if (!isset($logTables[$selectedTable])) {
            $selectedTable = 'tblsahdevcli_tool_runs';
        }

        // 1. Check Schema for the table
        $tableExists = true;
        try {
            Capsule::table($selectedTable)->first();
        } catch (\Exception $e) {
            $tableExists = false;
        }

        // 2. Handle POST Actions
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tableExists) {
            check_token('WHMCS.admin.default');

            if (isset($_POST['delete_logs'])) {
                $days = (int)($_POST['delete_days'] ?? -1);
                try {
                    if ($days === 0) {
                        Capsule::table($selectedTable)->truncate();
                        $successMessage = "All records truncated successfully from {$selectedTable}.";
                    } elseif ($days > 0) {
                        $cutoffDate = \Carbon\Carbon::now()->subDays($days);
                        $deleted = Capsule::table($selectedTable)
                            ->where('created_at', '<', $cutoffDate)
                            ->delete();
                        $successMessage = "Deleted {$deleted} records older than {$days} days from {$selectedTable}.";
                    }
                } catch (\Exception $e) {
                    $errorMessage = "Deletion failed: " . $e->getMessage();
                }
            }

            if (isset($_POST['download_logs'])) {
                $format = $_POST['download_format'] ?? 'json';
                $days = (int)($_POST['download_days'] ?? 0);
                
                try {
                    $query = Capsule::table($selectedTable)->orderBy('id', 'desc');
                    if ($days > 0) {
                        $query->where('created_at', '>=', \Carbon\Carbon::now()->subDays($days));
                    }
                    $results = $query->get();

                    if ($format === 'csv') {
                        header('Content-Type: text/csv');
                        header('Content-Disposition: attachment;filename="' . $selectedTable . '_' . date('Ymd_His') . '.csv"');
                        $out = fopen('php://output', 'w');
                        $first = true;
                        foreach ($results as $row) {
                            $rowArr = (array) $row;
                            if ($first) {
                                fputcsv($out, array_keys($rowArr));
                                $first = false;
                            }
                            fputcsv($out, array_values($rowArr));
                        }
                        fclose($out);
                        exit;
                    } else {
                        header('Content-Type: application/json');
                        header('Content-Disposition: attachment;filename="' . $selectedTable . '_' . date('Ymd_His') . '.json"');
                        echo json_encode($results, JSON_PRETTY_PRINT);
                        exit;
                    }
                } catch (\Exception $e) {
                    $errorMessage = "Download failed: " . $e->getMessage();
                }
            }
        }

        // 3. Fetch Paginated Data
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = 50;
        $offset = ($page - 1) * $limit;
        
        $results = [];
        $totalRecords = 0;
        $totalPages = 1;
        $columns = [];

        if ($tableExists) {
            try {
                $totalRecords = Capsule::table($selectedTable)->count();
                $totalPages = ceil($totalRecords / $limit) ?: 1;
                $results = Capsule::table($selectedTable)
                    ->orderBy('id', 'desc')
                    ->offset($offset)
                    ->limit($limit)
                    ->get();
                
                if (count($results) > 0) {
                    $columns = array_keys((array)$results[0]);
                }
            } catch (\Exception $e) {
                $errorMessage = "Error fetching data: " . $e->getMessage();
            }
        } else {
            $errorMessage = "Table {$selectedTable} does not exist in the database.";
        }

        // 4. Render HTML
        $csrfToken = generate_token("form");
        $actionUrl = htmlspecialchars($this->moduleVars['modulelink']) . '&action=logs_maintenance';
        
        ob_start();
        ?>
        <style>
            .log-table-wrapper { width: 100%; overflow-x: auto; background: var(--sdv-bg-surface, #fff); border: 1px solid var(--sdv-border, #ddd); padding: 15px; border-radius: 6px; }
            .log-table th { background: var(--sdv-bg-nested, #f8f9fa); border-bottom: 2px solid var(--sdv-border, #ddd); padding: 10px; white-space: nowrap; }
            .log-table td { padding: 8px 10px; border-bottom: 1px solid var(--sdv-border, #eee); vertical-align: top; max-width: 300px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .log-table-row:hover td { background-color: #f1f8ff; }
            .log-td-expandable { cursor: pointer; color: #0d6efd; text-decoration: underline; font-family: monospace; font-size: 12px; }
            .modal-content-pre { background: #1e1e1e; color: #d4d4d4; padding: 15px; border-radius: 4px; overflow-x: auto; max-height: 500px; }
        </style>

        <?php echo $this->getNavigationMarkup('logs_maintenance'); ?>
        <div class="sahdev-page-container" style="max-width: 100% !important;">

            <div class="row">
                <div class="col-md-9">
                    <h2 style="margin-top:0;">Logs & Maintenance</h2>
                    <p class="text-muted">Inspect raw API execution outputs, track Autopilot behavior, and clean up historical module data to free up database space.</p>
                </div>
            </div>

            <?php if ($successMessage): ?>
                <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($successMessage); ?></div>
            <?php endif; ?>
            <?php if ($errorMessage): ?>
                <div class="alert alert-danger"><i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($errorMessage); ?></div>
            <?php endif; ?>

            <!-- Table Selector & Actions -->
            <div style="background: var(--sdv-bg-nested, #f8f9fa); padding: 15px; border-radius: 6px; border: 1px solid #e9ecef; margin-bottom: 20px;">
                <div class="row">
                    <!-- Left: Selector -->
                    <div class="col-md-4">
                        <form method="get" action="" class="form-inline">
                            <input type="hidden" name="module" value="sahdevcloud">
                            <input type="hidden" name="action" value="logs_maintenance">
                            <label><strong>Select Log to View:</strong></label><br>
                            <select name="log_table" class="form-control" onchange="this.form.submit()" style="max-width:300px;">
                                <?php foreach ($logTables as $tbl => $label): ?>
                                    <option value="<?php echo $tbl; ?>" <?php echo $tbl === $selectedTable ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($label); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                    </div>

                    <!-- Right: Maintenance Actions -->
                    <div class="col-md-8 text-right" style="border-left: 1px solid var(--sdv-border, #ddd);">
                        <form method="post" action="<?php echo $actionUrl; ?>&log_table=<?php echo $selectedTable; ?>" class="form-inline" style="display:inline-block; margin-right: 15px;">
                            <?php echo $csrfToken; ?>
                            <label><strong>Export Data:</strong></label><br>
                            <select name="download_days" class="form-control input-sm">
                                <option value="0">All Time</option>
                                <option value="7">Last 7 Days</option>
                                <option value="30">Last 30 Days</option>
                            </select>
                            <select name="download_format" class="form-control input-sm">
                                <option value="json">JSON</option>
                                <option value="csv">CSV</option>
                            </select>
                            <button type="submit" name="download_logs" class="btn btn-default btn-sm"><i class="fas fa-download"></i> Download</button>
                        </form>

                        <form method="post" action="<?php echo $actionUrl; ?>&log_table=<?php echo $selectedTable; ?>" class="form-inline" style="display:inline-block;" onsubmit="return confirm('Are you sure you want to permanently delete these logs?');">
                            <?php echo $csrfToken; ?>
                            <label><strong>Cleanup Table:</strong></label><br>
                            <select name="delete_days" class="form-control input-sm">
                                <option value="-1">-- select age --</option>
                                <option value="30">Older than 30 Days</option>
                                <option value="7">Older than 7 Days</option>
                                <option value="0">TRUNCATE ENTIRE TABLE</option>
                            </select>
                            <button type="submit" name="delete_logs" class="btn btn-danger btn-sm"><i class="fas fa-trash"></i> Delete Clean</button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- Pagination -->
            <div style="display:flex; justify-content: space-between; align-items:center; margin-bottom: 10px;">
                <div>
                    <strong>Total Records:</strong> <?php echo number_format($totalRecords); ?> 
                    | <strong>Page:</strong> <?php echo $page; ?> of <?php echo $totalPages; ?>
                </div>
                <div>
                    <?php if ($page > 1): ?>
                        <a href="<?php echo $actionUrl; ?>&log_table=<?php echo $selectedTable; ?>&page=<?php echo $page - 1; ?>" class="btn btn-default btn-sm"><i class="fas fa-chevron-left"></i> Prev</a>
                    <?php endif; ?>
                    <?php if ($page < $totalPages): ?>
                        <a href="<?php echo $actionUrl; ?>&log_table=<?php echo $selectedTable; ?>&page=<?php echo $page + 1; ?>" class="btn btn-default btn-sm">Next <i class="fas fa-chevron-right"></i></a>
                    <?php endif; ?>
                </div>
            </div>

            <!-- The Grid -->
            <div class="log-table-wrapper">
                <?php if (count($results) > 0): ?>
                    <table class="table log-table">
                        <thead>
                            <tr>
                                <?php foreach ($columns as $col): ?>
                                    <th><?php echo htmlspecialchars($col); ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($results as $row): ?>
                                <tr class="log-table-row">
                                    <?php foreach ($columns as $col): ?>
                                        <?php 
                                            // Format cell content
                                            $val = $row->$col;
                                            $isLargeText = false;
                                            $preview = htmlspecialchars((string)$val);
                                            
                                            // Handle JSON or long text
                                            if (is_string($val) && (strpos($val, '{') === 0 || strpos($val, '[') === 0 || strlen($val) > 80)) {
                                                $isLargeText = true;
                                                $preview = htmlspecialchars(substr($val, 0, 80)) . '...';
                                            }
                                        ?>
                                        <td>
                                            <?php if ($isLargeText): ?>
                                                <span class="log-td-expandable" onclick="viewLogModal(this)" data-full="<?php echo base64_encode((string)$val); ?>"><?php echo $preview; ?></span>
                                            <?php else: ?>
                                                <?php echo $preview; ?>
                                            <?php endif; ?>
                                        </td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div style="padding: 30px; text-align: center; color: var(--sdv-text-muted, #777);">
                        <i class="fas fa-inbox fa-3x" style="color: #ddd; margin-bottom:15px; display:block;"></i>
                        No records found in <?php echo htmlspecialchars($selectedTable); ?>.
                    </div>
                <?php endif; ?>
            </div>

        </div>

        <!-- Raw View Modal -->
        <div class="modal fade" id="logViewModal" tabindex="-1" role="dialog" aria-hidden="true">
            <div class="modal-dialog modal-lg" style="width: 90%; max-width: 1200px;">
                <div class="modal-content">
                    <div class="modal-header">
                        <button type="button" class="close" data-dismiss="modal" aria-hidden="true">&times;</button>
                        <h4 class="modal-title">Raw Log Data Viewer</h4>
                    </div>
                    <div class="modal-body" style="background: var(--sdv-bg-nested, #f8f9fa);">
                        <pre class="modal-content-pre" id="logViewRawOutput"></pre>
                    </div>
                </div>
            </div>
        </div>

        <script>
        function viewLogModal(el) {
            var rawBase64 = el.getAttribute('data-full');
            var rawText = '';
            try {
                // b64 decode
                rawText = decodeURIComponent(escape(window.atob(rawBase64)));
                // Attempt JSON prettify
                var parsed = JSON.parse(rawText);
                rawText = JSON.stringify(parsed, null, 2);
            } catch (e) {
                // Keep raw text if not JSON or decode fails
            }
            document.getElementById('logViewRawOutput').textContent = rawText;
            $('#logViewModal').modal('show');
        }
        </script>

        <?php
        return ob_get_clean();
    }

    /**
     * Incident & Server Monitoring Center Dashboard
     */
    public function incidents(): string
    {
        $adminId = (int) ($_SESSION['adminid'] ?? 0);
        require_once dirname(__DIR__) . '/lib/ServerTelemetryService.php';
        require_once dirname(__DIR__) . '/lib/IncidentDetectionService.php';
        require_once dirname(__DIR__) . '/lib/PermissionService.php';
        \SahdevCloud\Lib\PermissionService::ensureSchema();

        $canViewTelemetry = \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_TELEMETRY_VIEW);
        $canManageIncidents = \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_INCIDENTS_MANAGE);
        $canAccessServer = \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_SERVER_ACCESS);
        $canManageSettings = \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_SETTINGS_MANAGE);

        if (!$canViewTelemetry && !$canManageIncidents) {
            return $this->getNavigationMarkup('incidents') . '<div class="alert alert-danger" style="margin:20px;"><i class="fas fa-lock"></i> Access Denied: Your WHMCS admin role does not have permission to access Incident & Server Monitoring.</div>';
        }

        $actionUrl = htmlspecialchars($this->moduleVars['modulelink']) . '&action=incidents';
        $csrfToken = generate_token("form");
        $successMessage = '';
        $errorMessage = '';

        // Handle POST Actions
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            check_token("form");

            if (isset($_POST['trigger_server_poll']) && ($canViewTelemetry || $canManageIncidents)) {
                try {
                    $pollRes = \SahdevCloud\Lib\ServerTelemetryService::pollActiveServers(true);
                    $successMessage = "Polled {$pollRes['polled']} server(s) successfully.";
                } catch (\Throwable $e) {
                    $errorMessage = "Error polling servers: " . $e->getMessage();
                }
            } elseif (isset($_POST['trigger_cluster_eval']) && $canManageIncidents) {
                try {
                    $evalRes = \SahdevCloud\Lib\IncidentDetectionService::evaluateClusters();
                    $successMessage = "Incident evaluation completed. Scanned {$evalRes['tickets_scanned']} ticket(s), found {$evalRes['clusters_found']} cluster(s).";
                } catch (\Throwable $e) {
                    $errorMessage = "Error evaluating incidents: " . $e->getMessage();
                }
            } elseif (isset($_POST['update_incident_status']) && $canManageIncidents) {
                $incId = (int) ($_POST['incident_id'] ?? 0);
                $newStatus = trim((string) ($_POST['new_status'] ?? 'Active'));
                if ($incId > 0 && in_array($newStatus, ['Active', 'Investigating', 'Monitoring', 'Resolved'])) {
                    $upData = ['status' => $newStatus, 'updated_at' => \Carbon\Carbon::now()];
                    if ($newStatus === 'Resolved') {
                        $upData['resolved_at'] = \Carbon\Carbon::now();
                    }
                    Capsule::table('tblsahdevcli_incidents')->where('id', $incId)->update($upData);
                    $successMessage = "Incident #{$incId} status updated to {$newStatus}.";
                }
            } elseif (isset($_POST['apply_broadcast_reply']) && $canManageIncidents) {
                $incId = (int) ($_POST['incident_id'] ?? 0);
                $replyBody = trim((string) ($_POST['broadcast_message'] ?? ''));
                $inc = Capsule::table('tblsahdevcli_incidents')->where('id', $incId)->first();
                if ($inc && $replyBody !== '') {
                    $ticketIds = !empty($inc->ticket_ids_json) ? json_decode($inc->ticket_ids_json, true) : [];
                    $repliedCount = 0;
                    $adminUser = 'System';
                    try {
                        $adminUser = Capsule::table('tbladmins')->where('id', (int) ($_SESSION['adminid'] ?? 1))->value('username') ?: 'System';
                    } catch (\Throwable $e) {}

                    foreach ($ticketIds as $tid) {
                        try {
                            Capsule::table('tblticketreplies')->insert([
                                'tid' => (int) $tid,
                                'admin' => $adminUser,
                                'date' => \Carbon\Carbon::now(),
                                'message' => $replyBody,
                                'rating' => 0,
                            ]);
                            Capsule::table('tbltickets')->where('id', (int) $tid)->update([
                                'status' => 'Answered',
                                'lastreply' => \Carbon\Carbon::now(),
                            ]);
                            $repliedCount++;
                        } catch (\Throwable $e) {}
                    }
                    $successMessage = "Broadcast reply posted to {$repliedCount} ticket(s) under Incident {$inc->incident_num}.";
                }
            } elseif (isset($_POST['save_server_monitoring']) && ($canManageSettings || $canManageIncidents)) {
                $monitoredInput = (array) ($_POST['monitored_servers'] ?? []);
                $rolesInput = (array) ($_POST['server_roles'] ?? []);

                $allDbServers = Capsule::table('tblservers')->where('disabled', 0)->get();
                foreach ($allDbServers as $srvObj) {
                    $srvId = (int) $srvObj->id;
                    $isMon = isset($monitoredInput[$srvId]) ? 1 : 0;
                    $roleVal = (string) ($rolesInput[$srvId] ?? 'auto');
                    if (!in_array($roleVal, ['auto', 'root', 'reseller', 'vps_node', 'plesk', 'directadmin'])) {
                        $roleVal = 'auto';
                    }

                    Capsule::table('tblsahdevcli_server_telemetry')->updateOrInsert(
                        ['server_id' => $srvId],
                        [
                            'server_name' => (string) ($srvObj->name ?? 'Server #' . $srvId),
                            'server_host' => (string) ($srvObj->hostname ?: $srvObj->ipaddress),
                            'server_type' => (string) ($srvObj->type ?? 'cpanel'),
                            'server_role' => $roleVal,
                            'is_monitored' => $isMon,
                            'updated_at' => \Carbon\Carbon::now(),
                        ]
                    );
                }
                $successMessage = "Server monitoring settings and role assignments saved successfully.";
            }
        }

        // Fetch Incidents
        $activeIncidents = Capsule::table('tblsahdevcli_incidents')
            ->whereIn('status', ['Active', 'Investigating', 'Monitoring'])
            ->orderBy('id', 'desc')
            ->get();

        $resolvedIncidents = Capsule::table('tblsahdevcli_incidents')
            ->where('status', 'Resolved')
            ->orderBy('id', 'desc')
            ->limit(10)
            ->get();

        // Fetch Server Telemetry
        \SahdevCloud\Lib\ServerTelemetryService::ensureSchema();
        try {
            $servers = Capsule::table('tblservers as s')
                ->leftJoin('tblsahdevcli_server_telemetry as st', 's.id', '=', 'st.server_id')
                ->where('s.disabled', 0)
                ->select(
                    's.id as server_id',
                    's.name as server_name',
                    's.hostname',
                    's.ipaddress',
                    's.type as server_type',
                    's.username',
                    Capsule::raw('COALESCE(st.server_role, "auto") as server_role'),
                    Capsule::raw('COALESCE(st.is_monitored, 1) as is_monitored'),
                    'st.server_load',
                    'st.is_reachable',
                    'st.reachability_error',
                    'st.accounts_data_json',
                    'st.server_stats_json',
                    'st.last_polled_at'
                )
                ->get();
        } catch (\Throwable $ex) {
            \SahdevCloud\Lib\ServerTelemetryService::ensureSchema();
            $servers = Capsule::table('tblservers as s')
                ->leftJoin('tblsahdevcli_server_telemetry as st', 's.id', '=', 'st.server_id')
                ->where('s.disabled', 0)
                ->select(
                    's.id as server_id',
                    's.name as server_name',
                    's.hostname',
                    's.ipaddress',
                    's.type as server_type',
                    's.username',
                    'st.server_load',
                    'st.is_reachable',
                    'st.reachability_error',
                    'st.accounts_data_json',
                    'st.server_stats_json',
                    'st.last_polled_at'
                )
                ->get();
        }

        $totalServers = $servers->count();
        $monitoredServersCount = $servers->filter(function($s) { return !isset($s->is_monitored) || (int)$s->is_monitored === 1; })->count();
        $reachableServers = $servers->where('is_reachable', 1)->count();
        $totalIncidentsCount = $activeIncidents->count();

        ob_start();
        ?>
        <div class="sahdev-container">
            <?php echo $this->getNavigationMarkup('incidents'); ?>

            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
                <div>
                    <h2 style="margin: 0; font-size: 22px; color: var(--sdv-text-primary, #1a202c); font-weight: 700;">
                        <i class="fas fa-satellite-dish" style="color: #20c997;"></i> Incident & Server Monitoring Center
                    </h2>
                    <p class="text-muted" style="margin: 5px 0 0 0; font-size: 13px;">
                        Real-time reseller-safe server health, automated outage surge detection, and 1-click broadcast replies.
                    </p>
                </div>
                <div style="display: flex; gap: 10px;">
                    <?php if ($canManageSettings || $canManageIncidents): ?>
                        <button type="button" class="btn btn-default btn-sm" data-toggle="modal" data-target="#modalServerMonitoring">
                            <i class="fas fa-sliders-h"></i> Manage Servers & Roles
                        </button>
                    <?php endif; ?>
                    <form method="post" action="<?php echo $actionUrl; ?>" style="display:inline;">
                        <?php echo $csrfToken; ?>
                        <button type="submit" name="trigger_server_poll" value="1" class="btn btn-primary btn-sm">
                            <i class="fas fa-sync-alt"></i> Poll Servers Now
                        </button>
                    </form>
                    <?php if ($canManageIncidents): ?>
                        <form method="post" action="<?php echo $actionUrl; ?>" style="display:inline;">
                            <?php echo $csrfToken; ?>
                            <button type="submit" name="trigger_cluster_eval" value="1" class="btn btn-success btn-sm">
                                <i class="fas fa-search"></i> Scan Incident Surges
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($successMessage): ?>
                <div class="alert alert-success alert-dismissible" role="alert" style="margin-bottom: 20px;">
                    <button type="button" class="close" data-dismiss="alert"><span aria-hidden="true">&times;</span></button>
                    <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($successMessage); ?>
                </div>
            <?php endif; ?>

            <?php if ($errorMessage): ?>
                <div class="alert alert-danger alert-dismissible" role="alert" style="margin-bottom: 20px;">
                    <button type="button" class="close" data-dismiss="alert"><span aria-hidden="true">&times;</span></button>
                    <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($errorMessage); ?>
                </div>
            <?php endif; ?>

            <!-- Metrics Overview -->
            <div class="row" style="margin-bottom: 20px;">
                <div class="col-md-4">
                    <div style="background: var(--sdv-bg-surface, #fff); border: 1px solid var(--sdv-border, #e2e8f0); border-left: 4px solid #e53e3e; border-radius: 6px; padding: 15px;">
                        <div style="font-size: 11px; text-transform: uppercase; color: var(--sdv-text-muted, #718096); font-weight: 700;">Active Incidents</div>
                        <div style="font-size: 24px; font-weight: 800; color: var(--sdv-text-primary, #1a202c); margin: 4px 0;">
                            <?php echo $totalIncidentsCount; ?>
                        </div>
                        <div style="font-size: 12px; color: var(--sdv-text-muted, #718096);">
                            <?php echo $totalIncidentsCount === 0 ? 'All systems operating normally' : "{$totalIncidentsCount} active event(s) detected"; ?>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div style="background: var(--sdv-bg-surface, #fff); border: 1px solid var(--sdv-border, #e2e8f0); border-left: 4px solid #3182ce; border-radius: 6px; padding: 15px;">
                        <div style="font-size: 11px; text-transform: uppercase; color: var(--sdv-text-muted, #718096); font-weight: 700;">Monitored Servers</div>
                        <div style="font-size: 24px; font-weight: 800; color: var(--sdv-text-primary, #1a202c); margin: 4px 0;">
                            <?php echo $reachableServers; ?> / <?php echo $monitoredServersCount; ?> <span style="font-size: 13px; font-weight: normal; color: var(--sdv-text-muted, #718096);">(Total: <?php echo $totalServers; ?>)</span>
                        </div>
                        <div style="font-size: 12px; color: var(--sdv-text-muted, #718096);">
                            Reachable & responsive
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div style="background: var(--sdv-bg-surface, #fff); border: 1px solid var(--sdv-border, #e2e8f0); border-left: 4px solid #805ad5; border-radius: 6px; padding: 15px;">
                        <div style="font-size: 11px; text-transform: uppercase; color: var(--sdv-text-muted, #718096); font-weight: 700;">Multi-Panel Telemetry</div>
                        <div style="font-size: 16px; font-weight: 700; color: var(--sdv-text-primary, #2d3748); margin: 8px 0;">
                            cPanel • Virtualizor • Plesk
                        </div>
                        <div style="font-size: 12px; color: var(--sdv-text-muted, #718096);">
                            Real-time service daemons & mount points
                        </div>
                    </div>
                </div>
            </div>

            <!-- Active Incidents Section -->
            <div class="panel panel-default" style="border-radius: 6px; border: 1px solid var(--sdv-border, #e2e8f0); margin-bottom: 25px;">
                <div class="panel-heading" style="background: var(--sdv-bg-surface, #fff); border-bottom: 2px solid #e53e3e; font-weight: 700; color: #e53e3e;">
                    <i class="fas fa-exclamation-circle"></i> Active Outages & Surges (<?php echo $totalIncidentsCount; ?>)
                </div>
                <div class="panel-body">
                    <?php if ($activeIncidents->isEmpty()): ?>
                        <div style="text-align: center; padding: 30px 15px; color: var(--sdv-text-muted, #718096);">
                            <i class="fas fa-shield-alt" style="font-size: 40px; color: #48bb78; margin-bottom: 10px; display: block;"></i>
                            <strong>No active incidents detected.</strong> All ticket flows and server health baselines are normal.
                        </div>
                    <?php else: ?>
                        <?php foreach ($activeIncidents as $inc): ?>
                            <?php 
                                $ticketIds = !empty($inc->ticket_ids_json) ? json_decode($inc->ticket_ids_json, true) : [];
                                $ticketCount = is_array($ticketIds) ? count($ticketIds) : 0;
                            ?>
                            <div style="background: #fffaf0; border: 1px solid #feebc8; border-left: 4px solid #dd6b20; border-radius: 6px; padding: 15px; margin-bottom: 15px;">
                                <div style="display: flex; justify-content: space-between; align-items: flex-start;">
                                    <div>
                                        <span class="label label-danger" style="font-size: 11px;"><?php echo htmlspecialchars($inc->severity); ?></span>
                                        <span class="label label-warning" style="font-size: 11px;"><?php echo htmlspecialchars($inc->status); ?></span>
                                        <strong style="font-size: 16px; margin-left: 8px; color: var(--sdv-text-primary, #2d3748);">
                                            [<?php echo htmlspecialchars($inc->incident_num); ?>] <?php echo \SahdevCloud\Lib\DisplayText::label($inc->title); ?>
                                        </strong>
                                        <div style="font-size: 12px; color: var(--sdv-text-muted, #718096); margin-top: 4px;">
                                            Detected: <?php echo htmlspecialchars(substr($inc->detected_at, 0, 16)); ?> | 
                                            Target: <strong><?php echo htmlspecialchars($inc->server_name ?: 'General Infrastructure'); ?></strong> | 
                                            Clustered Tickets: <strong><?php echo $ticketCount; ?> ticket(s)</strong>
                                        </div>
                                    </div>
                                    <form method="post" action="<?php echo $actionUrl; ?>">
                                        <?php echo $csrfToken; ?>
                                        <input type="hidden" name="incident_id" value="<?php echo $inc->id; ?>" />
                                        <button type="submit" name="resolve_incident" value="1" class="btn btn-default btn-xs" onclick="return confirm('Mark this incident as resolved?');">
                                            <i class="fas fa-check"></i> Mark Resolved
                                        </button>
                                    </form>
                                </div>

                                <?php if (!empty($inc->root_cause_summary)): ?>
                                    <div style="margin-top: 10px; font-size: 13px; color: var(--sdv-text-secondary, #4a5568);">
                                        <strong>AI Diagnosis:</strong> <?php echo nl2br(htmlspecialchars($inc->root_cause_summary)); ?>
                                    </div>
                                <?php endif; ?>

                                        <?php if (!empty($inc->broadcast_template)): ?>
                                            <div style="margin-top: 12px; background: var(--sdv-bg-surface, #fff); border: 1px solid var(--sdv-border, #edf2f7); border-radius: 5px; padding: 10px;">
                                                <div style="font-size: 12px; font-weight: 700; color: #2b6cb0; margin-bottom: 5px;">
                                                    <i class="fas fa-bullhorn"></i> Proposed Broadcast / Mass Reply:
                                                </div>
                                                <pre style="font-size: 12px; background: var(--sdv-bg-nested, #f7fafc); padding: 8px; border-radius: 4px; margin-bottom: 8px; white-space: pre-wrap;"><?php echo htmlspecialchars($inc->broadcast_template); ?></pre>
                                                
                                                <?php if ($canManageIncidents): ?>
                                                    <form method="post" action="<?php echo $actionUrl; ?>" onsubmit="return confirm('Broadcast this reply to all <?php echo $ticketCount; ?> affected tickets?');">
                                                        <?php echo $csrfToken; ?>
                                                        <input type="hidden" name="incident_id" value="<?php echo $inc->id; ?>" />
                                                        <button type="submit" name="apply_broadcast_reply" value="1" class="btn btn-primary btn-xs">
                                                            <i class="fas fa-paper-plane"></i> 1-Click Broadcast Reply to All <?php echo $ticketCount; ?> Tickets
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Monitored Servers Grid -->
                    <div class="panel panel-default" style="border-radius: 6px; border: 1px solid var(--sdv-border, #e2e8f0);">
                        <div class="panel-heading" style="background: var(--sdv-bg-surface, #fff); border-bottom: 2px solid #3182ce; font-weight: 700; color: #2b6cb0;">
                            <i class="fas fa-server"></i> Monitored Hosting Servers & Control Panels (<?php echo $totalServers; ?>)
                        </div>
                        <div class="panel-body">
                            <?php if ($servers->isEmpty()): ?>
                                <p class="text-muted">No active servers found in WHMCS.</p>
                            <?php else: ?>
                                <div class="row" style="display: flex; flex-wrap: wrap; gap: 15px;">
                                    <?php foreach ($servers as $srv): ?>
                                        <?php 
                                            $isReachable = !empty($srv->is_reachable);
                                            $isMonitored = !isset($srv->is_monitored) || (int) $srv->is_monitored === 1;
                                            $accounts = !empty($srv->accounts_data_json) ? json_decode($srv->accounts_data_json, true) : [];
                                            $acctCount = is_array($accounts) ? count($accounts) : 0;
                                            $load = (string) ($srv->server_load ?? 'N/A');
                                            $lastPolled = !empty($srv->last_polled_at) ? substr((string)$srv->last_polled_at, 0, 16) : 'Never';
                                            
                                            // Determine Server Role Badge
                                            $resolvedRole = (string) ($srv->server_role ?? 'auto');
                                            if ($resolvedRole === 'auto' || empty($resolvedRole)) {
                                                $resolvedRole = \SahdevCloud\Lib\ServerTelemetryService::detectServerRole($srv);
                                            }

                                            $roleBadgeHtml = '';
                                            if ($resolvedRole === 'root') {
                                                $roleBadgeHtml = '<span class="label" style="background: #1a365d; color: #fff; font-size: 10px; padding: 2px 6px; border-radius: 3px;" title="Root Administrator Access"><i class="fas fa-shield-alt"></i> ROOT SERVER</span>';
                                            } elseif ($resolvedRole === 'reseller') {
                                                $roleBadgeHtml = '<span class="label" style="background: #553c9e; color: #fff; font-size: 10px; padding: 2px 6px; border-radius: 3px;" title="WHM Reseller Account"><i class="fas fa-server"></i> RESELLER WHM</span>';
                                            } elseif ($resolvedRole === 'vps_node') {
                                                $roleBadgeHtml = '<span class="label" style="background: #234e52; color: #fff; font-size: 10px; padding: 2px 6px; border-radius: 3px;" title="Virtualizor VPS Node"><i class="fas fa-network-wired"></i> VPS NODE</span>';
                                            } else {
                                                $roleBadgeHtml = '<span class="label label-info" style="font-size: 10px; padding: 2px 6px;">' . strtoupper(htmlspecialchars($srv->server_type ?: 'cPanel')) . '</span>';
                                            }

                                            $statsPayload = !empty($srv->server_stats_json) ? json_decode($srv->server_stats_json, true) : [];
                                            $servicesList = $statsPayload['services'] ?? [];
                                            $disksList = $statsPayload['disks'] ?? [];
                                            
                                            // Categorized Flagged Warnings
                                            $serviceOutages = $statsPayload['flagged_service_outages'] ?? [];
                                            $systemWarnings = $statsPayload['flagged_system_warnings'] ?? [];
                                            $accountNotices = $statsPayload['flagged_account_notices'] ?? [];

                                            // Graceful backward compatibility
                                            if (empty($serviceOutages) && empty($systemWarnings) && !empty($statsPayload['flagged_items'])) {
                                                foreach ($statsPayload['flagged_items'] as $item) {
                                                    if (strpos($item, 'Account') !== false) {
                                                        $accountNotices[] = $item;
                                                    } elseif (strpos($item, 'DOWN') !== false || strpos($item, 'unreachable') !== false || strpos($item, 'Critical') !== false) {
                                                        $serviceOutages[] = $item;
                                                    } else {
                                                        $systemWarnings[] = $item;
                                                    }
                                                }
                                            }
                                            
                                            // Build unified items table (Services + System metrics + Disks)
                                            $tableRows = [];

                                            // 1. Services
                                            foreach ($servicesList as $s) {
                                                $tableRows[] = [
                                                    'name' => $s['name'] ?? 'Service',
                                                    'details' => $s['details'] ?? ($s['version'] ?? 'up'),
                                                    'status' => $s['status'] ?? 'ok',
                                                    'message' => $s['message'] ?? ("“" . ($s['name'] ?? 'Service') . "” is ok."),
                                                ];
                                            }

                                            // 2. System Metrics
                                            if (isset($statsPayload['cpu_count'])) {
                                                $tableRows[] = [
                                                    'name' => 'CPUs',
                                                    'details' => (string)$statsPayload['cpu_count'],
                                                    'status' => 'ok',
                                                    'message' => '“CPUs” is ok.',
                                                ];
                                            }
                                            if (isset($statsPayload['memory_used_percent'])) {
                                                $memVal = round((float) $statsPayload['memory_used_percent'], 2);
                                                $tableRows[] = [
                                                    'name' => 'Memory',
                                                    'details' => "{$memVal}%",
                                                    'status' => $memVal >= 90 ? 'critical' : ($memVal >= 80 ? 'warning' : 'ok'),
                                                    'message' => "“Memory” is " . ($memVal >= 80 ? 'reporting high utilization.' : 'ok.'),
                                                ];
                                            }
                                            if (isset($statsPayload['swap_used_percent'])) {
                                                $swapVal = round((float) $statsPayload['swap_used_percent'], 2);
                                                $tableRows[] = [
                                                    'name' => 'Swap',
                                                    'details' => "{$swapVal}%",
                                                    'status' => $swapVal >= 80 ? 'warning' : 'ok',
                                                    'message' => "“Swap” is " . ($swapVal >= 80 ? 'reporting warnings.' : 'ok.'),
                                                ];
                                            }

                                            // 3. Disks
                                            foreach ($disksList as $d) {
                                                $tableRows[] = [
                                                    'name' => $d['name'] ?? ("Disk " . ($d['mount'] ?? '')),
                                                    'details' => $d['details'] ?? (($d['percent'] ?? '0') . '%'),
                                                    'status' => $d['status'] ?? 'ok',
                                                    'message' => $d['message'] ?? ("“Disk " . ($d['mount'] ?? '') . "” is ok."),
                                                ];
                                            }

                                            $totalItemsCount = count($tableRows);
                                            $hasOutages = !empty($serviceOutages);
                                            $hasWarnings = !empty($systemWarnings);
                                            $hasIssues = $hasOutages || $hasWarnings;

                                            $cardBorder = !$isReachable ? '#feb2b2' : ($hasOutages ? '#feb2b2' : ($hasWarnings ? '#fbd38d' : '#e2e8f0'));
                                            $cardTopBorder = !$isReachable ? '#e53e3e' : ($hasOutages ? '#e53e3e' : ($hasWarnings ? '#dd6b20' : '#38a169'));
                                        ?>
                                        <div style="flex: 1; min-width: 320px; max-width: 460px; background: var(--sdv-bg-surface, #fff); border: 1px solid <?php echo $cardBorder; ?>; border-top: 3px solid <?php echo $cardTopBorder; ?>; border-radius: 6px; padding: 14px; display: flex; flex-direction: column; justify-content: space-between;">
                                            <div>
                                                <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 8px;">
                                                    <div>
                                                        <div style="display: flex; align-items: center; gap: 6px;">
                                                            <strong style="font-size: 15px; color: var(--sdv-text-primary, #2d3748);"><?php echo htmlspecialchars($srv->server_name); ?></strong>
                                                            <?php echo $roleBadgeHtml; ?>
                                                        </div>
                                                        <div style="font-size: 12px; color: var(--sdv-text-muted, #718096);"><?php echo htmlspecialchars($srv->hostname ?: $srv->ipaddress); ?></div>
                                                    </div>
                                                    <div style="display: flex; align-items: center; gap: 6px;">
                                                        <?php if ($canAccessServer): ?>
                                                            <a href="<?php echo htmlspecialchars(\SahdevCloud\Lib\ServerTelemetryService::getServerAccessUrl((int)$srv->server_id)); ?>" target="_blank" class="btn btn-default btn-xs" style="font-size: 11px; font-weight: 600;" title="Single Sign-On to Server Control Panel">
                                                                <i class="fas fa-sign-in-alt"></i> Log in to WHM
                                                            </a>
                                                        <?php endif; ?>
                                                        <?php if (!$isMonitored): ?>
                                                            <span class="label label-default" style="background: var(--sdv-bg-nested, #edf2f7); color: var(--sdv-text-muted, #718096);" title="Polling Paused in Cron"><i class="fas fa-pause"></i> Paused</span>
                                                        <?php elseif ($isReachable && !$hasOutages): ?>
                                                            <span class="label label-success"><i class="fas fa-check"></i> Online</span>
                                                        <?php elseif ($isReachable && $hasOutages): ?>
                                                            <span class="label label-warning"><i class="fas fa-exclamation-triangle"></i> Degraded</span>
                                                        <?php else: ?>
                                                            <span class="label label-danger"><i class="fas fa-times"></i> Offline</span>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>

                                                <div style="font-size: 12px; margin: 8px 0; display: flex; justify-content: space-between; background: var(--sdv-bg-nested, #f7fafc); padding: 6px 10px; border-radius: 4px;">
                                                    <div><strong>Load:</strong> <?php echo htmlspecialchars($load); ?></div>
                                                    <div><strong>Type:</strong> <?php echo strtoupper(htmlspecialchars($srv->server_type ?: 'cPanel')); ?></div>
                                                    <div><strong>Accounts/VPS:</strong> <?php echo $acctCount; ?></div>
                                                </div>

                                                <!-- Tier 1: Service Outages (Top Priority - Red) -->
                                                <?php if (!empty($serviceOutages)): ?>
                                                    <div style="background: #fff5f5; border: 1px solid #feb2b2; border-radius: 6px; padding: 8px 10px; margin: 8px 0;">
                                                        <strong style="font-size: 11px; color: #c53030; text-transform: uppercase; display: block; margin-bottom: 4px;">
                                                            <i class="fas fa-fire"></i> Service Outages (<?php echo count($serviceOutages); ?>)
                                                        </strong>
                                                        <?php foreach ($serviceOutages as $outage): ?>
                                                            <div style="font-size: 12px; color: #9b2c2c; font-weight: 600; margin-bottom: 2px;">
                                                                <?php echo htmlspecialchars($outage); ?>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php endif; ?>

                                                <!-- Tier 2: System Health Warnings (Medium Priority - Orange) -->
                                                <?php if (!empty($systemWarnings)): ?>
                                                    <div style="background: #fffaf0; border: 1px solid #feebc8; border-radius: 6px; padding: 8px 10px; margin: 8px 0;">
                                                        <strong style="font-size: 11px; color: #c05621; text-transform: uppercase; display: block; margin-bottom: 4px;">
                                                            <i class="fas fa-exclamation-triangle"></i> System Warnings (<?php echo count($systemWarnings); ?>)
                                                        </strong>
                                                        <?php foreach ($systemWarnings as $warn): ?>
                                                            <div style="font-size: 12px; color: #7b341e; margin-bottom: 2px;">
                                                                <?php echo htmlspecialchars($warn); ?>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php endif; ?>

                                                <!-- Tier 3: Client Account Quota Notices (Low Priority - Collapsible) -->
                                                <?php if (!empty($accountNotices)): ?>
                                                    <div style="margin: 6px 0;">
                                                        <span class="label label-default" style="font-size: 11px; background: var(--sdv-bg-nested, #edf2f7); color: var(--sdv-text-secondary, #4a5568); border: 1px solid var(--sdv-border, #cbd5e0); cursor: pointer; display: inline-block;" data-toggle="collapse" data-target="#acctNotice<?php echo $srv->server_id; ?>">
                                                            <i class="fas fa-user-clock"></i> <?php echo count($accountNotices); ?> Account Quota Notices <i class="fas fa-caret-down"></i>
                                                        </span>
                                                        <div class="collapse" id="acctNotice<?php echo $srv->server_id; ?>" style="margin-top: 4px; font-size: 11px; color: var(--sdv-text-muted, #718096); background: var(--sdv-bg-nested, #f7fafc); padding: 6px 8px; border-radius: 4px; max-height: 110px; overflow-y: auto; border: 1px solid var(--sdv-border, #e2e8f0);">
                                                            <?php foreach ($accountNotices as $notice): ?>
                                                                <div style="margin-bottom: 2px;">• <?php echo htmlspecialchars($notice); ?></div>
                                                            <?php endforeach; ?>
                                                        </div>
                                                    </div>
                                                <?php elseif ($totalItemsCount > 0 && !$hasIssues): ?>
                                                    <div style="font-size: 11px; color: #276749; background: #f0fff4; border: 1px solid #c6f6d5; border-radius: 4px; padding: 4px 8px; margin: 6px 0;">
                                                        <i class="fas fa-check-circle"></i> All <?php echo $totalItemsCount; ?> monitored services & partitions operational.
                                                    </div>
                                                <?php endif; ?>

                                                <?php if (!$isReachable && !empty($srv->reachability_error)): ?>
                                                    <div class="text-danger" style="font-size: 11px; margin: 6px 0;">
                                                        <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($srv->reachability_error); ?>
                                                    </div>
                                                <?php endif; ?>

                                                <!-- Collapsible Service Information Table -->
                                                <?php if ($totalItemsCount > 0): ?>
                                                    <div style="margin-top: 8px;">
                                                        <button class="btn btn-default btn-xs" type="button" data-toggle="collapse" data-target="#srvCollapse<?php echo $srv->server_id; ?>" style="width: 100%; text-align: left; display: flex; justify-content: space-between; align-items: center; background: var(--sdv-bg-nested, #f8fafc); font-size: 11px; font-weight: 600; color: var(--sdv-text-secondary, #4a5568);">
                                                            <span><i class="fas fa-list-ul"></i> Service Information (<?php echo $totalItemsCount; ?>)</span>
                                                            <i class="fas fa-chevron-down"></i>
                                                        </button>

                                                        <div class="collapse" id="srvCollapse<?php echo $srv->server_id; ?>" style="margin-top: 6px; max-height: 280px; overflow-y: auto; border: 1px solid var(--sdv-border, #edf2f7); border-radius: 4px;">
                                                            <table class="table table-condensed table-striped" style="font-size: 11px; margin-bottom: 0;">
                                                                <thead>
                                                                    <tr style="background: var(--sdv-bg-nested, #edf2f7); color: var(--sdv-text-secondary, #4a5568);">
                                                                        <th>Service / Resource</th>
                                                                        <th>Details</th>
                                                                        <th>Status</th>
                                                                    </tr>
                                                                </thead>
                                                                <tbody>
                                                                    <?php foreach ($tableRows as $row): ?>
                                                                        <?php 
                                                                            $st = $row['status'] ?? 'ok';
                                                                            $stColor = ($st === 'critical') ? '#e53e3e' : (($st === 'warning') ? '#dd6b20' : '#38a169');
                                                                            $stIcon = ($st === 'critical') ? 'fa-times-circle' : (($st === 'warning') ? 'fa-exclamation-circle' : 'fa-check-circle');
                                                                        ?>
                                                                        <tr>
                                                                            <td><strong><?php echo htmlspecialchars($row['name']); ?></strong></td>
                                                                            <td><?php echo htmlspecialchars($row['details']); ?></td>
                                                                            <td style="color:  <?php echo $stColor; ?>; font-weight: <?php echo $st !== 'ok' ? '600' : 'normal'; ?>;">
                                                                                <i class="fas <?php echo $stIcon; ?>"></i> <?php echo htmlspecialchars($row['message']); ?>
                                                                            </td>
                                                                        </tr>
                                                                    <?php endforeach; ?>
                                                                </tbody>
                                                            </table>
                                                        </div>
                                                    </div>
                                                <?php endif; ?>
                                            </div>

                                            <div style="font-size: 11px; color: var(--sdv-text-muted, #a0aec0); margin-top: 10px; border-top: 1px solid #f0f4f8; padding-top: 6px;">
                                                Last Polled: <?php echo htmlspecialchars($lastPolled); ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Modal: Manage Monitored Servers & Roles -->
                    <div class="modal fade" id="modalServerMonitoring" tabindex="-1" role="dialog">
                        <div class="modal-dialog modal-lg" role="document">
                            <div class="modal-content">
                                <form method="post" action="<?php echo $actionUrl; ?>">
                                    <?php echo $csrfToken; ?>
                                    <input type="hidden" name="save_server_monitoring" value="1" />
                                    
                                    <div class="modal-header" style="background: var(--sdv-bg-nested, #f8fafc); border-bottom: 1px solid var(--sdv-border, #e2e8f0);">
                                        <button type="button" class="close" data-dismiss="modal">&times;</button>
                                        <h4 class="modal-title" style="font-weight: 700; color: var(--sdv-text-primary, #2d3748);">
                                            <i class="fas fa-sliders-h" style="color: #3182ce;"></i> Manage Server Telemetry & Roles
                                        </h4>
                                    </div>
                                    
                                    <div class="modal-body" style="max-height: 500px; overflow-y: auto;">
                                        <p class="text-muted" style="font-size: 13px; margin-bottom: 15px;">
                                            Select which servers should be actively polled during cron and assign custom server roles (e.g. Root Administrator vs Reseller WHM vs Virtualizor Node).
                                        </p>

                                        <div style="margin-bottom: 12px; display: flex; gap: 8px;">
                                            <button type="button" class="btn btn-default btn-xs" onclick="$('.srv-chk').prop('checked', true);">
                                                <i class="fas fa-check-square"></i> Select All
                                            </button>
                                            <button type="button" class="btn btn-default btn-xs" onclick="$('.srv-chk').prop('checked', false);">
                                                <i class="fas fa-square"></i> Deselect All
                                            </button>
                                        </div>

                                        <table class="table table-striped table-bordered" style="font-size: 12px;">
                                            <thead>
                                                <tr style="background: var(--sdv-bg-nested, #edf2f7); color: var(--sdv-text-secondary, #4a5568);">
                                                    <th style="width: 40px; text-align: center;">Poll</th>
                                                    <th>Server Name & Host</th>
                                                    <th>Type</th>
                                                    <th style="width: 200px;">Server Role</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($servers as $sObj): ?>
                                                    <?php 
                                                        $sId = (int) $sObj->server_id;
                                                        $isMon = !isset($sObj->is_monitored) || (int) $sObj->is_monitored === 1;
                                                        $curRole = (string) ($sObj->server_role ?? 'auto');
                                                    ?>
                                                    <tr>
                                                        <td style="text-align: center; vertical-align: middle;">
                                                            <input type="checkbox" name="monitored_servers[<?php echo $sId; ?>]" value="1" class="srv-chk" <?php echo $isMon ? 'checked' : ''; ?> />
                                                        </td>
                                                        <td>
                                                            <strong><?php echo htmlspecialchars($sObj->server_name); ?></strong>
                                                            <div style="font-size: 11px; color: var(--sdv-text-muted, #718096);"><?php echo htmlspecialchars($sObj->hostname ?: $sObj->ipaddress); ?></div>
                                                        </td>
                                                        <td style="vertical-align: middle;">
                                                            <span class="label label-default"><?php echo strtoupper(htmlspecialchars($sObj->server_type ?: 'cpanel')); ?></span>
                                                        </td>
                                                        <td style="vertical-align: middle;">
                                                            <select name="server_roles[<?php echo $sId; ?>]" class="form-control input-sm">
                                                                <option value="auto" <?php echo $curRole === 'auto' ? 'selected' : ''; ?>>Auto-Detect</option>
                                                                <option value="root" <?php echo $curRole === 'root' ? 'selected' : ''; ?>>Root Server</option>
                                                                <option value="reseller" <?php echo $curRole === 'reseller' ? 'selected' : ''; ?>>Reseller WHM</option>
                                                                <option value="vps_node" <?php echo $curRole === 'vps_node' ? 'selected' : ''; ?>>Virtualizor VPS Node</option>
                                                                <option value="plesk" <?php echo $curRole === 'plesk' ? 'selected' : ''; ?>>Plesk Server</option>
                                                                <option value="directadmin" <?php echo $curRole === 'directadmin' ? 'selected' : ''; ?>>DirectAdmin</option>
                                                            </select>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                    
                                    <div class="modal-footer" style="background: var(--sdv-bg-nested, #f8fafc); border-top: 1px solid var(--sdv-border, #e2e8f0);">
                                        <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                                        <button type="submit" class="btn btn-primary">
                                            <i class="fas fa-save"></i> Save Preferences
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>

                </div>
                <?php
                return ob_get_clean();
    }

    /**
     * Role-Based Access Control (RBAC) Management Center.
     * Allows administrators to configure which WHMCS Admin Roles have access to
     * Server Telemetry, WHM SSO, Ticket AI, Diagnostics, Incidents, and Settings.
     *
     * @return string
     */
    public function permissions()
    {
        $adminId = (int) ($_SESSION['adminid'] ?? 0);
        require_once dirname(__DIR__) . '/lib/PermissionService.php';
        \SahdevCloud\Lib\PermissionService::ensureSchema();

        if (!\SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_SETTINGS_MANAGE)) {
            return $this->getNavigationMarkup('settings') . '<div class="alert alert-danger" style="margin:20px;"><i class="fas fa-lock"></i> Access Denied: Your WHMCS admin role does not have permission to manage Role Permissions.</div>';
        }

        $csrfToken = generate_token("form");
        $successMessage = '';
        $errorMessage = '';
        $actionUrl = htmlspecialchars($this->moduleVars['modulelink']) . '&action=permissions';

        $allRoles = \SahdevCloud\Lib\PermissionService::getAllRoles();
        $definitions = \SahdevCloud\Lib\PermissionService::getPermissionDefinitions();

        // Extract flat list of all permission keys
        $allPermKeys = [];
        foreach ($definitions as $catKey => $cat) {
            foreach ($cat['permissions'] as $pKey => $pDef) {
                $allPermKeys[] = $pKey;
            }
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            check_token("form");

            if (isset($_POST['save_role_permissions'])) {
                try {
                    $postedPerms = (array) ($_POST['role_perms'] ?? []);
                    foreach ($allRoles as $role) {
                        $rId = (int) $role['id'];
                        $roleMap = [];
                        foreach ($allPermKeys as $pKey) {
                            $roleMap[$pKey] = !empty($postedPerms[$rId][$pKey]);
                        }
                        // Super Admin role (1) always retains settings_manage
                        if ($rId === 1) {
                            $roleMap[\SahdevCloud\Lib\PermissionService::PERM_SETTINGS_MANAGE] = true;
                        }
                        \SahdevCloud\Lib\PermissionService::saveRolePermissions($rId, $roleMap);
                    }
                    $successMessage = 'Role permissions successfully saved.';
                } catch (\Throwable $e) {
                    $errorMessage = 'Failed to save permissions: ' . $e->getMessage();
                }
            } elseif (isset($_POST['reset_role_defaults'])) {
                try {
                    foreach ($allRoles as $role) {
                        $defaults = \SahdevCloud\Lib\PermissionService::getDefaultPermissionsForRole((int) $role['id'], (string) $role['name']);
                        \SahdevCloud\Lib\PermissionService::saveRolePermissions((int) $role['id'], $defaults);
                    }
                    $successMessage = 'Role permissions reset to recommended security defaults.';
                } catch (\Throwable $e) {
                    $errorMessage = 'Failed to reset permissions: ' . $e->getMessage();
                }
            }
        }

        // Load active permissions for each role
        $rolePermissionsMap = [];
        foreach ($allRoles as $role) {
            $rolePermissionsMap[$role['id']] = \SahdevCloud\Lib\PermissionService::getRolePermissions((int) $role['id']);
        }

        ob_start();
        ?>
        <div class="sahdev-page-container" style="max-width: 1400px; margin: 0 auto; padding: 20px;">
            <?php echo $this->getNavigationMarkup('permissions'); ?>

            <?php if ($successMessage): ?>
                <div class="alert alert-success" style="border-left: 4px solid #38a169; box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-bottom: 20px;">
                    <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($successMessage); ?>
                </div>
            <?php endif; ?>

            <?php if ($errorMessage): ?>
                <div class="alert alert-danger" style="border-left: 4px solid #e53e3e; box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-bottom: 20px;">
                    <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($errorMessage); ?>
                </div>
            <?php endif; ?>

            <!-- Header Card -->
            <div style="background: var(--sdv-bg-surface, #fff); border: 1px solid var(--sdv-border, #e2e8f0); border-radius: 8px; padding: 24px; margin-bottom: 25px; box-shadow: 0 1px 3px rgba(0,0,0,0.03);">
                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px;">
                    <div>
                        <h3 style="margin: 0 0 6px 0; font-size: 20px; font-weight: 700; color: var(--sdv-text-primary, #1a202c);">
                            <i class="fas fa-user-shield" style="color: #3182ce;"></i> Role-Based Access Control (RBAC) & Feature Permissions
                        </h3>
                        <p style="margin: 0; font-size: 13px; color: var(--sdv-text-muted, #718096); max-width: 850px;">
                            Configure granular feature access for each WHMCS Admin Role group. Restrict server health metrics, WHM single-sign-on access, diagnostics tools, and intelligence data from sales or billing operators to prevent data leaks and unauthorized access.
                        </p>
                    </div>
                    <div style="display: flex; gap: 10px;">
                        <span class="label label-info" style="font-size: 12px; padding: 6px 12px; display: inline-flex; align-items: center; gap: 6px;">
                            <i class="fas fa-shield-alt"></i> <?php echo count($allRoles); ?> Admin Role Groups
                        </span>
                    </div>
                </div>
            </div>

            <!-- Permissions Form -->
            <form method="post" action="<?php echo $actionUrl; ?>">
                <?php echo $csrfToken; ?>

                <div style="background: var(--sdv-bg-surface, #fff); border: 1px solid var(--sdv-border, #e2e8f0); border-radius: 8px; overflow: hidden; box-shadow: 0 1px 3px rgba(0,0,0,0.03); margin-bottom: 25px;">
                    <div style="overflow-x: auto;">
                        <table class="table table-hover" style="margin-bottom: 0; vertical-align: middle;">
                            <thead>
                                <tr style="background: var(--sdv-bg-nested, #f8fafc); border-bottom: 2px solid var(--sdv-border, #e2e8f0);">
                                    <th style="min-width: 320px; padding: 14px 18px; font-size: 13px; color: var(--sdv-text-primary, #2d3748);">
                                        Feature / Permission Capability
                                    </th>
                                    <th style="width: 90px; text-align: center; padding: 14px 10px; font-size: 12px; color: var(--sdv-text-muted, #718096);">
                                        Risk
                                    </th>
                                    <?php foreach ($allRoles as $role): ?>
                                        <?php 
                                            $isSuper = ((int)$role['id'] === 1 || stripos($role['name'], 'admin') !== false);
                                            $headerBg = $isSuper ? '#edf2f7' : '#f8fafc';
                                        ?>
                                        <th style="min-width: 140px; text-align: center; padding: 14px 10px; background:  <?php echo $headerBg; ?>;">
                                            <div style="font-size: 13px; font-weight: 700; color: var(--sdv-text-primary, #2d3748);">
                                                <?php if ($isSuper): ?><i class="fas fa-crown" style="color: #d69e2e;"></i> <?php endif; ?>
                                                <?php echo htmlspecialchars($role['name']); ?>
                                            </div>
                                            <div style="font-size: 11px; font-weight: 400; color: var(--sdv-text-muted, #718096); margin-top: 2px;">
                                                <?php echo $role['admin_count']; ?> operator<?php echo $role['admin_count'] === 1 ? '' : 's'; ?>
                                            </div>
                                        </th>
                                    <?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($definitions as $catKey => $category): ?>
                                    <!-- Category Header Row -->
                                    <tr style="background: var(--sdv-bg-nested, #edf2f7); border-top: 2px solid var(--sdv-border, #e2e8f0);">
                                        <td colspan="<?php echo count($allRoles) + 2; ?>" style="padding: 10px 18px; font-weight: 700; font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px; color: var(--sdv-text-secondary, #4a5568);">
                                            <i class="fas <?php echo htmlspecialchars($category['category_icon']); ?>" style="color: #3182ce; margin-right: 6px;"></i>
                                            <?php echo htmlspecialchars($category['category_label']); ?>
                                        </td>
                                    </tr>

                                    <?php foreach ($category['permissions'] as $pKey => $pDef): ?>
                                        <?php 
                                            $risk = $pDef['risk'] ?? 'low';
                                            $riskBadge = '';
                                            if ($risk === 'critical') {
                                                $riskBadge = '<span class="label label-danger" style="font-size: 10px;">Critical</span>';
                                            } elseif ($risk === 'high') {
                                                $riskBadge = '<span class="label label-warning" style="font-size: 10px; background: #dd6b20;">High</span>';
                                            } elseif ($risk === 'medium') {
                                                $riskBadge = '<span class="label label-info" style="font-size: 10px; background: #3182ce;">Medium</span>';
                                            } else {
                                                $riskBadge = '<span class="label label-default" style="font-size: 10px; background: var(--sdv-bg-nested, #e2e8f0); color: var(--sdv-text-secondary, #4a5568);">Low</span>';
                                            }
                                        ?>
                                        <tr style="border-bottom: 1px solid var(--sdv-border, #edf2f7);">
                                            <td style="padding: 12px 18px;">
                                                <strong style="font-size: 13px; color: var(--sdv-text-primary, #2d3748); display: block; margin-bottom: 2px;">
                                                    <?php echo htmlspecialchars($pDef['label']); ?>
                                                </strong>
                                                <span style="font-size: 12px; color: var(--sdv-text-muted, #718096); line-height: 1.4; display: block;">
                                                    <?php echo htmlspecialchars($pDef['description']); ?>
                                                </span>
                                            </td>
                                            <td style="text-align: center; vertical-align: middle; padding: 10px;">
                                                <?php echo $riskBadge; ?>
                                            </td>
                                            <?php foreach ($allRoles as $role): ?>
                                                <?php 
                                                    $rId = (int) $role['id'];
                                                    $isChecked = !empty($rolePermissionsMap[$rId][$pKey]);
                                                    $isLocked = ($rId === 1 && $pKey === \SahdevCloud\Lib\PermissionService::PERM_SETTINGS_MANAGE);
                                                ?>
                                                <td style="text-align: center; vertical-align: middle; padding: 10px;">
                                                    <?php if ($isLocked): ?>
                                                        <input type="hidden" name="role_perms[<?php echo $rId; ?>][<?php echo $pKey; ?>]" value="1" />
                                                        <span class="label label-success" style="font-size: 11px; padding: 4px 8px;" title="Super Administrator always has settings access">
                                                            <i class="fas fa-lock"></i> Always
                                                        </span>
                                                    <?php else: ?>
                                                        <input type="checkbox" 
                                                               name="role_perms[<?php echo $rId; ?>][<?php echo $pKey; ?>]" 
                                                               value="1" 
                                                               style="width: 17px; height: 17px; cursor: pointer; accent-color: #3182ce;" 
                                                               <?php echo $isChecked ? 'checked' : ''; ?> />
                                                    <?php endif; ?>
                                                </td>
                                            <?php endforeach; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Footer Action Bar -->
                <div style="display: flex; justify-content: space-between; align-items: center; background: var(--sdv-bg-surface, #fff); border: 1px solid var(--sdv-border, #e2e8f0); border-radius: 8px; padding: 16px 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.03);">
                    <div>
                        <button type="submit" name="reset_role_defaults" value="1" class="btn btn-default" onclick="return confirm('Reset all permissions to recommended defaults for each role?');">
                            <i class="fas fa-undo"></i> Reset to Recommended Defaults
                        </button>
                    </div>
                    <div style="display: flex; gap: 10px;">
                        <button type="submit" name="save_role_permissions" value="1" class="btn btn-primary btn-lg" style="font-size: 14px; font-weight: 600; padding: 8px 24px;">
                            <i class="fas fa-save"></i> Save Role Permissions
                        </button>
                    </div>
                </div>
            </form>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Admin Ops Copilot: Command center, live safe ops execution, rollback journal, and visitor chat takeover.
     */
    public function copilot_access()
    {
        $adminId = (int) ($_SESSION['adminid'] ?? 0);
        return $this->getNavigationMarkup('copilot_access') . \SahdevCloud\Lib\CopilotAdminPages::access($this->moduleVars['modulelink'], $adminId);
    }

    public function admin_copilot()
    {
        $adminId = (int) ($_SESSION['adminid'] ?? 0);
        require_once dirname(__DIR__) . '/lib/PermissionService.php';
        require_once dirname(__DIR__) . '/lib/SafeOpsService.php';
        require_once dirname(__DIR__) . '/lib/ChatService.php';
        require_once dirname(__DIR__) . '/lib/SchemaManager.php';
        \SahdevCloud\Lib\SchemaManager::ensureAll();

        if (!\SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_COPILOT_USE)) {
            return $this->getNavigationMarkup('admin_copilot') . '<div class="sahdev-page-container"><div class="alert alert-danger">Access Denied: You do not have permission to access Admin Ops Copilot.</div></div>';
        }

        $activeSubTab = $_GET['subtab'] ?? 'console';
        $actionUrl = htmlspecialchars($this->moduleVars['modulelink']) . '&action=admin_copilot';
        $copilotToken = function_exists('generate_token') ? generate_token('plain') : ($_SESSION['token'] ?? '');

        // Load active session
        $sessionUuid = $_GET['session'] ?? null;
        $session = \SahdevCloud\Lib\ChatService::getOrCreateAdminSession($adminId, $sessionUuid);
        $activeSessionUuid = $session['session_uuid'];
        $sessionId = (int) $session['id'];

        $recentSessions = Capsule::table('tblsahdevcli_chat_sessions')
            ->where('session_type', 'admin_copilot')
            ->where('admin_id', $adminId)
            ->orderBy('id', 'desc')
            ->limit(10)
            ->get();

        $messages = \SahdevCloud\Lib\ChatService::getSessionMessages($sessionId, 50);

        // Only operators with audit/settings access may inspect other admins' evidence.
        $journalQuery = Capsule::table('tblsahdevcli_ops_journal');
        if (!\SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_AUDIT_MANAGE) && !\SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_SETTINGS_MANAGE)) $journalQuery->where('admin_id', $adminId);
        $journal = $journalQuery
            ->orderBy('id', 'desc')
            ->limit(50)
            ->get();

        // Active visitor chats
        $visitorChats = Capsule::table('tblsahdevcli_chat_sessions')
            ->where('id', '>', \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE) ? 0 : PHP_INT_MAX)
            ->where('session_type', 'client_livechat')
            ->whereIn('status', ['active', 'taken_over'])
            ->orderBy('last_message_at', 'desc')
            ->get();

        $settings = Capsule::table('tblsahdevcli_settings')->first();
        $providerName = "Default Routing";
        $targetCopilotId = (int) ($settings->copilot_primary_provider_id ?? 0);
        if ($targetCopilotId <= 0) {
            $targetCopilotId = (int) ($settings->primary_provider_id ?? 0);
        }
        if ($targetCopilotId > 0) {
            $p = Capsule::table('tblsahdevcli_providers')->where('id', $targetCopilotId)->first();
            if ($p) $providerName = $p->name . ' (' . ($p->model_name ?: $p->provider_type) . ')';
        }

        ob_start();
        ?>
        <style>
            .copilot-container {
                display: flex;
                gap: 20px;
                min-height: 650px;
                background: var(--sdv-bg-surface, #fff);
                border: 1px solid var(--sdv-border, #e2e8f0);
                border-radius: 10px;
                overflow: hidden;
                box-shadow: 0 4px 12px rgba(0,0,0,0.03);
            }
            .copilot-sidebar {
                width: 260px;
                background: var(--sdv-bg-nested, #f8fafc);
                border-right: 1px solid var(--sdv-border, #e2e8f0);
                padding: 16px;
                display: flex;
                flex-direction: column;
            }
            .copilot-chat-area {
                flex: 1;
                display: flex;
                flex-direction: column;
                background: var(--sdv-bg-surface, #fff);
            }
            .copilot-header {
                padding: 14px 20px;
                border-bottom: 1px solid var(--sdv-border, #edf2f7);
                display: flex;
                justify-content: space-between;
                align-items: center;
                background: var(--sdv-bg-surface, #fff);
            }
            .copilot-messages {
                flex: 1;
                padding: 20px;
                overflow-y: auto;
                max-height: 520px;
                display: flex;
                flex-direction: column;
                gap: 15px;
                background: var(--sdv-bg-surface, #fcfdfe);
            }
            .copilot-bubble {
                max-width: 80%;
                padding: 12px 16px;
                border-radius: 12px;
                font-size: 13.5px;
                line-height: 1.5;
            }
            .bubble-user {
                align-self: flex-end;
                background: #0d6efd;
                color: #fff;
                border-bottom-right-radius: 2px;
            }
            .bubble-assistant {
                align-self: flex-start;
                background: var(--sdv-bg-nested, #f1f5f9);
                color: var(--sdv-text-primary, #1e293b);
                border-bottom-left-radius: 2px;
                border: 1px solid var(--sdv-border, #e2e8f0);
            }
            .action-card {
                background: var(--sdv-bg-surface, #fff);
                border: 2px solid #0d6efd;
                border-radius: 8px;
                padding: 16px;
                margin-top: 10px;
                box-shadow: 0 4px 10px rgba(13, 110, 253, 0.08);
            }
            .action-card-header {
                font-weight: 700;
                font-size: 14px;
                color: #0d6efd;
                margin-bottom: 8px;
                display: flex;
                align-items: center;
                gap: 8px;
            }
            .diff-table {
                width: 100%;
                font-size: 12.5px;
                margin: 10px 0;
                border-collapse: collapse;
            }
            .diff-table th, .diff-table td {
                padding: 6px 10px;
                border: 1px solid var(--sdv-border, #e2e8f0);
            }
            .diff-before { color: #dc3545; background: #fff5f5; }
            .diff-after { color: #198754; background: #f0fdf4; font-weight: 600; }
            .copilot-input-area {
                padding: 14px 20px;
                border-top: 1px solid var(--sdv-border, #edf2f7);
                background: var(--sdv-bg-surface, #fff);
            }
            .shortcut-chip {
                display: inline-block;
                padding: 3px 10px;
                font-size: 11px;
                background: var(--sdv-bg-nested, #edf2f7);
                border-radius: 12px;
                color: var(--sdv-text-secondary, #4a5568);
                cursor: pointer;
                margin-right: 6px;
                margin-bottom: 6px;
                transition: all 0.2s;
            }
            .shortcut-chip:hover {
                background: #0d6efd;
                color: #fff;
            }
        </style>

        <?php echo \SahdevCloud\Lib\CopilotPresentation::assets(); echo $this->getNavigationMarkup('admin_copilot'); ?>
        <div class="sahdev-page-container">

            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px;">
                <div>
                    <h2 style="margin: 0 0 5px;"><i class="fas fa-terminal text-primary"></i> Admin Ops Copilot</h2>
                    <p class="text-muted" style="margin: 0;">WHMCS record queries and reviewed database changes with transactional rollback.</p>
                </div>
                <div>
                    <span class="label label-info" style="font-size: 12px; padding: 6px 12px;">
                        <i class="fas fa-microchip"></i> Model: <?php echo htmlspecialchars($providerName); ?>
                    </span>
                </div>
            </div>

            <?php if (\SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_SETTINGS_MANAGE)): ?>
                <p><a class="btn btn-default btn-sm" href="<?php echo htmlspecialchars($this->moduleVars['modulelink']); ?>&action=copilot_access">Copilot Database Access</a></p>
            <?php endif; ?>
            <!-- Sub Navigation Tabs -->
            <ul class="nav nav-tabs" style="margin-bottom: 20px;">
                <li class="<?php echo ($activeSubTab === 'console') ? 'active' : ''; ?>">
                    <a href="<?php echo $actionUrl; ?>&subtab=console&session=<?php echo $activeSessionUuid; ?>">
                        <i class="fas fa-comments"></i> Live Ops Console
                    </a>
                </li>
                <li class="<?php echo ($activeSubTab === 'journal') ? 'active' : ''; ?>">
                    <a href="<?php echo $actionUrl; ?>&subtab=journal">
                        <i class="fas fa-history"></i> Ops Rollback Journal (<?php echo count($journal); ?>)
                    </a>
                </li>
                <li class="<?php echo ($activeSubTab === 'takeover') ? 'active' : ''; ?>">
                    <a href="<?php echo $actionUrl; ?>&subtab=takeover">
                        <i class="fas fa-headset"></i> Live Visitor Chats (<?php echo count($visitorChats); ?>)
                    </a>
                </li>
            </ul>

            <script>
            function copilotRequest(action, fields) {
                const body = new URLSearchParams(fields);
                body.set('action', action);
                body.set('token', <?php echo json_encode($copilotToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);
                return fetch('addonmodules.php?module=sahdevcloud&sahdev_act=ajax_handler', {
                    method: 'POST', credentials: 'same-origin', body: body
                }).then(async response => {
                    let data;
                    try { data = await response.json(); }
                    catch (error) { throw new Error('The server returned an invalid response. Refresh the page and check your admin session.'); }
                    if (!response.ok && !data.error && !data.message) {
                        throw new Error('Request failed (HTTP ' + response.status + '). Please try again.');
                    }
                    data.success = data.success === true || data.status === 'success';
                    data.error = data.error || data.message;
                    return data;
                });
            }
            function escapeCopilotHtml(value) {
                const el = document.createElement('span');
                el.textContent = value == null ? '' : (typeof value === 'object' ? JSON.stringify(value) : String(value));
                return el.innerHTML;
            }
            </script>
            <?php if ($activeSubTab === 'console'): ?>
                <div class="copilot-container">
                    <!-- Sidebar: Past Sessions -->
                    <div class="copilot-sidebar">
                        <a href="<?php echo $actionUrl; ?>&subtab=console&new_session=1" class="btn btn-primary btn-block btn-sm" style="margin-bottom: 15px;">
                            <i class="fas fa-plus"></i> New Ops Thread
                        </a>
                        <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; color: var(--sdv-text-muted, #a0aec0); margin-bottom: 8px;">
                            Recent Threads
                        </div>
                        <div style="flex: 1; overflow-y: auto;">
                            <?php foreach ($recentSessions as $s): ?>
                                <a href="<?php echo $actionUrl; ?>&subtab=console&session=<?php echo $s->session_uuid; ?>" 
                                   style="display: block; padding: 8px 10px; border-radius: 6px; margin-bottom: 4px; font-size: 12px; text-decoration: none; color:  <?php echo ($s->session_uuid === $activeSessionUuid) ? '#0d6efd' : '#4a5568'; ?>; background:  <?php echo ($s->session_uuid === $activeSessionUuid) ? '#e0edff' : 'transparent'; ?>;">
                                    <i class="fas fa-comment-dots"></i> <?php echo htmlspecialchars(mb_substr($s->title ?: 'Session #' . $s->id, 0, 24)); ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Chat Area -->
                    <div class="copilot-chat-area">
                        <div class="copilot-header">
                            <div>
                                <strong><i class="fas fa-robot text-primary"></i> <?php echo htmlspecialchars($session['title'] ?? 'Ops Session'); ?></strong>
                                <span class="text-muted" style="font-size: 11px; margin-left: 8px;">(Session UUID: <?php echo substr($activeSessionUuid, 0, 14); ?>...)</span>
                            </div>
                            <div>
                                <button type="button" class="btn btn-default btn-xs" onclick="window.location.reload();"><i class="fas fa-sync"></i> Refresh</button>
                            </div>
                        </div>

                        <!-- Messages Stream -->
                        <div class="copilot-messages" id="copilot-messages-container">
                            <?php if (empty($messages)): ?>
                                <div class="copilot-bubble bubble-assistant">
                                    👋 <strong>Hello <?php echo htmlspecialchars($_SESSION['adminname'] ?? 'Admin'); ?>!</strong> I am your Sahdev Ops Copilot. 
                                    I can query permitted WHMCS records and prepare database changes for your review, with conflict-checked rollback.
                                    <div style="margin-top: 10px;">
                                        <strong>Try asking:</strong>
                                        <div style="margin-top: 6px;">
                                            <span class="shortcut-chip" onclick="applyShortcut(this.innerText)">Check disk load on servers</span>
                                            <span class="shortcut-chip" onclick="applyShortcut(this.innerText)">Lookup client balance and open invoices</span>
                                            <span class="shortcut-chip" onclick="applyShortcut(this.innerText)">Show recent payment gateway failures</span>
                                            <span class="shortcut-chip" onclick="applyShortcut(this.innerText)">Show services for client #12</span>
                                        </div>
                                    </div>
                                </div>
                            <?php else: ?>
                                <?php foreach ($messages as $m): ?>
                                    <?php
                                    $savedCards = [];
                                    foreach ($m['action_card'] ?: [] as $card) if (is_array($card)) $savedCards[] = \SahdevCloud\Lib\CopilotOperationService::refresh($card);
                                    $payload = ['reply'=>$m['message_text'], 'action_cards'=>$savedCards, 'result_cards'=>$m['result_cards'] ?? []];
                                    ?>
                                    <div class="copilot-bubble <?php echo $m['sender_type'] === 'user' ? 'bubble-user' : 'bubble-assistant'; ?>" data-copilot-message="<?php echo htmlspecialchars(json_encode($payload), ENT_QUOTES, 'UTF-8'); ?>" data-copilot-role="<?php echo $m['sender_type'] === 'user' ? 'user' : 'assistant'; ?>"></div>
                                <?php endforeach; ?>
                            <?php endif; ?>

                        </div>

                        <!-- Input Controls -->
                        <div class="copilot-input-area">
                            <div style="margin-bottom: 6px;">
                                <span class="shortcut-chip" onclick="applyShortcut('Check server telemetry and load')">⚡ Server Telemetry</span>
                                <span class="shortcut-chip" onclick="applyShortcut('Show today\'s MRR and revenue status')">📊 Today's MRR</span>
                                <span class="shortcut-chip" onclick="applyShortcut('Inspect Stripe gateway error logs')">💳 Stripe Failures</span>
                                <span class="shortcut-chip" onclick="applyShortcut('List open support tickets in progress')">🎫 Open Tickets</span>
                            </div>
                            <div class="input-group">
                                <textarea id="copilot-input" class="form-control" rows="2" placeholder="Ask Copilot to query, inspect, or run WHMCS safe ops... (Press Ctrl+Enter to send)"></textarea>
                                <span class="input-group-btn" style="vertical-align: bottom;">
                                    <button type="button" id="copilot-send-btn" class="btn btn-primary" style="height: 54px; padding: 0 24px;" onclick="sendCopilotMessage();">
                                        <i class="fas fa-paper-plane"></i> Send
                                    </button>
                                </span>
                            </div>
                        </div>
                    </div>
                </div>

                <script>
                const copilotOptions = {
                    next: text => { applyShortcut(text); sendCopilotMessage(); },
                    execute: (card, password) => copilotRequest('copilot_execute_op', { action_key: card.action_key, params: JSON.stringify(card.params || {}), proposal_id: card.proposal_id, session_id: card.session_id, admin_password: password }),
                    rollback: id => copilotRequest('copilot_rollback_op', { journal_id: id })
                };
                document.querySelectorAll('[data-copilot-message]').forEach(el => {
                    const data = JSON.parse(el.dataset.copilotMessage);
                    if (el.dataset.copilotRole === 'user') { el.textContent = data.reply; el.style.whiteSpace = 'pre-wrap'; }
                    else SahdevCloudCopilot.message(el, data, copilotOptions);
                    el.removeAttribute('data-copilot-message');
                });
                function applyShortcut(text) {
                    const input = document.getElementById('copilot-input');
                    input.value = text;
                    input.focus();
                }

                document.getElementById('copilot-input').addEventListener('keydown', function(e) {
                    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
                        e.preventDefault();
                        sendCopilotMessage();
                    }
                });

                function scrollToBottom() {
                    const c = document.getElementById('copilot-messages-container');
                    c.scrollTop = c.scrollHeight;
                }
                scrollToBottom();

                function sendCopilotMessage() {
                    const input = document.getElementById('copilot-input');
                    const msg = input.value.trim();
                    if (!msg || document.getElementById('copilot-send-btn').disabled) return;

                    const container = document.getElementById('copilot-messages-container');
                    
                    // Render User Bubble
                    const userBubble = document.createElement('div');
                    userBubble.className = 'copilot-bubble bubble-user';
                    userBubble.innerText = msg;
                    container.appendChild(userBubble);
                    input.value = '';

                    // Render Thinking Placeholder
                    const thinking = document.createElement('div');
                    thinking.className = 'copilot-bubble bubble-assistant';
                    thinking.id = 'copilot-thinking-bubble';
                    thinking.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processing request...';
                    container.appendChild(thinking);
                    scrollToBottom();

                    const btn = document.getElementById('copilot-send-btn');
                    btn.disabled = true;

                    copilotRequest('copilot_send_message', {
                        session_uuid: <?php echo json_encode($activeSessionUuid); ?>, message: msg
                    })
                    .then(data => {
                        btn.disabled = false;
                        thinking.remove();
                        const botBubble = document.createElement('div');
                        botBubble.className = 'copilot-bubble bubble-assistant';
                        if (!data.success) data.error = data.error || 'Failed to complete request.';
                        SahdevCloudCopilot.message(botBubble, data, copilotOptions);
                        container.appendChild(botBubble);
                        scrollToBottom();
                    })
                    .catch(err => {
                        btn.disabled = false;
                        thinking.remove();
                        const errBubble = document.createElement('div');
                        errBubble.className = 'copilot-bubble bubble-assistant';
                        errBubble.textContent = '⚠️ ' + err.message;
                        container.appendChild(errBubble);
                        scrollToBottom();
                    });
                }

                </script>
            <?php elseif ($activeSubTab === 'journal'): ?>
                <?php echo \SahdevCloud\Lib\CopilotAdminPages::audit($this->moduleVars['modulelink'], $adminId); ?>

                <script>
                function triggerRollback(journalId, btn) {
                    if (!confirm("Are you sure you want to revert operation #" + journalId + "? This will restore the pre-state values.")) return;

                    btn.disabled = true;
                    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Reverting...';

                    copilotRequest('copilot_rollback_op', {
                        journal_id: journalId
                    })
                    .then(data => {
                        if (data.success) {
                            alert(data.message || "Operation successfully rolled back!");
                            window.location.reload();
                        } else {
                            btn.disabled = false;
                            btn.innerHTML = '<i class="fas fa-undo"></i> Rollback';
                            alert("Rollback Error: " + (data.error || 'Failed to rollback'));
                        }
                    })
                    .catch(err => {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="fas fa-undo"></i> Rollback';
                        alert("Network error: " + err.message);
                    });
                }
                </script>
            <?php elseif ($activeSubTab === 'takeover'): ?>
                <!-- LIVE VISITOR CHATS & TAKEOVER DESK -->
                <div class="panel panel-default" style="border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.03);">
                    <div class="panel-heading" style="background: var(--sdv-bg-surface, #fff); padding: 15px 20px;">
                        <strong style="font-size: 15px;"><i class="fas fa-headset text-success"></i> Live Visitor Chats & Staff Takeover Desk</strong>
                        <p class="text-muted" style="margin: 3px 0 0; font-size: 12px;">Active customer live chats in progress. Join any conversation to assist the customer directly.</p>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-striped table-hover" style="margin-bottom: 0;">
                            <thead>
                                <tr style="background: var(--sdv-bg-nested, #f8fafc);">
                                    <th>Session</th>
                                    <th>Visitor / Client</th>
                                    <th>Current Page</th>
                                    <th>Last Activity</th>
                                    <th>Status</th>
                                    <th>Assigned Staff</th>
                                    <th style="text-align: right;">Takeover</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($visitorChats->isEmpty()): ?>
                                    <tr><td colspan="7" class="text-center text-muted" style="padding: 30px;">No visitors chatting right now. When a client messages the bot, they appear here instantly.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($visitorChats as $vc): ?>
                                        <tr>
                                            <td><strong><?php echo htmlspecialchars($vc->title ?: 'Chat #' . $vc->id); ?></strong></td>
                                            <td>
                                                <?php if ($vc->client_id > 0): ?>
                                                    <span class="label label-primary">Client #<?php echo $vc->client_id; ?></span>
                                                <?php else: ?>
                                                    <span class="label label-default">Guest Visitor</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="font-size: 12px;"><?php echo htmlspecialchars(mb_substr($vc->metadata_json ?? '/', 0, 40)); ?></td>
                                            <td style="font-size: 12px;"><?php echo $vc->last_message_at; ?></td>
                                            <td>
                                                <?php if ($vc->status === 'taken_over'): ?>
                                                    <span class="label label-warning">In Staff Takeover</span>
                                                <?php else: ?>
                                                    <span class="label label-success">AI Active</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php echo $vc->assigned_admin_id > 0 ? ("Admin #" . $vc->assigned_admin_id) : "<span class='text-muted'>Bot</span>"; ?>
                                            </td>
                                            <td style="text-align: right;">
                                                <button type="button" class="btn btn-xs btn-primary" onclick="claimChatTakeover('<?php echo $vc->session_uuid; ?>')">
                                                    <i class="fas fa-sign-in-alt"></i> Take Over Chat
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <script>
                function claimChatTakeover(uuid) {
                    if (!confirm("Take over this conversation from AI? You will be connected directly to the visitor.")) return;

                    copilotRequest('chat_takeover', {
                        session_uuid: uuid
                    })
                    .then(data => {
                        if (data.success) {
                            alert("You have taken over this session! Opening console...");
                            window.location.href = 'addonmodules.php?module=sahdevcloud&action=live_console&session=' + encodeURIComponent(uuid);
                        } else {
                            alert("Takeover error: " + (data.error || 'Failed'));
                        }
                    })
                    .catch(err => alert('Network error: ' + err.message));
                }
                </script>
            <?php endif; ?>

        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Client Live Chat Configuration & Visual Mockup.
     */
    public function client_chat()
    {
        return $this->client_chatPage();
    }

    private function client_chatPage()
    {
        $adminId = (int) ($_SESSION['adminid'] ?? 0);
        require_once dirname(__DIR__) . '/lib/PermissionService.php';
        require_once dirname(__DIR__) . '/lib/SchemaManager.php';
        require_once dirname(__DIR__) . '/lib/WebsiteDataSourcesService.php';
        \SahdevCloud\Lib\SchemaManager::ensureAll();
        \SahdevCloud\Lib\SchemaManager::ensureSettingsColumns();
        \SahdevCloud\Lib\SchemaManager::ensureClientChatPromptsTable();
        \SahdevCloud\Lib\SchemaManager::ensureChatSessionsTable();
        \SahdevCloud\Lib\SchemaManager::ensureChatMessagesTable();
        \SahdevCloud\Lib\SchemaManager::ensureWebsiteDataSourcesTable();

        if (!\SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE)) {
            return $this->getNavigationMarkup('client_chat') . '<div class="sahdev-page-container"><div class="alert alert-danger">Access Denied: Missing permissions for Client Live Chat settings.</div></div>';
        }

        $currentTab = $_GET['tab'] ?? 'sessions';
        if (!in_array($currentTab, ['sessions', 'datasources'], true)) {
            $currentTab = 'sessions';
        }

        $successMessage = '';
        $errorMessage = '';

        // Handle POST actions
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            check_token('WHMCS.admin.default');
            $settingsRecord = Capsule::table('tblsahdevcli_settings')->first();
            $settingsId = $settingsRecord ? $settingsRecord->id : 1;

            // 2b. Website AI-Summary Data Source Actions
            if (isset($_POST['add_website_datasource'])) {
                $wName = trim((string)($_POST['website_name'] ?? ''));
                $wType = in_array($_POST['source_type'] ?? '', ['url', 'custom'], true) ? $_POST['source_type'] : 'url';
                $wUrl  = trim((string)($_POST['source_url'] ?? ''));
                $wCustom = trim((string)($_POST['custom_content'] ?? ''));
                $wEnabled = !empty($_POST['is_enabled']) ? 1 : 0;
                if (empty($wName)) {
                    $errorMessage = "Please enter a name or label for the website data source.";
                } elseif ($wType === 'url' && (empty($wUrl) || !filter_var($wUrl, FILTER_VALIDATE_URL))) {
                    $errorMessage = "Please provide a valid HTTP/HTTPS URL.";
                } else {
                    $newId = \SahdevCloud\Lib\WebsiteDataSourcesService::create([
                        'name'           => $wName,
                        'source_type'    => $wType,
                        'source_url'     => $wUrl,
                        'custom_content' => $wCustom,
                        'is_enabled'     => $wEnabled,
                    ]);
                    $successMessage = "Website data source '{$wName}' created successfully.";
                }
                $currentTab = 'datasources';
            }

            if (isset($_POST['edit_website_datasource'])) {
                $wId   = (int)($_POST['website_id'] ?? 0);
                $wName = trim((string)($_POST['website_name'] ?? ''));
                $wType = in_array($_POST['source_type'] ?? '', ['url', 'custom'], true) ? $_POST['source_type'] : 'url';
                $wUrl  = trim((string)($_POST['source_url'] ?? ''));
                $wCustom = trim((string)($_POST['custom_content'] ?? ''));
                $wEnabled = !empty($_POST['is_enabled']) ? 1 : 0;
                if ($wId > 0 && !empty($wName)) {
                    \SahdevCloud\Lib\WebsiteDataSourcesService::update($wId, [
                        'name'           => $wName,
                        'source_type'    => $wType,
                        'source_url'     => $wUrl,
                        'custom_content' => $wCustom,
                        'is_enabled'     => $wEnabled,
                    ]);
                    $successMessage = "Website data source '{$wName}' updated successfully.";
                }
                $currentTab = 'datasources';
            }

            if (isset($_POST['delete_website_datasource'])) {
                $wId = (int)($_POST['website_id'] ?? 0);
                if ($wId > 0) {
                    \SahdevCloud\Lib\WebsiteDataSourcesService::delete($wId);
                    $successMessage = "Website data source deleted successfully.";
                }
                $currentTab = 'datasources';
            }

            if (isset($_POST['sync_website_datasource'])) {
                $wId = (int)($_POST['website_id'] ?? 0);
                if ($wId > 0) {
                    $syncRes = \SahdevCloud\Lib\WebsiteDataSourcesService::syncSource($wId);
                    if (!empty($syncRes['success'])) {
                        $successMessage = "Website data source synchronized successfully. " . ($syncRes['message'] ?? '');
                    } else {
                        $errorMessage = "Sync failed: " . ($syncRes['error'] ?? 'Unknown error');
                    }
                }
                $currentTab = 'datasources';
            }

            if (isset($_POST['toggle_website_datasource'])) {
                $wId = (int)($_POST['website_id'] ?? 0);
                if ($wId > 0) {
                    $newState = \SahdevCloud\Lib\WebsiteDataSourcesService::toggle($wId);
                    $successMessage = "Website data source " . ($newState ? 'enabled' : 'disabled') . ".";
                }
                $currentTab = 'datasources';
            }

            // 5. Chat Session Lifecycle & Staff Takeover Actions
            if (isset($_POST['close_chat_session'])) {
                $closeSessionId = (int)($_POST['session_id'] ?? 0);
                if ($closeSessionId > 0) {
                    Capsule::table('tblsahdevcli_chat_sessions')->where('id', $closeSessionId)->update([
                        'status'     => 'closed',
                        'updated_at' => \Carbon\Carbon::now(),
                    ]);
                    $successMessage = "Chat session #{$closeSessionId} marked as closed.";
                }
                $currentTab = 'sessions';
            }

            if (isset($_POST['reopen_chat_session'])) {
                $reopenSessionId = (int)($_POST['session_id'] ?? 0);
                if ($reopenSessionId > 0) {
                    Capsule::table('tblsahdevcli_chat_sessions')->where('id', $reopenSessionId)->update([
                        'status'     => 'active',
                        'updated_at' => \Carbon\Carbon::now(),
                    ]);
                    $successMessage = "Chat session #{$reopenSessionId} reopened as active.";
                }
                $currentTab = 'sessions';
            }

            if (isset($_POST['takeover_chat_session'])) {
                $takeoverSessionId = (int)($_POST['session_id'] ?? 0);
                $currentAdminId = (int)($_SESSION['adminid'] ?? 0);
                $adminName = 'Staff Member';
                if ($currentAdminId > 0) {
                    $adm = Capsule::table('tbladmins')->where('id', $currentAdminId)->first(['firstname', 'lastname']);
                    if ($adm) {
                        $adminName = trim($adm->firstname . ' ' . $adm->lastname);
                    }
                }
                if ($takeoverSessionId > 0) {
                    Capsule::table('tblsahdevcli_chat_sessions')->where('id', $takeoverSessionId)->update([
                        'status'            => 'taken_over',
                        'assigned_admin_id' => $currentAdminId,
                        'updated_at'        => \Carbon\Carbon::now(),
                    ]);
                    Capsule::table('tblsahdevcli_chat_messages')->insert([
                        'session_id'   => $takeoverSessionId,
                        'sender_type'  => 'system',
                        'sender_id'    => $currentAdminId,
                        'sender_name'  => 'System',
                        'message_text' => "Staff member {$adminName} joined the chat. Autonomous AI replies are paused.",
                        'created_at'   => \Carbon\Carbon::now(),
                    ]);
                    $successMessage = "You have taken over chat session #{$takeoverSessionId}. AI auto-replies are paused.";
                }
                $currentTab = 'sessions';
            }

            if (isset($_POST['release_takeover_session'])) {
                $releaseSessionId = (int)($_POST['session_id'] ?? 0);
                if ($releaseSessionId > 0) {
                    Capsule::table('tblsahdevcli_chat_sessions')->where('id', $releaseSessionId)->update([
                        'status'            => 'active',
                        'assigned_admin_id' => 0,
                        'updated_at'        => \Carbon\Carbon::now(),
                    ]);
                    Capsule::table('tblsahdevcli_chat_messages')->insert([
                        'session_id'   => $releaseSessionId,
                        'sender_type'  => 'system',
                        'sender_id'    => 0,
                        'sender_name'  => 'System',
                        'message_text' => "Staff member released the chat. Autonomous AI Assistant is active.",
                        'created_at'   => \Carbon\Carbon::now(),
                    ]);
                    $successMessage = "Chat session #{$releaseSessionId} released back to AI Assistant.";
                }
                $currentTab = 'sessions';
            }

            if (isset($_POST['send_staff_message'])) {
                $staffSessionId = (int)($_POST['session_id'] ?? 0);
                $staffMsgText = trim((string)($_POST['staff_message'] ?? ''));
                $currentAdminId = (int)($_SESSION['adminid'] ?? 0);
                $adminName = 'Staff Member';
                if ($currentAdminId > 0) {
                    $adm = Capsule::table('tbladmins')->where('id', $currentAdminId)->first(['firstname', 'lastname']);
                    if ($adm) {
                        $adminName = trim($adm->firstname . ' ' . $adm->lastname);
                    }
                }
                if ($staffSessionId > 0 && !empty($staffMsgText)) {
                    Capsule::table('tblsahdevcli_chat_messages')->insert([
                        'session_id'   => $staffSessionId,
                        'sender_type'  => 'staff',
                        'sender_id'    => $currentAdminId,
                        'sender_name'  => $adminName,
                        'message_text' => $staffMsgText,
                        'created_at'   => \Carbon\Carbon::now(),
                    ]);
                    Capsule::table('tblsahdevcli_chat_sessions')->where('id', $staffSessionId)->update([
                        'status'            => 'taken_over',
                        'assigned_admin_id' => $currentAdminId,
                        'last_message_at'   => \Carbon\Carbon::now(),
                        'updated_at'        => \Carbon\Carbon::now(),
                    ]);
                    $successMessage = "Live staff reply sent to customer.";
                }
                $currentTab = 'sessions';
            }

            if (isset($_POST['purge_empty_sessions'])) {
                $emptySessionIds = Capsule::table('tblsahdevcli_chat_sessions')
                    ->where('session_type', 'client_livechat')
                    ->whereNotExists(function($q) {
                        $q->select(Capsule::raw(1))
                          ->from('tblsahdevcli_chat_messages')
                          ->whereRaw('tblsahdevcli_chat_messages.session_id = tblsahdevcli_chat_sessions.id');
                    })
                    ->pluck('id');

                $deletedCount = 0;
                if (!empty($emptySessionIds)) {
                    $deletedCount = Capsule::table('tblsahdevcli_chat_sessions')
                        ->whereIn('id', $emptySessionIds)
                        ->delete();
                }
                $successMessage = "Purged {$deletedCount} abandoned sessions with 0 messages.";
                $currentTab = 'sessions';
            }

        }

        $websiteDataSources = \SahdevCloud\Lib\WebsiteDataSourcesService::getAll();

        $csrfToken = generate_token('form');
        $baseActionUrl = htmlspecialchars($this->moduleVars['modulelink']) . '&action=client_chat';

        // Export Session Transcript (.txt download)
        if (!empty($_GET['export_session'])) {
            $expId = (int)$_GET['export_session'];
            $expSession = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $expId)->first();
            if ($expSession) {
                $expMessages = Capsule::table('tblsahdevcli_chat_messages')
                    ->where('session_id', $expId)
                    ->orderBy('id', 'asc')
                    ->get();
                $clientLabel = 'Guest Visitor';
                if ($expSession->client_id > 0) {
                    $cl = Capsule::table('tblclients')->where('id', $expSession->client_id)->first();
                    if ($cl) {
                        $clientLabel = "{$cl->firstname} {$cl->lastname} <{$cl->email}> (Client ID #{$cl->id})";
                    }
                }
                $txt = "=======================================================\n";
                $txt .= " SAHDEV AI CLIENT LIVE CHAT TRANSCRIPT\n";
                $txt .= " Session ID: #{$expSession->id}\n";
                $txt .= " UUID: {$expSession->session_uuid}\n";
                $txt .= " Client: {$clientLabel}\n";
                $txt .= " Status: {$expSession->status}\n";
                $txt .= " Started: {$expSession->created_at}\n";
                $txt .= " Last Active: " . ($expSession->last_message_at ?: 'N/A') . "\n";
                $txt .= "=======================================================\n\n";
                foreach ($expMessages as $m) {
                    $time = \Carbon\Carbon::parse($m->created_at)->format('Y-m-d H:i:s');
                    $sender = strtoupper($m->sender_type);
                    $name = $m->sender_name ?: $sender;
                    $txt .= "[{$time}] [{$name}] ({$sender}):\n";
                    $txt .= trim($m->message_text) . "\n";
                    if ($m->rating) {
                        $ratingStr = ((int)$m->rating === 1) ? 'Positive (Thumbs Up)' : 'Negative (Thumbs Down)';
                        $txt .= "   [CSAT Rating: {$ratingStr}" . (!empty($m->rating_feedback) ? " - Feedback: \"{$m->rating_feedback}\"" : "") . "]\n";
                    }
                    $txt .= "\n";
                }
                $txt .= "--- END OF TRANSCRIPT ---\n";
                while (ob_get_level()) {
                    ob_end_clean();
                }
                header('Content-Type: text/plain; charset=utf-8');
                header('Content-Disposition: attachment; filename="chat_transcript_session_' . $expId . '_' . date('Ymd_His') . '.txt"');
                header('Content-Length: ' . strlen($txt));
                echo $txt;
                exit;
            }
        }

        // Transcript viewer drawer data
        $viewSessionId = (int)($_GET['view_session'] ?? 0);
        $viewSession = null;
        $viewClient = null;
        $viewClientServicesCount = 0;
        $viewClientTicketsCount = 0;
        $viewMessages = [];
        if ($viewSessionId > 0) {
            $viewSession = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $viewSessionId)->first();
            if ($viewSession) {
                if ($viewSession->client_id > 0) {
                    $viewClient = Capsule::table('tblclients')->where('id', $viewSession->client_id)->first();
                    if ($viewClient) {
                        $viewClientServicesCount = Capsule::table('tblhosting')
                            ->where('userid', $viewClient->id)
                            ->whereIn('domainstatus', ['Active', 'Suspended'])
                            ->count();
                        $viewClientTicketsCount = Capsule::table('tbltickets')
                            ->where('userid', $viewClient->id)
                            ->count();
                    }
                }
                $viewMessages = Capsule::table('tblsahdevcli_chat_messages')
                    ->where('session_id', $viewSession->id)
                    ->orderBy('id', 'asc')
                    ->get();
            }
        }

        // Sessions Statistics
        $totalSessions = Capsule::table('tblsahdevcli_chat_sessions')->where('session_type', 'client_livechat')->count();
        $activeSessions = Capsule::table('tblsahdevcli_chat_sessions')->where('session_type', 'client_livechat')->where('status', 'active')->count();
        $takenOverSessions = Capsule::table('tblsahdevcli_chat_sessions')->where('session_type', 'client_livechat')->where('status', 'taken_over')->count();
        $escalatedSessions = Capsule::table('tblsahdevcli_chat_sessions')->where('session_type', 'client_livechat')->where('status', 'escalated_ticket')->count();

        $csatStats = \SahdevCloud\Lib\ChatService::getChatCsatStats();

        // ── SCALABLE QUERY PIPELINE (ZERO N+1, MULTI-FILTER, SERVER-SIDE PAGINATION) ──
        $searchQ      = trim((string)($_GET['q'] ?? ''));
        $filterStatus = trim((string)($_GET['status'] ?? ''));
        $filterUser   = trim((string)($_GET['user_type'] ?? ''));
        $filterRating = trim((string)($_GET['rating'] ?? ''));
        $filterDate   = trim((string)($_GET['date_range'] ?? ''));
        $filterSort   = trim((string)($_GET['sort'] ?? 'newest'));
        $limitParam   = (int)($_GET['limit'] ?? 25);
        $perPage      = in_array($limitParam, [15, 25, 50, 100], true) ? $limitParam : 25;
        $page         = max(1, (int)($_GET['p'] ?? 1));

        $sessionsQuery = Capsule::table('tblsahdevcli_chat_sessions')
            ->leftJoin('tblclients', 'tblsahdevcli_chat_sessions.client_id', '=', 'tblclients.id')
            ->where('tblsahdevcli_chat_sessions.session_type', 'client_livechat');

        if (!empty($filterStatus) && in_array($filterStatus, ['active', 'taken_over', 'escalated_ticket', 'closed'], true)) {
            $sessionsQuery->where('tblsahdevcli_chat_sessions.status', $filterStatus);
        }

        if ($filterUser === 'client') {
            $sessionsQuery->where('tblsahdevcli_chat_sessions.client_id', '>', 0);
        } elseif ($filterUser === 'guest') {
            $sessionsQuery->where('tblsahdevcli_chat_sessions.client_id', 0);
        }

        if ($filterDate === 'today') {
            $sessionsQuery->where('tblsahdevcli_chat_sessions.created_at', '>=', \Carbon\Carbon::today());
        } elseif ($filterDate === '7d') {
            $sessionsQuery->where('tblsahdevcli_chat_sessions.created_at', '>=', \Carbon\Carbon::now()->subDays(7));
        } elseif ($filterDate === '30d') {
            $sessionsQuery->where('tblsahdevcli_chat_sessions.created_at', '>=', \Carbon\Carbon::now()->subDays(30));
        }

        if (!empty($searchQ)) {
            $sessionsQuery->where(function($q) use ($searchQ) {
                $q->where('tblsahdevcli_chat_sessions.session_uuid', 'like', "%{$searchQ}%")
                  ->orWhere('tblsahdevcli_chat_sessions.title', 'like', "%{$searchQ}%")
                  ->orWhere('tblsahdevcli_chat_sessions.metadata_json', 'like', "%{$searchQ}%")
                  ->orWhere('tblclients.firstname', 'like', "%{$searchQ}%")
                  ->orWhere('tblclients.lastname', 'like', "%{$searchQ}%")
                  ->orWhere('tblclients.email', 'like', "%{$searchQ}%")
                  ->orWhere(Capsule::raw("CONCAT(tblclients.firstname, ' ', tblclients.lastname)"), 'like', "%{$searchQ}%");
                if (is_numeric($searchQ)) {
                    $q->orWhere('tblsahdevcli_chat_sessions.id', (int)$searchQ)
                      ->orWhere('tblsahdevcli_chat_sessions.client_id', (int)$searchQ);
                }
            });
        }

        if ($filterRating === '1') {
            $sessionsQuery->whereExists(function ($sub) {
                $sub->select(Capsule::raw(1))
                    ->from('tblsahdevcli_chat_messages')
                    ->whereRaw('tblsahdevcli_chat_messages.session_id = tblsahdevcli_chat_sessions.id')
                    ->where('tblsahdevcli_chat_messages.rating', 1);
            });
        } elseif ($filterRating === '-1') {
            $sessionsQuery->whereExists(function ($sub) {
                $sub->select(Capsule::raw(1))
                    ->from('tblsahdevcli_chat_messages')
                    ->whereRaw('tblsahdevcli_chat_messages.session_id = tblsahdevcli_chat_sessions.id')
                    ->where('tblsahdevcli_chat_messages.rating', -1);
            });
        } elseif ($filterRating === 'unrated') {
            $sessionsQuery->whereNotExists(function ($sub) {
                $sub->select(Capsule::raw(1))
                    ->from('tblsahdevcli_chat_messages')
                    ->whereRaw('tblsahdevcli_chat_messages.session_id = tblsahdevcli_chat_sessions.id')
                    ->whereNotNull('tblsahdevcli_chat_messages.rating');
            });
        }

        $totalFilteredSessions = $sessionsQuery->count();
        $totalPages = max(1, (int)ceil($totalFilteredSessions / max(1, $perPage)));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * max(1, $perPage);

        $sessionsQuery->select([
            'tblsahdevcli_chat_sessions.*',
            'tblclients.firstname as client_firstname',
            'tblclients.lastname as client_lastname',
            'tblclients.email as client_email',
            'tblclients.companyname as client_company',
            Capsule::raw('(SELECT COUNT(*) FROM tblsahdevcli_chat_messages WHERE tblsahdevcli_chat_messages.session_id = tblsahdevcli_chat_sessions.id) as message_count'),
            Capsule::raw('(SELECT message_text FROM tblsahdevcli_chat_messages WHERE tblsahdevcli_chat_messages.session_id = tblsahdevcli_chat_sessions.id ORDER BY id DESC LIMIT 1) as last_message_preview'),
            Capsule::raw('(SELECT rating FROM tblsahdevcli_chat_messages WHERE tblsahdevcli_chat_messages.session_id = tblsahdevcli_chat_sessions.id AND rating IS NOT NULL ORDER BY id DESC LIMIT 1) as latest_rating')
        ]);

        if ($filterSort === 'oldest') {
            $sessionsQuery->orderBy('tblsahdevcli_chat_sessions.id', 'asc');
        } elseif ($filterSort === 'most_active') {
            $sessionsQuery->orderBy(Capsule::raw('COALESCE(tblsahdevcli_chat_sessions.last_message_at, tblsahdevcli_chat_sessions.created_at)'), 'desc');
        } elseif ($filterSort === 'most_messages') {
            $sessionsQuery->orderBy('message_count', 'desc');
        } else {
            $sessionsQuery->orderBy('tblsahdevcli_chat_sessions.id', 'desc');
        }

        $sessionsList = $sessionsQuery->offset($offset)->limit($perPage)->get();

        ob_start();
        ?>
        <?php echo $this->getNavigationMarkup('client_chat'); ?>
        <div class="sahdev-page-container">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                <div>
                    <h2 style="margin: 0 0 4px 0;"><i class="fas fa-comments text-primary"></i> Client Live Chat Management Hub</h2>
                    <p class="text-muted" style="margin: 0;">Autonomous client self-help live chat with tenant isolation, modular prompt engineering, and deep visual customizer.</p>
                </div>
                <div style="display: flex; gap: 8px;">
                    <?php echo \SahdevCloud\Lib\Cloud\BridgePage::cloudButton('Widget, prompts & limits in Sahdev Cloud', '/portal/sahdev/live_support/client_chat'); ?>
                    <a href="<?php echo htmlspecialchars($this->moduleVars['modulelink']); ?>&action=module_logs" class="btn btn-default btn-sm" target="_blank"><i class="fas fa-clipboard-list"></i> Logs</a>
                </div>
            </div>

            <?php if (!empty($successMessage)): ?>
                <div class="alert alert-success alert-dismissible" style="margin-bottom: 20px;">
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                    <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($successMessage); ?>
                </div>
            <?php endif; ?>

            <!-- Navigation Tabs -->
            <ul class="nav nav-tabs" style="margin-bottom: 22px; font-weight: 600;">
                <li class="<?php echo $currentTab === 'sessions' ? 'active' : ''; ?>">
                    <a href="<?php echo $baseActionUrl; ?>&tab=sessions"><i class="fas fa-history"></i> Sessions & Live History (<?php echo $totalSessions; ?>)</a>
                </li>
                <li class="<?php echo $currentTab === 'datasources' ? 'active' : ''; ?>">
                    <a href="<?php echo $baseActionUrl; ?>&tab=datasources"><i class="fas fa-database"></i> Data Sources & Scope</a>
                </li>
            </ul>

            <?php
            // The widget, its appearance, prompts, limits and the data the AI may read are set in Sahdev Cloud; the embed code is this install's.
            $embedJsUrl = rtrim(\SahdevCloud\Lib\ChatService::getWhmcsSystemUrl(), '/') . '/index.php?m=sahdevcloud&action=embed_js';
            $embedSnippet = '<!-- Sahdev AI + Human Live Chat Widget -->' . "\n" . '<script src="' . htmlspecialchars($embedJsUrl) . '" async defer></script>';
            ?>
            <div class="panel panel-default" style="border-radius: 8px; margin-bottom: 22px;">
                <div class="panel-body" style="padding: 15px;">
                    <label for="embedSnippetText" style="font-size: 12px; font-weight: 600;">Website embed code</label>
                    <textarea id="embedSnippetText" class="form-control" rows="2" readonly style="font-family: monospace; font-size: 12px;"><?php echo htmlspecialchars($embedSnippet); ?></textarea>
                    <span class="help-block" style="font-size: 11px;">Paste it before <code>&lt;/body&gt;</code> on any website. External embedding and its allowed domains are switched on in Sahdev Cloud.
                        <button type="button" class="btn btn-xs btn-primary" onclick="var t=document.getElementById('embedSnippetText');t.select();if(navigator.clipboard){navigator.clipboard.writeText(t.value);}else{document.execCommand('copy');}this.textContent='Copied';"><i class="fas fa-copy"></i> Copy</button></span>
                </div>
            </div>

            <!-- ── TAB 1: SESSIONS & LIVE HISTORY ──────────────────────────────── -->
            <?php if ($currentTab === 'sessions'): ?>
                <!-- Interactive Metrics Bar -->
                <div class="row" style="margin-bottom: 20px;">
                    <div class="col-md-2" style="width: 20%;">
                        <a href="<?php echo $baseActionUrl; ?>&tab=sessions" style="text-decoration: none; color: inherit; display: block;">
                            <div class="panel panel-default" style="border-radius: 8px; border-left: 4px solid #3b82f6; transition: transform 0.15s ease;" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform='translateY(0)'">
                                <div class="panel-body" style="padding: 15px;">
                                    <div class="text-muted" style="font-size: 11px; text-transform: uppercase; font-weight: 700;">Total Sessions</div>
                                    <div style="font-size: 22px; font-weight: 700; color: var(--sdv-text-primary, #1e293b);"><?php echo number_format($totalSessions); ?></div>
                                    <small class="text-muted" style="font-size: 10.5px;">All channels</small>
                                </div>
                            </div>
                        </a>
                    </div>
                    <div class="col-md-2" style="width: 20%;">
                        <a href="<?php echo $baseActionUrl; ?>&tab=sessions&status=active" style="text-decoration: none; color: inherit; display: block;">
                            <div class="panel panel-default" style="border-radius: 8px; border-left: 4px solid #10b981; transition: transform 0.15s ease;" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform='translateY(0)'">
                                <div class="panel-body" style="padding: 15px;">
                                    <div class="text-muted" style="font-size: 11px; text-transform: uppercase; font-weight: 700;">Active AI Chats</div>
                                    <div style="font-size: 22px; font-weight: 700; color: #10b981;"><?php echo number_format($activeSessions); ?></div>
                                    <small class="text-success" style="font-size: 10.5px;"><i class="fas fa-circle" style="font-size: 7px;"></i> Autonomous live</small>
                                </div>
                            </div>
                        </a>
                    </div>
                    <div class="col-md-2" style="width: 20%;">
                        <a href="<?php echo $baseActionUrl; ?>&tab=sessions&status=taken_over" style="text-decoration: none; color: inherit; display: block;">
                            <div class="panel panel-default" style="border-radius: 8px; border-left: 4px solid #8b5cf6; transition: transform 0.15s ease;" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform='translateY(0)'">
                                <div class="panel-body" style="padding: 15px;">
                                    <div class="text-muted" style="font-size: 11px; text-transform: uppercase; font-weight: 700;">Staff Takeovers</div>
                                    <div style="font-size: 22px; font-weight: 700; color: #7c3aed;"><?php echo number_format($takenOverSessions); ?></div>
                                    <small class="text-muted" style="font-size: 10.5px;"><i class="fas fa-user-shield"></i> Handled by humans</small>
                                </div>
                            </div>
                        </a>
                    </div>
                    <div class="col-md-2" style="width: 20%;">
                        <a href="<?php echo $baseActionUrl; ?>&tab=sessions&status=escalated_ticket" style="text-decoration: none; color: inherit; display: block;">
                            <div class="panel panel-default" style="border-radius: 8px; border-left: 4px solid #f59e0b; transition: transform 0.15s ease;" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform='translateY(0)'">
                                <div class="panel-body" style="padding: 15px;">
                                    <div class="text-muted" style="font-size: 11px; text-transform: uppercase; font-weight: 700;">Escalated Tickets</div>
                                    <div style="font-size: 22px; font-weight: 700; color: #d97706;"><?php echo number_format($escalatedSessions); ?></div>
                                    <small class="text-warning" style="font-size: 10.5px;"><i class="fas fa-ticket-alt"></i> Created in WHMCS</small>
                                </div>
                            </div>
                        </a>
                    </div>
                    <div class="col-md-2" style="width: 20%;">
                        <a href="<?php echo $baseActionUrl; ?>&tab=sessions&rating=1" style="text-decoration: none; color: inherit; display: block;">
                            <div class="panel panel-default" style="border-radius: 8px; border-left: 4px solid #ec4899; transition: transform 0.15s ease;" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform='translateY(0)'">
                                <div class="panel-body" style="padding: 15px;">
                                    <div class="text-muted" style="font-size: 11px; text-transform: uppercase; font-weight: 700;">AI CSAT Quality</div>
                                    <div style="font-size: 22px; font-weight: 700; color: #be185d;">
                                        <?php if (!empty($csatStats['total_ratings'])): ?>
                                            <?php echo $csatStats['csat_percent']; ?>% <span style="font-size: 12px; font-weight: normal; color: var(--sdv-text-muted, #64748b);">(<?php echo $csatStats['positive_ratings']; ?> 👍 / <?php echo $csatStats['negative_ratings']; ?> 👎)</span>
                                        <?php else: ?>
                                            <span style="font-size: 14px; font-weight: 500; color: var(--sdv-text-muted, #94a3b8);">No ratings yet</span>
                                        <?php endif; ?>
                                    </div>
                                    <small class="text-muted" style="font-size: 10.5px;">Click to filter positive</small>
                                </div>
                            </div>
                        </a>
                    </div>
                </div>

                <!-- Comprehensive Search & Multi-Attribute Filters Toolbar -->
                <div class="panel panel-default" style="border-radius: 8px; margin-bottom: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.03);">
                    <div class="panel-body" style="padding: 14px 18px; background: #fbfcfe;">
                        <form method="get" action="addonmodules.php" class="form-inline" style="display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between;">
                            <input type="hidden" name="module" value="sahdevcloud">
                            <input type="hidden" name="action" value="client_chat">
                            <input type="hidden" name="tab" value="sessions">

                            <div style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center; flex: 1;">
                                <!-- Search Input -->
                                <div class="input-group" style="min-width: 260px;">
                                    <span class="input-group-addon" style="background: var(--sdv-bg-surface, #fff);"><i class="fas fa-search text-muted"></i></span>
                                    <input type="text" name="q" class="form-control" placeholder="Search name, email, IP, UUID, message..." value="<?php echo htmlspecialchars($searchQ); ?>">
                                </div>

                                <!-- Status Filter -->
                                <select name="status" class="form-control" onchange="this.form.submit();">
                                    <option value="">All Statuses</option>
                                    <option value="active" <?php echo $filterStatus === 'active' ? 'selected' : ''; ?>>🟢 Active Chats</option>
                                    <option value="taken_over" <?php echo $filterStatus === 'taken_over' ? 'selected' : ''; ?>>🟣 Staff Taken Over</option>
                                    <option value="escalated_ticket" <?php echo $filterStatus === 'escalated_ticket' ? 'selected' : ''; ?>>🟠 Ticket Opened</option>
                                    <option value="closed" <?php echo $filterStatus === 'closed' ? 'selected' : ''; ?>>⚪ Closed</option>
                                </select>

                                <!-- User Type Filter -->
                                <select name="user_type" class="form-control" onchange="this.form.submit();">
                                    <option value="">All Visitors</option>
                                    <option value="client" <?php echo $filterUser === 'client' ? 'selected' : ''; ?>>👤 Logged-in Clients</option>
                                    <option value="guest" <?php echo $filterUser === 'guest' ? 'selected' : ''; ?>>🌐 Guest Visitors</option>
                                </select>

                                <!-- CSAT Rating Filter -->
                                <select name="rating" class="form-control" onchange="this.form.submit();">
                                    <option value="">All CSAT</option>
                                    <option value="1" <?php echo $filterRating === '1' ? 'selected' : ''; ?>>👍 Rated Helpful</option>
                                    <option value="-1" <?php echo $filterRating === '-1' ? 'selected' : ''; ?>>👎 Rated Unhelpful</option>
                                    <option value="unrated" <?php echo $filterRating === 'unrated' ? 'selected' : ''; ?>>⚪ Unrated</option>
                                </select>

                                <!-- Date Range Filter -->
                                <select name="date_range" class="form-control" onchange="this.form.submit();">
                                    <option value="">All Time</option>
                                    <option value="today" <?php echo $filterDate === 'today' ? 'selected' : ''; ?>>📅 Today</option>
                                    <option value="7d" <?php echo $filterDate === '7d' ? 'selected' : ''; ?>>📅 Last 7 Days</option>
                                    <option value="30d" <?php echo $filterDate === '30d' ? 'selected' : ''; ?>>📅 Last 30 Days</option>
                                </select>

                                <!-- Sort Filter -->
                                <select name="sort" class="form-control" onchange="this.form.submit();">
                                    <option value="newest" <?php echo $filterSort === 'newest' ? 'selected' : ''; ?>>Sort: Newest First</option>
                                    <option value="most_active" <?php echo $filterSort === 'most_active' ? 'selected' : ''; ?>>Sort: Most Active</option>
                                    <option value="most_messages" <?php echo $filterSort === 'most_messages' ? 'selected' : ''; ?>>Sort: Most Messages</option>
                                    <option value="oldest" <?php echo $filterSort === 'oldest' ? 'selected' : ''; ?>>Sort: Oldest First</option>
                                </select>

                                <!-- Per Page Limit -->
                                <select name="limit" class="form-control" onchange="this.form.submit();" title="Page size">
                                    <option value="15" <?php echo $perPage === 15 ? 'selected' : ''; ?>>15 / page</option>
                                    <option value="25" <?php echo $perPage === 25 ? 'selected' : ''; ?>>25 / page</option>
                                    <option value="50" <?php echo $perPage === 50 ? 'selected' : ''; ?>>50 / page</option>
                                    <option value="100" <?php echo $perPage === 100 ? 'selected' : ''; ?>>100 / page</option>
                                </select>

                                <button type="submit" class="btn btn-primary"><i class="fas fa-filter"></i> Apply</button>

                                <?php if (!empty($searchQ) || !empty($filterStatus) || !empty($filterUser) || !empty($filterRating) || !empty($filterDate) || $filterSort !== 'newest'): ?>
                                    <a href="<?php echo $baseActionUrl; ?>&tab=sessions" class="btn btn-default text-danger" title="Clear all filters"><i class="fas fa-times"></i> Reset</a>
                                <?php endif; ?>
                            </div>

                            <div style="display: flex; gap: 8px; align-items: center;">
                                <!-- Live Auto-Refresh Toggle -->
                                <button type="button" id="sdv-autorefresh-btn" class="btn btn-default btn-sm" style="font-weight: 600;" onclick="toggleAutoRefresh();">
                                    <i class="fas fa-sync-alt" id="sdv-refresh-icon"></i> <span id="sdv-refresh-label">Live Monitor (30s)</span>
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Sessions Table Panel -->
                <div class="panel panel-default" style="border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.04);">
                    <div class="panel-heading" style="background: var(--sdv-bg-surface, #fff); padding: 14px 20px; display: flex; justify-content: space-between; align-items: center;">
                        <div>
                            <strong style="font-size: 15px;"><i class="fas fa-list"></i> Customer Live Chat Conversations</strong>
                            <span class="text-muted" style="font-size: 12px; margin-left: 8px;">
                                Showing <?php echo $totalFilteredSessions > 0 ? ($offset + 1) : 0; ?> to <?php echo min($offset + $perPage, $totalFilteredSessions); ?> of <?php echo number_format($totalFilteredSessions); ?> sessions
                            </span>
                        </div>
                        <div style="display: flex; gap: 8px; align-items: center;">
                            <!-- Purge Empty Abandoned Sessions Form -->
                            <form method="post" action="<?php echo $baseActionUrl; ?>&tab=sessions" style="margin: 0;" onsubmit="return confirm('Purge all abandoned visitor sessions that have 0 messages? This will optimize database storage without touching real chats.');">
                                <?php echo $csrfToken; ?>
                                <input type="hidden" name="purge_empty_sessions" value="1">
                                <button type="submit" class="btn btn-default btn-xs text-muted" title="Clean abandoned visitor sessions with 0 messages">
                                    <i class="fas fa-broom"></i> Clean 0-msg Sessions
                                </button>
                            </form>
                        </div>
                    </div>
                    <div class="panel-body" style="padding: 0;">
                        <div class="table-responsive" style="margin-bottom: 0;">
                            <table class="table table-hover" style="margin-bottom: 0; vertical-align: middle;">
                                <thead>
                                    <tr style="background: var(--sdv-bg-nested, #f8fafc); font-size: 12px; color: var(--sdv-text-muted, #475569);">
                                        <th style="width: 140px;">ID & Channel</th>
                                        <th style="min-width: 180px;">Customer / Visitor</th>
                                        <th style="width: 130px;">Status</th>
                                        <th style="min-width: 250px;">Messages & Preview</th>
                                        <th style="width: 110px;">CSAT</th>
                                        <th style="width: 140px;">Timeline</th>
                                        <th style="text-align: right; width: 170px;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (count($sessionsList) === 0): ?>
                                        <tr>
                                            <td colspan="7" class="text-center" style="padding: 45px; color: var(--sdv-text-muted, #94a3b8);">
                                                <i class="fas fa-comments" style="font-size: 28px; margin-bottom: 10px; display: block;"></i>
                                                No customer chat conversations matched your filter criteria.<br>
                                                <a href="<?php echo $baseActionUrl; ?>&tab=sessions" class="btn btn-default btn-xs" style="margin-top: 10px;">Clear Filters</a>
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($sessionsList as $s): ?>
                                            <?php
                                            $msgCount = (int)($s->message_count ?? 0);
                                            $clientInfo = 'Guest Visitor';
                                            if ($s->client_id > 0) {
                                                $cName = trim(($s->client_firstname ?? '') . ' ' . ($s->client_lastname ?? '')) ?: 'Client #' . $s->client_id;
                                                $cEmail = $s->client_email ?? '';
                                                $clientInfo = '<a href="clientssummary.php?userid=' . (int)$s->client_id . '" target="_blank" style="font-weight: 600; color: #0d6efd;"><i class="fas fa-user-circle"></i> ' . htmlspecialchars($cName) . '</a>';
                                                if (!empty($cEmail)) {
                                                    $clientInfo .= '<br><small class="text-muted" style="font-size: 11px;">' . htmlspecialchars($cEmail) . '</small>';
                                                }
                                            } else {
                                                $meta = !empty($s->metadata_json) ? json_decode($s->metadata_json, true) : [];
                                                $ip = $meta['ip'] ?? 'Guest IP';
                                                $clientInfo = '<span class="label label-default" style="font-size: 10.5px;"><i class="fas fa-globe"></i> Guest</span> <small class="text-muted" style="font-size: 11px;">' . htmlspecialchars($ip) . '</small>';
                                            }

                                            // Status Badges
                                            $statusBadge = '<span class="label label-success" style="font-size: 11px;"><i class="fas fa-circle" style="font-size: 7px;"></i> Active</span>';
                                            if ($s->status === 'taken_over') {
                                                $statusBadge = '<span class="label label-info" style="font-size: 11px; background-color: #7c3aed;"><i class="fas fa-user-shield"></i> Staff Active</span>';
                                            } elseif ($s->status === 'escalated_ticket') {
                                                $meta = !empty($s->metadata_json) ? json_decode($s->metadata_json, true) : [];
                                                $ticketId = $meta['ticket_id'] ?? null;
                                                if ($ticketId) {
                                                    $statusBadge = '<a href="supporttickets.php?action=view&id=' . (int)$ticketId . '" target="_blank" class="label label-warning" style="font-size: 11px;"><i class="fas fa-ticket-alt"></i> Ticket #' . (int)$ticketId . '</a>';
                                                } else {
                                                    $statusBadge = '<span class="label label-warning" style="font-size: 11px;"><i class="fas fa-ticket-alt"></i> Ticket Opened</span>';
                                                }
                                            } elseif ($s->status === 'closed') {
                                                $statusBadge = '<span class="label label-default" style="font-size: 11px;">Closed</span>';
                                            }

                                            // Preview snippet
                                            $lastPreview = trim((string)($s->last_message_preview ?? ''));
                                            if (mb_strlen($lastPreview) > 75) {
                                                $lastPreview = mb_substr($lastPreview, 0, 75) . '...';
                                            }

                                            // CSAT Rating
                                            $ratingHtml = '<span class="text-muted" style="font-size: 11px;">-</span>';
                                            if (isset($s->latest_rating) && $s->latest_rating !== null) {
                                                if ((int)$s->latest_rating === 1) {
                                                    $ratingHtml = '<span class="label label-success" style="font-size: 10.5px;" title="Client rated helpful"><i class="fas fa-thumbs-up"></i> Helpful</span>';
                                                } elseif ((int)$s->latest_rating === -1) {
                                                    $ratingHtml = '<span class="label label-danger" style="font-size: 10.5px;" title="Client rated unhelpful"><i class="fas fa-thumbs-down"></i> Unhelpful</span>';
                                                }
                                            }

                                            // Recency indicator
                                            $isRecent = false;
                                            if ($s->last_message_at && \Carbon\Carbon::parse($s->last_message_at)->diffInMinutes() < 10 && $s->status !== 'closed') {
                                                $isRecent = true;
                                            }
                                            ?>
                                            <tr style="<?php echo $isRecent ? 'background-color: #f0fdf4;' : ''; ?>">
                                                <td>
                                                    <div style="font-weight: 700; color: var(--sdv-text-primary, #1e293b); font-size: 13px;">
                                                        #<?php echo (int)$s->id; ?>
                                                        <?php if ($isRecent): ?>
                                                            <span class="badge" style="background: #10b981; font-size: 9px; padding: 2px 5px;">LIVE</span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <small class="text-muted" style="font-family: monospace; font-size: 10px;"><?php echo htmlspecialchars(substr($s->session_uuid, 0, 14)); ?>...</small>
                                                </td>
                                                <td><?php echo $clientInfo; ?></td>
                                                <td><?php echo $statusBadge; ?></td>
                                                <td>
                                                    <span class="badge" style="background: var(--sdv-bg-nested, #e2e8f0); color: var(--sdv-text-secondary, #334155); font-size: 11px;"><?php echo $msgCount; ?> msgs</span>
                                                    <?php if (!empty($lastPreview)): ?>
                                                        <div style="font-size: 11.5px; color: var(--sdv-text-muted, #64748b); margin-top: 3px; font-style: italic;">
                                                            "<?php echo htmlspecialchars($lastPreview); ?>"
                                                        </div>
                                                    <?php else: ?>
                                                        <div style="font-size: 11px; color: var(--sdv-text-muted, #94a3b8); margin-top: 3px;">No messages sent yet</div>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?php echo $ratingHtml; ?></td>
                                                <td>
                                                    <small class="text-muted" title="Session Started: <?php echo htmlspecialchars($s->created_at); ?>">
                                                        <i class="far fa-clock"></i> <?php echo htmlspecialchars(\Carbon\Carbon::parse($s->created_at)->diffForHumans()); ?>
                                                    </small>
                                                    <?php if ($s->last_message_at): ?>
                                                        <br><small class="text-muted" style="font-size: 10px;">Active: <?php echo htmlspecialchars(\Carbon\Carbon::parse($s->last_message_at)->diffForHumans()); ?></small>
                                                    <?php endif; ?>
                                                </td>
                                                <td style="text-align: right; white-space: nowrap;">
                                                    <a href="<?php echo $baseActionUrl; ?>&tab=sessions&view_session=<?php echo (int)$s->id; ?><?php echo !empty($searchQ) ? '&q=' . urlencode($searchQ) : ''; ?>&p=<?php echo $page; ?>&limit=<?php echo $perPage; ?>" class="btn btn-primary btn-xs" title="View chat transcript & live drawer">
                                                        <i class="fas fa-eye"></i> Transcript
                                                    </a>
                                                    <a href="<?php echo $baseActionUrl; ?>&export_session=<?php echo (int)$s->id; ?>" class="btn btn-default btn-xs" title="Download .txt transcript">
                                                        <i class="fas fa-download"></i>
                                                    </a>
                                                    <?php if ($s->status !== 'closed'): ?>
                                                        <form method="post" action="<?php echo $baseActionUrl; ?>&tab=sessions&p=<?php echo $page; ?>&limit=<?php echo $perPage; ?>" style="display: inline-block; margin: 0;">
                                                            <?php echo $csrfToken; ?>
                                                            <input type="hidden" name="close_chat_session" value="1">
                                                            <input type="hidden" name="session_id" value="<?php echo (int)$s->id; ?>">
                                                            <button type="submit" class="btn btn-default btn-xs" onclick="return confirm('Mark chat session #<?php echo (int)$s->id; ?> as closed?');" title="Close Session">
                                                                <i class="fas fa-times text-danger"></i>
                                                            </button>
                                                        </form>
                                                    <?php else: ?>
                                                        <form method="post" action="<?php echo $baseActionUrl; ?>&tab=sessions&p=<?php echo $page; ?>&limit=<?php echo $perPage; ?>" style="display: inline-block; margin: 0;">
                                                            <?php echo $csrfToken; ?>
                                                            <input type="hidden" name="reopen_chat_session" value="1">
                                                            <input type="hidden" name="session_id" value="<?php echo (int)$s->id; ?>">
                                                            <button type="submit" class="btn btn-default btn-xs" title="Reopen Closed Session">
                                                                <i class="fas fa-undo text-success"></i>
                                                            </button>
                                                        </form>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Server-Side Pagination Bar -->
                    <?php if ($totalPages > 1): ?>
                        <div class="panel-footer" style="background: var(--sdv-bg-surface, #fff); padding: 12px 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                            <div class="text-muted" style="font-size: 12px;">
                                Showing Page <strong><?php echo $page; ?></strong> of <strong><?php echo $totalPages; ?></strong> (<?php echo number_format($totalFilteredSessions); ?> total conversations)
                            </div>
                            <div>
                                <ul class="pagination pagination-sm" style="margin: 0;">
                                    <?php
                                    $pageBaseParams = "&tab=sessions&limit={$perPage}";
                                    if (!empty($searchQ)) $pageBaseParams .= '&q=' . urlencode($searchQ);
                                    if (!empty($filterStatus)) $pageBaseParams .= '&status=' . urlencode($filterStatus);
                                    if (!empty($filterUser)) $pageBaseParams .= '&user_type=' . urlencode($filterUser);
                                    if (!empty($filterRating)) $pageBaseParams .= '&rating=' . urlencode($filterRating);
                                    if (!empty($filterDate)) $pageBaseParams .= '&date_range=' . urlencode($filterDate);
                                    if ($filterSort !== 'newest') $pageBaseParams .= '&sort=' . urlencode($filterSort);

                                    // Previous button
                                    if ($page > 1): ?>
                                        <li><a href="<?php echo $baseActionUrl . $pageBaseParams . '&p=' . ($page - 1); ?>">&laquo; Prev</a></li>
                                    <?php else: ?>
                                        <li class="disabled"><span>&laquo; Prev</span></li>
                                    <?php endif; ?>

                                    <?php
                                    $startPage = max(1, $page - 3);
                                    $endPage = min($totalPages, $page + 3);
                                    if ($startPage > 1): ?>
                                        <li><a href="<?php echo $baseActionUrl . $pageBaseParams . '&p=1'; ?>">1</a></li>
                                        <?php if ($startPage > 2): ?><li class="disabled"><span>...</span></li><?php endif; ?>
                                    <?php endif; ?>

                                    <?php for ($pNum = $startPage; $pNum <= $endPage; $pNum++): ?>
                                        <li class="<?php echo $pNum === $page ? 'active' : ''; ?>">
                                            <a href="<?php echo $baseActionUrl . $pageBaseParams . '&p=' . $pNum; ?>"><?php echo $pNum; ?></a>
                                        </li>
                                    <?php endfor; ?>

                                    <?php if ($endPage < $totalPages): ?>
                                        <?php if ($endPage < $totalPages - 1): ?><li class="disabled"><span>...</span></li><?php endif; ?>
                                        <li><a href="<?php echo $baseActionUrl . $pageBaseParams . '&p=' . $totalPages; ?>"><?php echo $totalPages; ?></a></li>
                                    <?php endif; ?>

                                    <?php // Next button
                                    if ($page < $totalPages): ?>
                                        <li><a href="<?php echo $baseActionUrl . $pageBaseParams . '&p=' . ($page + 1); ?>">Next &raquo;</a></li>
                                    <?php else: ?>
                                        <li class="disabled"><span>Next &raquo;</span></li>
                                    <?php endif; ?>
                                </ul>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Slide-over Transcript Drawer with Live Staff Reply & Client Profile -->
                <?php if ($viewSession): ?>
                    <?php
                    $drawerReturnUrl = $baseActionUrl . '&tab=sessions&p=' . $page . '&limit=' . $perPage;
                    if (!empty($searchQ)) $drawerReturnUrl .= '&q=' . urlencode($searchQ);
                    if (!empty($filterStatus)) $drawerReturnUrl .= '&status=' . urlencode($filterStatus);

                    $vMeta = !empty($viewSession->metadata_json) ? json_decode($viewSession->metadata_json, true) : [];
                    $vTicketId = $vMeta['ticket_id'] ?? null;
                    ?>
                    <!-- Drawer Backdrop -->
                    <div id="sahdevDrawerBackdrop" style="position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(15, 23, 42, 0.5); z-index: 99998;" onclick="window.location.href='<?php echo $drawerReturnUrl; ?>';"></div>

                    <!-- Slide-out Drawer Panel -->
                    <div id="sahdevTranscriptDrawer" style="position: fixed; top: 0; right: 0; width: 620px; max-width: 95vw; height: 100vh; background: var(--sdv-bg-surface, #ffffff); box-shadow: -10px 0 35px rgba(0,0,0,0.25); z-index: 99999; display: flex; flex-direction: column; animation: sdvDrawerSlide 0.2s ease-out; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;">
                        <style>
                            @keyframes sdvDrawerSlide { from { transform: translateX(100%); } to { transform: translateX(0); } }
                        </style>

                        <!-- Drawer Header -->
                        <div style="background: var(--sdv-bg-nested, #0f172a); color: #ffffff; padding: 16px 22px; display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #1e293b;">
                            <div>
                                <div style="display: flex; align-items: center; gap: 8px;">
                                    <strong style="font-size: 16px;">Chat #<?php echo (int)$viewSession->id; ?></strong>
                                    <?php if ($viewSession->status === 'taken_over'): ?>
                                        <span class="label label-info" style="background: #7c3aed; font-size: 10px;">STAFF TAKEN OVER</span>
                                    <?php elseif ($viewSession->status === 'active'): ?>
                                        <span class="label label-success" style="font-size: 10px;">AI ACTIVE</span>
                                    <?php elseif ($viewSession->status === 'escalated_ticket'): ?>
                                        <span class="label label-warning" style="font-size: 10px;">ESCALATED TICKET</span>
                                    <?php else: ?>
                                        <span class="label label-default" style="font-size: 10px;">CLOSED</span>
                                    <?php endif; ?>
                                </div>
                                <div style="font-size: 11.5px; color: var(--sdv-text-muted, #94a3b8); font-family: monospace; margin-top: 2px;">UUID: <?php echo htmlspecialchars($viewSession->session_uuid); ?></div>
                            </div>
                            <div style="display: flex; align-items: center; gap: 8px;">
                                <button type="button" class="btn btn-default btn-xs" onclick="copyTranscriptToClipboard();" title="Copy full transcript formatted to clipboard">
                                    <i class="fas fa-copy"></i> Copy
                                </button>
                                <a href="<?php echo $baseActionUrl; ?>&export_session=<?php echo (int)$viewSession->id; ?>" class="btn btn-default btn-xs" title="Download .txt transcript">
                                    <i class="fas fa-download"></i> .txt
                                </a>
                                <a href="<?php echo $drawerReturnUrl; ?>" style="color: var(--sdv-text-muted, #94a3b8); font-size: 24px; text-decoration: none; margin-left: 8px; line-height: 1;" title="Close Drawer (Esc)">&times;</a>
                            </div>
                        </div>

                        <!-- Customer Overview Card -->
                        <div style="padding: 12px 20px; background: var(--sdv-bg-nested, #f8fafc); border-bottom: 1px solid var(--sdv-border, #e2e8f0); font-size: 12px;">
                            <?php if ($viewClient): ?>
                                <div style="display: flex; justify-content: space-between; align-items: center;">
                                    <div>
                                        <div style="font-weight: 700; color: var(--sdv-text-primary, #0f172a); font-size: 13.5px;">
                                            <i class="fas fa-user-circle text-primary"></i> <?php echo htmlspecialchars($viewClient->firstname . ' ' . $viewClient->lastname); ?>
                                            <?php if (!empty($viewClient->companyname)): ?>
                                                <span class="text-muted">(<?php echo htmlspecialchars($viewClient->companyname); ?>)</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="text-muted" style="font-size: 11.5px;">
                                            <i class="fas fa-envelope"></i> <?php echo htmlspecialchars($viewClient->email); ?> &bull; Client ID #<?php echo (int)$viewClient->id; ?>
                                        </div>
                                    </div>
                                    <div style="display: flex; gap: 8px; align-items: center;">
                                        <span class="badge" style="background: #3b82f6;" title="Active/Suspended Products"><?php echo $viewClientServicesCount; ?> Services</span>
                                        <span class="badge" style="background: #64748b;" title="Total Support Tickets"><?php echo $viewClientTicketsCount; ?> Tickets</span>
                                        <a href="clientssummary.php?userid=<?php echo (int)$viewClient->id; ?>" target="_blank" class="btn btn-default btn-xs" style="font-weight: 600;">
                                            WHMCS Profile &rarr;
                                        </a>
                                    </div>
                                </div>
                            <?php else: ?>
                                <div style="display: flex; justify-content: space-between; align-items: center;">
                                    <div>
                                        <strong style="color: var(--sdv-text-secondary, #334155);"><i class="fas fa-globe text-muted"></i> Guest Visitor</strong>
                                        <div class="text-muted" style="font-size: 11.5px;">
                                            IP: <code><?php echo htmlspecialchars($vMeta['ip'] ?? 'Unknown'); ?></code>
                                            <?php if (!empty($vMeta['browser'])): ?>
                                                &bull; <?php echo htmlspecialchars($vMeta['browser']); ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <span class="label label-default">Unauthenticated</span>
                                </div>
                            <?php endif; ?>

                            <!-- Ticket Cross-Link Notice if Escalated -->
                            <?php if ($vTicketId || $viewSession->status === 'escalated_ticket'): ?>
                                <div style="margin-top: 10px; padding: 8px 12px; background: #fef3c7; border: 1px solid #fde68a; border-radius: 6px; display: flex; justify-content: space-between; align-items: center;">
                                    <span style="color: #92400e; font-weight: 600;">
                                        <i class="fas fa-ticket-alt"></i> Escalated to Ticket <?php echo $vTicketId ? '#' . (int)$vTicketId : ''; ?>
                                    </span>
                                    <?php if ($vTicketId): ?>
                                        <a href="supporttickets.php?action=view&id=<?php echo (int)$vTicketId; ?>" target="_blank" class="btn btn-warning btn-xs" style="font-weight: 600;">
                                            Open Ticket in WHMCS &rarr;
                                        </a>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Chat Messages Transcript Stream -->
                        <div id="sdvTranscriptContainer" style="flex: 1; overflow-y: auto; padding: 20px; background: var(--sdv-bg-nested, #f1f5f9); display: flex; flex-direction: column; gap: 14px;">
                            <?php if (count($viewMessages) === 0): ?>
                                <div class="text-center text-muted" style="padding: 50px 20px;">
                                    <i class="far fa-comment-dots" style="font-size: 32px; color: var(--sdv-text-secondary, #cbd5e1); margin-bottom: 8px; display: block;"></i>
                                    No messages recorded in this chat session yet.
                                </div>
                            <?php else: ?>
                                <?php foreach ($viewMessages as $vm): ?>
                                    <?php
                                    $isUser = ($vm->sender_type === 'user');
                                    $isStaff = ($vm->sender_type === 'staff');
                                    $isSystem = ($vm->sender_type === 'system');

                                    if ($isSystem): ?>
                                        <div style="align-self: center; background: var(--sdv-bg-nested, #e2e8f0); color: var(--sdv-text-muted, #475569); padding: 4px 12px; border-radius: 9999px; font-size: 11px; font-style: italic;">
                                            <i class="fas fa-info-circle"></i> <?php echo htmlspecialchars($vm->message_text); ?>
                                        </div>
                                        <?php continue;
                                    endif;

                                    $align = $isUser ? 'flex-end' : 'flex-start';
                                    if ($isUser) {
                                        $bubbleBg = '#0d6efd';
                                        $bubbleColor = '#ffffff';
                                        $bubbleBorder = '#0d6efd';
                                        $senderLabel = $vm->sender_name ?: 'Customer';
                                    } elseif ($isStaff) {
                                        $bubbleBg = '#7c3aed';
                                        $bubbleColor = '#ffffff';
                                        $bubbleBorder = '#6d28d9';
                                        $senderLabel = ($vm->sender_name ?: 'Staff') . ' (Staff Reply)';
                                    } else {
                                        // Assistant
                                        $bubbleBg = '#ffffff';
                                        $bubbleColor = '#0f172a';
                                        $bubbleBorder = '#cbd5e1';
                                        $senderLabel = $vm->sender_name ?: 'Sahdev AI Assistant';
                                    }
                                    ?>
                                    <div class="sdv-transcript-msg" data-sender="<?php echo htmlspecialchars($senderLabel); ?>" data-time="<?php echo htmlspecialchars(\Carbon\Carbon::parse($vm->created_at)->format('Y-m-d H:i')); ?>" data-text="<?php echo htmlspecialchars($vm->message_text); ?>" style="align-self: <?php echo $align; ?>; max-width: 82%;">
                                        <div style="font-size: 11px; color: var(--sdv-text-muted, #64748b); margin-bottom: 4px; text-align: <?php echo $isUser ? 'right' : 'left'; ?>;">
                                            <strong><?php echo htmlspecialchars($senderLabel); ?></strong> &bull; <?php echo htmlspecialchars(\Carbon\Carbon::parse($vm->created_at)->format('g:i A')); ?>
                                        </div>
                                        <div style="background:  <?php echo $bubbleBg; ?>; color:  <?php echo $bubbleColor; ?>; padding: 11px 15px; border-radius: 12px; border: 1px solid <?php echo $bubbleBorder; ?>; font-size: 13.5px; line-height: 1.5; word-break: break-word; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
                                            <?php echo nl2br(htmlspecialchars($vm->message_text)); ?>
                                        </div>
                                        <?php if (!empty($vm->rating)): ?>
                                            <div style="margin-top: 4px; font-size: 11px; text-align: left;">
                                                <?php if ((int)$vm->rating === 1): ?>
                                                    <span class="label label-success"><i class="fas fa-thumbs-up"></i> Helpful</span>
                                                <?php else: ?>
                                                    <span class="label label-danger"><i class="fas fa-thumbs-down"></i> Unhelpful</span>
                                                <?php endif; ?>
                                                <?php if (!empty($vm->rating_feedback)): ?>
                                                    <span class="text-muted" style="margin-left: 5px; font-style: italic;">"<?php echo htmlspecialchars($vm->rating_feedback); ?>"</span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>

                        <!-- Live Staff Reply Bar & Actions Footer -->
                        <div style="background: var(--sdv-bg-surface, #ffffff); border-top: 1px solid var(--sdv-border, #e2e8f0); padding: 14px 20px;">
                            <?php if ($viewSession->status !== 'closed'): ?>
                                <form method="post" action="<?php echo $drawerReturnUrl; ?>&view_session=<?php echo (int)$viewSession->id; ?>" style="margin-bottom: 10px;">
                                    <?php echo $csrfToken; ?>
                                    <input type="hidden" name="session_id" value="<?php echo (int)$viewSession->id; ?>">
                                    <div class="input-group">
                                        <textarea name="staff_message" rows="2" class="form-control" placeholder="Type live staff message to client... (Automatically puts chat in takeover mode)" style="resize: vertical; font-size: 13px;" required></textarea>
                                        <span class="input-group-btn" style="vertical-align: bottom;">
                                            <button type="submit" name="send_staff_message" value="1" class="btn btn-primary" style="height: 54px; font-weight: 600;">
                                                <i class="fas fa-paper-plane"></i> Send Reply
                                            </button>
                                        </span>
                                    </div>
                                </form>
                            <?php endif; ?>

                            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
                                <div style="display: flex; gap: 6px;">
                                    <?php if ($viewSession->status === 'active'): ?>
                                        <form method="post" action="<?php echo $drawerReturnUrl; ?>&view_session=<?php echo (int)$viewSession->id; ?>" style="margin: 0; display: inline-block;">
                                            <?php echo $csrfToken; ?>
                                            <input type="hidden" name="takeover_chat_session" value="1">
                                            <input type="hidden" name="session_id" value="<?php echo (int)$viewSession->id; ?>">
                                            <button type="submit" class="btn btn-warning btn-xs" title="Pause AI and take over live session">
                                                <i class="fas fa-user-shield"></i> Take Over Chat
                                            </button>
                                        </form>
                                    <?php elseif ($viewSession->status === 'taken_over'): ?>
                                        <form method="post" action="<?php echo $drawerReturnUrl; ?>&view_session=<?php echo (int)$viewSession->id; ?>" style="margin: 0; display: inline-block;">
                                            <?php echo $csrfToken; ?>
                                            <input type="hidden" name="release_takeover_session" value="1">
                                            <input type="hidden" name="session_id" value="<?php echo (int)$viewSession->id; ?>">
                                            <button type="submit" class="btn btn-info btn-xs" title="Hand session back to AI Assistant">
                                                <i class="fas fa-robot"></i> Hand Back to AI
                                            </button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if ($viewSession->status !== 'closed'): ?>
                                        <form method="post" action="<?php echo $drawerReturnUrl; ?>" style="margin: 0; display: inline-block;">
                                            <?php echo $csrfToken; ?>
                                            <input type="hidden" name="close_chat_session" value="1">
                                            <input type="hidden" name="session_id" value="<?php echo (int)$viewSession->id; ?>">
                                            <button type="submit" class="btn btn-default btn-xs text-danger" onclick="return confirm('Close chat session #<?php echo (int)$viewSession->id; ?>?');">
                                                <i class="fas fa-times"></i> Close Session
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <form method="post" action="<?php echo $drawerReturnUrl; ?>&view_session=<?php echo (int)$viewSession->id; ?>" style="margin: 0; display: inline-block;">
                                            <?php echo $csrfToken; ?>
                                            <input type="hidden" name="reopen_chat_session" value="1">
                                            <input type="hidden" name="session_id" value="<?php echo (int)$viewSession->id; ?>">
                                            <button type="submit" class="btn btn-success btn-xs">
                                                <i class="fas fa-undo"></i> Reopen Session
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>

                                <div>
                                    <a href="<?php echo $drawerReturnUrl; ?>" class="btn btn-default btn-sm">Close Drawer</a>
                                </div>
                            </div>
                        </div>
                    </div>

                    <script>
                    function copyTranscriptToClipboard() {
                        var msgs = document.querySelectorAll('.sdv-transcript-msg');
                        var text = '=== SAHDEV CHAT TRANSCRIPT #<?php echo (int)$viewSession->id; ?> ===\n\n';
                        msgs.forEach(function(el) {
                            var sender = el.getAttribute('data-sender') || 'User';
                            var time = el.getAttribute('data-time') || '';
                            var body = el.getAttribute('data-text') || '';
                            text += '[' + time + '] ' + sender + ':\n' + body + '\n\n';
                        });
                        text += '=== END OF TRANSCRIPT ===';

                        if (navigator.clipboard && window.isSecureContext) {
                            navigator.clipboard.writeText(text).then(function() {
                                alert('Transcript successfully copied to clipboard!');
                            });
                        } else {
                            var ta = document.createElement('textarea');
                            ta.value = text;
                            document.body.appendChild(ta);
                            ta.select();
                            document.execCommand('copy');
                            document.body.removeChild(ta);
                            alert('Transcript successfully copied to clipboard!');
                        }
                    }

                    // Auto scroll to bottom of transcript
                    (function() {
                        var c = document.getElementById('sdvTranscriptContainer');
                        if (c) c.scrollTop = c.scrollHeight;
                    })();

                    // Close on Escape key
                    document.addEventListener('keydown', function(e) {
                        if (e.key === 'Escape') {
                            window.location.href = '<?php echo $drawerReturnUrl; ?>';
                        }
                    });
                    </script>
                <?php endif; ?>

                <script>
                // Live Auto-Refresh (30s) logic
                var refreshTimer = null;
                var refreshSeconds = 30;
                var isAutoRefreshActive = (localStorage.getItem('sahdev_chat_autorefresh') === '1');

                function updateRefreshUI() {
                    var btn = document.getElementById('sdv-autorefresh-btn');
                    var icon = document.getElementById('sdv-refresh-icon');
                    var lbl = document.getElementById('sdv-refresh-label');
                    if (!btn) return;

                    if (isAutoRefreshActive) {
                        btn.className = 'btn btn-success btn-sm';
                        icon.className = 'fas fa-sync-alt fa-spin';
                        lbl.textContent = 'Live Active (' + refreshSeconds + 's)';
                    } else {
                        btn.className = 'btn btn-default btn-sm';
                        icon.className = 'fas fa-sync-alt';
                        lbl.textContent = 'Live Monitor (30s)';
                    }
                }

                function toggleAutoRefresh() {
                    isAutoRefreshActive = !isAutoRefreshActive;
                    localStorage.setItem('sahdev_chat_autorefresh', isAutoRefreshActive ? '1' : '0');
                    if (isAutoRefreshActive) {
                        startCountdown();
                    } else {
                        clearInterval(refreshTimer);
                        refreshSeconds = 30;
                    }
                    updateRefreshUI();
                }

                function startCountdown() {
                    clearInterval(refreshTimer);
                    refreshSeconds = 30;
                    refreshTimer = setInterval(function() {
                        refreshSeconds--;
                        updateRefreshUI();
                        if (refreshSeconds <= 0) {
                            clearInterval(refreshTimer);
                            window.location.reload();
                        }
                    }, 1000);
                }

                if (isAutoRefreshActive) {
                    startCountdown();
                }
                updateRefreshUI();
                </script>
            <?php endif; ?>

            <!-- ── TAB 3: DATA SOURCES & SELF-HELP SCOPE ───────────────────────── -->
            <?php if ($currentTab === 'datasources'): ?>
                <!-- ── CARD 3: WEBSITE DATA SOURCES & AI SUMMARIES MANAGEMENT ── -->
                <div id="sectionWebsiteDataSources" class="panel panel-default" style="border-radius: 8px; margin-bottom: 25px; box-shadow: 0 1px 4px rgba(0,0,0,0.04); overflow: hidden;">
                    <div class="panel-heading" style="background: linear-gradient(to right, var(--sdv-bg-nested, #f8fafc), var(--sdv-bg-surface, #ffffff)); padding: 16px 20px; border-bottom: 1px solid var(--sdv-border, #e2e8f0); display: flex; align-items: center; justify-content: space-between;">
                        <div>
                            <strong style="font-size: 15px; color: var(--sdv-text-primary, #0f172a);">
                                <i class="fas fa-network-wired text-primary" style="margin-right: 6px;"></i> Website AI-Summary Data Sources (Public Grounding)
                            </strong>
                            <span class="badge" style="background: #10b981; color: #fff; font-size: 11px; margin-left: 8px; padding: 4px 8px;">Presales &amp; Guests Safe</span>
                        </div>
                        <div>
                            <button type="button" class="btn btn-success btn-sm" data-toggle="modal" data-target="#modalAddWebsiteSource" style="font-weight: 600; border-radius: 6px;">
                                <i class="fas fa-plus-circle" style="margin-right: 5px;"></i> Add Website Data Source
                            </button>
                        </div>
                    </div>
                    <div class="panel-body" style="padding: 20px;">
                        <?php if (empty($websiteDataSources)): ?>
                            <div style="text-align: center; padding: 40px 20px; background: var(--sdv-bg-nested, #f8fafc); border: 2px dashed var(--sdv-border, #cbd5e1); border-radius: 8px;">
                                <div style="width: 54px; height: 54px; line-height: 54px; border-radius: 50%; background: #e0f2fe; color: #0284c7; font-size: 24px; margin: 0 auto 15px auto;">
                                    <i class="fas fa-globe"></i>
                                </div>
                                <h4 style="font-weight: 700; color: var(--sdv-text-primary, #1e293b); margin-bottom: 8px;">No Website Data Sources Configured Yet</h4>
                                <p class="text-muted" style="max-width: 560px; margin: 0 auto 18px auto; font-size: 13.5px; line-height: 1.6;">
                                    Link external website JSON summaries (such as <code>https://hostingspell.com/ai-summary</code>) or paste custom JSON/text. Client Live Chat will automatically ingest this knowledge to answer presales, specs, pricing, and FAQ queries for both guests and logged-in clients.
                                </p>
                                <button type="button" class="btn btn-primary btn-sm" data-toggle="modal" data-target="#modalAddWebsiteSource" style="font-weight: 600; border-radius: 6px; padding: 8px 18px;">
                                    <i class="fas fa-plus-circle" style="margin-right: 5px;"></i> Add Your First Website Source
                                </button>
                            </div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-hover" style="margin-bottom: 0; vertical-align: middle;">
                                    <thead>
                                        <tr style="background: var(--sdv-bg-nested, #f8fafc); font-size: 12px; color: var(--sdv-text-muted, #64748b); text-transform: uppercase; letter-spacing: 0.5px;">
                                            <th style="padding: 12px 14px;">Website / Source</th>
                                            <th style="padding: 12px 14px;">Type</th>
                                            <th style="padding: 12px 14px;">Sync Status &amp; Cache</th>
                                            <th style="padding: 12px 14px; text-align: center;">Status</th>
                                            <th style="padding: 12px 14px; text-align: right;">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($websiteDataSources as $ws): ?>
                                            <?php
                                                $cacheBytes = !empty($ws->cached_content) ? strlen($ws->cached_content) : 0;
                                                $cacheKb = round($cacheBytes / 1024, 1);
                                                $previewSnippet = \SahdevCloud\Lib\WebsiteDataSourcesService::formatWebsiteForPrompt($ws);
                                            ?>
                                            <tr>
                                                <td style="padding: 14px;">
                                                    <div style="font-weight: 700; color: var(--sdv-text-primary, #1e293b); font-size: 14px;">
                                                        <i class="fas <?php echo $ws->source_type === 'url' ? 'fa-globe text-primary' : 'fa-code text-info'; ?>" style="margin-right: 6px;"></i>
                                                        <?php echo \SahdevCloud\Lib\DisplayText::label($ws->name); ?>
                                                    </div>
                                                    <?php if ($ws->source_type === 'url' && !empty($ws->source_url)): ?>
                                                        <div style="font-size: 12px; color: var(--sdv-text-muted, #64748b); margin-top: 3px;">
                                                            <a href="<?php echo htmlspecialchars($ws->source_url); ?>" target="_blank" rel="noopener noreferrer" style="color: #0284c7; text-decoration: none;">
                                                                <?php echo htmlspecialchars($ws->source_url); ?> <i class="fas fa-external-link-alt" style="font-size: 10px;"></i>
                                                            </a>
                                                        </div>
                                                    <?php elseif ($ws->source_type === 'custom'): ?>
                                                        <div style="font-size: 11.5px; color: var(--sdv-text-muted, #64748b); margin-top: 3px;">
                                                            <span class="text-muted"><i class="fas fa-file-alt"></i> Custom Input (<?php echo number_format($cacheBytes); ?> bytes)</span>
                                                        </div>
                                                    <?php endif; ?>
                                                </td>
                                                <td style="padding: 14px; vertical-align: middle;">
                                                    <?php if ($ws->source_type === 'url'): ?>
                                                        <span class="label label-primary" style="font-weight: 600; font-size: 11px;"><i class="fas fa-sync-alt"></i> JSON URL</span>
                                                    <?php else: ?>
                                                        <span class="label label-default" style="font-weight: 600; font-size: 11px;"><i class="fas fa-keyboard"></i> Custom Input</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td style="padding: 14px; vertical-align: middle;">
                                                    <?php if ($ws->sync_status === 'success'): ?>
                                                        <span class="label label-success" style="font-size: 11px;"><i class="fas fa-check-circle"></i> Synced</span>
                                                        <div style="font-size: 11px; color: var(--sdv-text-muted, #64748b); margin-top: 3px;">
                                                            <?php echo $cacheKb; ?> KB cached <?php echo !empty($ws->last_synced_at) ? '• ' . \Carbon\Carbon::parse($ws->last_synced_at)->diffForHumans() : ''; ?>
                                                        </div>
                                                    <?php elseif ($ws->sync_status === 'error'): ?>
                                                        <span class="label label-danger" style="font-size: 11px;" title="<?php echo htmlspecialchars($ws->sync_error ?? ''); ?>">
                                                            <i class="fas fa-exclamation-triangle"></i> Error
                                                        </span>
                                                        <div style="font-size: 11px; color: #dc2626; margin-top: 3px; max-width: 250px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" title="<?php echo htmlspecialchars($ws->sync_error ?? ''); ?>">
                                                            <?php echo htmlspecialchars($ws->sync_error ?? 'Sync failed'); ?>
                                                        </div>
                                                    <?php else: ?>
                                                        <span class="label label-warning" style="font-size: 11px;"><i class="fas fa-clock"></i> Pending Sync</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td style="padding: 14px; text-align: center; vertical-align: middle;">
                                                    <form method="post" action="<?php echo $baseActionUrl; ?>&tab=datasources" style="display: inline-block; margin: 0;">
                                                        <?php echo $csrfToken; ?>
                                                        <input type="hidden" name="toggle_website_datasource" value="1">
                                                        <input type="hidden" name="website_id" value="<?php echo (int)$ws->id; ?>">
                                                        <button type="submit" class="btn btn-xs <?php echo !empty($ws->is_enabled) ? 'btn-success' : 'btn-default'; ?>" style="border-radius: 12px; padding: 2px 10px; font-weight: 600;" title="Click to toggle status">
                                                            <?php echo !empty($ws->is_enabled) ? '<i class="fas fa-toggle-on"></i> Active' : '<i class="fas fa-toggle-off"></i> Disabled'; ?>
                                                        </button>
                                                    </form>
                                                </td>
                                                <td style="padding: 14px; text-align: right; vertical-align: middle;">
                                                    <div class="btn-group" role="group">
                                                        <?php if ($ws->source_type === 'url'): ?>
                                                            <form method="post" action="<?php echo $baseActionUrl; ?>&tab=datasources" style="display: inline-block; margin: 0;">
                                                                <?php echo $csrfToken; ?>
                                                                <input type="hidden" name="sync_website_datasource" value="1">
                                                                <input type="hidden" name="website_id" value="<?php echo (int)$ws->id; ?>">
                                                                <button type="submit" class="btn btn-default btn-xs" title="Sync / Fetch now from URL">
                                                                    <i class="fas fa-sync text-primary"></i> Sync
                                                                </button>
                                                            </form>
                                                        <?php endif; ?>

                                                        <button type="button" class="btn btn-default btn-xs btn-preview-ws" data-name="<?php echo \SahdevCloud\Lib\DisplayText::label($ws->name); ?>" data-content="<?php echo htmlspecialchars($previewSnippet); ?>" title="Preview AI grounding digest">
                                                            <i class="fas fa-eye text-info"></i> Preview
                                                        </button>

                                                        <button type="button" class="btn btn-default btn-xs btn-edit-ws"
                                                            data-id="<?php echo (int)$ws->id; ?>"
                                                            data-name="<?php echo \SahdevCloud\Lib\DisplayText::label($ws->name); ?>"
                                                            data-type="<?php echo htmlspecialchars($ws->source_type); ?>"
                                                            data-url="<?php echo htmlspecialchars($ws->source_url ?? ''); ?>"
                                                            data-custom="<?php echo htmlspecialchars($ws->custom_content ?? ''); ?>"
                                                            data-enabled="<?php echo (int)$ws->is_enabled; ?>"
                                                            title="Edit website data source">
                                                            <i class="fas fa-edit text-warning"></i> Edit
                                                        </button>

                                                        <?php if ($ws->source_type === 'url' && $ws->sync_status === 'error'): ?>
                                                            <button type="button" class="btn btn-default btn-xs btn-paste-json"
                                                                data-id="<?php echo (int)$ws->id; ?>"
                                                                data-name="<?php echo \SahdevCloud\Lib\DisplayText::label($ws->name); ?>"
                                                                data-url="<?php echo htmlspecialchars($ws->source_url ?? ''); ?>"
                                                                data-enabled="<?php echo (int)$ws->is_enabled; ?>"
                                                                title="Cloudflare/WAF blocked server sync? Click to import via browser or paste JSON">
                                                                <i class="fas fa-keyboard text-success"></i> Paste JSON
                                                            </button>
                                                        <?php endif; ?>

                                                        <form method="post" action="<?php echo $baseActionUrl; ?>&tab=datasources" style="display: inline-block; margin: 0;" onsubmit="return confirm('Are you sure you want to delete this website data source?');">
                                                            <?php echo $csrfToken; ?>
                                                            <input type="hidden" name="delete_website_datasource" value="1">
                                                            <input type="hidden" name="website_id" value="<?php echo (int)$ws->id; ?>">
                                                            <button type="submit" class="btn btn-default btn-xs" title="Delete">
                                                                <i class="fas fa-trash text-danger"></i>
                                                            </button>
                                                        </form>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- MODAL: ADD WEBSITE DATA SOURCE -->
                <div class="modal fade" id="modalAddWebsiteSource" tabindex="-1" role="dialog">
                    <div class="modal-dialog modal-lg" role="document">
                        <div class="modal-content" style="border-radius: 8px;">
                            <form method="post" action="<?php echo $baseActionUrl; ?>&tab=datasources">
                                <?php echo $csrfToken; ?>
                                <input type="hidden" name="add_website_datasource" value="1">
                                
                                <div class="modal-header" style="background: var(--sdv-bg-nested, #f8fafc); border-bottom: 1px solid var(--sdv-border, #e2e8f0);">
                                    <button type="button" class="close" data-dismiss="modal">&times;</button>
                                    <h4 class="modal-title" style="font-weight: 700; color: var(--sdv-text-primary, #1e293b);">
                                        <i class="fas fa-globe text-primary" style="margin-right: 6px;"></i> Add Website AI-Summary Data Source
                                    </h4>
                                </div>
                                <div class="modal-body" style="padding: 24px;">
                                    <div class="form-group">
                                        <label style="font-weight: 600; color: var(--sdv-text-primary, #1e293b);">Website / Source Label <span class="text-danger">*</span></label>
                                        <input type="text" name="website_name" class="form-control" placeholder="e.g. HostingSpell Main Website" required style="border-radius: 6px;">
                                        <span class="help-block" style="font-size: 11.5px;">A human-readable label identifying this website source.</span>
                                    </div>

                                    <div class="form-group">
                                        <label style="font-weight: 600; color: var(--sdv-text-primary, #1e293b);">Source Type</label>
                                        <div style="display: flex; gap: 20px; margin-top: 4px;">
                                            <label style="font-weight: 500; cursor: pointer;">
                                                <input type="radio" name="source_type" value="url" checked onchange="toggleAddWsType('url')">
                                                <i class="fas fa-link text-primary" style="margin-left: 4px;"></i> Fetch from JSON Summary URL
                                            </label>
                                            <label style="font-weight: 500; cursor: pointer;">
                                                <input type="radio" name="source_type" value="custom" onchange="toggleAddWsType('custom')">
                                                <i class="fas fa-keyboard text-info" style="margin-left: 4px;"></i> Custom JSON / Text Input
                                            </label>
                                        </div>
                                    </div>

                                    <div id="addWsUrlGroup" class="form-group">
                                        <label style="font-weight: 600; color: var(--sdv-text-primary, #1e293b);">JSON Summary URL <span class="text-danger">*</span></label>
                                        <div class="input-group">
                                            <input type="url" name="source_url" id="add_ws_url" class="form-control" placeholder="https://hostingspell.com/ai-summary" style="border-radius: 6px 0 0 6px;">
                                            <span class="input-group-btn">
                                                <button type="button" class="btn btn-default" id="btnAddFetchBrowser" style="border-radius: 0 6px 6px 0; font-weight: 600;" title="Fetch directly in your browser to bypass server-side IP blocks and preview content">
                                                    <i class="fas fa-cloud-download-alt text-primary"></i> Fetch via Browser
                                                </button>
                                            </span>
                                        </div>
                                        <span class="help-block" style="font-size: 11.5px;">
                                            Direct link to your website's AI summary JSON (e.g. <code>https://hostingspell.com/ai-summary</code>). Sahdev fetches, validates, and caches it automatically. If your host blocks server IPs, use <strong>Fetch via Browser</strong> to import it immediately.
                                        </span>
                                        <div id="addWsFetchFeedback" style="display: none; margin-top: 8px;"></div>
                                    </div>

                                    <div id="addWsCustomGroup" class="form-group" style="display: none;">
                                        <label style="font-weight: 600; color: var(--sdv-text-primary, #1e293b);">Custom JSON / Markdown Content</label>
                                        <textarea name="custom_content" class="form-control" rows="10" placeholder='{"name": "My Hosting", "company": {...}, "hosting_products": {...}}' style="font-family: monospace; font-size: 12px; border-radius: 6px;"></textarea>
                                        <span class="help-block" style="font-size: 11.5px;">
                                            Paste any structured JSON summary or plain markdown describing your website, plans, and policies.
                                        </span>
                                    </div>

                                    <div class="checkbox" style="margin-top: 15px;">
                                        <label style="font-weight: 600; color: var(--sdv-text-primary, #1e293b);">
                                            <input type="checkbox" name="is_enabled" value="1" checked> Enable immediately in Client Live Chat
                                        </label>
                                    </div>
                                </div>
                                <div class="modal-footer" style="background: var(--sdv-bg-nested, #f8fafc); border-top: 1px solid var(--sdv-border, #e2e8f0);">
                                    <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                                    <button type="submit" class="btn btn-primary" style="font-weight: 600;">
                                        <i class="fas fa-save" style="margin-right: 4px;"></i> Save &amp; Synchronize Source
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- MODAL: EDIT WEBSITE DATA SOURCE -->
                <div class="modal fade" id="modalEditWebsiteSource" tabindex="-1" role="dialog">
                    <div class="modal-dialog modal-lg" role="document">
                        <div class="modal-content" style="border-radius: 8px;">
                            <form method="post" action="<?php echo $baseActionUrl; ?>&tab=datasources">
                                <?php echo $csrfToken; ?>
                                <input type="hidden" name="edit_website_datasource" value="1">
                                <input type="hidden" name="website_id" id="edit_ws_id" value="">
                                
                                <div class="modal-header" style="background: var(--sdv-bg-nested, #f8fafc); border-bottom: 1px solid var(--sdv-border, #e2e8f0);">
                                    <button type="button" class="close" data-dismiss="modal">&times;</button>
                                    <h4 class="modal-title" style="font-weight: 700; color: var(--sdv-text-primary, #1e293b);">
                                        <i class="fas fa-edit text-warning" style="margin-right: 6px;"></i> Edit Website AI-Summary Data Source
                                    </h4>
                                </div>
                                <div class="modal-body" style="padding: 24px;">
                                    <div class="form-group">
                                        <label style="font-weight: 600; color: var(--sdv-text-primary, #1e293b);">Website / Source Label <span class="text-danger">*</span></label>
                                        <input type="text" name="website_name" id="edit_ws_name" class="form-control" required style="border-radius: 6px;">
                                    </div>

                                    <div class="form-group">
                                        <label style="font-weight: 600; color: var(--sdv-text-primary, #1e293b);">Source Type</label>
                                        <div style="display: flex; gap: 20px; margin-top: 4px;">
                                            <label style="font-weight: 500; cursor: pointer;">
                                                <input type="radio" name="source_type" id="edit_ws_type_url" value="url" onchange="toggleEditWsType('url')">
                                                <i class="fas fa-link text-primary" style="margin-left: 4px;"></i> Fetch from JSON Summary URL
                                            </label>
                                            <label style="font-weight: 500; cursor: pointer;">
                                                <input type="radio" name="source_type" id="edit_ws_type_custom" value="custom" onchange="toggleEditWsType('custom')">
                                                <i class="fas fa-keyboard text-info" style="margin-left: 4px;"></i> Custom JSON / Text Input
                                            </label>
                                        </div>
                                    </div>

                                    <div id="editWsUrlGroup" class="form-group">
                                        <label style="font-weight: 600; color: var(--sdv-text-primary, #1e293b);">JSON Summary URL</label>
                                        <div class="input-group">
                                            <input type="url" name="source_url" id="edit_ws_url" class="form-control" style="border-radius: 6px 0 0 6px;">
                                            <span class="input-group-btn">
                                                <button type="button" class="btn btn-default" id="btnEditFetchBrowser" style="border-radius: 0 6px 6px 0; font-weight: 600;" title="Fetch directly in your browser to bypass server-side IP blocks and preview content">
                                                    <i class="fas fa-cloud-download-alt text-primary"></i> Fetch via Browser
                                                </button>
                                            </span>
                                        </div>
                                        <span class="help-block" style="font-size: 11.5px;">Saving a changed URL triggers a re-sync automatically. Or click <strong>Fetch via Browser</strong> to import directly into Custom Input.</span>
                                        <div id="editWsFetchFeedback" style="display: none; margin-top: 8px;"></div>
                                    </div>

                                    <div id="editWsCustomGroup" class="form-group" style="display: none;">
                                        <label style="font-weight: 600; color: var(--sdv-text-primary, #1e293b);">Custom JSON / Markdown Content</label>
                                        <textarea name="custom_content" id="edit_ws_custom" class="form-control" rows="10" style="font-family: monospace; font-size: 12px; border-radius: 6px;"></textarea>
                                    </div>

                                    <div class="checkbox" style="margin-top: 15px;">
                                        <label style="font-weight: 600; color: var(--sdv-text-primary, #1e293b);">
                                            <input type="checkbox" name="is_enabled" id="edit_ws_enabled" value="1"> Enable in Client Live Chat
                                        </label>
                                    </div>
                                </div>
                                <div class="modal-footer" style="background: var(--sdv-bg-nested, #f8fafc); border-top: 1px solid var(--sdv-border, #e2e8f0);">
                                    <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                                    <button type="submit" class="btn btn-primary" style="font-weight: 600;">
                                        <i class="fas fa-save" style="margin-right: 4px;"></i> Save Changes
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- MODAL: PREVIEW AI GROUNDING DIGEST -->
                <div class="modal fade" id="modalPreviewWebsiteSource" tabindex="-1" role="dialog">
                    <div class="modal-dialog modal-lg" role="document">
                        <div class="modal-content" style="border-radius: 8px;">
                            <div class="modal-header" style="background: var(--sdv-bg-nested, #f8fafc); border-bottom: 1px solid var(--sdv-border, #e2e8f0);">
                                <button type="button" class="close" data-dismiss="modal">&times;</button>
                                <h4 class="modal-title" style="font-weight: 700; color: var(--sdv-text-primary, #1e293b);">
                                    <i class="fas fa-eye text-info" style="margin-right: 6px;"></i> AI Grounding Digest Preview: <span id="previewWsTitle"></span>
                                </h4>
                            </div>
                            <div class="modal-body" style="padding: 20px;">
                                <p class="text-muted" style="font-size: 12.5px; margin-bottom: 12px;">
                                    Below is the exact token-efficient knowledge digest compiled from this data source that is injected into the AI's system prompt during Client Live Chat conversations.
                                </p>
                                <pre id="previewWsContent" style="background: var(--sdv-bg-nested, #0f172a); color: var(--sdv-text-secondary, #e2e8f0); padding: 16px; border-radius: 6px; max-height: 480px; overflow-y: auto; font-family: monospace; font-size: 12px; line-height: 1.6; white-space: pre-wrap; word-break: break-word;"></pre>
                            </div>
                            <div class="modal-footer" style="background: var(--sdv-bg-nested, #f8fafc); border-top: 1px solid var(--sdv-border, #e2e8f0);">
                                <button type="button" class="btn btn-default" data-dismiss="modal">Close Preview</button>
                            </div>
                        </div>
                    </div>
                </div>

                <script>
                function toggleAddWsType(type) {
                    if (type === 'custom') {
                        document.getElementById('addWsUrlGroup').style.display = 'none';
                        document.getElementById('addWsCustomGroup').style.display = 'block';
                    } else {
                        document.getElementById('addWsUrlGroup').style.display = 'block';
                        document.getElementById('addWsCustomGroup').style.display = 'none';
                    }
                }

                function toggleEditWsType(type) {
                    if (type === 'custom') {
                        document.getElementById('editWsUrlGroup').style.display = 'none';
                        document.getElementById('editWsCustomGroup').style.display = 'block';
                    } else {
                        document.getElementById('editWsUrlGroup').style.display = 'block';
                        document.getElementById('editWsCustomGroup').style.display = 'none';
                    }
                }

                document.addEventListener('DOMContentLoaded', function() {
                    // Edit button handler
                    $('.btn-edit-ws').on('click', function() {
                        var id = $(this).data('id');
                        var name = $(this).data('name');
                        var type = $(this).data('type');
                        var url = $(this).data('url');
                        var custom = $(this).data('custom');
                        var enabled = $(this).data('enabled');

                        $('#edit_ws_id').val(id);
                        $('#edit_ws_name').val(name);
                        if (type === 'custom') {
                            $('#edit_ws_type_custom').prop('checked', true);
                            toggleEditWsType('custom');
                        } else {
                            $('#edit_ws_type_url').prop('checked', true);
                            toggleEditWsType('url');
                        }
                        $('#edit_ws_url').val(url);
                        $('#edit_ws_custom').val(custom);
                        $('#edit_ws_enabled').prop('checked', enabled == 1);
                        $('#modalEditWebsiteSource').modal('show');
                    });

                    // Preview button handler
                    $('.btn-preview-ws').on('click', function() {
                        var name = $(this).data('name');
                        var content = $(this).data('content');
                        $('#previewWsTitle').text(name);
                        $('#previewWsContent').text(content || '(Empty content. Click "Sync" to fetch from URL.)');
                        $('#modalPreviewWebsiteSource').modal('show');
                    });

                    // Browser fetch helper
                    function handleBrowserFetch(urlInputId, customTextareaId, radioCustomId, toggleFn, feedbackDivId, btnId) {
                        var url = $(urlInputId).val().trim();
                        if (!url) {
                            alert('Please enter a valid URL first.');
                            $(urlInputId).focus();
                            return;
                        }
                        var $btn = $(btnId);
                        var $feedback = $(feedbackDivId);
                        var origHtml = $btn.html();
                        $btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin"></i> Fetching...');
                        $feedback.show().html('<div class="alert alert-info" style="padding: 8px 12px; font-size: 12px; margin-bottom: 0;"><i class="fas fa-spinner fa-spin"></i> Requesting URL directly from your browser...</div>');

                        fetch(url, {
                            method: 'GET',
                            headers: { 'Accept': 'application/json, text/plain, */*' }
                        })
                        .then(function(res) {
                            if (!res.ok) {
                                throw new Error('HTTP ' + res.status + ' ' + res.statusText);
                            }
                            return res.text();
                        })
                        .then(function(rawText) {
                            try {
                                var parsed = JSON.parse(rawText);
                                rawText = JSON.stringify(parsed, null, 2);
                            } catch(e) {}
                            $(customTextareaId).val(rawText);
                            $(radioCustomId).prop('checked', true);
                            toggleFn('custom');
                            $btn.prop('disabled', false).html(origHtml);
                            $feedback.html('<div class="alert alert-success" style="padding: 8px 12px; font-size: 12px; margin-bottom: 0;"><i class="fas fa-check-circle"></i> Successfully imported ' + rawText.length + ' bytes! Switched to Custom Input. Click "Save Changes" to store.</div>');
                        })
                        .catch(function(err) {
                            $btn.prop('disabled', false).html(origHtml);
                            $feedback.html('<div class="alert alert-warning" style="padding: 8px 12px; font-size: 12px; margin-bottom: 0;"><i class="fas fa-exclamation-triangle"></i> Browser note: ' + err.message + '. If CORS prevents direct browser fetch, open <a href="' + url + '" target="_blank" style="font-weight:bold; text-decoration:underline;">' + url + '</a> in a new tab, copy the JSON, and paste it into Custom Input.</div>');
                        });
                    }

                    $('#btnAddFetchBrowser').on('click', function() {
                        handleBrowserFetch('#add_ws_url', 'textarea[name="custom_content"]', 'input[name="source_type"][value="custom"]', toggleAddWsType, '#addWsFetchFeedback', '#btnAddFetchBrowser');
                    });

                    $('#btnEditFetchBrowser').on('click', function() {
                        handleBrowserFetch('#edit_ws_url', '#edit_ws_custom', '#edit_ws_type_custom', toggleEditWsType, '#editWsFetchFeedback', '#btnEditFetchBrowser');
                    });

                    // Quick Paste JSON button handler
                    $('.btn-paste-json').on('click', function() {
                        var id = $(this).data('id');
                        var name = $(this).data('name');
                        var url = $(this).data('url');
                        var enabled = $(this).data('enabled');

                        $('#edit_ws_id').val(id);
                        $('#edit_ws_name').val(name);
                        $('#edit_ws_url').val(url);
                        $('#edit_ws_type_custom').prop('checked', true);
                        toggleEditWsType('custom');
                        $('#edit_ws_enabled').prop('checked', enabled == 1);
                        $('#editWsFetchFeedback').show().html('<div class="alert alert-info" style="padding: 8px 12px; font-size: 12px; margin-bottom: 0;"><i class="fas fa-info-circle"></i> Paste your JSON below (or click "Fetch via Browser"), then click "Save Changes".</div>');
                        $('#modalEditWebsiteSource').modal('show');
                        setTimeout(function() { $('#edit_ws_custom').focus(); }, 300);
                    });
                });
                </script>
            <?php endif; ?>

        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Enterprise AI + Human Live Support Console (Tawk.to Style).
     * Provides real-time visitor queues, sneak-peek keystroke monitoring,
     * live staff takeover with configurable inactivity timers, AI Co-Pilot
     * suggestion generation, client profile watcher, and 1-click ticket conversion.
     */
    public function live_console()
    {
        $adminId = (int) ($_SESSION['adminid'] ?? 0);
        require_once dirname(__DIR__) . '/lib/PermissionService.php';
        require_once dirname(__DIR__) . '/lib/SchemaManager.php';
        require_once dirname(__DIR__) . '/lib/ChatService.php';
        \SahdevCloud\Lib\SchemaManager::ensureAll();

        if (!\SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE)) {
            return $this->getNavigationMarkup('live_console') . '<div class="sahdev-page-container"><div class="alert alert-danger">Access Denied: Missing permissions for Live Support Console.</div></div>';
        }

        $admin = Capsule::table('tbladmins')->where('id', $adminId)->first(['firstname', 'lastname', 'username', 'email']);
        $adminName = $admin ? trim($admin->firstname . ' ' . $admin->lastname) : "Staff Agent";
        $settings = Capsule::table('tblsahdevcli_settings')->first();
        $pollInterval = max(1, min(10, (int)($settings->client_chat_console_poll_interval ?? 2)));
        $soundType = $settings->client_chat_sound_type ?? 'chime';
        $soundEnabled = !empty($settings->client_chat_sound_admin_alert ?? 1);
        $alertDuration = max(3, min(120, (int)($settings->client_chat_alert_duration ?? 15)));
        $moduleLink = htmlspecialchars($this->moduleVars['modulelink']);
        $ajaxEndpoint = 'addonmodules.php?module=sahdevcloud&sahdev_act=ajax_handler';

        $initialSessionUuid = trim((string)($_GET['session_uuid'] ?? ''));
        $autoClaim = !empty($_GET['auto_claim']);

        // Fetch support departments for ticket conversion modal
        $departments = Capsule::table('tblticketdepartments')->orderBy('order', 'asc')->get(['id', 'name']);
        $defaultDeptId = $departments->first()->id ?? 1;

        $isStandalone = !empty($_GET['standalone']);

        ob_start();
        ?>
        <?php if (!$isStandalone): ?>
            <?php echo $this->getNavigationMarkup('live_console'); ?>
        <?php endif; ?>

        <div class="sahdev-page-container sdv-live-console-wrapper" style="<?php echo $isStandalone ? 'margin:0;padding:12px;height:100vh;box-sizing:border-box;' : 'margin-top:15px;'; ?>">
            <!-- Top Control Bar -->
            <div class="sdv-console-topbar" style="display:flex;align-items:center;justify-content:space-between;background: var(--sdv-bg-nested, #0f172a);color: var(--sdv-text-primary, #f8fafc);padding:12px 20px;border-radius:10px 10px 0 0;box-shadow:0 4px 12px rgba(0,0,0,0.15);">
                <div class="sdv-topbar-left" style="display:flex;align-items:center;gap:14px;">
                    <div style="width:36px;height:36px;border-radius:8px;background: linear-gradient(135deg, #0284c7, #6366f1);display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0;">
                        <i class="fas fa-satellite-dish"></i>
                    </div>
                    <div>
                        <div style="font-weight:700;font-size:16px;letter-spacing:-0.2px;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                            Sahdev Live Support Console
                            <span style="font-size:11px;font-weight:600;padding:2px 8px;border-radius:12px;background: #10b981;color: #fff;">
                                <span style="display:inline-block;width:6px;height:6px;border-radius:50%;background: var(--sdv-bg-surface, #fff);margin-right:4px;animation:pulseDot 1.5s infinite;"></span> LIVE
                            </span>
                        </div>
                        <div class="sdv-topbar-subtext" style="font-size:12px;color: var(--sdv-text-muted, #94a3b8);">
                            Operator: <strong style="color: var(--sdv-text-secondary, #e2e8f0);"><?php echo htmlspecialchars($adminName); ?></strong> <span class="sdv-poll-info">&bull; Adaptive micro-polling: <strong><?php echo $pollInterval; ?>s</strong></span>
                        </div>
                    </div>
                </div>

                <div class="sdv-topbar-tools" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    <button type="button" id="toggleSoundBtn" class="btn btn-sm" style="background: var(--sdv-bg-surface, #1e293b);border: 1px solid var(--sdv-border, #334155);color: var(--sdv-text-secondary, #e2e8f0);font-weight:600;border-radius:6px;" title="Toggle audio alert chime">
                        <i class="fas fa-volume-up text-success" id="soundIcon"></i> <span id="soundText">Sound On</span>
                    </button>

                    <button type="button" id="triggerSoundTestBtn" class="btn btn-sm" style="background: var(--sdv-bg-surface, #1e293b);border: 1px solid var(--sdv-border, #334155);color: var(--sdv-text-muted, #94a3b8);border-radius:6px;" title="Test audio notification">
                        <i class="fas fa-play"></i> <span class="sdv-btn-label">Test Chime</span>
                    </button>

                    <button type="button" id="linkMobileAppBtn" class="btn btn-sm" style="background: #0284c7;border: none;color: #fff;font-weight:600;border-radius:6px;" title="Link Sahdev Mobile App (Android/Flutter) via QR Code">
                        <i class="fas fa-mobile-alt"></i> <span class="sdv-btn-label">Pair Mobile App</span>
                    </button>

                    <?php if (!$isStandalone): ?>
                        <button type="button" id="popOutConsoleBtn" class="btn btn-sm" style="background: #3b82f6;border: none;color: #fff;font-weight:600;border-radius:6px;" title="Pop-out to dedicated full-screen window for multi-monitor setups">
                            <i class="fas fa-external-link-alt"></i> <span class="sdv-btn-label">Pop Out Window</span>
                        </button>
                    <?php else: ?>
                        <button type="button" onclick="window.close()" class="btn btn-sm btn-default" style="border-radius:6px;">
                            <i class="fas fa-times"></i> <span class="sdv-btn-label">Close Window</span>
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Main 3-Column Layout Workspace -->
            <div id="liveConsoleApp" class="sdv-live-console-app view-queue<?php echo $isStandalone ? ' is-standalone' : ''; ?>" style="display:grid;grid-template-columns:330px 1fr 340px;height:calc(100vh - <?php echo $isStandalone ? '95px' : '230px'; ?>);min-height:600px;background: var(--sdv-bg-nested, #f8fafc);border: 1px solid var(--sdv-border, #cbd5e1);border-top: none;border-radius:0 0 10px 10px;overflow:hidden;box-shadow:0 8px 24px rgba(0,0,0,0.06);position:relative;">
                
                <!-- Backdrop for mobile/tablet slide-over drawer -->
                <div id="sideWatcherBackdrop" class="sdv-watcher-backdrop"></div>

                <!-- ── COLUMN 1: SESSIONS QUEUE & FILTERS ────────────────────────── -->
                <div class="sdv-console-col-queue" style="border-right: 1px solid var(--sdv-border, #e2e8f0);background: var(--sdv-bg-surface, #ffffff);display:flex;flex-direction:column;overflow:hidden;">
                    <!-- Filter Tabs -->
                    <div style="padding:12px;border-bottom: 1px solid var(--sdv-border, #e2e8f0);background: var(--sdv-bg-nested, #f8fafc);">
                        <div style="position:relative;margin-bottom:10px;">
                            <i class="fas fa-search" style="position:absolute;left:10px;top:10px;color: var(--sdv-text-muted, #94a3b8);font-size:12px;"></i>
                            <input type="text" id="queueSearch" placeholder="Search visitor name, email, UUID..." style="width:100%;padding:7px 10px 7px 30px;font-size:12px;border: 1px solid var(--sdv-border, #cbd5e1);border-radius:6px;box-sizing:border-box;">
                        </div>
                        <div style="display:flex;gap:4px;overflow-x:auto;" id="queueFilterTabs">
                            <button type="button" class="q-tab active" data-filter="all">All</button>
                            <button type="button" class="q-tab" data-filter="active">Active</button>
                            <button type="button" class="q-tab" data-filter="summoned">
                                <span style="display:inline-block;width:6px;height:6px;border-radius:50%;background: #ef4444;margin-right:3px;"></span>Summoned
                            </button>
                            <button type="button" class="q-tab" data-filter="taken_over">Takeovers</button>
                            <button type="button" class="q-tab" data-filter="closed">History</button>
                        </div>
                    </div>

                    <!-- Session Cards List -->
                    <div id="queueListContainer" style="flex:1;overflow-y:auto;padding:8px;">
                        <div style="text-align:center;padding:40px 15px;color: var(--sdv-text-muted, #94a3b8);font-size:13px;">
                            <i class="fas fa-spinner fa-spin" style="font-size:20px;margin-bottom:8px;"></i>
                            <div>Connecting to live stream...</div>
                        </div>
                    </div>
                </div>

                <!-- ── COLUMN 2: LIVE CONVERSATION & SNEAK-PEEK COMPOSER ────────── -->
                <div class="sdv-console-col-chat" style="display:flex;flex-direction:column;background: var(--sdv-bg-surface, #ffffff);overflow:hidden;position:relative;">
                    <!-- Chat Header -->
                    <div id="chatViewHeader" class="sdv-chat-view-header" style="padding:12px 18px;border-bottom: 1px solid var(--sdv-border, #e2e8f0);background: var(--sdv-bg-surface, #ffffff);display:flex;align-items:center;justify-content:space-between;min-height:55px;">
                        <div class="sdv-chat-header-main" style="display:flex;align-items:center;gap:10px;flex:1;min-width:0;">
                            <button type="button" id="btnBackToQueue" class="btn btn-sm btn-default sdv-mobile-back-btn" title="Back to visitor queue" aria-label="Back to visitor queue" style="display:none;border-radius:6px;height:34px;width:34px;padding:0;align-items:center;justify-content:center;flex-shrink:0;">
                                <i class="fas fa-arrow-left"></i>
                            </button>
                            <div id="chatHeaderDetails" style="display:flex;flex-direction:column;gap:2px;min-width:0;">
                                <div style="font-size:13px;color: var(--sdv-text-muted, #64748b);">Select a conversation from the left queue to begin live monitoring or takeover.</div>
                            </div>
                        </div>
                        <div id="chatHeaderActions" style="display:none;align-items:center;gap:8px;flex-wrap:wrap;">
                            <!-- Takeover Controls injected dynamically -->
                        </div>
                    </div>

                    <!-- Messages Thread Scroll Area -->
                    <div id="chatMessagesScroll" style="flex:1;overflow-y:auto;padding:20px;background: var(--sdv-bg-nested, #f8fafc);display:flex;flex-direction:column;gap:12px;">
                        <div style="margin:auto;text-align:center;color: var(--sdv-text-muted, #94a3b8);font-size:13px;padding:30px;">
                            <i class="fas fa-comments" style="font-size:36px;color: var(--sdv-text-secondary, #cbd5e1);margin-bottom:10px;"></i>
                            <div>No conversation selected</div>
                        </div>
                    </div>

                    <!-- Staff Reply Composer -->
                    <div id="chatComposerContainer" style="border-top: 1px solid var(--sdv-border, #e2e8f0);background: var(--sdv-bg-surface, #ffffff);padding:12px 16px;display:none;flex-direction:column;gap:8px;position:relative;">
                        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;">
                            <div style="font-size:11.5px;color: var(--sdv-text-muted, #64748b);font-weight:600;">
                                <i class="fas fa-user-shield text-success"></i> Replying as Staff: <strong><?php echo htmlspecialchars($adminName); ?></strong>
                            </div>
                            <div style="display:flex;align-items:center;gap:6px;">
                                <button type="button" id="btnOpenCannedModal" class="btn btn-xs" style="background: var(--sdv-bg-nested, #f8fafc);color: #0284c7;font-weight:600;border: 1px solid #bae6fd;border-radius:4px;" title="Browse and manage canned responses (/ shortcuts)">
                                    <i class="fas fa-bolt"></i> Canned Responses
                                </button>
                                <button type="button" id="btnAiSuggestReply" class="btn btn-xs" style="background: var(--sdv-bg-nested, #f1f5f9);color: #4f46e5;font-weight:600;border: 1px solid #c7d2fe;border-radius:4px;" title="AI Co-Pilot generates contextual draft suggestion">
                                    <i class="fas fa-magic"></i> <span class="sdv-ai-suggest-text">AI Co-Pilot Suggest Reply</span>
                                </button>
                            </div>
                        </div>
                        <div style="position:relative;display:flex;gap:10px;align-items:flex-end;">
                            <textarea id="staffReplyInput" rows="2" placeholder="Type message as human staff agent... (Type / for shortcuts, Enter to send)" style="flex:1;padding:10px 12px;font-size:14px;border: 1px solid var(--sdv-border, #cbd5e1);border-radius:6px;resize:none;outline:none;line-height:1.4;box-sizing:border-box;"></textarea>
                            <button type="button" id="btnSendStaffReply" class="btn btn-primary" style="height:44px;padding:0 20px;font-weight:700;border-radius:6px;display:flex;align-items:center;gap:6px;">
                                <i class="fas fa-paper-plane"></i> <span class="sdv-send-btn-text">Send</span>
                            </button>
                            <!-- Autocomplete popup for / shortcut -->
                            <div id="cannedAutocompletePopup" style="display:none;position:absolute;bottom:52px;left:0;width:340px;max-height:220px;background: var(--sdv-bg-surface, #ffffff);border: 1px solid var(--sdv-border, #cbd5e1);border-radius:8px;box-shadow:0 10px 25px rgba(0,0,0,0.18);overflow-y:auto;z-index:100;"></div>
                        </div>
                    </div>
                </div>

                <!-- ── COLUMN 3: CLIENT ACCOUNT WATCHER & TICKET CONVERT ────────── -->
                <div id="sideWatcherContainer" class="sdv-console-col-watcher" style="border-left: 1px solid var(--sdv-border, #e2e8f0);background: var(--sdv-bg-surface, #ffffff);display:flex;flex-direction:column;overflow-y:auto;">
                    <div style="padding:14px 16px;border-bottom: 1px solid var(--sdv-border, #e2e8f0);background: var(--sdv-bg-nested, #f8fafc);font-weight:700;font-size:13px;color: var(--sdv-text-primary, #1e293b);display:flex;align-items:center;justify-content:space-between;">
                        <div style="display:flex;align-items:center;gap:8px;">
                            <i class="fas fa-id-card text-primary"></i> Client Profile &amp; Account Watcher
                        </div>
                        <button type="button" id="btnCloseSideWatcher" class="btn btn-xs btn-default sdv-watcher-close-btn" title="Close info drawer" style="display:none;border-radius:50%;width:26px;height:26px;padding:0;align-items:center;justify-content:center;">
                            <i class="fas fa-times"></i>
                        </button>
                    </div>
                    <div id="sideWatcherContent" style="padding:16px;">
                        <div style="text-align:center;padding:40px 10px;color: var(--sdv-text-muted, #94a3b8);font-size:12.5px;">
                            Select a chat to inspect live client billing, services, and support history.
                        </div>
                    </div>
                </div>

            </div>
        </div>

        <!-- ── INTERACTIVE 1-CLICK TICKET CONVERSION MODAL ───────────────────── -->
        <div class="modal fade" id="ticketConvertModal" tabindex="-1" role="dialog" aria-labelledby="ticketConvertModalLabel">
            <div class="modal-dialog modal-lg" role="document">
                <div class="modal-content" style="border-radius:10px;overflow:hidden;">
                    <div class="modal-header" style="background: var(--sdv-bg-nested, #0f172a);color: #fff;padding:14px 20px;">
                        <button type="button" class="close" data-dismiss="modal" aria-label="Close" style="color: #fff;opacity:0.8;"><span aria-hidden="true">&times;</span></button>
                        <h4 class="modal-title" id="ticketConvertModalLabel" style="font-weight:700;font-size:16px;">
                            <i class="fas fa-ticket-alt text-warning"></i> Convert Live Chat to WHMCS Support Ticket
                        </h4>
                    </div>
                    <div class="modal-body" style="padding:20px;">
                        <form id="convertTicketForm">
                            <input type="hidden" id="convertSessionUuid" name="session_uuid" value="">
                            <input type="hidden" id="convertClientId" name="client_id" value="">

                            <div class="row">
                                <div class="col-md-7">
                                    <div class="form-group">
                                        <label style="font-weight:700;font-size:13px;">Ticket Subject (AI-Summarized)</label>
                                        <div style="display:flex;gap:6px;">
                                            <input type="text" id="convertSubject" name="subject" class="form-control" required style="font-weight:600;">
                                            <button type="button" id="btnAiGenerateSubject" class="btn btn-default btn-sm" title="Re-generate subject with AI">
                                                <i class="fas fa-magic"></i>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-5">
                                    <div class="form-group">
                                        <label style="font-weight:700;font-size:13px;">Support Department</label>
                                        <select id="convertDeptId" name="dept_id" class="form-control">
                                            <?php foreach ($departments as $d): ?>
                                                <option value="<?php echo (int)$d->id; ?>" <?php echo ($d->id == $defaultDeptId) ? 'selected' : ''; ?>>
                                                    <?php echo \SahdevCloud\Lib\DisplayText::label($d->name); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                            </div>

                            <div class="row">
                                <div class="col-md-4">
                                    <div class="form-group">
                                        <label style="font-weight:700;font-size:13px;">Ticket Priority</label>
                                        <select id="convertPriority" name="priority" class="form-control">
                                            <option value="Low">Low</option>
                                            <option value="Medium" selected>Medium</option>
                                            <option value="High">High</option>
                                            <option value="Critical">Critical</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="form-group">
                                        <label style="font-weight:700;font-size:13px;">Customer Name</label>
                                        <input type="text" id="convertClientName" name="client_name" class="form-control">
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="form-group">
                                        <label style="font-weight:700;font-size:13px;">Customer Email</label>
                                        <input type="email" id="convertClientEmail" name="client_email" class="form-control">
                                    </div>
                                </div>
                            </div>

                            <div class="form-group" style="margin-bottom:0;">
                                <label style="font-weight:700;font-size:13px;">Full Chat Transcript (Pre-formatted)</label>
                                <textarea id="convertTranscriptPreview" class="form-control" rows="8" readonly style="font-family:monospace;font-size:11.5px;background: var(--sdv-bg-nested, #f8fafc);"></textarea>
                            </div>
                        </form>
                    </div>
                    <div class="modal-footer" style="background: var(--sdv-bg-nested, #f8fafc);border-top: 1px solid var(--sdv-border, #e2e8f0);padding:12px 20px;">
                        <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                        <button type="button" id="btnSubmitConvertTicket" class="btn btn-primary" style="font-weight:700;">
                            <i class="fas fa-check"></i> Create Ticket in WHMCS
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal: Link Mobile App (QR Code) -->
        <div class="modal fade" id="modalLinkMobileApp" tabindex="-1" role="dialog" aria-labelledby="modalLinkMobileAppTitle">
            <div class="modal-dialog" role="document" style="max-width:480px;">
                <div class="modal-content" style="border-radius:12px;overflow:hidden;border: none;box-shadow:0 20px 40px rgba(0,0,0,0.25);">
                    <div class="modal-header" style="background: var(--sdv-bg-nested, #0f172a);color: #fff;padding:16px 20px;display:flex;align-items:center;justify-content:space-between;">
                        <h4 class="modal-title" id="modalLinkMobileAppTitle" style="font-weight:700;font-size:16px;display:flex;align-items:center;gap:8px;margin:0;">
                            <i class="fas fa-mobile-alt text-primary"></i> Pair Sahdev Mobile Support App
                        </h4>
                        <button type="button" class="close" data-dismiss="modal" aria-label="Close" style="color: #fff;opacity:0.8;"><span aria-hidden="true">&times;</span></button>
                    </div>
                    <div class="modal-body" style="padding:24px;text-align:center;">
                        <p style="color: var(--sdv-text-muted, #64748b);font-size:13px;margin-bottom:18px;">
                            Scan this QR code from the <strong>Sahdev Mobile App</strong> on your Android phone to connect instantly.
                        </p>
                        
                        <div id="qrCodeContainer" style="display:inline-flex;padding:16px;background: var(--sdv-bg-surface, #ffffff);border: 2px dashed var(--sdv-border, #cbd5e1);border-radius:12px;margin-bottom:18px;min-width:230px;min-height:230px;align-items:center;justify-content:center;">
                            <div id="qrLoadingSpinner" style="color: var(--sdv-text-muted, #64748b);font-size:13px;">
                                <i class="fas fa-spinner fa-spin fa-2x text-primary" style="margin-bottom:8px;display:block;"></i>
                                Generating secure pairing token...
                            </div>
                            <img id="qrCodeImage" src="" alt="Pairing QR Code" style="display:none;width:200px;height:200px;border-radius:8px;" />
                        </div>

                        <div id="manualPairBox" style="display:none;background: var(--sdv-bg-nested, #f1f5f9);padding:12px;border-radius:8px;text-align:left;font-size:12px;color: var(--sdv-text-secondary, #334155);">
                            <div style="font-weight:700;margin-bottom:4px;color: var(--sdv-text-primary, #0f172a);">Manual Connection Code:</div>
                            <div style="display:flex;align-items:center;gap:8px;">
                                <input type="text" id="manualPairInput" readonly class="form-control input-sm" style="font-family:monospace;font-weight:700;background: var(--sdv-bg-surface, #fff);" />
                                <button type="button" id="copyPairCodeBtn" class="btn btn-default btn-sm" title="Copy code"><i class="far fa-copy"></i></button>
                            </div>
                        </div>

                        <div style="margin-top:16px;display:flex;justify-content:center;gap:12px;">
                            <button type="button" id="refreshPairCodeBtn" class="btn btn-default btn-sm">
                                <i class="fas fa-sync-alt"></i> Refresh QR Code
                            </button>
                        </div>
                    </div>
                    <div class="modal-footer" style="background: var(--sdv-bg-nested, #f8fafc);border-top: 1px solid var(--sdv-border, #e2e8f0);padding:12px 20px;">
                        <button type="button" class="btn btn-default" data-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal: Canned Responses & Shortcuts -->
        <div class="modal fade" id="cannedResponsesModal" tabindex="-1" role="dialog" aria-labelledby="cannedResponsesModalTitle">
            <div class="modal-dialog modal-lg" role="document">
                <div class="modal-content" style="border-radius:12px;overflow:hidden;border: none;box-shadow:0 20px 40px rgba(0,0,0,0.25);">
                    <div class="modal-header" style="background: var(--sdv-bg-nested, #0f172a);color: #fff;padding:16px 20px;display:flex;align-items:center;justify-content:space-between;">
                        <h4 class="modal-title" id="cannedResponsesModalTitle" style="font-weight:700;font-size:16px;display:flex;align-items:center;gap:8px;margin:0;">
                            <i class="fas fa-bolt text-warning"></i> Canned Responses &amp; / Shortcuts
                        </h4>
                        <button type="button" class="close" data-dismiss="modal" aria-label="Close" style="color: #fff;opacity:0.8;"><span aria-hidden="true">&times;</span></button>
                    </div>
                    <div class="modal-body" style="padding:20px;">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;gap:10px;flex-wrap:wrap;">
                            <div style="position:relative;flex:1;min-width:240px;">
                                <i class="fas fa-search" style="position:absolute;left:10px;top:10px;color: var(--sdv-text-muted, #94a3b8);font-size:12px;"></i>
                                <input type="text" id="cannedSearchInput" placeholder="Filter by title, shortcut, or content..." style="width:100%;padding:7px 10px 7px 30px;font-size:13px;border: 1px solid var(--sdv-border, #cbd5e1);border-radius:6px;box-sizing:border-box;">
                            </div>
                            <button type="button" id="btnShowAddCannedForm" class="btn btn-sm btn-success" style="font-weight:600;">
                                <i class="fas fa-plus"></i> Add New Response
                            </button>
                        </div>

                        <!-- Inline Add/Edit Form -->
                        <div id="cannedEditFormBox" style="display:none;background: var(--sdv-bg-nested, #f8fafc);border: 1px solid var(--sdv-border, #e2e8f0);border-radius:8px;padding:16px;margin-bottom:16px;">
                            <h5 id="cannedFormTitle" style="font-weight:700;margin-top:0;margin-bottom:12px;color: var(--sdv-text-primary, #0f172a);">Add Canned Response</h5>
                            <input type="hidden" id="cannedFormId" value="0">
                            <div class="row">
                                <div class="col-md-5">
                                    <div class="form-group">
                                        <label style="font-size:12px;font-weight:700;">Title</label>
                                        <input type="text" id="cannedFormTitleInput" class="form-control input-sm" placeholder="e.g. Greeting">
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="form-group">
                                        <label style="font-size:12px;font-weight:700;">Shortcut (with /)</label>
                                        <input type="text" id="cannedFormShortcutInput" class="form-control input-sm" placeholder="e.g. /hi">
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="form-group">
                                        <label style="font-size:12px;font-weight:700;">Category</label>
                                        <input type="text" id="cannedFormCategoryInput" class="form-control input-sm" value="General">
                                    </div>
                                </div>
                            </div>
                            <div class="form-group">
                                <label style="font-size:12px;font-weight:700;">Response Message Text</label>
                                <textarea id="cannedFormContentInput" class="form-control" rows="3" placeholder="Enter canned response text..."></textarea>
                            </div>
                            <div style="display:flex;justify-content:flex-end;gap:8px;">
                                <button type="button" id="btnCancelCannedForm" class="btn btn-default btn-sm">Cancel</button>
                                <button type="button" id="btnSaveCannedForm" class="btn btn-primary btn-sm" style="font-weight:700;">Save Response</button>
                            </div>
                        </div>

                        <!-- Canned Responses Table/List -->
                        <div id="cannedResponsesList" style="max-height:380px;overflow-y:auto;border: 1px solid var(--sdv-border, #e2e8f0);border-radius:8px;">
                            <div style="text-align:center;padding:30px;color: var(--sdv-text-muted, #94a3b8);">
                                <i class="fas fa-spinner fa-spin"></i> Loading canned responses...
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer" style="background: var(--sdv-bg-nested, #f8fafc);border-top: 1px solid var(--sdv-border, #e2e8f0);padding:12px 20px;">
                        <button type="button" class="btn btn-default" data-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal: Edit Staff Message -->
        <div class="modal fade" id="editMessageModal" tabindex="-1" role="dialog">
            <div class="modal-dialog" role="document">
                <div class="modal-content" style="border-radius:10px;overflow:hidden;">
                    <div class="modal-header" style="background: var(--sdv-bg-nested, #0f172a);color: #fff;padding:14px 18px;">
                        <button type="button" class="close" data-dismiss="modal" style="color: #fff;opacity:0.8;">&times;</button>
                        <h4 class="modal-title" style="font-weight:700;font-size:15px;"><i class="fas fa-pencil-alt text-warning"></i> Edit Staff Message</h4>
                    </div>
                    <div class="modal-body" style="padding:18px;">
                        <input type="hidden" id="editModalMsgId" value="0">
                        <div class="form-group">
                            <label style="font-weight:700;font-size:12.5px;">Message Content</label>
                            <textarea id="editModalMsgText" class="form-control" rows="4"></textarea>
                        </div>
                        <div class="checkbox" style="margin-bottom:0;">
                            <label style="font-size:12.5px;color: var(--sdv-text-muted, #475569);">
                                <input type="checkbox" id="editModalNotifyClient"> Notify client that this message was edited (adds <em>(edited)</em> badge)
                            </label>
                        </div>
                    </div>
                    <div class="modal-footer" style="background: var(--sdv-bg-nested, #f8fafc);padding:10px 18px;">
                        <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                        <button type="button" id="btnSubmitEditMsg" class="btn btn-primary" style="font-weight:700;">Save Changes</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal: Delete Staff Message -->
        <div class="modal fade" id="deleteMessageModal" tabindex="-1" role="dialog">
            <div class="modal-dialog" role="document" style="max-width:440px;">
                <div class="modal-content" style="border-radius:10px;overflow:hidden;">
                    <div class="modal-header" style="background: #dc2626;color: #fff;padding:14px 18px;">
                        <button type="button" class="close" data-dismiss="modal" style="color: #fff;opacity:0.8;">&times;</button>
                        <h4 class="modal-title" style="font-weight:700;font-size:15px;"><i class="fas fa-trash-alt"></i> Delete Message</h4>
                    </div>
                    <div class="modal-body" style="padding:18px;">
                        <input type="hidden" id="deleteModalMsgId" value="0">
                        <p style="font-size:13px;color: var(--sdv-text-secondary, #334155);margin-bottom:14px;">Are you sure you want to delete this staff message?</p>
                        <div class="radio" style="margin-bottom:8px;">
                            <label style="font-weight:600;font-size:13px;color: var(--sdv-text-primary, #0f172a);">
                                <input type="radio" name="deleteModalMode" value="silent" checked> Silent deletion (Default)
                                <div style="font-weight:400;font-size:11.5px;color: var(--sdv-text-muted, #64748b);margin-left:20px;">Removes the message bubble from the client's screen seamlessly without any notice.</div>
                            </label>
                        </div>
                        <div class="radio" style="margin-bottom:0;">
                            <label style="font-weight:600;font-size:13px;color: var(--sdv-text-primary, #0f172a);">
                                <input type="radio" name="deleteModalMode" value="notify"> Notify client
                                <div style="font-weight:400;font-size:11.5px;color: var(--sdv-text-muted, #64748b);margin-left:20px;">Replaces the message on the client widget with <em>"This message was deleted by staff."</em></div>
                            </label>
                        </div>
                    </div>
                    <div class="modal-footer" style="background: var(--sdv-bg-nested, #f8fafc);padding:10px 18px;">
                        <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                        <button type="button" id="btnSubmitDeleteMsg" class="btn btn-danger" style="font-weight:700;">Delete Message</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- ── LIVE CONSOLE CSS & JAVASCRIPT ENGINE ──────────────────────────── -->
        <style>
            @keyframes pulseDot { 0%,100%{opacity:1;} 50%{opacity:0.3;} }
            @keyframes fadeIn { from{opacity:0;transform:translateY(4px);} to{opacity:1;transform:translateY(0);} }

            .sdv-live-console-app {
                display: grid;
                grid-template-columns: 330px 1fr 340px;
                height: calc(100vh - <?php echo $isStandalone ? '95px' : '230px'; ?>);
                min-height: 600px;
                background: var(--sdv-bg-nested, #f8fafc);
                border: 1px solid var(--sdv-border, #cbd5e1);
                border-top: none;
                border-radius: 0 0 10px 10px;
                overflow: hidden;
                box-shadow: 0 8px 24px rgba(0,0,0,0.06);
                position: relative;
            }

            .sdv-console-col-queue {
                border-right: 1px solid var(--sdv-border, #e2e8f0);
                background: var(--sdv-bg-surface, #ffffff);
                display: flex;
                flex-direction: column;
                overflow: hidden;
                min-width: 0;
            }

            .sdv-console-col-chat {
                display: flex;
                flex-direction: column;
                background: var(--sdv-bg-surface, #ffffff);
                overflow: hidden;
                position: relative;
                min-width: 0;
            }

            .sdv-console-col-watcher {
                border-left: 1px solid var(--sdv-border, #e2e8f0);
                background: var(--sdv-bg-surface, #ffffff);
                display: flex;
                flex-direction: column;
                overflow-y: auto;
                min-width: 0;
            }

            .sdv-watcher-backdrop {
                display: none;
                position: absolute;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                background: rgba(15, 23, 42, 0.45);
                backdrop-filter: blur(2px);
                z-index: 45;
                opacity: 0;
                transition: opacity 0.2s ease;
            }

            .q-tab { background: var(--sdv-bg-surface, #ffffff);border: 1px solid var(--sdv-border, #cbd5e1);padding:4px 10px;font-size:11.5px;font-weight:600;border-radius:4px;cursor:pointer;color: var(--sdv-text-muted, #475569);white-space:nowrap; }
            .q-tab.active { background: var(--sdv-bg-nested, #0f172a);color: #ffffff;border-color: #0f172a; }
            .session-card { padding:10px 12px;border: 1px solid var(--sdv-border, #e2e8f0);border-radius:8px;margin-bottom:8px;cursor:pointer;transition:all 0.15s ease;background: var(--sdv-bg-surface, #ffffff); }
            .session-card:hover { border-color: #94a3b8;background: var(--sdv-bg-nested, #f8fafc); }
            .session-card.selected { border-color: #3b82f6;background: #eff6ff;box-shadow:0 0 0 1px #3b82f6; }
            .session-card.is-summoned { border-left: 4px solid #ef4444;background: #fff1f2; }
            .msg-bubble { max-width:75%;padding:10px 14px;border-radius:12px;font-size:13px;line-height:1.45;word-break:break-word;position:relative; }
            .msg-user { align-self:flex-start;background: var(--sdv-bg-surface, #ffffff);border: 1px solid var(--sdv-border, #cbd5e1);color: var(--sdv-text-primary, #0f172a);border-bottom-left-radius:3px;box-shadow:0 1px 2px rgba(0,0,0,0.04); }
            .msg-assistant { align-self:flex-start;background: #f3e8ff;border: 1px solid #e9d5ff;color: #581c87;border-bottom-left-radius:3px; }
            .msg-staff { align-self:flex-end;background: #0284c7;color: #ffffff;border-bottom-right-radius:3px;box-shadow:0 2px 4px rgba(2,132,199,0.25); }
            .msg-system { align-self:center;background: var(--sdv-bg-nested, #f1f5f9);color: var(--sdv-text-muted, #64748b);font-size:11.5px;font-style:italic;padding:4px 12px;border-radius:20px;border: 1px solid var(--sdv-border, #e2e8f0);max-width:90%;text-align:center; }

            .sdv-mobile-back-btn,
            .sdv-watcher-close-btn,
            .sdv-watcher-toggle-btn {
                display: none;
            }

            /* Tablet viewports: 768px - 1023px */
            @media (min-width: 768px) and (max-width: 1023px) {
                .sdv-live-console-app {
                    grid-template-columns: 290px 1fr !important;
                }
                .sdv-console-col-watcher {
                    position: absolute !important;
                    top: 0 !important;
                    right: -360px !important;
                    bottom: 0 !important;
                    width: 350px !important;
                    max-width: 85% !important;
                    z-index: 50 !important;
                    box-shadow: -6px 0 25px rgba(0,0,0,0.15) !important;
                    transition: right 0.25s cubic-bezier(0.4, 0, 0.2, 1) !important;
                    display: flex !important;
                }
                .sdv-live-console-app.watcher-open .sdv-console-col-watcher {
                    right: 0 !important;
                }
                .sdv-live-console-app.watcher-open .sdv-watcher-backdrop {
                    display: block !important;
                    opacity: 1 !important;
                }
                .sdv-watcher-close-btn {
                    display: inline-flex !important;
                }
                .sdv-watcher-toggle-btn {
                    display: inline-flex !important;
                }
            }

            /* Mobile viewports: <= 767px */
            @media (max-width: 767px) {
                .sdv-live-console-wrapper {
                    margin-top: 4px !important;
                    padding: 0 4px !important;
                }

                .sdv-console-topbar {
                    flex-direction: column !important;
                    align-items: stretch !important;
                    gap: 10px !important;
                    padding: 10px 14px !important;
                    border-radius: 8px 8px 0 0 !important;
                }
                .sdv-topbar-left {
                    justify-content: flex-start !important;
                    gap: 10px !important;
                }
                .sdv-topbar-tools {
                    display: flex !important;
                    justify-content: flex-start !important;
                    gap: 6px !important;
                    width: 100% !important;
                }
                .sdv-topbar-tools .btn {
                    flex: 1 1 auto !important;
                    text-align: center !important;
                    padding: 6px 8px !important;
                    font-size: 11.5px !important;
                }
                .sdv-poll-info {
                    display: none !important;
                }

                .sdv-live-console-app {
                    display: block !important;
                    position: relative !important;
                    height: calc(100vh - 140px) !important;
                    height: calc(100dvh - 140px) !important;
                    min-height: 480px !important;
                    border-radius: 0 0 8px 8px !important;
                }
                .sdv-live-console-app.is-standalone {
                    height: calc(100vh - 110px) !important;
                    height: calc(100dvh - 110px) !important;
                }

                /* Single view switching */
                .sdv-live-console-app.view-queue .sdv-console-col-queue {
                    display: flex !important;
                    width: 100% !important;
                    height: 100% !important;
                    border-right: none !important;
                }
                .sdv-live-console-app.view-queue .sdv-console-col-chat {
                    display: none !important;
                }

                .sdv-live-console-app.view-chat .sdv-console-col-queue {
                    display: none !important;
                }
                .sdv-live-console-app.view-chat .sdv-console-col-chat {
                    display: flex !important;
                    width: 100% !important;
                    height: 100% !important;
                }

                /* Slide-over watcher drawer */
                .sdv-console-col-watcher {
                    position: absolute !important;
                    top: 0 !important;
                    right: -100% !important;
                    bottom: 0 !important;
                    width: 90% !important;
                    max-width: 360px !important;
                    z-index: 50 !important;
                    background: var(--sdv-bg-surface, #ffffff) !important;
                    box-shadow: -8px 0 28px rgba(0,0,0,0.2) !important;
                    transition: right 0.25s cubic-bezier(0.4, 0, 0.2, 1) !important;
                    display: flex !important;
                }
                .sdv-live-console-app.watcher-open .sdv-console-col-watcher {
                    right: 0 !important;
                }
                .sdv-live-console-app.watcher-open .sdv-watcher-backdrop {
                    display: block !important;
                    opacity: 1 !important;
                }

                .sdv-mobile-back-btn {
                    display: inline-flex !important;
                }
                .sdv-watcher-close-btn {
                    display: inline-flex !important;
                }
                .sdv-watcher-toggle-btn {
                    display: inline-flex !important;
                }

                /* Chat header styling */
                #chatViewHeader {
                    padding: 8px 12px !important;
                    flex-direction: column !important;
                    align-items: stretch !important;
                    gap: 8px !important;
                    min-height: auto !important;
                }
                .sdv-chat-header-main {
                    width: 100% !important;
                }
                #chatHeaderActions {
                    width: 100% !important;
                    flex-wrap: wrap !important;
                    gap: 6px !important;
                    justify-content: flex-start !important;
                }
                #chatHeaderActions .btn,
                #chatHeaderActions select {
                    font-size: 11px !important;
                    padding: 4px 8px !important;
                    height: 30px !important;
                }

                /* Messages container */
                #chatMessagesScroll {
                    padding: 12px 10px !important;
                    gap: 8px !important;
                }
                .msg-bubble {
                    max-width: 88% !important;
                    font-size: 13px !important;
                    padding: 8px 12px !important;
                }

                /* Staff composer */
                #chatComposerContainer {
                    padding: 8px 10px !important;
                    gap: 6px !important;
                }
                #staffReplyInput {
                    font-size: 14px !important;
                    padding: 8px 10px !important;
                }
                #btnSendStaffReply {
                    height: 42px !important;
                    padding: 0 14px !important;
                }

                /* Filter tabs on mobile */
                #queueFilterTabs {
                    padding-bottom: 4px !important;
                    -webkit-overflow-scrolling: touch !important;
                }

                /* Modal dialog */
                #ticketConvertModal .modal-dialog {
                    margin: 10px !important;
                    width: auto !important;
                    max-width: 100% !important;
                }
                #ticketConvertModal .modal-body {
                    padding: 12px 14px !important;
                }
            }

            @media (max-width: 480px) {
                .sdv-topbar-tools .sdv-btn-label {
                    display: none;
                }
            }
        </style>

        <script><?php echo file_get_contents(dirname(__DIR__) . '/ui/qrcode.js'); ?></script>
        <script>
        (function() {
            var AJAX_URL = '<?php echo $ajaxEndpoint; ?>';
            var POLL_INTERVAL = <?php echo $pollInterval * 1000; ?>;
            var SOUND_ENABLED = <?php echo $soundEnabled ? 'true' : 'false'; ?>;
            var SOUND_TYPE = '<?php echo $soundType; ?>';
            var CURRENT_ADMIN_ID = <?php echo $adminId; ?>;
            var ALERT_DURATION = <?php echo (int)$alertDuration; ?>;
            var INITIAL_SESSION_UUID = '<?php echo addslashes($initialSessionUuid); ?>';
            var AUTO_CLAIM = <?php echo $autoClaim ? 'true' : 'false'; ?>;

            var activeFilter = 'all';
            var activeSessionUuid = null;
            var activeSessionId = null;
            var activeClientId = null;
            var lastMsgId = 0;
            var pollTimer = null;
            var isPolling = false;
            var activePollSeq = 0;
            var renderedMsgIds = {};
            var knownSummons = {};
            var knownLastMsgTimestamps = {};
            var initialSessionHandled = false;
            var docOriginalTitle = document.title;

            // Tab activity tracking
            var isTabActive = !document.hidden;
            var ringInterval = null;
            var ringTimeout = null;
            var isRinging = false;

            // Audio Synthesis (Web Audio API - Zero External Files)
            var audioCtx = null;
            function getAudioContext() {
                if (!audioCtx) {
                    var AudioContextClass = window.AudioContext || window.webkitAudioContext;
                    if (AudioContextClass) audioCtx = new AudioContextClass();
                }
                if (audioCtx && audioCtx.state === 'suspended') {
                    audioCtx.resume().catch(function(){});
                }
                return audioCtx;
            }

            function playAlertSound(type) {
                if (!SOUND_ENABLED) return;
                try {
                    var ctx = getAudioContext();
                    if (!ctx) return;
                    var now = ctx.currentTime;
                    var t = type || SOUND_TYPE;
                    if (t === 'bell') {
                        [523.25, 659.25, 783.99].forEach(function(freq, idx) {
                            var osc = ctx.createOscillator();
                            var gain = ctx.createGain();
                            osc.type = 'sine';
                            osc.frequency.setValueAtTime(freq, now + idx * 0.08);
                            gain.gain.setValueAtTime(0.25, now + idx * 0.08);
                            gain.gain.exponentialRampToValueAtTime(0.001, now + idx * 0.08 + 0.6);
                            osc.connect(gain);
                            gain.connect(ctx.destination);
                            osc.start(now + idx * 0.08);
                            osc.stop(now + idx * 0.08 + 0.65);
                        });
                    } else if (t === 'ping') {
                        var osc = ctx.createOscillator();
                        var gain = ctx.createGain();
                        osc.type = 'sine';
                        osc.frequency.setValueAtTime(987.77, now);
                        gain.gain.setValueAtTime(0.25, now);
                        gain.gain.exponentialRampToValueAtTime(0.001, now + 0.35);
                        osc.connect(gain);
                        gain.connect(ctx.destination);
                        osc.start(now);
                        osc.stop(now + 0.38);
                    } else {
                        // Modern dual-tone chime
                        [587.33, 880.00].forEach(function(freq, idx) {
                            var osc = ctx.createOscillator();
                            var gain = ctx.createGain();
                            osc.type = 'sine';
                            osc.frequency.setValueAtTime(freq, now + idx * 0.12);
                            gain.gain.setValueAtTime(0.28, now + idx * 0.12);
                            gain.gain.exponentialRampToValueAtTime(0.001, now + idx * 0.12 + 0.5);
                            osc.connect(gain);
                            gain.connect(ctx.destination);
                            osc.start(now + idx * 0.12);
                            osc.stop(now + idx * 0.12 + 0.55);
                        });
                    }
                } catch (e) {
                    console.warn('AudioContext failed:', e);
                }
            }

            var consoleTabId = 'console_' + Math.random().toString(36).substring(2, 9) + '_' + Date.now();

            function canConsoleClaimAudioLeader() {
                try {
                    var currentLeader = localStorage.getItem('sdv_audio_leader_tab');
                    var leaderTs = parseInt(localStorage.getItem('sdv_audio_leader_ts') || '0', 10);
                    var now = Date.now();
                    if (!currentLeader || currentLeader === consoleTabId || (now - leaderTs) > 7000) {
                        localStorage.setItem('sdv_audio_leader_tab', consoleTabId);
                        localStorage.setItem('sdv_audio_leader_ts', String(now));
                        return true;
                    }
                    return false;
                } catch(e) {
                    return true;
                }
            }

            function releaseConsoleAudioLeader() {
                try {
                    if (localStorage.getItem('sdv_audio_leader_tab') === consoleTabId) {
                        localStorage.removeItem('sdv_audio_leader_tab');
                        localStorage.removeItem('sdv_audio_leader_ts');
                    }
                } catch(e) {}
            }

            // Mindful Alert Ring Controller: synchronized across all tabs via audio leader lock
            function startAlertRing(type, durationSec) {
                if (!SOUND_ENABLED) return;
                stopAlertRing();
                if (!canConsoleClaimAudioLeader()) return;

                var dur = (durationSec || ALERT_DURATION || 15) * 1000;
                isRinging = true;
                playAlertSound(type || SOUND_TYPE);
                ringInterval = setInterval(function() {
                    if (canConsoleClaimAudioLeader()) {
                        playAlertSound(type || SOUND_TYPE);
                        try { localStorage.setItem('sdv_audio_leader_ts', String(Date.now())); } catch(e) {}
                    } else {
                        stopAlertRing();
                    }
                }, 5500);
                ringTimeout = setTimeout(function() {
                    stopAlertRing();
                }, dur);
            }

            function stopAlertRing() {
                if (ringInterval) { clearInterval(ringInterval); ringInterval = null; }
                if (ringTimeout) { clearTimeout(ringTimeout); ringTimeout = null; }
                isRinging = false;
                releaseConsoleAudioLeader();
            }

            // Tab activity & user interaction listeners to silence rings
            document.addEventListener('visibilitychange', function() {
                isTabActive = !document.hidden;
                if (isTabActive && isRinging) {
                    stopAlertRing();
                    document.title = docOriginalTitle;
                }
            });
            window.addEventListener('focus', function() {
                isTabActive = true;
                if (isRinging) {
                    stopAlertRing();
                    document.title = docOriginalTitle;
                }
            });
            window.addEventListener('blur', function() {
                isTabActive = false;
            });
            document.addEventListener('click', function() {
                if (isRinging) {
                    stopAlertRing();
                    document.title = docOriginalTitle;
                }
            });

            // Cross-tab broadcast listener: when summon is claimed or dismissed in another tab
            window.addEventListener('storage', function(e) {
                if (e.key === 'sdv_summon_claimed_or_dismissed') {
                    try {
                        var d = JSON.parse(e.newValue || '{}');
                        if (d && (d.uuid || d.id)) {
                            stopAlertRing();
                            document.title = docOriginalTitle;
                            doPoll(true);
                        }
                    } catch(err) {}
                }
            });

            // Audio Toggle Controls
            var toggleSoundBtn = document.getElementById('toggleSoundBtn');
            var soundIcon = document.getElementById('soundIcon');
            var soundText = document.getElementById('soundText');
            if (toggleSoundBtn) {
                toggleSoundBtn.addEventListener('click', function() {
                    SOUND_ENABLED = !SOUND_ENABLED;
                    if (SOUND_ENABLED) {
                        soundIcon.className = 'fas fa-volume-up text-success';
                        soundText.textContent = 'Sound On';
                        playAlertSound();
                    } else {
                        stopAlertRing();
                        soundIcon.className = 'fas fa-volume-mute text-danger';
                        soundText.textContent = 'Muted';
                    }
                });
            }

            var testBtn = document.getElementById('triggerSoundTestBtn');
            if (testBtn) {
                testBtn.addEventListener('click', function() {
                    startAlertRing(SOUND_TYPE, 6); // brief 6-second demo ring
                });
            }

            // Pop Out Console
            var popBtn = document.getElementById('popOutConsoleBtn');
            if (popBtn) {
                popBtn.addEventListener('click', function() {
                    var w = window.open('<?php echo $moduleLink; ?>&action=live_console&standalone=1', 'SahdevLiveConsole', 'width=1380,height=860,resizable=yes,scrollbars=yes,status=no');
                    if (w) w.focus();
                });
            }

            // Mobile App Pairing QR Code Modal
            var linkMobileBtn = document.getElementById('linkMobileAppBtn');
            var refreshPairCodeBtn = document.getElementById('refreshPairCodeBtn');
            var copyPairCodeBtn = document.getElementById('copyPairCodeBtn');

            function loadMobileQr() {
                var spinner = document.getElementById('qrLoadingSpinner');
                var qrImg = document.getElementById('qrCodeImage');
                var manualBox = document.getElementById('manualPairBox');
                var manualInput = document.getElementById('manualPairInput');

                if (spinner) spinner.style.display = 'block';
                if (qrImg) qrImg.style.display = 'none';
                if (manualBox) manualBox.style.display = 'none';

                fetch(AJAX_URL + '&action=mobile_qr_generate', { method: 'POST' })
                    .then(function(r) { return r.json(); })
                    .then(function(res) {
                        if (res && res.status === 'success') {
                            var payload = res.pairing_payload;
                            // Drawn locally: the payload holds a live pairing code.
                            var qrUrl = SahdevQR.toDataURL(payload, 220);
                            if (qrImg) {
                                qrImg.onload = function() {
                                    if (spinner) spinner.style.display = 'none';
                                    qrImg.style.display = 'block';
                                };
                                qrImg.src = qrUrl;
                            }
                            if (manualInput) manualInput.value = res.pairing_code;
                            if (manualBox) manualBox.style.display = 'block';
                        } else {
                            if (spinner) spinner.innerHTML = '<span class="text-danger">Failed to generate pairing token.</span>';
                        }
                    })
                    .catch(function() {
                        if (spinner) spinner.innerHTML = '<span class="text-danger">Connection error.</span>';
                    });
            }

            if (linkMobileBtn) {
                linkMobileBtn.addEventListener('click', function() {
                    $('#modalLinkMobileApp').modal('show');
                    loadMobileQr();
                });
            }

            if (refreshPairCodeBtn) {
                refreshPairCodeBtn.addEventListener('click', function() {
                    loadMobileQr();
                });
            }

            if (copyPairCodeBtn) {
                copyPairCodeBtn.addEventListener('click', function() {
                    var input = document.getElementById('manualPairInput');
                    if (input) {
                        input.select();
                        document.execCommand('copy');
                        alert('Pairing code copied to clipboard!');
                    }
                });
            }

            // Queue Filters
            var qTabs = document.querySelectorAll('.q-tab');
            qTabs.forEach(function(btn) {
                btn.addEventListener('click', function() {
                    qTabs.forEach(function(b) { b.classList.remove('active'); });
                    this.classList.add('active');
                    activeFilter = this.getAttribute('data-filter') || 'all';
                    doPoll(true);
                });
            });

            // Queue Search Input
            var searchInput = document.getElementById('queueSearch');
            var searchTimer = null;
            if (searchInput) {
                searchInput.addEventListener('input', function() {
                    clearTimeout(searchTimer);
                    searchTimer = setTimeout(function() { doPoll(true); }, 300);
                });
            }

            // Poll Backend
            function doPoll(force) {
                if (isPolling && !force) return;
                isPolling = true;

                var thisSeq = ++activePollSeq;
                var q = searchInput ? searchInput.value.trim() : '';
                var url = AJAX_URL + '&action=admin_live_console_poll&filter=' + encodeURIComponent(activeFilter) + '&search=' + encodeURIComponent(q);
                if (activeSessionUuid) {
                    url += '&selected_uuid=' + encodeURIComponent(activeSessionUuid) + '&after_msg_id=' + lastMsgId;
                }

                fetch(url, { credentials: 'same-origin' })
                    .then(function(res) { return res.json(); })
                    .then(function(data) {
                        isPolling = false;
                        if (thisSeq !== activePollSeq && !force) return;
                        if (data.status === 'success') {
                            if (data.alert_duration) ALERT_DURATION = data.alert_duration;
                            if (data.sound_type) SOUND_TYPE = data.sound_type;
                            renderQueue(data.sessions || []);
                            if (data.selected_session && data.selected_session.uuid === activeSessionUuid) {
                                renderSelectedSessionState(data.selected_session);
                                if (data.messages && data.messages.length > 0) {
                                    appendMessages(data.messages);
                                }
                            }
                        }
                    })
                    .catch(function(err) {
                        isPolling = false;
                    });
            }

            // Render Queue List
            function renderQueue(sessions) {
                var container = document.getElementById('queueListContainer');
                if (!container) return;

                if (!sessions || sessions.length === 0) {
                    container.innerHTML = '<div style="text-align:center;padding:30px 15px;color: var(--sdv-text-muted, #94a3b8);font-size:12.5px;">No conversations found in this filter.</div>';
                    return;
                }

                var html = '';
                var hasNewSummon = false;
                var activeSummonsNow = {};
                var hasNewBackgroundMsg = false;

                sessions.forEach(function(s) {
                    var isSelected = (s.uuid === activeSessionUuid);
                    var isSummoned = (s.summon_status === 'requested');
                    if (isSummoned) {
                        activeSummonsNow[s.uuid] = true;
                        if (!knownSummons[s.uuid]) {
                            knownSummons[s.uuid] = true;
                            hasNewSummon = true;
                        }
                    }

                    // Check for new visitor message in unselected sessions
                    if (s.last_sender_type === 'user' && s.raw_last_message_at) {
                        var prevTime = knownLastMsgTimestamps[s.uuid];
                        if (prevTime && s.raw_last_message_at > prevTime) {
                            if (!isTabActive || activeSessionUuid !== s.uuid) {
                                hasNewBackgroundMsg = true;
                            }
                        }
                        knownLastMsgTimestamps[s.uuid] = s.raw_last_message_at;
                    }

                    var badgeColor = '#64748b';
                    var badgeLabel = s.status;
                    if (isSummoned) {
                        badgeColor = '#ef4444';
                        badgeLabel = '🚨 SUMMONED';
                    } else if (s.summon_status === 'claimed' || s.status === 'taken_over') {
                        badgeColor = '#0284c7';
                        badgeLabel = 'Human Staff';
                    } else if (s.status === 'active') {
                        badgeColor = '#10b981';
                        badgeLabel = 'AI Active';
                    }

                    var initials = (s.client_name || 'G').substring(0, 2).toUpperCase();

                    html += '<div class="session-card ' + (isSelected ? 'selected ' : '') + (isSummoned ? 'is-summoned' : '') + '" data-uuid="' + s.uuid + '" data-id="' + s.id + '" data-client-id="' + s.client_id + '">';
                    html += '  <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px;">';
                    html += '    <div style="font-weight:700;font-size:13px;color: var(--sdv-text-primary, #0f172a);display:flex;align-items:center;gap:6px;">';
                    html += '      <span style="width:22px;height:22px;border-radius:50%;background: var(--sdv-bg-nested, #e2e8f0);display:inline-flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;">' + initials + '</span>';
                    html += '      ' + escapeHtml(s.client_name);
                    html += '    </div>';
                    html += '    <span style="font-size:10px;padding:1px 6px;border-radius:10px;background: ' + badgeColor + ';color: #fff;font-weight:700;">' + badgeLabel + '</span>';
                    html += '  </div>';

                    html += '  <div style="font-size:11.5px;color: var(--sdv-text-muted, #64748b);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + (s.last_message ? escapeHtml(s.last_message) : '<em>No messages yet</em>') + '</div>';
                    html += '  <div style="display:flex;justify-content:space-between;align-items:center;margin-top:6px;font-size:10.5px;color: var(--sdv-text-muted, #94a3b8);">';
                    html += '    <span><i class="fas fa-globe" style="font-size:10px;"></i> ' + escapeHtml(s.source_domain || 'WHMCS') + '</span>';
                    html += '    <span>' + escapeHtml(s.last_message_at) + '</span>';
                    html += '  </div>';
                    html += '</div>';
                });

                // Clear summons that are no longer requested
                Object.keys(knownSummons).forEach(function(uuid) {
                    if (!activeSummonsNow[uuid]) {
                        delete knownSummons[uuid];
                    }
                });

                container.innerHTML = html;

                // Sound & Title alert on incoming summon or background new message (focus-aware)
                var isConsoleFocused = (!document.hidden && document.hasFocus());
                if (hasNewSummon) {
                    if (isConsoleFocused) {
                        playSynthesizedSound('ping');
                    } else {
                        startAlertRing('chime', ALERT_DURATION);
                        document.title = '🚨 (1) LIVE SUMMON - Sahdev Console';
                    }
                } else if (hasNewBackgroundMsg) {
                    playSynthesizedSound('ping');
                    if (!isConsoleFocused) {
                        document.title = '💬 New Message in Queue - Sahdev Console';
                    }
                }

                // Handle initial session selection & auto-claim from query string
                if (!initialSessionHandled && INITIAL_SESSION_UUID) {
                    var found = sessions.find(function(s) { return s.uuid === INITIAL_SESSION_UUID; });
                    if (found) {
                        initialSessionHandled = true;
                        selectSession(found.uuid, found.id, found.client_id);
                        if (AUTO_CLAIM && found.status !== 'taken_over') {
                            setTimeout(function() {
                                var btn = document.getElementById('btnClaimTakeover');
                                if (btn) btn.click();
                            }, 350);
                        }
                    }
                }

                // Attach Card Click Handlers
                var cards = container.querySelectorAll('.session-card');
                cards.forEach(function(c) {
                    c.addEventListener('click', function() {
                        var uuid = this.getAttribute('data-uuid');
                        var id = this.getAttribute('data-id');
                        var cid = this.getAttribute('data-client-id');
                        selectSession(uuid, id, cid);
                    });
                });
            }

            // Select Session
            function selectSession(uuid, id, clientId) {
                stopAlertRing();
                document.title = docOriginalTitle;
                activeSessionUuid = uuid;
                activeSessionId = id;
                activeClientId = clientId;
                lastMsgId = 0;
                renderedMsgIds = {};

                // Mobile view switch to conversation view
                var app = document.getElementById('liveConsoleApp');
                if (app) {
                    app.classList.remove('view-queue');
                    app.classList.add('view-chat');
                }

                // Highlight card in queue
                var cards = document.querySelectorAll('.session-card');
                cards.forEach(function(c) {
                    if (c.getAttribute('data-uuid') === uuid) c.classList.add('selected');
                    else c.classList.remove('selected');
                });

                // Clear message thread & show loading
                var msgBox = document.getElementById('chatMessagesScroll');
                if (msgBox) {
                    msgBox.innerHTML = '<div style="margin:auto;text-align:center;color: var(--sdv-text-muted, #94a3b8);font-size:13px;"><i class="fas fa-spinner fa-spin"></i> Loading conversation...</div>';
                }

                document.getElementById('chatComposerContainer').style.display = 'flex';

                // Fetch Account Info for Column 3
                fetchAccountInfo(id, clientId);

                // Immediate Poll
                doPoll(true);
            }

            // Render Selected Session State & Header Actions
            function renderSelectedSessionState(session) {
                var headerDetails = document.getElementById('chatHeaderDetails');
                var headerActions = document.getElementById('chatHeaderActions');

                if (headerDetails) {
                    var statusPill = (session.status === 'taken_over') ? '<span class="label label-info"><i class="fas fa-user-shield"></i> Human Takeover</span>' : '<span class="label label-success">Autonomous AI</span>';
                    if (session.summon_status === 'requested') {
                        statusPill = '<span class="label label-danger" style="animation:pulseDot 1.5s infinite;">🚨 Live Summon Requested</span>';
                    } else if (session.summon_status === 'claimed') {
                        statusPill = '<span class="label label-info"><i class="fas fa-user-shield"></i> Summon Claimed</span>';
                    } else if (session.summon_status === 'dismissed') {
                        statusPill = '<span class="label label-default">AI Active (Dismissed)</span>';
                    }

                    headerDetails.innerHTML = '<div style="font-weight:700;font-size:14px;color: var(--sdv-text-primary, #0f172a);">Session #' + session.id + ' (' + session.uuid.substring(0, 8) + '...) ' + statusPill + '</div>'
                        + '<div style="font-size:11.5px;color: var(--sdv-text-muted, #64748b);"><i class="fas fa-link"></i> <a href="' + (session.source_page || '#') + '" target="_blank" style="color: #0284c7;">' + escapeHtml(session.source_domain || 'WHMCS') + '</a></div>';
                }

                if (headerActions) {
                    headerActions.style.display = 'flex';
                    var isAssignedToMe = (session.assigned_admin_id == CURRENT_ADMIN_ID && session.status === 'taken_over');

                    var actHtml = '';
                    if (session.status !== 'taken_over') {
                        actHtml += '<select id="takeoverTimerSelect" class="form-control input-sm" style="width:130px;display:inline-block;font-size:11px;">';
                        actHtml += '  <option value="0">Manual Release</option>';
                        actHtml += '  <option value="2">2 min inactivity</option>';
                        actHtml += '  <option value="5">5 min inactivity</option>';
                        actHtml += '  <option value="10">10 min inactivity</option>';
                        actHtml += '</select>';
                        actHtml += '<button type="button" id="btnClaimTakeover" class="btn btn-sm btn-success" style="font-weight:700;"><i class="fas fa-hand-paper"></i> Takeover Chat</button>';
                        if (session.summon_status === 'requested') {
                            actHtml += '<button type="button" id="btnDismissSummon" class="btn btn-sm btn-default" style="color: #ef4444;border-color: #fca5a5;font-weight:600;"><i class="fas fa-times-circle"></i> Dismiss Summon</button>';
                        }
                    } else if (isAssignedToMe) {
                        actHtml += '<button type="button" id="btnReleaseTakeover" class="btn btn-sm btn-warning" style="font-weight:700;"><i class="fas fa-robot"></i> Release to AI</button>';
                    } else {
                        actHtml += '<span class="badge" style="background: #0284c7;margin-right:6px;padding:6px 10px;">Taken by Admin #' + session.assigned_admin_id + '</span>';
                        actHtml += '<button type="button" id="btnJoinCoAgent" class="btn btn-sm btn-info" style="font-weight:700;"><i class="fas fa-user-plus"></i> Join as Co-Agent</button>';
                    }

                    actHtml += '<button type="button" id="btnOpenConvertModal" class="btn btn-sm btn-primary" style="font-weight:700;"><i class="fas fa-ticket-alt"></i> Convert to Ticket</button>';
                    actHtml += '<button type="button" id="btnToggleSideWatcher" class="btn btn-sm btn-default sdv-watcher-toggle-btn" title="View Client Account & Services" style="font-weight:600;"><i class="fas fa-id-card text-primary"></i> <span class="sdv-btn-text">Client Info</span></button>';
                    headerActions.innerHTML = actHtml;

                    // Bind Takeover Handlers
                    var btnTakeover = document.getElementById('btnClaimTakeover');
                    if (btnTakeover) {
                        btnTakeover.addEventListener('click', function() {
                            stopAlertRing();
                            delete knownSummons[activeSessionUuid];
                            try {
                                localStorage.setItem('sdv_summon_claimed_or_dismissed', JSON.stringify({
                                    uuid: activeSessionUuid,
                                    action: 'claimed',
                                    ts: Date.now()
                                }));
                            } catch(e) {}
                            var tSelect = document.getElementById('takeoverTimerSelect');
                            var timeout = tSelect ? tSelect.value : 0;
                            var fd = new FormData();
                            fd.append('session_uuid', activeSessionUuid);
                            fd.append('timeout_mins', timeout);
                            fetch(AJAX_URL + '&action=admin_live_console_takeover', { method:'POST', body:fd, credentials:'same-origin' })
                                .then(function(r) { return r.json(); })
                                .then(function(d) { doPoll(true); });
                        });
                    }

                    var btnJoinCo = document.getElementById('btnJoinCoAgent');
                    if (btnJoinCo) {
                        btnJoinCo.addEventListener('click', function() {
                            var fd = new FormData();
                            fd.append('session_uuid', activeSessionUuid);
                            fd.append('timeout_mins', 0);
                            fetch(AJAX_URL + '&action=admin_live_console_takeover', { method:'POST', body:fd, credentials:'same-origin' })
                                .then(function(r) { return r.json(); })
                                .then(function(d) { doPoll(true); });
                        });
                    }

                    var btnDismiss = document.getElementById('btnDismissSummon');
                    if (btnDismiss) {
                        btnDismiss.addEventListener('click', function() {
                            stopAlertRing();
                            delete knownSummons[activeSessionUuid];
                            try {
                                localStorage.setItem('sdv_summon_claimed_or_dismissed', JSON.stringify({
                                    uuid: activeSessionUuid,
                                    action: 'dismissed',
                                    ts: Date.now()
                                }));
                            } catch(e) {}
                            var fd = new FormData();
                            fd.append('session_uuid', activeSessionUuid);
                            fetch(AJAX_URL + '&action=admin_live_console_dismiss_summon', { method:'POST', body:fd, credentials:'same-origin' })
                                .then(function(r) { return r.json(); })
                                .then(function(d) { doPoll(true); });
                        });
                    }

                    var btnRelease = document.getElementById('btnReleaseTakeover');
                    if (btnRelease) {
                        btnRelease.addEventListener('click', function() {
                            var fd = new FormData();
                            fd.append('session_uuid', activeSessionUuid);
                            fetch(AJAX_URL + '&action=admin_live_console_release', { method:'POST', body:fd, credentials:'same-origin' })
                                .then(function(r) { return r.json(); })
                                .then(function(d) { doPoll(true); });
                        });
                    }

                    var btnConvert = document.getElementById('btnOpenConvertModal');
                    if (btnConvert) {
                        btnConvert.addEventListener('click', function() {
                            openTicketModal();
                        });
                    }

                    var btnToggleWatcher = document.getElementById('btnToggleSideWatcher');
                    if (btnToggleWatcher) {
                        btnToggleWatcher.addEventListener('click', function() {
                            var app = document.getElementById('liveConsoleApp');
                            if (app) app.classList.toggle('watcher-open');
                        });
                    }
                }
            }

            // Append messages into thread with multi-layer deduplication & action buttons
            function appendMessages(msgs) {
                var container = document.getElementById('chatMessagesScroll');
                if (!container) return;

                var isFirstLoad = (lastMsgId === 0);
                if (isFirstLoad) {
                    container.innerHTML = '';
                    renderedMsgIds = {};
                }

                var shouldScroll = false;
                var hasNewVisitorMsg = false;

                msgs.forEach(function(m) {
                    if (!m) return;

                    // Handle deleted messages
                    if (m.is_deleted) {
                        var ex = document.getElementById('admin-msg-' + m.id);
                        if (m.is_silent) {
                            if (ex && ex.parentNode) ex.parentNode.removeChild(ex);
                            return;
                        } else {
                            if (ex) {
                                ex.innerHTML = '<div style="font-style:italic;color: var(--sdv-text-muted, #94a3b8);font-size:12px;"><i class="fas fa-ban" style="margin-right:4px;"></i> [Message deleted by staff]</div>';
                            } else {
                                var divDel = document.createElement('div');
                                divDel.className = 'msg-bubble msg-staff';
                                divDel.id = 'admin-msg-' + m.id;
                                divDel.innerHTML = '<div style="font-style:italic;color: var(--sdv-text-muted, #94a3b8);font-size:12px;"><i class="fas fa-ban" style="margin-right:4px;"></i> [Message deleted by staff]</div>';
                                container.appendChild(divDel);
                                shouldScroll = true;
                            }
                            return;
                        }
                    }

                    // 1. Strict ID deduplication: skip if already in DOM or recorded in ID map
                    if (m.id) {
                        var existingBubble = document.getElementById('admin-msg-' + m.id);
                        if (existingBubble) {
                            if (m.is_edited) {
                                var roleBadge = '';
                                if (m.sender_type === 'assistant') {
                                    roleBadge = '<div style="font-size:10px;font-weight:700;color: #7e22ce;margin-bottom:3px;"><i class="fas fa-sparkles"></i> Sahdev AI</div>';
                                } else if (m.sender_type === 'staff') {
                                    roleBadge = '<div style="font-size:10px;font-weight:700;color: #bae6fd;margin-bottom:3px;"><i class="fas fa-user-shield"></i> ' + escapeHtml(m.sender_name) + '</div>';
                                } else if (m.sender_type !== 'system') {
                                    roleBadge = '<div style="font-size:10px;font-weight:700;color: #0369a1;margin-bottom:3px;"><i class="fas fa-user"></i> ' + escapeHtml(m.sender_name) + '</div>';
                                }
                                var actionBtns = (m.sender_type === 'staff')
                                    ? '<span style="margin-left:8px;opacity:0.8;">'
                                    + '<button type="button" class="btn-edit-staff-msg" data-msg-id="' + m.id + '" style="background: transparent;border: none;color: #93c5fd;cursor:pointer;padding:0 3px;font-size:11px;" title="Edit message"><i class="fas fa-pencil-alt"></i></button>'
                                    + '<button type="button" class="btn-delete-staff-msg" data-msg-id="' + m.id + '" style="background: transparent;border: none;color: #fca5a5;cursor:pointer;padding:0 3px;font-size:11px;" title="Delete message"><i class="fas fa-trash-alt"></i></button>'
                                    + '</span>' : '';
                                existingBubble.setAttribute('data-msg-text', (m.text || '').trim());
                                existingBubble.innerHTML = roleBadge + '<div>' + escapeHtml(m.text).replace(/\n/g, '<br>') + '<span class="label label-default" style="font-size:9px;opacity:0.8;margin-left:4px;">(edited)</span></div>'
                                    + '<div style="display:flex;justify-content:space-between;align-items:center;font-size:10px;opacity:0.65;margin-top:4px;">'
                                    + '<div>' + actionBtns + '</div>'
                                    + '<div>' + escapeHtml(m.created_at) + '</div>'
                                    + '</div>';
                            }
                            if (m.id > lastMsgId) lastMsgId = m.id;
                            return;
                        }
                    }

                    // 2. Sliding window content check against recent bubbles (last 6 bubbles)
                    var rawText = (m.text || '').trim();
                    var normText = rawText.replace(/\s+/g, ' ').toLowerCase();
                    var bubbles = container.children;
                    var startIdx = Math.max(0, bubbles.length - 6);
                    for (var b = bubbles.length - 1; b >= startIdx; b--) {
                        var bEl = bubbles[b];
                        var bText = (bEl.getAttribute('data-msg-text') || bEl.innerText || bEl.textContent || '').replace(/\s+/g, ' ').trim().toLowerCase();
                        var bRole = bEl.getAttribute('data-sender-type') || '';
                        if (bText && normText && bText === normText && bRole === m.sender_type) {
                            // Exact duplicate already rendered, associate ID and skip
                            if (m.id) {
                                if (!bEl.id) bEl.id = 'admin-msg-' + m.id;
                                renderedMsgIds[m.id] = true;
                                if (m.id > lastMsgId) lastMsgId = m.id;
                            }
                            return;
                        }
                    }

                    if (m.id > lastMsgId) lastMsgId = m.id;
                    if (m.id) renderedMsgIds[m.id] = true;

                    if (m.sender_type === 'user') {
                        hasNewVisitorMsg = true;
                    }

                    var bubbleClass = 'msg-user';
                    var roleBadge = '';
                    if (m.sender_type === 'assistant') {
                        bubbleClass = 'msg-assistant';
                        roleBadge = '<div style="font-size:10px;font-weight:700;color: #7e22ce;margin-bottom:3px;"><i class="fas fa-sparkles"></i> Sahdev AI</div>';
                    } else if (m.sender_type === 'staff') {
                        bubbleClass = 'msg-staff';
                        roleBadge = '<div style="font-size:10px;font-weight:700;color: #bae6fd;margin-bottom:3px;"><i class="fas fa-user-shield"></i> ' + escapeHtml(m.sender_name) + '</div>';
                    } else if (m.sender_type === 'system') {
                        bubbleClass = 'msg-system';
                    } else {
                        roleBadge = '<div style="font-size:10px;font-weight:700;color: #0369a1;margin-bottom:3px;"><i class="fas fa-user"></i> ' + escapeHtml(m.sender_name) + '</div>';
                    }

                    var actionBtns = '';
                    if (m.sender_type === 'staff') {
                        actionBtns = '<span style="margin-left:8px;opacity:0.8;">'
                            + '<button type="button" class="btn-edit-staff-msg" data-msg-id="' + m.id + '" style="background: transparent;border: none;color: #93c5fd;cursor:pointer;padding:0 3px;font-size:11px;" title="Edit message"><i class="fas fa-pencil-alt"></i></button>'
                            + '<button type="button" class="btn-delete-staff-msg" data-msg-id="' + m.id + '" style="background: transparent;border: none;color: #fca5a5;cursor:pointer;padding:0 3px;font-size:11px;" title="Delete message"><i class="fas fa-trash-alt"></i></button>'
                            + '</span>';
                    }

                    var editedBadge = m.is_edited ? '<span class="label label-default" style="font-size:9px;opacity:0.8;margin-left:4px;">(edited)</span>' : '';

                    var div = document.createElement('div');
                    div.className = 'msg-bubble ' + bubbleClass;
                    if (m.id) div.id = 'admin-msg-' + m.id;
                    div.setAttribute('data-msg-text', rawText);
                    div.setAttribute('data-sender-type', m.sender_type || '');
                    div.innerHTML = roleBadge + '<div>' + escapeHtml(m.text).replace(/\n/g, '<br>') + editedBadge + '</div>'
                        + '<div style="display:flex;justify-content:space-between;align-items:center;font-size:10px;opacity:0.65;margin-top:4px;">'
                        + '<div>' + actionBtns + '</div>'
                        + '<div>' + escapeHtml(m.created_at) + '</div>'
                        + '</div>';
                    container.appendChild(div);
                    shouldScroll = true;
                });

                if (shouldScroll) {
                    container.scrollTop = container.scrollHeight;
                }

                // Notification Sound handling for incoming visitor messages in active chat
                if (hasNewVisitorMsg && !isFirstLoad) {
                    if (!isTabActive) {
                        startAlertRing('chime', ALERT_DURATION);
                        document.title = '💬 New Visitor Message - Sahdev Console';
                    } else {
                        playAlertSound('ping');
                    }
                }
            }

            // Message action clicks delegation
            var chatScrollEl = document.getElementById('chatMessagesScroll');
            if (chatScrollEl) {
                chatScrollEl.addEventListener('click', function(e) {
                    var editBtn = e.target.closest('.btn-edit-staff-msg');
                    if (editBtn) {
                        var msgId = editBtn.getAttribute('data-msg-id');
                        var bubble = document.getElementById('admin-msg-' + msgId);
                        var currentText = bubble ? (bubble.getAttribute('data-msg-text') || '') : '';
                        document.getElementById('editModalMsgId').value = msgId;
                        document.getElementById('editModalMsgText').value = currentText;
                        document.getElementById('editModalNotifyClient').checked = false;
                        $('#editMessageModal').modal('show');
                        return;
                    }
                    var delBtn = e.target.closest('.btn-delete-staff-msg');
                    if (delBtn) {
                        var msgId = delBtn.getAttribute('data-msg-id');
                        document.getElementById('deleteModalMsgId').value = msgId;
                        $('#deleteMessageModal').modal('show');
                        return;
                    }
                });
            }

            // Submit Edit Message
            var btnSubEdit = document.getElementById('btnSubmitEditMsg');
            if (btnSubEdit) {
                btnSubEdit.addEventListener('click', function() {
                    var msgId = document.getElementById('editModalMsgId').value;
                    var newText = document.getElementById('editModalMsgText').value.trim();
                    var notify = document.getElementById('editModalNotifyClient').checked;
                    if (!newText) return;
                    btnSubEdit.disabled = true;
                    var fd = new FormData();
                    fd.append('message_id', msgId);
                    fd.append('message', newText);
                    if (notify) fd.append('notify_client', '1');
                    fetch(AJAX_URL + '&action=admin_live_console_edit_msg', { method:'POST', body:fd, credentials:'same-origin' })
                        .then(function(r) { return r.json(); })
                        .then(function(res) {
                            btnSubEdit.disabled = false;
                            $('#editMessageModal').modal('hide');
                            if (res.status === 'success') {
                                doPoll(true);
                            } else {
                                alert(res.error || 'Failed to edit message.');
                            }
                        })
                        .catch(function() {
                            btnSubEdit.disabled = false;
                            alert('Network error editing message.');
                        });
                });
            }

            // Submit Delete Message
            var btnSubDel = document.getElementById('btnSubmitDeleteMsg');
            if (btnSubDel) {
                btnSubDel.addEventListener('click', function() {
                    var msgId = document.getElementById('deleteModalMsgId').value;
                    var mode = document.querySelector('input[name="deleteModalMode"]:checked').value;
                    btnSubDel.disabled = true;
                    var fd = new FormData();
                    fd.append('message_id', msgId);
                    if (mode === 'notify') fd.append('notify_client', '1');
                    fetch(AJAX_URL + '&action=admin_live_console_delete_msg', { method:'POST', body:fd, credentials:'same-origin' })
                        .then(function(r) { return r.json(); })
                        .then(function(res) {
                            btnSubDel.disabled = false;
                            $('#deleteMessageModal').modal('hide');
                            if (res.status === 'success') {
                                doPoll(true);
                            } else {
                                alert(res.error || 'Failed to delete message.');
                            }
                        })
                        .catch(function() {
                            btnSubDel.disabled = false;
                            alert('Network error deleting message.');
                        });
                });
            }

            // ── CANNED RESPONSES & SHORTCUT SYSTEM ─────────────────────────
            var cachedCannedResponses = [];

            function loadCannedResponses(cb) {
                fetch(AJAX_URL + '&action=admin_live_console_canned_responses', { credentials:'same-origin' })
                    .then(function(r) { return r.json(); })
                    .then(function(res) {
                        if (res && res.responses) {
                            cachedCannedResponses = res.responses;
                            renderCannedList(cachedCannedResponses);
                            if (cb) cb(cachedCannedResponses);
                        }
                    });
            }

            function renderCannedList(list) {
                var el = document.getElementById('cannedResponsesList');
                if (!el) return;
                if (!list || list.length === 0) {
                    el.innerHTML = '<div style="text-align:center;padding:30px;color: var(--sdv-text-muted, #94a3b8);">No canned responses found.</div>';
                    return;
                }
                var html = '<table class="table table-hover" style="margin-bottom:0;font-size:12.5px;"><thead><tr style="background: var(--sdv-bg-nested, #f8fafc);"><th>Shortcut</th><th>Title</th><th>Content</th><th style="width:130px;text-align:right;">Actions</th></tr></thead><tbody>';
                list.forEach(function(item) {
                    html += '<tr>'
                        + '<td><span class="label label-primary" style="font-family:monospace;font-size:11px;">' + escapeHtml(item.shortcut || '—') + '</span></td>'
                        + '<td><strong>' + escapeHtml(item.title) + '</strong></td>'
                        + '<td style="color: var(--sdv-text-muted, #475569);max-width:300px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + escapeHtml(item.content) + '</td>'
                        + '<td style="text-align:right;">'
                        + '<button type="button" class="btn btn-xs btn-default btn-insert-canned" data-content="' + escapeHtml(item.content) + '" title="Insert into reply"><i class="fas fa-arrow-left"></i> Insert</button> '
                        + '<button type="button" class="btn btn-xs btn-default btn-edit-canned" data-id="' + item.id + '" data-title="' + escapeHtml(item.title) + '" data-shortcut="' + escapeHtml(item.shortcut || '') + '" data-category="' + escapeHtml(item.category || '') + '" data-content="' + escapeHtml(item.content) + '" title="Edit"><i class="fas fa-edit"></i></button> '
                        + '<button type="button" class="btn btn-xs btn-danger btn-delete-canned" data-id="' + item.id + '" title="Delete"><i class="fas fa-trash"></i></button>'
                        + '</td>'
                        + '</tr>';
                });
                html += '</tbody></table>';
                el.innerHTML = html;
            }

            var btnOpenCanned = document.getElementById('btnOpenCannedModal');
            if (btnOpenCanned) {
                btnOpenCanned.addEventListener('click', function() {
                    $('#cannedResponsesModal').modal('show');
                    loadCannedResponses();
                });
            }

            var cannedSearch = document.getElementById('cannedSearchInput');
            if (cannedSearch) {
                cannedSearch.addEventListener('input', function() {
                    var q = cannedSearch.value.trim().toLowerCase();
                    if (!q) {
                        renderCannedList(cachedCannedResponses);
                        return;
                    }
                    var filtered = cachedCannedResponses.filter(function(c) {
                        return (c.title && c.title.toLowerCase().indexOf(q) > -1)
                            || (c.shortcut && c.shortcut.toLowerCase().indexOf(q) > -1)
                            || (c.content && c.content.toLowerCase().indexOf(q) > -1);
                    });
                    renderCannedList(filtered);
                });
            }

            var btnShowAddCanned = document.getElementById('btnShowAddCannedForm');
            var cannedEditBox = document.getElementById('cannedEditFormBox');
            if (btnShowAddCanned && cannedEditBox) {
                btnShowAddCanned.addEventListener('click', function() {
                    document.getElementById('cannedFormId').value = 0;
                    document.getElementById('cannedFormTitle').innerText = 'Add Canned Response';
                    document.getElementById('cannedFormTitleInput').value = '';
                    document.getElementById('cannedFormShortcutInput').value = '';
                    document.getElementById('cannedFormCategoryInput').value = 'General';
                    document.getElementById('cannedFormContentInput').value = '';
                    cannedEditBox.style.display = 'block';
                });
            }

            var btnCancelCanned = document.getElementById('btnCancelCannedForm');
            if (btnCancelCanned && cannedEditBox) {
                btnCancelCanned.addEventListener('click', function() {
                    cannedEditBox.style.display = 'none';
                });
            }

            var btnSaveCanned = document.getElementById('btnSaveCannedForm');
            if (btnSaveCanned) {
                btnSaveCanned.addEventListener('click', function() {
                    var id = parseInt(document.getElementById('cannedFormId').value, 10) || 0;
                    var title = document.getElementById('cannedFormTitleInput').value.trim();
                    var shortcut = document.getElementById('cannedFormShortcutInput').value.trim();
                    var category = document.getElementById('cannedFormCategoryInput').value.trim();
                    var content = document.getElementById('cannedFormContentInput').value.trim();
                    if (!title || !content) {
                        alert('Title and Content are required.');
                        return;
                    }
                    var fd = new FormData();
                    fd.append('id', id);
                    fd.append('title', title);
                    fd.append('shortcut', shortcut);
                    fd.append('category', category);
                    fd.append('content', content);
                    var action = id > 0 ? 'admin_live_console_canned_update' : 'admin_live_console_canned_create';
                    fetch(AJAX_URL + '&action=' + action, { method:'POST', body:fd, credentials:'same-origin' })
                        .then(function(r) { return r.json(); })
                        .then(function(res) {
                            if (res.status === 'success') {
                                cannedEditBox.style.display = 'none';
                                loadCannedResponses();
                            } else {
                                alert(res.message || 'Failed to save canned response.');
                            }
                        });
                });
            }

            var cannedListEl = document.getElementById('cannedResponsesList');
            if (cannedListEl) {
                cannedListEl.addEventListener('click', function(e) {
                    var insertBtn = e.target.closest('.btn-insert-canned');
                    if (insertBtn) {
                        var text = insertBtn.getAttribute('data-content');
                        if (staffInput) {
                            staffInput.value = text;
                            staffInput.focus();
                        }
                        $('#cannedResponsesModal').modal('hide');
                        return;
                    }
                    var editBtn = e.target.closest('.btn-edit-canned');
                    if (editBtn) {
                        document.getElementById('cannedFormId').value = editBtn.getAttribute('data-id');
                        document.getElementById('cannedFormTitle').innerText = 'Edit Canned Response';
                        document.getElementById('cannedFormTitleInput').value = editBtn.getAttribute('data-title');
                        document.getElementById('cannedFormShortcutInput').value = editBtn.getAttribute('data-shortcut');
                        document.getElementById('cannedFormCategoryInput').value = editBtn.getAttribute('data-category');
                        document.getElementById('cannedFormContentInput').value = editBtn.getAttribute('data-content');
                        if (cannedEditBox) cannedEditBox.style.display = 'block';
                        return;
                    }
                    var delBtn = e.target.closest('.btn-delete-canned');
                    if (delBtn) {
                        if (!confirm('Are you sure you want to delete this canned response?')) return;
                        var id = delBtn.getAttribute('data-id');
                        var fd = new FormData();
                        fd.append('id', id);
                        fetch(AJAX_URL + '&action=admin_live_console_canned_delete', { method:'POST', body:fd, credentials:'same-origin' })
                            .then(function(r) { return r.json(); })
                            .then(function(res) {
                                if (res.status === 'success') {
                                    loadCannedResponses();
                                } else {
                                    alert(res.message || 'Failed to delete canned response.');
                                }
                            });
                    }
                });
            }

            // Initial load of canned responses
            loadCannedResponses();

            // Autocomplete on #staffReplyInput when typing /
            var popupEl = document.getElementById('cannedAutocompletePopup');
            var selectedAutocompleteIdx = -1;

            if (staffInput && popupEl) {
                staffInput.addEventListener('input', function() {
                    var val = staffInput.value;
                    var slashIdx = val.lastIndexOf('/');
                    if (slashIdx !== -1 && (slashIdx === 0 || /\s/.test(val.charAt(slashIdx - 1)))) {
                        var query = val.substring(slashIdx + 1).toLowerCase();
                        var matches = cachedCannedResponses.filter(function(c) {
                            var sc = (c.shortcut || '').toLowerCase().replace(/^\//, '');
                            var title = (c.title || '').toLowerCase();
                            return sc.indexOf(query) > -1 || title.indexOf(query) > -1;
                        });
                        if (matches.length > 0) {
                            renderAutocompleteDropdown(matches, slashIdx);
                            popupEl.style.display = 'block';
                            selectedAutocompleteIdx = 0;
                            highlightAutocompleteItem();
                            return;
                        }
                    }
                    popupEl.style.display = 'none';
                    selectedAutocompleteIdx = -1;
                });

                staffInput.addEventListener('keydown', function(e) {
                    if (popupEl.style.display === 'block') {
                        var items = popupEl.querySelectorAll('.sdv-auto-item');
                        if (e.key === 'ArrowDown') {
                            e.preventDefault();
                            selectedAutocompleteIdx = (selectedAutocompleteIdx + 1) % items.length;
                            highlightAutocompleteItem();
                            return;
                        } else if (e.key === 'ArrowUp') {
                            e.preventDefault();
                            selectedAutocompleteIdx = (selectedAutocompleteIdx - 1 + items.length) % items.length;
                            highlightAutocompleteItem();
                            return;
                        } else if (e.key === 'Enter' || e.key === 'Tab') {
                            if (selectedAutocompleteIdx >= 0 && selectedAutocompleteIdx < items.length) {
                                e.preventDefault();
                                items[selectedAutocompleteIdx].click();
                                return;
                            }
                        } else if (e.key === 'Escape') {
                            popupEl.style.display = 'none';
                            return;
                        }
                    }
                });
            }

            function renderAutocompleteDropdown(matches, slashIdx) {
                if (!popupEl) return;
                var html = '';
                matches.forEach(function(m) {
                    html += '<div class="sdv-auto-item" data-content="' + escapeHtml(m.content) + '" data-slash-idx="' + slashIdx + '" style="padding:8px 12px;border-bottom: 1px solid #f1f5f9;cursor:pointer;display:flex;align-items:center;justify-content:space-between;font-size:12px;">'
                        + '<div><strong style="color: var(--sdv-text-primary, #0f172a);">' + escapeHtml(m.title) + '</strong> <span style="color: var(--sdv-text-muted, #64748b);font-size:11px;margin-left:6px;">' + escapeHtml(m.content).substring(0, 40) + '...</span></div>'
                        + '<span class="label label-primary" style="font-family:monospace;font-size:10px;">' + escapeHtml(m.shortcut || '') + '</span>'
                        + '</div>';
                });
                popupEl.innerHTML = html;

                popupEl.querySelectorAll('.sdv-auto-item').forEach(function(item) {
                    item.addEventListener('click', function() {
                        var text = item.getAttribute('data-content');
                        var sIdx = parseInt(item.getAttribute('data-slash-idx'), 10);
                        var before = staffInput.value.substring(0, sIdx);
                        staffInput.value = before + text + ' ';
                        popupEl.style.display = 'none';
                        staffInput.focus();
                    });
                });
            }

            function highlightAutocompleteItem() {
                if (!popupEl) return;
                var items = popupEl.querySelectorAll('.sdv-auto-item');
                items.forEach(function(it, i) {
                    it.style.background = (i === selectedAutocompleteIdx) ? '#e0f2fe' : '#ffffff';
                });
            }

            // Send Staff Message
            var staffInput = document.getElementById('staffReplyInput');
            var btnSend = document.getElementById('btnSendStaffReply');

            function sendStaffMsg() {
                if (!staffInput || !activeSessionUuid) return;
                var text = staffInput.value.trim();
                if (!text) return;

                // Auto-expand shortcut if message is a single shortcut e.g. /hi
                if (text.charAt(0) === '/') {
                    var lower = text.toLowerCase();
                    for (var i = 0; i < cachedCannedResponses.length; i++) {
                        var cr = cachedCannedResponses[i];
                        if (cr.shortcut && cr.shortcut.toLowerCase() === lower) {
                            text = cr.content;
                            break;
                        }
                    }
                }

                btnSend.disabled = true;
                stopAlertRing();
                try {
                    localStorage.setItem('sdv_summon_claimed_or_dismissed', JSON.stringify({
                        uuid: activeSessionUuid,
                        action: 'claimed',
                        ts: Date.now()
                    }));
                } catch(e) {}

                var fd = new FormData();
                fd.append('session_uuid', activeSessionUuid);
                fd.append('message', text);

                fetch(AJAX_URL + '&action=admin_live_console_send', { method:'POST', body:fd, credentials:'same-origin' })
                    .then(function(r) { return r.json(); })
                    .then(function(res) {
                        btnSend.disabled = false;
                        if (res.status === 'success') {
                            staffInput.value = '';
                            doPoll(true);
                        } else {
                            alert(res.error || 'Failed to send message.');
                        }
                    })
                    .catch(function(err) {
                        btnSend.disabled = false;
                        alert('Network error sending message.');
                    });
            }

            if (btnSend) btnSend.addEventListener('click', sendStaffMsg);
            if (staffInput) {
                staffInput.addEventListener('keydown', function(e) {
                    if (e.key === 'Enter' && !e.shiftKey) {
                        if (popupEl && popupEl.style.display === 'block') {
                            // Autocomplete handled above
                            return;
                        }
                        e.preventDefault();
                        sendStaffMsg();
                    }
                });
            }

            // AI Co-Pilot Suggest Reply Button
            var btnAiSuggest = document.getElementById('btnAiSuggestReply');
            if (btnAiSuggest) {
                btnAiSuggest.addEventListener('click', function() {
                    if (!activeSessionId) return;
                    btnAiSuggest.disabled = true;
                    btnAiSuggest.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Generating Co-Pilot Draft...';

                    fetch(AJAX_URL + '&action=admin_live_console_suggest_reply&session_id=' + activeSessionId, { credentials:'same-origin' })
                        .then(function(r) { return r.json(); })
                        .then(function(res) {
                            btnAiSuggest.disabled = false;
                            btnAiSuggest.innerHTML = '<i class="fas fa-magic"></i> AI Co-Pilot Suggest Reply';
                            if (res.status === 'success' && res.draft) {
                                if (staffInput) {
                                    staffInput.value = res.draft;
                                    staffInput.focus();
                                }
                            } else {
                                alert(res.error || 'Could not generate draft suggestion.');
                            }
                        })
                        .catch(function() {
                            btnAiSuggest.disabled = false;
                            btnAiSuggest.innerHTML = '<i class="fas fa-magic"></i> AI Co-Pilot Suggest Reply';
                        });
                });
            }

            // Fetch Account Info for Column 3
            function fetchAccountInfo(sessionId, clientId) {
                var sideContainer = document.getElementById('sideWatcherContent');
                if (!sideContainer) return;
                sideContainer.innerHTML = '<div style="text-align:center;padding:30px;color: var(--sdv-text-muted, #94a3b8);"><i class="fas fa-spinner fa-spin"></i> Loading account telemetry...</div>';

                var url = AJAX_URL + '&action=admin_live_console_account_info&session_id=' + sessionId;
                if (clientId) url += '&client_id=' + clientId;

                fetch(url, { credentials:'same-origin' })
                    .then(function(r) { return r.json(); })
                    .then(function(d) {
                        if (d.status === 'success') {
                            renderSideWatcher(d);
                        }
                    });
            }

            function renderSideWatcher(d) {
                var c = document.getElementById('sideWatcherContent');
                if (!c) return;

                var html = '';

                // Visitor telemetry card
                if (d.session_info) {
                    html += '<div style="background: var(--sdv-bg-nested, #f8fafc);border: 1px solid var(--sdv-border, #e2e8f0);border-radius:8px;padding:12px;margin-bottom:14px;font-size:12px;">';
                    html += '  <div style="font-weight:700;color: var(--sdv-text-secondary, #334155);margin-bottom:6px;"><i class="fas fa-globe-americas text-info"></i> Visitor Telemetry</div>';
                    html += '  <div><strong>Origin:</strong> ' + escapeHtml(d.session_info.source_domain) + '</div>';
                    html += '  <div style="margin-top:2px;"><strong>IP Address:</strong> ' + escapeHtml(d.session_info.ip_address) + '</div>';
                    html += '  <div style="margin-top:2px;"><strong>Started:</strong> ' + escapeHtml(d.session_info.started_at) + '</div>';
                    html += '</div>';
                }

                // If Client is authenticated/linked
                if (d.is_client && d.client) {
                    html += '<div style="background: var(--sdv-bg-surface, #ffffff);border: 1px solid var(--sdv-border, #cbd5e1);border-radius:8px;padding:14px;margin-bottom:14px;box-shadow:0 1px 3px rgba(0,0,0,0.03);">';
                    html += '  <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">';
                    html += '    <div style="width:40px;height:40px;border-radius:50%;background: #0284c7;color: #fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:14px;">' + d.client.name.substring(0, 2).toUpperCase() + '</div>';
                    html += '    <div>';
                    html += '      <div style="font-weight:700;font-size:13.5px;color: var(--sdv-text-primary, #0f172a);"><a href="clientssummary.php?userid=' + d.client.id + '" target="_blank" style="color: #0284c7;">' + escapeHtml(d.client.name) + '</a></div>';
                    html += '      <div style="font-size:11.5px;color: var(--sdv-text-muted, #64748b);">' + escapeHtml(d.client.email) + '</div>';
                    html += '    </div>';
                    html += '  </div>';
                    html += '  <div style="font-size:11.5px;border-top: 1px solid #f1f5f9;padding-top:8px;display:grid;grid-template-columns:1fr 1fr;gap:6px;">';
                    html += '    <div><strong>Status:</strong> <span class="label label-success">' + escapeHtml(d.client.status) + '</span></div>';
                    html += '    <div><strong>Credit:</strong> $' + escapeHtml(d.client.credit) + '</div>';
                    html += '    <div><strong>Phone:</strong> ' + escapeHtml(d.client.phone) + '</div>';
                    html += '    <div><strong>Country:</strong> ' + escapeHtml(d.client.country) + '</div>';
                    html += '  </div>';
                    html += '</div>';

                    // Active Services
                    html += '<div style="margin-bottom:14px;">';
                    html += '  <div style="font-weight:700;font-size:12px;color: var(--sdv-text-secondary, #334155);margin-bottom:6px;"><i class="fas fa-server text-primary"></i> Hosting Services (' + (d.services ? d.services.length : 0) + ')</div>';
                    if (d.services && d.services.length > 0) {
                        d.services.forEach(function(s) {
                            html += '<div style="border: 1px solid var(--sdv-border, #e2e8f0);border-radius:6px;padding:8px 10px;margin-bottom:6px;font-size:11.5px;background: var(--sdv-bg-nested, #f8fafc);">';
                            html += '  <div style="font-weight:700;color: var(--sdv-text-primary, #0f172a);">' + escapeHtml(s.product) + '</div>';
                            html += '  <div style="color: #0284c7;">' + escapeHtml(s.domain) + '</div>';
                            html += '  <div style="display:flex;justify-content:space-between;color: var(--sdv-text-muted, #64748b);margin-top:2px;"><span>$' + s.amount + ' / ' + s.cycle + '</span><span class="label label-xs label-info">' + s.status + '</span></div>';
                            html += '</div>';
                        });
                    } else {
                        html += '<div style="font-size:11.5px;color: var(--sdv-text-muted, #94a3b8);">No active hosting products.</div>';
                    }
                    html += '</div>';

                    // Recent Tickets
                    html += '<div style="margin-bottom:14px;">';
                    html += '  <div style="font-weight:700;font-size:12px;color: var(--sdv-text-secondary, #334155);margin-bottom:6px;"><i class="fas fa-ticket-alt text-warning"></i> Recent Tickets (' + (d.tickets ? d.tickets.length : 0) + ')</div>';
                    if (d.tickets && d.tickets.length > 0) {
                        d.tickets.forEach(function(t) {
                            html += '<div style="border: 1px solid var(--sdv-border, #e2e8f0);border-radius:6px;padding:6px 10px;margin-bottom:6px;font-size:11.5px;background: var(--sdv-bg-nested, #f8fafc);">';
                            html += '  <div style="font-weight:600;"><a href="supporttickets.php?action=view&id=' + t.id + '" target="_blank" style="color: #0284c7;">#' + t.tid + ' ' + escapeHtml(t.title) + '</a></div>';
                            html += '  <div style="font-size:10.5px;color: var(--sdv-text-muted, #64748b);">Status: ' + t.status + ' &bull; ' + t.lastreply + '</div>';
                            html += '</div>';
                        });
                    } else {
                        html += '<div style="font-size:11.5px;color: var(--sdv-text-muted, #94a3b8);">No recent support tickets.</div>';
                    }
                    html += '</div>';
                } else {
                    // Guest visitor link account form
                    html += '<div style="background: #eff6ff;border: 1px solid #bfdbfe;border-radius:8px;padding:14px;margin-bottom:14px;">';
                    html += '  <div style="font-weight:700;font-size:13px;color: #1e40af;margin-bottom:6px;"><i class="fas fa-link"></i> Link WHMCS Client Account</div>';
                    html += '  <p style="font-size:11.5px;color: #2563eb;margin-bottom:10px;">Visitor is currently chatting as a Guest. Enter their WHMCS account email to link their services &amp; billing profile:</p>';
                    html += '  <div class="input-group input-group-sm">';
                    html += '    <input type="email" id="linkClientEmailInput" placeholder="client@domain.com" class="form-control">';
                    html += '    <span class="input-group-btn"><button type="button" id="btnLinkClientEmail" class="btn btn-primary"><i class="fas fa-search"></i> Link</button></span>';
                    html += '  </div>';
                    html += '</div>';
                }

                c.innerHTML = html;

                var btnLink = document.getElementById('btnLinkClientEmail');
                if (btnLink) {
                    btnLink.addEventListener('click', function() {
                        var emailIn = document.getElementById('linkClientEmailInput');
                        if (!emailIn || !emailIn.value.trim()) return;
                        var fd = new FormData();
                        fd.append('session_uuid', activeSessionUuid);
                        fd.append('email', emailIn.value.trim());
                        fetch(AJAX_URL + '&action=client_chat_link_email', { method:'POST', body:fd, credentials:'same-origin' })
                            .then(function(r) { return r.json(); })
                            .then(function(res) {
                                if (res.success && res.client_found) {
                                    alert('Linked to client: ' + res.client_name);
                                    selectSession(activeSessionUuid, activeSessionId, res.client_id);
                                } else {
                                    alert(res.message || 'No registered client with this email.');
                                }
                            });
                    });
                }
            }

            // Ticket Conversion Modal Logic
            function openTicketModal() {
                if (!activeSessionUuid) return;
                var subjInput = document.getElementById('convertSubject');
                var transcriptBox = document.getElementById('convertTranscriptPreview');
                var nameInput = document.getElementById('convertClientName');
                var emailInput = document.getElementById('convertClientEmail');

                document.getElementById('convertSessionUuid').value = activeSessionUuid;
                document.getElementById('convertClientId').value = activeClientId || 0;

                // Pre-fill transcript from current message bubbles
                var bubbles = document.querySelectorAll('#chatMessagesScroll .msg-bubble');
                var tText = "=== CHAT TRANSCRIPT ===\n";
                bubbles.forEach(function(b) {
                    tText += b.innerText.trim() + "\n\n";
                });
                if (transcriptBox) transcriptBox.value = tText;

                // Auto AI Subject
                if (subjInput) {
                    subjInput.value = 'Live Support Chat Escalation - ' + (new Date()).toLocaleDateString();
                }

                $('#ticketConvertModal').modal('show');
            }

            // Submit Ticket Conversion
            var btnSubmitTicket = document.getElementById('btnSubmitConvertTicket');
            if (btnSubmitTicket) {
                btnSubmitTicket.addEventListener('click', function() {
                    var form = document.getElementById('convertTicketForm');
                    var fd = new FormData(form);
                    btnSubmitTicket.disabled = true;
                    btnSubmitTicket.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Creating Ticket...';

                    fetch(AJAX_URL + '&action=admin_live_console_convert_ticket', { method:'POST', body:fd, credentials:'same-origin' })
                        .then(function(r) { return r.json(); })
                        .then(function(res) {
                            btnSubmitTicket.disabled = false;
                            btnSubmitTicket.innerHTML = '<i class="fas fa-check"></i> Create Ticket in WHMCS';
                            if (res.success) {
                                $('#ticketConvertModal').modal('hide');
                                alert('Success! Ticket #' + res.tid + ' opened.');
                                doPoll(true);
                            } else {
                                alert(res.error || 'Failed to create ticket.');
                            }
                        })
                        .catch(function() {
                            btnSubmitTicket.disabled = false;
                            btnSubmitTicket.innerHTML = '<i class="fas fa-check"></i> Create Ticket in WHMCS';
                            alert('Network error submitting ticket.');
                        });
                });
            }

            function escapeHtml(str) {
                if (!str) return '';
                return String(str)
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#039;');
            }

            // Mobile navigation & drawer controls
            var btnBackQueue = document.getElementById('btnBackToQueue');
            if (btnBackQueue) {
                btnBackQueue.addEventListener('click', function() {
                    var app = document.getElementById('liveConsoleApp');
                    if (app) {
                        app.classList.remove('view-chat');
                        app.classList.remove('watcher-open');
                        app.classList.add('view-queue');
                    }
                });
            }

            var btnCloseWatcher = document.getElementById('btnCloseSideWatcher');
            if (btnCloseWatcher) {
                btnCloseWatcher.addEventListener('click', function() {
                    var app = document.getElementById('liveConsoleApp');
                    if (app) app.classList.remove('watcher-open');
                });
            }

            var watcherBackdrop = document.getElementById('sideWatcherBackdrop');
            if (watcherBackdrop) {
                watcherBackdrop.addEventListener('click', function() {
                    var app = document.getElementById('liveConsoleApp');
                    if (app) app.classList.remove('watcher-open');
                });
            }

            // Initial poll and recurring loop
            doPoll(true);
            pollTimer = setInterval(function() { doPoll(false); }, POLL_INTERVAL);

            // Handle tab blur / focus for adaptive polling & audio ring silencing
            window.addEventListener('blur', function() {
                isTabActive = false;
                clearInterval(pollTimer);
                pollTimer = setInterval(function() { doPoll(false); }, 12000); // Relax to 12s when blurred
            });
            window.addEventListener('focus', function() {
                isTabActive = true;
                stopAlertRing();
                document.title = docOriginalTitle;
                clearInterval(pollTimer);
                pollTimer = setInterval(function() { doPoll(false); }, POLL_INTERVAL);
                doPoll(true);
            });

        })();
        </script>
        <?php
        return ob_get_clean();
    }

    /**
     * Dedicated Sahdev Mobile Live Support App & QR Code Pairing Screen.
     */
    public function mobile_app(): string
    {
        $adminId = (int) ($_SESSION['adminid'] ?? 0);
        require_once dirname(__DIR__) . '/lib/PermissionService.php';
        require_once dirname(__DIR__) . '/lib/MobileApiService.php';
        require_once dirname(__DIR__) . '/lib/SchemaManager.php';
        \SahdevCloud\Lib\SchemaManager::ensureAll();

        $isSuper = ($adminId === 1) || \SahdevCloud\Lib\PermissionService::isSuperAdmin($adminId);
        $hasPerm = $isSuper || \SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE);

        if (!$hasPerm) {
            return $this->getNavigationMarkup('mobile_app') . '<div class="sahdev-page-container"><div class="alert alert-danger" style="margin:20px;"><i class="fas fa-lock"></i> Access Denied: Missing permissions for Sahdev Mobile Live Chat.</div></div>';
        }

        // Direct APK download streaming handler
        if (!empty($_GET['download']) || !empty($_GET['download_apk'])) {
            // v6: the Cloud push relay only reaches the vendor-signed app, which Cloud serves.
            $cloudPush = \SahdevCloud\Lib\FirebasePushService::cloudRelay(\SahdevCloud\Lib\FirebasePushService::getSettings());
            if ($cloudPush) {
                while (ob_get_level()) {
                    ob_end_clean();
                }
                header('Location: ' . $cloudPush->appUrl(), true, 302);
                exit;
            }
            $apkPath = dirname(__DIR__) . '/mobile/app-release.apk';
            if (!file_exists($apkPath)) {
                $apkPath = dirname(__DIR__) . '/mobile_apk/app-release.apk';
            }
            if (file_exists($apkPath)) {
                while (ob_get_level()) {
                    ob_end_clean();
                }
                header('Content-Description: File Transfer');
                header('Content-Type: application/vnd.android.package-archive');
                header('Content-Disposition: attachment; filename="sahdev-livechat.apk"');
                header('Content-Transfer-Encoding: binary');
                header('Expires: 0');
                header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
                header('Pragma: public');
                header('Content-Length: ' . filesize($apkPath));
                readfile($apkPath);
                exit;
            } else {
                $flashError = "APK package file not found on server. Please ensure the build is placed in mobile/app-release.apk.";
            }
        }

        // Device revocation handler
        $flashSuccess = null;
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'revoke_device') {
            check_token('WHMCS.admin.default');
            $tokenIdToRevoke = (int) ($_POST['token_id'] ?? 0);
            if ($tokenIdToRevoke > 0) {
                \SahdevCloud\Lib\MobileApiService::revokeTokenById($tokenIdToRevoke, $adminId, $isSuper);
                $flashSuccess = "Mobile device has been disconnected and its access token revoked.";
            }
        }

        // APK metadata
        $apkPath = dirname(__DIR__) . '/mobile/app-release.apk';
        if (!file_exists($apkPath)) {
            $apkPath = dirname(__DIR__) . '/mobile_apk/app-release.apk';
        }
        $apkExists = file_exists($apkPath);
        $apkSizeBytes = $apkExists ? filesize($apkPath) : 0;
        $apkSizeMb = $apkExists ? (round($apkSizeBytes / (1024 * 1024), 1) . ' MB') : '33.8 MB';
        $apkBuildDate = $apkExists ? date('M j, Y g:i A', filemtime($apkPath)) : 'Production Build';

        // Base URLs (prefer SystemSSLURL or upgrade to https if admin session is HTTPS)
        $whmcsUrl = '';
        if (class_exists('\WHMCS\Config\Setting')) {
            $whmcsUrl = \WHMCS\Config\Setting::getValue('SystemSSLURL') ?: \WHMCS\Config\Setting::getValue('SystemURL');
        }
        if (empty($whmcsUrl)) {
            $sslUrl = Capsule::table('tblconfiguration')->where('setting', 'SystemSSLURL')->value('value');
            $normUrl = Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
            $whmcsUrl = !empty($sslUrl) ? $sslUrl : $normUrl;
        }
        $whmcsUrl = rtrim((string) $whmcsUrl, '/');

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
            || (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

        if (empty($whmcsUrl)) {
            $proto = $isHttps ? 'https://' : 'http://';
            $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
            $whmcsUrl = $proto . $host;
        } elseif ($isHttps && strpos($whmcsUrl, 'http://') === 0) {
            $whmcsUrl = 'https://' . substr($whmcsUrl, 7);
        }
        $moduleLink = htmlspecialchars($this->moduleVars['modulelink']);
        $ajaxEndpoint = 'addonmodules.php?module=sahdevcloud&sahdev_act=ajax_handler';
        $directApkDownloadUrl = $whmcsUrl . '/modules/addons/sahdevcloud/ajax.php?action=mobile_apk_download';
        $moduleDownloadUrl = $moduleLink . '&action=mobile_app&download=1';
        $liveConsoleUrl = $moduleLink . '&action=live_console';

        // Generate initial QR pairing token
        $initialPair = \SahdevCloud\Lib\MobileApiService::generateQrPairingToken($adminId);
        $initialTokenId = (int) ($initialPair['token_id'] ?? 0);
        $initialPairingCode = (string) ($initialPair['pairing_code'] ?? '');
        $initialPairingPayload = (string) ($initialPair['pairing_payload'] ?? '');

        // Fetch paired devices
        $pairedDevices = \SahdevCloud\Lib\MobileApiService::getPairedDevices($adminId, $isSuper);

        $csrfToken = generate_token('form');

        ob_start();
        ?>
        <style>
            .sdv-mobile-wrap {
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
                color: var(--sdv-text-primary, #1e293b);
            }
            .sdv-hero-banner {
                background: linear-gradient(135deg, var(--sdv-bg-nested, #0f172a) 0%, var(--sdv-bg-surface, #1e293b) 60%, #312e81 100%);
                color: #ffffff;
                border-radius: 14px;
                padding: 24px 28px;
                margin-bottom: 24px;
                box-shadow: 0 10px 25px -5px rgba(15,23,42,0.25);
                display: flex;
                align-items: center;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: 20px;
                position: relative;
                overflow: hidden;
            }
            .sdv-hero-banner::after {
                content: '';
                position: absolute;
                top: -50%;
                right: -10%;
                width: 320px;
                height: 320px;
                background: radial-gradient(circle, rgba(99,102,241,0.25) 0%, transparent 70%);
                border-radius: 50%;
                pointer-events: none;
            }
            .sdv-hero-title {
                margin: 0 0 8px 0;
                font-size: 22px;
                font-weight: 700;
                letter-spacing: -0.3px;
                display: flex;
                align-items: center;
                gap: 12px;
            }
            .sdv-hero-desc {
                margin: 0;
                font-size: 13.5px;
                color: var(--sdv-text-muted, #94a3b8);
                max-width: 650px;
                line-height: 1.5;
            }
            .sdv-badge-pill {
                display: inline-flex;
                align-items: center;
                gap: 6px;
                padding: 4px 10px;
                border-radius: 20px;
                font-size: 11px;
                font-weight: 700;
                letter-spacing: 0.3px;
                text-transform: uppercase;
            }
            .sdv-badge-emerald { background: rgba(16, 185, 129, 0.15); color: #34d399; border: 1px solid rgba(16,185,129,0.3); }
            .sdv-badge-indigo { background: rgba(99, 102, 241, 0.15); color: #a5b4fc; border: 1px solid rgba(99,102,241,0.3); }
            .sdv-badge-slate { background: rgba(148, 163, 184, 0.15); color: var(--sdv-text-muted, #94a3b8); border: 1px solid rgba(148,163,184,0.3); }

            /* Two Column Grid */
            .sdv-mobile-grid {
                display: grid;
                grid-template-columns: 460px 1fr;
                gap: 24px;
                align-items: start;
            }
            @media (max-width: 1100px) {
                .sdv-mobile-grid { grid-template-columns: 1fr; }
            }

            /* Terminal Card */
            .sdv-terminal-card {
                background: var(--sdv-bg-nested, #0f172a);
                color: var(--sdv-text-primary, #f8fafc);
                border-radius: 14px;
                border: 1px solid var(--sdv-border, #334155);
                padding: 24px;
                box-shadow: 0 15px 35px -10px rgba(15,23,42,0.4);
                position: relative;
            }
            .sdv-terminal-header {
                display: flex;
                align-items: center;
                justify-content: space-between;
                margin-bottom: 20px;
                border-bottom: 1px solid #1e293b;
                padding-bottom: 14px;
            }
            .sdv-tab-group {
                display: flex;
                gap: 8px;
                background: var(--sdv-bg-surface, #1e293b);
                padding: 4px;
                border-radius: 8px;
            }
            .sdv-tab-btn {
                background: transparent;
                color: var(--sdv-text-muted, #94a3b8);
                border: none;
                padding: 6px 12px;
                border-radius: 6px;
                font-size: 12px;
                font-weight: 600;
                cursor: pointer;
                transition: all 0.2s;
            }
            .sdv-tab-btn.active {
                background: #3b82f6;
                color: #ffffff;
                box-shadow: 0 2px 8px rgba(59,130,246,0.4);
            }

            /* QR Viewport */
            .sdv-qr-box {
                background: var(--sdv-bg-surface, #ffffff);
                border-radius: 14px;
                padding: 16px;
                display: flex;
                flex-direction: column;
                align-items: center;
                justify-content: center;
                min-height: 290px;
                position: relative;
                box-shadow: inset 0 2px 6px rgba(0,0,0,0.08);
                transition: all 0.3s;
            }
            .sdv-qr-target {
                position: relative;
                padding: 12px;
                background: var(--sdv-bg-surface, #ffffff);
                border-radius: 10px;
                display: inline-block;
            }
            .sdv-qr-target::before {
                content: '';
                position: absolute;
                top: 0; left: 0; right: 0; bottom: 0;
                border: 2px dashed #93c5fd;
                border-radius: 12px;
                pointer-events: none;
                animation: sdvPulseBorder 2.5s infinite;
            }
            @keyframes sdvPulseBorder {
                0%, 100% { border-color: #93c5fd; }
                50% { border-color: #3b82f6; }
            }
            #sdvPairQrImg, #sdvDownloadQrImg {
                width: 230px;
                height: 230px;
                display: block;
                border-radius: 6px;
            }

            /* Success Celebration Overlay */
            .sdv-paired-overlay {
                display: none;
                flex-direction: column;
                align-items: center;
                justify-content: center;
                text-align: center;
                padding: 20px;
                background: #064e3b;
                border: 2px solid #10b981;
                border-radius: 12px;
                color: #ffffff;
                animation: sdvSlideUp 0.4s ease-out forwards;
                margin-top: 14px;
            }
            @keyframes sdvSlideUp {
                from { opacity: 0; transform: translateY(12px); }
                to { opacity: 1; transform: translateY(0); }
            }
            .sdv-paired-icon {
                width: 56px;
                height: 56px;
                background: #10b981;
                border-radius: 50%;
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 26px;
                color: #ffffff;
                margin-bottom: 12px;
                box-shadow: 0 0 20px rgba(16,185,129,0.5);
                animation: sdvBounce 1s infinite alternate;
            }
            @keyframes sdvBounce {
                from { transform: scale(1); }
                to { transform: scale(1.08); }
            }

            /* Countdown Progress Bar */
            .sdv-timer-track {
                width: 100%;
                height: 4px;
                background: var(--sdv-bg-surface, #1e293b);
                border-radius: 2px;
                overflow: hidden;
                margin-top: 14px;
            }
            .sdv-timer-bar {
                height: 100%;
                background: linear-gradient(90deg, #10b981, #3b82f6);
                width: 100%;
                transition: width 1s linear;
            }

            /* Info Card Panels */
            .sdv-panel-card {
                background: var(--sdv-bg-surface, #ffffff);
                border: 1px solid var(--sdv-border, #e2e8f0);
                border-radius: 14px;
                padding: 22px;
                box-shadow: 0 4px 12px rgba(0,0,0,0.03);
                margin-bottom: 24px;
            }
            .sdv-panel-title {
                font-size: 16px;
                font-weight: 700;
                color: var(--sdv-text-primary, #0f172a);
                margin: 0 0 16px 0;
                display: flex;
                align-items: center;
                justify-content: space-between;
            }

            /* Setup Steps */
            .sdv-steps-row {
                display: grid;
                grid-template-columns: repeat(3, 1fr);
                gap: 16px;
                margin-bottom: 20px;
            }
            @media (max-width: 800px) {
                .sdv-steps-row { grid-template-columns: 1fr; }
            }
            .sdv-step-box {
                background: var(--sdv-bg-nested, #f8fafc);
                border: 1px solid var(--sdv-border, #e2e8f0);
                border-radius: 10px;
                padding: 16px;
                position: relative;
                transition: transform 0.15s;
            }
            .sdv-step-box:hover {
                transform: translateY(-2px);
                border-color: var(--sdv-border, #cbd5e1);
            }
            .sdv-step-num {
                width: 26px;
                height: 26px;
                border-radius: 50%;
                background: var(--sdv-bg-nested, #0f172a);
                color: #fff;
                font-size: 12px;
                font-weight: 700;
                display: flex;
                align-items: center;
                justify-content: center;
                margin-bottom: 10px;
            }
            .sdv-step-title {
                font-size: 13.5px;
                font-weight: 700;
                color: var(--sdv-text-primary, #0f172a);
                margin-bottom: 4px;
            }
            .sdv-step-desc {
                font-size: 12px;
                color: var(--sdv-text-muted, #64748b);
                line-height: 1.45;
                margin: 0;
            }

            /* Features Grid */
            .sdv-feature-chips {
                display: flex;
                flex-wrap: wrap;
                gap: 8px;
                margin-top: 14px;
            }
            .sdv-feature-chip {
                background: var(--sdv-bg-nested, #f1f5f9);
                border: 1px solid var(--sdv-border, #e2e8f0);
                border-radius: 20px;
                padding: 5px 12px;
                font-size: 11.5px;
                font-weight: 600;
                color: var(--sdv-text-secondary, #334155);
                display: inline-flex;
                align-items: center;
                gap: 6px;
            }

            /* Table Styling */
            .sdv-table {
                width: 100%;
                border-collapse: collapse;
                font-size: 13px;
            }
            .sdv-table th {
                background: var(--sdv-bg-nested, #f8fafc);
                border-bottom: 2px solid var(--sdv-border, #e2e8f0);
                padding: 10px 14px;
                text-align: left;
                font-weight: 700;
                color: var(--sdv-text-muted, #475569);
                font-size: 11.5px;
                text-transform: uppercase;
                letter-spacing: 0.4px;
            }
            .sdv-table td {
                padding: 12px 14px;
                border-bottom: 1px solid #f1f5f9;
                vertical-align: middle;
            }
            .sdv-table tr:hover td {
                background: var(--sdv-bg-nested, #f8fafc);
            }
        </style>

        <?php echo $this->getNavigationMarkup('mobile_app'); ?>

        <div class="sahdev-page-container sdv-mobile-wrap" style="margin-top: 20px;">

            <?php if (!empty($flashSuccess)): ?>
                <div class="alert alert-success alert-dismissible" style="border-radius: 10px;">
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                    <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($flashSuccess); ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($flashError)): ?>
                <div class="alert alert-danger alert-dismissible" style="border-radius: 10px;">
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                    <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($flashError); ?>
                </div>
            <?php endif; ?>

            <!-- Hero Banner -->
            <div class="sdv-hero-banner">
                <div>
                    <div style="display:flex;align-items:center;gap:10px;margin-bottom:6px;">
                        <span class="sdv-badge-pill sdv-badge-emerald"><i class="fas fa-circle" style="font-size:7px;"></i> Staff Live Support</span>
                        <span class="sdv-badge-pill sdv-badge-indigo"><i class="fab fa-android"></i> Android Native</span>
                    </div>
                    <h1 class="sdv-hero-title">
                        <i class="fas fa-mobile-alt text-primary"></i> Sahdev Mobile Live Chat & QR Pairing Hub
                    </h1>
                    <p class="sdv-hero-desc">
                        Provide instant, Tawk.to-style customer chat support from your Android smartphone. Preview visitor typing in real-time, get loud chimes when human help is summoned, and pair your device in seconds via QR code.
                    </p>
                </div>
                <div style="display:flex;gap:10px;align-items:center;">
                    <a href="<?php echo $moduleDownloadUrl; ?>" class="btn btn-success btn-lg" style="font-weight:700;box-shadow:0 4px 14px rgba(16,185,129,0.35);border: none;">
                        <i class="fas fa-download"></i> Download APK <span style="font-size:12px;opacity:0.85;font-weight:400;">(<?php echo $apkSizeMb; ?>)</span>
                    </a>
                    <a href="<?php echo $liveConsoleUrl; ?>" class="btn btn-default btn-lg" style="background: rgba(255,255,255,0.1);color: #fff;border: 1px solid rgba(255,255,255,0.2);">
                        <i class="fas fa-satellite-dish"></i> Open Desktop Console
                    </a>
                </div>
            </div>

            <!-- Two Column Grid -->
            <div class="sdv-mobile-grid">

                <!-- ── COLUMN 1: DEDICATED QR PAIRING TERMINAL ────────────────── -->
                <div class="sdv-terminal-card">
                    <div class="sdv-terminal-header">
                        <div style="font-weight:700;font-size:15px;display:flex;align-items:center;gap:8px;">
                            <i class="fas fa-satellite-dish text-primary"></i>
                            <span>Pairing Terminal</span>
                        </div>
                        <div class="sdv-tab-group">
                            <button type="button" id="tabPairBtn" class="sdv-tab-btn active" onclick="switchQrTab('pair')">
                                <i class="fas fa-qrcode"></i> Pair Device
                            </button>
                            <button type="button" id="tabDownloadBtn" class="sdv-tab-btn" onclick="switchQrTab('download')">
                                <i class="fas fa-cloud-download-alt"></i> Scan for APK
                            </button>
                        </div>
                    </div>

                    <!-- VIEW 1: DEVICE PAIRING QR -->
                    <div id="viewPairSection">
                        <p style="color: var(--sdv-text-muted, #94a3b8);font-size:12.5px;margin-bottom:14px;line-height:1.45;">
                            Open the <strong>Sahdev Live Support</strong> app on your Android phone, tap <strong>Scan Desktop QR Code</strong> on the login screen, and aim your camera here:
                        </p>

                        <div class="sdv-qr-box">
                            <div class="sdv-qr-target">
                                <img id="sdvPairQrImg"
                                     data-qr="<?php echo htmlspecialchars($initialPairingPayload, ENT_QUOTES, 'UTF-8'); ?>"
                                     alt="Pairing QR Code" />
                            </div>

                            <div style="margin-top:12px;display:flex;align-items:center;justify-content:space-between;width:100%;padding:0 6px;">
                                <span id="sdvPairingStatusBadge" class="sdv-badge-pill sdv-badge-slate" style="text-transform:none;font-size:11px;">
                                    <i class="fas fa-circle-notch fa-spin text-primary"></i> Listening for scan...
                                </span>
                                <span style="font-size:11.5px;color: var(--sdv-text-muted, #64748b);font-weight:600;">
                                    Expires in <span id="sdvTimerText" style="color: #f59e0b;font-weight:700;">10:00</span>
                                </span>
                            </div>

                            <div class="sdv-timer-track">
                                <div id="sdvTimerBar" class="sdv-timer-bar"></div>
                            </div>
                        </div>

                        <!-- Paired Celebration Banner (Shown when phone successfully scans) -->
                        <div id="sdvPairedCelebration" class="sdv-paired-overlay">
                            <div class="sdv-paired-icon">
                                <i class="fas fa-check"></i>
                            </div>
                            <h4 style="margin:0 0 6px 0;font-weight:800;font-size:18px;">Device Paired!</h4>
                            <p id="sdvPairedDetails" style="margin:0 0 14px 0;font-size:13px;color: #a7f3d0;">
                                Connected to Android staff phone.
                            </p>
                            <div style="display:flex;gap:8px;">
                                <button type="button" class="btn btn-sm btn-default" onclick="location.reload()" style="font-weight:700;">
                                    <i class="fas fa-sync"></i> Refresh Device List
                                </button>
                                <button type="button" class="btn btn-sm btn-success" onclick="resetQrTerminal()" style="font-weight:700;">
                                    <i class="fas fa-plus"></i> Pair Another Phone
                                </button>
                            </div>
                        </div>

                        <!-- Manual Code Drawer -->
                        <div style="margin-top:16px;background: var(--sdv-bg-surface, #1e293b);border-radius:10px;padding:12px 14px;border: 1px solid var(--sdv-border, #334155);">
                            <div style="font-size:11.5px;font-weight:700;color: var(--sdv-text-muted, #94a3b8);margin-bottom:6px;display:flex;align-items:center;justify-content:space-between;">
                                <span><i class="fas fa-key text-primary"></i> MANUAL CONNECTION CODE</span>
                                <span style="font-size:10px;color: var(--sdv-text-muted, #64748b);">(No Camera)</span>
                            </div>
                            <div style="display:flex;gap:6px;align-items:center;">
                                <input type="text" id="sdvManualCodeInput" readonly
                                       value="<?php echo htmlspecialchars($initialPairingCode); ?>"
                                       style="background: var(--sdv-bg-nested, #0f172a);border: 1px solid var(--sdv-border, #334155);color: #38bdf8;font-family:monospace;font-weight:700;font-size:13px;border-radius:6px;padding:6px 10px;flex:1;" />
                                <button type="button" class="btn btn-default btn-sm" onclick="copyToClipboard('sdvManualCodeInput', this)" title="Copy pairing code" style="background: #334155;color: #fff;border: none;">
                                    <i class="far fa-copy"></i> Copy
                                </button>
                            </div>

                            <div style="font-size:11px;color: var(--sdv-text-muted, #64748b);margin-top:8px;">
                                WHMCS URL: <strong style="color: var(--sdv-text-secondary, #cbd5e1);"><?php echo htmlspecialchars($whmcsUrl); ?></strong>
                            </div>
                        </div>

                        <div style="margin-top:14px;display:flex;justify-content:space-between;align-items:center;">
                            <button type="button" id="sdvRefreshQrBtn" class="btn btn-default btn-sm" onclick="refreshQrCode()" style="background: var(--sdv-bg-surface, #1e293b);color: var(--sdv-text-secondary, #e2e8f0);border: 1px solid var(--sdv-border, #334155);">
                                <i class="fas fa-sync-alt"></i> Refresh QR Code
                            </button>
                            <span style="font-size:11px;color: var(--sdv-text-muted, #64748b);">
                                <i class="fas fa-lock"></i> Encrypted HMAC Token
                            </span>
                        </div>
                    </div>

                    <!-- VIEW 2: PHONE APK DOWNLOAD QR -->
                    <div id="viewDownloadSection" style="display:none;">
                        <p style="color: var(--sdv-text-muted, #94a3b8);font-size:12.5px;margin-bottom:14px;line-height:1.45;">
                            Point your Android phone's standard <strong>Camera app</strong> at this QR code to download the <strong>Sahdev Live Support APK</strong> directly to your phone:
                        </p>

                        <div class="sdv-qr-box">
                            <div class="sdv-qr-target">
                                <img id="sdvDownloadQrImg"
                                     data-qr="<?php echo htmlspecialchars($directApkDownloadUrl, ENT_QUOTES, 'UTF-8'); ?>"
                                     alt="Download APK QR Code" />
                            </div>
                            <div style="margin-top:14px;text-align:center;">
                                <span class="sdv-badge-pill sdv-badge-emerald" style="font-size:11px;">
                                    <i class="fas fa-download"></i> Direct APK Installer Link
                                </span>
                            </div>
                        </div>

                        <div style="margin-top:16px;background: var(--sdv-bg-surface, #1e293b);border-radius:10px;padding:12px 14px;border: 1px solid var(--sdv-border, #334155);">
                            <div style="font-size:11.5px;font-weight:700;color: var(--sdv-text-muted, #94a3b8);margin-bottom:6px;">DIRECT DOWNLOAD LINK:</div>
                            <div style="display:flex;gap:6px;align-items:center;">
                                <input type="text" id="sdvDirectApkLinkInput" readonly
                                       value="<?php echo htmlspecialchars($directApkDownloadUrl); ?>"
                                       style="background: var(--sdv-bg-nested, #0f172a);border: 1px solid var(--sdv-border, #334155);color: #a5b4fc;font-family:monospace;font-size:11.5px;border-radius:6px;padding:6px 10px;flex:1;" />
                                <button type="button" class="btn btn-default btn-sm" onclick="copyToClipboard('sdvDirectApkLinkInput', this)" style="background: #334155;color: #fff;border: none;">
                                    <i class="far fa-copy"></i> Copy
                                </button>
                            </div>
                        </div>
                    </div>

                </div>

                <!-- ── COLUMN 2: ANDROID CENTER & CONNECTED DEVICES ───────────── -->
                <div>

                    <!-- Card 1: Setup Walkthrough -->
                    <div class="sdv-panel-card">
                        <div class="sdv-panel-title">
                            <div style="display:flex;align-items:center;gap:10px;">
                                <i class="fab fa-android text-success" style="font-size:20px;"></i>
                                <span>Sahdev Live Support for Android</span>
                            </div>
                            <span class="sdv-badge-pill sdv-badge-emerald">v4.0.0 Production</span>
                        </div>

                        <div class="sdv-steps-row">
                            <div class="sdv-step-box">
                                <div class="sdv-step-num">1</div>
                                <div class="sdv-step-title">Install APK</div>
                                <p class="sdv-step-desc">
                                    Download <a href="<?php echo $moduleDownloadUrl; ?>" style="font-weight:700;color: #0284c7;">app-release.apk</a>. If Android prompts, tap <em>Settings &rarr; Allow from this source</em> to complete installation.
                                </p>
                            </div>

                            <div class="sdv-step-box">
                                <div class="sdv-step-num">2</div>
                                <div class="sdv-step-title">Launch App</div>
                                <p class="sdv-step-desc">
                                    Open the app on your phone. You can either enter your WHMCS URL & credentials or tap <strong>Scan Desktop QR Code</strong>.
                                </p>
                            </div>

                            <div class="sdv-step-box">
                                <div class="sdv-step-num">3</div>
                                <div class="sdv-step-title">Scan & Connect</div>
                                <p class="sdv-step-desc">
                                    Point the phone camera at the QR terminal on the left. The app exchanges the encrypted token and logs you in immediately!
                                </p>
                            </div>
                        </div>

                        <!-- Highlights -->
                        <div style="border-top: 1px solid #f1f5f9;padding-top:14px;">
                            <div style="font-size:12px;font-weight:700;color: var(--sdv-text-muted, #64748b);text-transform:uppercase;letter-spacing:0.3px;margin-bottom:8px;">
                                Key Mobile Features:
                            </div>
                            <div class="sdv-feature-chips">
                                <div class="sdv-feature-chip"><i class="fas fa-eye text-primary"></i> Live Keystroke Sneak-Peek</div>
                                <div class="sdv-feature-chip"><i class="fas fa-bell text-warning"></i> Foreground Summon Chimes</div>
                                <div class="sdv-feature-chip"><i class="fas fa-hand-paper text-danger"></i> 1-Tap Takeover Toggle</div>
                                <div class="sdv-feature-chip"><i class="fas fa-robot text-info"></i> AI Co-Pilot Response Suggestions</div>
                                <div class="sdv-feature-chip"><i class="fas fa-address-card text-success"></i> Client 360&deg; Drawer</div>
                                <div class="sdv-feature-chip"><i class="fas fa-bolt text-warning"></i> Canned Macro Fast-Replies</div>
                            </div>
                        </div>
                    </div>

                    <!-- Card 2: Authorized & Paired Devices -->
                    <div class="sdv-panel-card">
                        <div class="sdv-panel-title">
                            <div style="display:flex;align-items:center;gap:10px;">
                                <i class="fas fa-shield-alt text-primary"></i>
                                <span>Authorized Mobile Devices</span>
                            </div>
                            <span class="badge" style="background: var(--sdv-bg-nested, #f1f5f9);color: var(--sdv-text-muted, #475569);font-weight:700;font-size:12px;">
                                <?php echo count($pairedDevices); ?> Registered
                            </span>
                        </div>

                        <?php if (empty($pairedDevices)): ?>
                            <div style="text-align:center;padding:36px 20px;color: var(--sdv-text-muted, #94a3b8);">
                                <div style="width:64px;height:64px;border-radius:50%;background: var(--sdv-bg-nested, #f1f5f9);display:inline-flex;align-items:center;justify-content:center;font-size:28px;color: var(--sdv-text-secondary, #cbd5e1);margin-bottom:12px;">
                                    <i class="fas fa-mobile-alt"></i>
                                </div>
                                <h4 style="margin:0 0 6px 0;font-weight:700;color: var(--sdv-text-secondary, #334155);">No Mobile Devices Connected Yet</h4>
                                <p style="margin:0;font-size:13px;max-width:400px;margin:0 auto;line-height:1.45;">
                                    Scan the QR code on the left from your Android smartphone to pair your first support device.
                                </p>
                            </div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="sdv-table">
                                    <thead>
                                        <tr>
                                            <th>Device</th>
                                            <th>Staff Member</th>
                                            <th>Last IP</th>
                                            <th>Connected</th>
                                            <th>Status</th>
                                            <th style="text-align:right;">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($pairedDevices as $d): ?>
                                            <?php
                                            $isActive = empty($d['is_revoked']);
                                            $lastActive = 'Never';
                                            if (!empty($d['last_active_at'])) {
                                                try {
                                                    $lastActive = \Carbon\Carbon::parse($d['last_active_at'])->diffForHumans();
                                                } catch (\Throwable $e) {
                                                    $lastActive = (string)$d['last_active_at'];
                                                }
                                            }
                                            $createdDate = !empty($d['created_at']) ? date('M j, Y', strtotime($d['created_at'])) : '—';
                                            ?>
                                            <tr>
                                                <td>
                                                    <div style="display:flex;align-items:center;gap:10px;">
                                                        <div style="width:32px;height:32px;border-radius:8px;background:<?php echo $isActive ? '#e0f2fe' : '#f1f5f9'; ?>;color:<?php echo $isActive ? '#0284c7' : '#94a3b8'; ?>;display:flex;align-items:center;justify-content:center;font-size:15px;">
                                                            <i class="fas fa-mobile-alt"></i>
                                                        </div>
                                                        <div>
                                                            <div style="font-weight:700;color: var(--sdv-text-primary, #0f172a);"><?php echo htmlspecialchars($d['device_name']); ?></div>
                                                            <div style="font-size:11px;color: var(--sdv-text-muted, #64748b);">Last active: <?php echo htmlspecialchars($lastActive); ?></div>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td>
                                                    <span style="font-weight:600;color: var(--sdv-text-secondary, #334155);"><?php echo htmlspecialchars($d['admin_name']); ?></span>
                                                </td>
                                                <td>
                                                    <code style="font-size:11.5px;color: var(--sdv-text-muted, #475569);background: var(--sdv-bg-nested, #f8fafc);padding:2px 6px;border-radius:4px;border: 1px solid var(--sdv-border, #e2e8f0);"><?php echo htmlspecialchars($d['last_ip']); ?></code>
                                                </td>
                                                <td style="color: var(--sdv-text-muted, #64748b);font-size:12px;">
                                                    <?php echo htmlspecialchars($createdDate); ?>
                                                </td>
                                                <td>
                                                    <?php if ($isActive): ?>
                                                        <span class="label label-success" style="font-weight:600;padding:3px 8px;border-radius:10px;">
                                                            <i class="fas fa-check-circle"></i> Active
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="label label-default" style="font-weight:600;padding:3px 8px;border-radius:10px;">
                                                            <i class="fas fa-ban"></i> Revoked
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                                <td style="text-align:right;">
                                                    <?php if ($isActive): ?>
                                                        <form method="post" action="<?php echo $moduleLink . '&action=mobile_app'; ?>" style="display:inline;" onsubmit="return confirm('Are you sure you want to disconnect this device? It will be immediately logged out of Sahdev Live Support.');">
                                                            <?php echo $csrfToken; ?>
                                                            <input type="hidden" name="action" value="revoke_device" />
                                                            <input type="hidden" name="token_id" value="<?php echo $d['id']; ?>" />
                                                            <button type="submit" class="btn btn-default btn-xs" title="Revoke Device Access" style="color: #dc2626;border-color: #fca5a5;">
                                                                <i class="fas fa-unlink"></i> Disconnect
                                                            </button>
                                                        </form>
                                                    <?php else: ?>
                                                        <span class="text-muted" style="font-size:11px;">Disconnected</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>

                </div>

            </div>

        </div>

        <!-- ── DEDICATED SCRIPT ENGINE ────────────────────────────────────────── -->
        <script><?php echo file_get_contents(dirname(__DIR__) . '/ui/qrcode.js'); ?></script>
        <script>
        // QR codes are drawn locally so the live pairing code never reaches a third party.
        document.querySelectorAll('#sdvPairQrImg[data-qr], #sdvDownloadQrImg[data-qr]').forEach(function(img) {
            if (img.getAttribute('data-qr')) img.src = SahdevQR.toDataURL(img.getAttribute('data-qr'), 250);
        });
        </script>
        <script>
        (function() {
            var AJAX_URL = '<?php echo $ajaxEndpoint; ?>';
            var activeTokenId = <?php echo $initialTokenId; ?>;
            var countdownTotal = 600;
            var countdownRemaining = 600;
            var timerInterval = null;
            var statusPollInterval = null;
            var isPairSuccess = false;

            // Start countdown & status polling immediately
            startTimer();
            startStatusPoll();

            function startTimer() {
                clearInterval(timerInterval);
                var timerText = document.getElementById('sdvTimerText');
                var timerBar = document.getElementById('sdvTimerBar');

                timerInterval = setInterval(function() {
                    if (isPairSuccess) return;
                    countdownRemaining--;
                    if (countdownRemaining <= 0) {
                        clearInterval(timerInterval);
                        clearInterval(statusPollInterval);
                        if (timerText) {
                            timerText.innerText = 'EXPIRED';
                            timerText.style.color = '#ef4444';
                        }
                        if (timerBar) timerBar.style.width = '0%';
                        var badge = document.getElementById('sdvPairingStatusBadge');
                        if (badge) {
                            badge.className = 'sdv-badge-pill sdv-badge-slate';
                            badge.innerHTML = '<span class="text-danger"><i class="fas fa-times-circle"></i> Token expired. Click Refresh.</span>';
                        }
                        return;
                    }

                    var mins = Math.floor(countdownRemaining / 60);
                    var secs = countdownRemaining % 60;
                    var formatted = (mins < 10 ? '0' : '') + mins + ':' + (secs < 10 ? '0' : '') + secs;
                    if (timerText) timerText.innerText = formatted;

                    var pct = (countdownRemaining / countdownTotal) * 100;
                    if (timerBar) timerBar.style.width = pct + '%';
                }, 1000);
            }

            function startStatusPoll() {
                clearInterval(statusPollInterval);
                if (!activeTokenId || isPairSuccess) return;

                statusPollInterval = setInterval(function() {
                    if (isPairSuccess) {
                        clearInterval(statusPollInterval);
                        return;
                    }

                    fetch(AJAX_URL + '&action=mobile_qr_status&token_id=' + activeTokenId, { credentials: 'same-origin' })
                        .then(function(r) { return r.json(); })
                        .then(function(res) {
                            if (res && res.status === 'paired') {
                                handlePairSuccess(res);
                            } else if (res && res.status === 'expired') {
                                clearInterval(statusPollInterval);
                            }
                        })
                        .catch(function(e) {
                            // Non-fatal poll failure
                        });
                }, 2500);
            }

            function handlePairSuccess(data) {
                isPairSuccess = true;
                clearInterval(statusPollInterval);
                clearInterval(timerInterval);

                // Play celebration audio chime via Web Audio API (zero external asset needed)
                playCelebrationChime();

                // Swap QR card into celebratory overlay
                var qrBox = document.querySelector('.sdv-qr-box');
                var overlay = document.getElementById('sdvPairedCelebration');
                var details = document.getElementById('sdvPairedDetails');

                if (details) {
                    var devName = data.device_name || 'Android Staff Phone';
                    var ip = data.last_ip || 'Unknown IP';
                    details.innerHTML = 'Successfully connected to <strong>' + escapeHtml(devName) + '</strong> (' + escapeHtml(ip) + '). Staff member can now chat live on mobile.';
                }

                if (qrBox) qrBox.style.display = 'none';
                if (overlay) overlay.style.display = 'flex';
            }

            function playCelebrationChime() {
                try {
                    var AudioContext = window.AudioContext || window.webkitAudioContext;
                    if (!AudioContext) return;
                    var ctx = new AudioContext();
                    var now = ctx.currentTime;

                    var notes = [523.25, 659.25, 783.99, 1046.50]; // C5, E5, G5, C6 arpeggio
                    notes.forEach(function(freq, i) {
                        var osc = ctx.createOscillator();
                        var gain = ctx.createGain();
                        osc.type = 'sine';
                        osc.frequency.setValueAtTime(freq, now + (i * 0.1));

                        gain.gain.setValueAtTime(0.2, now + (i * 0.1));
                        gain.gain.exponentialRampToValueAtTime(0.001, now + (i * 0.1) + 0.35);

                        osc.connect(gain);
                        gain.connect(ctx.destination);

                        osc.start(now + (i * 0.1));
                        osc.stop(now + (i * 0.1) + 0.4);
                    });
                } catch(e) {
                    // Audio context blocked or unsupported
                }
            }

            window.refreshQrCode = function() {
                var btn = document.getElementById('sdvRefreshQrBtn');
                var originalHtml = btn ? btn.innerHTML : '';
                if (btn) btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Refreshing...';

                fetch(AJAX_URL + '&action=mobile_qr_generate', { method: 'POST', credentials: 'same-origin' })
                    .then(function(r) { return r.json(); })
                    .then(function(res) {
                        if (btn) btn.innerHTML = originalHtml;
                        if (res && res.status === 'success') {
                            activeTokenId = res.token_id;
                            countdownRemaining = res.expires_in_secs || 600;
                            countdownTotal = countdownRemaining;
                            isPairSuccess = false;

                            var pairImg = document.getElementById('sdvPairQrImg');
                            if (pairImg) {
                                pairImg.src = SahdevQR.toDataURL(res.pairing_payload, 250);
                            }

                            var manualInput = document.getElementById('sdvManualCodeInput');
                            if (manualInput) manualInput.value = res.pairing_code;

                            var timerText = document.getElementById('sdvTimerText');
                            if (timerText) {
                                timerText.style.color = '#f59e0b';
                                timerText.innerText = '10:00';
                            }

                            var badge = document.getElementById('sdvPairingStatusBadge');
                            if (badge) {
                                badge.className = 'sdv-badge-pill sdv-badge-slate';
                                badge.innerHTML = '<i class="fas fa-circle-notch fa-spin text-primary"></i> Listening for scan...';
                            }

                            resetQrTerminal();
                            startTimer();
                            startStatusPoll();
                        } else {
                            alert('Failed to generate new pairing code: ' + (res.message || 'Unknown error'));
                        }
                    })
                    .catch(function(e) {
                        if (btn) btn.innerHTML = originalHtml;
                        alert('Error connecting to backend.');
                    });
            };

            window.resetQrTerminal = function() {
                var qrBox = document.querySelector('.sdv-qr-box');
                var overlay = document.getElementById('sdvPairedCelebration');
                if (qrBox) qrBox.style.display = 'flex';
                if (overlay) overlay.style.display = 'none';
            };

            window.switchQrTab = function(mode) {
                var tabPair = document.getElementById('tabPairBtn');
                var tabDown = document.getElementById('tabDownloadBtn');
                var viewPair = document.getElementById('viewPairSection');
                var viewDown = document.getElementById('viewDownloadSection');

                if (mode === 'pair') {
                    if (tabPair) tabPair.classList.add('active');
                    if (tabDown) tabDown.classList.remove('active');
                    if (viewPair) viewPair.style.display = 'block';
                    if (viewDown) viewDown.style.display = 'none';
                } else {
                    if (tabPair) tabPair.classList.remove('active');
                    if (tabDown) tabDown.classList.add('active');
                    if (viewPair) viewPair.style.display = 'none';
                    if (viewDown) viewDown.style.display = 'block';
                }
            };

            window.copyToClipboard = function(inputId, btn) {
                var el = document.getElementById(inputId);
                if (!el) return;
                el.select();
                el.setSelectionRange(0, 99999);
                try {
                    document.execCommand('copy');
                    var orig = btn.innerHTML;
                    btn.innerHTML = '<i class="fas fa-check text-success"></i> Copied!';
                    setTimeout(function() { btn.innerHTML = orig; }, 2000);
                } catch(e) {
                    alert('Copied: ' + el.value);
                }
            };

            function escapeHtml(str) {
                return String(str)
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;');
            }
        })();
        </script>
        <?php
        return ob_get_clean();
    }

    /**
     * MetricsCube-Style Organization Intelligence & AI Pattern Engine.
     */
    public function organization_intelligence()
    {
        $adminId = (int) ($_SESSION['adminid'] ?? 0);
        require_once dirname(__DIR__) . '/lib/PermissionService.php';
        require_once dirname(__DIR__) . '/lib/MetricsIntelligenceService.php';
        require_once dirname(__DIR__) . '/lib/SchemaManager.php';
        \SahdevCloud\Lib\SchemaManager::ensureAll();

        if (!\SahdevCloud\Lib\PermissionService::hasPermission($adminId, \SahdevCloud\Lib\PermissionService::PERM_METRICS_VIEW)) {
            return $this->getNavigationMarkup('organization_intelligence') . '<div class="sahdev-page-container"><div class="alert alert-danger">Access Denied: Missing permissions for Organization Intelligence.</div></div>';
        }

        $forceRecalc = (isset($_POST['recalculate']) && $_SERVER['REQUEST_METHOD'] === 'POST');
        if ($forceRecalc) {
            check_token('WHMCS.admin.default');
        }

        $snapshot = \SahdevCloud\Lib\MetricsIntelligenceService::getMetricsSnapshot($forceRecalc);

        $fin = $snapshot['financial'];
        $cli = $snapshot['clients'];
        $gw  = $snapshot['gateways'];
        $sup = $snapshot['support'];
        $anomalies = $snapshot['anomalies'];
        $mrrTrend = $snapshot['mrr_trend'];
        $debt = $snapshot['aging_debt'];
        $topProducts = $snapshot['top_products'];

        $csrfToken = generate_token('form');
        $actionUrl = htmlspecialchars($this->moduleVars['modulelink']) . '&action=organization_intelligence';

        ob_start();
        ?>
        <script src="https://cdn.jsdelivr.net/npm/chart.js@3.9.1/dist/chart.min.js"></script>
        <style>
            .metric-stat-card {
                background: var(--sdv-bg-surface, #fff);
                border: 1px solid var(--sdv-border, #e2e8f0);
                border-radius: 10px;
                padding: 18px 20px;
                box-shadow: 0 2px 5px rgba(0,0,0,0.02);
                transition: transform 0.15s;
                position: relative;
                overflow: hidden;
            }
            .metric-stat-card:hover {
                transform: translateY(-2px);
                box-shadow: 0 6px 15px rgba(0,0,0,0.05);
            }
            .metric-label {
                font-size: 11.5px;
                text-transform: uppercase;
                letter-spacing: 0.5px;
                color: var(--sdv-text-muted, #718096);
                font-weight: 700;
                margin-bottom: 6px;
            }
            .metric-val {
                font-size: 26px;
                font-weight: 800;
                color: var(--sdv-text-primary, #1a202c);
                line-height: 1.1;
            }
            .metric-sub {
                font-size: 12px;
                color: var(--sdv-text-muted, #a0aec0);
                margin-top: 6px;
            }
            .anomaly-card {
                background: var(--sdv-bg-surface, #fff);
                border-radius: 8px;
                padding: 16px;
                margin-bottom: 12px;
                display: flex;
                align-items: flex-start;
                gap: 14px;
                box-shadow: 0 1px 4px rgba(0,0,0,0.03);
            }
            .anomaly-card.critical { border-left: 4px solid #e53e3e; }
            .anomaly-card.warning { border-left: 4px solid #dd6b20; }
            .anomaly-card.info { border-left: 4px solid #3182ce; }
        </style>

        <?php echo $this->getNavigationMarkup('organization_intelligence'); ?>
        <div class="sahdev-page-container">

            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px;">
                <div>
                    <h2 style="margin: 0 0 5px;"><i class="fas fa-chart-pie text-primary"></i> Organization Intelligence Hub</h2>
                    <p class="text-muted" style="margin: 0;">MetricsCube-style native WHMCS analytics, MRR engine, churn forecasting, and AI pattern detection.</p>
                </div>
                <div>
                    <form method="post" action="<?php echo $actionUrl; ?>" style="display: inline;">
                        <?php echo $csrfToken; ?>
                        <input type="hidden" name="recalculate" value="1">
                        <button type="submit" class="btn btn-default"><i class="fas fa-sync"></i> Refresh Live Metrics</button>
                    </form>
                    <a href="addonmodules.php?module=sahdevcloud&action=admin_copilot" class="btn btn-primary" style="margin-left: 8px;">
                        <i class="fas fa-terminal"></i> Open Copilot Ops
                    </a>
                </div>
            </div>

            <!-- ROW 1: PRIMARY FINANCIAL STAT CARDS -->
            <div class="row" style="margin-bottom: 20px;">
                <div class="col-md-3">
                    <div class="metric-stat-card" style="border-top: 3px solid #0d6efd;">
                        <div class="metric-label">Monthly Recurring Revenue</div>
                        <div class="metric-val">$<?php echo number_format($fin['mrr'], 2); ?></div>
                        <div class="metric-sub"><i class="fas fa-calendar-alt"></i> ARR: $<?php echo number_format($fin['arr'], 2); ?></div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="metric-stat-card" style="border-top: 3px solid #198754;">
                        <div class="metric-label">This Month Paid Income</div>
                        <div class="metric-val">$<?php echo number_format($fin['this_month_paid'], 2); ?></div>
                        <div class="metric-sub">
                            <?php if ($fin['growth_percentage'] >= 0): ?>
                                <span class="text-success"><i class="fas fa-arrow-up"></i> +<?php echo $fin['growth_percentage']; ?>%</span> vs last month
                            <?php else: ?>
                                <span class="text-danger"><i class="fas fa-arrow-down"></i> <?php echo $fin['growth_percentage']; ?>%</span> vs last month
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="metric-stat-card" style="border-top: 3px solid #e53e3e;">
                        <div class="metric-label">Unpaid / Overdue Debt</div>
                        <div class="metric-val">$<?php echo number_format($fin['unpaid_amount'], 2); ?></div>
                        <div class="metric-sub"><i class="fas fa-file-invoice"></i> <?php echo $fin['unpaid_count']; ?> open invoices</div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="metric-stat-card" style="border-top: 3px solid #805ad5;">
                        <div class="metric-label">Customer Lifetime Value (LTV)</div>
                        <div class="metric-val">$<?php echo number_format($cli['ltv'], 2); ?></div>
                        <div class="metric-sub"><i class="fas fa-user-tag"></i> ARPU: $<?php echo number_format($cli['arpu'], 2); ?>/mo</div>
                    </div>
                </div>
            </div>

            <!-- ROW 2: CLIENTS, CHURN, GATEWAYS, SUPPORT -->
            <div class="row" style="margin-bottom: 25px;">
                <div class="col-md-3">
                    <div class="metric-stat-card">
                        <div class="metric-label">Active Clients & Services</div>
                        <div class="metric-val"><?php echo number_format($cli['active_clients']); ?></div>
                        <div class="metric-sub"><?php echo number_format($cli['new_clients_month']); ?> new this month</div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="metric-stat-card">
                        <div class="metric-label">Service Churn Rate</div>
                        <div class="metric-val"><?php echo $cli['churn_rate_pct']; ?>%</div>
                        <div class="metric-sub"><?php echo $cli['cancellations_month']; ?> cancellations this month</div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="metric-stat-card">
                        <div class="metric-label">Gateway Success Rate</div>
                        <div class="metric-val"><?php echo $gw['overall_rate']; ?>%</div>
                        <div class="metric-sub"><?php echo $gw['failed_trans']; ?> failed transactions (30d)</div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="metric-stat-card">
                        <div class="metric-label">Average Support FRT</div>
                        <div class="metric-val"><?php echo $sup['avg_frt_hours']; ?> hrs</div>
                        <div class="metric-sub"><?php echo $sup['open_tickets']; ?> tickets currently open</div>
                    </div>
                </div>
            </div>

            <!-- AI EXECUTIVE BRIEFING & ANOMALY CARDS -->
            <div class="panel panel-default" style="border-radius: 8px; margin-bottom: 25px; box-shadow: 0 1px 3px rgba(0,0,0,0.03);">
                <div class="panel-heading" style="background: var(--sdv-bg-surface, #fff); padding: 16px 20px; display: flex; justify-content: space-between; align-items: center;">
                    <div>
                        <strong style="font-size: 15px;"><i class="fas fa-brain text-primary"></i> AI Executive Briefing: Patterns & Bottlenecks</strong>
                        <p class="text-muted" style="margin: 2px 0 0; font-size: 12px;">Autonomous detection of revenue leaks, gateway failures, and customer pain points.</p>
                    </div>
                    <span class="label label-default"><?php echo count($anomalies); ?> Active Alerts</span>
                </div>
                <div class="panel-body" style="padding: 20px;">
                    <?php if (empty($anomalies)): ?>
                        <div class="alert alert-success" style="margin: 0;">
                            <i class="fas fa-check-circle"></i> <strong>All Systems Healthy!</strong> No significant revenue leakages, payment gateway spikes, or SLA anomalies detected.
                        </div>
                    <?php else: ?>
                        <?php foreach ($anomalies as $ano): ?>
                            <div class="anomaly-card <?php echo htmlspecialchars($ano->severity); ?>">
                                <div>
                                    <?php if ($ano->severity === 'critical'): ?>
                                        <i class="fas fa-exclamation-triangle text-danger" style="font-size: 20px;"></i>
                                    <?php elseif ($ano->severity === 'warning'): ?>
                                        <i class="fas fa-exclamation-circle text-warning" style="font-size: 20px;"></i>
                                    <?php else: ?>
                                        <i class="fas fa-info-circle text-info" style="font-size: 20px;"></i>
                                    <?php endif; ?>
                                </div>
                                <div style="flex: 1;">
                                    <strong style="font-size: 14px; color: var(--sdv-text-primary, #2d3748); display: block; margin-bottom: 3px;">
                                        <?php echo \SahdevCloud\Lib\DisplayText::label($ano->title); ?>
                                    </strong>
                                    <p style="font-size: 13px; color: var(--sdv-text-muted, #718096); margin-bottom: 8px;">
                                        <?php echo htmlspecialchars($ano->description); ?>
                                    </p>
                                    <a href="addonmodules.php?module=sahdevcloud&action=admin_copilot" class="btn btn-xs btn-default">
                                        <i class="fas fa-terminal"></i> Ask Copilot to Resolve
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- CHARTS ROW -->
            <div class="row">
                <!-- MRR 6-Month Trend -->
                <div class="col-md-6">
                    <div class="panel panel-default" style="border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.03);">
                        <div class="panel-heading" style="background: var(--sdv-bg-surface, #fff); padding: 14px 20px;">
                            <strong><i class="fas fa-chart-line text-primary"></i> 6-Month MRR Growth Trend</strong>
                        </div>
                        <div class="panel-body" style="padding: 20px;">
                            <canvas id="mrrChart" height="160"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Aging Debt Buckets -->
                <div class="col-md-6">
                    <div class="panel panel-default" style="border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.03);">
                        <div class="panel-heading" style="background: var(--sdv-bg-surface, #fff); padding: 14px 20px;">
                            <strong><i class="fas fa-hourglass-half text-danger"></i> Aging Overdue Debt Breakdown ($)</strong>
                        </div>
                        <div class="panel-body" style="padding: 20px;">
                            <canvas id="debtChart" height="160"></canvas>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ROW 3: TOP RECURRING PRODUCTS & GATEWAYS -->
            <div class="row">
                <div class="col-md-6">
                    <div class="panel panel-default" style="border-radius: 8px;">
                        <div class="panel-heading" style="background: var(--sdv-bg-surface, #fff); padding: 14px 20px;">
                            <strong><i class="fas fa-server text-info"></i> Top Hosting Products by Revenue</strong>
                        </div>
                        <table class="table table-striped" style="margin-bottom: 0;">
                            <thead>
                                <tr>
                                    <th>Package Name</th>
                                    <th>Active Subscriptions</th>
                                    <th style="text-align: right;">Total Revenue</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($topProducts)): ?>
                                    <tr><td colspan="3" class="text-center text-muted">No active hosting packages found.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($topProducts as $tp): ?>
                                        <tr>
                                            <td><strong><?php echo \SahdevCloud\Lib\DisplayText::label($tp->name); ?></strong></td>
                                            <td><?php echo number_format($tp->accounts); ?></td>
                                            <td style="text-align: right; font-weight: 700; color: #2b6cb0;">$<?php echo number_format((float)$tp->revenue, 2); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="col-md-6">
                    <div class="panel panel-default" style="border-radius: 8px;">
                        <div class="panel-heading" style="background: var(--sdv-bg-surface, #fff); padding: 14px 20px;">
                            <strong><i class="fas fa-credit-card text-success"></i> Payment Gateway Health (30 Days)</strong>
                        </div>
                        <table class="table table-striped" style="margin-bottom: 0;">
                            <thead>
                                <tr>
                                    <th>Gateway</th>
                                    <th>Total Transactions</th>
                                    <th>Failures</th>
                                    <th style="text-align: right;">Success Rate</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($gw['gateways'])): ?>
                                    <tr><td colspan="4" class="text-center text-muted">No gateway transactions recorded in the past 30 days.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($gw['gateways'] as $gName => $gStats): ?>
                                        <tr>
                                            <td><strong><?php echo htmlspecialchars(ucfirst($gName)); ?></strong></td>
                                            <td><?php echo number_format($gStats['total']); ?></td>
                                            <td><span class="text-danger"><?php echo number_format($gStats['failures']); ?></span></td>
                                            <td style="text-align: right;">
                                                <span class="label <?php echo ($gStats['success_rate'] >= 85) ? 'label-success' : 'label-danger'; ?>">
                                                    <?php echo $gStats['success_rate']; ?>%
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </div>

        <script>
        document.addEventListener('DOMContentLoaded', function() {
            // MRR Line Chart
            const mrrCtx = document.getElementById('mrrChart').getContext('2d');
            new Chart(mrrCtx, {
                type: 'line',
                data: {
                    labels: <?php echo json_encode($mrrTrend['labels']); ?>,
                    datasets: [{
                        label: 'MRR ($)',
                        data: <?php echo json_encode($mrrTrend['values']); ?>,
                        borderColor: '#0d6efd',
                        backgroundColor: 'rgba(13, 110, 253, 0.08)',
                        fill: true,
                        tension: 0.35,
                        pointRadius: 4,
                    }]
                },
                options: {
                    responsive: true,
                    plugins: { legend: { display: false } },
                    scales: { y: { beginAtZero: false } }
                }
            });

            // Aging Debt Bar Chart
            const debtCtx = document.getElementById('debtChart').getContext('2d');
            new Chart(debtCtx, {
                type: 'bar',
                data: {
                    labels: ['1-30 Days', '31-60 Days', '61-90 Days', '90+ Days'],
                    datasets: [{
                        label: 'Overdue ($)',
                        data: [
                            <?php echo $debt['1_to_30_days']; ?>,
                            <?php echo $debt['31_to_60_days']; ?>,
                            <?php echo $debt['61_to_90_days']; ?>,
                            <?php echo $debt['90_plus_days']; ?>
                        ],
                        backgroundColor: ['#4299e1', '#ed8936', '#f56565', '#9b2c2c'],
                        borderRadius: 6,
                    }]
                },
                options: {
                    responsive: true,
                    plugins: { legend: { display: false } }
                }
            });
        });
        </script>
        <?php
        return ob_get_clean();
    }

    /**
     * Help, FAQ, Changelog, Knowledge Base & Glossary Hub
     *
     * @return string
     */
    public function help(): string
    {
        $navMarkup = $this->getNavigationMarkup('help');
        $moduleLink = htmlspecialchars($this->moduleVars['modulelink']);

        $allowedTabs = ['about', 'changelog', 'kb', 'faq', 'glossary', 'all'];
        $requestedTab = isset($_REQUEST['tab']) ? strtolower(trim($_REQUEST['tab'])) : (isset($_REQUEST['section']) ? strtolower(trim($_REQUEST['section'])) : 'about');
        $activeSubTab = in_array($requestedTab, $allowedTabs, true) ? $requestedTab : 'about';
        $showAll = ($activeSubTab === 'all');

        // System Diagnostics
        $dbStatus = 'Connected';
        $providerCount = 0;
        $fcmDeviceCount = 0;
        try {
            $providerCount = Capsule::table('tblsahdevcli_providers')->where('is_active', 1)->count();
            $fcmDeviceCount = Capsule::table('tblsahdevcli_mobile_fcm_tokens')->count();
        } catch (\Throwable $e) {}

        $phpVersion = phpversion();
        $whmcsVersion = '8.x';
        if (defined('WHMCS_VERSION')) {
            $whmcsVersion = constant('WHMCS_VERSION');
        } elseif (class_exists('WHMCS\Config\Application') && method_exists('WHMCS\Config\Application', 'getVersion')) {
            $whmcsVersion = \WHMCS\Config\Application::getVersion();
        } elseif (class_exists('App') && method_exists('App', 'getVersion')) {
            $whmcsVersion = \App::getVersion();
        }

        ob_start();
        ?>
        <?php echo $navMarkup; ?>

        <script>
        window.switchHelpTab = function(tabKey, btn) {
            if (tabKey === 'all') {
                document.querySelectorAll('.sahdev-tab-content').forEach(function(el) {
                    el.style.display = 'block';
                });
                document.querySelectorAll('.sahdev-help-tab-btn').forEach(function(el) {
                    el.classList.remove('active');
                });
                var allBtn = document.querySelector('.sahdev-help-tab-btn[data-tab="all"]');
                if (allBtn) allBtn.classList.add('active');
                if (window.history && window.history.replaceState) {
                    window.history.replaceState(null, null, '#all');
                }
                return;
            }

            document.querySelectorAll('.sahdev-tab-content').forEach(function(el) {
                el.style.display = 'none';
            });
            document.querySelectorAll('.sahdev-help-tab-btn').forEach(function(el) {
                el.classList.remove('active');
            });

            var target = document.getElementById('tab-' + tabKey);
            if (target) {
                target.style.display = 'block';
            }

            var targetBtn = btn || document.querySelector('.sahdev-help-tab-btn[data-tab="' + tabKey + '"]');
            if (targetBtn) {
                targetBtn.classList.add('active');
            }

            if (window.history && window.history.replaceState) {
                window.history.replaceState(null, null, '#' + tabKey);
            }
        };

        window.toggleFaq = function(el) {
            var ans = el.nextElementSibling;
            var icon = el.querySelector('i');
            if (!ans) return;
            if (ans.style.display === 'none' || ans.style.display === '') {
                ans.style.display = 'block';
                if (icon) icon.className = 'fas fa-chevron-up';
            } else {
                ans.style.display = 'none';
                if (icon) icon.className = 'fas fa-chevron-down';
            }
        };

        window.expandAllFaqs = function(expand) {
            document.querySelectorAll('.sahdev-faq-item').forEach(function(item) {
                var ans = item.querySelector('.sahdev-faq-answer');
                var icon = item.querySelector('.sahdev-faq-question i');
                if (ans) {
                    ans.style.display = expand ? 'block' : 'none';
                }
                if (icon) {
                    icon.className = expand ? 'fas fa-chevron-up' : 'fas fa-chevron-down';
                }
            });
        };

        document.addEventListener('DOMContentLoaded', function() {
            var hash = window.location.hash ? window.location.hash.substring(1).toLowerCase() : '';
            if (hash && ['about', 'changelog', 'kb', 'faq', 'glossary', 'all'].indexOf(hash) !== -1) {
                window.switchHelpTab(hash);
            }
        });

        window.addEventListener('hashchange', function() {
            var hash = window.location.hash ? window.location.hash.substring(1).toLowerCase() : '';
            if (hash && ['about', 'changelog', 'kb', 'faq', 'glossary', 'all'].indexOf(hash) !== -1) {
                window.switchHelpTab(hash);
            }
        });

        if (typeof jQuery !== 'undefined') {
            jQuery(document).on('click', '.sahdev-help-tab-btn', function(e) {
                e.preventDefault();
                var tab = jQuery(this).data('tab');
                if (tab) window.switchHelpTab(tab, this);
            });
        }
        </script>

        <style>
            .sahdev-help-container {
                max-width: 1200px;
                margin: 0 auto 50px auto;
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Inter", sans-serif;
            }
            .sahdev-help-hero {
                background: linear-gradient(135deg, #090d16 0%, var(--sdv-bg-nested, #0f172a) 100%);
                border: 1px solid #1e293b;
                border-radius: 16px;
                padding: 32px 28px;
                color: var(--sdv-text-primary, #f8fafc);
                margin-bottom: 24px;
                display: flex;
                align-items: center;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: 20px;
                box-shadow: 0 10px 30px -5px rgba(15, 23, 42, 0.4);
                position: relative;
                overflow: hidden;
            }
            .sahdev-help-hero::after {
                content: '';
                position: absolute;
                top: -50%;
                right: -10%;
                width: 300px;
                height: 300px;
                background: radial-gradient(circle, rgba(45, 212, 191, 0.15) 0%, transparent 70%);
                pointer-events: none;
            }
            .sahdev-help-hero h1 {
                font-size: 26px;
                font-weight: 800;
                margin: 0 0 6px 0;
                color: #ffffff;
                letter-spacing: -0.5px;
            }
            .sahdev-help-hero p {
                font-size: 14px;
                color: var(--sdv-text-muted, #94a3b8);
                margin: 0;
                max-width: 650px;
                line-height: 1.5;
            }
            .sahdev-badge-version {
                display: inline-flex;
                align-items: center;
                gap: 6px;
                background: rgba(45, 212, 191, 0.15);
                border: 1px solid rgba(45, 212, 191, 0.35);
                color: #2dd4bf;
                padding: 4px 12px;
                border-radius: 999px;
                font-size: 12px;
                font-weight: 700;
                margin-bottom: 12px;
                text-transform: uppercase;
                letter-spacing: 0.5px;
            }
            .sahdev-help-tabs {
                border-bottom: 2px solid var(--sdv-border, #e2e8f0);
                margin-bottom: 24px;
                display: flex;
                gap: 8px;
                flex-wrap: wrap;
                align-items: center;
            }
            .sahdev-help-tab-btn {
                padding: 10px 18px;
                font-size: 13px;
                font-weight: 700;
                color: var(--sdv-text-muted, #64748b);
                text-decoration: none !important;
                border-bottom: 3px solid transparent;
                margin-bottom: -2px;
                display: inline-flex;
                align-items: center;
                gap: 8px;
                transition: all 0.2s ease;
                border-radius: 6px 6px 0 0;
                cursor: pointer;
            }
            .sahdev-help-tab-btn:hover {
                color: var(--sdv-text-primary, #0f172a);
                background: var(--sdv-bg-nested, #f8fafc);
            }
            .sahdev-help-tab-btn.active {
                color: #0d9488;
                border-bottom-color: #0d9488;
                background: #f0fdfa;
            }
            .sahdev-help-card {
                background: var(--sdv-bg-surface, #ffffff);
                border: 1px solid var(--sdv-border, #e2e8f0);
                border-radius: 12px;
                padding: 24px;
                margin-bottom: 20px;
                box-shadow: 0 1px 3px rgba(0,0,0,0.05);
            }
            .sahdev-help-card h3 {
                font-size: 17px;
                font-weight: 800;
                color: var(--sdv-text-primary, #0f172a);
                margin: 0 0 14px 0;
                display: flex;
                align-items: center;
                gap: 8px;
            }
            .sahdev-spec-table th {
                background: var(--sdv-bg-nested, #f8fafc);
                font-size: 12px;
                text-transform: uppercase;
                letter-spacing: 0.5px;
                color: var(--sdv-text-muted, #475569);
                font-weight: 700;
                padding: 10px 14px;
                border-bottom: 2px solid var(--sdv-border, #e2e8f0);
            }
            .sahdev-spec-table td {
                padding: 10px 14px;
                font-size: 13px;
                color: var(--sdv-text-primary, #1e293b);
                border-bottom: 1px solid #f1f5f9;
                vertical-align: middle;
            }
            .sahdev-faq-item {
                border: 1px solid var(--sdv-border, #e2e8f0);
                border-radius: 8px;
                margin-bottom: 12px;
                overflow: hidden;
            }
            .sahdev-faq-question {
                padding: 14px 18px;
                background: var(--sdv-bg-nested, #f8fafc);
                font-weight: 700;
                font-size: 14px;
                color: var(--sdv-text-primary, #0f172a);
                cursor: pointer;
                display: flex;
                justify-content: space-between;
                align-items: center;
                user-select: none;
            }
            .sahdev-faq-question:hover {
                background: var(--sdv-bg-nested, #f1f5f9);
            }
            .sahdev-faq-answer {
                padding: 16px 18px;
                background: var(--sdv-bg-surface, #ffffff);
                font-size: 13px;
                line-height: 1.6;
                color: var(--sdv-text-muted, #475569);
                border-top: 1px solid var(--sdv-border, #e2e8f0);
            }
            .sahdev-glossary-grid {
                display: grid;
                grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
                gap: 16px;
            }
            .sahdev-glossary-card {
                border: 1px solid var(--sdv-border, #e2e8f0);
                border-radius: 8px;
                padding: 16px;
                background: var(--sdv-bg-surface, #ffffff);
                transition: transform 0.15s ease, border-color 0.15s ease;
            }
            .sahdev-glossary-card:hover {
                transform: translateY(-2px);
                border-color: #2dd4bf;
                box-shadow: 0 4px 12px rgba(45, 212, 191, 0.15);
            }
            .sahdev-glossary-title {
                font-weight: 800;
                font-size: 15px;
                color: #0f766e;
                margin-bottom: 4px;
                display: flex;
                justify-content: space-between;
                align-items: center;
            }
            .sahdev-glossary-tag {
                font-size: 10px;
                font-weight: 700;
                padding: 2px 6px;
                border-radius: 4px;
                background: #f0fdfa;
                color: #0f766e;
                border: 1px solid #ccfbf1;
            }
            .sahdev-glossary-desc {
                font-size: 12.5px;
                color: var(--sdv-text-muted, #475569);
                line-height: 1.5;
            }
            .sahdev-section-anchor {
                display: flex;
                align-items: center;
                gap: 8px;
                padding: 12px 16px;
                margin: 28px 0 16px 0;
                background: var(--sdv-bg-nested, #f1f5f9);
                border-left: 4px solid #0d9488;
                border-radius: 6px;
                font-weight: 800;
                font-size: 16px;
                color: var(--sdv-text-primary, #0f172a);
            }
        </style>

        <div class="sahdev-help-container">
            <!-- Hero Header with Concept 8 Inline SVG -->
            <div class="sahdev-help-hero">
                <div>
                    <div class="sahdev-badge-version">
                        <i class="fas fa-certificate"></i> Version 4.0.0 Enterprise
                    </div>
                    <h1>Sahdev — AI Ticket Intelligence &amp; Live Support</h1>
                    <p>Documentation, System Specifications, Release History, Knowledge Base, FAQ, and AI Ticketing Glossary for Web Hosting Teams.</p>
                </div>
                <div style="width: 220px; height: 50px; flex-shrink: 0;">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 420 90" width="100%" height="100%">
                      <defs>
                        <linearGradient id="hLatticeGradHelp" x1="0%" y1="0%" x2="100%" y2="100%">
                          <stop offset="0%" stop-color="#2dd4bf"/>
                          <stop offset="50%" stop-color="#06b6d4"/>
                          <stop offset="100%" stop-color="#3b82f6"/>
                        </linearGradient>
                      </defs>
                      <g transform="translate(10, 10) scale(0.14)">
                        <path d="M 330 150 L 250 110 L 170 150 L 170 230 L 250 270 L 330 310 L 330 390 L 250 430 L 170 390" 
                              fill="none" stroke="url(#hLatticeGradHelp)" stroke-width="26" stroke-linecap="round" stroke-linejoin="round"/>
                        <line x1="250" y1="110" x2="250" y2="270" stroke="#2dd4bf" stroke-width="6" stroke-dasharray="8 8" opacity="0.6"/>
                        <line x1="250" y1="270" x2="250" y2="430" stroke="#3b82f6" stroke-width="6" stroke-dasharray="8 8" opacity="0.6"/>
                        <circle cx="250" cy="270" r="22" fill="#ffffff"/>
                        <circle cx="170" cy="150" r="16" fill="#2dd4bf"/>
                        <circle cx="330" cy="150" r="16" fill="#2dd4bf"/>
                        <circle cx="330" cy="390" r="16" fill="#38bdf8"/>
                        <circle cx="170" cy="390" r="16" fill="#3b82f6"/>
                      </g>
                      <text x="96" y="48" font-family="-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Inter', sans-serif" font-size="32" font-weight="800" fill="#ffffff" letter-spacing="1.5">SAHDEV</text>
                      <text x="98" y="70" font-family="-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Inter', sans-serif" font-size="11" font-weight="600" fill="#2dd4bf" letter-spacing="3.5">AI TICKET INTELLIGENCE</text>
                    </svg>
                </div>
            </div>

            <!-- Tab Navigation Bar -->
            <div class="sahdev-help-tabs" role="tablist">
                <a href="javascript:void(0);" role="tab" class="sahdev-help-tab-btn <?php echo ($activeSubTab === 'about' && !$showAll) ? 'active' : ''; ?>" data-tab="about" onclick="switchHelpTab('about', this)">
                    <i class="fas fa-info-circle"></i> About &amp; System Specs
                </a>
                <a href="javascript:void(0);" role="tab" class="sahdev-help-tab-btn <?php echo ($activeSubTab === 'changelog' && !$showAll) ? 'active' : ''; ?>" data-tab="changelog" onclick="switchHelpTab('changelog', this)">
                    <i class="fas fa-history"></i> Release Changelog
                </a>
                <a href="javascript:void(0);" role="tab" class="sahdev-help-tab-btn <?php echo ($activeSubTab === 'kb' && !$showAll) ? 'active' : ''; ?>" data-tab="kb" onclick="switchHelpTab('kb', this)">
                    <i class="fas fa-book-reader"></i> Knowledge Base &amp; Best Practices
                </a>
                <a href="javascript:void(0);" role="tab" class="sahdev-help-tab-btn <?php echo ($activeSubTab === 'faq' && !$showAll) ? 'active' : ''; ?>" data-tab="faq" onclick="switchHelpTab('faq', this)">
                    <i class="fas fa-question-circle"></i> FAQ
                </a>
                <a href="javascript:void(0);" role="tab" class="sahdev-help-tab-btn <?php echo ($activeSubTab === 'glossary' && !$showAll) ? 'active' : ''; ?>" data-tab="glossary" onclick="switchHelpTab('glossary', this)">
                    <i class="fas fa-spell-check"></i> AI Glossary
                </a>
                <a href="javascript:void(0);" role="tab" class="sahdev-help-tab-btn <?php echo $showAll ? 'active' : ''; ?>" data-tab="all" onclick="switchHelpTab('all', this)" style="margin-left: auto; background: #e0f2fe; color: #0369a1; border-color: #bae6fd;">
                    <i class="fas fa-eye"></i> Show All Sections
                </a>
            </div>

            <!-- ── TAB 1: ABOUT & SYSTEM SPECS ────────────────────────── -->
            <div id="tab-about" class="sahdev-tab-content" style="<?php echo ($activeSubTab === 'about' || $showAll) ? 'display:block;' : 'display:none;'; ?>">
                <?php if ($showAll): ?>
                    <div class="sahdev-section-anchor"><i class="fas fa-info-circle text-primary"></i> 1. About &amp; System Specifications</div>
                <?php endif; ?>
                <div class="sahdev-help-card">
                    <h3><i class="fas fa-microchip text-primary"></i> System Diagnostics &amp; Environment</h3>
                    <table class="table sahdev-spec-table" style="margin-bottom: 0;">
                        <thead>
                            <tr>
                                <th>Component</th>
                                <th>Specification / Value</th>
                                <th>Operational Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td><strong>Module Version</strong></td>
                                <td>v4.0.0 (AI Core Engine 2.0)</td>
                                <td><span class="label label-success"><i class="fas fa-check"></i> Production Ready</span></td>
                            </tr>
                            <tr>
                                <td><strong>Developer &amp; Publisher</strong></td>
                                <td>HostingSpell LLP.</td>
                                <td><span class="label label-info">Official Addon</span></td>
                            </tr>
                            <tr>
                                <td><strong>Environment Compatibility</strong></td>
                                <td>PHP <?php echo htmlspecialchars($phpVersion); ?> • WHMCS <?php echo htmlspecialchars($whmcsVersion); ?></td>
                                <td><span class="label label-success"><i class="fas fa-check"></i> Compatible</span></td>
                            </tr>
                            <tr>
                                <td><strong>Database &amp; ORM</strong></td>
                                <td>MySQL / MariaDB via Capsule ORM (Strict Read-Only Isolation)</td>
                                <td><span class="label label-success"><i class="fas fa-shield-alt"></i> Secure</span></td>
                            </tr>
                            <tr>
                                <td><strong>Active AI Providers</strong></td>
                                <td><?php echo $providerCount; ?> Active Gateway(s) configured</td>
                                <td><span class="label label-primary"><i class="fas fa-plug"></i> Connected</span></td>
                            </tr>
                            <tr>
                                <td><strong>Mobile FCM Devices</strong></td>
                                <td><?php echo $fcmDeviceCount; ?> Registered Device(s)</td>
                                <td><span class="label label-success"><i class="fas fa-mobile-alt"></i> Push Active</span></td>
                            </tr>
                            <tr>
                                <td><strong>Brand Identity</strong></td>
                                <td>Concept #8: The Cognitive Cortex Matrix (Neural Lattice)</td>
                                <td><span class="label label-default">Vector SVG &amp; PNG</span></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="sahdev-help-card">
                    <h3><i class="fas fa-shield-alt text-success"></i> Data Privacy &amp; PII Scrubbing Guarantee</h3>
                    <p style="font-size: 13.5px; color: var(--sdv-text-muted, #475569); line-height: 1.6;">
                        Sahdev is engineered strictly for web hosting and enterprise infrastructure providers.
                        All customer communications, support logs, and server outputs pass through the <strong>Sahdev PII Scrubber</strong> before transmission to any LLM endpoint:
                    </p>
                    <ul style="font-size: 13px; color: var(--sdv-text-muted, #475569); line-height: 1.8; margin-left: 20px;">
                        <li><strong>Credit Card Numbers:</strong> Redacted via Luhn-verified pattern matching.</li>
                        <li><strong>Passwords &amp; Auth Tokens:</strong> Password fields, API secrets, and cPanel tokens are stripped.</li>
                        <li><strong>IP Addresses &amp; Phone Numbers:</strong> Anonymized or obfuscated when compliance mode is active.</li>
                        <li><strong>Zero Model Training:</strong> Zero client data is used by Google Gemini, OpenRouter, or external providers for model training.</li>
                    </ul>
                </div>
            </div>

            <!-- ── TAB 2: RELEASE CHANGELOG ──────────────────────────── -->
            <div id="tab-changelog" class="sahdev-tab-content" style="<?php echo ($activeSubTab === 'changelog' || $showAll) ? 'display:block;' : 'display:none;'; ?>">
                <?php if ($showAll): ?>
                    <div class="sahdev-section-anchor"><i class="fas fa-history text-info"></i> 2. Release Changelog &amp; Version History</div>
                <?php endif; ?>
                <div class="sahdev-help-card">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                        <h3 style="margin: 0;"><i class="fas fa-code-branch text-primary"></i> Version 4.0.0</h3>
                        <span class="label label-success">LATEST RELEASE</span>
                    </div>
                    <ul style="font-size: 13px; line-height: 1.8; color: var(--sdv-text-secondary, #334155);">
                        <li><strong>The Cognitive Cortex Matrix:</strong> Complete brand identity overhaul with pixel-perfect vector SVGs, horizontal lockups, and favicon.</li>
                        <li><strong>Client Name in Push Notifications:</strong> Automatically queries <code>tblclients</code> / <code>tbltickets</code> to pass real client and company names in mobile alerts, eliminating generic "Client:" prefixes.</li>
                        <li><strong>Integrated Help &amp; Knowledge Hub:</strong> Comprehensive in-app documentation, searchable FAQ, and AI glossary across both WHMCS and Flutter Mobile.</li>
                        <li><strong>Task-Oriented UI/UX:</strong> Refined ticket panel styling with glowing severity indicators and streamlined 1-click action triggers.</li>
                    </ul>
                </div>

                <div class="sahdev-help-card">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                        <h3 style="margin: 0;"><i class="fas fa-code-branch text-info"></i> Version 3.5.0</h3>
                        <span class="label label-info">MAJOR UPDATE</span>
                    </div>
                    <ul style="font-size: 13px; line-height: 1.8; color: var(--sdv-text-secondary, #334155);">
                        <li><strong>Mobile Live Support Console:</strong> Full-featured Flutter mobile application for staff with real-time visitor chat (Tawk.to style).</li>
                        <li><strong>FCM HTTP v1 Phone Wake:</strong> High-priority push dispatch waking staff phones from deep sleep with loud ringing alarms.</li>
                        <li><strong>Visitor Sneak-Peek:</strong> Live keystroke visibility allowing agents to read customer inquiries as they are typed.</li>
                        <li><strong>Sound Library:</strong> 12 custom alert chimes and alarm audio assets with native player integration.</li>
                    </ul>
                </div>

                <div class="sahdev-help-card">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                        <h3 style="margin: 0;"><i class="fas fa-code-branch text-warning"></i> Version 3.0.0</h3>
                        <span class="label label-warning">AUTOMATION</span>
                    </div>
                    <ul style="font-size: 13px; line-height: 1.8; color: var(--sdv-text-secondary, #334155);">
                        <li><strong>Tools API Integration:</strong> Diagnostic commands (ping, traceroute, DNS resolve, curl) via <code>toolsapi.2hs.in</code>.</li>
                        <li><strong>Server Incident Watch:</strong> Outage detection, server node telemetry, and automated client alerts.</li>
                        <li><strong>Automated Cron Insights:</strong> Background queue triage with WHMCS Tag Cloud auto-tagging.</li>
                    </ul>
                </div>

                <div class="sahdev-help-card">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                        <h3 style="margin: 0;"><i class="fas fa-code-branch text-muted"></i> Version 2.0.0</h3>
                        <span class="label label-default">CORE ENGINE</span>
                    </div>
                    <ul style="font-size: 13px; line-height: 1.8; color: var(--sdv-text-secondary, #334155);">
                        <li><strong>Account Context Enrichment:</strong> Automatically extracts client active services, billing status, domains, and past tickets.</li>
                        <li><strong>PII Scrubber:</strong> Automatic redaction of sensitive credentials.</li>
                        <li><strong>Sentiment &amp; Urgency Scoring:</strong> 1-10 customer emotion index and priority matrix.</li>
                    </ul>
                </div>
            </div>

            <!-- ── TAB 3: KNOWLEDGE BASE & BEST PRACTICES ─────────────── -->
            <div id="tab-kb" class="sahdev-tab-content" style="<?php echo ($activeSubTab === 'kb' || $showAll) ? 'display:block;' : 'display:none;'; ?>">
                <?php if ($showAll): ?>
                    <div class="sahdev-section-anchor"><i class="fas fa-book-reader text-success"></i> 3. Knowledge Base &amp; Best Practices</div>
                <?php endif; ?>
                <div class="sahdev-help-card">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                        <h3 style="margin: 0;"><i class="fas fa-bullseye text-danger"></i> Reply Intents &amp; Directives</h3>
                        <a href="<?php echo htmlspecialchars(\SahdevCloud\Lib\Cloud\BridgePage::cloudUrl('/portal/sahdev/knowledge/intents')); ?>" target="_blank" rel="noopener" class="btn btn-xs btn-default"><i class="fas fa-sliders-h"></i> Manage Intents in Sahdev Cloud</a>
                    </div>
                    <p style="font-size: 13px; color: var(--sdv-text-muted, #475569);">
                        Clicking an <strong>Intent Button</strong> injects a targeted behavioral directive into the AI prompt, drastically improving reply accuracy:
                    </p>
                    <table class="table sahdev-spec-table">
                        <thead>
                            <tr>
                                <th>Intent Button</th>
                                <th>Best Used For</th>
                                <th>AI Directive Behavior</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td><span class="label label-success">Resolved Query</span></td>
                                <td>Issue has been fixed by the engineer</td>
                                <td>Confident closing message, thanks the client, invites them to reopen if recurring, asks no extra questions.</td>
                            </tr>
                            <tr>
                                <td><span class="label label-info">Checking Query</span></td>
                                <td>Issue requires deeper investigation</td>
                                <td>Reassuring update, confirms investigation is in progress, sets realistic expectations without firm commitments.</td>
                            </tr>
                            <tr>
                                <td><span class="label label-warning">Need More Info</span></td>
                                <td>Logs, credentials, or steps missing</td>
                                <td>Polite, bulleted request specifying exactly what screenshots, domains, or logs are required.</td>
                            </tr>
                            <tr>
                                <td><span class="label label-primary">Guide to Solution</span></td>
                                <td>Client self-service issues</td>
                                <td>Clear, numbered step-by-step tutorial guiding the client to fix the issue on their own.</td>
                            </tr>
                            <tr>
                                <td><span class="label label-danger">Abuse Report</span></td>
                                <td>Phishing, malware, DMCA, spam</td>
                                <td>Calm, human, policy-aware response setting next review steps and requesting missing evidence.</td>
                            </tr>
                            <tr>
                                <td><span class="label label-default">Billing Query</span></td>
                                <td>Invoices, renewals, refunds</td>
                                <td>Extracts invoice IDs, payment status, and explains billing policies clearly.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="sahdev-help-card">
                    <h3><i class="fas fa-tachometer-alt text-primary"></i> Dive Intensity Guide (1 to 5)</h3>
                    <p style="font-size: 13px; color: var(--sdv-text-muted, #475569);">
                        Dive Intensity controls the depth of log parsing, context loading, and analytical rigor:
                    </p>
                    <ul style="font-size: 13px; line-height: 1.8; color: var(--sdv-text-secondary, #334155);">
                        <li><strong>Level 1-2 (Quick Triage):</strong> Reads only the latest message and service name. Fast (1-2s response), ideal for simple questions.</li>
                        <li><strong>Level 3 (Standard):</strong> Reads the last 5 messages, active packages, and invoice status. Balanced performance.</li>
                        <li><strong>Level 4-5 (Deep Forensic):</strong> Parses full message history, scans attached text/log files, loads server node metrics, and runs diagnostic tool evaluation.</li>
                    </ul>
                </div>

                <div class="sahdev-help-card">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                        <h3 style="margin: 0;"><i class="fas fa-tools text-warning"></i> Diagnostic Tools &amp; Server Commands</h3>
                        <a href="<?php echo $moduleLink; ?>&amp;action=tools" class="btn btn-xs btn-default"><i class="fas fa-terminal"></i> Open Tools Center</a>
                    </div>
                    <p style="font-size: 13px; color: var(--sdv-text-muted, #475569);">
                        Sahdev integrates directly with server network inspection utilities to diagnose issues automatically:
                    </p>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 12px;">
                        <div style="padding: 12px; background: var(--sdv-bg-nested, #f8fafc); border: 1px solid var(--sdv-border, #e2e8f0); border-radius: 8px;">
                            <strong><i class="fas fa-network-wired text-primary"></i> Ping &amp; Latency</strong>
                            <p style="font-size: 12px; color: var(--sdv-text-muted, #64748b); margin: 4px 0 0 0;">Tests reachability and packet loss to customer domain/IP.</p>
                        </div>
                        <div style="padding: 12px; background: var(--sdv-bg-nested, #f8fafc); border: 1px solid var(--sdv-border, #e2e8f0); border-radius: 8px;">
                            <strong><i class="fas fa-route text-info"></i> Traceroute</strong>
                            <p style="font-size: 12px; color: var(--sdv-text-muted, #64748b); margin: 4px 0 0 0;">Identifies network routing hops and transit bottlenecks.</p>
                        </div>
                        <div style="padding: 12px; background: var(--sdv-bg-nested, #f8fafc); border: 1px solid var(--sdv-border, #e2e8f0); border-radius: 8px;">
                            <strong><i class="fas fa-globe text-success"></i> DNS Lookup</strong>
                            <p style="font-size: 12px; color: var(--sdv-text-muted, #64748b); margin: 4px 0 0 0;">Verifies A, MX, NS, and CNAME propagation status.</p>
                        </div>
                        <div style="padding: 12px; background: var(--sdv-bg-nested, #f8fafc); border: 1px solid var(--sdv-border, #e2e8f0); border-radius: 8px;">
                            <strong><i class="fas fa-lock text-warning"></i> SSL &amp; HTTPS Handshake</strong>
                            <p style="font-size: 12px; color: var(--sdv-text-muted, #64748b); margin: 4px 0 0 0;">Inspects certificate validity, expiry date, and cipher suites.</p>
                        </div>
                    </div>
                </div>

                <div class="sahdev-help-card">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                        <h3 style="margin: 0;"><i class="fas fa-mobile-alt text-primary"></i> Mobile Staff App Pairing &amp; Push</h3>
                        <a href="<?php echo $moduleLink; ?>&amp;action=mobile_app" class="btn btn-xs btn-primary"><i class="fas fa-qrcode"></i> Pair Mobile Device</a>
                    </div>
                    <p style="font-size: 13px; color: var(--sdv-text-muted, #475569); line-height: 1.6;">
                        Staff operators can receive real-time ticket alerts, live chat summons, and visitor alerts directly on Android and iOS devices.
                        Pairing takes 10 seconds: navigate to <strong>Live Support &gt; Mobile Staff App</strong>, scan the pairing QR code with the Sahdev mobile app, and notifications are instantly active.
                    </p>
                </div>
            </div>

            <!-- ── TAB 4: FAQ ────────────────────────────────────────── -->
            <div id="tab-faq" class="sahdev-tab-content" style="<?php echo ($activeSubTab === 'faq' || $showAll) ? 'display:block;' : 'display:none;'; ?>">
                <?php if ($showAll): ?>
                    <div class="sahdev-section-anchor"><i class="fas fa-question-circle text-primary"></i> 4. Frequently Asked Questions</div>
                <?php endif; ?>
                <div class="sahdev-help-card">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px;">
                        <h3 style="margin: 0;"><i class="fas fa-question-circle text-primary"></i> Frequently Asked Questions</h3>
                        <div style="display: flex; gap: 6px;">
                            <button type="button" class="btn btn-xs btn-default" onclick="expandAllFaqs(true)"><i class="fas fa-expand-alt"></i> Expand All</button>
                            <button type="button" class="btn btn-xs btn-default" onclick="expandAllFaqs(false)"><i class="fas fa-compress-alt"></i> Collapse All</button>
                        </div>
                    </div>

                    <div class="sahdev-faq-item">
                        <div class="sahdev-faq-question" onclick="toggleFaq(this)">
                            <span>How does Sahdev resolve real client names in mobile notifications?</span>
                            <i class="fas fa-chevron-down"></i>
                        </div>
                        <div class="sahdev-faq-answer">
                            In WHMCS, ticket hooks often pass only the <code>userid</code>. Sahdev automatically executes a fast, cached lookup against <code>tblclients</code> to resolve the customer's full name and company name (e.g. "Alex Smith (Acme Corp)"). For guest tickets, it retrieves the guest name from <code>tbltickets</code>, ensuring notifications never fall back to generic "Client:" labels.
                        </div>
                    </div>

                    <div class="sahdev-faq-item">
                        <div class="sahdev-faq-question" onclick="toggleFaq(this)">
                            <span>Does Sahdev send client passwords or credit card numbers to the AI?</span>
                            <i class="fas fa-chevron-down"></i>
                        </div>
                        <div class="sahdev-faq-answer">
                            No. Sahdev includes a built-in PII Scrubber that removes credit card numbers, passwords, and sensitive credentials before any prompt is dispatched to an AI model.
                        </div>
                    </div>

                    <div class="sahdev-faq-item">
                        <div class="sahdev-faq-question" onclick="toggleFaq(this)">
                            <span>How does automatic provider fallback work?</span>
                            <i class="fas fa-chevron-down"></i>
                        </div>
                        <div class="sahdev-faq-answer">
                            Under <strong>Addons &gt; Sahdev &gt; AI Models</strong>, you can choose a model and a fallback model for each AI task from the Sahdev Cloud library. If the primary provider times out or returns a rate limit (HTTP 429), Sahdev immediately re-routes the prompt to the fallback provider without interrupting the support agent.
                        </div>
                    </div>

                    <div class="sahdev-faq-item">
                        <div class="sahdev-faq-question" onclick="toggleFaq(this)">
                            <span>Can staff review and edit AI replies before they are sent?</span>
                            <i class="fas fa-chevron-down"></i>
                        </div>
                        <div class="sahdev-faq-answer">
                            Yes. By default, Sahdev operates with a Human-in-the-Loop design. The generated reply is inserted directly into the WHMCS TinyMCE ticket reply editor or mobile compose bar, allowing the engineer to review, modify, or enhance the message before sending.
                        </div>
                    </div>

                    <div class="sahdev-faq-item">
                        <div class="sahdev-faq-question" onclick="toggleFaq(this)">
                            <span>How does the mobile app wake staff phones when a visitor summons support?</span>
                            <i class="fas fa-chevron-down"></i>
                        </div>
                        <div class="sahdev-faq-answer">
                            Sahdev uses Firebase Cloud Messaging (FCM) HTTP v1 with high-priority data payloads and wake-lock flags. The app plays a loud ringing alarm (12 selectable sounds) that continues ringing like a phone call until the staff member opens or silences the notification.
                        </div>
                    </div>
                </div>
            </div>

            <!-- ── TAB 5: GLOSSARY ───────────────────────────────────── -->
            <div id="tab-glossary" class="sahdev-tab-content" style="<?php echo ($activeSubTab === 'glossary' || $showAll) ? 'display:block;' : 'display:none;'; ?>">
                <?php if ($showAll): ?>
                    <div class="sahdev-section-anchor"><i class="fas fa-spell-check text-success"></i> 5. Sahdev AI Ticketing Glossary</div>
                <?php endif; ?>
                <div class="sahdev-help-card">
                    <h3><i class="fas fa-spell-check text-success"></i> Sahdev AI Ticketing Glossary</h3>
                    <div class="sahdev-glossary-grid">
                        <div class="sahdev-glossary-card">
                            <div class="sahdev-glossary-title">
                                <span>Root Cause</span>
                                <span class="sahdev-glossary-tag">Analysis</span>
                            </div>
                            <div class="sahdev-glossary-desc">
                                The underlying technical fault identified by AI from log messages, error codes, or customer descriptions.
                            </div>
                        </div>

                        <div class="sahdev-glossary-card">
                            <div class="sahdev-glossary-title">
                                <span>Responsibility</span>
                                <span class="sahdev-glossary-tag">Triage</span>
                            </div>
                            <div class="sahdev-glossary-desc">
                                Categorization designating whether the issue is Client error, Hosting/Server fault, or 3rd Party (e.g. Cloudflare, domain registrar).
                            </div>
                        </div>

                        <div class="sahdev-glossary-card">
                            <div class="sahdev-glossary-title">
                                <span>Risk Level</span>
                                <span class="sahdev-glossary-tag">Severity</span>
                            </div>
                            <div class="sahdev-glossary-desc">
                                Severity rating (Low, Medium, High, Critical) based on potential revenue loss, data risk, or client churn probability.
                            </div>
                        </div>

                        <div class="sahdev-glossary-card">
                            <div class="sahdev-glossary-title">
                                <span>Internal Action Plan</span>
                                <span class="sahdev-glossary-tag">Workflow</span>
                            </div>
                            <div class="sahdev-glossary-desc">
                                An internal engineering checklist outlining steps for staff to diagnose and resolve the issue before writing back to the client.
                            </div>
                        </div>

                        <div class="sahdev-glossary-card">
                            <div class="sahdev-glossary-title">
                                <span>PII Scrubbing</span>
                                <span class="sahdev-glossary-tag">Security</span>
                            </div>
                            <div class="sahdev-glossary-desc">
                                Automatic regex sanitation removing credit cards, passwords, phone numbers, and secrets prior to LLM submission.
                            </div>
                        </div>

                        <div class="sahdev-glossary-card">
                            <div class="sahdev-glossary-title">
                                <span>Context Enrichment</span>
                                <span class="sahdev-glossary-tag">Data Engine</span>
                            </div>
                            <div class="sahdev-glossary-desc">
                                Automated retrieval of active hosting packages, billing status, domain records, and recent server logs to inform AI reasoning.
                            </div>
                        </div>

                        <div class="sahdev-glossary-card">
                            <div class="sahdev-glossary-title">
                                <span>FCM HTTP v1</span>
                                <span class="sahdev-glossary-tag">Mobile Push</span>
                            </div>
                            <div class="sahdev-glossary-desc">
                                Direct OAuth 2.0 push protocol that delivers high-priority alerts to wake Android and iOS devices from sleep.
                            </div>
                        </div>

                        <div class="sahdev-glossary-card">
                            <div class="sahdev-glossary-title">
                                <span>Capsule ORM Isolation</span>
                                <span class="sahdev-glossary-tag">Architecture</span>
                            </div>
                            <div class="sahdev-glossary-desc">
                                Strictly read-only database queries ensuring AI features never alter core WHMCS billing or ticket tables directly.
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }
}

