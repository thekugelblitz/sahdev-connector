import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';

/// Status colours: red = open, amber = needs a person or being handled, green = recovering or resolved.
/// The labels are the ones the WHMCS Incident Center shows.
SdTone incidentTone(String label) {
  switch (label) {
    case 'Open':
      return SdTone.bad;
    case 'Needs review':
    case 'Being handled':
    case 'Warning':
      return SdTone.warn;
    case 'Recovering':
    case 'Resolved':
      return SdTone.ok;
    default:
      return SdTone.neutral;
  }
}

String _s(Object? v) => v == null ? '' : '$v';

/// One incident in a list: status, title, server, age, who leads it, and "I'm on it" when nobody does.
class IncidentRow extends StatelessWidget {
  final Map<String, dynamic> incident;
  final VoidCallback onOpen;
  final VoidCallback? onJoin;

  const IncidentRow({super.key, required this.incident, required this.onOpen, this.onJoin});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final i = incident;
    final lead = _s(i['lead_name']);
    // Connector 6.7.1+ says it; older ones counted only Open incidents.
    final nobody = (i['nobody_on_it'] as bool?) ?? (lead.isEmpty && i['status'] == 'Active');
    final tickets = (i['tickets'] as num?)?.toInt() ?? 0;
    final meta = [
      _s(i['server_name']).isEmpty ? 'No server' : _s(i['server_name']),
      _s(i['age']),
      if (tickets > 0) '$tickets ticket${tickets == 1 ? '' : 's'}',
    ].join(' · ');
    return SdRow(
      onTap: onOpen,
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              SdPill(_s(i['label']), tone: incidentTone(_s(i['label']))),
              const SizedBox(width: 8),
              Flexible(child: Text(_s(i['number']), style: SdText.mono(context, size: 11), overflow: TextOverflow.ellipsis)),
            ]),
            const SizedBox(height: 6),
            Text(_s(i['title']), style: context.tt.titleSmall, maxLines: 2, overflow: TextOverflow.ellipsis),
            const SizedBox(height: 4),
            Text(meta, style: context.tt.bodySmall!.copyWith(color: c.mute)),
            if (nobody || lead.isNotEmpty || i['invited'] == true) ...[
              const SizedBox(height: 2),
              Text(
                i['invited'] == true ? 'You were asked to help' : (nobody ? 'Nobody on it yet' : 'Lead: $lead'),
                style: context.tt.bodySmall!.copyWith(color: nobody ? c.bad : (i['invited'] == true ? c.warn : c.mute), fontWeight: FontWeight.w600),
              ),
            ],
          ]),
        ),
        if (onJoin != null) ...[
          const SizedBox(width: 12),
          FilledButton(key: Key('incident-join-${i['id']}'), onPressed: onJoin, child: const Text("I'm on it")),
        ],
      ]),
    );
  }
}

/// A check over its warning limit: check, server, reading and since when.
class WarningRow extends StatelessWidget {
  final Map<String, dynamic> warning;

  const WarningRow({super.key, required this.warning});

  @override
  Widget build(BuildContext context) {
    final w = warning;
    final incidentSoon = w['level'] == 'incident';
    return SdRow(
      child: Row(children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(_s(w['check']), style: context.tt.titleSmall),
            const SizedBox(height: 2),
            Text('${_s(w['server_name'])} · for ${_s(w['age'])}', style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
          ]),
        ),
        const SizedBox(width: 12),
        Column(crossAxisAlignment: CrossAxisAlignment.end, children: [
          Text(_s(w['value']), style: SdText.mono(context, size: 13, color: context.sd.fg)),
          const SizedBox(height: 4),
          SdPill(incidentSoon ? 'Incident soon' : 'Warning', tone: incidentSoon ? SdTone.bad : SdTone.warn),
        ]),
      ]),
    );
  }
}
