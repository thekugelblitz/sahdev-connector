import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import '../providers/auth_provider.dart';
import '../ui/sd_ui.dart';
import 'get_started_screen.dart';
import 'home_shell.dart';
import 'login_screen.dart';

class SplashScreen extends StatefulWidget {
  const SplashScreen({super.key});

  @override
  State<SplashScreen> createState() => _SplashScreenState();
}

class _SplashScreenState extends State<SplashScreen> {
  @override
  void initState() {
    super.initState();
    _checkAuth();
  }

  Future<void> _checkAuth() async {
    final auth = Provider.of<AuthProvider>(context, listen: false);
    await auth.init();
    // First run: the Get started pages, once, before pairing.
    final intro = !auth.isAuthenticated && await GetStartedScreen.due();
    if (!mounted) return;
    Navigator.of(context).pushReplacement(PageRouteBuilder(
      transitionDuration: const Duration(milliseconds: 220),
      pageBuilder: (_, __, ___) => auth.isAuthenticated
          ? const HomeShell()
          : intro
              ? const GetStartedScreen()
              : const LoginScreen(),
      transitionsBuilder: (_, a, __, child) => FadeTransition(opacity: a, child: child),
    ));
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: Center(
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          const SdMark(size: 56),
          const SizedBox(height: 14),
          Text('Sahdev', style: context.tt.titleMedium),
          const SizedBox(height: 28),
          const SizedBox(width: 72, child: LinearProgressIndicator(minHeight: 2)),
        ]),
      ),
    );
  }
}
