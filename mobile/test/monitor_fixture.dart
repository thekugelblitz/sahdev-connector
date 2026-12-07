// Sample answers of the connector's mobile_servers and mobile_status_page (lib/MobileStatus.php), for tests and captures.

Map<String, dynamic> server(int id, String name, String state, {bool watched = true}) => {
      'id': id,
      'name': name,
      'host': '$name.example.net'.toLowerCase(),
      'type': 'cpanel',
      'role': 'shared',
      'role_label': 'Shared hosting',
      'monitored': watched,
      'state': state,
      'text': state == 'bad' ? 'Problem' : (state == 'warn' ? 'Warning' : 'Online'),
      'load': '0.42',
      'accounts': 120,
      'polled': '2 min ago',
      'reachable': state != 'off',
      'error': '',
      'problems': state == 'bad' ? ['Disk /home 97% full'] : [],
      'warnings': state == 'warn' ? ['Memory 91% used'] : [],
      'notices': [],
      'checks': [
        {'name': 'Disk', 'level': state == 'bad' ? 'critical' : 'ok', 'verdict': state == 'bad' ? '97% full' : 'Fine', 'detail': '/home'},
      ],
      'items': [
        {'name': 'httpd', 'status': 'ok', 'details': 'running'},
      ],
      'location': {'name': 'Mumbai', 'lat': 19.07, 'lng': 72.87},
    };

Map<String, dynamic> servers() => {
      'servers': [server(1, 'Kaiser', 'bad'), server(2, 'Orion', 'warn'), server(3, 'Vega', 'ok', watched: false)],
      'tally': {'watched': 2, 'online': 2, 'problems': 1, 'warnings': 1, 'paused': 1},
      'roles': {'shared': 'Shared hosting', 'vps': 'VPS host'},
      'cities': ['Mumbai', 'Frankfurt'],
    };

Map<String, dynamic> statusPage({bool autoPost = true}) => {
      'connected': true,
      'available': true,
      'page': {'enabled': true, 'title': 'Acme status', 'url': 'https://sahdev.app/status/acme', 'banner': '', 'banner_tone': 'info', 'show_uptime': true, 'show_map': false},
      'overall': {'level': 'problems', 'text': 'Some services have problems'},
      'components': [
        {'id': 11, 'name': 'Shared hosting', 'source_name': 'Kaiser', 'group': 'Hosting', 'visible': true, 'status': 'partial_outage', 'uptime': 99.5},
        {'id': 12, 'name': 'Email', 'source_name': 'Orion', 'group': 'Hosting', 'visible': false, 'status': 'operational'},
      ],
      'items': [
        {
          'id': 5,
          'key': 'w-inc-7',
          'kind': 'incident',
          'title': 'Slow websites on Kaiser',
          'status': 'identified',
          'impact': 'minor',
          'origin': 'whmcs',
          'hidden': false,
          'started_at': '2026-12-07T09:00:00Z',
          'resolved_at': null,
          'components': [11],
          'updates': [
            {'id': 51, 'status': 'identified', 'message': 'A full disk slows the server.', 'posted_at': '2026-12-07T09:30:00Z'},
            {'id': 50, 'status': 'investigating', 'message': 'We are looking into slow websites.', 'posted_at': '2026-12-07T09:00:00Z'},
          ],
        },
        {
          'id': 6,
          'key': 'p-6',
          'kind': 'maintenance',
          'title': 'Kernel update on Orion',
          'status': 'scheduled',
          'impact': 'none',
          'origin': 'portal',
          'hidden': false,
          'started_at': '2026-12-07T08:00:00Z',
          'starts_at': '2026-12-09T22:00:00Z',
          'ends_at': '2026-12-09T23:00:00Z',
          'resolved_at': null,
          'components': [12],
          'updates': [
            {'id': 60, 'status': 'scheduled', 'message': 'Mail may pause for up to 10 minutes.', 'posted_at': '2026-12-07T08:00:00Z'},
          ],
        },
        {
          'id': 4,
          'key': 'p-4',
          'kind': 'incident',
          'title': 'Login page errors',
          'status': 'resolved',
          'impact': 'major',
          'origin': 'portal',
          'hidden': false,
          'started_at': '2026-12-02T10:00:00Z',
          'resolved_at': '2026-12-02T10:40:00Z',
          'components': [11],
          'updates': [
            {'id': 40, 'status': 'resolved', 'message': 'Fixed. Logins work again.', 'posted_at': '2026-12-02T10:40:00Z'},
          ],
        },
      ],
      'announcements': [
        {'id': 3, 'tag': 'news', 'title': 'New Frankfurt servers', 'body': 'Faster for customers in Europe.', 'state': 'showing', 'hidden': false},
      ],
      'subscribers': {'confirmed': 3},
      'choices': {
        'steps': ['investigating', 'identified', 'monitoring', 'resolved'],
        'maintenance_steps': ['scheduled', 'in_progress', 'completed'],
        'tags': {'news': 'News', 'offer': 'Offer'},
      },
      'settings': {'auto_post': autoPost, 'remind_minutes': 15},
      'can': {'items': true, 'page': true},
      'incidents': {'w-inc-7': 7},
    };

Map<String, dynamic> serverTest() => {
      'server': 'Kaiser',
      'reachable': true,
      'ms': 812,
      'access': 'API token',
      'checks': [
        {'name': 'Disk', 'level': 'critical', 'verdict': 'Problem: 97% full', 'detail': '/home'},
        {'name': 'Load', 'level': 'ok', 'verdict': 'Fine: 0.42', 'detail': '1 minute average'},
      ],
      'calls': [
        {'call': 'GET /json-api/loadavg', 'ok': true, 'code': 200, 'ms': 120},
        {'call': 'GET /json-api/get_disk_usage', 'ok': true, 'code': 200, 'ms': 340},
      ],
    };
