import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import '../auth/confirm_email_screen.dart';
import 'language_sheet.dart';

/// The user's own profile (`PATCH /me`): name, language and password. A new password needs the current one and
/// signs every other session and device out.
class ProfileScreen extends ConsumerStatefulWidget {
  const ProfileScreen({super.key});

  @override
  ConsumerState<ProfileScreen> createState() => _ProfileScreenState();
}

class _ProfileScreenState extends ConsumerState<ProfileScreen> {
  late final _name = TextEditingController(text: ref.read(currentUserProvider)?.name ?? '');
  final _currentPassword = TextEditingController();
  final _newPassword = TextEditingController();
  bool _savingName = false;
  bool _savingPassword = false;
  Object? _nameError;
  Object? _passwordError;

  @override
  void dispose() {
    _name.dispose();
    _currentPassword.dispose();
    _newPassword.dispose();
    super.dispose();
  }

  Future<void> _saveName() async {
    final name = _name.text.trim();
    if (name.isEmpty) {
      setState(() => _nameError = localValidation({'name': context.t('validation.required')}));
      return;
    }
    setState(() {
      _savingName = true;
      _nameError = null;
    });
    try {
      await ref.read(sessionProvider.notifier).updateProfile(name: name);
      if (mounted) showAppMessage(context, context.t('profile.saved'));
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _nameError = failure);
    } finally {
      if (mounted) setState(() => _savingName = false);
    }
  }

  Future<void> _savePassword() async {
    final local = <String, String>{
      if (_currentPassword.text.isEmpty) 'current_password': context.t('validation.required'),
      if (_newPassword.text.length < 8) 'password': context.t('validation.password_min'),
    };
    if (local.isNotEmpty) {
      setState(() => _passwordError = localValidation(local));
      return;
    }
    setState(() {
      _savingPassword = true;
      _passwordError = null;
    });
    try {
      await ref
          .read(sessionProvider.notifier)
          .changePassword(currentPassword: _currentPassword.text, newPassword: _newPassword.text);
      if (!mounted) return;
      _currentPassword.clear();
      _newPassword.clear();
      showAppMessage(context, context.t('profile.password_changed'));
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _passwordError = failure);
    } finally {
      if (mounted) setState(() => _savingPassword = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(currentUserProvider);
    if (user == null) return const SizedBox.shrink();
    return AppPage(
      title: context.t('profile.title'),
      children: [
        AppTextField(
          key: const Key('profile-name'),
          controller: _name,
          label: context.t('auth.name'),
          error: fieldError(_nameError, 'name'),
          maxLength: 100,
          autofillHints: const [AutofillHints.name],
        ),
        FormError(_nameError, fields: const ['name']),
        const SizedBox(height: AppSpacing.md),
        AppButton(
          key: const Key('profile-save'),
          label: context.t('common.save'),
          loading: _savingName,
          onPressed: _saveName,
        ),
        const SectionGap(),
        AppListCard(
          children: [
            AppListRow(
              key: const Key('profile-email'),
              leading: const Icon(LucideIcons.mail),
              title: user.email,
              status: context.t(user.emailVerified ? 'profile.email_confirmed' : 'profile.email_unconfirmed'),
              statusColor: user.emailVerified ? AppColors.positive : AppColors.attention,
              chevron: !user.emailVerified,
              onTap: user.emailVerified
                  ? null
                  : () => Navigator.of(context).push(
                      MaterialPageRoute<void>(builder: (_) => const ConfirmEmailScreen()),
                    ),
            ),
            AppListRow(
              key: const Key('profile-language'),
              leading: const Icon(LucideIcons.languages),
              title: context.t('language.title'),
              caption: context.t('language.${context.strings.languageCode}'),
              chevron: true,
              onTap: () => showLanguageSheet(context),
            ),
          ],
        ),
        const SectionGap(),
        SectionTitle(title: context.t('profile.password_title')),
        Text(context.t('profile.password_help'), style: AppText.caption),
        const SizedBox(height: AppSpacing.md),
        AppTextField(
          key: const Key('profile-current-password'),
          controller: _currentPassword,
          label: context.t('profile.current_password'),
          error: fieldError(_passwordError, 'current_password'),
          password: true,
          autofillHints: const [AutofillHints.password],
        ),
        const SizedBox(height: AppSpacing.lg),
        AppTextField(
          key: const Key('profile-new-password'),
          controller: _newPassword,
          label: context.t('profile.new_password'),
          help: context.t('auth.password_help'),
          error: fieldError(_passwordError, 'password'),
          password: true,
          autofillHints: const [AutofillHints.newPassword],
        ),
        FormError(_passwordError, fields: const ['current_password', 'password']),
        const SizedBox(height: AppSpacing.md),
        AppButton(
          key: const Key('profile-save-password'),
          label: context.t('profile.change_password'),
          kind: AppButtonKind.secondary,
          loading: _savingPassword,
          onPressed: _savePassword,
        ),
      ],
    );
  }
}
