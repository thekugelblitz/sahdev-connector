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
