<?php

namespace SahdevCloud\Lib;

use Illuminate\Database\Capsule\Manager as Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.10.52: the Autopilot settings of the Sahdev Cloud portal, on WHMCS's Ticket Autopilot page.
 * CloudSync::aroundPage pulls Cloud's values before the page and pushes what was changed here.
 * Cloud keeps the last word on the maximums (autopilot_limits), so a value above one comes back lower.
 */
class AutopilotSettings
{
    /** Numbers: setting => [lowest, highest, default, label, help]. The words are the portal's. */
    const NUMBERS = [
        'autopilot_max_sentiment' => [1, 10, 7, 'Leave upset clients to my team, from this level', '1 is calm, 10 is very angry. Tickets at this level or above are left alone. 7 suits most companies.'],
        'autopilot_max_replies' => [1, 10, 5, 'Attempts before a person takes over', 'Each answer or draft in one ticket is one attempt. After the last one, Sahdev stops and passes the ticket to your team.'],
        'autopilot_ticket_cents' => [1, 10000, 50, 'Most AI credit for one ticket (US cents)', 'When a ticket has used this much, Sahdev starts no new attempt and your team takes over. 50 is $0.50.'],
        'autopilot_client_daily' => [1, 100, 5, 'Tickets one client may switch on per day', 'After this many, new tickets go to your team until the next day.'],
        'autopilot_delay_min_sec' => [0, 86400, 180, 'Shortest wait before answering (seconds)', 'Sahdev waits a random time between the two, so an answer does not come at once. 180 is 3 minutes.'],
        'autopilot_delay_max_sec' => [0, 86400, 900, 'Longest wait before answering (seconds)', '900 is 15 minutes.'],
        'autopilot_cron_max_per_run' => [1, 50, 5, 'Most answers in one go', 'WHMCS works through waiting tickets every few minutes (its cron). This is the most it answers each time.'],
    ];
    const MODES = [
        'ask' => ['Only when my team asks', 'Your team presses a button in the ticket, and Sahdev writes the reply. Nothing happens by itself.'],
        'draft' => ['Write a draft for each ticket', 'Sahdev leaves its answer as a private note. Your team reads it and sends it. The client sees nothing before that.'],
        'send' => ['Answer simple tickets by itself', 'Sahdev sends the answer to the client. What it cannot solve goes to your team.'],
    ];
    /** The highest value of a number that Sahdev Cloud decides: setting => key in autopilot_limits. */
    const LIMITS = ['autopilot_max_replies' => 'attempts', 'autopilot_ticket_cents' => 'cents', 'autopilot_client_daily' => 'daily'];

    /** What Cloud allows this workspace: choice (is "Let the client choose" offered), attempts, cents, daily. */
    private static function limits(array $s): array
    {
        $limits = json_decode((string) ($s['autopilot_limits'] ?? ''), true);

        return is_array($limits) ? $limits : [];
    }

    private static function choiceOffered(array $s): bool
    {
        return !empty(self::limits($s)['choice']);
    }

    private static function highest(array $s, string $key): int
    {
        $limit = (int) (self::limits($s)[self::LIMITS[$key] ?? ''] ?? 0);

        return $limit > 0 ? min($limit, self::NUMBERS[$key][1]) : self::NUMBERS[$key][1];
    }

    /** Cloud sends these only since its half of 6.10.52; without them the page leaves the money limit out. */
    private static function shows(array $s, string $key): bool
    {
        return $key !== 'autopilot_ticket_cents' || self::limits($s);
    }

    /**
     * The posted form as setting => value. Only what the form showed is changed.
     * @throws \InvalidArgumentException with a sentence for the admin
     */
    public static function fromPost(array $post, array $s): array
    {
        if (!isset(self::MODES[$post['autopilot_mode'] ?? ''])) {
            return []; // a page from before the update
        }
        $out = ['autopilot_enabled' => $post['autopilot_mode'] === 'ask' ? 0 : 1];
        if ($out['autopilot_enabled']) {
            $out['autopilot_draft_mode'] = $post['autopilot_mode'] === 'draft' ? 1 : 0;
        }
        foreach (self::NUMBERS as $key => $n) {
            if (is_numeric($post[$key] ?? null) && self::shows($s, $key)) {
                $out[$key] = max($n[0], min(self::highest($s, $key), (int) $post[$key]));
            }
        }
        if (isset($out['autopilot_delay_min_sec'], $out['autopilot_delay_max_sec'])) {
            $out['autopilot_delay_max_sec'] = max($out['autopilot_delay_min_sec'], $out['autopilot_delay_max_sec']);
        }
        $out['autopilot_only_first_reply'] = empty($post['autopilot_only_first_reply']) ? 0 : 1;
        $out['autopilot_tag_skipped'] = empty($post['autopilot_tag_skipped']) ? 0 : 1;
        $out['autopilot_blocked_topics'] = mb_substr(trim((string) ($post['autopilot_blocked_topics'] ?? '')), 0, 2000);
        if (self::departments()) {
            foreach (['autopilot_allowed_depts', 'autopilot_blocked_depts'] as $key) {
                $out[$key] = self::ids(implode(',', array_filter((array) ($post[$key] ?? []), 'is_scalar')));
            }
        }
        if (isset(self::admins()[(int) ($post['autopilot_admin_id'] ?? 0)])) {
            $out['autopilot_admin_id'] = (int) $post['autopilot_admin_id'];
        }
        if (self::choiceOffered($s)) {
            $clients = trim((string) ($post['autopilot_choice_clients'] ?? ''));
            // Letters dropped in silence would leave the list empty, and empty means every client.
            if (!preg_match('/^[\d,\s]*$/D', $clients)) {
                throw new \InvalidArgumentException('"Only for these clients" takes WHMCS client numbers with a comma between them. Nothing was saved.');
            }
            $terms = trim((string) ($post['autopilot_terms_url'] ?? ''));
            if ($terms !== '' && (!preg_match('#^https://#i', $terms) || !filter_var($terms, FILTER_VALIDATE_URL))) {
                throw new \InvalidArgumentException('"Your own terms page" must be a full address that starts with https://. Nothing was saved.');
            }
            $out['autopilot_client_choice'] = empty($post['autopilot_client_choice']) ? 0 : 1;
            $out['autopilot_choice_clients'] = self::ids((string) preg_replace('/\s+/', ',', $clients));
            $out['autopilot_terms_url'] = $terms;
        }

        return $out;
    }

    /** The fields, for inside the page's form. */
    public static function html(array $s): string
    {
        $on = !empty($s['autopilot_enabled']);
        $mode = !$on ? 'ask' : (!empty($s['autopilot_draft_mode'] ?? 1) ? 'draft' : 'send');
        $modes = '';
        foreach (self::MODES as $key => $m) {
            $modes .= '<div class="col-md-4"><label style="font-weight:400;cursor:pointer;display:block;"><input type="radio" name="autopilot_mode" value="' . $key . '"' . ($mode === $key ? ' checked' : '') . '> <strong>'
                . self::e($m[0]) . '</strong><br><span class="text-muted">' . self::e($m[1]) . '</span></label></div>';
        }
        $h = self::card('How should Sahdev handle tickets?', '', $modes);

        $depts = self::departments();
        $rules = $depts ? self::picker('autopilot_allowed_depts', 'Departments Sahdev may answer', 'Pick none to allow every department.', $depts, $s)
            . self::picker('autopilot_blocked_depts', 'Departments Sahdev must never answer', 'For example Abuse or Legal.', $depts, $s) : '';
        $rules .= self::tick('autopilot_only_first_reply', 'Stay out once a person on my team has replied', 'Recommended. Sahdev does not step into a conversation your team is having.', $s)
            . self::number('autopilot_max_sentiment', $s) . self::number('autopilot_max_replies', $s) . self::number('autopilot_ticket_cents', $s)
            . self::text('autopilot_blocked_topics', 'Leave tickets with these words in the subject', 'Put a comma between them, for example: refund, legal, abuse.', $s);
        $h .= self::card('When to leave a ticket to your team', 'Sahdev does not touch a ticket that meets one of these rules.', $rules);

        if (self::choiceOffered($s)) {
            $h .= self::card('Let the client choose', 'The client ticks a box on a new ticket and accepts your terms. Only those tickets get an answer sent by Sahdev. Every other ticket stays a draft for your team.',
                self::tick('autopilot_client_choice', 'Ask the client', 'Shows the box on the new ticket page and a switch in each ticket. While you use drafts, these tickets are drafts too. Every change on the hosting still needs the client\'s PIN.', $s)
                . self::text('autopilot_choice_clients', 'Only for these clients', 'WHMCS client numbers with a comma between them, for a first test. Empty means every client.', $s)
                . self::number('autopilot_client_daily', $s)
                . self::text('autopilot_terms_url', 'Your own terms page', 'The address the box links to, starting with https://. Empty means the terms page Sahdev brings with it.', $s));
        }

        $options = '';
        foreach (self::admins() as $id => $name) {
            $options .= '<option value="' . $id . '"' . ((int) ($s['autopilot_admin_id'] ?? 0) === $id ? ' selected' : '') . '>' . self::e($name) . ' (#' . $id . ')</option>';
        }

        return $h . self::card('Timing and technical', '', self::number('autopilot_delay_min_sec', $s) . self::number('autopilot_delay_max_sec', $s) . self::number('autopilot_cron_max_per_run', $s)
            . self::field('autopilot_admin_id', 'WHMCS staff account the answers come from', '', '<select class="form-control" id="autopilot_admin_id" name="autopilot_admin_id"><option value="">Choose an account</option>' . $options . '</select>')
            . self::tick('autopilot_tag_skipped', 'Tag the tickets Sahdev left alone', '', $s));
    }

    private static function card(string $title, string $text, string $body): string
    {
        return '<div class="autopilot-card"><h4>' . self::e($title) . '</h4>' . ($text !== '' ? '<p class="text-muted">' . self::e($text) . '</p>' : '') . '<div class="row">' . $body . '</div></div>';
    }

    private static function field(string $key, string $label, string $help, string $control): string
    {
        return '<div class="col-md-6"><div class="form-group"><label for="' . $key . '">' . self::e($label) . '</label>' . $control . ($help !== '' ? '<p class="help-block">' . self::e($help) . '</p>' : '') . '</div></div>';
    }

    private static function number(string $key, array $s): string
    {
        if (!self::shows($s, $key)) {
            return '';
        }
        [$min, , $default, $label, $help] = self::NUMBERS[$key];
        $max = self::highest($s, $key);

        return self::field($key, $label, $help . (isset(self::LIMITS[$key]) ? ' The most you can set is ' . $max . '.' : ''),
            '<input type="number" class="form-control" id="' . $key . '" name="' . $key . '" min="' . $min . '" max="' . $max . '" value="' . min($max, (int) ($s[$key] ?? $default)) . '">');
    }

    private static function text(string $key, string $label, string $help, array $s): string
    {
        return self::field($key, $label, $help, '<input type="text" class="form-control" id="' . $key . '" name="' . $key . '" value="' . self::e((string) ($s[$key] ?? '')) . '">');
    }

    private static function tick(string $key, string $label, string $help, array $s): string
    {
        return '<div class="col-md-6"><div class="form-group"><label style="font-weight:400;cursor:pointer;"><input type="checkbox" name="' . $key . '" value="1"' . (!empty($s[$key]) ? ' checked' : '') . '> <strong>'
            . self::e($label) . '</strong></label>' . ($help !== '' ? '<p class="help-block">' . self::e($help) . '</p>' : '') . '</div></div>';
    }

    private static function picker(string $key, string $label, string $help, array $depts, array $s): string
    {
        $picked = explode(',', self::ids((string) ($s[$key] ?? '')));
        $h = '';
        foreach ($depts as $id => $name) {
            $h .= '<label class="ap-dept-check" style="font-weight:400;"><input type="checkbox" name="' . $key . '[]" value="' . $id . '"' . (in_array((string) $id, $picked, true) ? ' checked' : '') . '> ' . self::e($name) . '</label>';
        }

        return '<div class="col-md-12"><div class="form-group"><strong>' . self::e($label) . '</strong><p class="help-block">' . self::e($help) . '</p><div class="ap-dept-grid">' . $h . '</div></div></div>';
    }

    /** @return array<int,string> */
    private static function departments(): array
    {
        try {
            // WHMCS stores names with HTML entities ("Sales &amp; Billing").
            return array_map('html_entity_decode', Capsule::table('tblticketdepartments')->orderBy('order')->orderBy('id')->pluck('name', 'id')->all());
        } catch (\Throwable $e) {
            return []; // the saved departments stay as they are
        }
    }

    /** @return array<int,string> */
    private static function admins(): array
    {
        $out = [];
        try {
            foreach (Capsule::table('tbladmins')->where('disabled', 0)->orderBy('id')->get(['id', 'username', 'firstname', 'lastname']) as $a) {
                $out[(int) $a->id] = html_entity_decode(trim($a->firstname . ' ' . $a->lastname)) ?: (string) $a->username;
            }
        } catch (\Throwable $e) {
            // the saved account stays
        }

        return $out;
    }

    /** "3, 5" and "3,,5" as "3,5", the way the portal saves it. */
    private static function ids(string $csv): string
    {
        return implode(',', array_unique(array_filter(array_map('intval', explode(',', $csv)))));
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
