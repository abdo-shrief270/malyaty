import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';

export 'data/time_api.dart';
export 'domain/time_entry.dart';
export 'presentation/time_providers.dart' show TimeChanges, timeChangesProvider;

/// Time worked on projects (WP-204). Other features import this file for [TimeEntry] and [timeApiProvider]. After a write
/// of their own that puts time on an invoice or takes it off they call `ref.read(timeChangesProvider.notifier).reload()`.
final timeTrackingFeature = Feature(key: 'time_tracking', strings: const {'ar': timeAr, 'en': timeEn});
