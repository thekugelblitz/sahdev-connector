import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import '../shared/ops_ui.dart';
import 'fix_cards.dart';
import 'fix_chat_api.dart';
import 'fix_chat_screen.dart';

/// Every change Sahdev made inside customers' hosting accounts, newest first, with who made it and Undo
/// while it can. Stored in WHMCS, so it is the same list on every phone and in the admin area.
class ChangesScreen extends StatelessWidget {
  /// Starts with only this site's changes (an account change alert opens it so).
  final String site;

  const ChangesScreen({super.key, this.site = ''});

  @override
  Widget build(BuildContext context) => OpsPagedList(
        title: 'Changes',
        filters: const [('', 'All'), ('can_undo', 'Can undo'), ('undone', 'Undone'), ('failed', 'Failed')],
        initialFilter: '',
        initialSearch: site,
        listKey: 'entries',
        searchHint: 'Find a site',
        load: (context, state, search, page) => FixChatApi.changes(context, site: search, state: state, page: page),
        itemBuilder: (context, e, _) {
          final chat = '${e['chat_uuid'] ?? ''}';
          return SdRow(
            key: ValueKey('change-${e['id']}'),
            padding: EdgeInsets.zero,
            onTap: chat.isEmpty ? null : () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => FixChatScreen(chatUuid: chat))),
            child: ChangeCard(card: e),
          );
        },
      );
}
