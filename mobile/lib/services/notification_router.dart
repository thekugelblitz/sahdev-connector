import 'dart:convert';
import 'package:material_ui/material_ui.dart';
import '../features/cloud_chat/cloud_chat.dart';
import '../features/business/business_screen.dart';
import '../features/domain_watch/domain_watch_screen.dart';
import '../features/fix_chat/changes_screen.dart';
import '../features/incidents/incidents_entry.dart';
import '../features/incidents/incidents_screen.dart';
import '../features/search/search_screen.dart';
import '../features/stats/my_week_screen.dart';
import '../screens/qr_scan_screen.dart';
import '../widgets/create_ticket_modal.dart';
import '../screens/chat_screen.dart';
import '../screens/ticket_detail_screen.dart';
import 'audio_service.dart';
import 'background_service.dart';

class NotificationRouter {
  static final GlobalKey<NavigatorState> navigatorKey = GlobalKey<NavigatorState>();
  static Map<String, dynamic>? _pendingPayload;

  /// Flag indicating if the authenticated HomeShell is mounted and ready for routing
  static bool isShellReady = false;

  /// Sahdev Chat mode (no WHMCS): its list screen is the home and can take routed pushes.
  static bool isChatReady = false;

  /// Callback to switch tabs in the HomeShell (0: Chat, 1: Tickets, etc.)
  static void Function(int tabIndex)? onSwitchTab;

  /// Parse and normalize arbitrary notification payloads (from FCM, local notifications, or intents)
  static Map<String, dynamic> normalizePayload(dynamic rawPayload) {
    if (rawPayload == null) return {};

    Map<String, dynamic> data = {};

    if (rawPayload is Map<String, dynamic>) {
      data = Map<String, dynamic>.from(rawPayload);
    } else if (rawPayload is Map) {
      data = rawPayload.map((k, v) => MapEntry(k.toString(), v));
    } else if (rawPayload is String && rawPayload.trim().isNotEmpty) {
      try {
        final decoded = jsonDecode(rawPayload);
        if (decoded is Map) {
          data = decoded.map((k, v) => MapEntry(k.toString(), v));
        }
      } catch (e) {
        debugPrint('[NotificationRouter] JSON decode error: $e');
      }
    }

    // Check for nested 'data' map or string
    if (data.containsKey('data')) {
      final inner = data['data'];
      if (inner is Map) {
        inner.forEach((k, v) {
          data[k.toString()] = v;
        });
      } else if (inner is String && inner.trim().startsWith('{')) {
        try {
          final decodedInner = jsonDecode(inner);
          if (decodedInner is Map) {
            decodedInner.forEach((k, v) {
              data[k.toString()] = v;
            });
          }
        } catch (_) {}
      }
    }

    // Check for nested 'payload' map or string
    if (data.containsKey('payload')) {
      final inner = data['payload'];
      if (inner is Map) {
        inner.forEach((k, v) {
          data[k.toString()] = v;
        });
      } else if (inner is String && inner.trim().startsWith('{')) {
        try {
          final decodedInner = jsonDecode(inner);
          if (decodedInner is Map) {
            decodedInner.forEach((k, v) {
              data[k.toString()] = v;
            });
          }
        } catch (_) {}
      }
    }

    return data;
  }

  /// Robust extraction of ticket ID from payload keys or title/body fallbacks
  static int extractTicketId(Map<String, dynamic> data) {
    // 1. Direct explicit keys
    final direct = data['ticket_id'] ??
        data['ticketId'] ??
        data['ticketid'] ??
        data['tid'] ??
        data['id'];

    if (direct != null) {
      final parsed = int.tryParse(direct.toString().trim());
      if (parsed != null && parsed > 0) {
        return parsed;
      }
    }

    // 2. Nested ticket map
    if (data['ticket'] is Map) {
      final ticketMap = data['ticket'] as Map;
      final nested = ticketMap['id'] ?? ticketMap['ticket_id'] ?? ticketMap['ticketid'] ?? ticketMap['tid'];
      if (nested != null) {
        final parsed = int.tryParse(nested.toString().trim());
        if (parsed != null && parsed > 0) {
          return parsed;
        }
      }
    }

    // 3. Fallback: Parse ticket mask from title or body (e.g. "#12345" or "Ticket #12345")
    final textToScan = '${data['title'] ?? ''} ${data['subject'] ?? ''} ${data['body'] ?? ''}';
    final match = RegExp(r'#(\d+)').firstMatch(textToScan);
    if (match != null) {
      final parsed = int.tryParse(match.group(1) ?? '0');
      if (parsed != null && parsed > 0) {
        return parsed;
      }
    }

    return 0;
  }

  /// Handle incoming notification tap data (from either FCM or local flutter_local_notifications)
  static void onNotificationOpened(dynamic rawPayload) {
    final data = normalizePayload(rawPayload);
    if (data.isEmpty) return;

    debugPrint('[NotificationRouter] Processing notification payload: $data');

    // Immediately stop any active alarm ringing
    AudioService().stopAlertRing();

    final navState = navigatorKey.currentState;
    if ((isShellReady || isChatReady) && navState != null) {
      // Warm routing: UI is active and authenticated
      _performRoute(navState, data);
    } else {
      // Cold routing: App is launching / authenticating; buffer payload for when HomeShell mounts
      debugPrint('[NotificationRouter] Shell not ready yet. Buffering payload for cold start.');
      _pendingPayload = data;
    }
  }

  /// Process any buffered cold-start notification navigation once the UI shell is ready
  static void checkAndRoutePending(BuildContext context) {
    if (_pendingPayload != null) {
      final payload = _pendingPayload!;
      _pendingPayload = null;
      debugPrint('[NotificationRouter] Executing buffered cold-start navigation: $payload');
      final navState = Navigator.of(context, rootNavigator: true);
      _performRoute(navState, payload);
    }
  }

  static void _performRoute(NavigatorState navState, Map<String, dynamic> data) {
    final eventType = (data['event_type'] ?? data['event'] ?? data['type'] ?? '')
        .toString()
        .toLowerCase();
    final int sessionId = int.tryParse((data['session_id'] ?? data['sessionId'])?.toString() ?? '0') ?? 0;
    final int ticketId = extractTicketId(data);

    final String clientName = data['client_name']?.toString() ??
        data['sender_name']?.toString() ??
        'Live Chat Client';
    final String sessionUuid = data['session_uuid']?.toString() ?? 'session_$sessionId';

    // Sahdev Chat on Cloud: its push has no session_id or ticket_id, so it goes before WHMCS routing.
    if (eventType == 'cloud_chat') {
      CloudChat.openFromPush(navState, data);
      return;
    }
    // A home-screen widget tap (HomeWidgets): its screen. Locked, the app lock still covers it.
    if (eventType == 'widget') {
      _openFromWidget(navState, '${data['target'] ?? ''}');
      return;
    }
    // Incidents and server warnings first: their payload also carries ids that are not ticket ids.
    // The daily domain renewal watch summary (connector 6.9.0).
    // The morning business brief (connector 6.10.30): Business, on its brief tab.
    if (eventType == 'business_brief') {
      navState.push(MaterialPageRoute(builder: (_) => const BusinessScreen(initialTab: 'brief')));
      return;
    }
    if (eventType == 'domain_watch') {
      navState.push(MaterialPageRoute(builder: (_) => const DomainWatchScreen()));
      return;
    }
    if (eventType == 'incident') {
      navState.push(MaterialPageRoute(builder: (_) => incidentScreenForPush(data)));
      return;
    }
    // A change in a customer's hosting account: Changes, showing that site.
    if (eventType == 'account_change') {
      navState.push(MaterialPageRoute(builder: (_) => ChangesScreen(site: '${data['domain'] ?? ''}')));
      return;
    }

    final isTicketEvent = eventType.contains('ticket') || ticketId > 0;
    final isChatEvent = sessionId > 0 ||
        eventType == 'summon' ||
        eventType == 'chat_message' ||
        eventType == 'new_visitor';

    if (sessionId > 0 && isChatEvent) {
      // 1. Live Chat / Summon routing
      BackgroundService().silenceCurrentAlert(sessionId);
      AudioService().stopAlertRing();

      // Switch to Chat tab
      onSwitchTab?.call(0);

      navState.push(
        MaterialPageRoute(
          builder: (_) => ChatScreen(
            sessionId: sessionId,
            sessionUuid: sessionUuid,
            clientName: clientName,
            // The chat screen reads who has it on its first poll; a summon is not yours yet.
            initialTakenOver: false,
          ),
        ),
      );
    } else if (isTicketEvent) {
      // 2. WHMCS Ticket routing
      debugPrint('[NotificationRouter] Routing to Ticket #$ticketId (eventType: $eventType)');

      // Switch to Tickets tab in HomeShell (Tab Index 1)
      onSwitchTab?.call(1);

      if (ticketId > 0) {
        // Direct intent: push TicketDetailScreen directly
        navState.push(
          MaterialPageRoute(
            builder: (_) => TicketDetailScreen(ticketId: ticketId),
          ),
        );
      }
    }
  }

  static void _openFromWidget(NavigatorState navState, String target) {
    switch (target) {
      case 'tickets':
        onSwitchTab?.call(1);
      case 'chats' || 'duty':
        onSwitchTab?.call(0);
      case 'week':
        navState.push(MaterialPageRoute(builder: (_) => const MyWeekScreen()));
      case 'incidents':
        navState.push(MaterialPageRoute(builder: (_) => const IncidentsScreen()));
      case 'new_ticket':
        onSwitchTab?.call(1);
        CreateTicketModal.show(navState.context);
      case 'search':
        navState.push(MaterialPageRoute(builder: (_) => const SearchScreen()));
      case 'scan':
        navState.push(MaterialPageRoute(builder: (_) => const QrScanScreen()));
    }
  }
}
