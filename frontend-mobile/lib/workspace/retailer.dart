import 'package:flutter/material.dart';
import 'package:intl/intl.dart';
import 'package:qr_flutter/qr_flutter.dart';
import 'package:url_launcher/url_launcher.dart';

import 'api.dart';
import 'components.dart';

enum FilingService {
  gst('GST filing', 'gstr_filing', '/retailer/gstr/monthly-submit'),
  registration('GST registration', 'gst_registration', '/tax/gst-registration'),
  it('IT filing', 'itr_filing', '/retailer/itr/monthly-submit');

  const FilingService(this.title, this.permission, this.endpoint);
  final String title;
  final String permission;
  final String endpoint;
}

class RetailerCustomers extends StatefulWidget {
  const RetailerCustomers(
      {super.key, required this.api, required this.account, this.service});
  final WorkspaceApi api;
  final Account account;
  final FilingService? service;

  @override
  State<RetailerCustomers> createState() => _RetailerCustomersState();
}

class _RetailerCustomersState extends State<RetailerCustomers> {
  String _query = '';

  Future<void> _add(VoidCallback reload) async {
    final created = await Navigator.of(context).push<bool>(MaterialPageRoute(
        builder: (_) => ActionForm(
              title: 'Add customer',
              action: 'Save customer',
              fields: const [
                FieldSpec('full_name', 'Full name'),
                FieldSpec('mobile', 'Mobile number'),
                FieldSpec('email', 'Email address'),
                FieldSpec('password', 'Initial TaxPartner password',
                    secret: true),
              ],
              submit: (fields, _) async {
                if (value(fields, 'password').length < 8) {
                  throw const ApiError(
                      'Use at least eight password characters.');
                }
                await widget.api.post('/retailer/customers/create',
                    {...fields, 'role': 'customer'});
              },
            )));
    if (mounted && created == true) reload();
  }

  Future<void> _select(Json customer) async {
    var service = widget.service;
    service ??= await showModalBottomSheet<FilingService>(
      context: context,
      builder: (context) => SafeArea(
          child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          for (final option in FilingService.values)
            if (widget.account.allows(option.permission))
              ListTile(
                  title: Text(option.title),
                  onTap: () => Navigator.pop(context, option)),
        ],
      )),
    );
    if (!mounted || service == null) return;
    final selection = service;
    final saved = await Navigator.of(context).push<bool>(MaterialPageRoute(
        builder: (_) => RetailerFiling(
            api: widget.api, customer: customer, service: selection)));
    if (mounted && saved == true) {
      notice(context, 'Application submitted for review.');
    }
  }

  @override
  Widget build(BuildContext context) => RemotePanel(
        load: () => widget.api.get('/retailer/customers'),
        builder: (context, response, reload) {
          final customers = records(response['customers']).where((customer) =>
              value(customer, 'role') == 'customer' &&
              ['name', 'mobile', 'user_code'].any((key) =>
                  value(customer, key).toLowerCase().contains(_query)));
          final canFile = FilingService.values
              .any((service) => widget.account.allows(service.permission));
          return [
            TextField(
              decoration: const InputDecoration(
                  labelText: 'Find customer', prefixIcon: Icon(Icons.search)),
              onChanged: (query) =>
                  setState(() => _query = query.trim().toLowerCase()),
            ),
            OutlinedButton.icon(
                onPressed: () => _add(reload),
                icon: const Icon(Icons.person_add_alt),
                label: const Text('Add customer')),
            for (final customer in customers)
              Tile(value(customer, 'name', 'Customer'),
                  value(customer, 'mobile'), Icons.person_outline,
                  onTap: canFile ? () => _select(customer) : null),
            if (customers.isEmpty) const Text('No matching customers.'),
          ];
        },
      );
}

class RetailerFiling extends StatefulWidget {
  const RetailerFiling(
      {super.key,
      required this.api,
      required this.customer,
      required this.service});
  final WorkspaceApi api;
  final Json customer;
  final FilingService service;

  @override
  State<RetailerFiling> createState() => _RetailerFilingState();
}

class _RetailerFilingState extends State<RetailerFiling> {
  DateTime _month = DateTime.now();

  Future<bool> _confirm(String month) async {
    return await showDialog<bool>(
          context: context,
          builder: (context) => AlertDialog(
            title: Text('Submit ${widget.service.title}?'),
            content: Text(
                'The application for ${value(widget.customer, 'name')}'
                '${month.isEmpty ? '' : ' ($month)'} will be sent for review. The service fee is deducted on success.'),
            actions: [
              TextButton(
                  onPressed: () => Navigator.pop(context, false),
                  child: const Text('Back')),
              FilledButton(
                  onPressed: () => Navigator.pop(context, true),
                  child: const Text('Confirm submission')),
            ],
          ),
        ) ??
        false;
  }

  ActionForm _form(
      {required String month,
      required List<FieldSpec> fields,
      Widget? summary,
      bool attachment = false}) {
    return ActionForm(
      title: widget.service.title,
      details: summary,
      action: 'Review & submit',
      fields: fields,
      attachment: attachment,
      submit: (fields, file) async {
        if (!await _confirm(month)) {
          throw const ApiError(
              'Submission cancelled. Your entries are still here.');
        }
        await widget.api.post(widget.service.endpoint, {
          ...fields,
          if (month.isNotEmpty) 'month': month,
          if (month.isNotEmpty) 'customer_id': value(widget.customer, 'id'),
          if (file != null) 'documents': {'supporting_proof': file.url},
        });
      },
    );
  }

  @override
  Widget build(BuildContext context) {
    final customer = value(widget.customer, 'name');
    if (widget.service == FilingService.registration) {
      return _form(
        month: '',
        summary: Tile(customer, 'Business and supporting documents',
            Icons.business_outlined),
        attachment: true,
        fields: [
          FieldSpec('trade_name', 'Trade name', initial: customer),
          FieldSpec('legal_name', 'Legal name', initial: customer),
          const FieldSpec('pan', 'PAN'),
          const FieldSpec('state', 'State'),
          const FieldSpec('reg_type', 'Constitution',
              initial: 'sole_proprietorship',
              options: [
                'sole_proprietorship',
                'private_limited',
                'partnership_llp'
              ]),
        ],
      );
    }
    final selected = monthKey(_month);
    return Scaffold(
      appBar: AppBar(title: Text(widget.service.title)),
      body: RemotePanel(
        key: ValueKey(selected),
        load: () => widget.api.get('/customer/invoices', {
          'customer_id': value(widget.customer, 'id'),
          'month': selected,
        }),
        builder: (context, response, _) {
          final existing = object(response['filing']);
          final invoices = records(response['invoices']);
          // The endpoint combines GST and IT results. Only the service being filed can close this selection.
          final reference =
              value(existing, 'arn', value(existing, 'ack_number'));
          final matching = widget.service == FilingService.gst
              ? reference.startsWith('GST')
              : reference.startsWith('ITR');
          final closed = matching && status(existing) != 'rejected';
          return [
            Tile(customer, 'Selected customer', Icons.person_outline),
            OutlinedButton.icon(
              icon: const Icon(Icons.date_range_outlined),
              label: Text(DateFormat.yMMMM().format(_month)),
              onPressed: () async {
                final now = DateTime.now();
                final selected = await showDatePicker(
                    context: context,
                    initialDate: _month,
                    firstDate: DateTime(now.year - 3),
                    lastDate: DateTime(now.year + 1, 12, 31),
                    helpText: 'Choose filing month');
                if (selected != null && mounted) {
                  setState(() => _month = selected);
                }
              },
            ),
            if (closed)
              const Tile('Month already submitted', 'Choose another month.',
                  Icons.lock_outline),
            for (final invoice in invoices)
              Tile(value(invoice, 'invoice_title', 'Invoice'),
                  value(invoice, 'invoice_date'), Icons.receipt_long,
                  onTap: () =>
                      openDocument(context, value(invoice, 'file_url'))),
            if (invoices.isEmpty)
              const Text('No customer invoices for this month.'),
            FilledButton(
              onPressed: closed
                  ? null
                  : () async {
                      final saved = await Navigator.of(context)
                          .push<bool>(MaterialPageRoute(
                              builder: (_) => _form(
                                    month: selected,
                                    summary: Tile(
                                        customer,
                                        'Period $selected · ${invoices.length} invoices',
                                        Icons.description_outlined),
                                    fields: [
                                      if (widget.service ==
                                          FilingService.gst) ...const [
                                        FieldSpec(
                                            'return_type', 'GST return type',
                                            initial: 'GSTR-3B',
                                            options: ['GSTR-1', 'GSTR-3B']),
                                        FieldSpec('gstin', 'GSTIN'),
                                        FieldSpec(
                                            'taxable_amount', 'Taxable amount',
                                            initial: '0', numeric: true),
                                        FieldSpec(
                                            'tax_liability', 'Tax liability',
                                            initial: '0', numeric: true),
                                        FieldSpec(
                                            'itc_claim', 'Input tax credit',
                                            initial: '0', numeric: true),
                                      ],
                                      const FieldSpec(
                                          'notes', 'Notes for reviewer',
                                          optional: true),
                                    ],
                                  )));
                      if (context.mounted && saved == true) {
                        Navigator.of(context).pop(true);
                      }
                    },
              child: const Text('Continue to filing'),
            ),
          ];
        },
      ),
    );
  }
}

class RetailerWallet extends StatelessWidget {
  const RetailerWallet({super.key, required this.api});
  final WorkspaceApi api;

  @override
  Widget build(BuildContext context) => RemotePanel(
        load: () => Future.wait(
            [api.get('/auth/profile'), api.get('/admin/audit-ledger')]),
        builder: (context, response, reload) {
          final wallet = object(response[0]['user']);
          final ledger = records(response[1]['ledger']);
          return [
            HeroCard(
                'AVAILABLE WALLET', money(wallet['wallet']), 'Store balance',
                icon: Icons.account_balance_wallet_outlined),
            FilledButton.icon(
                onPressed: () async {
                  await Navigator.of(context).push<void>(
                      MaterialPageRoute(builder: (_) => UpiTopUp(api: api)));
                  if (context.mounted) reload();
                },
                icon: const Icon(Icons.qr_code_2),
                label: const Text('Top up wallet')),
            Text('Wallet activity',
                style: Theme.of(context).textTheme.titleLarge),
            for (final row in ledger)
              Tile(
                  value(row, 'narration',
                      value(row, 'action_type', 'Transaction')),
                  value(row, 'date'),
                  Icons.swap_vert,
                  trailing: Text(money(row['amount']))),
            if (ledger.isEmpty) const Text('No wallet activity yet.'),
          ];
        },
      );
}

class UpiTopUp extends StatefulWidget {
  const UpiTopUp({super.key, required this.api});
  final WorkspaceApi api;
  @override
  State<UpiTopUp> createState() => _UpiTopUpState();
}

class _UpiTopUpState extends State<UpiTopUp> {
  int _amount = 5000;

  Future<void> _paymentReference() async {
    final submitted = await Navigator.of(context).push<bool>(MaterialPageRoute(
        builder: (_) => ActionForm(
              title: 'Submit payment reference',
              action: 'Send for verification',
              fields: [
                FieldSpec('amount', 'Amount in rupees',
                    initial: '$_amount', numeric: true),
                const FieldSpec('reference_no', 'UTR or bank reference'),
              ],
              submit: (fields, _) async {
                if (number(fields['amount']) <= 0) {
                  throw const ApiError('Enter an amount greater than zero.');
                }
                await widget.api.post('/wallet/requests/create',
                    {...fields, 'payment_mode': 'BANK_UTR'});
              },
            )));
    if (mounted && submitted == true) {
      notice(context, 'Payment reference sent for verification.');
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Top up wallet')),
        body: RemotePanel(
          load: () =>
              widget.api.get('/company/bank-accounts', {'active_only': '1'}),
          builder: (context, response, _) {
            final account = object(response['primary_account']);
            final vpa = value(account, 'upi_id');
            final payee = value(account, 'account_holder');
            if (!RegExp(r'^[\w.-]+@[\w.-]+$').hasMatch(vpa) || payee.isEmpty) {
              return [
                const Text(
                    'Your company has not configured a UPI payment account.')
              ];
            }
            final query = {
              'pa': vpa,
              'pn': payee,
              'am': _amount.toStringAsFixed(2),
              'cu': 'INR',
              'tn': 'TaxPartner wallet top-up',
            }
                .entries
                .map((entry) =>
                    '${entry.key}=${Uri.encodeComponent(entry.value)}')
                .join('&');
            final uri = Uri.parse('upi://pay?$query');
            return [
              Wrap(spacing: 8, children: [
                for (final amount in [1000, 2500, 5000, 10000])
                  ChoiceChip(
                      label: Text(money(amount)),
                      selected: _amount == amount,
                      onSelected: (_) => setState(() => _amount = amount)),
              ]),
              Card(
                  color: Colors.white,
                  child: Padding(
                    padding: const EdgeInsets.all(16),
                    child: Column(children: [
                      QrImageView(
                          data: uri.toString(),
                          size: 220,
                          padding: const EdgeInsets.all(16),
                          backgroundColor: Colors.white,
                          semanticsLabel:
                              'Scan UPI code to pay ${money(_amount)}'),
                      Text(money(_amount),
                          style: Theme.of(context).textTheme.headlineMedium),
                      Text(payee),
                      Text(vpa),
                    ]),
                  )),
              FilledButton(
                  onPressed: () async {
                    try {
                      if (await launchUrl(uri,
                          mode: LaunchMode.externalApplication)) {
                        return;
                      }
                    } catch (_) {
                      /* Show a fallback for devices without UPI apps. */
                    }
                    if (context.mounted) {
                      notice(context,
                          'Open a UPI app on another device and scan this QR.');
                    }
                  },
                  child: const Text('Open UPI app')),
              OutlinedButton(
                  onPressed: _paymentReference,
                  child: const Text('Submit payment reference')),
              const Text('Your balance updates after payment verification.'),
            ];
          },
        ),
      );
}
