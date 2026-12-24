#!/usr/bin/env bash
# Sahdev verification helper. Run from the repo root (the module folder).
#
#   scripts/verify.sh                 # files changed vs git HEAD (staged + unstaged + untracked)
#   scripts/verify.sh lib/Foo.php ui/bar.js
#   scripts/verify.sh --ci            # run the same offline PHP/Node checks as .github/workflows
#
# What it does:
#   1. php -l every changed PHP file (also with php7.4 / php8.2 binaries if present, to match CI)
#   2. node --check every changed ui/*.js or scratch/*.cjs file
#   3. runs offline scratch regression tests related to the changed files; a PHP test passes only
#      when it exits 0, never reaches a WHMCS guard, and ends with its own pass line (SKIP is reported)
#   4. lists browser (Playwright) tests that are relevant but need extra setup
# Exit code is non-zero if any lint or test fails.

set -u
ROOT="$(pwd)"
if [ ! -f "$ROOT/sahdevcloud.php" ]; then
  echo "Run this from the Sahdev repo root (the folder containing sahdev.php)." >&2
  exit 2
fi

FAIL=0
SKIPPED=0
declare -a FILES=()
CI_MODE=0

if [ "${1:-}" = "--ci" ]; then
  CI_MODE=1
elif [ $# -gt 0 ]; then
  FILES=("$@")
else
  if git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    while IFS= read -r f; do [ -n "$f" ] && FILES+=("$f"); done < <(
      { git diff --name-only HEAD 2>/dev/null; git ls-files --others --exclude-standard 2>/dev/null; } | sort -u
    )
  fi
fi

# Never treat the abandoned SaaS attempt or build output as part of the module.
declare -a KEPT=()
for f in "${FILES[@]:-}"; do
  case "$f" in saas2/*|build/*|design/*|mobile_apk/*|"") continue ;; esac
  KEPT+=("$f")
done
FILES=()
[ ${#KEPT[@]} -gt 0 ] && FILES=("${KEPT[@]}")

PHP_BINS=()
for b in php php7.4 php8.2; do command -v "$b" >/dev/null 2>&1 && PHP_BINS+=("$b"); done
if [ ${#PHP_BINS[@]} -eq 0 ]; then echo "!! No php binary found; cannot lint or run PHP tests." >&2; fi
# XAMPP ships php_sodium.dll without enabling it, and the Cloud connector tests need sodium.
PHP_RUN=(php)
if php -r 'exit(!extension_loaded("sodium") && (is_file(ini_get("extension_dir")."/php_sodium.dll") || is_file(ini_get("extension_dir")."/sodium.so")) ? 0 : 1);' 2>/dev/null; then
  PHP_RUN+=(-d extension=sodium)
fi

lint_php() {
  local f="$1"
  for b in "${PHP_BINS[@]}"; do
    out="$("$b" -l "$f" 2>&1)" || { echo "FAIL lint ($b): $f"; echo "$out"; FAIL=1; continue; }
  done
  echo "ok   lint: $f (${PHP_BINS[*]})"
}

declare -A TESTS=()
declare -A BROWSER=()
add() { for t in "$@"; do [ -f "scratch/$t" ] && TESTS["$t"]=1; done; }
addb() { for t in "$@"; do [ -f "scratch/$t" ] && BROWSER["$t"]=1; done; }

map_tests() {
  local f="$1"
  case "$f" in
    *CaseTimeline*|ui/case-timeline*|ui/rewrite-editor*) add test_case_timeline.php test_diagnostic_workflow.php; addb test_case_timeline_ui.cjs ;;
  esac
  case "$f" in
    *AutopilotDrafts*|ui/autopilot-drafts*) add test_autopilot_drafts.php; addb test_autopilot_drafts_ui.cjs ;;
  esac
  case "$f" in
    *Diagnostic*|modules/ToolsExecution/*|toolsapi-*) add test_diagnostic_contracts.php test_diagnostic_workflow.php ;;
  esac
  case "$f" in
    lib/Account*|*ServerTelemetryService*|*Diagnostic*|*CaseTimeline.php) add test_account_ops.php test_account_transaction.php test_diagnostic_workflow.php ;;
  esac
  case "$f" in
    *LiveChatToolService*) add test_livechat_tools.php ;;
  esac
  case "$f" in
    lib/AutoResolve.php|lib/AccountProposals*.php) add test_auto_resolve.php ;;
    lib/AutopilotSettings.php) add test_autopilot_settings.php ;;
    docs/saas/contracts/settings-registry.json|scripts/settings_ui_build.php) add test_sahdev_chat_styles.php ;;
  esac
  case "$f" in
    lib/AutoResolve.php|lib/AutopilotProcessor.php|lib/TicketAgent.php|lib/ProductDomainCatalogService.php|lib/CronProcessor.php) add test_ticket_agent.php test_autopilot_handover.php test_autopilot_draft_default.php ;;
  esac
  case "$f" in
    *AdminController*|*AdminPreferences*|*AdminTheme*|ui/admin-theme*|ui/settings*) add test_settings_theme.php; addb test_settings_ui.cjs test_ticket_theme_switch_ui.cjs ;;
  esac
  case "$f" in
    ui/admin-theme*|ui/incident-center*|*AdminController*|hooks.php) addb test_admin_theme_host_ui.cjs ;;
  esac
  case "$f" in
    ui/header-incidents*|ui/admin-theme*|ui/admin-notify*|hooks.php|ajax.php) addb test_header_incidents_ui.cjs ;;
  esac
  case "$f" in
    ui/admin-notify*|ui/live-chat-alerts*|ui/live-console*|*AdminTheme*|*ChatService*|hooks.php) addb test_admin_notify_ui.cjs ;;
  esac
  case "$f" in
    *IncidentSounds*|*AdminPreferences*|*IncidentCenterPage*|ui/header-incidents*|ui/admin-notify*|ui/incident-center*) add test_incident_sounds.php ;;
  esac
  case "$f" in
    *MobileNotifyPrefs*|*FirebasePushService*) add test_mobile_notify_prefs.php ;;
  esac
  case "$f" in
    ui/cloud-banner*|*CloudBanner*|hooks.php) addb test_cloud_banner_ui.cjs ;;
  esac
  case "$f" in
    *Copilot*|*SafeOps*|*ChatService*|ui/copilot*) add test_copilot.php test_copilot_empty_session.php test_copilot_database.php test_copilot_ajax.cjs; addb test_copilot_ui.cjs ;;
    *AdminController*) add test_copilot_empty_session.php ;;
  esac
  case "$f" in
    ui/command-*) add test_command_station.php; addb test_command_workspaces.cjs test_command_station_ui.cjs ;;
  esac
  case "$f" in
    ajax.php|*ChatService*|*LiveConsolePage*|ui/live-console*|ui/admin-notify*) add test_live_console.php test_live_console_ui.cjs ;;
  esac
  case "$f" in
    ajax.php|hooks.php|*ChatService*|*MobileAccess*|*MobileApiService*) add test_security_gates.php ;;
  esac
  case "$f" in
    *MobileApiService*) add test_mobile_api.php ;;
    *MobileOpsService*) add test_mobile_ops.php ;;
  esac
  case "$f" in
    *FirebasePush*) add test_fcm_dispatch.php test_notification_lifecycle.php test_fcm_cloud_relay.php ;;
  esac
  case "$f" in
    *WebsiteDataSources*) add test_website_datasources.php ;;
  esac
  case "$f" in
    *MobileApiService*|*MobileAccess*|ajax.php) add test_mobile_access.php test_mobile_ticket_writes.php ;;
  esac
  case "$f" in
    *DomainWatch*|*MobileAccess*|*IncidentDetectionService*|ajax.php) add test_domain_watch.php ;;
  esac
  case "$f" in
    *MobileStatus*|*MobileAccess*|*IncidentServersPage*|*StatusPageSync*|ajax.php) add test_mobile_status.php ;;
  esac
  case "$f" in
    ajax.php) add test_copilot_ajax.cjs test_command_station.php ;;
  esac
  case "$f" in
    ui/ticket-list*) addb test_ticket_list_ui.cjs ;;
    *HelpPage*|*Changelog*|*CloudMigrator*|sahdevcloud.php|ui/help*) add test_help_page.php; addb test_help_page_ui.cjs ;;
    hooks.php) addb test_ticket_list_ui.cjs test_ticket_theme_switch_ui.cjs; add test_case_timeline.php test_diagnostic_workflow.php test_autopilot_drafts.php test_widget_header_and_badges.php; addb test_case_timeline_ui.cjs ;;
  esac
  case "$f" in
    scratch/test_*) add "$(basename "$f")" ;;
  esac
  case "$f" in
  esac
  case "$f" in
    lib/Cloud/*|lib/AIController.php) add test_cloud_connector.php ;;
  esac
  case "$f" in
    lib/Bot*|lib/Cloud/ConsoleGateway.php) add test_bots.php ;;
  esac
  case "$f" in
    modules/servers/sahdevchat/*|*ChatServerModule*|lib/SchemaManager.php) add test_sahdevchat_module.php ;;
  esac
  case "$f" in
    scripts/package_release.php|modules/servers/*) add test_release_package.php ;;
  esac
  # Any module code change can add or remove a SaaS parity item.
  case "$f" in
    sahdev.php|ajax.php|hooks.php|autoload.php|controllers/*|lib/*|modules/*|cron/*|ui/*|templates/*|embed.js|knowledgebase/*|mobile/lib/*|docs/saas/*|scratch/saas_parity_*) add test_saas_parity.php ;;
  esac
}

if [ $CI_MODE -eq 1 ]; then
  echo "== CI-equivalent syntax checks"
  while IFS= read -r -d '' f; do lint_php "$f"; done < <(find lib controllers modules -name '*.php' -print0)
  lint_php hooks.php; lint_php ajax.php
  for m in sahdev.php sahdevcloud.php; do [ -f "$m" ] && lint_php "$m"; done # the connector's module file is sahdevcloud.php
  add test_diagnostic_contracts.php test_diagnostic_workflow.php test_account_ops.php test_account_transaction.php \
      test_settings_theme.php test_command_station.php test_copilot.php test_copilot_empty_session.php \
      test_copilot_database.php test_copilot_ajax.cjs test_case_timeline.php test_autopilot_drafts.php \
      test_saas_parity.php test_cloud_connector.php test_fcm_cloud_relay.php test_release_package.php test_sahdevchat_module.php
  addb test_copilot_ui.cjs test_case_timeline_ui.cjs test_command_workspaces.cjs test_autopilot_drafts_ui.cjs
else
  if [ ${#FILES[@]} -eq 0 ]; then
    echo "No changed files detected. Pass file paths, or use --ci."
    exit 0
  fi
  echo "== Lint"
  for f in "${FILES[@]}"; do
    [ -f "$f" ] || { echo "skip (deleted): $f"; continue; }
    case "$f" in
      mobile/*) echo "note: $f is in the Flutter app; run 'flutter analyze' in mobile/ instead." ;;
      *.php) lint_php "$f" ;;
      *.js|*.cjs) if command -v node >/dev/null 2>&1; then node --check "$f" && echo "ok   node --check: $f" || { echo "FAIL node --check: $f"; FAIL=1; }; fi ;;
    esac
    map_tests "$f"
  done
fi

if [ ${#TESTS[@]} -gt 0 ]; then
  echo "== Offline regression tests"
  for t in $(printf '%s\n' "${!TESTS[@]}" | sort); do
    case "$t" in
      *.php) [ ${#PHP_BINS[@]} -gt 0 ] || continue; out="$("${PHP_RUN[@]}" "scratch/$t" 2>&1)"; rc=$? ;;
      *.cjs) out="$(node "scratch/$t" 2>&1)"; rc=$? ;;
    esac
    # Exit code 0 proves nothing: the lib/ guards end the process with 0 when WHMCS is not defined.
    # So a PHP test passes only when its last line (separator lines like ===== aside) is its own pass line.
    last="$(printf '%s\n' "$out" | grep -v -E '^[[:space:]]*[*#=-]*[[:space:]]*$' | tail -n 1 | sed 's/^[[:space:]]*//')"
    why=""
    if [ $rc -ne 0 ]; then why="exit code $rc"
    elif printf '%s' "$out" | grep -q "cannot be accessed directly"; then why="stopped at the WHMCS guard"
    elif [[ "$t" == *.php ]]; then
      case "$last" in SKIP*) echo "SKIP $t ($last)"; SKIPPED=$((SKIPPED + 1)); continue ;; esac
      printf '%s' "$last" | grep -q -E '(^|[^[:alpha:]])(PASS|SUCCESS|[Pp]assed)' || why="no pass line at the end"
    fi
    if [ -z "$why" ]; then echo "PASS $t: ${last:0:120}"; else echo "FAIL $t ($why)"; echo "$out" | tail -20; FAIL=1; fi
  done
else
  echo "== No mapped regression tests for these files. Consider adding scratch/test_<feature>.php."
fi

if [ ${#BROWSER[@]} -gt 0 ]; then
  echo "== Relevant browser tests (need Playwright: npm i --no-save playwright@1.62.1 jquery@3.7.1 && npx playwright install chromium;"
  echo "   or set SAHDEV_PLAYWRIGHT to an existing Playwright package path)"
  for t in $(printf '%s\n' "${!BROWSER[@]}" | sort); do echo "   node scratch/$t"; done
fi

echo "== Not covered here: real WHMCS staging (theme, real DB, restricted role), test_copilot_mysql.php (needs loopback MariaDB), live provider credentials."
[ $SKIPPED -gt 0 ] && echo "!! $SKIPPED test(s) skipped, so they tested nothing here; see the SKIP lines."
[ $FAIL -eq 0 ] && echo "RESULT: all checks passed" || echo "RESULT: failures above"
exit $FAIL
