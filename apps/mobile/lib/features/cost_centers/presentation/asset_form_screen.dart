import 'package:flutter/foundation.dart' show mapEquals;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/json.dart';
import '../../../core/widgets/widgets.dart';
import '../../holdings/holdings_feature.dart' show WritingState, openOwned;
import '../../projects/projects_feature.dart' show FieldLabel, TileGrid, isolate;
import '../../transactions/transactions_feature.dart' show partError;
import '../domain/cost_center.dart';
import 'asset_words.dart';
import 'assets_screen.dart';
import 'cost_centers_providers.dart';
import 'parts.dart';

/// Opens the form for a car or another thing. Returns it once it is there. It needs `cost_centers.create`.
Future<CostCenter?> addCostCenter(BuildContext context) => openOwned<CostCenter>(context, const _AssetForm(null));

/// Changes [one]. It needs its `canUpdate`.
Future<void> changeCostCenter(BuildContext context, CostCenter one) => openOwned<void>(context, _AssetForm(one));

/// What it is and what it is called. A change sends only what is different.
class _AssetForm extends ConsumerStatefulWidget {
  const _AssetForm(this.one);

  /// Null for a new one.
  final CostCenter? one;

  @override
  ConsumerState<_AssetForm> createState() => _AssetFormState();
}

class _AssetFormState extends ConsumerState<_AssetForm> with WritingState {
  late CostCenterType _type = widget.one?.type ?? CostCenterType.vehicle;
  late final _name = TextEditingController(text: widget.one?.name);
  late final _model = TextEditingController(text: widget.one?.model);
  late final _plate = TextEditingController(text: widget.one?.plate);
  late final Json _before = _now();

  static const _fields = ['type', 'name', 'model', 'plate'];

  @override
  Map<String, String> get codes => costCenterCodes;

  bool get _isNew => widget.one == null;

  /// Only a car has a plate. What a record has stays in sight.
  bool get _hasPlate => _type == CostCenterType.vehicle || (widget.one?.plate ?? '').isNotEmpty;
  bool get _hasModel =>
      _type == CostCenterType.vehicle || _type == CostCenterType.equipment || (widget.one?.model ?? '').isNotEmpty;

  @override
  void initState() {
    super.initState();
    _before;
  }

  @override
  void dispose() {
    for (final field in [_name, _model, _plate]) {
      field.dispose();
    }
    super.dispose();
  }

  Json _now() {
    String? text(TextEditingController field, {bool isAsked = true}) {
      final text = field.text.trim();
      return isAsked && text.isNotEmpty ? text : null;
    }

    return {
      'type': _type.name,
      'name': _name.text.trim(),
      'model': text(_model, isAsked: _hasModel),
      'plate': text(_plate, isAsked: _hasPlate),
    };
  }

  void _save() {
    final now = _now();
    if (now['name'] == '') {
      return refuse(localValidation({'name': context.t('cost_centers.form.missing_name')}));
    }
    final one = widget.one;
    final body = {
      for (final MapEntry(:key, :value) in now.entries)
        if (one == null ? value != null : value != _before[key]) key: value,
    };
    if (body.isEmpty) return closePage(context, one);
    final changes = ref.read(costCenterChangesProvider.notifier);
    send(
      () => one == null ? changes.create(body) : changes.save(one.id, body),
      done: (strings, saved) =>
          one == null ? strings.t('cost_centers.added', {'name': isolate(saved.name)}) : strings.t('common.saved'),
      then: (saved) => closePage(context, saved),
      lost: one == null ? 'cost_centers.form.unsure_new' : null,
    );
  }

  @override
  Widget build(BuildContext context) => LeaveGuard(
    unsaved: !mapEquals(_now(), _before),
    saving: busy != null,
    child: AppPage(
      title: _isNew ? context.t('cost_centers.add') : context.t('cost_centers.edit'),
      bottom: saveButton(
        key: const Key('asset-save'),
        label: context.t(_isNew ? 'cost_centers.form.add' : 'common.save'),
        fields: _fields,
        onPressed: _save,
      ),
      children: [
        Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (!_isNew)
              unsureChange('cost_centers.form.unsure_change')
            else if (unsure != null) ...[
              Semantics(
                liveRegion: true,
                child: NoticeCard(
                  key: const Key('form-unsure'),
                  icon: LucideIcons.info,
                  message: context.t('cost_centers.form.unsure_new'),
                  actionLabel: context.t('cost_centers.log.unsure.look'),
                  onAction: () => openCostCenters(context),
                ),
              ),
              const SectionGap(),
            ],
            FieldLabel(context.t('cost_centers.form.type')),
            Semantics(
              container: true,
              label: context.t('cost_centers.form.type'),
              child: TileGrid(
                children: [
                  for (final type in CostCenterType.values)
                    _TypeTile(
                      type,
                      key: ValueKey('asset-type-${type.name}'),
                      isSelected: type == _type,
                      onTap: () => change(const {'type', 'model', 'plate'}, () => _type = type),
                    ),
                ],
              ),
            ),
            const SectionGap(),
            _field(
              'name',
              _name,
              maxLength: 150,
              hint: 'cost_centers.form.name_hint.${_type.name}',
              action: _hasModel || _hasPlate ? TextInputAction.next : TextInputAction.done,
            ),
            if (_hasModel) ...[
              const SectionGap(),
              _field(
                'model',
                _model,
                maxLength: 100,
                hint: _type == CostCenterType.vehicle
                    ? 'cost_centers.form.model_hint.vehicle'
                    : 'cost_centers.form.model_hint.other',
                action: _hasPlate ? TextInputAction.next : TextInputAction.done,
              ),
            ],
            if (_hasPlate) ...[
              const SectionGap(),
              _field('plate', _plate, maxLength: 30, action: TextInputAction.done),
            ],
          ],
        ),
      ],
    ),
  );

  Widget _field(
    String name,
    TextEditingController controller, {
    required int maxLength,
    required TextInputAction action,
    String? hint,
  }) => AppTextField(
    key: Key('asset-$name'),
    controller: controller,
    label: context.t('cost_centers.form.$name'),
    hint: hint == null ? null : context.t(hint),
    error: partError(error, name),
    maxLength: maxLength,
    textInputAction: action,
    onChanged: (_) => change({name}, () {}),
  );
}

class _TypeTile extends StatelessWidget {
  const _TypeTile(this.type, {super.key, required this.isSelected, required this.onTap});

  final CostCenterType type;
  final bool isSelected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final color = isSelected ? AppColors.primaryStrong : AppColors.ink;
    return Semantics(
      button: true,
      inMutuallyExclusiveGroup: true,
      checked: isSelected,
      child: Material(
        color: isSelected ? AppColors.primarySoft : AppColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.tile),
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          onTap: onTap,
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: 84),
            child: Padding(
              padding: const EdgeInsetsDirectional.all(AppSpacing.md),
              child: Column(
                mainAxisAlignment: MainAxisAlignment.center,
                spacing: AppSpacing.xs,
                children: [
                  Icon(costCenterIcon(type), color: color),
                  Text(
                    context.t('cost_centers.types.${type.name}'),
                    textAlign: TextAlign.center,
                    style: AppText.button.copyWith(color: color),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}
