import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/reference/regions.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';

/// One thing to pick: the [value] the API wants and the words for it.
class Choice {
  const Choice(this.value, this.label, [this.caption]);

  final String value;
  final String label;
  final String? caption;
}

/// Picks one of a long list (countries, currencies, timezones) on a screen of its own, with a search box. Returns the
/// value, or null when the user went back.
Future<String?> pickChoice(
  BuildContext context, {
  required String title,
  required String current,
  required List<Choice> choices,
}) => Navigator.of(context).push(
  MaterialPageRoute<String>(
    builder: (_) => ChoiceScreen(title: title, current: current, choices: choices),
  ),
);

class ChoiceScreen extends StatefulWidget {
  const ChoiceScreen({super.key, required this.title, required this.current, required this.choices});

  final String title;
  final String current;
  final List<Choice> choices;

  @override
  State<ChoiceScreen> createState() => _ChoiceScreenState();
}

class _ChoiceScreenState extends State<ChoiceScreen> {
  String _query = '';

  @override
  Widget build(BuildContext context) {
    final query = searchable(_query.trim());
    final found = [
      for (final choice in widget.choices)
        if (searchable('${choice.label} ${choice.caption ?? ''} ${choice.value}').contains(query)) choice,
    ];
    const gutter = AppSpacing.gutter;
    return Scaffold(
      appBar: AppBar(title: Text(widget.title)),
      body: SafeArea(
        child: Column(
          children: [
            Padding(
              padding: const EdgeInsetsDirectional.fromSTEB(gutter, AppSpacing.sm, gutter, AppSpacing.md),
              child: AppTextField(
                key: const Key('choice-search'),
                label: context.t('common.search'),
                textInputAction: TextInputAction.search,
                onChanged: (value) => setState(() => _query = value),
              ),
            ),
            Expanded(
              child: found.isEmpty
                  ? SingleChildScrollView(child: EmptyState(message: context.t('common.no_match')))
                  : ListView.builder(
                      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.xl),
                      itemCount: found.length,
                      itemBuilder: (context, index) => _row(context, found[index]),
                    ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _row(BuildContext context, Choice choice) => AppListRow(
    key: ValueKey('choice-${choice.value}'),
    title: choice.label,
    caption: choice.caption,
    trailing: choice.value == widget.current
        ? Semantics(
            label: context.t('common.selected'),
            child: const Icon(LucideIcons.check, color: AppColors.primary),
          )
        : null,
    onTap: () => Navigator.of(context).pop(choice.value),
  );
}

/// Text as it is compared when searching: without case, without Arabic vowel marks, and with the letters people write
/// one for another (أ إ آ for ا, ى for ي, ة for ه) made the same.
String searchable(String text) => text
    .toLowerCase()
    .replaceAll(RegExp('[\u064B-\u0652\u0640]'), '')
    .replaceAll(RegExp('[أإآٱ]'), 'ا')
    .replaceAll('ى', 'ي')
    .replaceAll('ة', 'ه')
    .replaceAll('_', ' ');

/// A country in the app's language. One without a name here shows its code.
String countryName(AppStrings strings, String code) => strings.maybe('country.$code') ?? code;

/// A currency in the app's language, with its code: names alone are easy to mistake (nine countries have a "dinar").
String currencyName(AppStrings strings, String code) {
  final name = strings.maybe('currency.$code');
  return name == null ? code : '$name ($code)';
}

/// The countries the API accepts, the region's own first, then by name. [current] stays in the list even when the app
/// does not know it.
List<Choice> countryChoices(AppStrings strings, String current) =>
    _nearbyFirst(first: nearbyCountries, all: {...regions.keys, current}, label: (code) => countryName(strings, code));

/// The currencies the API accepts, the region's own and the big ones first, then by name.
List<Choice> currencyChoices(AppStrings strings, String current) => _nearbyFirst(
  first: {for (final country in nearbyCountries) regions[country]!.currency, 'USD', 'EUR', 'GBP'},
  all: {for (final region in regions.values) region.currency, current},
  label: (code) => currencyName(strings, code),
);

/// The timezones of [country] first, then of the region, then all.
List<Choice> timezoneChoices(AppStrings strings, {required String country, required String current}) {
  final countries = {if (regions.containsKey(country)) country, ...nearbyCountries, ...regions.keys};
  final seen = <String>{};
  return [
    if (current.isNotEmpty && !regions.values.any((region) => region.timezones.contains(current)))
      Choice(current, current),
    for (final code in countries)
      for (final zone in regions[code]!.timezones)
        if (seen.add(zone)) Choice(zone, zone, countryName(strings, code)),
  ];
}

List<Choice> _nearbyFirst({
  required Iterable<String> first,
  required Set<String> all,
  required String Function(String code) label,
}) {
  final rest = [
    for (final code in all)
      if (code.isNotEmpty && !first.contains(code)) Choice(code, label(code)),
  ]..sort((a, b) => searchable(a.label).compareTo(searchable(b.label)));
  return [for (final code in first) Choice(code, label(code)), ...rest];
}
