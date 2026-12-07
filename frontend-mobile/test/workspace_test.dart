import 'dart:convert';
import 'dart:typed_data';

import 'package:file_picker/file_picker.dart';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:infusetax_mobile/workspace/admin.dart';
import 'package:infusetax_mobile/workspace/api.dart';
import 'package:infusetax_mobile/workspace/components.dart';
import 'package:infusetax_mobile/workspace/customer.dart';
import 'package:infusetax_mobile/workspace/login.dart';
import 'package:infusetax_mobile/workspace/retailer.dart';
import 'package:infusetax_mobile/workspace/workspaces.dart';
import 'package:qr_flutter/qr_flutter.dart';

http.Response response(Json body, [int status = 200]) =>
    http.Response(jsonEncode(body), status,
        headers: {'content-type': 'application/json'});

WorkspaceApi apiWith(Future<http.Response> Function(http.Request) handler) =>
    WorkspaceApi(
        client: MockClient(handler), endpoint: 'https://test.invalid/api/v1');

Account account(String role, [List<String> permissions = const []]) => Account({
      'id': 'sample',
      'name': 'Test user',
      'tenant': 'TEST',
      'role': role,
      'permissions': permissions
    });

class TestDocumentPicker extends FilePicker {
  @override
  Future<FilePickerResult?> pickFiles({
    String? dialogTitle,
    String? initialDirectory,
    FileType type = FileType.any,
    List<String>? allowedExtensions,
    Function(FilePickerStatus)? onFileLoading,
    bool allowCompression = true,
    int compressionQuality = 30,
    bool allowMultiple = false,
    bool withData = false,
    bool withReadStream = false,
    bool lockParentWindow = false,
    bool readSequential = false,
  }) async {
    final bytes = Uint8List.fromList(utf8.encode('%PDF-1.4'));
    return FilePickerResult(
        [PlatformFile(name: 'verified.pdf', size: bytes.length, bytes: bytes)]);
  }
}

void main() {
  test(
      'sign-in verifies the authenticated profile and sends the bearer on later requests',
      () async {
    final api = apiWith((request) async {
      if (request.url.path.endsWith('/login')) {
        expect(jsonDecode(request.body),
            {'identifier': 'user', 'password': 'test'});
        return response({'status': 'success', 'token': 'test-token'});
      }
      expect(request.headers['Authorization'], 'Bearer test-token');
      if (request.url.path.endsWith('/profile')) {
        return response({
          'user': {'id': 'uid', 'role': 'customer', 'tenant_code': 'TEST'}
        });
      }
      expect(request.headers['X-Tenant-Code'], 'TEST');
      return response({'filings': []});
    });
    addTearDown(api.dispose);
    expect((await api.signIn('user', 'test')).role, WorkspaceRole.customer);
    await api.get('/filings/recent');
  });

  test('failed login and unsupported roles never open a workspace', () async {
    final denied =
        apiWith((_) async => response({'message': 'Invalid credentials'}, 401));
    addTearDown(denied.dispose);
    await expectLater(denied.signIn('admin', 'bad'), throwsA(isA<ApiError>()));
    expect(denied.sessionToken, isNull);
    expect(() => account('employee'), throwsA(isA<ApiError>()));
  });

  test('expired session clears the bearer and reports expiration', () async {
    final api = apiWith((request) async => request.url.path.endsWith('/profile')
        ? response({
            'user': {'id': 'uid', 'role': 'retailer'}
          })
        : response({'message': 'Session expired'}, 401));
    addTearDown(api.dispose);
    await api.restore('test-token');
    var expired = false;
    api.onSessionExpired = () => expired = true;
    await expectLater(api.get('/pricing'), throwsA(isA<ApiError>()));
    expect(api.sessionToken, isNull);
    expect(expired, isTrue);
  });

  testWidgets('login retains its error and has no PIN field', (tester) async {
    final api =
        apiWith((_) async => response({'message': 'Invalid credentials'}, 401));
    addTearDown(api.dispose);
    await tester.pumpWidget(MaterialApp(
        home: WorkspaceLogin(
      api: api,
      signIn: (id, password, _) async {
        await api.signIn(id, password);
      },
    )));
    expect(find.textContaining('PIN'), findsNothing);
    await tester.enterText(
        find.byType(TextFormField).at(0), 'user@example.com');
    await tester.enterText(find.byType(TextFormField).at(1), 'wrong');
    await tester.ensureVisible(find.widgetWithText(FilledButton, 'Sign in'));
    await tester.tap(find.widgetWithText(FilledButton, 'Sign in'));
    await tester.pumpAndSettle();
    expect(find.text('Invalid credentials'), findsOneWidget);
  });

  testWidgets('all workspaces use role-specific destinations', (tester) async {
    final api = apiWith((_) async => response({}));
    addTearDown(api.dispose);
    for (final (role, labels) in [
      ('customer', ['Home', 'Filings', 'Invoices', 'Documents']),
      ('retailer', ['Home', 'Customers', 'Filings', 'Wallet', 'Reports']),
      ('admin', ['Home', 'Reviews', 'Reports']),
      ('super_admin', ['Home', 'Reviews', 'Wallet', 'Reports']),
    ]) {
      await tester.pumpWidget(MaterialApp(
          home: WorkspaceHome(
        key: ValueKey(role),
        account: account(role, ['reports', 'gstr_filing']),
        api: api,
        signOut: () {},
      )));
      final nav = tester.widget<NavigationBar>(find.byType(NavigationBar));
      expect(
          nav.destinations
              .cast<NavigationDestination>()
              .map((item) => item.label),
          labels);
      expect(find.text('Passport'), findsNothing);
      expect(find.text('PAN Card'), findsNothing);
      if (role == 'retailer') {
        expect(find.text('GST filing'), findsOneWidget);
        expect(find.text('IT filing'), findsNothing);
      }
    }
  });

  testWidgets('Customer sees a locked current month and can choose an open one',
      (tester) async {
    final locked = monthKey(DateTime.now());
    final api =
        apiWith((request) async => request.url.path.endsWith('locked-months')
            ? response({
                'locked_months': [locked]
              })
            : response({'invoices': []}));
    addTearDown(api.dispose);
    await tester.pumpWidget(
        MaterialApp(home: Scaffold(body: CustomerInvoices(api: api))));
    await tester.pumpAndSettle();
    final picker = tester.widget<DropdownButtonFormField<String>>(
        find.byType(DropdownButtonFormField<String>));
    expect(picker.initialValue, locked);
    expect(find.text('Month locked'), findsOneWidget);
    expect(
        tester
            .widget<FilledButton>(find.ancestor(
                of: find.text('Upload invoice'),
                matching:
                    find.byWidgetPredicate((widget) => widget is FilledButton)))
            .onPressed,
        isNull);
    await tester.tap(find.byType(DropdownButtonFormField<String>));
    await tester.pumpAndSettle();
    final choices = tester.widgetList<DropdownMenuItem<String>>(
        find.byType(DropdownMenuItem<String>));
    expect(
        choices
            .where((item) => item.value == locked)
            .every((item) => !item.enabled),
        isTrue);
    final now = DateTime.now();
    final previousMonth = monthKey(DateTime(now.year, now.month - 1));
    final next = choices.firstWhere((item) => item.value == previousMonth);
    expect(next.enabled, isTrue);
    final label = (next.child as Text).data!;
    await tester.tap(find.text(label).hitTestable());
    await tester.pumpAndSettle();
    expect(
        tester
            .widget<FilledButton>(find.ancestor(
                of: find.text('Upload invoice'),
                matching:
                    find.byWidgetPredicate((widget) => widget is FilledButton)))
            .onPressed,
        isNotNull);
  });

  testWidgets(
      'Admin rejects an IT filing with the correct category and a required reason',
      (tester) async {
    Json? submitted;
    final api = apiWith((request) async {
      if (request.method == 'POST') {
        submitted = jsonDecode(request.body) as Json;
        return response({'status': 'success'});
      }
      return response({
        'applications': [
          {
            'id': 'itr-1',
            'service_name': 'Income tax return',
            'service_category': 'itr',
            'status': 'PENDING_APPROVAL'
          },
          {
            'id': 'gst-1',
            'service_name': 'GST return',
            'service_category': 'gstr_filing',
            'status': 'PENDING_APPROVAL'
          },
        ]
      });
    });
    addTearDown(api.dispose);
    await tester.pumpWidget(MaterialApp(
        home: Scaffold(
            body: ReviewsPanel(
                api: api, account: account('admin', ['itr_filing'])))));
    await tester.pumpAndSettle();
    expect(find.text('GST return'), findsNothing);
    await tester.tap(find.text('Income tax return'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Reject with reason'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Confirm rejection'));
    await tester.pumpAndSettle();
    expect(submitted, isNull);
    await tester.enterText(
        find.byType(TextFormField), 'Please upload a clear copy.');
    await tester.tap(find.text('Confirm rejection'));
    await tester.pumpAndSettle();
    expect(submitted, {
      'application_id': 'itr-1',
      'service_category': 'itr',
      'rejection_remarks': 'Please upload a clear copy.'
    });
  });
  testWidgets(
      'Super Admin verifies a wallet credit once and refreshes its status',
      (tester) async {
    var posts = 0;
    final api = apiWith((request) async {
      if (request.method == 'POST') {
        posts++;
        expect(request.url.path, '/api/v1/wallet/requests/approve');
        expect((jsonDecode(request.body) as Json)['request_id'], 'wallet-1');
        return response({'status': 'success'});
      }
      return response({
        'requests': [
          {
            'id': 'wallet-1',
            'requester_name': 'Sample retailer',
            'amount': 5000,
            'reference_no': 'TEST8402',
            'status': posts == 0 ? 'pending' : 'approved'
          },
        ]
      });
    });
    addTearDown(api.dispose);
    await tester
        .pumpWidget(MaterialApp(home: Scaffold(body: WalletReviews(api: api))));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Sample retailer'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Approve and credit'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Confirm verified credit'));
    await tester.pumpAndSettle();
    expect(posts, 1);
    expect(find.text('TEST8402 · approved'), findsOneWidget);
  });

  testWidgets('A wallet balance rejection keeps the filing draft open',
      (tester) async {
    var submissions = 0;
    await tester.pumpWidget(MaterialApp(
        home: ActionForm(
      title: 'Review filing',
      action: 'Submit',
      fields: const [FieldSpec('notes', 'Notes')],
      submit: (fields, _) async {
        submissions++;
        throw const ApiError('Insufficient wallet balance.', 422);
      },
    )));
    await tester.enterText(find.byType(TextFormField), 'GST draft');
    await tester.tap(find.text('Submit'));
    await tester.pumpAndSettle();
    expect(submissions, 1);
    expect(find.text('Insufficient wallet balance.'), findsOneWidget);
    expect(find.text('GST draft'), findsOneWidget);
  });
  for (final category in ['gstr_filing', 'gst_registration', 'itr']) {
    testWidgets('Admin confirms $category approval with verified evidence',
        (tester) async {
      FilePicker.platform = TestDocumentPicker();
      Json? approval;
      final api = apiWith((request) async {
        if (request.method == 'POST') {
          expect(request.url.path, '/api/v1/service-approvals/approve');
          approval = jsonDecode(request.body) as Json;
          return response({'status': 'success'});
        }
        return response({
          'applications': [
            {
              'id': 'application',
              'service_category': category,
              'service_name': 'Test application',
              'status': approval == null ? 'PENDING' : 'APPROVED'
            }
          ]
        });
      });
      addTearDown(api.dispose);
      await tester.pumpWidget(MaterialApp(
          home: Scaffold(
              body: ReviewsPanel(
        api: api,
        account:
            account('admin', ['gst_registration', 'gstr_filing', 'itr_filing']),
      ))));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Test application'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Approve'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Confirm approval'));
      await tester.pumpAndSettle();
      expect(approval, isNull);
      expect(find.text('Attach the required document.'), findsOneWidget);
      await tester.tap(find.text('Attach PDF or image'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Confirm approval'));
      await tester.pumpAndSettle();
      expect(approval?['application_id'], 'application');
      expect(approval?['service_category'], category);
      expect(approval?['verified_doc_url'],
          startsWith('data:application/pdf;base64,'));
      expect(find.text('Test application'), findsNothing);
    });
  }

  testWidgets('Retailer QR refuses an unconfigured payment account',
      (tester) async {
    final api = apiWith((_) async => response({
          'status': 'success',
          'primary_account': null,
          'primary_upi': {'vpa': 'fallback@example', 'payee_name': 'Fallback'}
        }));
    addTearDown(api.dispose);
    await tester.pumpWidget(MaterialApp(home: UpiTopUp(api: api)));
    await tester.pumpAndSettle();
    expect(find.text('Your company has not configured a UPI payment account.'),
        findsOneWidget);
    expect(find.text('Open UPI app'), findsNothing);
  });

  testWidgets(
    'Retailer checks the IT filing independently of GST in the same month',
    (tester) async {
      final api = apiWith((request) async {
        expect(request.url.path, '/api/v1/customer/invoices');
        expect(request.url.queryParameters['customer_id'], 'customer-id');
        expect(request.url.queryParameters['filing_service'], 'itr');
        return response({
          'invoices': [],
          'filing': {'status': 'PENDING_APPROVAL'},
        });
      });
      addTearDown(api.dispose);
      await tester.pumpWidget(
        MaterialApp(
          home: RetailerFiling(
            api: api,
            customer: const {'id': 'customer-id', 'name': 'Fixture'},
            service: FilingService.it,
          ),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.text('Month already submitted'), findsOneWidget);
      expect(
        tester
            .widget<FilledButton>(
              find.widgetWithText(FilledButton, 'Continue to filing'),
            )
            .onPressed,
        isNull,
      );
    },
  );

  testWidgets('Retailer QR encodes the configured payee and selected amount', (
    tester,
  ) async {
    final api = apiWith(
      (_) async => response({
        'primary_account': {
          'upi_id': 'qa-fixture@example',
          'account_holder': 'Mobile QA Fixture',
        },
      }),
    );
    addTearDown(api.dispose);
    await tester.pumpWidget(MaterialApp(home: UpiTopUp(api: api)));
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(ChoiceChip, money(2500)));
    await tester.pumpAndSettle();
    final qr = tester.widget<QrImageView>(find.byType(QrImageView));
    expect(qr.semanticsLabel, contains(money(2500)));
    final uri = upiPaymentUri('qa-fixture@example', 'Mobile QA Fixture', 2500);
    expect(uri.scheme, 'upi');
    expect(uri.host, 'pay');
    expect(uri.queryParameters, containsPair('pa', 'qa-fixture@example'));
    expect(uri.queryParameters, containsPair('pn', 'Mobile QA Fixture'));
    expect(uri.queryParameters, containsPair('am', '2500.00'));
  });
}
