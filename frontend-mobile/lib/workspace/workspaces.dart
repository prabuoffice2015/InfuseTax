import 'package:flutter/material.dart';

import 'admin.dart';
import 'api.dart';
import 'components.dart';
import 'customer.dart';
import 'retailer.dart';

class WorkspaceHome extends StatefulWidget {
  const WorkspaceHome(
      {super.key,
      required this.account,
      required this.api,
      required this.signOut});
  final Account account;
  final WorkspaceApi api;
  final VoidCallback signOut;
  @override
  State<WorkspaceHome> createState() => _WorkspaceHomeState();
}

class _WorkspaceHomeState extends State<WorkspaceHome> {
  int _selection = 0;

  List<({String label, IconData icon, Widget page})> _sections() {
    final api = widget.api;
    final account = widget.account;
    final home = (label: 'Home', icon: Icons.home_outlined, page: _overview());
    return [
      home,
      if (account.role == WorkspaceRole.customer) ...[
        (
          label: 'Filings',
          icon: Icons.description_outlined,
          page: FilingsPanel(api: api)
        ),
        (
          label: 'Invoices',
          icon: Icons.receipt_long_outlined,
          page: CustomerInvoices(api: api)
        ),
        (
          label: 'Documents',
          icon: Icons.folder_outlined,
          page: DocumentVault(api: api)
        ),
      ],
      if (account.role == WorkspaceRole.retailer) ...[
        (
          label: 'Customers',
          icon: Icons.people_outline,
          page: RetailerCustomers(api: api, account: account)
        ),
        (
          label: 'Filings',
          icon: Icons.description_outlined,
          page: FilingsPanel(api: api)
        ),
        (
          label: 'Wallet',
          icon: Icons.account_balance_wallet_outlined,
          page: RetailerWallet(api: api)
        ),
      ],
      if (account.role == WorkspaceRole.admin ||
          account.role == WorkspaceRole.superAdmin)
        (
          label: 'Reviews',
          icon: Icons.fact_check_outlined,
          page: ReviewsPanel(api: api, account: account)
        ),
      if (account.role == WorkspaceRole.superAdmin)
        (
          label: 'Wallet',
          icon: Icons.account_balance_wallet_outlined,
          page: WalletReviews(api: api)
        ),
      if (account.role != WorkspaceRole.customer && account.allows('reports'))
        (
          label: 'Reports',
          icon: Icons.bar_chart_outlined,
          page: ReportsPanel(api: api, account: account)
        ),
    ];
  }

  void _open(String title, Widget screen) =>
      Navigator.of(context).push<void>(MaterialPageRoute(
        builder: (_) =>
            Scaffold(appBar: AppBar(title: Text(title)), body: screen),
      ));

  Widget _overview() {
    final account = widget.account;
    final api = widget.api;
    return ScreenList(children: [
      HeroCard(account.role.label, account.name, account.tenant,
          icon: Icons.layers_outlined),
      if (account.role == WorkspaceRole.customer) ...[
        Tile('My filings', 'Track GST and IT applications',
            Icons.description_outlined,
            onTap: () => setState(() => _selection = 1)),
        Tile('Daily invoices', 'Add invoices for an open month',
            Icons.receipt_long,
            onTap: () => setState(() => _selection = 2)),
        Tile('Receipts and acknowledgments', 'Open verified filing documents',
            Icons.download_outlined,
            onTap: () => _open(
                'Acknowledgments', FilingsPanel(api: api, onlyReceipts: true))),
      ],
      if (account.role == WorkspaceRole.retailer) ...[
        Tile('Wallet', 'View balance, activity and UPI top-up',
            Icons.account_balance_wallet_outlined,
            onTap: () => setState(() => _selection = 3)),
        for (final service in FilingService.values)
          if (account.allows(service.permission))
            Tile(service.title, 'Select a customer to get started',
                Icons.description_outlined,
                onTap: () => _open(
                    service.title,
                    RetailerCustomers(
                        api: api, account: account, service: service))),
      ],
      if (account.role == WorkspaceRole.admin ||
          account.role == WorkspaceRole.superAdmin)
        Tile('Review queue', 'Review submitted applications',
            Icons.fact_check_outlined,
            onTap: () => setState(() => _selection = 1)),
      if (account.role == WorkspaceRole.superAdmin) ...[
        Tile('Wallet requests', 'Verify UTR payments and record decisions',
            Icons.account_balance_outlined,
            onTap: () => setState(() => _selection = 2)),
        Tile('Manage accounts', 'View users and explicit account permissions',
            Icons.manage_accounts_outlined,
            onTap: () => _open('Manage accounts', ManagedAccounts(api: api))),
        Tile('Bank & UPI settings', 'Review settlement account and payee',
            Icons.qr_code_2,
            onTap: () => _open('Bank & UPI settings', BankSettings(api: api))),
      ],
    ]);
  }

  @override
  Widget build(BuildContext context) {
    final sections = _sections();
    return Scaffold(
      appBar: AppBar(
        title:
            Text(_selection == 0 ? 'TaxPartner' : sections[_selection].label),
        actions: [
          IconButton(
              tooltip: 'Sign out',
              onPressed: widget.signOut,
              icon: const Icon(Icons.logout)),
        ],
      ),
      body: SafeArea(
          child: KeyedSubtree(
        key: ValueKey(sections[_selection].label),
        child: sections[_selection].page,
      )),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _selection,
        onDestinationSelected: (index) => setState(() => _selection = index),
        destinations: [
          for (final section in sections)
            NavigationDestination(
                icon: Icon(section.icon), label: section.label),
        ],
      ),
    );
  }
}
