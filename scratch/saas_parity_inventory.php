<?php
/**
 * Sahdev SaaS migration parity inventory (Phase 0).
 *
 * Statically extracts every migratable item from the v5 code base (AJAX actions, admin pages,
 * hooks, functions and methods, tables and columns, prompt keys, permissions, Copilot and
 * diagnostic tools, task routes, cron steps, assets, mobile calls) so the SaaS split can prove
 * nothing was left behind. Offline: no WHMCS bootstrap, database or network.
 *
 *   php scratch/saas_parity_inventory.php --stats   Print counts per category.
 *   php scratch/saas_parity_inventory.php --sync    Add new items to docs/saas/parity-manifest.json
 *                                                    with rule-based defaults (auto=true) and drop
 *                                                    items that no longer exist in the code.
 *
 * scratch/test_saas_parity.php requires this file and fails CI when the manifest and code diverge.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

const SP_DISPOSITIONS = [
    'connector' => 'Stays in the WHMCS connector unchanged (UI, data gathering, persistence, localAPI writes).',
    'cloud'     => 'Moves to Sahdev Cloud; removed from the distributed connector package.',
    'split'     => 'Connector keeps gathering/persistence; the processing step moves to the named Cloud endpoint.',
    'retired'   => 'Dead code in v5 (no callers). Recorded and not ported.',
    'fix'       => 'Broken in v5. Ported with the intended behaviour fixed.',
];

function sp_root(): string
{
    return getenv('SAHDEV_PARITY_ROOT') ?: dirname(__DIR__);
}

function sp_read(string $rel): string
{
    $path = sp_root() . '/' . $rel;
    return is_file($path) ? (string) file_get_contents($path) : '';
}

/** PHP files that make up the module. */
function sp_php_files(): array
{
    $root = sp_root();
    $files = ['sahdevcloud.php', 'ajax.php', 'hooks.php', 'autoload.php'];
    foreach (['controllers', 'lib', 'modules/ToolsExecution', 'cron'] as $dir) {
        foreach (glob($root . '/' . $dir . '/*.php') ?: [] as $f) {
            $files[] = $dir . '/' . basename($f);
        }
    }
    return array_values(array_filter($files, function ($f) use ($root) { return is_file($root . '/' . $f); }));
}

/** @return array<int, array{class:?string,name:string,visibility:string,static:bool,line:int,start:int,end:int}> */
function sp_functions(string $code): array
{
    $tokens = token_get_all($code);
    $out = [];
    $depth = 0;
    $classStack = [];
    $pendingClass = null;
    $offset = 0;
    $prevSignificant = [];
    $openFn = [];
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $t = $tokens[$i];
        $text = is_array($t) ? $t[1] : $t;
        $id = is_array($t) ? $t[0] : null;
        $start = $offset;
        $offset += strlen($text);

        if ($id === T_CLASS || $id === T_INTERFACE || $id === T_TRAIT) {
            $prev = end($prevSignificant);
            if ($prev === T_DOUBLE_COLON) {
                // Foo::class constant, not a declaration.
            } elseif ($prev === T_NEW) {
                $pendingClass = '{anonymous}';
            } else {
                for ($j = $i + 1; $j < $count; $j++) {
                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) { $pendingClass = $tokens[$j][1]; break; }
                    if (!is_array($tokens[$j]) || !in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) break;
                }
            }
        } elseif ($id === T_FUNCTION) {
            $name = null;
            for ($j = $i + 1; $j < $count; $j++) {
                $n = $tokens[$j];
                if (is_array($n) && in_array($n[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
                if ($n === '&') continue;
                if (is_array($n) && $n[0] === T_STRING) $name = $n[1];
                break;
            }
            if ($name !== null) {
                $visibility = 'public';
                $static = false;
                for ($j = $i - 1; $j >= 0; $j--) {
                    $p = $tokens[$j];
                    if (!is_array($p)) break;
                    if (in_array($p[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_ABSTRACT, T_FINAL], true)) continue;
                    if ($p[0] === T_PRIVATE) { $visibility = 'private'; continue; }
                    if ($p[0] === T_PROTECTED) { $visibility = 'protected'; continue; }
                    if ($p[0] === T_PUBLIC) { $visibility = 'public'; continue; }
                    if ($p[0] === T_STATIC) { $static = true; continue; }
                    break;
                }
                $class = $classStack ? $classStack[count($classStack) - 1][0] : null;
                $out[] = ['class' => $class, 'name' => $name, 'visibility' => $visibility, 'static' => $static,
                    'line' => $t[2], 'start' => $start, 'end' => $start, 'depth' => $depth];
                $openFn[] = count($out) - 1;
            }
        }

        if ($text === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            if ($pendingClass !== null && $text === '{') {
                $classStack[] = [$pendingClass, $depth];
                $pendingClass = null;
            }
            $depth++;
        } elseif ($text === '}') {
            $depth--;
            if ($classStack && $classStack[count($classStack) - 1][1] === $depth) {
                array_pop($classStack);
            }
            foreach ($openFn as $k => $idx) {
                if ($out[$idx]['depth'] === $depth && $out[$idx]['end'] === $out[$idx]['start'] && $offset > $out[$idx]['start']) {
                    // First closing brace back at the declaring depth ends the body.
                    if (strpos(substr($code, $out[$idx]['start'], $offset - $out[$idx]['start']), '{') !== false) {
                        $out[$idx]['end'] = $offset;
                        unset($openFn[$k]);
                    }
                }
            }
        } elseif ($text === ';') {
            // Abstract/interface methods end at ';' before any body.
            foreach ($openFn as $k => $idx) {
                if ($out[$idx]['depth'] === $depth && $out[$idx]['end'] === $out[$idx]['start']
                    && strpos(substr($code, $out[$idx]['start'], $offset - $out[$idx]['start']), '{') === false) {
                    $out[$idx]['end'] = $offset;
                    unset($openFn[$k]);
                }
            }
        }

        if (!is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $prevSignificant[] = $id ?? $text;
            if (count($prevSignificant) > 4) array_shift($prevSignificant);
        }
    }
    return $out;
}

function sp_function_body(string $code, ?string $class, string $name): string
{
    foreach (sp_functions($code) as $fn) {
        if ($fn['class'] === $class && $fn['name'] === $name) {
            return substr($code, $fn['start'], $fn['end'] - $fn['start']);
        }
    }
    return '';
}

/** Balanced substring starting at the bracket at $pos (one of [ ( {). Skips string contents. */
function sp_balanced(string $code, int $pos): string
{
    $open = $code[$pos];
    $close = ['[' => ']', '(' => ')', '{' => '}'][$open];
    $depth = 0;
    $len = strlen($code);
    $quote = null;
    for ($i = $pos; $i < $len; $i++) {
        $c = $code[$i];
        if ($quote !== null) {
            if ($c === '\\') { $i++; continue; }
            if ($c === $quote) $quote = null;
            continue;
        }
        if ($c === "'" || $c === '"') { $quote = $c; continue; }
        if ($c === $open) $depth++;
        if ($c === $close) {
            $depth--;
            if ($depth === 0) return substr($code, $pos, $i - $pos + 1);
        }
    }
    return substr($code, $pos);
}

/** Top-level string keys and string list values of a PHP array literal. */
function sp_array_entries(string $literal): array
{
    $tokens = token_get_all('<?php ' . $literal . ';');
    $keys = [];
    $values = [];
    $depth = 0;
    $sig = [];
    foreach ($tokens as $t) {
        $id = is_array($t) ? $t[0] : null;
        $text = is_array($t) ? $t[1] : $t;
        if (in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) continue;
        if ($text === '[' || $text === '(' || $text === '{') { $depth++; $sig[] = [$id, $text, $depth]; continue; }
        if ($text === ']' || $text === ')' || $text === '}') {
            $last = end($sig);
            if ($depth === 1 && $last && $last[0] === T_CONSTANT_ENCAPSED_STRING && $last[2] === 1) $values[] = $last[1];
            $depth--;
            $sig[] = [$id, $text, $depth];
            continue;
        }
        if ($id === T_DOUBLE_ARROW) {
            $last = end($sig);
            if ($last && $last[0] === T_CONSTANT_ENCAPSED_STRING && $last[2] === 1) {
                $keys[] = $last[1];
                array_pop($sig);
                $sig[] = [T_DOUBLE_ARROW, '=>', $depth];
                continue;
            }
        }
        if ($text === ',' && $depth === 1) {
            $last = end($sig);
            if ($last && $last[0] === T_CONSTANT_ENCAPSED_STRING && $last[2] === 1) $values[] = $last[1];
        }
        $sig[] = [$id, $text, $depth];
    }
    $clean = function ($s) { return trim($s, "'\""); };
    return ['keys' => array_map($clean, $keys), 'values' => array_map($clean, $values)];
}

/** Array literal assigned to $var nearest before $before (or anywhere when $before < 0). */
function sp_array_var(string $code, string $var, int $before = -1): array
{
    $haystack = $before >= 0 ? substr($code, 0, $before) : $code;
    if (!preg_match_all('/\$' . preg_quote($var, '/') . '\s*=\s*\[/', $haystack, $m, PREG_OFFSET_CAPTURE)) {
        return ['keys' => [], 'values' => []];
    }
    $last = end($m[0]);
    $pos = $last[1] + strlen($last[0]) - 1;
    return sp_array_entries(sp_balanced($code, $pos));
}

/** Table => column list from every create()/table() migration closure, including loop-driven ones. */
function sp_table_columns(): array
{
    $types = 'increments|bigIncrements|string|char|text|mediumText|longText|integer|tinyInteger|smallInteger|mediumInteger|bigInteger|'
        . 'unsignedInteger|unsignedBigInteger|unsignedTinyInteger|boolean|decimal|float|double|date|dateTime|time|timestamp|'
        . 'json|enum|binary|uuid|ipAddress|year|foreignId';
    $result = [];
    foreach (sp_php_files() as $file) {
        $code = sp_read($file);
        if (!preg_match_all('/[\'"](tblsahdevcli_[a-z0-9_]+)[\'"]\s*,\s*(?:static\s+)?function\s*\(\s*\$(\w+)\s*\)\s*(?:use\s*\(([^)]*)\))?\s*\{/', $code, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            continue;
        }
        foreach ($m as $hit) {
            $table = $hit[1][0];
            $var = $hit[2][0];
            $bracePos = $hit[0][1] + strlen($hit[0][0]) - 1;
            $body = sp_balanced($code, $bracePos);
            if (preg_match_all('/\$' . $var . '->(' . $types . ')\(\s*[\'"]([a-z0-9_]+)[\'"]/', $body, $cm)) {
                foreach ($cm[2] as $col) $result[$table][$col] = true;
            }
            if (preg_match_all('/\$' . $var . '->(?:' . $types . '|\{[^}]+\})\(\s*\$(\w+)/', $body, $dm)) {
                foreach (array_unique($dm[1]) as $dynVar) {
                    $closureStart = $hit[0][1];
                    $before = substr($code, 0, $closureStart);
                    if (!preg_match_all('/foreach\s*\(\s*\$(\w+)\s+as\s+\$(\w+)(?:\s*=>\s*\$(\w+))?\s*\)/', $before, $fm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) continue;
                    $loop = end($fm);
                    $arr = $loop[1][0];
                    $keyVar = isset($loop[3]) ? $loop[2][0] : null;
                    $valVar = isset($loop[3]) ? $loop[3][0] : $loop[2][0];
                    $entries = sp_array_var($code, $arr, $loop[0][1]);
                    $cols = $dynVar === $keyVar ? $entries['keys'] : ($dynVar === $valVar ? $entries['values'] : []);
                    foreach ($cols as $col) $result[$table][$col] = true;
                }
            }
        }
        if (preg_match_all('/ALTER\s+TABLE\s+`?(tblsahdevcli_[a-z0-9_]+)`?\s+ADD\s+(?:COLUMN\s+)?`?([a-z0-9_]+)`?/i', $code, $am, PREG_SET_ORDER)) {
            foreach ($am as $a) $result[$a[1]][$a[2]] = true;
        }
    }
    ksort($result);
    foreach ($result as $t => $cols) { ksort($cols); $result[$t] = array_keys($cols); }
    return $result;
}

/** Action name => ['handled_pre_gate'=>bool,'handled_post_gate'=>bool,'allowlisted'=>bool,'sources'=>[]]. */
function sp_ajax_actions(): array
{
    $ajax = sp_read('ajax.php');
    $gatePos = strpos($ajax, '$allowedActions = [');
    $allowed = sp_array_var($ajax, 'allowedActions')['values'];
    $actions = [];
    $add = function ($name, $source) use (&$actions) {
        if (!isset($actions[$name])) $actions[$name] = ['allowlisted' => false, 'handled_pre_gate' => false, 'handled_post_gate' => false, 'sources' => []];
        $actions[$name]['sources'][$source] = true;
    };
    foreach ($allowed as $a) { $add($a, 'allowedActions'); $actions[$a]['allowlisted'] = true; }
    foreach (['getAllowedActions', 'ticketNotRequiredActions'] as $list) {
        foreach (sp_array_var($ajax, $list)['values'] as $a) $add($a, $list);
    }
    $hits = [];
    if (preg_match_all('/\$action\s*===?\s*\'([a-z0-9_]+)\'/', $ajax, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[1] as $hit) $hits[] = $hit;
    }
    // Branches written as in_array($action, ['a', 'b'], true).
    if (preg_match_all('/in_array\(\s*\$action\s*,\s*(\[)/', $ajax, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[1] as $open) {
            foreach (sp_array_entries(sp_balanced($ajax, $open[1]))['values'] as $name) $hits[] = [$name, $open[1]];
        }
    }
    // The final else of the dispatch chain serves analyze_ticket.
    if (preg_match('/\/\/\s*Default analyze_ticket/', $ajax, $dm, PREG_OFFSET_CAPTURE)) {
        $hits[] = ['analyze_ticket', $dm[0][1]];
    }
    foreach ($hits as $hit) {
        $add($hit[0], 'handler');
        if ($gatePos !== false && $hit[1] < $gatePos) $actions[$hit[0]]['handled_pre_gate'] = true;
        else $actions[$hit[0]]['handled_post_gate'] = true;
    }
    foreach (sp_array_var(sp_read('sahdevcloud.php'), 'clientActions')['values'] as $a) $add($a, 'sahdevcloud_clientarea');
    ksort($actions);
    foreach ($actions as $k => $v) { $actions[$k]['sources'] = array_keys($v['sources']); }
    return $actions;
}

function sp_prompt_keys(): array
{
    $keys = [];
    $ai = sp_read('lib/AIController.php');
    foreach (sp_array_var(sp_function_body($ai, 'AIController', 'loadPromptTemplates'), 'hardcodedDefaults')['keys'] as $k) $keys[$k] = 'AIController::loadPromptTemplates';
    $ctl = sp_read('controllers/AdminController.php');
    if (preg_match_all('/^\s*\'([a-z0-9_]+)\'\s*=>\s*\[\s*$/m', sp_function_body($ctl, 'AdminController', 'getDefaultPromptDefinitions'), $m)) {
        foreach ($m[1] as $k) $keys[$k] = $keys[$k] ?? 'AdminController::getDefaultPromptDefinitions';
    }
    $diag = sp_read('lib/DiagnosticPolicy.php');
    if (preg_match('/return\s*(\[)/', sp_function_body($diag, 'DiagnosticPolicy', 'prompts'), $pm, PREG_OFFSET_CAPTURE)) {
        $body = sp_function_body($diag, 'DiagnosticPolicy', 'prompts');
        foreach (sp_array_entries(sp_balanced($body, $pm[1][1]))['keys'] as $k) $keys[$k] = $keys[$k] ?? 'DiagnosticPolicy::prompts';
    }
    foreach (sp_php_files() as $file) {
        if (preg_match_all('/[\'"]prompt_key[\'"]\s*,\s*[\'"]([a-z0-9_]+)[\'"]/', sp_read($file), $m)) {
            foreach ($m[1] as $k) $keys[$k] = $keys[$k] ?? $file;
        }
    }
    ksort($keys);
    return $keys;
}

function sp_client_chat_prompt_keys(): array
{
    $code = sp_read('lib/SchemaManager.php');
    preg_match_all('/\'([a-z0-9_]+)\'\s*=>\s*\[\s*\'label\'/', $code, $m);
    $keys = array_values(array_unique($m[1]));
    sort($keys);
    return $keys;
}

function sp_files_in(array $dirs, array $extensions): array
{
    $root = sp_root();
    $out = [];
    foreach ($dirs as $dir) {
        $path = $root . '/' . $dir;
        if (is_file($path)) { $out[] = $dir; continue; }
        if (!is_dir($path)) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            $ext = strtolower($f->getExtension());
            if ($extensions && !in_array($ext, $extensions, true)) continue;
            $out[] = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
        }
    }
    sort($out);
    return $out;
}

/**
 * Full inventory: id => meta. Ids are stable across line moves.
 * @return array<string, array>
 */
function sahdev_parity_inventory(): array
{
    $items = [];

    foreach (sp_php_files() as $file) {
        $items['file:' . $file] = [];
        $ordinal = [];
        foreach (sp_functions(sp_read($file)) as $fn) {
            if ($fn['class'] === '{anonymous}') continue;
            if ($fn['class'] !== null) {
                $id = 'method:' . $fn['class'] . '::' . $fn['name'];
            } else {
                $id = 'function:' . $fn['name'];
            }
            if (isset($items[$id])) {
                // Same global function declared twice behind function_exists guards.
                $ordinal[$id] = ($ordinal[$id] ?? 1) + 1;
                $id .= '#' . $ordinal[$id];
            }
            $items[$id] = ['file' => $file, 'visibility' => $fn['visibility'], 'static' => $fn['static']];
            if ($fn['class'] === 'AdminController' && $fn['visibility'] === 'public' && !$fn['static'] && strpos($fn['name'], '__') !== 0) {
                $items['admin_page:' . $fn['name']] = ['file' => $file];
            }
        }
    }

    foreach (sp_ajax_actions() as $name => $meta) {
        $items['ajax_action:' . $name] = $meta;
    }

    $hooks = sp_read('hooks.php');
    if (preg_match_all('/add_hook\(\s*[\'"](\w+)[\'"]\s*,\s*(-?\d+)/', $hooks, $m, PREG_SET_ORDER)) {
        $seen = [];
        foreach ($m as $h) {
            $key = $h[1] . '@' . $h[2];
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $items['hook:' . $key . '#' . $seen[$key]] = [];
        }
    }

    $tables = [];
    foreach (sp_php_files() as $file) {
        if (preg_match_all('/\btblsahdevcli_[a-z0-9_]*[a-z0-9]\b/', sp_read($file), $m)) {
            foreach ($m[0] as $t) $tables[$t] = true;
        }
    }
    $columns = sp_table_columns();
    foreach (array_keys($columns) as $t) $tables[$t] = true;
    ksort($tables);
    foreach (array_keys($tables) as $t) {
        $items['table:' . $t] = ['columns' => count($columns[$t] ?? [])];
        foreach ($columns[$t] ?? [] as $col) $items['column:' . $t . '.' . $col] = [];
    }

    foreach (sp_prompt_keys() as $key => $source) $items['prompt_key:' . $key] = ['source' => $source];
    foreach (sp_client_chat_prompt_keys() as $key) $items['client_chat_prompt:' . $key] = [];

    if (preg_match_all('/const\s+PERM_\w+\s*=\s*\'(\w+)\'/', sp_read('lib/PermissionService.php'), $m)) {
        foreach ($m[1] as $p) $items['permission:' . $p] = [];
    }
    // getOperationCatalog() entries start with ['tier' ...]; databaseCatalog() entries with $base + ['title' ...].
    if (preg_match_all('/\'([a-z0-9_]+)\'\s*=>\s*(?:\$base\s*\+\s*)?\[\s*\'(?:tier|title)\'/', sp_read('lib/SafeOpsService.php'), $m)) {
        foreach (array_unique($m[1]) as $tool) $items['copilot_tool:' . $tool] = [];
    }
    if (preg_match_all('/\'(toolsapi_[a-z0-9_]+)\'\s*=>\s*\[/', sp_read('lib/LiveChatToolService.php'), $m)) {
        foreach (array_unique($m[1]) as $tool) $items['diagnostic_tool:' . $tool] = [];
    }
    if (preg_match_all('/const\s+TASK_\w+\s*=\s*\'(\w+)\'/', sp_read('lib/TaskProviderResolver.php'), $m)) {
        foreach ($m[1] as $task) $items['task_route:' . $task] = [];
    }

    $cronSources = [
        'hook' => sp_function_body($hooks, null, 'sahdevcloud_execute_background_cron'),
        'cli'  => sp_read('cron/sahdev-cron.php'),
    ];
    foreach ($cronSources as $via => $src) {
        if (preg_match_all('/\\\\?SahdevCloud\\\\(?:Lib\\\\|Modules\\\\ToolsExecution\\\\)?(\w+)::(\w+)\s*\(/', $src, $m, PREG_SET_ORDER)) {
            foreach ($m as $c) $items['cron_step:' . $c[1] . '::' . $c[2] . '@' . $via] = [];
        }
        if (preg_match_all('/new\s+\\\\?SahdevCloud\\\\(?:Lib\\\\|Modules\\\\ToolsExecution\\\\)?(\w+)\s*\(/', $src, $m)) {
            foreach (array_unique($m[1]) as $c) $items['cron_step:' . $c . '::run@' . $via] = [];
        }
    }

    foreach (sp_files_in(['ui', 'templates', 'modules/addons', 'embed.js', 'knowledgebase', 'toolsapi-2hs-in-openapi.json'], []) as $f) {
        $items['asset:' . $f] = [];
    }

    foreach (sp_files_in(['mobile/lib'], ['dart']) as $f) {
        if (preg_match_all('/[\'"](mobile_[a-z0-9_]+)[\'"]/', sp_read($f), $m)) {
            // mobile_token is the auth parameter name, not an action.
            foreach (array_diff(array_unique($m[1]), ['mobile_token']) as $a) $items['mobile_call:' . $a] = ['file' => $f];
        }
    }

    // Browser JavaScript: inline <script> in PHP renderers plus ui/*.js and the embed loaders.
    $jsSources = array_merge(['sahdevcloud.php', 'hooks.php', 'controllers/AdminController.php'],
        sp_files_in(['ui', 'embed.js', 'modules/addons/sahdevcloud/embed.js'], ['js']));
    foreach (array_unique($jsSources) as $f) {
        $code = sp_read($f);
        $phpNames = [];
        if (substr($f, -4) === '.php') {
            foreach (sp_functions($code) as $fn) $phpNames[$fn['name']] = true;
        }
        if (!preg_match_all('/\bfunction\s+([A-Za-z_$][\w$]*)\s*\(/', $code, $m)) continue;
        $seen = [];
        foreach ($m[1] as $name) {
            if (isset($phpNames[$name])) continue;
            $seen[$name] = ($seen[$name] ?? 0) + 1;
            $items['js_function:' . $f . ':' . $name . ($seen[$name] > 1 ? '#' . $seen[$name] : '')] = [];
        }
    }

    ksort($items);
    return $items;
}

/** Rule-based default disposition for a new item. Phases 1-7 replace these with reviewed entries. */
function sahdev_parity_default(string $id, array $meta): array
{
    [$cat, $name] = explode(':', $id, 2);

    $cloudClasses = ['GoogleAIProvider', 'OpenRouterAIProvider', 'ReplicateAIProvider', 'TaskProviderResolver'];
    $splitClasses = [
        'AIController' => 'ticket/*, reply/*, canned/generate', 'AIProviderInterface' => 'CloudProvider seam',
        'LMStudioAIProvider' => 'relay/{id}/complete', 'ChatService' => 'agent/copilot/step, chat/reply, chat/suggest',
        'SafeOpsService' => 'agent/copilot/step (tool schemas)', 'AutopilotProcessor' => 'autopilot/draft',
        'CronProcessor' => 'insights/analyze', 'IncidentDetectionService' => 'incidents/evaluate',
        'CaseTimelineInterpreter' => 'timeline/interpret', 'MetricsIntelligenceService' => 'metrics/anomalies',
        'DiagnosticWorkflow' => 'diagnostics/plan', 'DiagnosticPolicy' => 'diagnostics/plan, prompts',
        'DiagnosticEvidence' => 'diagnostics/plan', 'LiveChatToolService' => 'tools/execute',
        'ToolsExecutionService' => 'tools/execute', 'RagKnowledgeService' => 'ticket/analyze (ranking), runbooks',
        'FirebasePushService' => 'push/send', 'MobileApiService' => 'ticket/analyze, chat/suggest',
    ];
    $methodOverrides = [
        'method:AIController::loadPromptTemplates' => ['cloud', 'prompts'],
        'method:AIController::getProviderStackForTask' => ['cloud', 'routes'],
        'method:AdminController::getDefaultPromptDefinitions' => ['cloud', 'prompts'],
        'method:ChatService::suggestCoPilotReply' => ['fix', 'chat/suggest', 'Calls non-existent generateText().'],
        'method:LiveChatToolService::executeUpstreamHttp' => ['cloud', 'tools/execute'],
        'method:FirebasePushService::getAccessToken' => ['split', 'push/send', 'Kept only for tenant-owned service accounts.'],
        'method:MobileApiService::generateAiSuggestion' => ['fix', 'chat/suggest', 'Provider built without config; calls non-existent generateText().'],
        'method:MobileApiService::analyzeTicketAi' => ['fix', 'ticket/analyze', 'Provider built without config; calls non-existent generateText().'],
        'method:OpenRouterAIProvider::generateResponse' => ['fix', 'engine', 'Drops SCORE*/SENTIMENT_*/TAGS; ignores user_prompt_template, services, attachments, images and tools output; labels staff messages [User]; returns CLIENT_REPLY instead of __raw_text__ in autopilot raw mode.'],
        'method:AutopilotProcessor::resolveAutopilotProvider' => ['fix', 'routes', 'Maps openrouter to GoogleAIProvider.'],
        'method:ToolsExecutionService::initPrimaryProvider' => ['fix', 'routes', 'Throws for openrouter providers.'],
        'method:ToolsExecutionService::generateSuggestions' => ['retired', null, 'Private and never called.'],
        'method:AIController::logRequest' => ['fix', 'usage ledger', 'Accepts $tokenDetails but never stores the input/output split.'],
        'copilot_tool:server_telemetry_query' => ['fix', 'agent/copilot/step', 'Calls non-existent ServerTelemetryService methods.'],
        'js_function:hooks.php:executeLocalLMStudioCall' => ['retired', null, 'Browser LM Studio path; no callers since LM Studio runs server-side.'],
        'js_function:hooks.php:executeRewriteLMStudio' => ['retired', null, 'Browser LM Studio path; no callers.'],
        'js_function:hooks.php:executeSnapLMStudio' => ['retired', null, 'Browser LM Studio path; no callers.'],
        'js_function:hooks.php:saveResponseToBackend' => ['retired', null, 'Only called from executeLocalLMStudioCall.'],
        'js_function:hooks.php:buildPromptText' => ['retired', null, 'Only called from the retired LM Studio browser functions.'],
    ];
    $ajaxTargets = [
        'get_payload' => 'ticket/payload', 'get_open_payload' => 'ticket/payload',
        'analyze_ticket' => 'ticket/analyze', 'auto_analyze' => 'ticket/analyze', 'analyze_open_context' => 'ticket/analyze',
        'mobile_ticket_ai_analyze' => 'ticket/analyze', 'save_response' => 'relay/{id}/complete',
        'get_rewrite_payload' => 'reply/rewrite', 'rewrite_reply' => 'reply/rewrite', 'score_reply' => 'reply/score',
        'generate_summary' => 'ticket/summarize', 'generate_historical_context' => 'ticket/historical-context',
        'generate_canned_template' => 'canned/generate', 'analyze_single_insight' => 'insights/analyze',
        'trigger_cron_run' => 'insights/analyze', 'autopilot_test_run' => 'autopilot/draft',
        'run_tools_for_ticket' => 'tools/execute', 'run_tools_queue' => 'tools/execute', 'run_manual_tool' => 'tools/execute',
        'copilot_send_message' => 'agent/copilot/step', 'copilot_stream' => 'agent/copilot/step',
        'client_chat_message' => 'chat/reply', 'get_case_timeline' => 'timeline/interpret',
        'admin_test_firebase_push' => 'push/send', 'admin_save_firebase_config' => 'push/send',
    ];
    $ajaxFixes = [
        'admin_live_console_suggest_reply' => ['chat/suggest', 'suggestCoPilotReply calls non-existent generateText().'],
        'mobile_ai_suggest' => ['chat/suggest', 'Provider built without config and calls non-existent generateText().'],
        'fetch_openrouter_models' => ['providers/models', 'Calls non-existent fetchModelsFromApi with an encrypted key.'],
        'visitor_heartbeat' => [null, 'Proxied by sahdevcloud_clientarea but no ajax.php handler.'],
        'client_chat_feedback' => [null, 'Proxied by sahdevcloud_clientarea but no ajax.php handler.'],
    ];
    $cloudAuthorityTables = ['tblsahdevcli_prompt_templates', 'tblsahdevcli_prompt_presets', 'tblsahdevcli_personas', 'tblsahdevcli_intents',
        'tblsahdevcli_client_chat_prompts', 'tblsahdevcli_providers', 'tblsahdevcli_admin_providers'];

    $entry = function ($d, $target = null, $note = null) {
        $e = ['disposition' => $d, 'auto' => true];
        if ($target !== null) $e['target'] = $target;
        if ($note !== null) $e['note'] = $note;
        return $e;
    };

    if (isset($methodOverrides[$id])) return $entry(...$methodOverrides[$id]);

    switch ($cat) {
        case 'method':
            $class = explode('::', $name)[0];
            if (in_array($class, $cloudClasses, true)) return $entry('cloud', 'engine');
            if (isset($splitClasses[$class])) return $entry('split', $splitClasses[$class]);
            return $entry('connector');
        case 'file':
            $base = basename($name, '.php');
            if (in_array($base, $cloudClasses, true)) return $entry('cloud', 'engine');
            if (isset($splitClasses[$base])) return $entry('split', $splitClasses[$base]);
            return $entry('connector');
        case 'ajax_action':
            if (isset($ajaxFixes[$name])) return $entry('fix', $ajaxFixes[$name][0], $ajaxFixes[$name][1]);
            if (isset($ajaxTargets[$name])) return $entry('split', $ajaxTargets[$name]);
            return $entry('connector');
        case 'table':
            if (in_array($name, $cloudAuthorityTables, true)) return $entry('split', 'cloud CRUD', 'Cloud becomes the authority; local rows kept as rollback source.');
            return $entry('connector');
        case 'column':
            $table = explode('.', $name)[0];
            if (in_array($table, $cloudAuthorityTables, true)) return $entry('split', 'cloud CRUD');
            return $entry('connector');
        case 'prompt_key':
        case 'client_chat_prompt':
            return $entry('cloud', 'prompts');
        case 'copilot_tool':
            return $entry('split', 'agent/copilot/step', 'Schema on Cloud; execution stays local via SafeOpsService.');
        case 'diagnostic_tool':
            return $entry('cloud', 'tools/execute');
        case 'task_route':
            return $entry('cloud', 'routes');
        case 'cron_step':
            $class = explode('::', $name)[0];
            if (isset($splitClasses[$class])) return $entry('split', $splitClasses[$class]);
            return $entry('connector');
        case 'asset':
            if (strpos($name, 'knowledgebase/') === 0) return $entry('cloud', 'runbooks');
            if ($name === 'toolsapi-2hs-in-openapi.json') return $entry('cloud', 'tools/execute');
            return $entry('connector');
        default:
            return $entry('connector');
    }
}

function sahdev_parity_manifest_path(): string
{
    return sp_root() . '/docs/saas/parity-manifest.json';
}

function sahdev_parity_load_manifest(): array
{
    $path = sahdev_parity_manifest_path();
    if (!is_file($path)) return ['version' => 1, 'dispositions' => SP_DISPOSITIONS, 'items' => []];
    $data = json_decode((string) file_get_contents($path), true);
    return is_array($data) ? $data : ['version' => 1, 'dispositions' => SP_DISPOSITIONS, 'items' => []];
}

function sahdev_parity_category_counts(array $ids): array
{
    $counts = [];
    foreach ($ids as $id) {
        $cat = explode(':', $id, 2)[0];
        $counts[$cat] = ($counts[$cat] ?? 0) + 1;
    }
    ksort($counts);
    return $counts;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $mode = $argv[1] ?? '--stats';
    $inventory = sahdev_parity_inventory();
    if ($mode === '--sync') {
        $manifest = sahdev_parity_load_manifest();
        $items = $manifest['items'] ?? [];
        $added = 0;
        $removed = [];
        foreach ($inventory as $id => $meta) {
            if (!isset($items[$id])) { $items[$id] = sahdev_parity_default($id, $meta); $added++; }
        }
        foreach (array_keys($items) as $id) {
            if (!isset($inventory[$id])) { $removed[] = $id; unset($items[$id]); }
        }
        ksort($items);
        $manifest = [
            'version' => 1,
            'source_version' => (preg_match("/'version'\s*=>\s*'([^']+)'/", sp_read('sahdevcloud.php'), $vm) ? $vm[1] : 'unknown'),
            'dispositions' => SP_DISPOSITIONS,
            'items' => $items,
        ];
        if (!is_dir(dirname(sahdev_parity_manifest_path()))) mkdir(dirname(sahdev_parity_manifest_path()), 0775, true);
        file_put_contents(sahdev_parity_manifest_path(), json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        echo "Manifest synced: +{$added} added, -" . count($removed) . " removed, " . count($items) . " total.\n";
        foreach ($removed as $id) echo "  removed: {$id}\n";
        exit(0);
    }
    foreach (sahdev_parity_category_counts(array_keys($inventory)) as $cat => $n) {
        printf("%-20s %5d\n", $cat, $n);
    }
    printf("%-20s %5d\n", 'TOTAL', count($inventory));
}
