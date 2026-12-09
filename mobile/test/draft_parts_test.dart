import 'package:flutter_test/flutter_test.dart';
import 'package:sahdev_mobile/utils/draft_parts.dart';

void main() {
  test('a draft splits into paragraphs on blank lines, keeping step lists together', () {
    expect(splitDraft('Hi Rohit,\r\n\r\nPayment applied.\n  \n\n1. Open billing\n2. Pay\n\n'),
        ['Hi Rohit,', 'Payment applied.', '1. Open billing\n2. Pay']);
    expect(splitDraft('   \n\n'), isEmpty);
  });

  test('**bold** shows as bold runs; plain text stays one run', () {
    expect(boldRuns('Invoice **4471** is paid on **4 Jan**.'),
        [('Invoice ', false), ('4471', true), (' is paid on ', false), ('4 Jan', true), ('.', false)]);
    expect(boldRuns('No marks, or an open ** one'), [('No marks, or an open ** one', false)]);
    expect(boldRuns(''), isEmpty);
  });

  test('joining gives the draft back', () {
    const draft = 'Hi Rohit,\n\nPayment applied.\n1. Open billing\n2. Pay\n\nRegards,\nAsha';
    expect(joinDraft(splitDraft(draft)), draft);
    expect(joinDraft(['Hi Rohit,', 'Regards']), 'Hi Rohit,\n\nRegards');
  });
}
