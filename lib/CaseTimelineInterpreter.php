<?php
namespace Sahdev\Lib;

/** Extractive presentation only. Does not infer that a promised action was performed. */
class CaseTimelineInterpreter
{
    public static function message(string $raw, bool $staff, bool $opening = false): array
    {
        return self::messageText(self::plainText($raw), $staff, $opening);
    }

    /** The first 12000 characters of a WHMCS message as plain text (Cloud mode redacts this before sending it). */
    public static function plainText(string $raw): string
    {
        $text = preg_replace('~<(?:br\s*/?|/p|/div|/li)>~i', "\n", mb_substr($raw, 0, 12000));
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return str_replace(["\r\n", "\r", "\xc2\xa0"], ["\n", "\n", ' '], $text);
    }

    public static function messageText(string $text, bool $staff, bool $opening = false): array
    {
        // Cut only recognizable signature/quoted-history boundaries, not ordinary separators.
        $text = preg_split('/^\s*(?:best regards[!,]?|kind regards[!,]?|regards[!,]?|warm regards[!,]?|sincerely[!,]?|sent from my .+|on .{5,160} wrote:|[-_]{3,}\s*original message\s*[-_]*|our chatgpt support assistant:).*$/mi', $text, 2)[0];
        $lines = array_filter(explode("\n", $text), static function ($line) {
            return !preg_match('/^\s*(?:>.*|\\\\?[-_]{3,}|(?:hi|hello|dear)(?:\s+[\p{L} .-]{1,60})?[,!]?)\s*$/iu', $line);
        });
        $text = CaseTimeline::clean(trim(implode("\n", $lines)));
        $sentences = preg_split('/(?<=[.!?])\s+(?=[A-Z])|\n+/', $text, -1, PREG_SPLIT_NO_EMPTY);
        $ranked = [];
        foreach ($sentences as $index => $sentence) {
            $sentence = trim($sentence);
            if (preg_match('/^(?:thank you for (?:your patience|contacting|reaching)|kindly wait|we (?:will|shall) update you|please (?:bear with|wait))/i', $sentence)) continue;
            $score = preg_match('/\b(request|withdrawal|escalat\w*|revalidat\w*|validat\w*|offer|bonus|prefer|choose|let us know|error|fail\w*|not working|unable|resolved|refund|credit|balance|pending|check\w*|need|confirm\w*)\b/i', $sentence) ? 3 : 1;
            if(preg_match('/\b(?:prefer|choose|let us know|please (?:share|provide|send))\b/i',$sentence))$score=6;
            elseif(preg_match('/\b(?:bonus|offer|revalidat\w*|pending|escalat\w*)\b/i',$sentence))$score=5;
            $ranked[] = ['index'=>$index, 'score'=>$score, 'text'=>mb_strimwidth($sentence, 0, 300, '…')];
        }
        usort($ranked, static function ($a, $b) { return ($b['score'] <=> $a['score']) ?: ($a['index'] <=> $b['index']); });
        $ranked = array_slice($ranked, 0, 3);
        usort($ranked, static function ($a, $b) { return $a['index'] <=> $b['index']; });
        $highlights = array_column($ranked, 'text');
        $title = $opening ? 'Request opened' : ($staff ? 'Staff update' : 'Client update');
        if (!$opening) {
            if (preg_match('/\b(?:prefer|choose|let us know if|would you like)\b/i', $text)) $title = 'Options & next steps';
            elseif (preg_match('/\bescalat\w*\b/i', $text)) $title = 'Escalation update';
            elseif (preg_match('/\b(?:revalidat\w*|validat\w*|reviewing|investigat\w*)\b/i', $text)) $title = 'Review update';
            elseif (preg_match('/\b(?:please (?:share|provide|send)|could you|may I know)\b/i', $text)) $title = 'Information requested';
        }
        return ['title'=>$title, 'highlights'=>$highlights, 'summary'=>implode("\n", $highlights) ?: ($staff?'Staff reply recorded':'Client reply received'), 'excerpt'=>$text, 'basis'=>'Selected source excerpts; not independent verification'];
    }

    /** Display-only decoration; read() output stays unchanged for AI context. */
    public static function decorate(array $data): array
    {
        foreach ($data['events'] as &$e) {
            if (($e['kind'] ?? '') === 'tool') $e['title'] = self::toolTitle((string)($e['title'] ?? ''));
            $e['badge'] = self::badge((string)($e['kind'] ?? ''), (string)($e['status'] ?? ''));
        }
        unset($e);
        $data['state'] = !empty($data['enabled']) ? self::state($data['context'] ?? [], $data['events'] ?? []) : [];
        return $data;
    }

    /** Readable title for stored tool presentations, e.g. "dns lookup · Diagnostic observation" => "DNS lookup". */
    public static function toolTitle(string $title): string
    {
        $title = trim(preg_replace('/\s*·\s*(?:Diagnostic observation|Check unavailable)$/', '', $title));
        if ($title === '' || in_array($title, ['Diagnostic observation', 'Check unavailable'], true)) return 'Diagnostic check';
        $title = preg_replace_callback('/\b(dns|http|https|ssl|tls|mx|ip|ipv4|ipv6|smtp|imap|pop3|ftp|ns|spf|dkim|dmarc|ptr|cpu|php|whois|rbl)\b/i', static function ($m) { return strtoupper($m[1]); }, $title);
        return mb_strtoupper(mb_substr($title, 0, 1)) . mb_substr($title, 1);
    }

    /** Status badge: tone is one of ok, warn, bad, info, neutral, unknown. */
    public static function badge(string $kind, string $status): array
    {
        $s = strtolower(trim($status));
        if ($kind === 'tool') {
            if (in_array($s, ['observed', 'ok', 'success', 'passed'], true)) return ['tone'=>'ok', 'label'=>'Observed'];
            if (in_array($s, ['failed', 'error', 'unavailable', 'timeout'], true)) return ['tone'=>'bad', 'label'=>'Check failed'];
            return ['tone'=>'unknown', 'label'=>$s === '' || $s === 'unknown' ? 'Unknown' : ucfirst($s)];
        }
        if ($kind === 'status') return ['tone'=>'info', 'label'=>'Changed'];
        if ($kind === 'incident') return ['tone'=>'warn', 'label'=>'Incident · '.($s === '' ? 'active' : $s)];
        return ['tone'=>'neutral', 'label'=>$kind === 'staff' ? 'Staff report' : 'Client report'];
    }

    /** Current-state items: recorded configuration and latest dated observations, each with a tone and time. */
    public static function state(array $context, array $events): array
    {
        $at = (string)($context['read_at'] ?? '');
        $items = [];
        if (isset($context['status'])) {
            $tone = ['closed'=>'neutral', 'answered'=>'ok', 'open'=>'warn', 'customer-reply'=>'warn'][strtolower((string)$context['status'])] ?? 'info';
            $items[] = ['key'=>'ticket', 'label'=>'Ticket', 'value'=>trim($context['status'].' · '.($context['priority'] ?? ''), ' ·'), 'tone'=>$tone, 'at'=>$at, 'note'=>'WHMCS record'];
        }
        if (!empty($context['hosting'])) {
            $h = $context['hosting'];
            $tone = ['active'=>'ok', 'pending'=>'warn', 'suspended'=>'bad', 'terminated'=>'bad', 'cancelled'=>'bad', 'fraud'=>'bad'][strtolower((string)($h['status'] ?? ''))] ?? 'unknown';
            $items[] = ['key'=>'service', 'label'=>'Service', 'value'=>trim(($h['domain'] ?? '').' · '.($h['status'] ?? 'Unknown'), ' ·'), 'tone'=>$tone, 'at'=>$at, 'note'=>'WHMCS record, not live availability'];
        }
        if (!empty($context['domain'])) {
            $d = $context['domain'];
            $status = strtolower((string)($d['status'] ?? ''));
            $expiry = (string)($d['expirydate'] ?? '');
            $ts = ($expiry !== '' && strpos($expiry, '0000') !== 0) ? strtotime($expiry) : false;
            $tone = $status === 'active' ? 'ok' : (in_array($status, ['pending', 'pending transfer', 'grace', 'redemption'], true) ? 'warn' : ($status === '' ? 'unknown' : 'bad'));
            $note = 'WHMCS record';
            if ($ts !== false && $ts < time()) { $tone = 'bad'; $note = 'Expiry date has passed'; }
            elseif ($ts !== false && $ts < time() + 30 * 86400 && $tone === 'ok') { $tone = 'warn'; $note = 'Expires within 30 days'; }
            $items[] = ['key'=>'domain', 'label'=>'Domain registration', 'value'=>trim(($d['domain'] ?? '').' · '.($d['status'] ?? 'Unknown').($ts !== false ? ' · expires '.date('Y-m-d', $ts) : ''), ' ·'), 'tone'=>$tone, 'at'=>$at, 'note'=>$note];
        }
        if (!empty($context['server_health'])) {
            $s = $context['server_health'];
            $polled = strtotime((string)($s['last_polled_at'] ?? '')) ?: 0;
            $value = $s['reachable'] ? 'Reachable' : 'Unreachable';
            if (($s['load'] ?? '') !== '') $value .= ' · load '.$s['load'];
            if (!empty($s['outages'])) $value .= ' · '.count($s['outages']).' flagged outage(s)';
            $tone = !$s['reachable'] ? 'bad' : (!empty($s['outages']) || !empty($s['warnings']) ? 'warn' : 'ok');
            $note = $polled && $polled < time() - 3600 ? 'Stale telemetry: older than 1 hour' : 'Cached Sahdev telemetry';
            $items[] = ['key'=>'server_health', 'label'=>'Server health', 'value'=>$value, 'tone'=>$tone, 'at'=>(string)($s['last_polled_at'] ?? ''), 'note'=>$note, 'details'=>array_merge($s['outages'] ?? [], $s['warnings'] ?? [], ($s['error'] ?? '') !== '' ? [$s['error']] : []), 'stale'=>$polled && $polled < time() - 3600];
        }
        foreach ($context['incidents'] ?? [] as $i) {
            $items[] = ['key'=>'incident', 'label'=>'Active incident', 'value'=>trim($i['number'].' · '.$i['title']), 'tone'=>strtolower((string)$i['severity']) === 'critical' ? 'bad' : 'warn', 'at'=>$i['detected_at'], 'note'=>$i['status'].' · '.$i['tickets'].' tickets affected'];
        }
        $latest = [];
        foreach ($events as $e) if (($e['kind'] ?? '') === 'tool') { $k = $e['title'] ?? 'Diagnostic check'; unset($latest[$k]); $latest[$k] = $e; }
        foreach (array_slice(array_reverse($latest, true), 0, 4, true) as $title => $e) {
            $badge = $e['badge'] ?? self::badge('tool', (string)($e['status'] ?? ''));
            $items[] = ['key'=>'check', 'label'=>$title, 'value'=>(string)(($e['highlights'][0] ?? '') ?: ($e['summary'] ?? '')), 'tone'=>$badge['tone'], 'at'=>(string)($e['at'] ?? ''), 'note'=>'Latest check · '.$badge['label']];
        }
        if (!empty($context['related_tickets'])) {
            $items[] = ['key'=>'related', 'label'=>'Other open tickets', 'value'=>count($context['related_tickets']).' for this client', 'tone'=>'info', 'at'=>$at, 'note'=>'Subjects and status only'];
        }
        foreach ($items as &$item) $item['value'] = mb_strimwidth((string)$item['value'], 0, 240, '…');
        unset($item);
        return $items;
    }

    public static function tool(string $summary, string $status): array
    {
        $data = json_decode($summary, true);
        $title = in_array($status, ['failed','error','unavailable'], true) ? 'Check unavailable' : 'Diagnostic observation';
        if (!is_array($data)) {
            $readable = preg_match('/^\s*[\[{]/',$summary) ? 'Stored structured output is incomplete. Inspect the original evidence in Tools before interpreting this check.' : CaseTimeline::clean($summary);
            return ['title'=>$title, 'highlights'=>[$readable], 'summary'=>$readable];
        }
        $facts = [];
        $walk = static function ($value, $prefix = '', $depth = 0) use (&$walk, &$facts) {
            if ($depth > 4 || count($facts) >= 6) return;
            if (is_array($value)) { foreach ($value as $key=>$v) $walk($v, trim($prefix.' '.(is_numeric($key)?'':str_replace('_',' ', $key))), $depth+1); }
            elseif ($value !== null && $value !== '') $facts[] = mb_strimwidth(CaseTimeline::clean(($prefix?$prefix.': ':'').(is_bool($value)?($value?'yes':'no'):(string)$value)),0,300,'…');
        };
        $walk($data['facts'] ?? []);
        if (!empty($data['target']) && is_scalar($data['target'])) array_unshift($facts, 'Target: '.mb_strimwidth(CaseTimeline::clean((string)$data['target']),0,200,'…'));
        return ['title'=>!empty($data['tool'])&&is_scalar($data['tool'])?str_replace(['toolsapi_','_'],['',' '],mb_strimwidth(CaseTimeline::clean((string)$data['tool']),0,100,'…')).' · '.$title:$title, 'highlights'=>$facts ?: [$title], 'summary'=>implode("\n", $facts) ?: $title];
    }
}
