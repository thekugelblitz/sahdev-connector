<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Help, guides, FAQ, glossary and release notes (addonmodules.php?module=sahdevcloud&action=help).
 * Markup only: ui/help.js does the tabs and search, release notes come from Changelog.
 * Copy is for support staff: plain words, no internals.
 */
final class HelpPage
{
    const TABS = ['start' => 'Start here', 'guides' => 'Guides', 'faq' => 'FAQ', 'changes' => "What's new", 'glossary' => 'Glossary', 'about' => 'About'];
    // Links from the old Help page keep working.
    const ALIASES = ['kb' => 'guides', 'changelog' => 'changes', 'all' => 'start'];

    public static function render(string $moduleLink): string
    {
        $tab = strtolower(trim((string) ($_GET['tab'] ?? $_GET['section'] ?? 'start')));
        $tab = self::ALIASES[$tab] ?? $tab;
        if (!isset(self::TABS[$tab])) $tab = 'start';
        $link = function (string $action) use ($moduleLink): string {
            return self::esc($moduleLink . ($action === '' ? '' : '&action=' . $action));
        };
        $ui = dirname(__DIR__) . '/ui/';
        $version = Cloud\CloudMigrator::VERSION;

        ob_start();
        ?>
<style><?php echo file_get_contents($ui . 'help.css'); ?></style>
<div class="sahdev-page-container sdv-help" id="sdvHelp" data-tab="<?php echo self::esc($tab); ?>">
    <header class="sdv-help-hero">
        <div class="sdv-help-brand"><?php echo BrandMark::logo(34); ?></div>
        <div class="sdv-help-intro">
            <h1>Help</h1>
            <p>How to use Sahdev in WHMCS: guides, answers and what changed.</p>
        </div>
        <div class="sdv-help-meta">
            <span class="sdv-help-version">Version <?php echo self::esc($version); ?></span>
            <a href="#changes" data-tab-link="changes">What's new</a>
        </div>
    </header>

    <div class="sdv-help-bar">
        <nav class="sdv-help-tabs" role="tablist" aria-label="Help sections">
            <?php foreach (self::TABS as $key => $label): ?>
            <button type="button" role="tab" id="sdv-help-tab-<?php echo $key; ?>" aria-controls="sdv-help-<?php echo $key; ?>" aria-selected="<?php echo $key === $tab ? 'true' : 'false'; ?>" tabindex="<?php echo $key === $tab ? '0' : '-1'; ?>" data-tab="<?php echo $key; ?>"><?php echo self::esc($label); ?></button>
            <?php endforeach; ?>
        </nav>
        <div class="sdv-help-search">
            <label class="sr-only" for="sdv-help-q">Search help</label>
            <input type="search" id="sdv-help-q" class="form-control" placeholder="Search guides, FAQ and glossary" autocomplete="off">
        </div>
    </div>
    <p class="sdv-help-results" id="sdv-help-results" role="status" hidden></p>

    <section class="sdv-help-panel" id="sdv-help-start" role="tabpanel" aria-labelledby="sdv-help-tab-start"<?php echo $tab === 'start' ? '' : ' hidden'; ?>>
        <h2>Start here</h2>
        <p class="sdv-help-lead">Sahdev reads your tickets and chats, suggests replies and spots problems. The AI runs on Sahdev Cloud; your tickets, chats and settings stay in WHMCS. Nothing is sent to a client until a person, or Autopilot when you allow it, sends it.</p>
        <div class="sdv-help-cards">
            <?php foreach (self::startCards() as [$icon, $title, $text, $action, $button]): ?>
            <article class="sdv-help-card">
                <i class="<?php echo self::esc($icon); ?>" aria-hidden="true"></i>
                <h3><?php echo self::esc($title); ?></h3>
                <p><?php echo self::esc($text); ?></p>
                <a href="<?php echo $link($action); ?>"><?php echo self::esc($button); ?></a>
            </article>
            <?php endforeach; ?>
        </div>
        <h3 class="sdv-help-sub">First steps</h3>
        <ol class="sdv-help-steps">
            <li><strong>Connect Sahdev Cloud.</strong> Open <a href="<?php echo $link('sahdev_cloud'); ?>">Sahdev Cloud</a> and activate your license. AI features stay off until it is active.</li>
            <li><strong>Pick your AI models.</strong> In <a href="<?php echo $link(''); ?>">AI Models</a>, choose a model for each task, or keep the defaults.</li>
            <li><strong>Give staff access.</strong> In <a href="<?php echo $link('permissions'); ?>">Role Permissions</a>, choose what each WHMCS admin role may use.</li>
            <li><strong>Try it on a ticket.</strong> Open any ticket and use the Sahdev panel. See the guide <a href="#guide-ticket" data-tab-link="guides">Reply to a ticket with AI</a>.</li>
            <li><strong>Make it yours.</strong> In <a href="<?php echo $link('my_preferences'); ?>">My Preferences</a>, set your tone, layout and appearance.</li>
        </ol>
    </section>

    <section class="sdv-help-panel" id="sdv-help-guides" role="tabpanel" aria-labelledby="sdv-help-tab-guides"<?php echo $tab === 'guides' ? '' : ' hidden'; ?>>
        <h2>Guides</h2>
        <?php foreach (self::guides() as $id => [$title, $intro, $steps, $action, $button]): ?>
        <details class="sdv-help-item" id="guide-<?php echo self::esc($id); ?>" data-search>
            <summary><?php echo self::esc($title); ?></summary>
            <div class="sdv-help-body">
                <p><?php echo self::esc($intro); ?></p>
                <ol><?php foreach ($steps as $step): ?><li><?php echo self::esc($step); ?></li><?php endforeach; ?></ol>
                <?php if ($action !== null): ?><a class="btn btn-default btn-sm" href="<?php echo $link($action); ?>"><?php echo self::esc($button); ?></a><?php endif; ?>
            </div>
        </details>
        <?php endforeach; ?>
    </section>

    <section class="sdv-help-panel" id="sdv-help-faq" role="tabpanel" aria-labelledby="sdv-help-tab-faq"<?php echo $tab === 'faq' ? '' : ' hidden'; ?>>
        <h2>Frequently asked questions</h2>
        <?php foreach (self::faq() as $group => $items): ?>
        <h3 class="sdv-help-sub" data-group><?php echo self::esc($group); ?></h3>
        <?php foreach ($items as [$q, $a]): ?>
        <details class="sdv-help-item" data-search>
            <summary><?php echo self::esc($q); ?></summary>
            <div class="sdv-help-body"><p><?php echo self::esc($a); ?></p></div>
        </details>
        <?php endforeach; ?>
        <?php endforeach; ?>
    </section>

    <section class="sdv-help-panel" id="sdv-help-changes" role="tabpanel" aria-labelledby="sdv-help-tab-changes"<?php echo $tab === 'changes' ? '' : ' hidden'; ?>>
        <h2>What's new</h2>
        <ol class="sdv-help-releases">
            <?php foreach (Changelog::ENTRIES as $i => $release): ?>
            <li class="sdv-help-release">
                <div class="sdv-help-release-head">
                    <h3><?php echo self::esc($release['title']); ?></h3>
                    <span class="sdv-help-release-ver">Version <?php echo self::esc($release['version']); ?><?php echo $i === 0 ? ' · installed' : ''; ?></span>
                    <time datetime="<?php echo self::esc($release['date']); ?>"><?php echo self::esc(date('j M Y', strtotime($release['date']))); ?></time>
                </div>
                <ul>
                    <?php foreach ($release['changes'] as [$kind, $text]): ?>
                    <li><span class="sdv-help-kind" data-kind="<?php echo self::esc($kind); ?>"><?php echo self::esc(ucfirst($kind)); ?></span> <?php echo self::esc($text); ?></li>
                    <?php endforeach; ?>
                </ul>
            </li>
            <?php endforeach; ?>
        </ol>
        <h3 class="sdv-help-sub">Earlier versions</h3>
        <dl class="sdv-help-earlier">
            <?php foreach (Changelog::EARLIER as $ver => $text): ?>
            <dt><?php echo self::esc($ver); ?></dt><dd><?php echo self::esc($text); ?></dd>
            <?php endforeach; ?>
        </dl>
    </section>

    <section class="sdv-help-panel" id="sdv-help-glossary" role="tabpanel" aria-labelledby="sdv-help-tab-glossary"<?php echo $tab === 'glossary' ? '' : ' hidden'; ?>>
        <h2>Glossary</h2>
        <dl class="sdv-help-glossary">
            <?php foreach (self::glossary() as $term => $meaning): ?>
            <div data-search><dt><?php echo self::esc($term); ?></dt><dd><?php echo self::esc($meaning); ?></dd></div>
            <?php endforeach; ?>
        </dl>
    </section>

    <section class="sdv-help-panel" id="sdv-help-about" role="tabpanel" aria-labelledby="sdv-help-tab-about"<?php echo $tab === 'about' ? '' : ' hidden'; ?>>
        <h2>About</h2>
        <div class="sdv-help-about">
            <div class="sdv-help-about-logo"><?php echo BrandMark::logo(48); ?></div>
            <dl class="sdv-help-facts">
                <dt>Product</dt><dd>Sahdev for WHMCS</dd>
                <dt>Version</dt><dd><?php echo self::esc($version); ?></dd>
                <dt>Made by</dt><dd>HostingSpell LLP</dd>
                <?php if (self::whmcsVersion() !== ''): ?><dt>Your WHMCS</dt><dd><?php echo self::esc(self::whmcsVersion()); ?></dd><?php endif; ?>
            </dl>
        </div>
        <h3 class="sdv-help-sub">Your data</h3>
        <ul class="sdv-help-list">
            <li>Tickets, chats, clients and settings stay in your WHMCS.</li>
            <li>Before ticket or chat text goes to the AI, Sahdev removes card numbers, passwords and similar secrets.</li>
            <li>Sahdev Cloud uses the text to answer each request and does not keep it.</li>
            <li>Every AI reply is a suggestion until a person sends it, unless you turn on Autopilot replies.</li>
        </ul>
        <h3 class="sdv-help-sub">Getting help</h3>
        <p>Search this page first. For anything else, contact Sahdev support from your Sahdev Cloud account and mention version <?php echo self::esc($version); ?>.</p>
    </section>
</div>
<script><?php echo file_get_contents($ui . 'help.js'); ?></script>
        <?php
        return ob_get_clean();
    }

    private static function startCards(): array
    {
        return [
            ['fas fa-ticket-alt', 'Tickets', 'Get the cause, a plan and a ready reply on every ticket.', 'ticket_insights', 'Ticket insights'],
            ['fas fa-comments', 'Live chat', 'Let the AI answer website visitors, and step in when needed.', 'live_console', 'Open live chat'],
            ['fas fa-robot', 'Autopilot', 'Draft or send replies to simple tickets in the background.', 'autopilot', 'Set up Autopilot'],
            ['fas fa-heartbeat', 'Incidents', 'See outages with every affected ticket, and update them all at once.', 'incidents', 'Open Incident Center'],
        ];
    }

    private static function guides(): array
    {
        return [
            'ticket' => ['Reply to a ticket with AI', 'The Sahdev panel sits on every ticket page.', [
                'Open the ticket. The Analysis tab shows the likely cause, who should act, the risk and an internal plan.',
                'Pick a reply intent, such as Resolved or More info, and a tone.',
                'Optional: add an instruction, for example "ask for the domain name".',
                'Click Analyze & Generate Reply, read the proposed reply, then click Insert to put it in the WHMCS reply box.',
                'Edit if needed and send with the normal WHMCS Reply button.',
            ], null, ''],
            'panel' => ['Use the other panel tabs', 'Each tab on the ticket panel does one job.', [
                'Tools: run a diagnostic check on a domain, address or email account and add the result to the AI\'s context.',
                'Summary: a short summary of a long ticket.',
                'KB: save a good reply as a canned response or a knowledge base draft, or score your own draft.',
                'Memory: background on this client from their earlier tickets.',
                'Use Preferences on the panel to change layout and density, and the sun, moon and circle buttons for white, dark or black.',
            ], 'my_preferences', 'My Preferences'],
            'rewrite' => ['Improve your own draft', 'Sahdev can polish a reply you wrote yourself.', [
                'Write your reply in the WHMCS reply box.',
                'On the Sahdev panel, click Expand & Polish My Draft Reply.',
                'Check the new text before you send it.',
            ], null, ''],
            'chat' => ['Handle live chat', 'The AI answers visitors on your website. You can watch and take over.', [
                'Open Live chat. Waiting shows visitors who asked for a person.',
                'Click a conversation to read it. Take over to answer yourself; the AI stops replying.',
                'Hand it back to the AI, or close it when done. You can turn a chat into a ticket.',
                'Use Pop out to keep the console in its own window.',
            ], 'live_console', 'Open live chat'],
            'widget' => ['Add the chat widget to your website', 'Choose how the chat looks and when it shows.', [
                'Open Widget & Customizer.',
                'Choose its look and position.',
                'Copy the embed code into your website, then open your site to check that it shows.',
            ], 'client_chat', 'Widget & Customizer'],
            'mobile' => ['Get alerts on your phone', 'The Sahdev staff app rings when a visitor asks for a person.', [
                'Install the Sahdev staff app on your Android phone.',
                'Open Mobile Staff App here and scan the QR code with the app.',
                'Allow notifications and alarms for the app, so it can ring when the phone is locked.',
            ], 'mobile_app', 'Mobile Staff App'],
            'autopilot' => ['Set up Autopilot', 'Autopilot works through new tickets in the background.', [
                'Open Ticket Autopilot and choose the departments it may work on.',
                'Start in draft mode: replies are saved as private notes for staff to check.',
                'On a ticket, use Edit or Insert to Editor on the draft note.',
                'When you trust the drafts, allow replies and choose the ticket status after a reply.',
                'Autopilot hands a ticket to staff when it is unsure, and you can stop it on any ticket.',
            ], 'autopilot', 'Ticket Autopilot'],
            'incidents' => ['Handle an outage in the Incident Center', 'When many tickets report the same problem, Sahdev groups them.', [
                'Open the Incident Center. Possible incidents wait for you to confirm them.',
                'Open an incident to see why it is there and every ticket it affects.',
                'Mark it as being worked on, and write one update. Sahdev shows which tickets will receive it.',
                'Choose whether the AI may mention the incident in its replies.',
                'When it is fixed, resolve it. Quiet incidents close on their own.',
            ], 'incidents', 'Incident Center'],
            'monitoring' => ['Watch your servers', 'Monitoring rules turn server check problems into incidents.', [
                'In the Incident Center, find the monitoring section and pick the servers to watch.',
                'Give each server a role template, such as web or mail, or add your own checks.',
                'Use Test now to see the result straight away.',
            ], 'incidents', 'Incident Center'],
            'tools' => ['Run a diagnostic check', 'Check a domain, website, email setup or server address without leaving WHMCS.', [
                'Open Diagnostic Tools, or the Tools tab on a ticket.',
                'Choose a check and enter the domain or address.',
                'Read the result. On a ticket, the result can go into the AI\'s context.',
            ], 'tools', 'Diagnostic Tools'],
            'canned' => ['Use canned responses', 'Save replies you send often.', [
                'On a ticket, open the KB tab and click Save as Canned to keep a reply for later.',
                'Open Canned Responses to edit or remove saved replies.',
            ], 'canned_responses', 'Canned Responses'],
            'access' => ['Control who can do what', 'Access follows your WHMCS admin roles.', [
                'Open Role Permissions.',
                'For each role, turn features on or off, such as ticket AI, live chat or settings.',
                'Staff see only what their role allows.',
            ], 'permissions', 'Role Permissions'],
            'cloud' => ['Manage AI settings in Sahdev Cloud', 'Prompts, intents, runbook, usage and credits live in Sahdev Cloud.', [
                'Open the Sahdev Cloud section in the menu. Each link opens Sahdev Cloud in a new tab.',
                'Intents & actions: the reply intent buttons and what each asks the AI to do.',
                'Usage and Credit ledger: what the AI used and what is left.',
            ], 'sahdev_cloud', 'Sahdev Cloud'],
        ];
    }

    private static function faq(): array
    {
        return [
            'Getting started' => [
                ['Why are AI features off?', 'The Sahdev Cloud license is not active. Open Sahdev Cloud in the menu and activate it. A red banner shows until it is active.'],
                ['Where do I change prompts, intents or the runbook?', 'In Sahdev Cloud. Use the Sahdev Cloud links in the menu.'],
                ['Some menu items are missing for me.', 'Your admin role does not include them. Ask an administrator to change it in Role Permissions.'],
            ],
            'Tickets and replies' => [
                ['Does Sahdev send replies on its own?', 'Only if you turn on Autopilot replies. Otherwise every reply is a suggestion you insert, check and send yourself.'],
                ['Can I edit the reply before sending?', 'Yes. Insert puts the text into the WHMCS reply box, where you can change anything.'],
                ['What does Dive Intensity do?', '3 is normal. 4 and 5 ask the AI to look deeper; the answer takes a little longer. 1 and 2 are for quick, simple replies.'],
                ['What are reply intents?', 'Buttons such as Resolved, Investigating or More info. They tell the AI what kind of reply you want. You can change them in Sahdev Cloud.'],
                ['The analysis did not load. What now?', 'Click Analyze & Generate Reply again. If it keeps failing, check that the license is active and that you have credits in Sahdev Cloud.'],
            ],
            'Live chat and the app' => [
                ['When does a chat come to staff?', 'When the visitor asks for a person, or the AI cannot help. It appears under Waiting and your phone rings if the app is paired.'],
                ['My phone does not ring.', 'Open the app and allow notifications and alarms. Battery saving can block alerts on some phones; turn it off for the Sahdev app. If it still does not ring, pair the phone again in Mobile Staff App.'],
                ['Can I see chat history?', 'Yes. Choose History in Live chat.'],
            ],
            'Data and privacy' => [
                ['Does the AI see passwords or card numbers?', 'No. Sahdev removes card numbers, passwords and similar secrets before any text goes to the AI.'],
                ['Is my data stored on Sahdev Cloud?', 'Tickets, chats and clients stay in WHMCS. Sahdev Cloud uses the text to answer each request and does not keep it.'],
                ['Can the AI change my WHMCS data?', 'Not on its own. Changes need a staff member, and the actions staff may take follow Role Permissions.'],
            ],
            'Updates' => [
                ['How do I know what changed?', 'Open What\'s new on this page. The newest release is at the top.'],
                ['Do I lose data when I update?', 'No. Updates keep your tickets, chats and settings.'],
            ],
        ];
    }

    private static function glossary(): array
    {
        return [
            'Autopilot' => 'Sahdev working through new tickets in the background, as draft notes or, if allowed, as replies.',
            'Credits' => 'What AI use costs on Sahdev Cloud. See Usage and Credit ledger in Sahdev Cloud.',
            'Diagnostic check' => 'A test of a domain, website, email setup or server, such as whether a site loads or where a domain points.',
            'Dive Intensity' => 'How deeply the AI looks at a ticket, from 1 (quick) to 5 (thorough).',
            'Draft note' => 'A private note on the ticket holding a reply Autopilot suggests. Clients do not see it.',
            'Incident' => 'One problem that affects many clients, such as a server outage, with all the tickets it caused.',
            'Intent' => 'The kind of reply you want, such as Resolved or More info.',
            'Internal plan' => 'Steps for staff to fix the issue. It is never sent to the client.',
            'Possible incident' => 'A problem Sahdev thinks may be an incident. A person confirms or dismisses it.',
            'Responsibility' => 'Who most likely needs to act: the client, your team or another company, such as a domain registrar.',
            'Risk level' => 'How serious the issue looks: Low, Medium, High or Critical.',
            'Root cause' => 'The most likely reason for the problem.',
            'Runbook' => 'Your own instructions the AI follows, such as how you handle refunds.',
            'Sahdev Cloud' => 'The service that runs the AI and holds your AI settings, usage and license.',
            'Take over' => 'A staff member answering a chat in place of the AI.',
            'Tone' => 'How a reply sounds: Professional, Friendly, Technical, Strict or Custom.',
        ];
    }

    private static function whmcsVersion(): string
    {
        if (class_exists('WHMCS\Config\Application') && method_exists('WHMCS\Config\Application', 'getVersion')) {
            return (string) \WHMCS\Config\Application::getVersion();
        }
        return defined('WHMCS_VERSION') ? (string) constant('WHMCS_VERSION') : '';
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
