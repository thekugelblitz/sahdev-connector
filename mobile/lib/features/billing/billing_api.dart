import 'package:flutter/widgets.dart';

import '../shared/ops_client.dart';

class BillingApi {
  /// Balance, client credit and the active payment gateways for one invoice.
  static Future<OpsResult> invoice(BuildContext context, int invoiceId) =>
      OpsClient.call(context, 'mobile_invoice_billing', params: {'invoice_id': '$invoiceId'});

  static Future<OpsResult> addPayment(BuildContext context, int invoiceId, String amount, String gateway, String transactionId,
          {String date = '', String fees = ''}) =>
      OpsClient.call(context, 'mobile_invoice_add_payment', post: true, params: {
        'invoice_id': '$invoiceId',
        'amount': amount,
        'gateway': gateway,
        if (transactionId.isNotEmpty) 'transaction_id': transactionId,
        if (date.isNotEmpty) 'date': date,
        if (fees.isNotEmpty) 'fees': fees,
      });

  static Future<OpsResult> applyCredit(BuildContext context, int invoiceId, String amount) =>
      OpsClient.call(context, 'mobile_invoice_apply_credit', post: true, params: {'invoice_id': '$invoiceId', 'amount': amount});
}
