import 'dart:convert';

import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:intl/intl.dart';
import 'package:url_launcher/url_launcher.dart';

import 'api.dart';

const blue = Color(0xff244dd3);
String money(Object? amount) =>
    NumberFormat.currency(locale: 'en_IN', symbol: '₹').format(number(amount));
String monthKey(DateTime month) => DateFormat('yyyy-MM').format(month);
String status(Json row) => value(row, 'status', 'Pending').toLowerCase();
String statusLabel(Json row) => status(row).replaceAll('_', ' ');
bool pending(Json row) => {
      'pending',
      'pending_approval',
      'waiting_verification',
      'submitted'
    }.contains(status(row));

void notice(BuildContext context, String message) {
  ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(message)));
}

Future<void> openDocument(BuildContext context, String link) async {
  if (link.startsWith('data:image/') && link.contains(';base64,')) {
    try {
      final bytes = base64Decode(link.substring(link.indexOf(',') + 1));
      await showDialog<void>(
        context: context,
        builder: (context) =>
            Dialog(child: InteractiveViewer(child: Image.memory(bytes))),
      );
    } on FormatException {
      if (context.mounted) notice(context, 'This image could not be opened.');
    }
    return;
  }
  const pdfPrefix = 'data:application/pdf;base64,';
  if (link.startsWith(pdfPrefix)) {
    try {
      await FilePicker.platform.saveFile(
        dialogTitle: 'Save PDF',
        fileName: 'taxpartner-document.pdf',
        type: FileType.custom,
        allowedExtensions: ['pdf'],
        bytes: base64Decode(link.substring(pdfPrefix.length)),
      );
    } catch (_) {
      if (context.mounted) notice(context, 'The PDF could not be saved.');
    }
    return;
  }
  final uri = Uri.tryParse(link);
  if (uri == null || uri.scheme != 'https' || uri.host.isEmpty) {
    notice(context, 'A downloadable document link is unavailable.');
    return;
  }
  try {
    if (await launchUrl(uri, mode: LaunchMode.externalApplication)) return;
  } catch (_) {
    // Report the same error when there is no application to handle the link.
  }
  if (context.mounted) notice(context, 'This document could not be opened.');
}

class Attachment {
  const Attachment(this.name, this.url);
  final String name;
  final String url;

  static Future<Attachment?> pick() async {
    const types = {
      'pdf': 'application/pdf',
      'jpg': 'image/jpeg',
      'jpeg': 'image/jpeg',
      'png': 'image/png',
    };
    final result = await FilePicker.platform.pickFiles(
      type: FileType.custom,
      allowedExtensions: types.keys.toList(),
      withData: true,
    );
    if (result == null) return null;
    final file = result.files.single;
    final bytes = file.bytes;
    final type = types[file.extension?.toLowerCase()];
    if (type == null ||
        bytes == null ||
        bytes.isEmpty ||
        bytes.length > 5 * 1024 * 1024) {
      throw const ApiError('Choose a PDF, JPG or PNG up to 5 MB.');
    }
    return Attachment(file.name, 'data:$type;base64,${base64Encode(bytes)}');
  }
}

class HeroCard extends StatelessWidget {
  const HeroCard(this.label, this.title, this.description,
      {super.key, required this.icon});
  final String label;
  final String title;
  final String description;
  final IconData icon;

  @override
  Widget build(BuildContext context) => Container(
        decoration: BoxDecoration(
          borderRadius: BorderRadius.circular(24),
          gradient: const LinearGradient(
              colors: [Color(0xff162a77), Color(0xff315be5)]),
        ),
        padding: const EdgeInsets.all(20),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            Expanded(
                child: Text(label,
                    style: const TextStyle(
                        color: Colors.white, fontWeight: FontWeight.w600))),
            Icon(icon, color: Colors.white),
          ]),
          const SizedBox(height: 10),
          Text(title,
              style: const TextStyle(
                  color: Colors.white,
                  fontSize: 28,
                  fontWeight: FontWeight.w800)),
          if (description.isNotEmpty)
            Text(description, style: const TextStyle(color: Colors.white)),
        ]),
      );
}

class Tile extends StatelessWidget {
  const Tile(this.title, this.subtitle, this.icon,
      {super.key, this.onTap, this.trailing});
  final String title;
  final String subtitle;
  final IconData icon;
  final VoidCallback? onTap;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) => Card(
        color: Colors.white,
        elevation: 0,
        margin: const EdgeInsets.symmetric(vertical: 4),
        child: ListTile(
          leading: CircleAvatar(
              backgroundColor: const Color(0xffe8eeff),
              child: Icon(icon, color: blue)),
          title:
              Text(title, style: const TextStyle(fontWeight: FontWeight.w700)),
          subtitle: subtitle.isEmpty ? null : Text(subtitle),
          trailing: trailing ??
              (onTap == null ? null : const Icon(Icons.chevron_right)),
          onTap: onTap,
        ),
      );
}

class ScreenList extends StatelessWidget {
  const ScreenList({super.key, required this.children});
  final List<Widget> children;

  @override
  Widget build(BuildContext context) => ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
        children: [
          for (final child in children)
            Padding(padding: const EdgeInsets.only(bottom: 8), child: child),
        ],
      );
}

class RemotePanel<T> extends StatefulWidget {
  const RemotePanel({super.key, required this.load, required this.builder});
  final Future<T> Function() load;
  final List<Widget> Function(BuildContext, T, VoidCallback) builder;

  @override
  State<RemotePanel<T>> createState() => _RemotePanelState<T>();
}

class _RemotePanelState<T> extends State<RemotePanel<T>> {
  late Future<T> _future = widget.load();
  void _retry() {
    setState(() {
      _future = widget.load();
    });
  }

  @override
  Widget build(BuildContext context) => FutureBuilder<T>(
        future: _future,
        builder: (context, snapshot) {
          if (snapshot.connectionState != ConnectionState.done) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snapshot.hasError) {
            return ScreenList(children: [
              Text(snapshot.error is ApiError
                  ? snapshot.error.toString()
                  : 'Unable to load this screen.'),
              OutlinedButton(onPressed: _retry, child: const Text('Retry')),
            ]);
          }
          final children =
              widget.builder(context, snapshot.requireData, _retry);
          return RefreshIndicator(
            onRefresh: () async {
              _retry();
              try {
                await _future;
              } catch (_) {/* Displayed by the builder. */}
            },
            child: ScreenList(
                children: children.isEmpty
                    ? const [Text('No records yet.')]
                    : children),
          );
        },
      );
}

class FieldSpec {
  const FieldSpec(this.key, this.title,
      {this.initial = '',
      this.options = const [],
      this.optional = false,
      this.numeric = false,
      this.secret = false});
  final String key;
  final String title;
  final String initial;
  final List<String> options;
  final bool optional;
  final bool numeric;
  final bool secret;
}

class ActionForm extends StatefulWidget {
  const ActionForm({
    super.key,
    required this.title,
    required this.action,
    required this.fields,
    required this.submit,
    this.attachment = false,
    this.details,
  });
  final String title;
  final String action;
  final List<FieldSpec> fields;
  final Future<void> Function(Json, Attachment?) submit;
  final bool attachment;
  final Widget? details;

  @override
  State<ActionForm> createState() => _ActionFormState();
}

class _ActionFormState extends State<ActionForm> {
  final _form = GlobalKey<FormState>();
  late final Json _values = {
    for (final field in widget.fields) field.key: field.initial
  };
  Attachment? _file;
  String? _error;
  bool _busy = false;

  Future<void> _choose() async {
    setState(() => _busy = true);
    try {
      final file = await Attachment.pick();
      if (mounted && file != null) {
        setState(() {
          _file = file;
          _error = null;
        });
      }
    } catch (error) {
      if (mounted) {
        setState(() => _error = error is ApiError
            ? error.message
            : 'Unable to select the document.');
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _submit() async {
    if (_busy || !_form.currentState!.validate()) return;
    if (widget.attachment && _file == null) {
      setState(() => _error = 'Attach the required document.');
      return;
    }
    FocusScope.of(context).unfocus();
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await widget.submit(_values, _file);
      if (mounted) Navigator.of(context).pop(true);
    } on ApiError catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: Text(widget.title)),
        body: Form(
            key: _form,
            child: ScreenList(children: [
              if (widget.details != null) widget.details!,
              for (final field in widget.fields)
                if (field.options.isNotEmpty)
                  DropdownButtonFormField<String>(
                    value: field.initial.isEmpty ? null : field.initial,
                    isExpanded: true,
                    decoration: InputDecoration(labelText: field.title),
                    items: [
                      for (final option in field.options)
                        DropdownMenuItem(value: option, child: Text(option))
                    ],
                    validator: (value) =>
                        value == null ? 'Choose an option.' : null,
                    onChanged:
                        _busy ? null : (value) => _values[field.key] = value,
                  )
                else
                  TextFormField(
                    initialValue: field.initial,
                    enabled: !_busy,
                    obscureText: field.secret,
                    keyboardType: field.numeric
                        ? const TextInputType.numberWithOptions(decimal: true)
                        : null,
                    decoration: InputDecoration(labelText: field.title),
                    onChanged: (value) => _values[field.key] =
                        field.secret ? value : value.trim(),
                    validator: (value) {
                      final text = (value ?? '').trim();
                      if (text.isEmpty) {
                        return field.optional
                            ? null
                            : 'Enter ${field.title.toLowerCase()}.';
                      }
                      if (field.numeric) {
                        final amount = num.tryParse(text);
                        if (amount == null || !amount.isFinite || amount < 0) {
                          return 'Enter a valid amount.';
                        }
                      }
                      return null;
                    },
                  ),
              if (widget.attachment)
                OutlinedButton.icon(
                    onPressed: _busy ? null : _choose,
                    icon: const Icon(Icons.upload_file),
                    label: Text(_file?.name ?? 'Attach PDF or image')),
              if (_error != null)
                Semantics(
                    liveRegion: true,
                    child: Text(_error!,
                        style: TextStyle(
                            color: Theme.of(context).colorScheme.error))),
              FilledButton(
                  onPressed: _busy ? null : _submit,
                  child: Text(_busy ? 'Working…' : widget.action)),
            ])),
      );
}
