import '../features/categories/categories_feature.dart';
import '../features/currency/currency_feature.dart';
import '../features/attachments/attachments_feature.dart';
import '../features/accounts/accounts_feature.dart';
import '../features/contacts/contacts_feature.dart';
import '../features/transactions/transactions_feature.dart';
import '../features/reports/reports_feature.dart';
import '../features/projects/projects_feature.dart';
import '../features/time_tracking/time_tracking_feature.dart';
import '../features/invoicing/invoicing_feature.dart';
import '../features/scheduled/scheduled_feature.dart';
import '../features/ai/ai_feature.dart';
import '../features/assistant/assistant_feature.dart';
import '../features/onboarding/onboarding_feature.dart';
import '../features/notifications/notifications_feature.dart';
import '../features/people_ledger/people_ledger_feature.dart';
import '../features/shared_expenses/shared_expenses_feature.dart';
import '../features/goals/goals_feature.dart';
import '../features/budgets/budgets_feature.dart';
import '../features/credit_cards/credit_cards_feature.dart';
import '../features/forecast/forecast_feature.dart';
import '../features/calendar/calendar_feature.dart';
import '../features/holdings/holdings_feature.dart';
import '../features/zakat/zakat_feature.dart';
import '../features/cost_centers/cost_centers_feature.dart';
import 'feature.dart';

// APPEND-ONLY. This is the one shared file a feature's work package touches (docs/05-work-packages.md).
//
// A feature registers itself with its import and one line in the list below, both added at the end of their block:
//
//   import '../features/accounts/accounts_feature.dart';
//   ...
//     accountsFeature,
//
// Never reorder, change or remove another feature's lines. On a merge conflict keep both sides.

/// Every feature module of the app, in the order they were added. What each one shows still depends on
/// `GET /me/capabilities`: registering a feature only tells the shell how to draw the keys the API may name.
final List<Feature> featureRegistry = [
  // (features are appended here)
  categoriesFeature,
  currencyFeature,
  attachmentsFeature,
  accountsFeature,
  contactsFeature,
  transactionsFeature,
  reportsFeature,
  projectsFeature,
  timeTrackingFeature,
  invoicingFeature,
  scheduledFeature,
  aiFeature,
  assistantFeature,
  onboardingFeature,
  notificationsFeature,
  peopleLedgerFeature,
  sharedExpensesFeature,
  goalsFeature,
  budgetsFeature,
  creditCardsFeature,
  forecastFeature,
  calendarFeature,
  holdingsFeature,
  zakatFeature,
  costCentersFeature,
];
