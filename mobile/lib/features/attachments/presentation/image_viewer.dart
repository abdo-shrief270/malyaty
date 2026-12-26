import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/attachment.dart';
import 'attachments_providers.dart';
import 'parts.dart';

/// Shows the picture of [attachment] on the whole screen, with zoom. It is fetched again every time, through a fresh
/// link.
Future<void> showAttachmentImage(BuildContext context, Attachment attachment) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => AttachmentImageScreen(attachment: attachment)));

class AttachmentImageScreen extends ConsumerWidget {
  const AttachmentImageScreen({super.key, required this.attachment});

  final Attachment attachment;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final request = attachmentImageProvider((id: attachment.id, side: fullImageSide));
    final loaded = ref.watch(request);
    final error = loaded.error;
    return Scaffold(
      appBar: AppBar(title: Text(shortFileName(attachment.name))),
      body: SafeArea(
        child: loaded.isLoading
            ? Semantics(
                label: context.t('common.loading'),
                child: const Center(child: CircularProgressIndicator()),
              )
            : error != null
            ? SingleChildScrollView(
                padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.gutter),
                child: error is UnreadableImage
                    // Asking again brings the same picture.
                    ? ErrorState(message: context.t('attachments.error.unreadable'))
                    : ErrorState(
                        message: attachmentFailureMessage(context.strings, error),
                        onRetry: () => ref.invalidate(request),
                      ),
              )
            : _Zoom(
                label: attachment.name,
                child: RawImage(key: const Key('attachment-image'), image: loaded.value, fit: BoxFit.contain),
              ),
      ),
    );
  }
}

/// Two fingers zoom. So does a double tap, for somebody who has one finger free.
class _Zoom extends StatefulWidget {
  const _Zoom({required this.label, required this.child});

  final String label;
  final Widget child;

  @override
  State<_Zoom> createState() => _ZoomState();
}

class _ZoomState extends State<_Zoom> {
  static const _closer = 3.0;

  final _view = TransformationController();
  Offset _at = Offset.zero;

  @override
  void dispose() {
    _view.dispose();
    super.dispose();
  }

  void _toggle() {
    final isClose = _view.value.getMaxScaleOnAxis() > 1.01;
    _view.value = isClose
        ? Matrix4.identity()
        // The point under the finger stays where it is.
        : (Matrix4.identity()
            ..translateByDouble(_at.dx * (1 - _closer), _at.dy * (1 - _closer), 0, 1)
            ..scaleByDouble(_closer, _closer, 1, 1));
  }

  @override
  Widget build(BuildContext context) => Semantics(
    label: widget.label,
    image: true,
    child: GestureDetector(
      onDoubleTapDown: (details) => _at = details.localPosition,
      onDoubleTap: _toggle,
      child: InteractiveViewer(
        transformationController: _view,
        maxScale: 8,
        child: SizedBox.expand(child: widget.child),
      ),
    ),
  );
}
