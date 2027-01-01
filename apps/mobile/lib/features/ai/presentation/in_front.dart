import 'package:flutter/widgets.dart';

/// Tells a widget whether somebody can see it: the app is in front, and so are its page and its tab.
mixin InFront<T extends StatefulWidget> on State<T> {
  late final AppLifecycleListener _lifecycle;
  bool _isAppShown = true;
  bool _isPageShown = true;

  /// Called when it may have changed. Not during a build of this widget alone: do not call `setState`.
  void onInFront(bool isInFront);

  @override
  void initState() {
    super.initState();
    _lifecycle = AppLifecycleListener(onHide: () => _appIsShown(false), onShow: () => _appIsShown(true));
  }

  void _appIsShown(bool value) {
    _isAppShown = value;
    onInFront(_isAppShown && _isPageShown);
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    _isPageShown = Visibility.of(context) && (ModalRoute.isCurrentOf(context) ?? true);
    onInFront(_isAppShown && _isPageShown);
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    super.dispose();
  }
}
