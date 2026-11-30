<?php
/**
 * Phase 8: maps every WHMCS Sahdev settings form field to its page, section, label, help text, input
 * type and options, straight from controllers/AdminController.php (plus sahdev.php / hooks.php forms),
 * so Sahdev Cloud can rebuild the same pages line by line. Output: docs/saas/settings-ui.extract.json
 * (raw; curated into docs/saas/contracts/settings-ui.json).
 *
 *   php scripts/settings_ui_extract.php
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
$root = dirname(__DIR__);
$registry = json_decode(file_get_contents("{$root}/docs/saas/contracts/settings-registry.json"), true)['settings'];
$src = file_get_contents("{$root}/controllers/AdminController.php");
$clean = function ($html) {
    $t = html_entity_decode(strip_tags(preg_replace('/<\?php.*?\?>/s', '', (string) $html)), ENT_QUOTES, 'UTF-8');

    return trim(preg_replace('/\s+/', ' ', $t));
};

// Function boundaries (method name per offset).
preg_match_all('/\n    (?:public|private|protected)(?: static)? function (\w+)\(/', $src, $fn, PREG_OFFSET_CAPTURE);
$methodAt = function (int $pos) use ($fn) {
    $name = null;
    foreach ($fn[1] as $i => $m) {
        if ($fn[0][$i][1] > $pos) {
            break;
        }
        $name = $m[0];
    }

    return $name;
};

$out = [];
preg_match_all('/<(input|select|textarea)\b[^>]*\bname=["\']([a-z0-9_]+)(\[\])?["\'][^>]*>/i', $src, $fields, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
foreach ($fields as $f) {
    $tag = strtolower($f[1][0]);
    $key = $f[2][0];
    $pos = $f[0][1];
    if (!isset($registry[$key])) {
        continue;
    }
    $before = substr($src, max(0, $pos - 1800), min(1800, $pos));
    $after = substr($src, $pos, 1500);
    $element = $f[0][0];
    $type = $tag === 'input' && preg_match('/type=["\'](\w+)["\']/i', $element, $t) ? strtolower($t[1]) : $tag;

    // Label: the closest label-like text before the field. WHMCS Sahdev pages use <label>, the
    // "switch row" pattern (sdv-switch-label + sdv-switch-desc, then the checkbox), and inline
    // "<span …font-weight…>Name:</span>" before small inputs. Text wrapping a checkbox wins for it.
    $candidates = [];
    foreach (['/<label\b[^>]*>(.*?)<\/label>/is', '/class=["\']sdv-switch-label["\'][^>]*>(.*?)<\/div>/is', '/<span\b[^>]*font-weight:\s*[67]00[^>]*>(.*?)<\/span>/is'] as $re) {
        if (preg_match_all($re, $before, $l, PREG_OFFSET_CAPTURE)) {
            $last = end($l[1]);
            $candidates[$last[1]] = $clean($last[0]);
        }
    }
    krsort($candidates);
    $label = $candidates ? reset($candidates) : null;
    if (in_array($type ?? '', ['checkbox', 'radio'], true) || preg_match('/type=["\'](checkbox|radio)["\']/i', $element)) {
        // <label><input type=checkbox …> Text</label>
        // Inline PHP blocks inside the tag would end the match early: strip them first.
        if (preg_match('/^<input[^>]*>\s*([^<]{2,160})/s', preg_replace('/<\?php.*?\?>/s', '', $after), $w) && trim($w[1]) !== '') {
            $label = $clean($w[1]);
        } elseif (preg_match('/sdv-switch-row[^>]*>(?:(?!sdv-switch-row).)*$/s', $before, $row) && preg_match('/sdv-switch-label["\'][^>]*>(.*?)<\/div>/is', $row[0], $sl)) {
            $label = $clean($sl[1]);
        }
    }
    $label = $label !== null ? rtrim(preg_replace('/^[^\pL\pN]+/u', '', $label), ': ') : null;
    if ($label !== null && (strlen($label) < 2 || strpos($label, '?>') !== false || strpos($label, '->') !== false)) {
        $label = null;
    }
    // Section: the closest card title or heading before the field (searched further back).
    $section = null;
    $far = substr($src, max(0, $pos - 12000), min(12000, $pos));
    if (preg_match_all('/<(h[2-5]|legend)\b[^>]*>(.*?)<\/\1>/is', $far, $h)) {
        $section = $clean(end($h[2]));
    }
    // Help: the switch-row description for toggles, else the first help/muted text after the field.
    $help = null;
    if (preg_match('/sdv-switch-row[^>]*>(?:(?!sdv-switch-row).)*$/s', $before, $row) && preg_match('/sdv-switch-desc["\'][^>]*>(.*?)<\/p>/is', $row[0], $sd)) {
        $help = $clean($sd[1]);
    } elseif (preg_match('/<(small|p|span|div)\b[^>]*class=["\'][^"\']*(help-block|text-muted|form-text|sdv-help)[^"\']*["\'][^>]*>(.*?)<\/\1>/is', substr($after, 0, 900), $hb)) {
        $help = $clean($hb[3]);
    }
    $options = [];
    if ($tag === 'select' && preg_match('/^(.*?)<\/select>/is', $after, $sel)) {
        preg_match_all('/<option\b[^>]*value=["\']([^"\']*)["\'][^>]*>(.*?)<\/option>/is', $sel[1], $o, PREG_SET_ORDER);
        foreach ($o as $opt) {
            $options[] = ['value' => $opt[1], 'label' => $clean($opt[2])];
        }
    }
    $attrs = [];
    foreach (['min', 'max', 'step', 'placeholder', 'maxlength'] as $a) {
        if (preg_match('/\b' . $a . '=["\']([^"\']*)["\']/i', $element, $av) && strpos($av[1], '<?') === false) {
            $attrs[$a] = $av[1];
        }
    }
    $method = $methodAt($pos);
    $out[$method][$key] = array_filter([
        'key' => $key, 'type' => $type, 'label' => $label, 'section' => $section, 'help' => $help,
        'options' => $options ?: null, 'attrs' => $attrs ?: null, 'registry_type' => $registry[$key]['type'],
    ], function ($v) { return $v !== null && $v !== ''; });
}

$covered = [];
foreach ($out as $fields) {
    $covered += $fields;
}
$path = "{$root}/docs/saas/settings-ui.extract.json";
file_put_contents($path, json_encode(['methods' => $out, 'unmapped' => array_values(array_diff(array_keys($registry), array_keys($covered)))], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
echo count($covered) . ' of ' . count($registry) . " settings found on forms\n";
foreach ($out as $m => $f) {
    echo "  {$m}: " . count($f) . "\n";
}
