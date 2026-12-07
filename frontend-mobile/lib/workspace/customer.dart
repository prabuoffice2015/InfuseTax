import 'package:flutter/material.dart';
import 'package:intl/intl.dart';
import 'api.dart';
import 'components.dart';

class FilingsPanel extends StatelessWidget {
  const FilingsPanel({super.key, required this.api, this.onlyReceipts = false});
  final WorkspaceApi api;
  final bool onlyReceipts;

  @override
  Widget build(BuildContext context) => RemotePanel(
        load: () => api.get('/filings/recent'),
        builder: (context, response, _) {
          final filings = records(response['filings']).where((row) =>
              !onlyReceipts || value(row, 'verified_doc_url').isNotEmpty);
          return [
            if (onlyReceipts)
              const Text(
                  'Verified documents and acknowledgments from your filings.'),
            for (final row in filings)
              Tile(
                value(row, 'service', 'Filing'),
                '${value(row, 'arn', value(row, 'id'))} · ${statusLabel(row)}',
                Icons.description_outlined,
                onTap: () => Navigator.of(context).push<void>(MaterialPageRoute(
                  builder: (_) => FilingDetails(row: row),
                )),
              ),
            if (filings.isEmpty)
              Text(onlyReceipts
                  ? 'No acknowledgments are available yet.'
                  : 'No filings yet.'),
          ];
        },
      );
}

class FilingDetails extends StatelessWidget {
  const FilingDetails({super.key, required this.row, this.actions = const []});
  final Json row;
  final List<Widget> actions;

  @override
  Widget build(BuildContext context) {
    final link = value(row, 'verified_doc_url');
    final reason = value(row, 'rejection_remarks');
    final documents = object(row['documents']);
    return Scaffold(
      appBar: AppBar(title: const Text('Filing details')),
      body: ScreenList(children: [
        HeroCard(
            value(row, 'arn', value(row, 'ack_number', value(row, 'id'))),
            value(row, 'service_name', value(row, 'service', 'Filing')),
            statusLabel(row),
            icon: Icons.description_outlined),
        Tile(
            value(
                row, 'customer_name', value(row, 'client_name', 'Application')),
            value(row, 'submitted_at', value(row, 'date')),
            Icons.person_outline),
        if (reason.isNotEmpty)
          Tile('Rejection reason', reason, Icons.info_outline),
        if (link.isNotEmpty)
          Tile('Verified document', 'Open or download acknowledgment',
              Icons.download_outlined,
              onTap: () => openDocument(context, link)),
        ...documentTiles(context, documents),
        ...actions,
      ]),
    );
  }
}

List<Widget> documentTiles(BuildContext context, Object? node) {
  final links = <String, String>{};
  void collect(Object? value, String label) {
    if (value is String &&
        (value.startsWith('https://') ||
            value.startsWith('data:image/') ||
            value.startsWith('data:application/pdf;base64,'))) {
      links.putIfAbsent(value, () => label);
    } else if (value is Map) {
      for (final entry in value.entries) {
        final key = entry.key.toString();
        final name =
            {'url', 'data_url', 'file_url', 'fileUrl', 'dataUrl'}.contains(key)
                ? label
                : key.replaceAll('_', ' ');
        collect(entry.value, name);
      }
    } else if (value is List) {
      for (final attachment in value) {
        collect(attachment, label);
      }
    }
  }

  collect(node, 'Supporting document');
  return [
    for (final entry in links.entries)
      Tile(entry.value, 'View attachment', Icons.attach_file,
          onTap: () => openDocument(context, entry.key)),
  ];
}

class CustomerInvoices extends StatefulWidget {
  const CustomerInvoices({super.key, required this.api});
  final WorkspaceApi api;
  @override
  State<CustomerInvoices> createState() => _CustomerInvoicesState();
}

class _CustomerInvoicesState extends State<CustomerInvoices> {
  DateTime _month = DateTime.now();
  Set<String> _locks(Json response) =>
      (response['locked_months'] as List? ?? []).whereType<String>().toSet();

  Future<void> _upload(Set<String> locked, VoidCallback reload) async {
    final month = DateTime(_month.year, _month.month);
    if (locked.contains(monthKey(month))) return;
    final last = DateTime(month.year, month.month + 1, 0);
    final date = await showDatePicker(
        context: context,
        initialDate: month,
        firstDate: month,
        lastDate: last,
        helpText: 'Invoice date');
    if (date == null || !mounted) return;
    final saved = await Navigator.of(context).push<bool>(MaterialPageRoute(
        builder: (_) => ActionForm(
              title: 'Upload invoice',
              action: 'Save invoice',
              details: Tile(DateFormat.yMMMMd().format(date),
                  DateFormat.yMMMM().format(month), Icons.event),
              fields: const [
                FieldSpec('invoice_title', 'Description'),
                FieldSpec('invoice_number', 'Reference number', optional: true),
                FieldSpec('notes', 'Notes', optional: true),
              ],
              attachment: true,
              submit: (fields, file) async {
                await widget.api.post('/customer/invoices/upload', {
                  'month': monthKey(month),
                  'invoice_date': DateFormat('yyyy-MM-dd').format(date),
                  'invoice_title': fields['invoice_title'],
                  if (value(fields, 'invoice_number').isNotEmpty)
                    'invoice_number': fields['invoice_number'],
                  'notes': fields['notes'],
                  'file_url': file!.url,
                  'file_name': file.name,
                });
              },
            )));
    if (!mounted) return;
    reload();
    if (saved == true) notice(context, 'Invoice saved.');
  }

  @override
  Widget build(BuildContext context) {
    final selected = monthKey(_month);
    return RemotePanel(
      key: ValueKey(selected),
      load: () => Future.wait([
        widget.api.get('/customer/invoices/locked-months'),
        widget.api.get('/customer/invoices', {'month': selected}),
      ]),
      builder: (context, responses, reload) {
        final locks = _locks(responses[0]);
        final closed = locks.contains(selected);
        final now = DateTime.now();
        return [
          Text('Daily invoices',
              style: Theme.of(context).textTheme.headlineSmall),
          DropdownButtonFormField<String>(
            value: selected,
            isExpanded: true,
            decoration: const InputDecoration(labelText: 'Invoice month'),
            items: [
              for (var i = -1; i < 24; i++)
                DropdownMenuItem(
                  value: monthKey(DateTime(now.year, now.month - i)),
                  enabled: !locks
                      .contains(monthKey(DateTime(now.year, now.month - i))),
                  child: Text(
                      '${DateFormat.yMMMM().format(DateTime(now.year, now.month - i))}'
                      '${locks.contains(monthKey(DateTime(now.year, now.month - i))) ? ' · Submitted' : ''}'),
                ),
            ],
            onChanged: (value) {
              if (value != null) {
                setState(() => _month = DateTime.parse('$value-01'));
              }
            },
          ),
          if (closed)
            const Tile(
                'Month locked',
                'Choose an open month to upload an invoice.',
                Icons.lock_outline),
          FilledButton.icon(
            onPressed: closed ? null : () => _upload(locks, reload),
            label: const Text('Upload invoice'),
            icon: const Icon(Icons.upload_file),
          ),
          for (final row in records(responses[1]['invoices']))
            Tile(value(row, 'invoice_title', 'Invoice'),
                value(row, 'invoice_date'), Icons.receipt_long,
                onTap: () => openDocument(context, value(row, 'file_url'))),
          if (records(responses[1]['invoices']).isEmpty)
            const Text('No invoices for this month.'),
        ];
      },
    );
  }
}

class DocumentVault extends StatelessWidget {
  const DocumentVault({super.key, required this.api});
  final WorkspaceApi api;

  @override
  Widget build(BuildContext context) => RemotePanel(
        load: () => api.get('/documents'),
        builder: (_, result, __) => [
          for (final doc in records(result['documents']))
            Tile(value(doc, 'file_name', 'Document'), value(doc, 'category'),
                Icons.folder_open,
                onTap: value(doc, 'file_url').isEmpty
                    ? null
                    : () => openDocument(context, value(doc, 'file_url'))),
          if (records(result['documents']).isEmpty)
            const Text('No documents in your vault.'),
        ],
      );
}
