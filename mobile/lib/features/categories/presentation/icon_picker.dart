import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/category.dart';
import 'category_looks.dart';
import 'parts.dart';

/// Picks one of [categoryIcons], shown in [color]. Returns null when the sheet was closed without a choice; the name
/// in the answer is null for "no icon".
Future<({String? icon})?> pickCategoryIcon(BuildContext context, {String? current, String? color}) =>
    PickerSheet.show(context, (_) => _IconPicker(current: current, color: color));

class _IconPicker extends StatefulWidget {
  const _IconPicker({this.current, this.color});

  final String? current;
  final String? color;

  @override
  State<_IconPicker> createState() => _IconPickerState();
}

class _IconPickerState extends State<_IconPicker> {
  final _search = TextEditingController();

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final query = searchKey(_search.text);
    // The Lucide name is searched too, for people who know the English word.
    final found = [
      for (final name in categoryIcons.keys)
        if (searchKey('${context.t('categories.icon.$name')} $name').contains(query)) name,
    ];
    final scale = MediaQuery.textScalerOf(context);
    return PickerSheet(
      title: context.t('categories.icon'),
      search: _search,
      onSearch: (_) => setState(() {}),
      body: found.isEmpty
          ? SingleChildScrollView(
              padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.gutter),
              child: EmptyState(message: context.t('common.no_match')),
            )
          : GridView.builder(
              padding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.md, 0, AppSpacing.md, AppSpacing.xl),
              gridDelegate: SliverGridDelegateWithMaxCrossAxisExtent(
                maxCrossAxisExtent: scale.scale(96),
                // The icon, its space, and two lines of the label.
                mainAxisExtent: 60 + scale.scale(AppText.caption.fontSize! * 1.5 * 2),
              ),
              itemCount: found.length + (query.isEmpty ? 1 : 0),
              itemBuilder: (context, index) {
                if (query.isNotEmpty) return _tile(context, found[index]);
                return _tile(context, index == 0 ? null : found[index - 1]);
              },
            ),
    );
  }

  Widget _tile(BuildContext context, String? name) {
    final selected = name == widget.current;
    return Semantics(
      button: true,
      selected: selected,
      child: InkWell(
        key: ValueKey('icon-${name ?? 'none'}'),
        borderRadius: BorderRadius.circular(AppRadius.nav),
        onTap: () => Navigator.of(context).pop((icon: name)),
        child: Container(
          padding: const EdgeInsetsDirectional.all(AppSpacing.sm),
          decoration: BoxDecoration(
            color: selected ? AppColors.primarySoft : null,
            borderRadius: BorderRadius.circular(AppRadius.nav),
          ),
          child: Column(
            children: [
              const SizedBox(height: AppSpacing.xs),
              Icon(
                name == null ? LucideIcons.ban : categoryIcons[name],
                color: name == null ? AppColors.muted : parseCategoryColor(widget.color) ?? AppColors.ink,
              ),
              const SizedBox(height: AppSpacing.xs),
              Expanded(
                child: Text(
                  context.t(name == null ? 'categories.icon_none' : 'categories.icon.$name'),
                  style: AppText.caption.copyWith(color: AppColors.ink),
                  textAlign: TextAlign.center,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// The palette: a round swatch per colour, with "no colour" first. A colour from elsewhere that is not in the palette
/// stands at the end while it is the [current] one.
class ColorChoice extends StatelessWidget {
  const ColorChoice({super.key, required this.current, required this.onChanged});

  final String? current;

  /// Null means no colour.
  final ValueChanged<String?> onChanged;

  @override
  Widget build(BuildContext context) {
    final current = this.current?.toUpperCase();
    return Wrap(
      spacing: AppSpacing.xs,
      runSpacing: AppSpacing.xs,
      children: [
        _swatch(context, 'none', null, context.t('categories.color_none'), current == null),
        for (final MapEntry(key: name, value: hex) in categoryColors.entries)
          _swatch(context, name, hex, context.t('categories.color.$name'), current == hex),
        if (current != null && !categoryColors.containsValue(current))
          _swatch(context, 'other', current, context.t('categories.color_other'), true),
      ],
    );
  }

  Widget _swatch(BuildContext context, String name, String? hex, String label, bool selected) {
    return Tooltip(
      message: label,
      excludeFromSemantics: true,
      child: Semantics(
        label: label,
        button: true,
        selected: selected,
        inMutuallyExclusiveGroup: true,
        child: InkResponse(
          key: ValueKey('color-$name'),
          onTap: () => onChanged(hex),
          radius: AppSpacing.touch / 2,
          child: SizedBox.square(
            dimension: AppSpacing.touchPrimary,
            child: Center(
              child: Container(
                width: 36,
                height: 36,
                decoration: BoxDecoration(color: parseCategoryColor(hex) ?? AppColors.surface, shape: BoxShape.circle),
                child: selected
                    ? Icon(LucideIcons.check, size: 20, color: hex == null ? AppColors.ink : AppColors.onPrimary)
                    : hex == null
                    ? const Icon(LucideIcons.ban, size: 20, color: AppColors.muted)
                    : null,
              ),
            ),
          ),
        ),
      ),
    );
  }
}
