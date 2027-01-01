import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/budgets_screen.dart';
import 'presentation/budgets_widget.dart';

export 'domain/budget.dart' show BudgetMode;
export 'presentation/budgets_providers.dart' show BudgetChanges, budgetChangesProvider;
export 'presentation/budgets_screen.dart' show openBudgets;

/// Budgets (WP-206): the `budgets` entry of the navigation and the `budgets` widget. Other features import this file for
/// [openBudgets]. The numbers load again by themselves after every write on transactions, categories, goals and projects;
/// after another one that changes a plan, call `ref.read(budgetChangesProvider.notifier).reload()`.
final budgetsFeature = Feature(
  key: 'budgets',
  strings: const {'ar': budgetsAr, 'en': budgetsEn},
  screens: {'budgets': (_) => const BudgetsScreen()},
  homeWidgets: {'budgets': (_, _) => const BudgetsWidget()},
);
