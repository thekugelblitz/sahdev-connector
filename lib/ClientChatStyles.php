<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * The six "Sahdev" client chat widget styles (warm paper and ink, the tenant's brand colour as
 * the accent). hooks.php keeps the widget markup and JS; this class gives it the theme list, the
 * colours worked out from the brand colour, the CSS and the extra markup two styles need.
 */
class ClientChatStyles
{
    const THEMES = [
        'sahdev_paper' => 'Sahdev Paper',
        'sahdev_ink' => 'Sahdev Ink',
        'sahdev_transcript' => 'Sahdev Transcript',
        'sahdev_home' => 'Sahdev Home screen',
        'sahdev_drawer' => 'Sahdev Side drawer',
        'sahdev_askbar' => 'Sahdev Ask bar',
    ];

    const INK = '141210';
    const PAPER = 'fffdfa';
    const CREAM = 'fbf7f1';

    public static function isSahdev($theme): bool
    {
        return isset(self::THEMES[(string) $theme]);
    }

    /** Text colour for the brand colour: white or ink, whichever has the higher contrast. */
    public static function onBrand($color): string
    {
        $hex = self::hex6($color);
        if ($hex === null) {
            return '#ffffff'; // unknown colour formats keep today's white text
        }
        return self::ratio($hex, self::INK) > self::ratio($hex, 'ffffff') ? '#' . self::INK : '#ffffff';
    }

    /** :root custom properties the styles read, all derived from the tenant's brand colour. */
    public static function rootVars($brandColor): string
    {
        $hex = self::hex6($brandColor);
        $vars = ['--sdv-on-brand' => self::onBrand($brandColor)];
        if ($hex === null) {
            $vars += ['--sdv-s-accent' => 'var(--sdv-brand)', '--sdv-s-accent-dark' => 'var(--sdv-brand)', '--sdv-s-soft' => 'rgba(127,117,105,.12)'];
        } else {
            $vars += [
                // accent text and icons: the brand colour, moved toward ink or cream until it reads (4.5:1)
                '--sdv-s-accent' => '#' . self::readable($hex, self::PAPER, self::INK),
                '--sdv-s-accent-dark' => '#' . self::readable($hex, self::INK, self::CREAM),
                '--sdv-s-soft' => '#' . self::mix($hex, 'ffffff', 0.88),
            ];
        }
        $out = '';
        foreach ($vars as $k => $v) {
            $out .= $k . ':' . $v . ';';
        }
        return $out;
    }

    /** Back button for the Home screen style's chat header. */
    public static function homeBackHtml(): string
    {
        return '<button type="button" class="sdv-cl-action-btn sdv-home-back" title="Back" aria-label="Back to start" onclick="window.sdvcHome&&window.sdvcHome(true);">'
            . '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="pointer-events:none;"><path d="M15 18l-6-6 6-6"/></svg>'
            . '</button>';
    }

    /**
     * Start panel of the Home screen style. Arguments arrive HTML-escaped.
     * $logoHtml is the tenant logo <img> or '' (then the panel shows a chat icon).
     */
    public static function homePanelHtml(string $title, string $welcome, string $chatLabel, string $logoHtml, bool $kb, bool $whatsapp, array $links = []): string
    {
        $arrow = '<svg class="sdv-hc-go" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="pointer-events:none;"><path d="M9 18l6-6-6-6"/></svg>';
        $card = function ($cls, $onclick, $icon, $label, $sub) use ($arrow) {
            return '<button type="button" class="sdv-hc ' . $cls . '" onclick="' . $onclick . '">'
                . '<span class="sdv-hc-ic">' . $icon . '</span>'
                . '<span class="sdv-hc-t"><b>' . $label . '</b><small>' . $sub . '</small></span>' . $arrow . '</button>';
        };
        $svg = function ($path) {
            return '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="pointer-events:none;">' . $path . '</svg>';
        };
        $chatIcon = $svg('<path d="M21 11.5a8.4 8.4 0 0 1-9 8.4 8.6 8.6 0 0 1-3.8-.9L3 21l1.9-5.2A8.4 8.4 0 1 1 21 11.5z"/>');
        $cards = $card('sdv-hc-ask', "window.sdvcHome&&window.sdvcHome(false,'chat');", $chatIcon, $chatLabel, 'Get an answer in seconds')
            . $card('sdv-hc-ticket', "window.sdvcHome&&window.sdvcHome(false,'chat');window.sdvcEscalateToTicket&&window.sdvcEscalateToTicket();",
                $svg('<path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"/><path d="M13 5v14"/>'),
                'Open a ticket', 'A person from our team replies');
        if ($kb) {
            $cards .= $card('sdv-hc-kb', "window.sdvcHome&&window.sdvcHome(false,'kb');",
                $svg('<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20V3H6.5A2.5 2.5 0 0 0 4 5.5z"/><path d="M4 19.5A2.5 2.5 0 0 0 6.5 22H20v-5"/>'),
                'Help articles', 'Browse guides and answers');
        }
        if ($whatsapp) {
            $cards .= $card('sdv-hc-wa', "window.sdvcHome&&window.sdvcHome(false,'whatsapp');",
                $svg('<path d="M3 21l1.7-5A8.5 8.5 0 1 1 8 19.4z"/>'),
                'WhatsApp', 'Message our team');
        }
        // 6.10.10: the FAQ, help and custom links show here directly, like Help articles and WhatsApp
        if ($links) {
            $rows = '';
            foreach ($links as $l) {
                $rows .= self::linkHtml($l, 'sdv-home-link');
            }
            $cards .= '<div class="sdv-home-faq sdv-home-links"><h4>Help &amp; links</h4>' . $rows . '</div>';
        }
        $logo = $logoHtml !== '' ? $logoHtml : $chatIcon;
        return '<div id="sdv-cl-home" class="sdv-cl-home">'
            . '<div class="sdv-home-top"><div class="sdv-home-r"><span class="sdv-home-logo">' . $logo . '</span>'
            . '<span class="sdv-home-name">' . $title . '</span>'
            // The header (and its menu: past chats, sound, links) is hidden on Home: this opens the chat with its menu.
            . '<button type="button" class="sdv-home-close sdv-home-more" title="More options" aria-label="More options" onclick="window.sdvcHomeMenu&&window.sdvcHomeMenu(event);">'
            . '<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" style="pointer-events:none;"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg></button>'
            . '<button type="button" class="sdv-home-close" title="Close" aria-label="Close" onclick="window.sdvcToggleChat&&window.sdvcToggleChat(false);">&times;</button></div>'
            . '<h3 class="sdv-home-title">' . $welcome . '</h3></div>'
            . '<div class="sdv-home-cards">' . $cards
            . '<div class="sdv-home-faq" id="sdv-cl-home-faq" style="display:none;"><h4>Common questions</h4><div id="sdv-cl-home-faq-list"></div></div>'
            . '</div></div>';
    }

    const LINK_KINDS = ['faq' => 'FAQ', 'help' => 'Help', 'link' => 'Link'];
    const MAX_LINKS = 8;

    /**
     * 6.10.10: client_chat_links, one button a line: kind|label|address, kind faq, help or link (label|address is
     * a link). Only https, mailto: and tel: addresses; at most MAX_LINKS. Values come back raw: escape on output.
     * @return array<int,array{kind:string,label:string,url:string}>
     */
    public static function links($raw): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) $raw) as $line) {
            $parts = array_map('trim', explode('|', trim($line)));
            if (count($parts) === 2) {
                array_unshift($parts, 'link');
            }
            if (count($parts) !== 3 || count($out) >= self::MAX_LINKS) {
                continue;
            }
            $kind = strtolower($parts[0]);
            $label = trim(preg_replace('/\s+/u', ' ', $parts[1]));
            $url = self::linkTarget($parts[2]);
            if (!isset(self::LINK_KINDS[$kind]) || $label === '' || $url === '') {
                continue;
            }
            $out[] = ['kind' => $kind, 'label' => mb_substr($label, 0, 60), 'url' => $url];
        }

        return $out;
    }

    /** An https, mailto: or tel: address, else ''. */
    public static function linkTarget(string $url): string
    {
        $url = trim($url);
        if (stripos($url, 'tel:') === 0) {
            $url = preg_replace('/\s+/', '', $url); // "tel:+1 555 0100" as people write it
        }
        if ($url === '' || strlen($url) > 1000 || preg_match('/[\s"\'<>\\\\`]/', $url)) {
            return '';
        }
        if (stripos($url, 'https://') === 0) {
            return filter_var($url, FILTER_VALIDATE_URL) && (string) parse_url($url, PHP_URL_HOST) !== '' ? $url : '';
        }
        if (preg_match('/^mailto:[^@\/]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}(\?[^\s]*)?$/i', $url)) {
            return $url;
        }

        return preg_match('/^tel:\+?[0-9][0-9 ().-]{2,30}$/i', $url) ? $url : '';
    }

    /** One link button (escaped): icon, label, where it goes, arrow. */
    public static function linkHtml(array $l, string $cls): string
    {
        $icons = [
            'faq' => '<circle cx="12" cy="12" r="10"/><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3"/><path d="M12 17h.01"/>',
            'help' => '<circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="4"/><path d="m4.9 4.9 4.3 4.3M14.8 14.8l4.3 4.3M14.8 9.2l4.3-4.3M4.9 19.1l4.3-4.3"/>',
            'link' => '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><path d="M15 3h6v6"/><path d="M10 14 21 3"/>',
        ];
        $url = (string) $l['url'];
        if (stripos($url, 'mailto:') === 0) {
            $where = substr(strtok(substr($url, 7), '?'), 0, 60);
        } elseif (stripos($url, 'tel:') === 0) {
            $where = substr($url, 4);
        } else {
            $where = preg_replace('/^www\./i', '', (string) parse_url($url, PHP_URL_HOST));
        }
        $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
        $external = stripos($url, 'https://') === 0 ? ' target="_blank" rel="noopener noreferrer"' : '';

        return '<a class="' . $e($cls) . ' sdv-link-' . $e($l['kind']) . '" href="' . $e($url) . '"' . $external . '>'
            . '<span class="sdv-link-ic"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="pointer-events:none;">' . ($icons[$l['kind']] ?? $icons['link']) . '</svg></span>'
            . '<span class="sdv-link-t"><b>' . $e($l['label']) . '</b><small>' . $e(self::LINK_KINDS[$l['kind']] ?? 'Link') . ' &middot; ' . $e($where) . '</small></span>'
            . '<svg class="sdv-link-go" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="pointer-events:none;flex-shrink:0;"><path d="M9 18l6-6-6-6"/></svg></a>';
    }

    /** The live orb: the same .sdv-siri-orb markup as the apple_siri avatar, decorative here. */
    public static function orbHtml(): string
    {
        return '<div class="sdv-siri-orb-wrap" aria-hidden="true"><div class="sdv-siri-orb">'
            . '<div class="sdv-siri-orb-core"></div><div class="sdv-siri-orb-glow"></div><div class="sdv-siri-orb-aura"></div>'
            . '</div></div>';
    }

    /** The Ask bar style's input at the bottom centre of the page, with the live orb at its left. */
    public static function askBarHtml(string $title): string
    {
        return '<div id="sdv-askbar" role="search" aria-label="' . $title . '">'
            . '<div class="sdv-askbar-mark">' . self::orbHtml() . '</div>'
            . '<input type="text" id="sdv-askbar-input" placeholder="Ask a question..." autocomplete="off" aria-label="Ask a question" onkeydown="if(event.key===\'Enter\'){event.preventDefault();window.sdvcAskBarSend&&window.sdvcAskBarSend();}" onfocus="window.sdvcAskBarOpen&&window.sdvcAskBarOpen();" onclick="window.sdvcAskBarOpen&&window.sdvcAskBarOpen();" />'
            . '<button type="button" id="sdv-askbar-send" title="Send" aria-label="Send" onclick="window.sdvcAskBarSend&&window.sdvcAskBarSend();">'
            . '<svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor" style="pointer-events:none;"><path d="M2.01 21L23 12 2.01 3 2 10l15 2-15 2z"/></svg></button>'
            . '</div>';
    }

    public static function css(bool $left): string
    {
        return strtr(self::CSS, [
            '{W}' => 'html body #sdv-client-chat-window',
            '{L}' => 'html body #sdv-client-chat-launcher',
            '{SIDE}' => $left ? 'left' : 'right',
            '{OTHER}' => $left ? 'right' : 'left',
            '{TABR}' => $left ? '0 12px 12px 0' : '12px 0 0 12px',
            '{NUDGE}' => $left ? '2px' : '-2px',
        ]);
    }

    private static function hex6($color)
    {
        $hex = strtolower(ltrim(trim((string) $color), '#'));
        if (preg_match('/^[0-9a-f]{3}$/', $hex)) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        return preg_match('/^[0-9a-f]{6}$/', $hex) ? $hex : null;
    }

    private static function luminance(string $hex): float
    {
        $l = 0.0;
        foreach ([0.2126, 0.7152, 0.0722] as $i => $w) {
            $c = hexdec(substr($hex, $i * 2, 2)) / 255;
            $l += $w * ($c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4));
        }
        return $l;
    }

    private static function ratio(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    private static function mix(string $a, string $b, float $t): string
    {
        $out = '';
        for ($i = 0; $i < 3; $i++) {
            $x = hexdec(substr($a, $i * 2, 2));
            $y = hexdec(substr($b, $i * 2, 2));
            $out .= sprintf('%02x', (int) round($x + ($y - $x) * $t));
        }
        return $out;
    }

    private static function readable(string $hex, string $bg, string $toward): string
    {
        for ($t = 0.0; $t < 1.0; $t += 0.1) {
            $c = self::mix($hex, $toward, $t);
            if (self::ratio($c, $bg) >= 4.5) {
                return $c;
            }
        }
        return $toward;
    }

    // Selectors repeat "html body #id" so these rules outrank the widget's base rules and host themes.
    // Window size and position rules sit in a desktop media query: on phones the widget's own
    // full-screen rules apply to every theme.
    const CSS = <<<'CSS'
/* ── Sahdev styles (sahdev_*) ─────────────────────────────────────── */
:root{--sdv-s-paper:#fffdfa;--sdv-s-sand:#f7f1e7;--sdv-s-surface:#ffffff;--sdv-s-line:#ece3d4;--sdv-s-line-strong:#ddd3c3;--sdv-s-fg:#141210;--sdv-s-muted:#67615a;--sdv-s-ink:#141210;--sdv-s-ink-2:#1f1c19;--sdv-s-ink-3:#2c2824;--sdv-s-cream:#fbf7f1;--sdv-s-cream-mute:#b3aa9e;--sdv-s-ok:#1f7a3e;--sdv-s-drop:0 40px 80px -40px rgba(20,18,16,.55),0 2px 6px rgba(20,18,16,.06);--sdv-s-chip:0 12px 30px -20px rgba(20,18,16,.35);--sdv-s-sans:Inter,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;--sdv-s-mono:ui-monospace,"SF Mono",Consolas,"Liberation Mono",monospace}

/* shared */
{W}.sdv-sahdev-style{background:var(--sdv-s-paper)!important;color:var(--sdv-s-fg)!important;font-family:var(--sdv-s-sans)!important}
@media (min-width:769px){
{W}.sdv-sahdev-style{border-radius:18px!important;border:1px solid var(--sdv-s-line)!important;box-shadow:var(--sdv-s-drop)!important}
}
{W}.sdv-sahdev-style .sdv-cl-header{background:var(--sdv-s-paper);color:var(--sdv-s-fg);border-bottom:1px solid var(--sdv-s-line);border-radius:0!important;padding:12px 10px 12px 16px!important}
{W}.sdv-sahdev-style .sdv-cl-title{color:inherit;font-weight:600;font-size:15px;letter-spacing:-.01em}
{W}.sdv-sahdev-style .sdv-cl-status{color:var(--sdv-s-muted);font-size:12px}
{W}.sdv-sahdev-style .sdv-cl-status-dot{background:var(--sdv-s-ok);box-shadow:none}
{W}.sdv-sahdev-style .sdv-cl-globe-badge{color:var(--sdv-s-muted)}
{W}.sdv-sahdev-style .sdv-cl-avatar{--sdv-orb:32px;width:32px;height:32px;border-radius:50%;background:none!important;box-shadow:none!important;color:var(--sdv-on-brand);border:0;font-size:12px;overflow:visible}
{W}.sdv-sahdev-style .sdv-cl-avatar-img{border-radius:10px}
{W}.sdv-sahdev-style .sdv-cl-action-btn{color:inherit!important;opacity:.75;border-radius:9px!important;padding:8px!important}
{W}.sdv-sahdev-style .sdv-cl-action-btn:hover{opacity:1;background:rgba(127,117,105,.16)!important}
{W}.sdv-sahdev-style .sdv-widget-tabs{background:var(--sdv-s-paper);border-bottom:1px solid var(--sdv-s-line);padding:2px 12px 0;gap:4px}
{W}.sdv-sahdev-style .sdv-wtab-btn{background:none!important;color:var(--sdv-s-muted);border-bottom:2px solid transparent;border-radius:0;box-shadow:none!important;padding:10px 10px 9px;font-size:13px}
{W}.sdv-sahdev-style .sdv-wtab-btn:hover{color:var(--sdv-s-fg)}
{W}.sdv-sahdev-style .sdv-wtab-btn.sdv-wtab-active{color:var(--sdv-s-fg)!important;border-bottom-color:var(--sdv-s-accent)}
{W}.sdv-sahdev-style .sdv-wtab-btn.sdv-wtab-active svg{color:var(--sdv-s-accent)}
{W}.sdv-sahdev-style .sdv-cl-escalate-bar,{W}.sdv-sahdev-style .sdv-cl-disclaimer{background:var(--sdv-s-sand);border-bottom:1px solid var(--sdv-s-line);color:var(--sdv-s-muted)}
{W}.sdv-sahdev-style .sdv-cl-escalate-btn,{W}.sdv-sahdev-style .sdv-cl-disclaimer .sdv-disclaimer-icon{color:var(--sdv-s-accent)}
{W}.sdv-sahdev-style .sdv-cl-messages{background:var(--sdv-s-paper);padding:18px 16px 8px;gap:14px}
{W}.sdv-sahdev-style .sdv-cl-msg-bot{background:var(--sdv-s-surface);color:var(--sdv-s-fg);border:1px solid var(--sdv-s-line);border-radius:14px 14px 14px 5px;box-shadow:none}
{W}.sdv-sahdev-style .sdv-cl-msg-user{background:var(--sdv-brand);color:var(--sdv-on-brand);border-radius:14px 14px 5px 14px;box-shadow:none}
{W}.sdv-sahdev-style .sdv-cl-msg-staff{background:var(--sdv-s-sand)!important;color:var(--sdv-s-fg)!important;border:1px solid var(--sdv-s-line-strong)!important;box-shadow:none!important}
{W}.sdv-sahdev-style .sdv-bot-header-badge{color:var(--sdv-s-accent)!important}
{W}.sdv-sahdev-style .sdv-staff-header-badge{color:var(--sdv-s-fg)!important}
{W}.sdv-sahdev-style .sdv-cl-msg-bot .sdv-chat-link,{W}.sdv-sahdev-style .sdv-cl-msg-staff .sdv-chat-link{color:var(--sdv-s-accent)}
{W}.sdv-sahdev-style .sdv-msg-action-btn{color:var(--sdv-s-muted)!important}
{W}.sdv-sahdev-style .sdv-starter-chip{background:var(--sdv-s-surface);border:1px solid var(--sdv-s-line-strong);color:var(--sdv-s-fg);border-radius:9999px;font-size:13px;box-shadow:none;padding:6px 12px}
{W}.sdv-sahdev-style .sdv-starter-chip:hover{background:var(--sdv-s-surface);border-color:var(--sdv-s-accent);color:var(--sdv-s-accent);transform:none;box-shadow:none}
{W}.sdv-sahdev-style .sdv-cl-footer{background:var(--sdv-s-paper);border-top:1px solid var(--sdv-s-line);border-radius:0}
{W}.sdv-sahdev-style #sdv-cl-input{background:var(--sdv-s-surface);color:var(--sdv-s-fg);border:1px solid var(--sdv-s-line-strong);border-radius:12px;padding:10px 12px;font-size:14px;box-shadow:none}
{W}.sdv-sahdev-style #sdv-cl-input::placeholder{color:var(--sdv-s-muted)}
{W}.sdv-sahdev-style #sdv-cl-input:focus{border-color:var(--sdv-brand);box-shadow:none}
{W}.sdv-sahdev-style #sdv-cl-send{background:var(--sdv-brand);color:var(--sdv-on-brand)!important;border-radius:10px!important}
{W}.sdv-sahdev-style #sdv-cl-send:hover{transform:none}
{W}.sdv-sahdev-style .sdv-kb-link{color:var(--sdv-s-accent)}
{W}.sdv-sahdev-style .sdv-kb-ask-btn{color:var(--sdv-s-accent);background:var(--sdv-s-soft)}
{W}.sdv-sahdev-style .sdv-cl-branding,{W}.sdv-sahdev-style .sdv-cl-char-counter{color:var(--sdv-s-muted)!important}
{L}[class*="sdv-lt-sahdev_"]{font-family:var(--sdv-s-sans)!important}
html body .sdv-proactive-bubble[class*="sdv-lt-sahdev_"]{background:#ffffff!important;color:#141210!important;border-radius:14px!important;box-shadow:0 12px 30px -20px rgba(20,18,16,.35),0 0 0 1px #ece3d4!important;font-family:var(--sdv-s-sans)!important}
html body .sdv-proactive-bubble[class*="sdv-lt-sahdev_"] .sdv-proactive-text{color:#141210!important}
html body .sdv-proactive-bubble[class*="sdv-lt-sahdev_"] .sdv-proactive-now{color:#67615a!important}
html body .sdv-proactive-bubble[class*="sdv-lt-sahdev_"] .sdv-proactive-badge,html body .sdv-proactive-bubble[class*="sdv-lt-sahdev_"] .sdv-proactive-reply-btn{color:var(--sdv-s-accent)!important}
html body .sdv-proactive-bubble.sdv-lt-sahdev_transcript,html body .sdv-proactive-bubble.sdv-lt-sahdev_drawer,html body .sdv-proactive-bubble.sdv-lt-sahdev_askbar{display:none!important}

/* Paper: ink header and launcher */
{W}.sdv-theme-sahdev_paper .sdv-cl-header{background:var(--sdv-s-ink);color:var(--sdv-s-cream);border-bottom:0}
{W}.sdv-theme-sahdev_paper .sdv-cl-status,{W}.sdv-theme-sahdev_paper .sdv-cl-globe-badge{color:var(--sdv-s-cream-mute)}
{W}.sdv-theme-sahdev_paper .sdv-cl-status-dot{background:#5bc88a}
{L}.sdv-lt-sahdev_paper{background:var(--sdv-s-ink)!important;color:var(--sdv-s-cream)!important;box-shadow:var(--sdv-s-drop)!important}
{L}.sdv-lt-sahdev_paper.sdv-launcher-pill{padding:8px 18px 8px 8px!important;font-weight:500!important;font-size:14.5px!important;gap:10px!important}
{L}.sdv-lt-sahdev_paper{--sdv-orb:34px}
{L}.sdv-lt-sahdev_paper.sdv-launcher-circle{--sdv-orb:40px}

/* Ink: the whole widget dark */
{W}.sdv-theme-sahdev_ink{--sdv-s-paper:#141210;--sdv-s-surface:#1f1c19;--sdv-s-sand:#1f1c19;--sdv-s-line:#2c2824;--sdv-s-line-strong:#3a3530;--sdv-s-fg:#fbf7f1;--sdv-s-muted:#b3aa9e;--sdv-s-accent:var(--sdv-s-accent-dark);--sdv-s-ok:#5bc88a}
@media (min-width:769px){
{W}.sdv-theme-sahdev_ink{box-shadow:0 40px 80px -36px rgba(0,0,0,.75)!important}
}
{W}.sdv-theme-sahdev_ink .sdv-cl-msg-bot{background:none;border:0;padding:3px 0 0}
{W}.sdv-theme-sahdev_ink .sdv-cl-msg-user{background:var(--sdv-s-ink-3);color:var(--sdv-s-cream)}
{W}.sdv-theme-sahdev_ink .sdv-hdr-menu,{W}.sdv-theme-sahdev_ink .sdv-msg-menu{background:#1f1c19;border-color:#3a3530}
{W}.sdv-theme-sahdev_ink .sdv-hdr-menu-item,{W}.sdv-theme-sahdev_ink .sdv-msg-menu-item{color:#fbf7f1}
{W}.sdv-theme-sahdev_ink .sdv-hdr-menu-item:hover,{W}.sdv-theme-sahdev_ink .sdv-msg-menu-item:hover{background:rgba(255,255,255,.08);color:#fbf7f1}
{W}.sdv-theme-sahdev_ink .sdv-cl-history-drawer,{W}.sdv-theme-sahdev_ink .sdv-tab-panel-kb,{W}.sdv-theme-sahdev_ink .sdv-kb-pane-header{background:#141210;color:#fbf7f1}
{W}.sdv-theme-sahdev_ink .sdv-convo-card,{W}.sdv-theme-sahdev_ink .sdv-search-box input,{W}.sdv-theme-sahdev_ink .sdv-kb-pane-input,{W}.sdv-theme-sahdev_ink .sdv-kb-pane-search-wrap,{W}.sdv-theme-sahdev_ink .sdv-kb-item{background:#1f1c19;color:#fbf7f1;border-color:#3a3530}
{W}.sdv-theme-sahdev_ink .sdv-kb-title,{W}.sdv-theme-sahdev_ink .sdv-convo-title{color:#fbf7f1}
{W}.sdv-theme-sahdev_ink .sdv-kb-snippet,{W}.sdv-theme-sahdev_ink .sdv-convo-snippet{color:#b3aa9e}
{W}.sdv-theme-sahdev_ink .sdv-kb-ask-btn{background:rgba(255,255,255,.06)}
{W}.sdv-theme-sahdev_ink .sdv-kb-actions{border-color:#2c2824}
{L}.sdv-lt-sahdev_ink{background:#141210!important;color:var(--sdv-s-accent-dark)!important;box-shadow:var(--sdv-s-drop),inset 0 0 0 1px #2c2824!important}
{L}.sdv-lt-sahdev_ink.sdv-launcher-circle{width:58px!important;height:58px!important;--sdv-orb:58px}
{L}.sdv-lt-sahdev_ink .sdv-launcher-text{color:#fbf7f1}
html body .sdv-proactive-bubble.sdv-lt-sahdev_ink{background:#141210!important;color:#fbf7f1!important;box-shadow:0 12px 30px -16px rgba(0,0,0,.6),0 0 0 1px #2c2824!important}
html body .sdv-proactive-bubble.sdv-lt-sahdev_ink .sdv-proactive-text{color:#fbf7f1!important}
html body .sdv-proactive-bubble.sdv-lt-sahdev_ink .sdv-proactive-now{color:#b3aa9e!important}
html body .sdv-proactive-bubble.sdv-lt-sahdev_ink .sdv-proactive-badge,html body .sdv-proactive-bubble.sdv-lt-sahdev_ink .sdv-proactive-reply-btn{color:var(--sdv-s-accent-dark)!important}

/* Transcript: rows instead of bubbles */
@media (min-width:769px){
{W}.sdv-theme-sahdev_transcript{border-radius:14px!important;border-color:var(--sdv-s-line-strong)!important}
}
{W}.sdv-theme-sahdev_transcript{background:var(--sdv-s-surface)!important}
{W}.sdv-theme-sahdev_transcript .sdv-cl-header{background:var(--sdv-s-sand);padding:9px 10px 9px 14px!important}
{W}.sdv-theme-sahdev_transcript .sdv-cl-title{font-size:14px}
{W}.sdv-theme-sahdev_transcript .sdv-cl-status{font-family:var(--sdv-s-mono)}
{W}.sdv-theme-sahdev_transcript .sdv-cl-messages{background:var(--sdv-s-surface);gap:0;padding:0}
{W}.sdv-theme-sahdev_transcript .sdv-cl-msg{align-self:stretch!important;max-width:none!important;background:none!important;color:var(--sdv-s-fg)!important;border:0!important;border-bottom:1px solid var(--sdv-s-line)!important;border-radius:0!important;box-shadow:none!important;padding:12px 18px!important}
{W}.sdv-theme-sahdev_transcript .sdv-cl-msg-user{background:#faf6ef!important}
{W}.sdv-theme-sahdev_transcript .sdv-bot-header-badge,{W}.sdv-theme-sahdev_transcript .sdv-user-header-badge,{W}.sdv-theme-sahdev_transcript .sdv-staff-header-badge{display:flex!important;font-size:12.5px!important;font-weight:600!important;opacity:1!important}
{W}.sdv-theme-sahdev_transcript .sdv-user-header-badge{color:var(--sdv-s-muted)!important}
{W}.sdv-theme-sahdev_transcript .sdv-starter-chips{padding:12px 18px;margin:0}
{W}.sdv-theme-sahdev_transcript .sdv-cl-footer{background:var(--sdv-s-surface)}
{L}.sdv-lt-sahdev_transcript{background:#ffffff!important;color:#141210!important;border:1px solid #ddd3c3!important;box-shadow:var(--sdv-s-chip)!important}
{L}.sdv-lt-sahdev_transcript.sdv-launcher-pill{border-radius:12px!important;padding:10px 16px 10px 12px!important;font-weight:500!important}
{L}.sdv-lt-sahdev_transcript.sdv-launcher-circle{width:52px!important;height:52px!important;border-radius:14px!important}
{L}.sdv-lt-sahdev_transcript{--sdv-orb:22px}
{L}.sdv-lt-sahdev_transcript.sdv-launcher-circle{--sdv-orb:30px}

/* Home screen: start panel with cards */
@media (min-width:769px){
{W}.sdv-theme-sahdev_home{border-radius:22px!important}
}
{W}.sdv-theme-sahdev_home .sdv-cl-header{padding-left:8px!important}
{W}.sdv-theme-sahdev_home .sdv-cl-msg-user{background:var(--sdv-s-ink);color:var(--sdv-s-cream)}
{W}.sdv-theme-sahdev_home .sdv-cl-msg-bot{background:var(--sdv-s-sand);border-color:transparent}
{W} .sdv-cl-home{display:none}
{W}.sdv-home-on .sdv-cl-home{display:flex;flex:1;min-height:0;flex-direction:column;overflow-y:auto;background:var(--sdv-s-paper)}
{W}.sdv-home-on .sdv-cl-header,{W}.sdv-home-on .sdv-widget-tabs,{W}.sdv-home-on .sdv-tab-panel{display:none!important}
{W} .sdv-home-top{background:var(--sdv-s-ink);color:var(--sdv-s-cream);padding:18px 18px 62px;flex:none}
{W} .sdv-home-r{display:flex;align-items:center;gap:10px}
{W} .sdv-home-logo{--sdv-orb:34px;width:34px;height:34px;border-radius:50%;color:var(--sdv-on-brand);display:flex;align-items:center;justify-content:center;overflow:hidden;flex:none}
{W} .sdv-home-logo img{width:100%;height:100%;object-fit:cover;display:block}
{W} .sdv-home-name{flex:1;min-width:0;font-weight:600;font-size:14px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
{W} .sdv-home-close{background:none!important;border:0!important;color:var(--sdv-s-cream)!important;opacity:.75;width:36px;height:36px;border-radius:9px;display:flex;align-items:center;justify-content:center;cursor:pointer;padding:0!important;font-size:24px;line-height:1}
{W} .sdv-home-close:hover{opacity:1;background:rgba(255,255,255,.1)!important}
{W} .sdv-home-title{margin:22px 0 0;font-size:22px;line-height:1.25;letter-spacing:-.02em;font-weight:600;color:var(--sdv-s-cream);display:-webkit-box;-webkit-line-clamp:4;-webkit-box-orient:vertical;overflow:hidden}
{W} .sdv-home-cards{margin:-44px 14px 0;display:flex;flex-direction:column;gap:10px;position:relative;padding-bottom:16px}
{W} .sdv-hc{background:var(--sdv-s-surface)!important;border:1px solid var(--sdv-s-line)!important;border-radius:14px!important;padding:14px!important;text-align:left;display:flex!important;gap:12px;align-items:center;width:100%!important;cursor:pointer;color:var(--sdv-s-fg)!important;font-size:14px;line-height:1.35}
{W} .sdv-hc:hover{border-color:var(--sdv-s-line-strong)!important}
{W} .sdv-hc-ask{box-shadow:var(--sdv-s-chip)!important}
{W} .sdv-hc-ic{width:36px;height:36px;border-radius:10px;background:var(--sdv-s-soft);color:var(--sdv-s-accent);display:flex;align-items:center;justify-content:center;flex:none}
{W} .sdv-hc-ask .sdv-hc-ic{background:var(--sdv-brand);color:var(--sdv-on-brand)}
{W} .sdv-hc-t{flex:1;min-width:0}
{W} .sdv-hc b{display:block;font-weight:600}
{W} .sdv-hc small{display:block;color:var(--sdv-s-muted);font-size:12.5px}
{W} .sdv-hc-go{color:var(--sdv-s-muted)}
{W} .sdv-home-faq{background:var(--sdv-s-surface);border:1px solid var(--sdv-s-line);border-radius:14px;padding:4px 0}
{W} .sdv-home-faq h4{margin:0;padding:10px 14px 4px;font-size:12.5px;font-weight:500;color:var(--sdv-s-muted)}
{W} .sdv-home-faq button{width:100%!important;border:0!important;background:none!important;text-align:left;padding:10px 14px!important;display:flex!important;justify-content:space-between;align-items:center;gap:8px;color:var(--sdv-s-fg)!important;cursor:pointer;font-size:14px;border-radius:0!important}
{W} .sdv-home-faq button + button{border-top:1px solid var(--sdv-s-line)!important}
{W} .sdv-home-faq button:hover{background:var(--sdv-s-sand)!important;color:var(--sdv-s-accent)!important}
{W} .sdv-home-link{display:flex;align-items:center;gap:10px;padding:10px 14px;color:var(--sdv-s-fg)!important;text-decoration:none!important;font-size:14px;line-height:1.3}
{W} .sdv-home-link + .sdv-home-link{border-top:1px solid var(--sdv-s-line)}
{W} .sdv-home-link:hover,{W} .sdv-home-link:focus-visible{background:var(--sdv-s-sand);color:var(--sdv-s-accent)!important}
{W} .sdv-home-link .sdv-link-ic{width:28px;height:28px;border-radius:8px;background:var(--sdv-s-soft);color:var(--sdv-s-accent);display:flex;align-items:center;justify-content:center;flex:none}
{W} .sdv-home-link .sdv-link-t{flex:1;min-width:0}
{W} .sdv-home-link b{display:block;font-weight:500;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
{W} .sdv-home-link small{display:block;color:var(--sdv-s-muted);font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
{W} .sdv-home-link .sdv-link-go{color:var(--sdv-s-muted)}
{W} .sdv-home-more{font-size:0!important}
{W}.sdv-sahdev-style .sdv-link-card{background:var(--sdv-s-surface)!important;border-color:var(--sdv-s-line)!important;color:var(--sdv-s-fg)!important}
{W}.sdv-sahdev-style .sdv-link-card:hover{border-color:var(--sdv-s-accent)!important}
{W}.sdv-sahdev-style .sdv-link-card .sdv-link-ic{background:var(--sdv-s-soft)!important;color:var(--sdv-s-accent)!important}
{W}.sdv-sahdev-style .sdv-link-card small,{W}.sdv-sahdev-style .sdv-link-card .sdv-link-go{color:var(--sdv-s-muted)!important}
{W}.sdv-sahdev-style .sdv-cl-readonly-bar{background:var(--sdv-s-sand)!important;border-color:var(--sdv-s-line)!important;color:var(--sdv-s-muted)!important}
{W}.sdv-sahdev-style .sdv-cl-readonly-bar button{border-radius:9999px!important}
{W}.sdv-sahdev-style .sdv-cl-readonly-new{background:var(--sdv-brand)!important;color:var(--sdv-on-brand)!important}
{W}.sdv-sahdev-style .sdv-cl-readonly-dl{background:var(--sdv-s-surface)!important;color:var(--sdv-s-fg)!important;border-color:var(--sdv-s-line-strong)!important}
{W}.sdv-sahdev-style .sdv-agent-face{background:var(--sdv-s-ink)!important;color:var(--sdv-s-cream)!important}
{W}.sdv-theme-sahdev_ink .sdv-agent-face{background:var(--sdv-s-cream)!important;color:var(--sdv-s-ink)!important}
{L}.sdv-lt-sahdev_home{background:var(--sdv-brand)!important;color:var(--sdv-on-brand)!important;box-shadow:var(--sdv-s-chip),0 8px 18px -10px rgba(20,18,16,.5)!important}
{L}.sdv-lt-sahdev_home.sdv-launcher-circle{width:56px!important;height:56px!important;border-radius:50%!important;--sdv-orb:56px}
{L}.sdv-lt-sahdev_home.sdv-launcher-pill{border-radius:18px!important}

/* Side drawer: full-height panel, edge tab, scrim */
@media (min-width:769px){
{W}.sdv-theme-sahdev_drawer{top:0!important;bottom:0!important;{SIDE}:0!important;{OTHER}:auto!important;width:420px!important;max-width:100vw!important;height:100vh!important;max-height:none!important;border-radius:0!important;border:0!important;border-{OTHER}:1px solid var(--sdv-s-line)!important;box-shadow:0 0 0 100vmax rgba(20,18,16,.18)!important}
{W}.sdv-theme-sahdev_drawer #sdv-cl-expand-btn{display:none!important}
}
{W}.sdv-theme-sahdev_drawer .sdv-cl-header{padding:16px 12px 10px 20px!important}
{W}.sdv-theme-sahdev_drawer .sdv-cl-title{font-size:17px;letter-spacing:-.015em}
{W}.sdv-theme-sahdev_drawer .sdv-cl-messages{padding:20px 20px 8px}
{W}.sdv-theme-sahdev_drawer .sdv-cl-msg-user{background:var(--sdv-s-sand);color:var(--sdv-s-fg);border:1px solid var(--sdv-s-line)}
{W}.sdv-theme-sahdev_drawer .sdv-cl-msg-bot{background:none;border:0;padding:3px 0 0}
{L}.sdv-lt-sahdev_drawer{top:50%!important;bottom:auto!important;{SIDE}:0!important;{OTHER}:auto!important;transform:translateY(-50%)!important;writing-mode:vertical-rl;width:auto!important;height:auto!important;padding:16px 10px!important;border-radius:{TABR}!important;background:var(--sdv-s-ink)!important;color:var(--sdv-s-cream)!important;gap:10px!important;font-weight:500!important;font-size:14px!important;box-shadow:var(--sdv-s-chip)!important}
{L}.sdv-lt-sahdev_drawer:hover{transform:translateY(-50%) translateX({NUDGE})!important}
{L}.sdv-lt-sahdev_drawer{--sdv-orb:24px}

/* Ask bar: input at the bottom centre, the window opens in its place */
{L}.sdv-lt-sahdev_askbar{display:none!important}
html body #sdv-askbar{position:fixed;left:0;right:0;bottom:22px;margin:0 auto;width:min(580px,calc(100vw - 32px));display:flex;align-items:center;gap:10px;background:#ffffff;border:1px solid #ddd3c3;border-radius:16px;padding:7px 7px 7px 8px;box-shadow:var(--sdv-s-drop);z-index:2147483646;font-family:var(--sdv-s-sans);box-sizing:border-box;transition:border-color .15s}
html body #sdv-askbar:focus-within{border-color:var(--sdv-brand)}
html body #sdv-askbar .sdv-askbar-mark{--sdv-orb:30px;display:flex;align-items:center;justify-content:center;flex:none;margin-left:2px}
html body #sdv-askbar-input{flex:1!important;min-width:0!important;width:auto!important;border:0!important;outline:0!important;background:none!important;box-shadow:none!important;font:400 15px/1.4 var(--sdv-s-sans)!important;color:#141210!important;padding:6px 0!important;margin:0!important;height:auto!important}
html body #sdv-askbar-input::placeholder{color:#67615a}
html body #sdv-askbar-send{border:0!important;width:38px!important;height:38px!important;border-radius:10px!important;background:var(--sdv-brand)!important;color:var(--sdv-on-brand)!important;display:flex!important;align-items:center;justify-content:center;cursor:pointer;padding:0!important;margin:0!important;flex:none}
html body #sdv-client-chat-window.sdv-open ~ #sdv-askbar{display:none!important}
@media (min-width:769px){
{W}.sdv-theme-sahdev_askbar{left:0!important;right:0!important;margin:0 auto!important;bottom:22px!important;width:min(580px,calc(100vw - 32px))!important;height:min(var(--sdv-chat-h,620px),calc(100vh - 44px))!important;max-height:none!important}
{W}.sdv-theme-sahdev_askbar #sdv-cl-expand-btn{display:none!important}
}
@media (max-width:768px){
html body #sdv-askbar{bottom:12px;width:calc(100vw - 24px)}
}
{W}.sdv-theme-sahdev_askbar .sdv-cl-header{padding:8px 8px 8px 16px!important}
{W}.sdv-theme-sahdev_askbar .sdv-cl-title{font-size:13.5px}
{W}.sdv-theme-sahdev_askbar .sdv-cl-messages{padding:18px 22px 8px}
{W}.sdv-theme-sahdev_askbar .sdv-cl-msg-user{align-self:flex-start;background:none;color:var(--sdv-s-fg);font-size:16.5px;font-weight:600;letter-spacing:-.015em;padding:0;border-radius:0;max-width:none}
{W}.sdv-theme-sahdev_askbar .sdv-cl-msg-user .sdv-user-msg-body{font-size:16px;line-height:1.35}
{W}.sdv-theme-sahdev_askbar .sdv-cl-msg-user ~ .sdv-cl-msg-user{margin-top:10px;padding-top:16px;border-top:1px solid var(--sdv-s-line)}
{W}.sdv-theme-sahdev_askbar .sdv-cl-msg-bot{background:none;border:0;padding:0;max-width:none}
/* The live orb: chat button, Ask bar mark and the "writing an answer" indicator */
{L}[class*="sdv-lt-sahdev_"] .sdv-siri-orb-wrap,html body #sdv-askbar .sdv-siri-orb-wrap,{W}.sdv-sahdev-style .sdv-siri-orb-wrap{width:var(--sdv-orb,28px)!important;height:var(--sdv-orb,28px)!important;flex:none;pointer-events:none;cursor:inherit}
{L}[class*="sdv-lt-sahdev_"] .sdv-siri-orb,html body #sdv-askbar .sdv-siri-orb,{W}.sdv-sahdev-style .sdv-siri-orb{width:100%!important;height:100%!important}
{W}.sdv-sahdev-style .sdv-bot-header-badge{--sdv-orb:16px;display:flex;align-items:center;gap:6px}
/* many message orbs: hold them still, the header, button and writing orb stay live */
{W}.sdv-sahdev-style .sdv-bot-header-badge .sdv-siri-orb,{W}.sdv-sahdev-style .sdv-bot-header-badge .sdv-siri-orb-core,{W}.sdv-sahdev-style .sdv-bot-header-badge .sdv-siri-orb-glow{animation:none!important}
{L}.sdv-lt-sahdev_ink.sdv-launcher-circle,{L}.sdv-lt-sahdev_home.sdv-launcher-circle{background:transparent!important;box-shadow:none!important}
{L}.sdv-lt-sahdev_ink.sdv-launcher-circle .sdv-siri-orb-wrap,{L}.sdv-lt-sahdev_home.sdv-launcher-circle .sdv-siri-orb-wrap{box-shadow:0 14px 30px -12px rgba(20,18,16,.55)}
{W}.sdv-sahdev-style .sdv-typing-orb{--sdv-orb:28px;padding:2px 0}
{W}.sdv-sahdev-style .sdv-typing-orb .sdv-siri-orb{animation-duration:1.1s!important;filter:brightness(1.3) saturate(1.25)!important}
{W}.sdv-sahdev-style .sdv-typing-orb .sdv-siri-orb-core{animation-duration:1.6s!important}
{W}.sdv-sahdev-style .sdv-typing-orb .sdv-siri-orb-glow{animation-duration:1.3s!important}
@media (prefers-reduced-motion:reduce){
html body .sdv-siri-orb,html body .sdv-siri-orb-core,html body .sdv-siri-orb-glow{animation:none!important}
}
CSS;
}
