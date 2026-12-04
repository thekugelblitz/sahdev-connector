import 'package:flutter/widgets.dart';

/// True while the app is off screen. The Chats list and open-chat polls skip their turn then
/// (battery, data, server load); push and the alert poll in BackgroundService cover that time.
bool get appInBackground {
  final state = WidgetsBinding.instance.lifecycleState;
  return state == AppLifecycleState.paused || state == AppLifecycleState.hidden || state == AppLifecycleState.detached;
}
