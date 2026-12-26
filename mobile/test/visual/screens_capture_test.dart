// Renders every main screen with sample data to PNG files for a visual check.
// It is skipped in normal runs; run it on purpose with:
//   SDV_CAPTURE=1 flutter test test/visual/screens_capture_test.dart --update-goldens
// The PNGs land in test/visual/out/ (git-ignored), rendered
// using the app's bundled Inter and Geist Mono.
import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/features/billing/invoice_payment_screen.dart';
import 'package:sahdev_mobile/features/clients/client_edit_screen.dart';
import 'package:sahdev_mobile/features/copilot/copilot_screen.dart';
import 'package:sahdev_mobile/features/dashboard/dashboard_screen.dart';
import 'package:sahdev_mobile/features/domains/domain_detail_screen.dart';
import 'package:sahdev_mobile/features/fix_chat/changes_screen.dart';
import 'package:sahdev_mobile/features/orders/order_detail_screen.dart';
import 'package:sahdev_mobile/features/orders/orders_screen.dart';
import 'package:sahdev_mobile/features/search/search_screen.dart';
import 'package:sahdev_mobile/features/services/service_actions_screen.dart';
import 'package:sahdev_mobile/features/services/service_edit_screen.dart';
import 'package:sahdev_mobile/features/shared/ops_client.dart';
import 'package:sahdev_mobile/services/api_service.dart';
import 'package:sahdev_mobile/providers/auth_provider.dart';
import 'package:sahdev_mobile/providers/chat_provider.dart';
import 'package:sahdev_mobile/providers/queue_provider.dart';
import 'package:sahdev_mobile/providers/theme_provider.dart';
import 'package:sahdev_mobile/providers/ticket_provider.dart';
import 'package:sahdev_mobile/screens/chat_screen.dart';
import 'package:sahdev_mobile/screens/color_settings_screen.dart';
import 'package:sahdev_mobile/screens/get_started_screen.dart';
import 'package:sahdev_mobile/screens/help_and_about_screen.dart';
import 'package:sahdev_mobile/screens/home_shell.dart';
import 'package:sahdev_mobile/screens/login_screen.dart';
import 'package:sahdev_mobile/screens/notification_settings_screen.dart';
import 'package:sahdev_mobile/screens/settings_screen.dart';
import 'package:sahdev_mobile/screens/ticket_detail_screen.dart';
import 'package:sahdev_mobile/services/background_service.dart';
import 'package:sahdev_mobile/widgets/create_ticket_modal.dart';

final _run = Platform.environment.containsKey('SDV_CAPTURE');

/// Sample answers for the WHMCS admin screens (lib/features), which call through OpsClient.
Map<String, dynamic>? _opsFixture(String action) {
  switch (action) {
    case 'mobile_copilot_sessions':
      return {'can_send_images': true, 'sessions': [{'session_uuid': 'copilot_abc', 'title': 'Suspended accounts this week', 'preview': 'Two wait.'}]};
    case 'mobile_copilot_history':
      return {
        'session_id': 7,
        'title': 'Suspended accounts this week',
        'messages': [
          {'role': 'user', 'text': 'Which suspended accounts paid this week?'},
          {'role': 'assistant', 'text': 'Two accounts paid and are still suspended: sharmatraders.in and kavyarao.in.'},
        ],
      };
    case 'mobile_changes':
      return {
        'total': 1,
        'entries': [
          {'id': 'op-17', 'at': 1796800000, 'domain': 'ananya.design', 'account': 'ananya', 'server': 'web01', 'label': 'PHP 7.4 to 8.1', 'kind': 'php_version', 'status': 'kept', 'result': 'Done. The site answers 200.', 'by': 'Aarav Mehta', 'via': 'Fix chat', 'undo_until': 1796972800, 'can_undo': true, 'one_way': false, 'client_id': 7, 'ticket_id': 0, 'chat_uuid': 'chat-1'},
        ],
      };
    case 'mobile_mcp_actions':
      return {
        'actions': [
          {'id': 9, 'tool': 'cpanel_email_add_forwarder', 'status': 'done', 'reversible': true, 'error': null, 'by': 'Sahdev AI for Ops Copilot (Aarav)', 'at': '2026-12-14T10:00:00Z', 'until': '2026-12-16T10:00:00Z', 'connection': 'sharmatraders.in (sharmatr)', 'source': 'whmcs', 'service_id': 42, 'cp_user': 'sharmatr', 'fields': ['domain', 'email', 'fwdemail'], 'whmcs_history': false, 'can_undo': true, 'can_redo': false},
        ],
      };
    case 'mobile_dashboard':
      return {
        'generated_at': '2026-12-04 14:10',
        'income': {'today_display': '₹8,497.00', 'month_display': '₹1,42,380.00'},
        'orders_pending': 2,
        'tickets_awaiting': 3,
        'invoices_overdue': 2,
        'domains_expiring': 1,
        'staff_online': [
          {'name': 'Aarav Mehta', 'web': true, 'app': true},
          {'name': 'Neha Kulkarni', 'web': true, 'app': false},
        ],
        'hidden': <String>[],
      };
    case 'mobile_orders':
      return {
        'orders': [
          {'id': 1042, 'client_name': 'Kavya Rao', 'date': '2026-12-04', 'payment_method': 'Razorpay', 'amount_display': '₹2,398.00', 'status': 'Pending'},
          {'id': 1041, 'client_name': 'Vikram Joshi', 'date': '2026-12-03', 'payment_method': 'UPI', 'amount_display': '₹749.00', 'status': 'Pending'},
          {'id': 1039, 'client_name': 'Meera Kapoor', 'date': '2026-12-01', 'payment_method': 'Bank Transfer', 'amount_display': '₹6,999.00', 'status': 'Active'},
          {'id': 1036, 'client_name': 'Guest Buyer', 'date': '2026-11-29', 'payment_method': 'Razorpay', 'amount_display': '₹1,499.00', 'status': 'Fraud'},
        ],
        'total': 4,
      };
    case 'mobile_order_detail':
      return {
        'order': {
          'id': 1042,
          'ordernum': '8812403311',
          'status': 'Pending',
          'client_name': 'Kavya Rao',
          'client_email': 'kavya@kavyarao.in',
          'date': '2026-12-04 11:42',
          'amount_display': '₹2,398.00',
          'payment_method': 'Razorpay',
          'invoice_id': 20510,
          'invoice_status': 'Unpaid',
          'promo_code': '',
          'ip_address': '49.36.112.18',
          'fraud_module': '',
          'fraud_output': '',
          'notes': '',
          'items': [
            {'type': 'service', 'id': 5521, 'title': 'Starter Hosting', 'subtitle': 'newshop.kavyarao.in · Monthly', 'amount_display': '₹1,499.00', 'status': 'Pending', 'module': 'cpanel', 'server_id': 2},
            {'type': 'domain', 'id': 3310, 'title': 'kavyarao.in', 'subtitle': 'Register · 1 yr', 'amount_display': '₹899.00', 'status': 'Pending', 'registrar': 'resellerclub'},
          ],
          'accept': {
            'servers': {
              'cpanel': [
                {'id': 1, 'name': 'Mumbai web01', 'disabled': false},
                {'id': 2, 'name': 'Mumbai web02', 'disabled': false},
                {'id': 4, 'name': 'Old web00', 'disabled': true},
              ],
            },
            'registrars': [
              {'module': 'resellerclub', 'name': 'ResellerClub'},
              {'module': 'enom', 'name': 'eNom'},
            ],
          },
        },
      };
    case 'mobile_domain_detail':
      return {
        'domain': {
          'id': 3,
          'domain': 'ananya.design',
          'status': 'Active',
          'registrar': 'resellerclub',
          'days_left': 10,
          'registration_date': '2025-12-14',
          'expiry_date': '2026-12-14',
          'next_due_date': '2026-12-14',
          'recurring_display': '₹1,199.00',
          'period_years': 1,
          'auto_renew': true,
          'id_protection': false,
          'client_name': 'Ananya Iyer',
        },
        'registrar_live': {'lock': 'locked', 'nameservers': ['ns1.examplehost.in', 'ns2.examplehost.in'], 'error': null},
      };
    case 'mobile_search':
      return {
        'results': {
          'clients': [
            {'id': 4, 'title': 'Ananya Iyer', 'subtitle': 'hello@ananya.design', 'status': 'Active'},
          ],
          'services': [
            {'id': 12, 'title': 'ananya.design', 'subtitle': 'Business Hosting · Ananya Iyer', 'status': 'Active'},
          ],
          'domains': [
            {'id': 3, 'title': 'ananya.design', 'subtitle': 'Expires 2026-12-14', 'status': 'Active'},
          ],
          'invoices': [
            {'id': 20511, 'title': 'Invoice #20511', 'subtitle': 'Ananya Iyer · ₹6,999.00', 'status': 'Paid'},
          ],
        },
        'hidden': ['tickets'],
      };
    case 'mobile_invoice_billing':
      return {
        'invoice': {
          'id': 20481,
          'invoicenum': '20481',
          'status': 'Unpaid',
          'client_name': 'Rohit Sharma',
          'total_display': '₹1,499.00',
          'balance': '1499.00',
          'balance_display': '₹1,499.00',
          'client_credit': '500.00',
          'client_credit_display': '₹500.00',
          'payment_method': 'razorpay',
          'can_take_payment': true,
        },
        'gateways': [
          {'module': 'razorpay', 'name': 'Razorpay'},
          {'module': 'banktransfer', 'name': 'Bank Transfer'},
        ],
      };
    case 'mobile_ticket_service_options':
      return {
        'ticket_id': 48213,
        'client_id': 4,
        'current': {'ref': 'S12', 'id': 12, 'title': 'Business Hosting', 'subtitle': 'ananya.design', 'status': 'Active'},
        'services': [
          {'ref': 'S12', 'id': 12, 'title': 'Business Hosting', 'subtitle': 'ananya.design', 'status': 'Active'},
          {'ref': 'S9', 'id': 9, 'title': 'Starter Hosting', 'subtitle': 'old.ananya.design', 'status': 'Cancelled'},
        ],
        'domains': [
          {'ref': 'D7', 'id': 7, 'title': 'ananya.design', 'subtitle': 'Domain', 'status': 'Active'},
        ],
      };
    case 'mobile_client_edit_info':
      return {
        'client': {'id': 4, 'name': 'Ananya Iyer'},
        'edit': {
          'firstname': 'Ananya', 'lastname': 'Iyer', 'companyname': 'Ananya Design Studio', 'email': 'hello@ananya.design',
          'phonenumber': '+91 98450 00000', 'address1': '12 MG Road', 'address2': '', 'city': 'Bengaluru', 'state': 'Karnataka',
          'postcode': '560001', 'country': 'IN', 'tax_id': '29ABCDE1234F1Z5', 'notes': 'Prefers WhatsApp for urgent issues.',
          'status': 'Active', 'groupid': 0, 'paymentmethod': 'razorpay',
        },
        'statuses': ['Active', 'Inactive', 'Closed'],
        'groups': [{'id': 2, 'name': 'Resellers'}],
        'gateways': [{'module': 'razorpay', 'name': 'Razorpay'}, {'module': 'banktransfer', 'name': 'Bank Transfer'}],
        'can_edit': true,
      };
    case 'mobile_client_service_options':
      return {
        'client_id': 1,
        'services': [
          {'ref': 'S12', 'id': 12, 'title': 'Business Hosting', 'subtitle': 'ananya.design', 'status': 'Active'},
        ],
        'domains': [
          {'ref': 'D7', 'id': 7, 'title': 'ananya.design', 'subtitle': 'Domain', 'status': 'Active'},
        ],
      };
    case 'mobile_ticket_message':
      return {'reply_id': 0, 'message': 'Hi team, my site **ananya.design** shows a 503 since this morning. Can you check?', 'markdown': true};
    case 'mobile_ticket_inserts':
      return {
        'predefined': [
          {'id': 1, 'title': 'Site down after a plugin update', 'category': 'Websites', 'text': 'Hi Ananya, a plugin that updated itself stopped your site. Rename its folder in File Manager to switch it off, and the site comes back.'},
          {'id': 2, 'title': 'DNS change takes up to 24 hours', 'category': 'Websites', 'text': 'Hi Ananya, DNS changes can take up to 24 hours to reach every network.'},
          {'id': 3, 'title': 'Refund on its way', 'category': 'Billing & refunds', 'text': 'Hi Ananya, your refund is on its way to hello@ananya.design and takes 5 to 7 working days.'},
        ],
        'kb': [
          {'id': 3, 'title': 'Switch off a WordPress plugin from File Manager', 'url': 'https://clients.examplehost.in/knowledgebase/3/switch-off-a-wordpress-plugin.html'},
        ],
        'saved': [
          {'id': 1, 'title': 'Server rebooted', 'text': 'We rebooted the server and everything is back.'},
        ],
      };
    case 'mobile_ticket_ai_tool':
      return {
        'can': {'summary': true, 'history': true, 'knowledge': true, 'checks': true},
        'is_client': true,
        'summary': 'Ananya\'s WordPress shop shows a critical error since a Cache Pro plugin update at 09:41. Staff found a fatal error in loader.php line 88. Orders are coming in, so it is urgent.',
        'history': '',
        'checks': {
          'status': 'done',
          'at': '2026-12-04 09:59',
          'runs': [
            {'check': 'GET /http/ananya.design', 'ok': false, 'status': 'error', 'http': 500, 'text': 'The site answers 500 Internal Server Error in 0.4 s.'},
            {'check': 'GET /dns/ananya.design', 'ok': true, 'status': 'ok', 'http': 200, 'text': 'A record points to 103.21.58.12, the client\'s server.'},
          ],
        },
      };
    case 'mobile_ticket_ai_options':
      return {
        'intents': [
          {'key': 'AUTO', 'label': 'Auto (AI decides)'},
          {'key': 'RESOLVE', 'label': 'Guide to a fix'},
          {'key': 'ASK_INFO', 'label': 'Ask for more info'},
          {'key': 'CHECKING', 'label': 'Still checking'},
          {'key': 'ESCALATE', 'label': 'Escalate'},
        ],
        'tones': ['Professional', 'Technical', 'Friendly', 'Strict', 'Custom'],
        'messages': [
          {'id': 9, 'admin': false, 'author': 'Ananya Iyer', 'date': '2026-12-04 09:52', 'snippet': 'The shop still shows the critical error.', 'sent_by_default': true},
          {'id': 4, 'admin': true, 'author': 'Aarav Mehta', 'date': '2026-11-02 14:10', 'snippet': 'We moved your DNS to the new server.', 'sent_by_default': false},
        ],
        'providers': [
          {'id': 3, 'name': 'GPT-4o mini'},
          {'id': 4, 'name': 'Gemini 2.5 Flash'},
        ],
        'methods': [
          {'key': 'rules', 'label': 'Fast rules'},
          {'key': 'rules_ai', 'label': 'AI check'},
          {'key': 'ai', 'label': 'AI decides'},
        ],
        'defaults': {'tone': 'Professional', 'intent': 'AUTO', 'intensity': 3, 'use_summary': true, 'include_tools': true, 'include_admin_notes': false, 'include_history': false},
      };
    case 'mobile_service_info':
      return {
        'service': {
          'id': 12,
          'product': 'Business Hosting',
          'group': 'Shared Hosting',
          'domain': 'ananya.design',
          'status': 'Active',
          'username': 'ananyad',
          'server': 'cp2.examplehost.in',
          'module': 'cpanel',
          'billing_cycle': 'Annually',
          'next_due_date': '2027-03-14',
          'amount_display': '₹6,999.00',
          'client_name': 'Ananya Iyer',
        },
        'commands': [
          {'op': 'suspend', 'allowed': true},
          {'op': 'changepw', 'allowed': true},
          {'op': 'changepackage', 'allowed': true},
          {'op': 'terminate', 'allowed': true},
        ],
        'products': [
          {'id': 1, 'name': 'Business Hosting', 'current': true},
          {'id': 2, 'name': 'Business Plus', 'current': false},
        ],
        'can_edit': true,
        'edit': {
          'domain': 'ananya.design',
          'username': 'ananyad',
          'dedicated_ip': '',
          'assigned_ips': '',
          'server_id': 2,
          'regdate': '2025-03-14',
          'nextduedate': '2027-03-14',
          'billingcycle': 'Annually',
          'firstpaymentamount': '6999.00',
          'recurringamount': '6999.00',
          'paymentmethod': 'razorpay',
          'overideautosuspend': false,
          'overidesuspenduntil': '',
          'notes': 'Moved from shared plan in March.',
        },
        'billing_cycles': ['Free Account', 'One Time', 'Monthly', 'Quarterly', 'Semi-Annually', 'Annually', 'Biennially', 'Triennially'],
        'servers': [
          {'id': 1, 'name': 'cp1.examplehost.in', 'hostname': 'cp1.examplehost.in', 'disabled': false},
          {'id': 2, 'name': 'cp2.examplehost.in', 'hostname': 'cp2.examplehost.in', 'disabled': false},
        ],
        'gateways': [
          {'module': 'razorpay', 'name': 'Razorpay'},
          {'module': 'banktransfer', 'name': 'Bank Transfer'},
        ],
      };
  }
  return null;
}

/// mobile_invoice_detail in the connector's shape: lines inside `invoice`, the ledger and flags.
Map<String, dynamic> _invoiceDetail(int id) {
  final draft = id == 20512;
  return {
    'status': 'success',
    'invoice': {
      'id': id,
      'invoicenum': '$id',
      'client_id': 1,
      'client_name': draft ? 'Neha Kulkarni' : 'Rohit Sharma',
      'client_email': draft ? 'neha@kulkarni.in' : 'rohit@sharmatraders.in',
      'date': draft ? 'Dec 04, 2026' : 'Nov 21, 2026',
      'due_date': draft ? 'Dec 11, 2026' : 'Nov 28, 2026',
      'date_paid': '—',
      'subtotal': draft ? '2,398.00' : '1,499.00',
      'credit': '0.00',
      'tax': '0.00',
      // As the connector sends them (6.7.4): amounts in the client's currency, and the client link.
      'subtotal_display': draft ? '₹2,398.00' : '₹1,499.00',
      'credit_display': '₹0.00',
      'tax_display': '₹0.00',
      'total_display': draft ? '₹2,398.00' : '₹1,499.00',
      'balance_display': draft ? '₹2,398.00' : '₹999.00',
      'amount_paid_display': draft ? '₹0.00' : '₹500.00',
      'currency_code': 'INR',
      'client_link': 'https://clients.examplehost.in/viewinvoice.php?id=$id',
      'total': draft ? '2,398.00' : '1,499.00',
      'status': draft ? 'Draft' : 'Unpaid',
      'payment_method': draft ? 'banktransfer' : 'razorpay',
      'notes': '',
      'items': draft
          ? [
              {'id': 1, 'description': 'Starter Hosting - kulkarni.in (04/12/2026 - 03/12/2027)', 'amount': '1,499.00', 'amount_display': '₹1,499.00', 'amount_raw': 1499.0, 'type': 'Hosting', 'taxed': false},
              {'id': 2, 'description': 'Domain registration - kulkarni.in - 1 year', 'amount': '899.00', 'amount_display': '₹899.00', 'amount_raw': 899.0, 'type': 'DomainRegister', 'taxed': false},
            ]
          : [
              {'id': 3, 'description': 'Starter Hosting - sharmatraders.in (28/11/2026 - 27/12/2026)', 'amount': '1,499.00', 'amount_display': '₹1,499.00', 'amount_raw': 1499.0, 'type': 'Hosting', 'taxed': false},
            ],
      'balance': draft ? '2,398.00' : '999.00',
      'amount_paid': draft ? '0.00' : '500.00',
      'transactions': draft
          ? []
          : [
              {'id': 9, 'date': 'Dec 01, 2026', 'kind': 'payment', 'gateway': 'Razorpay', 'transid': 'pay_NX2k81Lq', 'amount': '500.00', 'amount_display': '₹500.00', 'fees': '11.80', 'description': 'Invoice Payment'},
            ],
      'date_raw': draft ? '2026-12-04' : '2026-11-21',
      'due_date_raw': draft ? '2026-12-11' : '2026-11-28',
      'is_draft': draft,
      'can_edit': draft,
      'can_publish': draft,
      'can_take_payment': !draft,
      'can_cancel': true,
      'can_reissue': !draft,
    },
  };
}

Map<String, dynamic> _fixture(String action, Map<String, String> q) {
  const ok = {'status': 'success'};
  switch (action) {
    case 'mobile_poll':
      return {
        ...ok,
        'urgent_summons_count': 1,
        'sessions': [
          _session(1, 'Rohit Sharma', 'sharmatraders.in', '/clientarea', 'active', 'requested', 'I paid by UPI ten minutes ago and it still says suspended', '1m', registered: true),
          _session(2, 'Meera Kapoor', 'kapoorbakes.in', '/clientarea/emails', 'taken_over', 'none', 'Okay, trying the new mailbox password now', '3m', mine: true, registered: true),
          _session(3, 'Ananya Iyer', 'ananya.design', '/knowledgebase', 'active', 'none', 'How do I point my domain to Cloudflare?', '4m', typing: 'is it the nameservers or the A rec', registered: true),
          _session(4, 'Guest Visitor', 'examplehost.in', '/pricing/vps', 'active', 'none', 'Do you have NVMe VPS plans in Mumbai?', '6m'),
          _session(5, 'Vikram Joshi', 'techjoshi.dev', '/clientarea', 'active', 'none', 'WordPress contact form emails are not arriving', '9m', registered: true),
        ],
      };
    case 'mobile_chat_history':
      return {
        ...ok,
        'session_status': 'active',
        'can_send_images': true,
        'typing': {'is_typing': true, 'preview': 'paid 2:10 pm, upi ref ends 4471'},
        'messages': [
          {'id': 1, 'sender_type': 'system', 'text': 'Chat started on sharmatraders.in/clientarea · 14:02', 'time_format': '14:02'},
          {'id': 2, 'sender_type': 'client', 'sender_name': 'Rohit Sharma', 'text': 'Hi, my website is showing account suspended', 'time_format': '14:02'},
          {'id': 3, 'sender_type': 'ai', 'sender_name': 'Sahdev AI', 'text': 'I can see invoice #20481 for 1,499.00 was due on 28 Nov and the hosting was suspended on 1 Dec. If you paid recently, it can take a few minutes to update.', 'time_format': '14:02'},
          {'id': 4, 'sender_type': 'client', 'sender_name': 'Rohit Sharma', 'text': 'I paid by UPI ten minutes ago, still suspended. Talk to a person please', 'time_format': '14:05', 'images': ['4-0']},
          {'id': 5, 'sender_type': 'system', 'text': 'Rohit asked for a person · AI paused', 'time_format': '14:05'},
          {'id': 6, 'sender_type': 'admin', 'sender_name': 'Aarav', 'text': 'Hi Rohit, checking your payment now. One minute.', 'time_format': '14:06'},
        ],
      };
    case 'mobile_tickets':
      return {
        ...ok,
        'total': 6,
        'counts': {'awaiting_reply': 3, 'customer_reply': 1, 'open': 2, 'in_progress': 1, 'on_hold': 1, 'answered': 4, 'closed': 40, 'total': 52},
        // WHMCS's own views, as the connector lists them (tblticketstatuses order).
        'filters': [
          {'key': 'awaiting_reply', 'label': 'Awaiting Reply', 'count': 3},
          {'key': 'active', 'label': 'All Active', 'count': 9},
          {'key': 'flagged', 'label': 'My Flagged', 'count': 1},
          {'key': 'open', 'label': 'Open', 'count': 2},
          {'key': 'answered', 'label': 'Answered', 'count': 4},
          {'key': 'customer_reply', 'label': 'Customer-Reply', 'count': 1},
          {'key': 'on_hold', 'label': 'On Hold', 'count': 1},
          {'key': 'in_progress', 'label': 'In Progress', 'count': 1},
          {'key': 'closed', 'label': 'Closed', 'count': 40},
          {'key': 'all', 'label': 'Any Status', 'count': 52},
        ],
        'statuses': [
          {'title': 'Open', 'color': '#779500'},
          {'title': 'Answered', 'color': '#000000'},
          {'title': 'Customer-Reply', 'color': '#ff0000'},
          {'title': 'In Progress', 'color': '#cc0000'},
          {'title': 'On Hold', 'color': '#224488'},
          {'title': 'Closed', 'color': '#888888'},
        ],
        'tickets': [
          {
            ..._ticket(48213, 'Website down: 500 error after a plugin update', 'Ananya Iyer', 'Technical', 'Customer-Reply', 'High', '12m', true),
            'assigned_staff': 'Aarav Mehta',
            'insight': {'sentiment_score': 8, 'sentiment_label': 'Negative', 'urgency': 'Critical', 'client_tone': 'Frustrated', 'ticket_summary': 'Shop shows a critical error after this morning\'s plugin update; orders are failing. Client wants it fixed now.', 'admin_reply_count': 1, 'last_admin_name': 'Aarav Mehta', 'analyzed_at': '2026-12-13 09:55', 'tags': ['ai-site-down', 'ai-needs-human']},
          },
          {
            ..._ticket(48209, 'Need a GST invoice for November', 'Meera Kapoor', 'Billing', 'Customer-Reply', 'Medium', '41m', true),
            'insight': {'sentiment_score': 2, 'sentiment_label': 'Positive', 'urgency': 'Low', 'client_tone': 'Polite', 'ticket_summary': 'Asks for a GST invoice for the November renewal.', 'tags': []},
          },
          _ticket(48188, 'Charged twice for the domain renewal', 'Farhan Ali', 'Billing', 'Open', 'High', '1d', true),
          _ticket(48207, 'Emails from our site land in Gmail spam', 'Vikram Joshi', 'Technical', 'In Progress', 'Medium', '1h', false),
        ],
      };
    case 'mobile_ticket_detail':
      return {
        ...ok,
        'can_send_images': true,
        'ticket': {
          'id': 48213,
          'tid': 'WXT-482130',
          'subject': 'Website down: 500 error after a plugin update',
          'status': 'Customer-Reply',
          'priority': 'High',
          'department': 'Technical Support',
          'client_name': 'Ananya Iyer',
          'client_email': 'hello@ananya.design',
          'userid': 10417,
          'is_awaiting_reply': true,
          'assigned_staff': 'Aarav Mehta',
          'flag': 1,
        },
        'thread': [
          {'id': 1, 'sender_name': 'Ananya Iyer', 'date': 'today 09:52', 'message': 'Hi, after updating plugins this morning the site only shows **There has been a critical error**. The shop is down and orders are coming in. Please help urgently.', 'is_staff': false, 'images': ['t48213-0']},
          {'id': 2, 'sender_name': 'Aarav Mehta', 'date': 'today 09:58', 'message': 'Checked the error log: `cache-pro/loader.php` line 88. Probably the plugin update.', 'is_staff': true, 'is_note': true},
        ],
        'departments': [
          {'id': 1, 'name': 'Technical Support'},
          {'id': 2, 'name': 'Billing'},
        ],
'statuses': [
          {'title': 'Open', 'color': '#779500'},
          {'title': 'Answered', 'color': '#000000'},
          {'title': 'Customer-Reply', 'color': '#ff0000'},
          {'title': 'In Progress', 'color': '#cc0000'},
          {'title': 'On Hold', 'color': '#224488'},
          {'title': 'Closed', 'color': '#888888'},
        ],
        'staff_list': [
          {'id': 1, 'name': 'Aarav Mehta'},
          {'id': 2, 'name': 'Neha Kulkarni'},
        ],
        'signature': 'Aarav Mehta\nExampleHost Support',
      };
    case 'mobile_ticket_ai_analyze':
      return {
        ...ok,
        'root_cause': 'The Cache Pro plugin updated at 09:41 and now stops PHP with a fatal error in loader.php line 88.',
        'internal_action_plan': 'Rename the cache-pro plugin folder to disable it, confirm the shop loads, then roll the plugin back one version.',
        'client_reply': 'Hi Ananya, thanks for the quick details.\n\nThe site stopped because the Cache Pro plugin updated this morning and now ends PHP with an error.\n\nTo bring the shop back now, open File Manager, rename wp-content/plugins/cache-pro to cache-pro-off, then reload the site.\n\nReply here once it loads and I will help you update the plugin safely.',
        'reply_notes': 'Confirm the plugin name in the client\'s File Manager before sending.',
        'risk_level': 'Low',
        'score': 91,
        'cached': false,
      };
    case 'mobile_clients':
      return {
        ...ok,
        'clients': [
          _client(10432, 'Rohit Sharma', 'Sharma Traders', 'rohit@sharmatraders.in', 1, 1, 1),
          _client(10417, 'Ananya Iyer', 'Ananya Design Studio', 'hello@ananya.design', 2, 0, 2),
          _client(10388, 'Meera Kapoor', 'Kapoor Bakes', 'orders@kapoorbakes.in', 1, 0, 1),
          _client(10351, 'Vikram Joshi', 'Individual', 'vikram@techjoshi.dev', 3, 1, 1),
          _client(10299, 'Farhan Ali', 'Ali Foods', 'farhan@alifoods.com', 2, 2, 1),
        ],
      };
    case 'mobile_client_detail':
      return {
        ...ok,
        'client': {'id': 10417, 'name': 'Ananya Iyer', 'company': 'Ananya Design Studio', 'email': 'hello@ananya.design', 'phone': '+91 98450 00000', 'status': 'Active', 'credit': '500.00', 'unpaid_total': '0.00'},
        'services': [
          {'id': 1, 'domain': 'ananya.design', 'product_name': 'Business Hosting', 'domainstatus': 'Active'},
        ],
        'tickets': [
          {'id': 48213, 'tid': 'WXT-482130', 'title': 'Website down: 500 error after a plugin update', 'status': 'Customer-Reply'},
        ],
        'invoices': [
          {'id': 20466, 'invoicenum': '20466', 'total': '6,999.00', 'duedate': '2026-11-12', 'status': 'Paid'},
        ],
        'notes': [
          {'note': 'Runs a busy online shop. Treat site-down tickets as urgent.', 'admin_name': 'Priya', 'date': '2026-03-03'},
        ],
      };
    case 'mobile_services':
      return {
        ...ok,
        'services': [
          _service(1, 'ananya.design', 'Business Hosting', 'Ananya Iyer', 'Active', '6,999.00', 'Annually', '2027-03-14'),
          _service(2, 'sharmatraders.in', 'Starter Hosting', 'Rohit Sharma', 'Suspended', '1,499.00', 'Monthly', '2026-11-28'),
          _service(3, 'techjoshi.dev', 'VPS 4 GB Mumbai', 'Vikram Joshi', 'Active', '749.00', 'Monthly', '2026-12-09'),
          _service(4, 'newshop.kavyarao.in', 'Starter Hosting', 'Kavya Rao', 'Pending', '1,499.00', 'Monthly', '2026-12-06'),
        ],
      };
    case 'mobile_invoices':
      return {
        ...ok,
        'total': 4,
        'invoices': [
          _invoice(20481, 'Rohit Sharma', '1,499.00', '2026-11-28', 'Unpaid', overdue: true),
          _invoice(20477, 'Farhan Ali', '2,360.00', '2026-11-25', 'Unpaid', overdue: true),
          _invoice(20502, 'Vikram Joshi', '749.00', '2026-12-09', 'Unpaid'),
          _invoice(20510, 'Kavya Rao', '1,499.00', '2026-12-06', 'Unpaid'),
          _invoice(20512, 'Neha Kulkarni', '2,398.00', '2026-12-11', 'Draft'),
        ],
      };
    case 'mobile_invoice_detail':
      return _invoiceDetail(int.tryParse(q['invoice_id'] ?? '') ?? 20481);
    case 'mobile_canned_responses':
      return {
        ...ok,
        'responses': [
          {'id': 1, 'title': 'Payment received', 'shortcut': '/paid', 'content': 'Thank you, your payment is in. The service comes back within a few minutes.'},
          {'id': 2, 'title': 'Need a screenshot', 'shortcut': '/shot', 'content': 'Could you send a screenshot of the error you see?'},
        ],
      };
    case 'mobile_chat_image':
    case 'mobile_ticket_image':
      return {...ok, 'data': base64Encode(File('assets/images/logo.png').readAsBytesSync())};
    default:
      return {...ok};
  }
}

Map<String, dynamic> _session(int id, String name, String domain, String page, String status, String summon, String last, String ago,
        {bool mine = false, bool registered = false, String typing = ''}) =>
    {
      'id': id,
      'uuid': 'u$id',
      'title': name,
      'status': status,
      'summon_status': summon,
      'is_my_chat': mine,
      'client': {'id': registered ? id : 0, 'name': name, 'email': '', 'is_registered': registered},
      'source': {'domain': domain, 'page': page},
      'typing': {'is_typing': typing.isNotEmpty, 'preview': typing},
      'last_message': {'id': 1, 'sender_type': 'client', 'text': last, 'time_ago': ago},
      'unread_count': id == 1 ? 2 : 0,
    };

Map<String, dynamic> _ticket(int id, String title, String client, String dept, String status, String priority, String ago, bool awaiting) => {
      'id': id,
      'tid': '$id',
      'title': title,
      'client_name': client,
      'department': dept,
      'status': status,
      'priority': priority,
      'last_reply': ago,
      'is_awaiting_reply': awaiting,
    };

Map<String, dynamic> _client(int id, String name, String company, String email, int services, int unpaid, int tickets) => {
      'id': id,
      'name': name,
      'company': company,
      'email': email,
      'status': 'Active',
      'active_services': services,
      'unpaid_invoices': unpaid,
      'open_tickets': tickets,
    };

Map<String, dynamic> _service(int id, String domain, String product, String client, String status, String price, String cycle, String due) => {
      'id': id,
      'domain': domain,
      'product_name': product,
      'client_name': client,
      'client_id': 10417,
      'status': status,
      'price': price,
      'billing_cycle': cycle,
      'next_due_date': due,
      'server_hostname': 'cp2.examplehost.in',
      'server_ip': '203.0.113.24',
      'username': 'ananyad',
      'nameserver1': 'ns1.examplehost.in',
      'nameserver2': 'ns2.examplehost.in',
      'disk_usage': 8400,
      'disk_limit': 20480,
      'bw_usage': 18400,
      'bw_limit': 102400,
      'has_sso': true,
    };

Map<String, dynamic> _invoice(int id, String client, String total, String due, String status, {bool overdue = false}) => {
      'id': id,
      'invoice_num': '$id',
      'client_name': client,
      'total': total,
      'total_display': '₹$total',
      'currency_code': 'INR',
      'due_date': due,
      'date': '2026-11-21',
      'status': status,
      'is_overdue': overdue,
    };

class _FakeOverrides extends HttpOverrides {
  @override
  HttpClient createHttpClient(SecurityContext? context) => _FakeClient();
}

class _FakeClient implements HttpClient {
  @override
  Future<HttpClientRequest> openUrl(String method, Uri url) async => _FakeRequest(url);
  @override
  Future<HttpClientRequest> postUrl(Uri url) async => _FakeRequest(url);
  @override
  Future<HttpClientRequest> getUrl(Uri url) async => _FakeRequest(url);
  @override
  bool autoUncompress = true;
  @override
  Duration? connectionTimeout;
  @override
  Duration idleTimeout = const Duration(seconds: 15);
  @override
  String? userAgent;
  @override
  void close({bool force = false}) {}
  @override
  dynamic noSuchMethod(Invocation invocation) => null;
}

class _FakeRequest implements HttpClientRequest {
  final Uri url;
  final _body = <int>[];
  _FakeRequest(this.url);

  @override
  final HttpHeaders headers = _FakeHeaders();
  @override
  bool followRedirects = true;
  @override
  int maxRedirects = 5;
  @override
  int contentLength = -1;
  @override
  bool persistentConnection = true;
  @override
  bool bufferOutput = true;
  @override
  Encoding encoding = utf8;

  @override
  void add(List<int> data) => _body.addAll(data);
  @override
  Future addStream(Stream<List<int>> stream) => stream.forEach(_body.addAll);
  @override
  Future<HttpClientResponse> close() async {
    final q = Map<String, String>.from(url.queryParameters);
    final action = q['action'] ?? '';
    return _FakeResponse(utf8.encode(jsonEncode(_fixture(action, q))));
  }

  @override
  Future<HttpClientResponse> get done => close();
  @override
  dynamic noSuchMethod(Invocation invocation) => null;
}

class _FakeHeaders implements HttpHeaders {
  final _map = <String, List<String>>{};
  @override
  void set(String name, Object value, {bool preserveHeaderCase = false}) => _map[name] = ['$value'];
  @override
  void add(String name, Object value, {bool preserveHeaderCase = false}) => (_map[name] ??= []).add('$value');
  @override
  void forEach(void Function(String name, List<String> values) action) => _map.forEach(action);
  @override
  List<String>? operator [](String name) => _map[name];
  @override
  String? value(String name) => _map[name]?.first;
  @override
  dynamic noSuchMethod(Invocation invocation) => null;
}

class _FakeResponse extends Stream<List<int>> implements HttpClientResponse {
  final List<int> bytes;
  _FakeResponse(this.bytes);

  @override
  final HttpHeaders headers = (_FakeHeaders()..set('content-type', 'application/json; charset=utf-8'));
  @override
  int get statusCode => 200;
  @override
  String get reasonPhrase => 'OK';
  @override
  int get contentLength => bytes.length;
  @override
  bool get isRedirect => false;
  @override
  bool get persistentConnection => false;
  @override
  List<RedirectInfo> get redirects => const [];
  @override
  HttpClientResponseCompressionState get compressionState => HttpClientResponseCompressionState.notCompressed;

  @override
  StreamSubscription<List<int>> listen(void Function(List<int>)? onData, {Function? onError, void Function()? onDone, bool? cancelOnError}) =>
      Stream<List<int>>.fromIterable([bytes]).listen(onData, onError: onError, onDone: onDone, cancelOnError: cancelOnError);

  @override
  dynamic noSuchMethod(Invocation invocation) => null;
}

Future<void> _loadFonts() async {
  Future<void> load(String family, List<String> files) async {
    final loader = FontLoader(family);
    for (final f in files) {
      final bytes = File(f).readAsBytesSync();
      loader.addFont(Future.value(ByteData.view(Uint8List.fromList(bytes).buffer)));
    }
    await loader.load();
  }

  // The app's own bundled fonts, plus Material icons from the Flutter SDK running this test.
  const fonts = 'assets/fonts';
  final inter = ['$fonts/Inter-Regular.ttf', '$fonts/Inter-Medium.ttf', '$fonts/Inter-SemiBold.ttf', '$fonts/Inter-Bold.ttf'];
  await load('Inter', inter);
  await load('Roboto', inter);
  await load('GeistMono', ['$fonts/GeistMono-Regular.ttf', '$fonts/GeistMono-Medium.ttf', '$fonts/GeistMono-SemiBold.ttf']);
  // The test engine runs from bin/cache/artifacts/engine/<platform>/; the icon font sits beside it.
  final artifacts = File(Platform.resolvedExecutable).parent.parent.parent.path;
  await load('MaterialIcons', ['$artifacts/material_fonts/materialicons-regular.otf']);
}

Widget _app(Widget home, AuthProvider auth, {bool dark = false, bool amoled = false}) {
  return MultiProvider(
    providers: [
      ChangeNotifierProvider(create: (_) => ThemeProvider()..init()),
      ChangeNotifierProvider.value(value: auth),
      ChangeNotifierProvider(create: (_) => QueueProvider()),
      ChangeNotifierProvider(create: (_) => ChatProvider()),
      ChangeNotifierProvider(create: (_) => TicketProvider()),
    ],
    // The accent (Settings › Colors) comes from the provider; the Sahdev orange gives the same themes.
    child: Consumer<ThemeProvider>(
      builder: (_, tp, __) => MaterialApp(
        debugShowCheckedModeBanner: false,
        theme: tp.lightTheme,
        darkTheme: amoled ? ThemeConfig.amoledTheme : tp.darkTheme,
        themeMode: dark || amoled ? ThemeMode.dark : ThemeMode.light,
        home: home,
      ),
    ),
  );
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUpAll(() async {
    if (!_run) return;
    await _loadFonts();
  });

  setUp(() {
    // flutter_local_notifications 23 registers its Android side through the plugin registrant,
    // which tests do not run.
    AndroidFlutterLocalNotificationsPlugin.registerWith();
    HttpOverrides.global = _FakeOverrides();
    OpsClient.override = (action, params, post) async {
      final data = _opsFixture(action);
      return data == null ? ApiResponse(success: false, message: 'No sample for $action') : ApiResponse(success: true, data: data);
    };
    FlutterSecureStorage.setMockInitialValues({});
    SharedPreferences.setMockInitialValues({
      'whmcs_url': 'https://clients.examplehost.in',
      'mobile_token': 'sample-token',
      'admin_user_json': jsonEncode({'id': 1, 'username': 'aarav', 'name': 'Aarav Mehta', 'email': 'aarav@examplehost.in'}),
      'is_staff_online': false,
      'pref_alert_mode': 'ringing',
    });
    final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
    for (final ch in ['xyz.luan/audioplayers', 'xyz.luan/audioplayers.global', 'vibration', 'plugins.flutter.io/path_provider']) {
      messenger.setMockMethodCallHandler(MethodChannel(ch), (_) async => 1);
    }
    messenger.setMockMethodCallHandler(const MethodChannel('dexterous.com/flutter/local_notifications'), (_) async => true);
    messenger.setMockMethodCallHandler(const MethodChannel('com.sahdev.ai/system'), (_) async => true);
  });

  Future<void> shot(WidgetTester tester, String name, Widget home, {bool dark = false, bool amoled = false, Future<void> Function()? then}) async {
    // audioplayers 6 opens event streams no test engine answers; that error says nothing about the screen.
    final report = FlutterError.onError;
    FlutterError.onError = (details) {
      if (details.exception is MissingPluginException) return;
      report?.call(details);
    };
    addTearDown(() => FlutterError.onError = report);
    debugDisableShadows = false; // draw real shadows instead of the test outline
    addTearDown(() => debugDisableShadows = true);
    tester.view.physicalSize = const Size(780, 1688);
    tester.view.devicePixelRatio = 2.0;
    addTearDown(tester.view.reset);
    // The app signs in before showing a screen (SplashScreen); do the same here.
    final auth = AuthProvider();
    await auth.init();
    await tester.pumpWidget(_app(home, auth, dark: dark, amoled: amoled));
    await tester.pump(const Duration(milliseconds: 300));
    await tester.runAsync(() => Future.delayed(const Duration(milliseconds: 400)));
    await tester.pump(const Duration(milliseconds: 400));
    if (then != null) await then();
    await tester.pump(const Duration(seconds: 2));
    await expectLater(find.byType(MaterialApp), matchesGoldenFile('out/$name.png'));
    BackgroundService().stopPolling();
    await tester.pumpWidget(const SizedBox());
    await tester.pump(const Duration(seconds: 3));
  }

  // A picture is read, then decoded, both outside the test's own clock.
  Future<void> settlePictures(WidgetTester tester) async {
    for (var i = 0; i < 3; i++) {
      await tester.runAsync(() => Future.delayed(const Duration(milliseconds: 200)));
      await tester.pump(const Duration(milliseconds: 100));
    }
  }

  Future<void> tapText(WidgetTester tester, String text) async {
    await tester.tap(find.text(text).first);
    await tester.pump(const Duration(milliseconds: 300));
    await tester.runAsync(() => Future.delayed(const Duration(milliseconds: 300)));
    await tester.pump(const Duration(milliseconds: 800));
  }

  // App 2.2.1: notification choices, colours and the Get started pages.
  Future<void> accent(String key) async => (await SharedPreferences.getInstance()).setString('app_accent', key);
  Future<void> departments() async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString('notify_departments', jsonEncode([
      {'id': 1, 'name': 'Sales'},
      {'id': 2, 'name': 'Technical support'},
      {'id': 3, 'name': 'Billing'},
    ]));
    await prefs.setBool('notify_server_applies', true);
    await prefs.setStringList('notify_departments_off', ['3']);
  }

  testWidgets('notifications', (t) async {
    await departments();
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(
        const MethodChannel('com.sahdev.ai/system'), (c) async => c.method == 'quietMode' ? 'dnd' : true);
    await shot(t, '40-notifications-light', const NotificationSettingsScreen());
  }, skip: !_run);
  testWidgets('notifications dark', (t) async {
    await departments();
    await shot(t, '41-notifications-dark', const NotificationSettingsScreen(), dark: true);
  }, skip: !_run);
  testWidgets('notifications summon sheet', (t) async {
    await departments();
    await shot(t, '40b-notifications-summon-sheet', const NotificationSettingsScreen(), then: () async {
      await t.tap(find.byKey(const Key('alert-summons')));
      await t.pump(const Duration(seconds: 1));
    });
  }, skip: !_run);
  testWidgets('notifications tickets sheet dark', (t) async {
    await departments();
    await shot(t, '41b-notifications-tickets-sheet-dark', const NotificationSettingsScreen(), dark: true, then: () async {
      await t.tap(find.byKey(const Key('alert-tickets')));
      await t.pump(const Duration(seconds: 1));
    });
  }, skip: !_run);
  testWidgets('colors light', (t) => shot(t, '42-colors-light', const ColorSettingsScreen()), skip: !_run);
  testWidgets('colors spectrum dark', (t) async {
    await accent('spectrum');
    await shot(t, '43-colors-spectrum-dark', const ColorSettingsScreen(), dark: true);
  }, skip: !_run);
  testWidgets('custom color', (t) => shot(t, '44-custom-color', const ColorSettingsScreen(), then: () async {
        await t.tap(find.byKey(const Key('accent-custom')));
        await t.pump(const Duration(milliseconds: 800));
      }), skip: !_run);
  testWidgets('home spectrum', (t) async {
    await accent('spectrum');
    await shot(t, '45-home-spectrum-light', const HomeShell(initialTab: 1));
  }, skip: !_run);
  testWidgets('home sunset dark', (t) async {
    await accent('sunset');
    await shot(t, '46-home-sunset-dark', const HomeShell(), dark: true);
  }, skip: !_run);
  testWidgets('home ocean', (t) async {
    await accent('ocean');
    await shot(t, '47-home-ocean-light', const HomeShell(initialTab: 1));
  }, skip: !_run);
  for (final dark in [false, true]) {
    final m = dark ? 'dark' : 'light';
    for (final page in [0, 1, 2]) {
      testWidgets('get started $page $m', (t) => shot(t, '5$page-get-started-${page + 1}-$m', const GetStartedScreen(), dark: dark, then: () async {
            for (var i = 0; i < page; i++) {
              await t.tap(find.byKey(const Key('get-started-next')));
              // Frame by frame: one long pump only starts the slide.
              for (var f = 0; f < 30; f++) {
                await t.pump(const Duration(milliseconds: 16));
              }
            }
          }), skip: !_run);
    }
  }

  // AMOLED: pure black grounds, once each for a list, a ticket and the account sheet.
  testWidgets('amoled tickets', (t) => shot(t, '31-amoled-tickets', const HomeShell(initialTab: 1), amoled: true), skip: !_run);
  testWidgets('amoled ticket', (t) => shot(t, '32-amoled-ticket', const TicketDetailScreen(ticketId: 48213), amoled: true), skip: !_run);
  testWidgets('theme menu', (t) => shot(t, '33-theme-menu', const HomeShell(), then: () async {
        await t.tap(find.byTooltip('Account and settings').first);
        await t.pump(const Duration(milliseconds: 800));
        await t.tap(find.byTooltip('Theme: System').first);
        await t.pump(const Duration(milliseconds: 600));
      }), skip: !_run);

  for (final dark in [false, true]) {
    final m = dark ? 'dark' : 'light';
    testWidgets('pair $m', (t) => shot(t, '01-pair-$m', const LoginScreen(), dark: dark), skip: !_run);
    testWidgets('chats $m', (t) => shot(t, '02-chats-$m', const HomeShell(), dark: dark), skip: !_run);
    testWidgets('chat $m', (t) => shot(t, '03-chat-$m', const ChatScreen(sessionId: 1, sessionUuid: 'u1', clientName: 'Rohit Sharma', initialTakenOver: false, clientId: 1), dark: dark, then: () => settlePictures(t)), skip: !_run);
    testWidgets('chat canned $m', (t) => shot(t, '37-chat-canned-$m', const ChatScreen(sessionId: 1, sessionUuid: 'u1', clientName: 'Rohit Sharma', initialTakenOver: true, clientId: 1), dark: dark, then: () async {
      await t.enterText(find.byType(TextField).last, '/');
      await settlePictures(t);
    }), skip: !_run);
    testWidgets('copilot $m', (t) => shot(t, '38-copilot-$m', const CopilotScreen(), dark: dark), skip: !_run);
    testWidgets('copilot menu $m', (t) => shot(t, '38b-copilot-menu-$m', const CopilotScreen(), dark: dark, then: () async {
      await t.tap(find.byKey(const Key('copilot-menu')));
      await t.pump();
    }), skip: !_run);
    testWidgets('changes $m', (t) => shot(t, '39-changes-$m', const ChangesScreen(), dark: dark), skip: !_run);
    testWidgets('tickets $m', (t) => shot(t, '04-tickets-$m', const HomeShell(initialTab: 1), dark: dark), skip: !_run);
    testWidgets('ticket $m', (t) => shot(t, '05-ticket-$m', const TicketDetailScreen(ticketId: 48213), dark: dark, then: () => settlePictures(t)), skip: !_run);
    // Brings [text] to the top of the list (clear of the reply bar) and taps it. A lazy list builds
    // rows below the screen, so "found" alone does not mean on screen.
    Future<void> reveal(WidgetTester t, String text, {bool tap = true}) async {
      await t.scrollUntilVisible(find.text(text), 200, scrollable: find.byType(Scrollable).first);
      await t.ensureVisible(find.text(text).first);
      await t.pump(const Duration(milliseconds: 300));
      if (tap) await tapText(t, text);
    }

    // The AI panel starts closed: open it first.
    Future<void> openAi(WidgetTester t) => reveal(t, 'Sahdev AI');

    testWidgets('ticket ai $m', (t) => shot(t, '06-ticket-ai-$m', const TicketDetailScreen(ticketId: 48213), dark: dark, then: () async {
          await openAi(t);
          await reveal(t, 'Draft a reply');
        }), skip: !_run);
    testWidgets('ticket ai summary $m', (t) => shot(t, '28-ticket-ai-summary-$m', const TicketDetailScreen(ticketId: 48213), dark: dark, then: () async {
          await openAi(t);
          await tapText(t, 'Summary');
          await t.scrollUntilVisible(find.text('Update'), 200, scrollable: find.byType(Scrollable).first);
        }), skip: !_run);
    testWidgets('ticket ai checks $m', (t) => shot(t, '29-ticket-ai-checks-$m', const TicketDetailScreen(ticketId: 48213), dark: dark, then: () async {
          await openAi(t);
          await tapText(t, 'Checks');
          await t.scrollUntilVisible(find.text('Run the checks again'), 200, scrollable: find.byType(Scrollable).first);
        }), skip: !_run);
    testWidgets('ticket insert $m', (t) => shot(t, '30-ticket-insert-$m', const TicketDetailScreen(ticketId: 48213), dark: dark, then: () => tapText(t, 'Insert')), skip: !_run);
    testWidgets('ticket ai change $m', (t) => shot(t, '25-ticket-ai-change-$m', const TicketDetailScreen(ticketId: 48213), dark: dark, then: () async {
          await openAi(t);
          await reveal(t, 'Draft a reply');
          await reveal(t, 'Redraft', tap: false);
        }), skip: !_run);
    testWidgets('ticket edit $m', (t) => shot(t, '36-ticket-edit-$m', const TicketDetailScreen(ticketId: 48213), dark: dark, then: () async {
          await t.tap(find.byTooltip('Edit message').first);
          await t.pump(const Duration(milliseconds: 800));
        }), skip: !_run);
    testWidgets('order accept $m', (t) => shot(t, '35-order-accept-$m', const OrderDetailScreen(orderId: 1042), dark: dark, then: () => reveal(t, 'Accept')), skip: !_run);
    testWidgets('client edit $m', (t) => shot(t, '26-client-edit-$m', const ClientEditScreen(clientId: 4), dark: dark), skip: !_run);
    testWidgets('new ticket $m', (t) => shot(t, '34-new-ticket-$m', const Scaffold(body: SafeArea(child: CreateTicketModal(initialClientId: 1, initialClientName: 'Ananya Iyer'))), dark: dark, then: () async {
          await t.tap(find.widgetWithText(TextFormField, 'Message'));
          await t.pump(const Duration(milliseconds: 600));
        }), skip: !_run);
    testWidgets('away picker $m', (t) => shot(t, '27-away-$m', const SettingsScreen(), dark: dark, then: () async {
          // The sample settings start away: come back, then open the away choices.
          await t.tap(find.byType(FilledButton).first);
          await t.pump(const Duration(milliseconds: 600));
          await t.tap(find.byType(OutlinedButton).first);
          await t.pump(const Duration(milliseconds: 800));
        }), skip: !_run);
    testWidgets('clients $m', (t) => shot(t, '07-clients-$m', const HomeShell(initialTab: 2), dark: dark), skip: !_run);
    testWidgets('client profile $m', (t) => shot(t, '08-client-profile-$m', const HomeShell(initialTab: 2), dark: dark, then: () => tapText(t, 'Ananya Iyer')), skip: !_run);
    testWidgets('services $m', (t) => shot(t, '09-services-$m', const HomeShell(initialTab: 3), dark: dark), skip: !_run);
    testWidgets('service sheet $m', (t) => shot(t, '10-service-$m', const HomeShell(initialTab: 3), dark: dark, then: () => tapText(t, 'ananya.design')), skip: !_run);
    testWidgets('invoices $m', (t) => shot(t, '11-invoices-$m', const HomeShell(initialTab: 4), dark: dark), skip: !_run);
    testWidgets('settings $m', (t) => shot(t, '12-settings-$m', const SettingsScreen(), dark: dark), skip: !_run);
    testWidgets('help $m', (t) => shot(t, '13-help-$m', const HelpAndAboutScreen(), dark: dark), skip: !_run);
    // WHMCS admin screens from lib/features.
    testWidgets('account $m', (t) => shot(t, '14-account-$m', const HomeShell(), dark: dark, then: () async {
          await t.tap(find.byTooltip('Account and settings').first);
          await t.pump(const Duration(milliseconds: 800));
        }), skip: !_run);
    testWidgets('dashboard $m', (t) => shot(t, '15-dashboard-$m', const DashboardScreen(), dark: dark), skip: !_run);
    testWidgets('orders $m', (t) => shot(t, '16-orders-$m', const OrdersScreen(), dark: dark), skip: !_run);
    testWidgets('order $m', (t) => shot(t, '17-order-$m', const OrderDetailScreen(orderId: 1042), dark: dark), skip: !_run);
    testWidgets('domain $m', (t) => shot(t, '18-domain-$m', const DomainDetailScreen(domainId: 3), dark: dark), skip: !_run);
    testWidgets('search $m', (t) => shot(t, '19-search-$m', const SearchScreen(), dark: dark, then: () async {
          await t.enterText(find.byType(TextField).first, 'ananya');
          await t.pump(const Duration(milliseconds: 500));
          await t.runAsync(() => Future.delayed(const Duration(milliseconds: 200)));
          await t.pump(const Duration(milliseconds: 500));
        }), skip: !_run);
    testWidgets('payment $m', (t) => shot(t, '20-payment-$m', const InvoicePaymentScreen(invoiceId: 20481), dark: dark), skip: !_run);
    testWidgets('server commands $m', (t) => shot(t, '21-server-commands-$m', const ServiceActionsScreen(serviceId: 12), dark: dark), skip: !_run);
    // WHMCS 9 invoices and service editing.
    testWidgets('invoice $m', (t) => shot(t, '22-invoice-$m', const HomeShell(initialTab: 4), dark: dark, then: () => tapText(t, 'Rohit Sharma')), skip: !_run);
    testWidgets('invoice draft $m', (t) => shot(t, '23-invoice-draft-$m', const HomeShell(initialTab: 4), dark: dark, then: () => tapText(t, 'Neha Kulkarni')), skip: !_run);
    testWidgets('service edit $m', (t) => shot(t, '24-service-edit-$m', const ServiceEditScreen(serviceId: 12), dark: dark), skip: !_run);
  }
}
