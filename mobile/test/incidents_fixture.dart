// Sample connector answers for the incident screens (shapes from IncidentFeed in the connector, 6.6.0).

Map<String, dynamic> incidentRow(int id, String label, String status, String title,
        {String server = 'Kaiser', String? lead, bool needsYou = false, bool canJoin = false, bool invited = false, int tickets = 0, String age = '12 min'}) =>
    {
      'id': id,
      'number': 'INC-20261204-${id}a1f',
      'title': title,
      'status': status,
      'label': label,
      'severity': 'High',
      'server_id': 3,
      'server_name': server,
      'lead_admin_id': lead == null ? null : 2,
      'lead_name': lead,
      'invited': invited,
      'tickets': tickets,
      'since': '2026-12-04 13:58:00',
      'age': age,
      'needs_you': needsYou,
      'can_join': canJoin,
      'link': 'addonmodules.php?module=sahdevcloud&action=incidents&incident=$id',
    };

Map<String, dynamic> incidentsSummary() => {
      'can_manage': true,
      'counts': {'needs_you': 2, 'open': 2, 'no_lead': 1, 'possible': 1, 'warnings': 2, 'alerts': 3},
      'needs_you': [
        incidentRow(7, 'Open', 'Active', 'Disk /home full on Kaiser', needsYou: true, canJoin: true, tickets: 4),
        incidentRow(6, 'Needs review', 'Possible', 'More tickets than usual about email', server: '', needsYou: true, age: '40 min'),
      ],
      'incidents': [
        incidentRow(7, 'Open', 'Active', 'Disk /home full on Kaiser', needsYou: true, canJoin: true, tickets: 4),
        incidentRow(6, 'Needs review', 'Possible', 'More tickets than usual about email', server: '', needsYou: true, age: '40 min'),
        incidentRow(5, 'Being handled', 'Investigating', 'MySQL down on Atlas', server: 'Atlas', lead: 'Neha Kulkarni', tickets: 2, age: '1 h'),
      ],
      'warnings': [
        {'server_id': 4, 'server_name': 'Orion', 'check': 'Memory', 'value': '93%', 'level': 'warning', 'since': '2026-12-04 13:40:00', 'age': '30 min'},
        {'server_id': 3, 'server_name': 'Kaiser', 'check': 'Disk /backup', 'value': '96%', 'level': 'incident', 'since': '2026-12-04 14:02:00', 'age': '8 min'},
      ],
      'alerts': [],
    };

Map<String, dynamic> incidentDetail({List<String>? actions, String? lead}) => {
      'incident': {
        ...incidentRow(7, lead == null ? 'Open' : 'Being handled', lead == null ? 'Active' : 'Investigating', 'Disk /home full on Kaiser', lead: lead, canJoin: lead == null, tickets: 2),
        'source': 'server_check',
        'summary': 'Disk /home on Kaiser is 99% full (incident limit 98%) for 12 minutes.',
        'steps': '',
        'share_with_ai': false,
        'false_positive': false,
        'my_role': lead == null ? null : 'lead',
      },
      'checks': [
        {'check': 'Disk /home', 'value': '99%', 'since': '2026-12-04 13:58:00', 'level': 'incident'},
        {'check': 'Disk /backup', 'value': '96%', 'since': '2026-12-04 14:02:00', 'level': 'warning'},
      ],
      'people': lead == null ? [] : [
        {'admin_id': 1, 'name': lead, 'role': 'lead', 'role_label': 'Lead'},
      ],
      'tickets': [
        {'ticket_id': 901, 'tid': '482131', 'subject': 'Cannot upload files to my site', 'client': 'Kavya Rao', 'ticket_status': 'Open', 'state': 'linked', 'confidence': 'strong', 'confidence_label': 'Strong match', 'reason': 'Service kavyarao.in on Kaiser; words: upload'},
        {'ticket_id': 902, 'tid': '482140', 'subject': 'Website shows an error', 'client': 'Vikram Joshi', 'ticket_status': 'Customer-Reply', 'state': 'linked', 'confidence': 'likely', 'confidence_label': 'Likely match', 'reason': "Client's only server is Kaiser; words: error"},
        {'ticket_id': 903, 'tid': '482152', 'subject': 'Question about my plan', 'client': 'Meera Kapoor', 'ticket_status': 'Open', 'state': 'suggested', 'confidence': 'weak', 'confidence_label': 'Maybe related', 'reason': 'On Kaiser; no matching words'},
      ],
      'timeline': [
        {'kind': 'opened', 'actor': 'Sahdev', 'body': 'Disk /home over 98% for 10 minutes.', 'at': '2026-12-04 13:58:00', 'age': '12 min'},
      ],
      'staff': [
        {'admin_id': 2, 'name': 'Neha Kulkarni'},
        {'admin_id': 3, 'name': 'Rohit Sharma'},
      ],
      'rule_options': [
        {'value': 'ignore|disk|/home', 'label': 'Ignore Disk /home on this server'},
        {'value': 'limit|disk|/home', 'label': 'Raise the limit for Disk /home on this server', 'needs_threshold': true},
      ],
      'actions': actions ?? ['join', 'invite', 'status', 'note', 'link', 'unlink', 'false_positive'],
      'statuses': [
        {'value': 'Active', 'label': 'Open'},
        {'value': 'Investigating', 'label': 'Being handled'},
        {'value': 'Monitoring', 'label': 'Recovering'},
        {'value': 'Resolved', 'label': 'Resolved'},
      ],
    };

Map<String, dynamic> alertsList() => {
      'alerts': [
        {'id': 31, 'kind': 'opened', 'title': 'INC-20261204-7a1f opened: Disk /home full on Kaiser', 'body': 'Disk /home 99% used. Tap to open.', 'incident_id': 7, 'server_id': 3, 'link': '', 'created_at': '2026-12-04 13:58:00', 'age': '12 min', 'seen': false, 'popup': true},
        {'id': 30, 'kind': 'warning', 'title': 'Warning on Orion: memory 93% used', 'body': '', 'incident_id': null, 'server_id': 4, 'link': '', 'created_at': '2026-12-04 13:40:00', 'age': '30 min', 'seen': false, 'popup': true},
        {'id': 28, 'kind': 'recovered', 'title': 'INC-20261203-2c9e is recovering', 'body': 'Every check on Atlas is fine now.', 'incident_id': 2, 'server_id': 5, 'link': '', 'created_at': '2026-12-03 22:10:00', 'age': '16 h', 'seen': true, 'popup': false},
      ],
    };
