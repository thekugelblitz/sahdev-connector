import 'dart:math' as math;

import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';

/// Series colours, in order. The app theme has no chart tokens, so these are fixed mid-tone hues that read
/// on the light, dark and black themes (3:1 or better against all three). Status colours (green, amber,
/// red) are never used here: they mean good, warning and bad only.
const bizPalette = <Color>[
  Color(0xFF3B7DDD), // blue
  Color(0xFF9B6BDB), // violet
  Color(0xFF14A0A0), // teal
  Color(0xFFD1559E), // pink
  Color(0xFF7C8DA6), // slate
  Color(0xFFB08A2E), // ochre
];

Color bizSeriesColor(int i) => bizPalette[i % bizPalette.length];

/// Formats [v] with a chart `unit` ({prefix, suffix, decimals}) and thousands separators.
String bizFormat(num v, Object? unit) {
  final u = unit is Map ? unit : const {};
  final dec = (u['decimals'] as num?)?.toInt().clamp(0, 6) ?? 0;
  final neg = v < 0;
  final s = v.abs().toStringAsFixed(dec);
  final parts = s.split('.');
  final whole = parts[0].replaceAllMapped(RegExp(r'\B(?=(\d{3})+(?!\d))'), (_) => ',');
  return '${neg ? '-' : ''}${u['prefix'] ?? ''}$whole${parts.length > 1 ? '.${parts[1]}' : ''}${u['suffix'] ?? ''}';
}

const _months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/// `2026-12-20` is "20 Dec", `2026-12` is "Dec 2026"; any other label is shown as it is.
String bizXLabel(String raw) {
  final d = RegExp(r'^(\d{4})-(\d{2})-(\d{2})$').firstMatch(raw);
  if (d != null) {
    final m = int.parse(d.group(2)!);
    if (m >= 1 && m <= 12) return '${int.parse(d.group(3)!)} ${_months[m - 1]}';
  }
  final ym = RegExp(r'^(\d{4})-(\d{2})$').firstMatch(raw);
  if (ym != null) {
    final m = int.parse(ym.group(2)!);
    if (m >= 1 && m <= 12) return '${_months[m - 1]} ${ym.group(1)}';
  }
  return raw;
}

class BizSeries {
  final String name;
  final List<double?> values;
  BizSeries(this.name, this.values);
}

class BizStep {
  final String label;
  final double value;
  final bool total;
  final String tone;
  BizStep(this.label, this.value, this.total, this.tone);
}

double? _num(Object? v) => v is num ? v.toDouble() : (v is String ? double.tryParse(v) : null);

/// A chart section's `chart` object, read leniently. Null for a type this app does not draw.
class BizChartData {
  final String type;
  final Object? unit;
  final List<String> x;
  final List<BizSeries> series;
  final List<BizStep> steps;
  final List<({String x, String label})> marks;

  BizChartData._(this.type, this.unit, this.x, this.series, this.steps, this.marks);

  static BizChartData? parse(Object? raw) {
    if (raw is! Map) return null;
    final type = '${raw['type']}';
    if (type != 'line' && type != 'bars' && type != 'waterfall') return null;
    final x = [for (final v in (raw['x'] as List? ?? const [])) '$v'];
    final series = <BizSeries>[];
    for (final s in (raw['series'] as List? ?? const [])) {
      if (s is! Map) continue;
      final vals = [for (final v in (s['values'] as List? ?? const [])) _num(v)];
      series.add(BizSeries('${s['name'] ?? ''}', vals));
    }
    final steps = <BizStep>[];
    for (final s in (raw['steps'] as List? ?? const [])) {
      if (s is! Map) continue;
      steps.add(BizStep('${s['label'] ?? ''}', _num(s['value']) ?? 0, s['kind'] == 'total', '${s['tone'] ?? ''}'));
    }
    final marks = <({String x, String label})>[];
    for (final m in (raw['marks'] as List? ?? const [])) {
      if (m is Map) marks.add((x: '${m['x']}', label: '${m['label'] ?? ''}'));
    }
    return BizChartData._(type, raw['unit'], x, series, steps, marks);
  }

  bool get isWaterfall => type == 'waterfall';
  bool get isEmpty => isWaterfall ? steps.isEmpty : (x.isEmpty || series.every((s) => s.values.every((v) => v == null)));
  int get count => isWaterfall ? steps.length : x.length;

  double? valueAt(int s, int i) => i < series[s].values.length ? series[s].values[i] : null;

  /// Waterfall: the level after each step.
  List<double> get levels {
    var run = 0.0;
    return [
      for (final s in steps) run = s.total ? s.value : run + s.value,
    ];
  }

  String label(int i) => isWaterfall ? steps[i].label : bizXLabel(x[i]);

  /// One short line for the readout above the chart and for screen readers.
  String readout(int i) {
    if (isWaterfall) {
      final s = steps[i];
      final v = s.total || s.value < 0 ? bizFormat(s.value, unit) : '+${bizFormat(s.value, unit)}';
      return '${s.label}: $v';
    }
    final parts = <String>[];
    for (var k = 0; k < series.length; k++) {
      final v = valueAt(k, i);
      parts.add(series.length > 1 ? '${series[k].name} ${v == null ? 'no data' : bizFormat(v, unit)}' : (v == null ? 'no data' : bizFormat(v, unit)));
    }
    return '${label(i)}: ${parts.join(' · ')}';
  }

  /// Title and last value, for screen readers.
  String summary(String title) {
    if (isEmpty) return '$title chart, no data yet';
    if (isWaterfall) return '$title chart. ${readout(steps.length - 1)}';
    final last = [
      for (var k = 0; k < series.length; k++)
        () {
          for (var i = x.length - 1; i >= 0; i--) {
            final v = valueAt(k, i);
            if (v != null) return '${series[k].name.isEmpty ? '' : '${series[k].name} '}${bizFormat(v, unit)} on ${label(i)}';
          }
          return '';
        }()
    ].where((s) => s.isNotEmpty);
    return '$title chart. Last value: ${last.join(', ')}';
  }
}

/// A chart with a title-less body: a readout line, the drawing, then a legend for two or more series.
/// Touch or drag reads a value. Nothing animates, so reduced motion needs no special case.
class BizChart extends StatefulWidget {
  final String title;
  final BizChartData data;
  final double height;
  const BizChart({super.key, required this.title, required this.data, this.height = 190});

  @override
  State<BizChart> createState() => _BizChartState();
}

class _BizChartState extends State<BizChart> {
  int? _index;
  String? _mark;

  static const _left = 8.0, _top = 8.0, _bottom = 22.0, _right = 8.0;

  late _Scale _scale = _Scale.of(widget.data);

  @override
  void didUpdateWidget(BizChart old) {
    super.didUpdateWidget(old);
    _scale = _Scale.of(widget.data);
    if (_index != null && _index! >= widget.data.count) _index = null;
  }

  double _plotLeft(BuildContext context) => _left + _scale.labelWidth(context, widget.data.unit, context.tt.bodySmall!.fontFamily);

  void _touch(Offset p, double width, BuildContext context) {
    final d = widget.data;
    if (d.count == 0) return;
    final l = _plotLeft(context), w = width - l - _right;
    final slot = d.isWaterfall || d.type == 'bars';
    double xAt(int i) => slot ? l + w * (i + 0.5) / d.count : l + (d.count == 1 ? w / 2 : w * i / (d.count - 1));
    // A mark close to the finger shows its own label.
    for (final m in d.marks) {
      final i = d.x.indexOf(m.x);
      if (i >= 0 && (xAt(i) - p.dx).abs() < 14) {
        setState(() {
          _mark = m.label;
          _index = null;
        });
        return;
      }
    }
    var best = 0;
    for (var i = 1; i < d.count; i++) {
      if ((xAt(i) - p.dx).abs() < (xAt(best) - p.dx).abs()) best = i;
    }
    setState(() {
      _index = best;
      _mark = null;
    });
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final d = widget.data;
    final readout = _mark ?? (_index != null ? d.readout(_index!) : 'Touch the chart to read a value');
    return Semantics(
      container: true,
      label: d.summary(widget.title),
      child: ExcludeSemantics(
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          SizedBox(
            height: 20,
            child: Text(readout,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: context.tt.bodySmall!.copyWith(
                    color: _index == null && _mark == null ? c.mute : c.fg,
                    fontWeight: _index == null && _mark == null ? FontWeight.w400 : FontWeight.w600,
                    fontFeatures: SdText.tabular)),
          ),
          const SizedBox(height: 4),
          LayoutBuilder(builder: (context, box) {
            return GestureDetector(
              behavior: HitTestBehavior.opaque,
              onTapDown: (e) => _touch(e.localPosition, box.maxWidth, context),
              onHorizontalDragUpdate: (e) => _touch(e.localPosition, box.maxWidth, context),
              child: CustomPaint(
                size: Size(box.maxWidth, widget.height),
                painter: _ChartPainter(
                  data: d,
                  scale: _scale,
                  selected: _index,
                  left: _plotLeft(context),
                  top: _top,
                  right: _right,
                  bottom: _bottom,
                  grid: c.line,
                  axisText: c.mute,
                  markColor: c.mute,
                  up: c.ok,
                  down: c.bad,
                  neutral: c.soft,
                  fg: c.fg,
                  textScaler: MediaQuery.textScalerOf(context),
                  family: context.tt.bodySmall!.fontFamily,
                ),
              ),
            );
          }),
          if (d.series.length >= 2 && !d.isWaterfall)
            Padding(
              padding: const EdgeInsets.only(top: 8),
              child: Wrap(spacing: 14, runSpacing: 4, children: [
                for (var i = 0; i < d.series.length; i++)
                  Row(mainAxisSize: MainAxisSize.min, children: [
                    Container(width: 10, height: 10, decoration: BoxDecoration(color: bizSeriesColor(i), borderRadius: BorderRadius.circular(2))),
                    const SizedBox(width: 6),
                    Text(d.series[i].name, style: context.tt.bodySmall!.copyWith(color: c.mute)),
                  ]),
              ]),
            ),
        ]),
      ),
    );
  }
}

/// The value range and tick values of a chart.
class _Scale {
  final double lo, hi;
  final List<double> ticks;
  _Scale(this.lo, this.hi, this.ticks);

  static _Scale of(BizChartData d) {
    var lo = double.infinity, hi = -double.infinity;
    void see(double v) {
      lo = math.min(lo, v);
      hi = math.max(hi, v);
    }

    if (d.isWaterfall) {
      for (final v in d.levels) {
        see(v);
      }
      for (final s in d.steps) {
        if (s.total) see(s.value);
      }
    } else if (d.type == 'bars') {
      see(0);
      for (var i = 0; i < d.x.length; i++) {
        var pos = 0.0, neg = 0.0;
        for (var k = 0; k < d.series.length; k++) {
          final v = d.valueAt(k, i) ?? 0;
          v >= 0 ? pos += v : neg += v;
        }
        see(pos);
        see(neg);
      }
    } else {
      for (final s in d.series) {
        for (final v in s.values) {
          if (v != null) see(v);
        }
      }
    }
    if (lo == double.infinity) {
      lo = 0;
      hi = 1;
    }
    if (hi - lo < 1e-9) {
      final pad = hi.abs() < 1e-9 ? 1.0 : hi.abs() * 0.1;
      lo -= pad;
      hi += pad;
    }
    final step = _niceStep((hi - lo) / 4);
    final nlo = (lo / step).floorToDouble() * step;
    final nhi = (hi / step).ceilToDouble() * step;
    return _Scale(nlo, nhi, [for (var v = nlo; v <= nhi + step * 1e-6; v += step) v]);
  }

  static double _niceStep(double raw) {
    final mag = math.pow(10, (math.log(raw) / math.ln10).floor()).toDouble();
    final f = raw / mag;
    return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 5 ? 5 : 10) * mag;
  }

  double labelWidth(BuildContext context, Object? unit, String? family) {
    final scaler = MediaQuery.textScalerOf(context);
    var w = 0.0;
    for (final t in ticks) {
      final tp = TextPainter(
          text: TextSpan(text: bizFormat(t, unit), style: TextStyle(fontSize: 10, fontFamily: family, fontFeatures: SdText.tabular)),
          textDirection: TextDirection.ltr,
          textScaler: scaler)
        ..layout();
      w = math.max(w, tp.width);
    }
    return math.min(w + 8, 90);
  }
}

class _ChartPainter extends CustomPainter {
  final BizChartData data;
  final _Scale scale;
  final int? selected;
  final double left, top, right, bottom;
  final Color grid, axisText, markColor, up, down, neutral, fg;
  final TextScaler textScaler;
  final String? family;

  _ChartPainter({
    required this.data,
    required this.scale,
    required this.selected,
    required this.left,
    required this.top,
    required this.right,
    required this.bottom,
    required this.grid,
    required this.axisText,
    required this.markColor,
    required this.up,
    required this.down,
    required this.neutral,
    required this.fg,
    required this.textScaler,
    required this.family,
  });

  TextPainter _text(String s, Color color, {double size = 10, FontWeight w = FontWeight.w400}) => TextPainter(
        text: TextSpan(text: s, style: TextStyle(color: color, fontSize: size, fontWeight: w, fontFamily: family, fontFeatures: SdText.tabular)),
        textDirection: TextDirection.ltr,
        textScaler: textScaler,
        maxLines: 1,
      )..layout();

  @override
  void paint(Canvas canvas, Size size) {
    final plot = Rect.fromLTRB(left, top, size.width - right, size.height - bottom);
    if (plot.width <= 0 || plot.height <= 0) return;
    double yOf(double v) => plot.bottom - (v - scale.lo) / (scale.hi - scale.lo) * plot.height;

    final gridPaint = Paint()
      ..color = grid
      ..strokeWidth = 1;
    for (final t in scale.ticks) {
      final y = yOf(t);
      canvas.drawLine(Offset(plot.left, y), Offset(plot.right, y), gridPaint);
      final tp = _text(bizFormat(t, data.unit), axisText);
      tp.paint(canvas, Offset(plot.left - 6 - tp.width, y - tp.height / 2));
    }

    final n = data.count;
    if (n == 0) return;
    final slot = data.isWaterfall || data.type == 'bars';
    double xAt(int i) => slot ? plot.left + plot.width * (i + 0.5) / n : plot.left + (n == 1 ? plot.width / 2 : plot.width * i / (n - 1));

    // x labels: first, last and a few between, never overlapping.
    final maxLabels = math.max(2, (plot.width / 64).floor());
    final every = math.max(1, ((n - 1) / (maxLabels - 1)).ceil());
    double lastEnd = -1e9;
    for (var i = 0; i < n; i += every) {
      final tp = _text(data.label(i), axisText);
      var x = xAt(i) - tp.width / 2;
      x = x.clamp(0.0, size.width - tp.width);
      if (x < lastEnd + 6) continue;
      tp.paint(canvas, Offset(x, plot.bottom + 5));
      lastEnd = x + tp.width;
    }

    if (data.isWaterfall) {
      _waterfall(canvas, plot, xAt, yOf);
    } else if (data.type == 'bars') {
      _bars(canvas, plot, xAt, yOf);
    } else {
      _lines(canvas, xAt, yOf);
    }

    // Marks: a dotted vertical line.
    final dash = Paint()
      ..color = markColor
      ..strokeWidth = 1.2;
    for (final m in data.marks) {
      final i = data.x.indexOf(m.x);
      if (i < 0) continue;
      final x = xAt(i);
      for (var y = plot.top; y < plot.bottom; y += 6) {
        canvas.drawLine(Offset(x, y), Offset(x, math.min(y + 2.5, plot.bottom)), dash);
      }
    }

    final s = selected;
    if (s != null && s < n) {
      canvas.drawLine(
          Offset(xAt(s), plot.top),
          Offset(xAt(s), plot.bottom),
          Paint()
            ..color = fg.withValues(alpha: 0.35)
            ..strokeWidth = 1);
    }
  }

  void _lines(Canvas canvas, double Function(int) xAt, double Function(double) yOf) {
    for (var k = 0; k < data.series.length; k++) {
      final color = bizSeriesColor(k);
      final stroke = Paint()
        ..color = color
        ..style = PaintingStyle.stroke
        ..strokeWidth = 2.2
        ..strokeCap = StrokeCap.round
        ..strokeJoin = StrokeJoin.round;
      var path = Path();
      var open = false;
      int? only; // a run of one point is drawn as a dot
      for (var i = 0; i < data.count; i++) {
        final v = data.valueAt(k, i);
        if (v == null) {
          if (open && only != null) canvas.drawCircle(Offset(xAt(only), yOf(data.valueAt(k, only)!)), 2.6, Paint()..color = color);
          open = false;
          only = null;
          continue;
        }
        final p = Offset(xAt(i), yOf(v));
        if (!open) {
          canvas.drawPath(path, stroke);
          path = Path()..moveTo(p.dx, p.dy);
          open = true;
          only = i;
        } else {
          path.lineTo(p.dx, p.dy);
          only = null;
        }
      }
      canvas.drawPath(path, stroke);
      if (open && only != null) canvas.drawCircle(Offset(xAt(only), yOf(data.valueAt(k, only)!)), 2.6, Paint()..color = color);
      final s = selected;
      if (s != null) {
        final v = data.valueAt(k, s);
        if (v != null) {
          canvas.drawCircle(Offset(xAt(s), yOf(v)), 4.5, Paint()..color = color);
          canvas.drawCircle(
              Offset(xAt(s), yOf(v)),
              4.5,
              Paint()
                ..color = fg
                ..style = PaintingStyle.stroke
                ..strokeWidth = 1.2);
        }
      }
    }
  }

  void _bars(Canvas canvas, Rect plot, double Function(int) xAt, double Function(double) yOf) {
    final n = data.count;
    final bw = math.min(28.0, plot.width / n * 0.7);
    for (var i = 0; i < n; i++) {
      var pos = 0.0, neg = 0.0;
      for (var k = 0; k < data.series.length; k++) {
        final v = data.valueAt(k, i);
        if (v == null || v == 0) continue;
        final from = v >= 0 ? pos : neg;
        final to = from + v;
        v >= 0 ? pos = to : neg = to;
        final r = Rect.fromLTRB(xAt(i) - bw / 2, yOf(math.max(from, to)), xAt(i) + bw / 2, yOf(math.min(from, to)));
        canvas.drawRect(r, Paint()..color = bizSeriesColor(k).withValues(alpha: selected == null || selected == i ? 1 : 0.55));
      }
    }
  }

  void _waterfall(Canvas canvas, Rect plot, double Function(int) xAt, double Function(double) yOf) {
    final n = data.count;
    final bw = math.min(34.0, plot.width / n * 0.7);
    var run = 0.0;
    Offset? prevEdge;
    for (var i = 0; i < n; i++) {
      final s = data.steps[i];
      final from = s.total ? scale.lo : run;
      final to = s.total ? s.value : run + s.value;
      run = to;
      final color = s.total
          ? bizSeriesColor(0)
          : s.tone == 'muted'
              ? neutral
              : (s.value >= 0 ? up : down);
      final top = yOf(math.max(from, to)), bottom = yOf(math.min(from, to));
      final r = Rect.fromLTRB(xAt(i) - bw / 2, top, xAt(i) + bw / 2, math.max(bottom, top + 2));
      canvas.drawRect(r, Paint()..color = color.withValues(alpha: selected == null || selected == i ? 1 : 0.55));
      final level = yOf(to);
      if (prevEdge != null) {
        canvas.drawLine(
            prevEdge,
            Offset(r.left, prevEdge.dy),
            Paint()
              ..color = grid
              ..strokeWidth = 1);
      }
      prevEdge = Offset(r.right, level);
    }
  }

  @override
  bool shouldRepaint(_ChartPainter old) => old.data != data || old.selected != selected || old.scale != scale || old.grid != grid || old.left != left;
}
