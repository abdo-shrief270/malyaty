import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/lock/app_lock.dart';
import '../../core/theme/app_theme.dart';
import '../app_strings.dart';

/// The PIN pad: four dots and the digits. When the last digit is entered it hands the PIN to [onCompleted] and
/// clears itself. The digits are always laid out left to right, 1 2 3 on top, as on a phone's own keypad.
///
/// It needs no `Overlay` above it (no tooltips, no text field), so it also works on the lock screen, which sits
/// above the app's navigator.
class PinEntry extends StatefulWidget {
  const PinEntry({super.key, required this.onCompleted, this.error, this.extraKey, this.enabled = true});

  final Future<void> Function(String pin) onCompleted;

  /// Shown under the dots: "Wrong PIN" and the like.
  final String? error;

  /// The key at the bottom start of the pad: the biometric button on the lock screen.
  final Widget? extraKey;
  final bool enabled;

  @override
  State<PinEntry> createState() => _PinEntryState();
}

class _PinEntryState extends State<PinEntry> {
  String _digits = '';
  bool _busy = false;

  Future<void> _press(String digit) async {
    if (_busy || !widget.enabled || _digits.length >= AppLock.pinLength) return;
    setState(() => _digits += digit);
    if (_digits.length < AppLock.pinLength) return;
    final pin = _digits;
    setState(() => _busy = true);
    try {
      await widget.onCompleted(pin);
    } finally {
      if (mounted) {
        setState(() {
          _digits = '';
          _busy = false;
        });
      }
    }
  }

  void _erase() {
    if (_busy || _digits.isEmpty) return;
    setState(() => _digits = _digits.substring(0, _digits.length - 1));
  }

  @override
  Widget build(BuildContext context) {
    return Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        Semantics(
          label: context.t('lock.digits_entered', {'count': _digits.length, 'total': AppLock.pinLength}),
          child: Row(
            mainAxisSize: MainAxisSize.min,
            textDirection: TextDirection.ltr,
            children: [
              for (var i = 0; i < AppLock.pinLength; i++)
                Container(
                  width: 16,
                  height: 16,
                  margin: const EdgeInsets.symmetric(horizontal: 8),
                  decoration: BoxDecoration(
                    shape: BoxShape.circle,
                    color: i < _digits.length ? AppColors.primary : AppColors.ground,
                    border: Border.all(color: i < _digits.length ? AppColors.primary : AppColors.muted, width: 1.5),
                  ),
                ),
            ],
          ),
        ),
        SizedBox(
          height: 48,
          child: Center(
            child: widget.error == null
                ? null
                : Semantics(
                    liveRegion: true,
                    child: Text(
                      widget.error!,
                      key: const Key('pin-error'),
                      style: AppText.status.copyWith(color: AppColors.danger),
                      textAlign: TextAlign.center,
                    ),
                  ),
          ),
        ),
        // A keypad is not mirrored in Arabic.
        Directionality(
          textDirection: TextDirection.ltr,
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 300),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                for (final row in const [
                  ['1', '2', '3'],
                  ['4', '5', '6'],
                  ['7', '8', '9'],
                ])
                  Row(children: [for (final digit in row) _digitKey(digit)]),
                Row(
                  children: [
                    Expanded(child: widget.extraKey ?? const SizedBox.shrink()),
                    _digitKey('0'),
                    Expanded(
                      child: PinPadKey(
                        key: const Key('pin-erase'),
                        label: context.t('lock.erase'),
                        onPressed: _erase,
                        child: const Icon(LucideIcons.delete, color: AppColors.ink),
                      ),
                    ),
                  ],
                ),
              ],
            ),
          ),
        ),
      ],
    );
  }

  Widget _digitKey(String digit) => Expanded(
    child: PinPadKey(
      key: Key('pin-$digit'),
      label: digit,
      onPressed: () => _press(digit),
      child: Text(digit, style: AppText.workspaceName),
    ),
  );
}

/// One round key of the pad, 64 across.
class PinPadKey extends StatelessWidget {
  const PinPadKey({super.key, required this.label, required this.onPressed, required this.child});

  /// Read by screen readers.
  final String label;
  final VoidCallback onPressed;
  final Widget child;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.all(8),
      child: Center(
        child: Semantics(
          button: true,
          label: label,
          excludeSemantics: true,
          child: Material(
            color: AppColors.surface,
            shape: const CircleBorder(),
            clipBehavior: Clip.antiAlias,
            child: InkWell(
              onTap: onPressed,
              child: SizedBox.square(dimension: 64, child: Center(child: child)),
            ),
          ),
        ),
      ),
    );
  }
}
