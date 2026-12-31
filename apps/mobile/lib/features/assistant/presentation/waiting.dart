import 'dart:async';

import 'package:flutter/widgets.dart';

import '../../../core/api/api_failure.dart';

/// Asks again and again until Claude is done, and only while somebody looks: every second at first, as an answer takes
/// some seconds, and later less often.
class Waiting {
  Waiting({required this._ask, required this._onLost});

  /// Loads what is there now and shows it. True when there is nothing more to wait for. Throws an [ApiFailure] without an
  /// answer.
  final Future<bool> Function() _ask;

  /// It was given up: no connection, or no answer in a time in which the API itself gives up.
  final void Function() _onLost;

  static const _soon = Duration(seconds: 1);
  static const _later = Duration(milliseconds: 2500);
  static const _soonCount = 15;
  static const _mostQuestions = 60;
  static const _mostFailures = 4;

  Timer? _timer;
  bool _isOn = false;
  bool _isWatched = true;
  int _asked = 0;
  int _failed = 0;

  /// Goes up with every start and stop: the answer to an older question plans nothing.
  int _round = 0;

  bool get isOn => _isOn;

  void start() {
    stop();
    _isOn = true;
    if (_isWatched) _plan();
  }

  void stop() {
    _round++;
    _timer?.cancel();
    _isOn = false;
    _asked = _failed = 0;
  }

  /// Whether somebody looks at it. When they come back it asks at once.
  set isWatched(bool value) {
    if (value == _isWatched) return;
    _isWatched = value;
    if (!_isOn) return;
    _round++;
    _timer?.cancel();
    _asked = _failed = 0;
    if (value) unawaited(_look());
  }

  void _plan() => _timer = Timer(_asked < _soonCount ? _soon : _later, _look);

  Future<void> _look() async {
    final round = _round;
    var isDone = false;
    var isAnswered = true;
    try {
      isDone = await _ask();
    } on ApiFailure {
      isAnswered = false;
    }
    if (round != _round) return;
    _asked++;
    _failed = isAnswered ? 0 : _failed + 1;
    if (isDone) {
      stop();
    } else if (_failed >= _mostFailures || _asked >= _mostQuestions) {
      stop();
      _onLost();
    } else {
      _plan();
    }
  }
}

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
