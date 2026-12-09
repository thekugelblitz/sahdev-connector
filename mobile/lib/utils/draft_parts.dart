/// Sahdev's draft as paragraphs, so staff can remove or edit one part (the same split as the WHMCS
/// ticket panel's ui/draft-refine.js). Paragraphs are separated by a blank line; lines inside a
/// paragraph (a list of steps) stay together.
List<String> splitDraft(String text) => text
    .replaceAll(RegExp(r'\r\n?'), '\n')
    .split(RegExp(r'\n[ \t]*\n+'))
    .map((p) => p.replaceAll(RegExp(r'^\n+|\s+$'), ''))
    .where((p) => p.trim().isNotEmpty)
    .toList();

String joinDraft(List<String> parts) => parts.join('\n\n');

/// **bold** runs of a paragraph for display, as the web panel: (text, bold). The draft itself keeps the
/// asterisks; the WHMCS reply box reads Markdown.
List<(String, bool)> boldRuns(String text) {
  final out = <(String, bool)>[];
  var i = 0;
  for (final m in RegExp(r'\*\*([^\n]+?)\*\*').allMatches(text)) {
    if (m.start > i) out.add((text.substring(i, m.start), false));
    out.add((m.group(1)!, true));
    i = m.end;
  }
  if (i < text.length) out.add((text.substring(i), false));
  return out;
}
