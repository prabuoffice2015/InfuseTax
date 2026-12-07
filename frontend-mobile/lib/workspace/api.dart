import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:http/http.dart' as http;

typedef Json = Map<String, dynamic>;

Json object(Object? value) => value is Json ? value : {};
List<Json> records(Object? value) =>
    value is List ? value.whereType<Json>().toList() : [];
String value(Json row, String key, [String fallback = '']) =>
    row[key]?.toString() ?? fallback;
num number(Object? input) => num.tryParse(input?.toString() ?? '') ?? 0;

enum WorkspaceRole {
  customer('Customer'),
  retailer('Retailer'),
  admin('Admin'),
  superAdmin('Super Admin');

  const WorkspaceRole(this.label);
  final String label;

  static WorkspaceRole parse(Object? name) => switch (name) {
        'customer' => customer,
        'retailer' => retailer,
        'admin' || 'distributor' => admin,
        'super_admin' => superAdmin,
        _ => throw const ApiError(
            'This account does not have a mobile workspace.'),
      };
}

class Account {
  Account(Json user)
      : id = value(user, 'id'),
        name = value(user, 'name', 'TaxPartner'),
        tenant = value(user, 'tenant_code', value(user, 'tenant')),
        role = WorkspaceRole.parse(user['role']),
        permissions = (user['permissions'] is List
                ? (user['permissions'] as List).whereType<String>()
                : value(user, 'enabled_services').split(','))
            .map((permission) => permission.trim())
            .toSet();

  final String id;
  final String name;
  final String tenant;
  final WorkspaceRole role;
  final Set<String> permissions;

  bool allows(String permission) =>
      role == WorkspaceRole.superAdmin ||
      permissions.contains('all') ||
      permissions.contains(permission);
}

class ApiError implements Exception {
  const ApiError(this.message, [this.status]);
  final String message;
  final int? status;
  @override
  String toString() => message;
}

class WorkspaceApi {
  WorkspaceApi({http.Client? client, String? endpoint})
      : _client = client ?? http.Client(),
        _base = endpoint ??
            const String.fromEnvironment(
              'TAXPARTNER_API_URL',
              defaultValue: kReleaseMode ? '' : 'http://10.0.2.2:8888/api/v1',
            );

  final http.Client _client;
  final String _base;
  String? _token;
  String? _tenant;
  VoidCallback? onSessionExpired;

  void clear() {
    _token = null;
    _tenant = null;
  }

  void dispose() => _client.close();

  Future<Account> signIn(String login, String password) async {
    clear();
    final data =
        await post('/auth/login', {'identifier': login, 'password': password});
    final token = value(data, 'token');
    if (token.isEmpty) {
      throw const ApiError('The server did not return a session.');
    }
    return restore(token);
  }

  Future<Account> restore(String token) async {
    _token = token;
    try {
      final data = await get('/auth/profile');
      final account = Account(object(data['user']));
      if (account.id.isEmpty) {
        throw const ApiError('The profile is incomplete.');
      }
      _tenant = account.tenant;
      return account;
    } catch (_) {
      clear();
      rethrow;
    }
  }

  String? get sessionToken => _token;

  Future<Json> get(String path, [Map<String, String>? query]) =>
      _request('GET', path, query: query);
  Future<Json> post(String path, Json fields) =>
      _request('POST', path, fields: fields);

  Future<Json> _request(String method, String path,
      {Map<String, String>? query, Json? fields}) async {
    final base = Uri.tryParse(_base);
    if (base == null ||
        base.host.isEmpty ||
        (base.scheme != 'https' && (kReleaseMode || base.scheme != 'http'))) {
      throw const ApiError('Configure the TaxPartner API before signing in.');
    }
    final uri = base.replace(
      path: '${base.path.replaceFirst(RegExp(r'/$'), '')}$path',
      queryParameters: query,
    );
    final token = _token;
    final headers = {
      'Accept': 'application/json',
      if (fields != null) 'Content-Type': 'application/json',
      if (token != null) 'Authorization': 'Bearer $token',
      if (_tenant?.isNotEmpty ?? false) 'X-Tenant-Code': _tenant!,
    };
    final http.Response response;
    try {
      response = await (fields == null
              ? _client.get(uri, headers: headers)
              : _client.post(uri, headers: headers, body: jsonEncode(fields)))
          .timeout(const Duration(seconds: 30));
    } on TimeoutException {
      throw const ApiError(
          'The server timed out. Refresh to check the result before retrying.');
    } on http.ClientException {
      throw const ApiError(
          'Could not reach TaxPartner. Check your connection and try again.');
    }
    if (response.statusCode == 401 && token != null && token == _token) {
      clear();
      onSessionExpired?.call();
    }
    final Json body;
    try {
      body = object(jsonDecode(utf8.decode(response.bodyBytes)));
    } on FormatException {
      throw ApiError(
          'TaxPartner returned an unreadable response.', response.statusCode);
    }
    if (response.statusCode < 200 ||
        response.statusCode >= 300 ||
        body.isEmpty ||
        body['status'] == 'error' ||
        body['success'] == false) {
      throw ApiError(
        response.statusCode >= 500
            ? 'TaxPartner could not complete the request. Try again later.'
            : value(body, 'message', 'The request could not be completed.'),
        response.statusCode,
      );
    }
    return body;
  }
}
