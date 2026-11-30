<?php
// Run: php scratch/test_copilot_widget.php
// Offline checks for the Copilot widget appearance config (validation and generated CSS).
if (!defined('WHMCS')) {
    define('WHMCS', true);
}
require_once __DIR__ . '/../lib/CopilotWidget.php';

use SahdevCloud\Lib\CopilotWidget;

function expect($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    echo "ok - {$message}\n";
}

$d = CopilotWidget::defaults();
expect(CopilotWidget::normalize([]) === $d, 'Empty config equals defaults');
expect(CopilotWidget::normalize(null) === $d, 'Missing config equals defaults');
expect(CopilotWidget::normalize(json_decode('not json', true)) === $d, 'Broken JSON equals defaults');

$desk = $d['devices']['desktop'];
expect($desk['shape'] === 'pill' && $desk['position'] === 'bottom-right' && $desk['offset_x'] === 24 && $desk['offset_y'] === 24, 'Desktop default keeps the original pill position');
expect($desk['panel_mode'] === 'popup' && $desk['panel_width'] === 440 && $desk['panel_height'] === 620, 'Desktop default keeps the original 440x620 popup');
expect($d['devices']['mobile']['panel_mode'] === 'sheet' && $d['devices']['mobile']['shape'] === 'circle', 'Phones default to icon launcher and bottom sheet');
expect($d['theme'] === 'auto', 'Default colors follow the admin theme');

// Hostile input is clamped or rejected.
$bad = CopilotWidget::normalize([
    'theme' => 'evil',
    'accent' => 'red;}body{display:none',
    'launcher_bg' => '#12345G',
    'radius' => 9999,
    'label' => '<script>alert(1)</script>' . str_repeat('x', 100),
    'devices' => [
        'desktop' => ['shape' => 'triangle', 'position' => 'center', 'offset_x' => -50, 'panel_width' => '1e9', 'panel_mode' => 'popup;}'],
        'mobile' => 'not-an-array',
    ],
]);
expect($bad['theme'] === 'auto', 'Unknown theme falls back');
expect($bad['accent'] === $d['accent'] && $bad['launcher_bg'] === $d['launcher_bg'], 'Non-hex colors fall back');
expect($bad['radius'] === 28, 'Radius is clamped');
expect(strpos($bad['label'], '<') === false && mb_strlen($bad['label']) <= 40, 'Label is stripped and capped at 40 chars');
expect($bad['devices']['desktop']['shape'] === 'pill' && $bad['devices']['desktop']['position'] === 'bottom-right', 'Unknown shape/position fall back');
expect($bad['devices']['desktop']['offset_x'] === 0 && $bad['devices']['desktop']['panel_width'] === 1200, 'Numbers are clamped');
expect($bad['devices']['mobile'] === $d['devices']['mobile'], 'Malformed device block uses defaults');

$css = CopilotWidget::css($bad);
expect(strpos($css, 'display:none}body') === false && strpos($css, '<script') === false, 'Hostile values never reach CSS');
expect(substr_count($css, '@media') === 3, 'One media block per device');

// Settings form: unchecked boxes become false, values survive a save round trip.
$post = [
    'theme' => 'custom', 'accent' => '#FF0066', 'launcher_bg' => '#ffffff', 'launcher_text' => '#000000',
    'radius' => '8', 'label' => 'Ops AI', 'shortcut_enabled' => '1',
    'devices' => [
        'desktop' => ['shape' => 'pill', 'size' => 'lg', 'position' => 'top-left', 'offset_x' => '10', 'offset_y' => '70',
            'show_label' => '1', 'panel_mode' => 'side', 'panel_width' => '500', 'panel_height' => '600', 'sheet_height' => '80'],
        'tablet' => ['shape' => 'hidden', 'panel_mode' => 'fullscreen'],
        'mobile' => ['shape' => 'circle', 'size' => 'sm', 'position' => 'bottom-left', 'panel_mode' => 'sheet', 'sheet_height' => '70', 'show_badge' => '1'],
    ],
];
$c = CopilotWidget::fromPost($post);
expect($c['show_chips'] === false && $c['shortcut_enabled'] === true, 'Global checkboxes map unchecked to false');
expect($c['devices']['desktop']['show_shortcut'] === false && $c['devices']['desktop']['show_badge'] === false, 'Device checkboxes map unchecked to false');
expect($c['accent'] === '#ff0066', 'Colors are normalized to lowercase');
expect(CopilotWidget::normalize(json_decode(json_encode($c), true)) === $c, 'Config survives JSON round trip');

$css = CopilotWidget::css($c);
expect(strpos($css, 'background:#ffffff !important;color:#000000') !== false, 'Custom launcher colors applied');
expect(strpos($css, 'top:70px !important;bottom:auto !important;left:10px !important;right:auto !important;') !== false, 'Desktop launcher placed top-left');
expect(strpos($css, 'width:500px !important;height:100vh') !== false, 'Desktop side panel width applied');
expect(preg_match('/\(min-width: 641px\) and \(max-width: 1024px\)\{#sdv-copilot-launcher[^{]*\{display:none !important;\}/', $css) === 1, 'Tablet launcher hidden');
expect(strpos($css, 'height:70vh !important') !== false, 'Phone sheet height applied');
expect(strpos(CopilotWidget::labelHtml(['label' => 'A & B']), 'A &amp; B') === 0, 'Label is HTML-escaped');

echo "All Copilot widget checks passed.\n";
