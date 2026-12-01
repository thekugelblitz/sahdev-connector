<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

/**
 * Admin Ops Copilot widget appearance: launcher (pill/circle) and panel layout per device.
 *
 * Stored as one JSON document in tblsahdevcli_settings.copilot_widget_json. Every value is
 * validated on save and again on read, and only validated values reach the generated CSS.
 * An empty or missing document reproduces the widget as it looked before this feature on
 * desktop and tablet; phones get an icon-only launcher and a bottom sheet.
 */
final class CopilotWidget
{
    public const DEVICES = ['desktop', 'tablet', 'mobile'];
    public const POSITIONS = ['bottom-right', 'bottom-left', 'top-right', 'top-left'];
    public const SHAPES = ['pill', 'circle', 'hidden'];
    public const SIZES = ['sm', 'md', 'lg'];
    public const PANEL_MODES = ['popup', 'side', 'sheet', 'fullscreen'];

    /** Media queries per device. Phones <= 640px, tablets 641-1024px. */
    private const MEDIA = [
        'desktop' => '(min-width: 1025px)',
        'tablet'  => '(min-width: 641px) and (max-width: 1024px)',
        'mobile'  => '(max-width: 640px)',
    ];

    /** Launcher heights (px) used to place a popup above or below the launcher. */
    private const PILL_HEIGHT = ['sm' => 34, 'md' => 40, 'lg' => 48];
    private const CIRCLE_SIZE = ['sm' => 44, 'md' => 52, 'lg' => 60];

    public static function defaults(): array
    {
        $device = [
            'shape' => 'pill', 'size' => 'md', 'position' => 'bottom-right',
            'offset_x' => 24, 'offset_y' => 24,
            'show_label' => true, 'show_shortcut' => true, 'show_badge' => true,
            'panel_mode' => 'popup', 'panel_width' => 440, 'panel_height' => 620, 'sheet_height' => 85,
        ];
        return [
            'theme' => 'auto',
            'accent' => '#6366f1',
            'launcher_bg' => '#0f172a',
            'launcher_text' => '#ffffff',
            'radius' => 16,
            'label' => 'Copilot',
            'show_chips' => true,
            'shortcut_enabled' => true,
            'devices' => [
                'desktop' => $device,
                'tablet' => array_merge($device, ['show_shortcut' => false, 'panel_width' => 420, 'panel_height' => 600]),
                'mobile' => array_merge($device, [
                    'shape' => 'circle', 'offset_x' => 16, 'offset_y' => 16,
                    'show_label' => false, 'show_shortcut' => false, 'panel_mode' => 'sheet',
                ]),
            ],
        ];
    }

    /** Clamp an untrusted array (decoded JSON or $_POST) into a complete, safe config. */
    public static function normalize($input): array
    {
        $in = is_array($input) ? $input : [];
        $d = self::defaults();
        $out = [
            'theme' => self::pick($in['theme'] ?? null, ['auto', 'custom'], $d['theme']),
            'accent' => self::color($in['accent'] ?? null, $d['accent']),
            'launcher_bg' => self::color($in['launcher_bg'] ?? null, $d['launcher_bg']),
            'launcher_text' => self::color($in['launcher_text'] ?? null, $d['launcher_text']),
            'radius' => self::int($in['radius'] ?? null, 0, 28, $d['radius']),
            'label' => self::label($in['label'] ?? null, $d['label']),
            'show_chips' => self::bool($in, 'show_chips', $d['show_chips']),
            'shortcut_enabled' => self::bool($in, 'shortcut_enabled', $d['shortcut_enabled']),
            'devices' => [],
        ];
        $devicesIn = isset($in['devices']) && is_array($in['devices']) ? $in['devices'] : [];
        foreach (self::DEVICES as $name) {
            $di = isset($devicesIn[$name]) && is_array($devicesIn[$name]) ? $devicesIn[$name] : [];
            $dd = $d['devices'][$name];
            $out['devices'][$name] = [
                'shape' => self::pick($di['shape'] ?? null, self::SHAPES, $dd['shape']),
                'size' => self::pick($di['size'] ?? null, self::SIZES, $dd['size']),
                'position' => self::pick($di['position'] ?? null, self::POSITIONS, $dd['position']),
                'offset_x' => self::int($di['offset_x'] ?? null, 0, 400, $dd['offset_x']),
                'offset_y' => self::int($di['offset_y'] ?? null, 0, 400, $dd['offset_y']),
                'show_label' => self::bool($di, 'show_label', $dd['show_label']),
                'show_shortcut' => self::bool($di, 'show_shortcut', $dd['show_shortcut']),
                'show_badge' => self::bool($di, 'show_badge', $dd['show_badge']),
                'panel_mode' => self::pick($di['panel_mode'] ?? null, self::PANEL_MODES, $dd['panel_mode']),
                'panel_width' => self::int($di['panel_width'] ?? null, 300, 1200, $dd['panel_width']),
                'panel_height' => self::int($di['panel_height'] ?? null, 320, 1200, $dd['panel_height']),
                'sheet_height' => self::int($di['sheet_height'] ?? null, 40, 100, $dd['sheet_height']),
            ];
        }
        return $out;
    }

    /** Read the saved config; falls back to defaults when the column or row is missing. */
    public static function load(): array
    {
        try {
            $schema = Capsule::schema();
            if ($schema->hasTable('tblsahdevcli_settings') && $schema->hasColumn('tblsahdevcli_settings', 'copilot_widget_json')) {
                $raw = Capsule::table('tblsahdevcli_settings')->where('id', 1)->value('copilot_widget_json');
                if (is_string($raw) && $raw !== '') {
                    return self::normalize(json_decode($raw, true));
                }
            }
        } catch (\Throwable $e) {
        }
        return self::defaults();
    }

    /** Persist a config. Returns false when storage is unavailable. */
    public static function save(array $config): bool
    {
        try {
            SchemaManager::ensureSettingsColumns();
            if (!Capsule::schema()->hasColumn('tblsahdevcli_settings', 'copilot_widget_json')) {
                return false;
            }
            Capsule::table('tblsahdevcli_settings')->where('id', 1)->update([
                'copilot_widget_json' => json_encode(self::normalize($config)),
            ]);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Convert the flat settings form ($_POST) into a config array. Unchecked boxes mean false. */
    public static function fromPost(array $post): array
    {
        $flag = static function ($key) use ($post) {
            return !empty($post[$key]);
        };
        $config = [
            'theme' => $post['theme'] ?? null,
            'accent' => $post['accent'] ?? null,
            'launcher_bg' => $post['launcher_bg'] ?? null,
            'launcher_text' => $post['launcher_text'] ?? null,
            'radius' => $post['radius'] ?? null,
            'label' => $post['label'] ?? null,
            'show_chips' => $flag('show_chips'),
            'shortcut_enabled' => $flag('shortcut_enabled'),
            'devices' => [],
        ];
        $devices = isset($post['devices']) && is_array($post['devices']) ? $post['devices'] : [];
        foreach (self::DEVICES as $name) {
            $dp = isset($devices[$name]) && is_array($devices[$name]) ? $devices[$name] : [];
            foreach (['show_label', 'show_shortcut', 'show_badge'] as $box) {
                $dp[$box] = !empty($dp[$box]);
            }
            $config['devices'][$name] = $dp;
        }
        return self::normalize($config);
    }

    /** CSS that applies the config on top of the base drawer styles in hooks.php. */
    public static function css(array $config): string
    {
        $c = self::normalize($config);
        $L = '#sdv-copilot-launcher.sahdev-ui.sdv-cw';
        $D = '#sdv-copilot-drawer.sahdev-ui.sdv-cw';
        $r = $c['radius'];
        $css = $D . '{border-radius:' . $r . 'px !important;}'
            . $L . ' .sdv-cw-label,' . $L . ' .sdv-cw-kbd{white-space:nowrap;}'
            . $D . ' .sdv-drawer-footer{padding-bottom:calc(12px + env(safe-area-inset-bottom, 0px));}';

        if ($c['theme'] === 'custom') {
            $css .= $L . '{background:' . $c['launcher_bg'] . ' !important;color:' . $c['launcher_text'] . ' !important;}'
                . $L . ' .sdv-copilot-sparkle{color:' . $c['accent'] . ' !important;}'
                . $D . ' .sdv-msg-user,' . $D . ' #sdv-copilot-send{background:' . $c['accent'] . ' !important;color:#fff !important;}'
                . $D . ' #sdv-copilot-input:focus{border-color:' . $c['accent'] . ' !important;}'
                . $D . ' .sdv-copilot-status-dot{background:' . $c['accent'] . ';box-shadow:0 0 8px ' . $c['accent'] . ';}';
        }

        foreach (self::DEVICES as $name) {
            $css .= '@media ' . self::MEDIA[$name] . '{' . self::deviceCss($c['devices'][$name], $r, $L, $D) . '}';
        }
        return '<style id="sdv-copilot-widget-css">' . $css . '</style>';
    }

    private static function deviceCss(array $d, int $radius, string $L, string $D): string
    {
        list($vertical, $horizontal) = explode('-', $d['position']);
        $oppV = $vertical === 'bottom' ? 'top' : 'bottom';
        $oppH = $horizontal === 'right' ? 'left' : 'right';
        $x = $d['offset_x'];
        $y = $d['offset_y'];
        $size = $d['size'];
        $css = '';

        // Launcher
        if ($d['shape'] === 'hidden') {
            $css .= $L . '{display:none !important;}';
            $launcherH = 0;
        } else {
            $css .= $L . '{' . $vertical . ':' . $y . 'px !important;' . $oppV . ':auto !important;'
                . $horizontal . ':' . $x . 'px !important;' . $oppH . ':auto !important;}';
            $fonts = ['sm' => 12, 'md' => 13, 'lg' => 15];
            if ($d['shape'] === 'circle') {
                $s = self::CIRCLE_SIZE[$size];
                $launcherH = $s;
                $css .= $L . '{width:' . $s . 'px;height:' . $s . 'px;padding:0 !important;justify-content:center;border-radius:50% !important;gap:0;}'
                    . $L . ' .sdv-cw-label,' . $L . ' .sdv-cw-kbd{display:none !important;}'
                    . $L . ' .sdv-copilot-sparkle svg{width:' . (int) round($s * 0.42) . 'px;height:' . (int) round($s * 0.42) . 'px;}'
                    . $L . ' .sdv-copilot-badge{position:absolute;top:-4px;' . $oppH . ':-4px;font-size:9px;padding:1px 5px;max-width:' . ($s + 8) . 'px;overflow:hidden;text-overflow:ellipsis;}';
            } else {
                $launcherH = self::PILL_HEIGHT[$size];
                $padX = ['sm' => 12, 'md' => 18, 'lg' => 22];
                $css .= $L . '{height:' . $launcherH . 'px;padding:0 ' . $padX[$size] . 'px !important;font-size:' . $fonts[$size] . 'px !important;border-radius:999px !important;}';
                if (!$d['show_label']) {
                    $css .= $L . ' .sdv-cw-label{display:none !important;}';
                }
                if (!$d['show_shortcut']) {
                    $css .= $L . ' .sdv-cw-kbd{display:none !important;}';
                }
            }
            if (!$d['show_badge']) {
                $css .= $L . ' .sdv-copilot-badge{display:none !important;}';
            }
        }

        // Panel
        $mode = $d['panel_mode'];
        if ($mode === 'popup') {
            $gap = $launcherH > 0 ? $y + $launcherH + 16 : $y;
            $css .= $D . '{' . $vertical . ':' . $gap . 'px !important;' . $oppV . ':auto !important;'
                . $horizontal . ':' . min($x, 400) . 'px !important;' . $oppH . ':auto !important;'
                . 'width:' . $d['panel_width'] . 'px !important;height:' . $d['panel_height'] . 'px !important;'
                . 'max-width:calc(100vw - 24px) !important;max-height:calc(100vh - ' . ($gap + 16) . 'px) !important;}';
        } elseif ($mode === 'side') {
            $css .= $D . '{top:0 !important;bottom:0 !important;' . $horizontal . ':0 !important;' . $oppH . ':auto !important;'
                . 'width:' . $d['panel_width'] . 'px !important;height:100vh !important;height:100dvh !important;'
                . 'max-width:100vw !important;max-height:none !important;border-radius:0 !important;'
                . 'border-top:0;border-bottom:0;border-' . $horizontal . ':0;}'
                . $D . ':not(.sdv-open){transform:translateX(' . ($horizontal === 'right' ? '24px' : '-24px') . ') !important;}';
        } elseif ($mode === 'sheet') {
            $css .= $D . '{top:auto !important;bottom:0 !important;left:0 !important;right:0 !important;'
                . 'width:100% !important;max-width:100% !important;height:' . $d['sheet_height'] . 'vh !important;height:' . $d['sheet_height'] . 'dvh !important;max-height:100vh !important;'
                . 'border-radius:' . $radius . 'px ' . $radius . 'px 0 0 !important;border-bottom:0;}'
                . $D . ':not(.sdv-open){transform:translateY(40px) !important;}';
        } else {
            $css .= $D . '{top:0 !important;bottom:0 !important;left:0 !important;right:0 !important;'
                . 'width:100% !important;max-width:100% !important;height:100vh !important;height:100dvh !important;max-height:none !important;border-radius:0 !important;border:0;}';
        }
        // Full-width panels cover the launcher; hide it while open on this device.
        if ($mode !== 'popup') {
            $css .= $L . '.sdv-cw-drawer-open{display:none !important;}';
        }
        // Prevent iOS from zooming into the textarea on small screens.
        if ($mode === 'sheet' || $mode === 'fullscreen') {
            $css .= $D . ' #sdv-copilot-input{font-size:16px;}';
        }
        return $css;
    }

    /** Escaped launcher label for HTML output. */
    public static function labelHtml(array $config): string
    {
        return htmlspecialchars(self::normalize($config)['label'], ENT_QUOTES, 'UTF-8');
    }

    // ------------------------------------------------------------------ validators

    private static function pick($value, array $allowed, string $fallback): string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : $fallback;
    }

    private static function color($value, string $fallback): string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtolower($value) : $fallback;
    }

    private static function int($value, int $min, int $max, int $fallback): int
    {
        if (!is_numeric($value)) {
            return $fallback;
        }
        return max($min, min($max, (int) $value));
    }

    private static function bool(array $in, string $key, bool $fallback): bool
    {
        return array_key_exists($key, $in) ? (bool) $in[$key] : $fallback;
    }

    private static function label($value, string $fallback): string
    {
        if (!is_string($value)) {
            return $fallback;
        }
        $value = trim(preg_replace('/\s+/u', ' ', strip_tags($value)));
        if ($value === '') {
            return $fallback;
        }
        return function_exists('mb_substr') ? mb_substr($value, 0, 40, 'UTF-8') : substr($value, 0, 40);
    }
}
