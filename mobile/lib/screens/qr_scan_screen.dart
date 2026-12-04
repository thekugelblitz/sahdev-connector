import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:mobile_scanner/mobile_scanner.dart';
import '../services/system_settings.dart';
import '../ui/sd_ui.dart';

/// Camera view for the pairing code. Android asks for camera access the first time
/// this opens; if the person says no, the screen explains and offers the way back.
class QrScanScreen extends StatefulWidget {
  const QrScanScreen({super.key});

  @override
  State<QrScanScreen> createState() => _QrScanScreenState();
}

class _QrScanScreenState extends State<QrScanScreen> with WidgetsBindingObserver {
  final MobileScannerController _controller = MobileScannerController(formats: const [BarcodeFormat.qrCode]);
  bool _scanned = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _controller.dispose();
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    // Coming back from Android settings after granting camera access.
    if (state == AppLifecycleState.resumed && !_scanned) {
      _controller.start().catchError((_) {});
    }
  }

  void _onDetect(BarcodeCapture capture) {
    if (_scanned) return;
    for (final barcode in capture.barcodes) {
      final value = barcode.rawValue;
      if (value != null && value.isNotEmpty) {
        _scanned = true;
        HapticFeedback.mediumImpact();
        Navigator.of(context).pop(value);
        break;
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return AnnotatedRegion<SystemUiOverlayStyle>(
      value: SystemUiOverlayStyle.light,
      child: Scaffold(
        backgroundColor: c.ink,
        appBar: AppBar(
          backgroundColor: Colors.transparent,
          foregroundColor: c.cream,
          systemOverlayStyle: SystemUiOverlayStyle.light,
          title: Text('Scan pairing code', style: context.tt.titleMedium!.copyWith(color: c.cream)),
          actions: [
            ValueListenableBuilder<MobileScannerState>(
              valueListenable: _controller,
              builder: (context, state, _) => IconButton(
                tooltip: state.torchState == TorchState.on ? 'Turn torch off' : 'Turn torch on',
                color: c.cream,
                icon: Icon(state.torchState == TorchState.on ? Icons.flashlight_on_rounded : Icons.flashlight_off_rounded),
                onPressed: () => _controller.toggleTorch(),
              ),
            ),
            const SizedBox(width: 4),
          ],
        ),
        extendBodyBehindAppBar: true,
        body: Stack(fit: StackFit.expand, children: [
          MobileScanner(
            controller: _controller,
            onDetect: _onDetect,
            errorBuilder: (context, error) => _CameraProblem(error: error),
          ),
          IgnorePointer(child: CustomPaint(painter: _FinderPainter(c.brand))),
          Positioned(
            left: 20,
            right: 20,
            bottom: 24 + MediaQuery.paddingOf(context).bottom,
            child: SdInk(
              radius: 14,
              child: Row(children: [
                Icon(Icons.desktop_windows_outlined, size: 20, color: c.creamMute),
                const SizedBox(width: 12),
                Expanded(
                  child: Text(
                    'In WHMCS admin, open Sahdev › Live Console and tap Pair mobile app. Point the camera at the code.',
                    style: context.tt.bodyMedium!.copyWith(color: c.cream),
                  ),
                ),
              ]),
            ),
          ),
        ]),
      ),
    );
  }
}

class _CameraProblem extends StatelessWidget {
  final MobileScannerException error;
  const _CameraProblem({required this.error});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final denied = error.errorCode == MobileScannerErrorCode.permissionDenied;
    return ColoredBox(
      color: c.ink,
      child: Center(
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            Icon(denied ? Icons.no_photography_outlined : Icons.videocam_off_outlined, size: 40, color: c.creamMute),
            const SizedBox(height: 16),
            Text(denied ? 'Camera access is off' : 'The camera did not start',
                textAlign: TextAlign.center, style: context.tt.titleMedium!.copyWith(color: c.cream)),
            const SizedBox(height: 8),
            Text(
              denied
                  ? 'Sahdev uses the camera only to read the pairing code. Allow it in Android settings, or sign in with your WHMCS password instead.'
                  : 'Close other camera apps and try again, or sign in with your WHMCS password instead.',
              textAlign: TextAlign.center,
              style: context.tt.bodyMedium!.copyWith(color: c.creamMute),
            ),
            const SizedBox(height: 24),
            if (denied)
              const FilledButton(onPressed: SystemSettings.openAppSettings, child: Text('Open settings')),
            TextButton(
              style: TextButton.styleFrom(foregroundColor: c.cream),
              onPressed: () => Navigator.of(context).pop(),
              child: const Text('Use password instead'),
            ),
          ]),
        ),
      ),
    );
  }
}

/// Darkens everything outside a centred square and draws orange corner brackets.
class _FinderPainter extends CustomPainter {
  final Color accent;
  _FinderPainter(this.accent);

  @override
  void paint(Canvas canvas, Size size) {
    final side = size.shortestSide * 0.66;
    final rect = Rect.fromCenter(center: size.center(const Offset(0, -24)), width: side, height: side);
    final hole = RRect.fromRectAndRadius(rect, const Radius.circular(18));
    canvas.drawPath(
      Path.combine(PathOperation.difference, Path()..addRect(Offset.zero & size), Path()..addRRect(hole)),
      Paint()..color = const Color(0xA6141210),
    );
    final p = Paint()
      ..color = accent
      ..strokeWidth = 3.5
      ..style = PaintingStyle.stroke
      ..strokeCap = StrokeCap.round;
    const l = 30.0;
    for (final corner in [rect.topLeft, rect.topRight, rect.bottomLeft, rect.bottomRight]) {
      final dx = corner.dx == rect.left ? 1.0 : -1.0;
      final dy = corner.dy == rect.top ? 1.0 : -1.0;
      canvas.drawLine(corner, corner + Offset(l * dx, 0), p);
      canvas.drawLine(corner, corner + Offset(0, l * dy), p);
    }
  }

  @override
  bool shouldRepaint(_FinderPainter old) => old.accent != accent;
}
