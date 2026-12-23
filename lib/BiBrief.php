<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Business reports (6.10.26): the morning brief.
 *
 * The first run of each day works out a short list of facts (all in the main currency) and keeps it. With AI on,
 * BiAi turns the facts into a few sentences; without it the facts are the brief. The report "Today" shows what
 * was kept, and the brief can be emailed once a day to the admins who get WHMCS's system emails.
 */
final class BiBrief
{
    /** AI writes the sentences at most this often a day (a Refresh with new numbers asks again). */
    const AI_PER_DAY = 4;

    /** Test seam: callable(string $subject, string $html): bool, used instead of WHMCS's SendAdminEmail. */
    public static $mailer = null;

    /** Works out today's brief, keeps it and returns it. */
    public static function build(): array
    {
        $view = Bi::view([]);
        $today = $view['today'];
        $base = $view['currency'];
        $money = function (float $amount) use ($base) { return Bi::money($amount, $base); };
        $ago = function (int $days) use ($today) { return date('Y-m-d', strtotime($today . ' -' . $days . ' days')); };
        $facts = [];
        $tiles = [];
        $clients = [];

        $span = BiRevenue::span($view);
        if ($span !== null) {
            $now = BiRevenue::total($view, BiRevenue::snap($span[1])['mrr'], $span[1]);
            $fact = 'Recurring revenue is ' . $money($now) . ' a month';
            if ($span[0] < $span[1]) {
                $was = BiRevenue::total($view, BiRevenue::snap($span[0])['mrr'], $span[0]);
                $delta = BiReports::delta($now, $was, true, '');
                if ($delta !== null && $delta['dir'] !== 'flat') {
                    $fact .= ', ' . ($delta['dir'] === 'up' ? 'up ' : 'down ') . ltrim($delta['d'], '+-') . ' since ' . BiReports::day($span[0]);
                }
            }
            $facts[] = $fact . '.';
            $tiles[] = ['key' => 'mrr', 'label' => 'Recurring revenue', 'amount' => round($now, 2), 'sub' => 'a month'];
        }

        $in = function (string $from, string $to) {
            return array_sum(array_map(function ($c) { return $c['base']; }, BiRevenue::cash($from . ' 00:00:00', $to . ' 00:00:00')));
        };
        $week = $in($ago(7), $today);
        $before = $in($ago(14), $ago(7));
        $facts[] = 'Money in over the last 7 days: ' . $money($week) . '. The 7 days before: ' . $money($before) . '.';

        $overdue = BiRevenue::overdue($view);
        if ($overdue['count'] > 0) {
            $facts[] = number_format($overdue['count']) . ($overdue['count'] === 1 ? ' invoice is' : ' invoices are') . ' overdue, ' . $money($overdue['total']) . ' in all'
                . ($overdue['buckets'][3] > 0 ? '; ' . $money($overdue['buckets'][3]) . ' of it is more than 90 days late' : '') . '.';
        }

        $act = BiFindings::summary($base, 'money');
        if ($act['open'] > 0) {
            $facts[] = 'Money to act on: ' . number_format($act['open']) . ' open, worth ' . $act['monthly']['d'] . ' a month and ' . $act['once']['d'] . ' one time.';
        }
        $tiles[] = ['key' => 'act', 'label' => 'Money to act on', 'count' => $act['open'], 'sub' => $act['open'] > 0 ? $act['monthly']['d'] . ' a month' : 'nothing open'];
        $new = (int) Capsule::table(Bi::FINDINGS)->where('state', 'open')->where('first_seen', $today)->whereIn('grp', BiFindings::SCOPES['money'])->count();
        if ($new > 0 && $new < $act['open']) {
            $facts[] = number_format($new) . ' of them ' . ($new === 1 ? 'is' : 'are') . ' new today.';
        }

        $risk = Capsule::table(Bi::FINDINGS)->where('kind', 'risk_client')->where('state', 'open')->orderBy('amount_base', 'desc')->get(['client_id', 'amount_base', 'subject'])->all();
        $riskSum = array_sum(array_map(function ($r) { return (float) $r->amount_base; }, $risk));
        if ($risk) {
            $names = BiReports::clientNames([(int) $risk[0]->client_id]);
            $clients[] = (int) $risk[0]->client_id;
            $facts[] = count($risk) . (count($risk) === 1 ? ' client is' : ' clients are') . ' at risk of leaving. Together they pay ' . $money($riskSum) . ' a month.';
            $facts[] = 'The biggest client at risk is ' . ($names[(int) $risk[0]->client_id] ?? 'a client') . ', who pays ' . $money((float) $risk[0]->amount_base) . ' a month.';
        }
        $tiles[] = ['key' => 'risk', 'label' => 'Clients at risk', 'count' => count($risk), 'sub' => $risk ? $money($riskSum) . ' a month' : 'none listed', 'tone' => $risk ? 'warn' : ''];

        $soon = ['n' => 0, 'sum' => 0.0, 'late' => 0];
        $until = date('Y-m-d', strtotime($today . ' +7 days'));
        foreach (Capsule::table(Bi::FINDINGS)->where('kind', 'renew_due')->where('state', 'open')->get(['ukey', 'amount_base']) as $r) {
            $day = substr((string) $r->ukey, -10);
            if ($day < $today) {
                $soon['late']++;
            } elseif ($day <= $until) {
                $soon['n']++;
                $soon['sum'] += (float) $r->amount_base;
            }
        }
        if ($soon['n'] > 0) {
            $facts[] = number_format($soon['n']) . ($soon['n'] === 1 ? ' yearly renewal falls' : ' yearly renewals fall') . ' due in the next 7 days, ' . $money($soon['sum']) . ' in all.';
        }
        if ($soon['late'] > 0) {
            $facts[] = number_format($soon['late']) . ($soon['late'] === 1 ? ' yearly renewal is' : ' yearly renewals are') . ' overdue and not paid yet.';
        }
        $tiles[] = ['key' => 'renew', 'label' => 'Renewals in 7 days', 'amount' => round($soon['sum'], 2), 'sub' => $soon['n'] . ($soon['n'] === 1 ? ' yearly item' : ' yearly items')];

        if (BiClients::has('tblcancelrequests')) {
            $asked = (int) Capsule::table('tblcancelrequests')->where('date', '>=', $ago(1) . ' 00:00:00')->count();
            if ($asked > 0) {
                $facts[] = number_format($asked) . ($asked === 1 ? ' client asked' : ' clients asked') . ' to cancel a service since yesterday.';
            }
        }
        $moved = Capsule::table(Bi::MOVES)->where('day', '>', $ago(7))->whereIn('move', ['new', 'churn'])->groupBy('move')->selectRaw('move, COUNT(DISTINCT client_id) AS n')->pluck('n', 'move')->all();
        if ((int) ($moved['new'] ?? 0) > 0 || (int) ($moved['churn'] ?? 0) > 0) {
            $facts[] = 'In the last 7 days: ' . (int) ($moved['new'] ?? 0) . ' new paying ' . ((int) ($moved['new'] ?? 0) === 1 ? 'client' : 'clients') . ', '
                . (int) ($moved['churn'] ?? 0) . ' lost.';
        }

        // The sentences are AI's, written once for a set of facts and at most a few times a day.
        $old = Bi::get('brief');
        $old = is_array($old) && ($old['day'] ?? '') === $today ? $old : ['lines' => [], 'model' => '', 'ai_calls' => 0, 'hash' => ''];
        $hash = md5(json_encode($facts));
        $brief = ['day' => $today, 'at' => date('Y-m-d H:i:s'), 'currency' => $base, 'facts' => $facts, 'tiles' => $tiles,
            'lines' => [], 'model' => '', 'ai_calls' => (int) ($old['ai_calls'] ?? 0), 'hash' => $hash];
        if ($hash === ($old['hash'] ?? '') && !empty($old['lines'])) {
            $brief['lines'] = $old['lines'];
            $brief['model'] = (string) ($old['model'] ?? '');
        } elseif ($brief['ai_calls'] < self::AI_PER_DAY && BiAi::enabled()) {
            $brief['ai_calls']++;
            $text = BiAi::brief($today, $facts, $clients);
            $brief['lines'] = $text['lines'];
            $brief['model'] = $text['model'];
        }
        Bi::set('brief', $brief);
        self::mail($brief);
        self::push($brief);

        return $brief;
    }

    /** The report "Today": what the last run kept. */
    public static function report(array $view, array $params): array
    {
        $brief = Bi::get('brief');
        if (!is_array($brief) || empty($brief['facts'])) {
            return ['notices' => [['tone' => 'info', 'text' => 'The first brief is written with tonight\'s run. Press Refresh to write it now.']]];
        }
        $currency = (int) ($brief['currency'] ?? Bi::baseId());
        $code = Bi::currencies()[$currency]['code'] ?? '';
        $tiles = [];
        foreach ((array) ($brief['tiles'] ?? []) as $t) {
            $value = isset($t['amount']) ? Bi::cell((float) $t['amount'], $currency) : ['d' => number_format((int) ($t['count'] ?? 0)), 'v' => (int) ($t['count'] ?? 0)];
            if (!empty($t['tone']) && (int) ($t['count'] ?? 0) > 0) {
                $value['tone'] = (string) $t['tone'];
            }
            $tiles[] = BiReports::tile((string) $t['key'], (string) $t['label'], $value, ['sub' => (string) ($t['sub'] ?? '')]);
        }
        $day = BiReports::day((string) $brief['day']);
        $sections = [];
        if (!empty($brief['lines'])) {
            $sections[] = BiReports::text('today', 'Today, ' . $day, (array) $brief['lines'],
                ['by' => 'Written by AI' . (!empty($brief['model']) ? ' (' . $brief['model'] . ')' : '') . ' from the numbers below. Every figure comes from your WHMCS.']);
            $sections[] = BiReports::text('facts', 'The numbers behind it', (array) $brief['facts']);
        } else {
            $sections[] = BiReports::text('facts', 'Today, ' . $day, (array) $brief['facts']);
        }
        $settings = Bi::settings();
        $sections[] = BiReports::text('how', 'How this is written', [
            'The first run of each day works out these numbers, all in ' . $code . ' at that day\'s exchange rates. The currency switch at the top does not change this page.',
            $settings['ai'] === 1
                ? 'AI only words the sentences at the top. A sentence with a figure that is not in the list is left out.'
                : 'AI is switched off in Settings, so the brief is the list of numbers.',
            $settings['brief_email'] === 1
                ? 'The brief is emailed once a day to the admins who get WHMCS\'s system emails.'
                : 'Settings can email this brief once a day to the admins who get WHMCS\'s system emails.',
        ]);
        $notices = [];
        if ((string) $brief['day'] < $view['today']) {
            $notices[] = ['tone' => 'warn', 'text' => 'This brief is from ' . $day . '. The next run writes a new one, or press Refresh.'];
        }

        return ['notices' => $notices, 'tiles' => $tiles, 'sections' => $sections];
    }

    /** Test seam: callable(int $adminId, string $title, string $body, array $data): int, used instead of Firebase. */
    public static $pusher = null;

    /**
     * 6.10.30: the brief as one notification a day in the staff app, to each admin who may see Business reports
     * and has the app paired. Off until Settings ask for it. The notification holds the first sentence only.
     */
    private static function push(array $brief): void
    {
        if (Bi::settings()['brief_push'] !== 1 || (string) Bi::get('brief_pushed', '') === $brief['day']) {
            return;
        }
        try {
            if (!self::$pusher) {
                if (!class_exists(__NAMESPACE__ . '\FirebasePushService') || !FirebasePushService::isConfigured() || empty(FirebasePushService::getSettings()['enabled'])) {
                    return;
                }
            }
            $first = (string) (((array) $brief['lines'])[0] ?? ((array) $brief['facts'])[0] ?? '');
            $title = 'Morning brief, ' . BiReports::day((string) $brief['day']);
            $data = ['event_type' => 'business_brief', 'day' => (string) $brief['day'], 'link' => 'addonmodules.php?module=sahdevcloud&action=business'];
            $admins = Capsule::table('tblsahdevcli_mobile_fcm_tokens')->where('is_active', 1)->distinct()->pluck('admin_id');
            foreach ($admins as $adminId) {
                if (!BiPage::mayUse((int) $adminId)) {
                    continue;
                }
                self::$pusher
                    ? (self::$pusher)((int) $adminId, $title, mb_substr($first, 0, 180), $data)
                    : FirebasePushService::sendToAdmin((int) $adminId, $title, mb_substr($first, 0, 180), $data, 'sahdev_system_channel');
            }
            // Marked even when nobody has the app: the next run of the day must not try again.
            Bi::set('brief_pushed', $brief['day']);
        } catch (\Throwable $e) {
            ModuleLogger::warning('Bi.brief', 'push: ' . $e->getMessage(), null);
        }
    }

    /** Emails the brief once a day when Settings ask for it. A failure is logged and tried again with the next run. */
    private static function mail(array $brief): void
    {
        if (Bi::settings()['brief_email'] !== 1 || (string) Bi::get('brief_mailed', '') === $brief['day']) {
            return;
        }
        $esc = function ($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); };
        $html = '';
        foreach ((array) $brief['lines'] as $line) {
            $html .= '<p>' . $esc($line) . '</p>';
        }
        $html .= '<ul>';
        foreach ((array) $brief['facts'] as $fact) {
            $html .= '<li>' . $esc($fact) . '</li>';
        }
        $html .= '</ul><p>Open Workspace &gt; Business in WHMCS for the lists behind these numbers.</p>';
        $subject = 'Sahdev morning brief: ' . BiReports::day((string) $brief['day']);
        try {
            if (self::$mailer) {
                $sent = (bool) (self::$mailer)($subject, $html);
            } elseif (function_exists('localAPI')) {
                $result = (array) localAPI('SendAdminEmail', ['customsubject' => $subject, 'custommessage' => $html, 'type' => 'system']);
                $sent = ($result['result'] ?? '') === 'success';
            } else {
                $sent = false;
            }
            if ($sent) {
                Bi::set('brief_mailed', $brief['day']);
            } else {
                ModuleLogger::warning('Bi.brief', 'The brief could not be emailed.', null);
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('Bi.brief', 'email: ' . $e->getMessage(), null);
        }
    }
}
