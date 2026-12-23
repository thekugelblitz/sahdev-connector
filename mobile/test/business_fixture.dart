// Invented sample answers for the Business screens (example.test, "Client 1"): no real names or numbers.

const adminUrl = 'https://whmcs.example.test/admin/';

Map<String, dynamic> catalog({bool ready = true, bool unlocked = true}) => {
      'status': 'success',
      'v': 1,
      'unlocked': unlocked,
      'ready': ready,
      'as_of': '2026-12-23 04:05:11',
      'admin_url': adminUrl,
      'currencies': [
        {'id': 1, 'code': 'USD', 'prefix': r'$', 'suffix': ' USD', 'default': true},
        {'id': 2, 'code': 'EUR', 'prefix': '€', 'suffix': ' EUR', 'default': false},
      ],
      'views': [
        {'key': 'actual', 'label': 'Actual rates'},
        {'key': 'fixed', 'label': 'Fixed rate'},
        {'key': 'native', 'label': 'Per currency'},
      ],
      'periods': [30, 90, 365],
      'tabs': [
        {'key': 'brief', 'title': 'Brief', 'kind': 'report', 'locked': false},
        {'key': 'overview', 'title': 'Overview', 'kind': 'report', 'locked': false},
        {'key': 'inbox', 'title': 'Money to act on', 'kind': 'inbox', 'locked': false, 'count': 3},
        {'key': 'clients', 'title': 'Clients', 'kind': 'inbox', 'locked': false, 'count': 1, 'scope': 'clients'},
        {'key': 'ask', 'title': 'Ask', 'kind': 'report', 'locked': true},
      ],
      'run': {'state': ready ? 'idle' : 'running', 'last': '2026-12-23 04:05:11', 'step': 'Reading services', 'percent': ready ? 100 : 40},
    };

/// Every section kind, control type and action the app draws, and a few it must skip.
Map<String, dynamic> fullReport() => {
      'key': 'overview',
      'title': 'Overview',
      'as_of': '2026-12-23 04:05:11',
      'notices': [
        {'tone': 'info', 'text': 'History starts on 20 Dec 2026.'},
        {'tone': 'warn', 'text': 'Two clients have no currency.'},
      ],
      'controls': [
        {
          'key': 'show',
          'label': 'Show',
          'type': 'choice',
          'value': 'clients',
          'options': [
            {'value': 'clients', 'label': 'Clients'},
            {'value': 'products', 'label': 'Products'},
          ],
        },
        {
          'key': 'scope',
          'label': 'Applies to',
          'type': 'select',
          'value': 'all',
          'options': [
            {'value': 'all', 'label': 'Everything'},
            {'value': 'g3', 'label': 'Shared hosting'},
          ],
        },
        {'key': 'percent', 'label': 'Price rise', 'type': 'number', 'value': 10, 'min': 1, 'max': 100, 'step': 1, 'suffix': '%', 'hint': 'Between 1 and 100.'},
        {'key': 'from', 'label': 'From', 'type': 'date', 'value': '2027-02-01'},
        {'key': 'q', 'label': 'Your question', 'type': 'text', 'value': '', 'max': 200, 'placeholder': 'Which clients cost more than they pay?', 'button': 'Ask'},
        {'key': 'zoom', 'label': 'Unknown slider', 'type': 'slider', 'value': 3},
      ],
      'actions': [
        {'kind': 'draft', 'label': 'Draft the price notice', 'params': {'scope': 'all', 'percent': 10}},
        {'kind': 'export', 'label': 'Export everything'},
      ],
      'tiles': [
        {
          'key': 'mrr',
          'label': 'Recurring revenue',
          'value': {'d': r'$4,210.50', 'v': 4210.5},
          'sub': 'per month',
          'delta': {'d': '+3.2%', 'dir': 'up', 'tone': 'good', 'label': 'in 30 days'},
          'why': {'key': 'mrr_change', 'params': {'client': 1}},
        },
        {
          'key': 'churn',
          'label': 'Lost clients',
          'value': {'d': '2', 'v': 2, 'tone': 'bad'},
          'delta': {'d': '+1', 'dir': 'up', 'tone': 'bad', 'label': 'in 30 days'},
        },
        {'key': 'ltv', 'label': 'Client value', 'value': {'d': r'$0'}, 'state': 'collecting', 'sub': 'since 20 Dec'},
      ],
      'sections': [
        {
          'kind': 'chart',
          'key': 'trend',
          'title': 'Recurring revenue',
          'chart': {
            'type': 'line',
            'unit': {'prefix': r'$', 'suffix': '', 'decimals': 0},
            'x': ['2026-12-20', '2026-12-21', '2026-12-22', '2026-12-23'],
            'series': [
              {'name': 'Recurring revenue', 'values': [4190.1, null, 4200.0, 4210.5]},
            ],
            'marks': [
              {'x': '2026-12-22', 'label': 'Price change'}
            ],
          },
          'note': 'One point per day.',
        },
        {
          'kind': 'chart',
          'key': 'stack',
          'title': 'New and lost',
          'chart': {
            'type': 'bars',
            'unit': {'prefix': '', 'suffix': '', 'decimals': 0},
            'x': ['2026-10', '2026-11', '2026-12'],
            'series': [
              {'name': 'New', 'values': [5, 7, 4]},
              {'name': 'Lost', 'values': [-2, -1, -3]},
            ],
          },
        },
        {
          'kind': 'chart',
          'key': 'movement',
          'title': 'What changed in 30 days',
          'chart': {
            'type': 'waterfall',
            'unit': {'prefix': r'$', 'suffix': '', 'decimals': 0},
            'steps': [
              {'label': 'Start', 'value': 4080, 'kind': 'total'},
              {'label': 'New', 'value': 160, 'kind': 'delta'},
              {'label': 'Rate', 'value': -12.4, 'kind': 'delta', 'tone': 'muted'},
              {'label': 'Now', 'value': 4227.6, 'kind': 'total'},
            ],
          },
        },
        {
          'kind': 'chart',
          'key': 'radar',
          'title': 'Unknown chart type',
          'chart': {'type': 'radar'},
        },
        {
          'kind': 'table',
          'key': 'clients',
          'title': 'Biggest clients',
          'columns': [
            {'key': 'name', 'label': 'Client', 'type': 'text'},
            {'key': 'mrr', 'label': 'Monthly', 'type': 'money'},
            {'key': 'share', 'label': 'Share', 'type': 'percent'},
            {'key': 'domain', 'label': 'Main domain', 'type': 'mono'},
            {'key': 'tickets', 'label': 'Tickets', 'type': 'text'},
          ],
          'rows': [
            {
              'name': {'d': 'Client 1', 'href': 'clientssummary.php?userid=1'},
              'mrr': {'d': r'$850.00', 'v': 850},
              'share': {'d': '20%', 'v': 20},
              'domain': 'example.com',
              'tickets': {
                'd': '',
                'links': [
                  {'d': '#101', 'href': 'supporttickets.php?action=view&id=101'},
                  {'d': '#102', 'href': 'supporttickets.php?action=view&id=102'},
                ],
              },
            },
            {
              'name': 'Client 2',
              'mrr': {'d': r'$120.00', 'v': 120, 'tone': 'warn'},
              'share': 3,
              'domain': 'example.org',
              'tickets': '',
            },
          ],
          'total': 40,
          'page': 1,
          'per_page': 2,
          'note': 'Sorted by monthly amount.',
        },
        {
          'kind': 'table',
          'key': 'by_currency',
          'title': 'By currency',
          'columns': [
            {'key': 'code', 'label': 'Currency', 'type': 'text'},
            {'key': 'mrr', 'label': 'Monthly', 'type': 'money'},
          ],
          'rows': [],
          'empty': 'No recurring income yet.',
        },
        {
          'kind': 'text',
          'key': 'how',
          'title': 'How this is counted',
          'lines': ['Active services, each as a monthly amount.'],
          'by': 'Written by AI from the numbers on this page',
        },
        {'kind': 'carousel', 'key': 'x', 'title': 'Unknown section kind'},
      ],
    };

Map<String, dynamic> reportAnswer([Map<String, dynamic>? report]) => {'status': 'success', 'v': 1, 'report': report ?? fullReport()};

Map<String, dynamic> lockedAnswer() => {
      'status': 'success',
      'v': 1,
      'locked': {
        'feature': 'business_reports',
        'title': 'Money to act on',
        'text': 'Find accounts you host but do not bill.',
        'points': ['Server and billing match', 'Billing mistake watch'],
      },
    };

Map<String, dynamic> finding({int id = 15, String state = 'open', bool draft = true, String note = ''}) => {
      'id': id,
      'group': 'server',
      'kind': 'srv_after_cancel',
      'title': 'Cancelled in WHMCS, still on the server',
      'client': {'d': 'Client 1', 'href': 'clientssummary.php?userid=1'},
      'subject': 'example.com (exampleu) on web1',
      'amount': {'d': r'$850.00', 'v': 850, 'per': 'month'},
      'reasons': ['Cancelled in WHMCS', 'The account is still active on web1'],
      'next': 'Terminate the account on the server, or bill it again.',
      'links': [
        {'label': 'Open service', 'href': 'clientsservices.php?userid=1&id=77'}
      ],
      'why': null,
      'state': state,
      'first_seen': '2026-12-20',
      'last_seen': '2026-12-23',
      'note': note,
      'by': state == 'open' ? '' : 'Admin 1',
      'can_set': true,
      'draft': draft,
      'outcome': {'d': r'Renewed, $120.00 kept', 'tone': 'good'},
    };

Map<String, dynamic> findingsAnswer({String state = 'open', int total = 1, int perPage = 25}) => {
      'status': 'success',
      'v': 1,
      'summary': {
        'open': 3,
        'monthly': {'d': r'$420.50', 'v': 420.5},
        'once': {'d': r'$1,950.00', 'v': 1950},
        'fixed': {'count': 4, 'monthly': {'d': r'$61.00', 'v': 61}, 'once': {'d': r'$0.00', 'v': 0}, 'days': 30},
        'checked_at': '2026-12-23 04:05:40',
        'labels': {'monthly': 'Monthly income at risk'},
      },
      'groups': [
        {'key': 'server', 'title': 'Server and billing match', 'open': 2},
        {'key': 'billing', 'title': 'Billing mistakes', 'open': 1},
      ],
      'notes': ['web3: 7 of 8 billed accounts were not in the server\'s list.'],
      'state': state,
      'group': '',
      'total': total,
      'page': 1,
      'per_page': perPage,
      'items': [finding(state: state)],
    };

/// The "Ask" report with an answer: a lead text section above the tiles, one normal section below.
Map<String, dynamic> askReport() => {
      'key': 'ask',
      'title': 'Ask',
      'controls': [
        {'key': 'q', 'label': 'Your question', 'type': 'text', 'value': 'Which clients cost me more than they pay?', 'max': 200, 'button': 'Ask'},
      ],
      'tiles': [
        {'key': 'a', 'label': 'Clients checked', 'value': {'d': '42', 'v': 42}},
        {'key': 'b', 'label': 'Below cost', 'value': {'d': '3', 'v': 3, 'tone': 'bad'}},
      ],
      'sections': [
        {
          'kind': 'text',
          'key': 'answer',
          'title': 'Answer',
          'lead': true,
          'lines': ['Three clients cost more than they pay: Client 1, Client 2 and Client 3.', 'Client 1 is the largest gap, about 20 a month.'],
          'by': 'Written by AI from the numbers on this page',
        },
        {'kind': 'text', 'key': 'how', 'title': 'How this is counted', 'lines': ['Income minus support time at your hourly cost.']},
      ],
    };
