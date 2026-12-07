# TaxPartner mobile

Flutter workspaces for Customer, Retailer, Admin (including Master Distributor), and Super Admin. The app uses the authenticated TaxPartner API to determine the user's role and enabled service modules.

## Run locally

Use Flutter 3.29.3 with an Android emulator or an iOS simulator. Android debug builds default to `http://10.0.2.2:8888/api/v1` for the emulator. For a physical device or iOS, pass a reachable HTTPS API endpoint.

```sh
flutter pub get
flutter run --dart-define=TAXPARTNER_API_URL=https://your-test-host/api/v1
```

Release builds require an explicit HTTPS API URL and production signing credentials.

## Verify

```sh
flutter analyze
flutter test
flutter build apk --debug
```

The widget tests use fixture API responses. A staging sign-off should cover the four real accounts, document picking, device secure storage, low balance, duplicate submissions, the GST month lock, both decisions, and a UPI scan with a staging payee. An iOS release requires macOS and Xcode.

## Current API coverage

- Customer sees GST and IT filing status, rejection remarks, invoices for open months, and available acknowledgment links. The document vault lists server records.
- Retailer can add customers, submit GST registration, submit monthly GST and IT returns, view wallet activity, generate a QR for the configured payee, and request verification using a payment reference.
- Admin can filter the enabled GST and IT service queues and approve with verified evidence or reject with a reason.
- Super Admin can review filings, verify or reject wallet requests, update the configured UPI payee, and manage explicit account permissions.
- Reports summarize current API results and export the counts as CSV.

Password recovery directs the user to their administrator while the server uses a demo reset endpoint. Wallet credit depends on server-side verification. The current wallet request API accepts a reference without an attachment. The monthly IT endpoint compiles existing invoices. The document vault API returns metadata. Thermal printing and production signing are outside this implementation.
