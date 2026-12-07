import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import 'workspace/api.dart';
import 'workspace/login.dart';
import 'workspace/workspaces.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  runApp(const InfuseTaxMobileApp());
}

class InfuseTaxMobileApp extends StatefulWidget {
  const InfuseTaxMobileApp({super.key, this.api});
  final WorkspaceApi? api;

  @override
  State<InfuseTaxMobileApp> createState() => _InfuseTaxMobileAppState();
}

class _InfuseTaxMobileAppState extends State<InfuseTaxMobileApp> {
  static const _sessionKey = 'taxpartner_session';
  final _storage = const FlutterSecureStorage();
  final _navigator = GlobalKey<NavigatorState>();
  late final WorkspaceApi _api = widget.api ?? WorkspaceApi();
  Account? _account;
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _restore();
  }

  Future<void> _restore() async {
    try {
      final token = await _storage.read(key: _sessionKey);
      if (token != null) _account = await _api.restore(token);
    } catch (_) {
      _api.clear();
    }
    if (!mounted) return;
    _api.onSessionExpired = _signOut;
    setState(() => _loading = false);
  }

  Future<void> _signIn(String login, String password, bool remember) async {
    final account = await _api.signIn(login, password);
    try {
      if (remember) {
        await _storage.write(key: _sessionKey, value: _api.sessionToken);
      } else {
        await _storage.delete(key: _sessionKey);
      }
    } catch (_) {
      _api.clear();
      throw const ApiError('Could not update saved sign-in settings.');
    }
    if (mounted) setState(() => _account = account);
  }

  void _signOut() {
    _api.clear();
    _storage.delete(key: _sessionKey).catchError((Object _) {});
    if (!mounted) return;
    _navigator.currentState?.popUntil((route) => route.isFirst);
    setState(() => _account = null);
  }

  @override
  void dispose() {
    _api.onSessionExpired = null;
    if (widget.api == null) _api.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => MaterialApp(
        navigatorKey: _navigator,
        title: 'TaxPartner',
        debugShowCheckedModeBanner: false,
        theme: ThemeData(
          colorScheme: ColorScheme.fromSeed(seedColor: const Color(0xff244dd3)),
          scaffoldBackgroundColor: const Color(0xfff3f6fc),
          useMaterial3: true,
          appBarTheme: const AppBarTheme(backgroundColor: Color(0xfff3f6fc)),
          inputDecorationTheme: const InputDecorationTheme(
            border: OutlineInputBorder(
                borderRadius: BorderRadius.all(Radius.circular(14))),
            filled: true,
            fillColor: Colors.white,
          ),
        ),
        home: _loading
            ? const Scaffold(body: Center(child: CircularProgressIndicator()))
            : _account == null
                ? WorkspaceLogin(api: _api, signIn: _signIn)
                : WorkspaceHome(
                    account: _account!, api: _api, signOut: _signOut),
      );
}
