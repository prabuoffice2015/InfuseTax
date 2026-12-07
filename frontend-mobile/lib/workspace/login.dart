import 'package:flutter/material.dart';
import 'api.dart';

class WorkspaceLogin extends StatefulWidget {
  const WorkspaceLogin({super.key, required this.api, required this.signIn});
  final WorkspaceApi api;
  final Future<void> Function(String, String, bool) signIn;

  @override
  State<WorkspaceLogin> createState() => _WorkspaceLoginState();
}

class _WorkspaceLoginState extends State<WorkspaceLogin> {
  final _form = GlobalKey<FormState>();
  final _login = TextEditingController();
  final _password = TextEditingController();
  bool _remember = false;
  bool _hide = true;
  bool _busy = false;
  bool _reset = false;
  String? _message;
  bool _error = false;

  Future<void> _submit() async {
    if (_busy || !_form.currentState!.validate()) return;
    FocusScope.of(context).unfocus();
    setState(() {
      _busy = true;
      _message = null;
    });
    try {
      if (_reset) {
        if (mounted) {
          setState(() {
            _error = false;
            _message =
                'Contact your TaxPartner administrator to recover access to this account.';
          });
        }
      } else {
        await widget.signIn(_login.text.trim(), _password.text, _remember);
      }
    } on ApiError catch (error) {
      if (mounted) {
        setState(() {
          _error = true;
          _message = error.message;
        });
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  void dispose() {
    _login.dispose();
    _password.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        body: SafeArea(
          child: Center(
            child: SingleChildScrollView(
              padding: const EdgeInsets.all(24),
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 440),
                child: AutofillGroup(
                  child: Form(
                    key: _form,
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        const Icon(Icons.layers_rounded,
                            color: Color(0xff244dd3), size: 52),
                        const SizedBox(height: 16),
                        Text('TaxPartner',
                            textAlign: TextAlign.center,
                            style: Theme.of(context)
                                .textTheme
                                .headlineLarge
                                ?.copyWith(fontWeight: FontWeight.w800)),
                        const SizedBox(height: 24),
                        Text(_reset ? 'Reset password' : 'Sign in',
                            style: Theme.of(context).textTheme.headlineSmall),
                        const SizedBox(height: 14),
                        TextFormField(
                          controller: _login,
                          enabled: !_busy,
                          autofillHints: [
                            _reset
                                ? AutofillHints.email
                                : AutofillHints.username
                          ],
                          decoration: InputDecoration(
                              labelText: _reset
                                  ? 'Registered email'
                                  : 'Email or login ID'),
                          validator: (value) => value == null ||
                                  value.trim().isEmpty
                              ? 'Enter your ${_reset ? 'registered email' : 'login ID'}.'
                              : null,
                        ),
                        if (!_reset) ...[
                          const SizedBox(height: 12),
                          TextFormField(
                            controller: _password,
                            enabled: !_busy,
                            obscureText: _hide,
                            autofillHints: const [AutofillHints.password],
                            onFieldSubmitted: (_) => _submit(),
                            validator: (value) => value == null || value.isEmpty
                                ? 'Enter your password.'
                                : null,
                            decoration: InputDecoration(
                              labelText: 'Password',
                              suffixIcon: IconButton(
                                tooltip:
                                    _hide ? 'Show password' : 'Hide password',
                                onPressed: () => setState(() => _hide = !_hide),
                                icon: Icon(_hide
                                    ? Icons.visibility_outlined
                                    : Icons.visibility_off_outlined),
                              ),
                            ),
                          ),
                          CheckboxListTile(
                            value: _remember,
                            onChanged: _busy
                                ? null
                                : (checked) => setState(
                                    () => _remember = checked ?? false),
                            title: const Text('Remember session'),
                            contentPadding: EdgeInsets.zero,
                          ),
                        ],
                        if (_message != null)
                          Padding(
                            padding: const EdgeInsets.symmetric(vertical: 12),
                            child: Semantics(
                                liveRegion: true,
                                child: Text(_message!,
                                    style: TextStyle(
                                        color: _error
                                            ? Theme.of(context)
                                                .colorScheme
                                                .error
                                            : null))),
                          ),
                        FilledButton(
                          onPressed: _busy ? null : _submit,
                          child: Text(_busy
                              ? 'Please wait…'
                              : _reset
                                  ? 'Show recovery instructions'
                                  : 'Sign in'),
                        ),
                        TextButton(
                          onPressed: _busy
                              ? null
                              : () => setState(() {
                                    _reset = !_reset;
                                    _message = null;
                                    _password.clear();
                                    _form.currentState?.reset();
                                  }),
                          child: Text(
                              _reset ? 'Back to sign in' : 'Forgot password?'),
                        ),
                      ],
                    ),
                  ),
                ),
              ),
            ),
          ),
        ),
      );
}
