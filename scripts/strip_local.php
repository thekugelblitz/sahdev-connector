<?php
/**
 * One-time refactor tool used to turn the v6 module into the Cloud-only connector.
 *
 *   php scripts/strip_local.php <file> [--prune]
 *
 * For every `if (<cloud check>) { ... return ...; }` whose body ends in a return, keeps the body
 * unconditionally (de-indented) and deletes the local code after it up to the end of the enclosing
 * function. --prune then deletes private methods nothing references, repeating until none are left.
 * Prints what it did; the file is linted after writing and restored if the lint fails.
 */
$file = $argv[1] ?? '';
$prune = in_array('--prune', $argv, true);
$cloudIf = '/^(\s*)if \((?:(?:\$cloud = )?\$this->cloud\(\)|\$cloud)\) \{\s*$/';
$src = file_get_contents($file);
$orig = $src;
$nl = strpos($src, "\r\n") !== false ? "\r\n" : "\n";
$lines = explode("\n", str_replace("\r\n", "\n", $src));

/** [name, startLine, openBraceLine, endLine] (0-based) for every function. */
function functions(array $lines): array
{
    $tokens = token_get_all(implode("\n", $lines));
    $out = []; $depth = 0; $stack = []; $pendingName = null; $pendingLine = 0; $line = 1;
    foreach ($tokens as $i => $t) {
        if (is_array($t)) {
            $line = $t[2] + substr_count($t[1], "\n");
            if ($t[0] === T_FUNCTION) {
                for ($j = $i + 1; isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE; $j++);
                if (isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) { $pendingName = $tokens[$j][1]; $pendingLine = $t[2]; }
            }
            if (in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) { $depth++; $stack[] = null; }
            continue;
        }
        if ($t === ';' && $pendingName !== null && !$stack) { $pendingName = null; }
        if ($t === '{') {
            $depth++;
            $stack[] = $pendingName !== null ? [$pendingName, $pendingLine - 1, $line - 1] : null;
            $pendingName = null;
        } elseif ($t === '}') {
            $depth--;
            $open = array_pop($stack);
            if ($open) { $out[] = [$open[0], $open[1], $open[2], $line - 1]; }
        }
    }
    return $out;
}

function blockEnd(array $lines, int $openLine): int
{
    $depth = 0;
    for ($i = $openLine; $i < count($lines); $i++) {
        $code = preg_replace('/(["\'])(?:\\\\.|(?!\1).)*\1|\/\/.*$|#.*$/', '', $lines[$i]);
        $depth += substr_count($code, '{') - substr_count($code, '}');
        if ($depth === 0) return $i;
    }
    throw new RuntimeException("Unbalanced block from line " . ($openLine + 1));
}

$changed = [];
for ($guard = 0; $guard < 200; $guard++) {
    $done = false;
    foreach (functions($lines) as [$fn, $start, $open, $end]) {
        for ($i = $open + 1; $i < $end; $i++) {
            if (!preg_match($cloudIf, $lines[$i], $m)) continue;
            $close = blockEnd($lines, $i);
            $body = array_slice($lines, $i + 1, $close - $i - 1);
            $last = trim((string) end($body));
            $hasReturn = false;
            foreach (array_reverse($body) as $b) { if (trim($b) === '' ) continue; $hasReturn = (bool) preg_match('/^return\b|;\s*$/', trim($b)) && preg_match('/\breturn\b/', implode("\n", $body)); break; }
            if (!$hasReturn) continue;
            $indent = $m[1];
            // `if ($cloud)`: the caller already holds the provider (make that line ::required()).
            if (strpos($lines[$i], '$this->cloud()') === false) {
                $assign = [];
            } else {
                $assign = strpos($lines[$i], '$cloud =') !== false ? [$indent . '$cloud = $this->cloud();'] : [$indent . '$this->cloud();'];
            }
            $body = array_map(function ($l) { return preg_replace('/^    /', '', $l); }, $body);
            array_splice($lines, $i, $end - $i, array_merge($assign, $body));
            $changed[] = "{$fn}: kept the Cloud path, removed " . ($end - $close - 1) . ' local lines';
            $done = true;
            break 2;
        }
    }
    if (!$done) break;
}

$pruned = [];
if ($prune) {
    for ($guard = 0; $guard < 100; $guard++) {
        $text = implode("\n", $lines);
        $removed = false;
        foreach (array_reverse(functions($lines)) as [$fn, $start, $open, $end]) {
            if (!preg_match('/\bprivate\s+(static\s+)?function\s+' . $fn . '\s*\(/', $lines[$start])) continue;
            $refs = preg_match_all('/(->|::)' . $fn . '\s*\(|[\'"]' . $fn . '[\'"]/', $text);
            if ($refs > 0) continue;
            // Take the doc comment above with it.
            $from = $start;
            while ($from > 0 && preg_match('/^\s*(\*|\/\*\*|\*\/)/', $lines[$from - 1])) $from--;
            if ($from > 0 && trim($lines[$from - 1]) === '') $from--;
            array_splice($lines, $from, $end - $from + 1);
            $pruned[] = $fn;
            $removed = true;
            break;
        }
        if (!$removed) break;
    }
}

$out = str_replace("\n", $nl, implode("\n", $lines));
file_put_contents($file, $out);
exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $lint, $code);
if ($code !== 0) {
    file_put_contents($file, $orig);
    fwrite(STDERR, "Lint failed, file restored:\n" . implode("\n", $lint) . "\n");
    exit(1);
}
echo implode("\n", $changed) . ($changed ? "\n" : '');
echo $pruned ? 'pruned unused private methods: ' . implode(', ', $pruned) . "\n" : '';
echo 'lines: ' . substr_count($orig, "\n") . ' -> ' . substr_count($out, "\n") . "\n";
