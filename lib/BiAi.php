<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Business reports (6.10.26): the three places where AI writes text. Sums, lists and amounts never come from AI.
 *
 *  - the morning brief: a few sentences over facts this WHMCS worked out (BiBrief),
 *  - leaving reasons: one category per cancellation request the word rules could not place (BiClientReports),
 *  - a message draft for one finding of "Clients to act on". Nothing is sent: staff copy it.
 *
 * Every call goes to Sahdev Cloud (task "business", the model chosen there) and is charged like every AI call.
 * Unless Settings allow it, client names, email addresses and domains are swapped for tokens ("Client 1") before
 * text leaves WHMCS and put back in the answer. A sentence with a number that is not in the facts is dropped.
 */
final class BiAi
{
    /** Seconds one call may take: a page's Refresh waits for it. */
    const TIMEOUT = 20;
    /** Cancellation requests sorted per call. */
    const BATCH = 20;

    /** The add-on is on, AI is on in Settings, and this WHMCS is connected to Sahdev Cloud. */
    public static function enabled(): bool
    {
        return Bi::unlocked() && Bi::settings()['ai'] === 1 && self::cloud() !== null;
    }

    private static function cloud()
    {
        try {
            return Cloud\CloudProvider::current();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * One call to Sahdev Cloud's business AI for a caller that has checked enabled() (6.10.30: Ask).
     *
     * @throws \Throwable when Cloud or the model gave no usable answer
     */
    public static function call(string $kind, array $body, int $timeout): array
    {
        return self::cloud()->business($kind, $body, $timeout);
    }

    // ── Morning brief ────────────────────────────────────────────────────────────────────────

    /**
     * Sentences for the brief, or none when AI is off, fails or says nothing usable.
     *
     * @param string[] $facts  what this WHMCS worked out, one plain sentence each
     * @param int[] $clientIds clients named in the facts
     * @return array{lines:string[],model:string}
     */
    public static function brief(string $day, array $facts, array $clientIds): array
    {
        $none = ['lines' => [], 'model' => ''];
        if (!$facts || !self::enabled()) {
            return $none;
        }
        $mask = self::masking($clientIds);
        $sent = [];
        foreach (array_slice($facts, 0, 40) as $fact) {
            $sent[] = mb_substr($mask['hide']((string) $fact), 0, 300);
        }
        try {
            $answer = self::cloud()->business('brief', ['day' => $day, 'language' => 'English', 'facts' => $sent], self::TIMEOUT);
        } catch (\Throwable $e) {
            ModuleLogger::warning('Bi.ai', 'brief: ' . $e->getMessage(), null);

            return $none;
        }
        $lines = [];
        foreach ((array) ($answer['lines'] ?? []) as $line) {
            $line = trim((string) $line);
            // A line that is the frame of a JSON answer ('"lines": [') is not a sentence.
            if ($line !== '' && !preg_match('/^[\[\]{}"]|[\[{]$/', $line) && !self::unknownNumbers($line, $sent)) {
                $lines[] = mb_substr($mask['show']($line), 0, 400);
            }
        }

        return ['lines' => array_slice($lines, 0, 5), 'model' => (string) ($answer['model'] ?? '')];
    }

    // ── Leaving reasons ──────────────────────────────────────────────────────────────────────

    /** Sorts the next cancellation requests the word rules could not place. Returns how many were sorted. */
    public static function sortReasons(): int
    {
        if (!self::enabled()) {
            return 0;
        }
        $list = BiClientReports::unsorted(self::BATCH);
        if (!$list) {
            return 0;
        }
        $mask = self::masking(array_map(function ($r) { return $r['client_id']; }, $list));
        $items = [];
        foreach ($list as $r) {
            $items[] = ['id' => 'c' . $r['id'], 'text' => mb_substr($mask['hide']($r['text']), 0, 1200)];
        }
        try {
            $answer = self::cloud()->business('reasons', ['items' => $items], self::TIMEOUT);
        } catch (\Throwable $e) {
            ModuleLogger::warning('Bi.ai', 'reasons: ' . $e->getMessage(), null);

            return 0;
        }
        // A request AI did not answer is kept as "other", so it is not sent again every night.
        $keep = [];
        foreach ($list as $r) {
            $keep[$r['id']] = 'other';
        }
        foreach ((array) ($answer['items'] ?? []) as $item) {
            $id = (int) substr((string) ($item['id'] ?? ''), 1);
            if (isset($keep[$id])) {
                $keep[$id] = (string) ($item['category'] ?? 'other');
            }
        }
        BiClientReports::keep($keep);

        return count($keep);
    }

    // ── Message draft ────────────────────────────────────────────────────────────────────────

    /** A message staff can copy for one finding of "Clients to act on" (contract op "draft"). Nothing is sent or saved. */
    public static function draft(int $findingId): array
    {
        $row = BiFindings::row($findingId);
        $purpose = $row ? (BiFindings::DRAFTS[(string) $row->kind] ?? null) : null;
        if ($purpose === null || (int) $row->client_id < 1 || $row->state === 'cleared') {
            return ['status' => 'error', 'code' => 'bad_request', 'message' => 'No message can be drafted for this.'];
        }
        if (!self::enabled()) {
            return ['status' => 'error', 'code' => 'ai_unavailable', 'message' => Bi::settings()['ai'] === 1
                ? 'This WHMCS is not connected to Sahdev Cloud, so no message can be drafted.'
                : 'AI text is switched off in the Business settings.'];
        }
        $client = (int) $row->client_id;
        $mask = self::masking([$client]);
        $data = json_decode((string) $row->data, true) ?: [];
        $facts = ['What this is about: ' . (BiFindings::KINDS[(string) $row->kind][1] ?? '')];
        if ($purpose !== 'risk') {
            // The risk score is ours to read, not something to tell the client.
            $facts[] = 'Item: ' . (string) $row->subject;
        }
        if ((string) $row->per !== '' && $purpose !== 'risk') {
            $facts[] = ($purpose === 'renewal' ? 'Renewal amount: ' : 'Amount a month: ') . Bi::money((float) $row->amount, (int) $row->currency_id);
        }
        foreach ((array) ($data['reasons'] ?? []) as $reason) {
            $reason = trim(preg_replace('/\s*\(\d+ points\)$/', '', (string) $reason));
            if ($reason !== '' && !preg_match('/at-risk list|^Before you write|^Risk \d/', $reason)) {
                $facts[] = $reason;
            }
        }
        $company = '';
        try {
            $company = trim((string) Capsule::table('tblconfiguration')->where('setting', 'CompanyName')->value('value'));
        } catch (\Throwable $e) {
            // No company name: the draft is signed without one.
        }
        if ($company !== '') {
            $facts[] = 'The message is from: ' . $company;
        }
        $sent = [];
        foreach (array_slice($facts, 0, 20) as $fact) {
            $sent[] = mb_substr($mask['hide']($fact), 0, 300);
        }
        try {
            $answer = self::cloud()->business('draft', ['purpose' => $purpose, 'client' => $mask['token']($client), 'facts' => $sent, 'language' => 'English'], self::TIMEOUT + 20);
        } catch (\Throwable $e) {
            ModuleLogger::warning('Bi.ai', 'draft: ' . $e->getMessage(), null);

            return ['status' => 'error', 'code' => 'ai_unavailable', 'message' => $e->getMessage() !== '' ? $e->getMessage() : 'The message could not be drafted just now.'];
        }
        $body = trim((string) ($answer['body'] ?? ''));
        if ($body === '') {
            return ['status' => 'error', 'code' => 'ai_unavailable', 'message' => 'The message could not be drafted just now. Try again.'];
        }
        $draft = [
            'subject' => mb_substr($mask['show'](trim((string) ($answer['subject'] ?? ''))), 0, 200),
            'body' => mb_substr($mask['show']($body), 0, 2000),
            'model' => (string) ($answer['model'] ?? ''),
        ];
        // The client token ("Client 1") carries a number of its own.
        $unknown = self::unknownNumbers($body, array_merge($sent, [$mask['token']($client)]));
        if ($unknown) {
            $draft['note'] = 'Check before you send: the draft mentions ' . implode(', ', array_slice($unknown, 0, 4)) . ', which is not in your numbers.';
        }

        return ['status' => 'success', 'v' => 1, 'draft' => $draft];
    }

    /**
     * 6.10.29: a message for a report's own "draft" action. Today that is the price notice of the price rise plan.
     * It is one text for every client, so the client is named with WHMCS's own merge field.
     */
    public static function draftReport(string $report, array $params): array
    {
        $facts = $report === 'pricing' ? BiPricing::noticeFacts($params) : null;
        if ($facts === null) {
            return ['status' => 'error', 'code' => 'bad_request', 'message' => 'No message can be drafted for this.'];
        }
        if (!self::enabled()) {
            return ['status' => 'error', 'code' => 'ai_unavailable', 'message' => Bi::settings()['ai'] === 1
                ? 'This WHMCS is not connected to Sahdev Cloud, so no message can be drafted.'
                : 'AI text is switched off in the Business settings.'];
        }
        try {
            $company = trim((string) Capsule::table('tblconfiguration')->where('setting', 'CompanyName')->value('value'));
            if ($company !== '') {
                $facts[] = 'The message is from: ' . mb_substr($company, 0, 200);
            }
        } catch (\Throwable $e) {
            // No company name: the notice is signed without one.
        }
        $token = 'Client 1';
        try {
            $answer = self::cloud()->business('draft', ['purpose' => 'price', 'client' => $token, 'facts' => $facts, 'language' => 'English'], self::TIMEOUT + 20);
        } catch (\Throwable $e) {
            ModuleLogger::warning('Bi.ai', 'draft: ' . $e->getMessage(), null);

            return ['status' => 'error', 'code' => 'ai_unavailable', 'message' => $e->getMessage() !== '' ? $e->getMessage() : 'The message could not be drafted just now.'];
        }
        $body = trim((string) ($answer['body'] ?? ''));
        if ($body === '') {
            return ['status' => 'error', 'code' => 'ai_unavailable', 'message' => 'The message could not be drafted just now. Try again.'];
        }
        $name = function (string $text) use ($token) { return str_replace($token, '{$client_name}', $text); };
        $draft = [
            'subject' => mb_substr($name(trim((string) ($answer['subject'] ?? ''))), 0, 200),
            'body' => mb_substr($name($body), 0, 2000),
            'model' => (string) ($answer['model'] ?? ''),
            'hint' => '{$client_name} is filled in by WHMCS when you send this as a mass mail. Nothing is sent from here.',
        ];
        $unknown = self::unknownNumbers($body, array_merge($facts, [$token]));
        if ($unknown) {
            $draft['note'] = 'Check before you send: the draft mentions ' . implode(', ', array_slice($unknown, 0, 4)) . ', which is not in your plan.';
        }

        return ['status' => 'success', 'v' => 1, 'draft' => $draft];
    }

    // ── Guards ───────────────────────────────────────────────────────────────────────────────

    /**
     * Numbers in $text that are in none of the $facts ("1,200.50" and "1200.5" are the same number).
     *
     * @return string[] as written in the text
     */
    public static function unknownNumbers(string $text, array $facts): array
    {
        $known = [];
        foreach ($facts as $fact) {
            foreach (self::numbers((string) $fact) as $n) {
                $known[$n[1]] = true;
            }
        }
        $out = [];
        foreach (self::numbers($text) as $n) {
            if (!isset($known[$n[1]])) {
                $out[] = $n[0];
            }
        }

        return array_values(array_unique($out));
    }

    /** @return array<int, array{0:string,1:string}> each number as written, and in one plain form */
    private static function numbers(string $text): array
    {
        $out = [];
        if (preg_match_all('/\d[\d,]*(?:\.\d+)?/', $text, $m)) {
            foreach ($m[0] as $raw) {
                $raw = rtrim($raw, ',');
                $out[] = [$raw, (string) (float) str_replace(',', '', $raw)];
            }
        }

        return $out;
    }

    /**
     * Swaps the names, email addresses and domains of these clients (and any other domain or address in the
     * text) for tokens, and back. With "AI may see client names" on, text passes unchanged.
     *
     * @return array{hide:callable,show:callable,token:callable}
     */
    public static function masking(array $clientIds): array
    {
        $open = Bi::settings()['ai_names'] === 1;
        $names = BiReports::clientNames($clientIds);
        $needles = [];
        $back = [];
        $tokenOf = [];
        $n = 0;
        $parts = 0;
        if (!$open && $names) {
            foreach (Capsule::table('tblclients')->whereIn('id', array_keys($names))->orderBy('id')->get(['id', 'firstname', 'lastname', 'companyname']) as $c) {
                $token = 'Client ' . (++$n);
                $tokenOf[(int) $c->id] = $token;
                // As the reports show them: WHMCS keeps names HTML-escaped. The stored form is hidden too (below).
                $stored = trim((string) $c->companyname);
                foreach (['firstname', 'lastname', 'companyname'] as $field) {
                    $c->{$field} = html_entity_decode((string) $c->{$field}, ENT_QUOTES, 'UTF-8');
                }
                $back[$token] = $names[(int) $c->id];
                $full = trim($c->firstname . ' ' . $c->lastname);
                foreach ([trim((string) $c->companyname), $full] as $whole) {
                    if ($whole === $names[(int) $c->id]) {
                        $needles[$whole] = $token;
                    } elseif (mb_strlen($whole) >= 3 && !isset($needles[$whole])) {
                        // A company's contact person: named apart, so the name comes back as it was written.
                        $needles[$whole] = 'Name ' . (++$parts);
                        $back[$needles[$whole]] = $whole;
                    }
                }
                // A first or last name alone ("Regards, Asha") gets a token of its own, so it comes back as it was
                // written. Only when long enough not to be an everyday word.
                if ($stored !== trim((string) $c->companyname) && isset($needles[trim((string) $c->companyname)]) && !isset($needles[$stored])) {
                    $needles[$stored] = $needles[trim((string) $c->companyname)];
                }
                foreach ([trim((string) $c->firstname), trim((string) $c->lastname)] as $part) {
                    if (mb_strlen($part) >= 4 && !isset($needles[$part])) {
                        $needles[$part] = 'Name ' . (++$parts);
                        $back[$needles[$part]] = $part;
                    }
                }
            }
            uksort($needles, function ($a, $b) { return mb_strlen($b) <=> mb_strlen($a); });
        }
        $other = 0;
        $hide = function (string $text) use ($open, $needles, &$back, &$other): string {
            if ($open) {
                return $text;
            }
            $swap = function ($m) use (&$back, &$other) {
                $found = array_search($m[0], $back, true);
                if ($found !== false) {
                    return $found;
                }
                $token = (strpos($m[0], '@') !== false ? 'Address ' : 'Domain ') . (++$other);
                $back[$token] = $m[0];

                return $token;
            };
            // Addresses and domains first: a name inside one ("asha@asha-example.com") must not be cut out of it.
            $text = (string) preg_replace_callback('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $swap, $text);

            $text = (string) preg_replace_callback('/(?<![\p{L}\p{N}@.-])(?:[A-Za-z0-9-]+\.)+[A-Za-z]{2,}(?![\p{L}\p{N}])/u', $swap, $text);
            foreach ($needles as $needle => $token) {
                $text = (string) preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($needle, '/') . '(?![\p{L}\p{N}])/iu', $token, $text);
            }

            return $text;
        };
        // strtr tries the longest token first, so "Client 10" is never read as "Client 1" and a "0".
        $show = function (string $text) use (&$back): string {
            return $back ? strtr($text, $back) : $text;
        };
        $token = function (int $clientId) use ($open, $names, $tokenOf): string {
            return $open ? ($names[$clientId] ?? 'the client') : ($tokenOf[$clientId] ?? 'the client');
        };

        return ['hide' => $hide, 'show' => $show, 'token' => $token];
    }
}
