import 'package:flutter/material.dart';
import "dart:convert";
import "dart:typed_data";

import "package:file_picker/file_picker.dart";

import 'api.dart';
import 'components.dart';
import 'customer.dart';
import 'retailer.dart';

String categoryPermission(Json row) {
  final category = value(row, 'service_category');
  return category == 'itr' ? 'itr_filing' : category;
}

class ReviewsPanel extends StatefulWidget {
  const ReviewsPanel({super.key, required this.api, required this.account});
  final WorkspaceApi api;
  final Account account;
  @override
  State<ReviewsPanel> createState() => _ReviewsPanelState();
}

class _ReviewsPanelState extends State<ReviewsPanel> {
  String? _service;
  bool _pendingOnly = true;

  @override
  Widget build(BuildContext context) => RemotePanel(
        load: () => widget.api.get('/service-approvals/list'),
        builder: (context, response, reload) {
          final services = FilingService.values
              .where((item) => widget.account.allows(item.permission));
          final allowed = services.map((item) => item.permission).toSet();
          final rows = records(response['applications']).where((row) {
            final category = categoryPermission(row);
            return allowed.contains(category) &&
                (_service == null || category == _service) &&
                (!_pendingOnly || pending(row));
          }).toList();
          return [
            Text('${rows.length} applications',
                style: Theme.of(context).textTheme.headlineSmall),
            Wrap(spacing: 8, children: [
              ChoiceChip(
                  label: const Text('All enabled'),
                  selected: _service == null,
                  onSelected: (_) => setState(() => _service = null)),
              for (final service in services)
                ChoiceChip(
                    label: Text(service.title),
                    selected: _service == service.permission,
                    onSelected: (_) =>
                        setState(() => _service = service.permission)),
            ]),
            SwitchListTile(
              value: _pendingOnly,
              onChanged: (value) => setState(() => _pendingOnly = value),
              title: const Text('Awaiting decision only'),
            ),
            for (final row in rows)
              Tile(
                  value(row, 'service_name', 'Application'),
                  '${value(row, 'customer_name', value(row, 'client_name'))} · ${statusLabel(row)}',
                  Icons.fact_check_outlined, onTap: () async {
                final updated =
                    await Navigator.of(context).push<bool>(MaterialPageRoute(
                  builder: (_) => ReviewApplication(api: widget.api, row: row),
                ));
                if (context.mounted && updated == true) reload();
              }),
            if (rows.isEmpty)
              const Text('No applications match these filters.'),
          ];
        },
      );
}

class ReviewApplication extends StatelessWidget {
  const ReviewApplication({super.key, required this.api, required this.row});
  final WorkspaceApi api;
  final Json row;

  Future<void> _decide(BuildContext context, bool approve) async {
    final title = approve ? 'Approve application' : 'Reject application';
    final saved = await Navigator.of(context).push<bool>(MaterialPageRoute(
        builder: (_) => ActionForm(
              title: title,
              action: approve ? 'Confirm approval' : 'Confirm rejection',
              details: Tile(value(row, 'service_name', 'Application'),
                  value(row, 'customer_name'), Icons.fact_check_outlined),
              fields: approve
                  ? const []
                  : const [
                      FieldSpec('rejection_remarks', 'Reason for rejection')
                    ],
              attachment: approve,
              submit: (fields, file) async {
                await api.post(
                    '/service-approvals/${approve ? 'approve' : 'reject'}', {
                  ...fields,
                  'application_id': value(row, 'id'),
                  'service_category': value(row, 'service_category'),
                  if (approve) 'verified_doc_url': file!.url,
                });
              },
            )));
    if (context.mounted && saved == true) {
      notice(context, approve ? 'Approval recorded.' : 'Rejection recorded.');
      Navigator.of(context).pop(true);
    }
  }

  @override
  Widget build(BuildContext context) => FilingDetails(
        row: row,
        actions: pending(row)
            ? [
                FilledButton(
                    onPressed: () => _decide(context, true),
                    child: const Text('Approve')),
                OutlinedButton(
                    onPressed: () => _decide(context, false),
                    child: const Text('Reject with reason')),
              ]
            : const [],
      );
}

class WalletReviews extends StatelessWidget {
  const WalletReviews({super.key, required this.api});
  final WorkspaceApi api;

  Future<void> _review(
      BuildContext context, Json row, VoidCallback reload) async {
    final saved = await Navigator.of(context)
        .push<bool>(MaterialPageRoute(builder: (context) {
      Future<void> decide(bool approve) async {
        final result = await Navigator.of(context).push<bool>(MaterialPageRoute(
            builder: (_) => ActionForm(
                  title: approve
                      ? 'Approve and credit wallet'
                      : 'Reject wallet request',
                  action:
                      approve ? 'Confirm verified credit' : 'Confirm rejection',
                  details: Tile(
                      money(row['amount']),
                      value(row, 'reference_no'),
                      Icons.account_balance_wallet_outlined),
                  fields: approve
                      ? const [
                          FieldSpec('remarks', 'Verification note',
                              optional: true)
                        ]
                      : const [FieldSpec('reason', 'Rejection reason')],
                  submit: (fields, _) async {
                    await api.post(
                        '/wallet/requests/${approve ? 'approve' : 'reject'}',
                        {...fields, 'request_id': value(row, 'id')});
                  },
                )));
        if (context.mounted && result == true) Navigator.pop(context, true);
      }

      return Scaffold(
        appBar: AppBar(title: const Text('Verify payment')),
        body: ScreenList(children: [
          HeroCard('REQUESTED CREDIT', money(row['amount']),
              value(row, 'requester_name'),
              icon: Icons.account_balance_outlined),
          Tile(
              'UTR / payment reference', value(row, 'reference_no'), Icons.tag),
          Tile('Request status', statusLabel(row), Icons.history),
          if (value(row, 'remarks').isNotEmpty)
            Tile('Remarks', value(row, 'remarks'), Icons.comment_outlined),
          if (value(row, 'proof_doc_url').isNotEmpty)
            Tile('Payment proof', 'View attachment', Icons.attachment,
                onTap: () =>
                    openDocument(context, value(row, 'proof_doc_url'))),
          if (pending(row)) ...[
            const Text(
                'Verify the amount and payment reference against the settlement account before approving.'),
            FilledButton(
                onPressed: () => decide(true),
                child: const Text('Approve and credit')),
            OutlinedButton(
                onPressed: () => decide(false),
                child: const Text('Reject request')),
          ],
        ]),
      );
    }));
    if (context.mounted && saved == true) {
      notice(context, 'Wallet decision recorded.');
      reload();
    }
  }

  @override
  Widget build(BuildContext context) => RemotePanel(
        load: () => api.get('/wallet/requests'),
        builder: (context, response, reload) {
          final requests = records(response['requests']);
          final open = requests.where(pending).toList();
          return [
            HeroCard(
                'WALLET REQUESTS',
                '${open.length} awaiting review',
                money(open.fold<num>(
                    0, (sum, row) => sum + number(row['amount']))),
                icon: Icons.account_balance_outlined),
            for (final row in requests)
              Tile(
                  value(row, 'requester_name', 'Wallet request'),
                  '${value(row, 'reference_no')} · ${statusLabel(row)}',
                  Icons.payments_outlined,
                  trailing: Text(money(row['amount'])),
                  onTap: () => _review(context, row, reload)),
            if (requests.isEmpty) const Text('No wallet requests yet.'),
          ];
        },
      );
}

class BankSettings extends StatelessWidget {
  const BankSettings({super.key, required this.api});
  final WorkspaceApi api;

  @override
  Widget build(BuildContext context) => RemotePanel(
        load: () => api.get('/company/bank-accounts'),
        builder: (context, data, reload) {
          final account = object(data['primary_account']);
          return [
            const Text('Configure the payee used by the retailer wallet QR.'),
            if (account.isEmpty)
              const Text(
                  'Set up a primary settlement account in the company portal first.'),
            if (account.isNotEmpty)
              Tile(
                  value(account, 'bank_name', 'Primary settlement account'),
                  value(account, 'account_holder'),
                  Icons.account_balance, onTap: () async {
                final saved =
                    await Navigator.of(context).push<bool>(MaterialPageRoute(
                        builder: (_) => ActionForm(
                              title: 'Bank & UPI settings',
                              action: 'Save payee',
                              fields: [
                                FieldSpec('vpa', 'UPI ID',
                                    initial: value(account, 'upi_id')),
                                FieldSpec('payee_name', 'Payee name',
                                    initial: value(account, 'account_holder')),
                              ],
                              submit: (fields, _) async {
                                if (!RegExp(r'^[\w.-]+@[\w.-]+$')
                                    .hasMatch(value(fields, 'vpa'))) {
                                  throw const ApiError('Enter a valid UPI ID.');
                                }
                                await api.post(
                                    '/super-admin/upi-config/update', {
                                  ...fields,
                                  'bank_account_id': value(account, 'id')
                                });
                              },
                            )));
                if (context.mounted && saved == true) reload();
              }),
          ];
        },
      );
}

class ReportsPanel extends StatelessWidget {
  const ReportsPanel({super.key, required this.api, required this.account});
  final WorkspaceApi api;
  final Account account;

  @override
  Widget build(BuildContext context) {
    final retailer = account.role == WorkspaceRole.retailer;
    return RemotePanel(
      load: () =>
          api.get(retailer ? '/filings/recent' : '/service-approvals/list'),
      builder: (context, response, _) {
        final rows = records(response[retailer ? 'filings' : 'applications'])
            .where((row) => retailer || account.allows(categoryPermission(row)))
            .toList();
        final grouped = <String, int>{};
        for (final row in rows) {
          final label = statusLabel(row);
          grouped.update(label, (count) => count + 1, ifAbsent: () => 1);
        }
        return [
          HeroCard(
              retailer ? 'STORE REPORT' : 'APPROVAL REPORT',
              '${rows.length} filings',
              retailer
                  ? 'Recent filings returned by TaxPartner'
                  : 'Applications in your workspace',
              icon: Icons.bar_chart_outlined),
          for (final entry in grouped.entries)
            Tile(entry.key, 'Filing status', Icons.insert_chart_outlined,
                trailing: Text('${entry.value}')),
          if (rows.isNotEmpty)
            OutlinedButton.icon(
              icon: const Icon(Icons.download_outlined),
              label: const Text('Export report as CSV'),
              onPressed: () async {
                final csv = [
                  'Status,Count',
                  for (final entry in grouped.entries)
                    '"${entry.key.replaceAll('"', '""')}",${entry.value}',
                ].join('\r\n');
                try {
                  final name = await FilePicker.platform.saveFile(
                    dialogTitle: 'Save filing report',
                    fileName: 'taxpartner-filing-report.csv',
                    bytes: Uint8List.fromList(utf8.encode(csv)),
                  );
                  if (context.mounted && name != null) {
                    notice(context, 'Report saved.');
                  }
                } catch (_) {
                  if (context.mounted) {
                    notice(context, 'Unable to save the report.');
                  }
                }
              },
            ),
        ];
      },
    );
  }
}

class ManagedAccounts extends StatefulWidget {
  const ManagedAccounts({super.key, required this.api});
  final WorkspaceApi api;

  @override
  State<ManagedAccounts> createState() => _ManagedAccountsState();
}

class _ManagedAccountsState extends State<ManagedAccounts> {
  String _query = '';

  @override
  Widget build(BuildContext context) => RemotePanel(
        load: () => widget.api.get('/admin/users'),
        builder: (context, response, reload) {
          final users = records(response['users']).where(
              (row) => value(row, 'name').toLowerCase().contains(_query));
          return [
            TextField(
              decoration: const InputDecoration(
                  labelText: 'Find account', prefixIcon: Icon(Icons.search)),
              onChanged: (query) =>
                  setState(() => _query = query.trim().toLowerCase()),
            ),
            for (final user in users)
              Tile(
                  value(user, 'name', 'Account'),
                  '${value(user, 'role')} · ${value(user, 'tenant_name', value(user, 'tenant_code'))}',
                  Icons.person_outline, onTap: () async {
                final changed =
                    await Navigator.of(context).push<bool>(MaterialPageRoute(
                  builder: (_) =>
                      AccountPermissions(api: widget.api, user: user),
                ));
                if (context.mounted && changed == true) reload();
              }),
            if (users.isEmpty) const Text('No matching accounts.'),
          ];
        },
      );
}

class AccountPermissions extends StatefulWidget {
  const AccountPermissions({super.key, required this.api, required this.user});
  final WorkspaceApi api;
  final Json user;

  @override
  State<AccountPermissions> createState() => _AccountPermissionsState();
}

class _AccountPermissionsState extends State<AccountPermissions> {
  static const _modules = {
    'gst_registration': 'GST registration',
    'gstr_filing': 'GST filing',
    'itr_filing': 'IT filing',
    'reports': 'Reports',
  };
  late final _permissions = value(widget.user, 'permissions')
      .split(',')
      .map((item) => item.trim())
      .where((item) => item.isNotEmpty)
      .toSet();
  bool _busy = false;
  String? _error;

  Future<void> _save() async {
    if (_busy) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await widget.api.post('/admin/user-permissions/update', {
        'user_id': value(widget.user, 'id'),
        'permissions': {..._permissions, 'overview'}.toList(),
      });
      if (mounted) Navigator.of(context).pop(true);
    } on ApiError catch (error) {
      if (mounted) {
        setState(() {
          _error = error.message;
        });
      }
    } finally {
      if (mounted) {
        setState(() {
          _busy = false;
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final inheritsAll = _permissions.contains('all');
    return Scaffold(
      appBar: AppBar(title: const Text('Account permissions')),
      body: ScreenList(children: [
        HeroCard(value(widget.user, 'role'), value(widget.user, 'name'),
            value(widget.user, 'tenant_name'),
            icon: Icons.admin_panel_settings_outlined),
        if (inheritsAll)
          const Text(
              'This account inherits all available modules. Use the company portal to replace inherited access.'),
        for (final module in _modules.entries)
          SwitchListTile(
            title: Text(module.value),
            value: inheritsAll || _permissions.contains(module.key),
            onChanged: _busy || inheritsAll
                ? null
                : (enabled) => setState(() {
                      if (enabled) {
                        _permissions.add(module.key);
                      } else {
                        _permissions.remove(module.key);
                      }
                    }),
          ),
        if (_error != null)
          Text(_error!,
              style: TextStyle(color: Theme.of(context).colorScheme.error)),
        if (!inheritsAll)
          FilledButton(
              onPressed: _busy ? null : _save,
              child: const Text('Save account permissions')),
      ]),
    );
  }
}
