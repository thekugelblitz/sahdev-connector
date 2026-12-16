<?php
/**
 * Offline regression for the chat widget's Help & links buttons (client_chat_links, 6.10.10): parsing, the
 * allowed addresses (https, mailto:, tel:), the limit of 8 and escaping. No WHMCS, database or network.
 *
 *   php scratch/test_chat_links.php
 */
define('WHMCS', true);
require dirname(__DIR__) . '/lib/ClientChatStyles.php';

use SahdevCloud\Lib\ClientChatStyles as S;

$fails = 0;
$ok = function ($cond, $label) use (&$fails) {
    echo ($cond ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$cond) $fails++;
};

$raw = "faq|Billing questions|https://www.example.com/faq\r\n"
    . "help | Getting started | https://docs.example.com/start \n"
    . "Status page|https://status.example.com\n"
    . "link|Email us|mailto:support@example.com?subject=Hi\n"
    . "link|Call us|tel:+1 (555) 010-0100\n"
    . "\n"
    . "faq|No address|\n"
    . "evil|Bad kind|https://example.com\n"
    . "link|Script|javascript:alert(1)\n"
    . "link|Plain http|http://example.com\n"
    . "link|Data|data:text/html,<b>x</b>\n"
    . "link|Quote|https://example.com/\" onmouseover=\"x\n"
    . "link|Too|many|parts|https://example.com\n";
$links = S::links($raw);
$ok(count($links) === 5, 'five good lines kept, bad ones dropped (got ' . count($links) . ')');
$ok($links[0] === ['kind' => 'faq', 'label' => 'Billing questions', 'url' => 'https://www.example.com/faq'], 'faq line parsed');
$ok($links[1]['label'] === 'Getting started' && $links[1]['url'] === 'https://docs.example.com/start', 'spaces around parts trimmed');
$ok($links[2]['kind'] === 'link', 'a two-part line is a plain link');
$ok($links[3]['url'] === 'mailto:support@example.com?subject=Hi' && $links[4]['url'] === 'tel:+1(555)010-0100', 'mailto and tel allowed');
$ok(count(S::links(str_repeat("link|L|https://example.com\n", 12))) === S::MAX_LINKS, 'at most 8 links');
$ok(mb_strlen(S::links('link|' . str_repeat('x', 90) . '|https://example.com')[0]['label']) === 60, 'label cut to 60 characters');
$ok(S::links('') === [] && S::links(null) === [], 'empty setting: no links');

$html = S::linkHtml(['kind' => 'faq', 'label' => '<img src=x onerror=alert(1)> & "Q"', 'url' => 'https://www.example.com/faq?a=1&b=2'], 'sdv-home-link');
$ok(strpos($html, '<img') === false && strpos($html, '&lt;img src=x onerror=alert(1)&gt; &amp; &quot;Q&quot;') !== false, 'label escaped');
$ok(strpos($html, 'href="https://www.example.com/faq?a=1&amp;b=2"') !== false, 'address escaped in href');
$ok(strpos($html, 'target="_blank" rel="noopener noreferrer"') !== false && strpos($html, 'FAQ &middot; example.com') !== false, 'https opens in a new tab and shows its host');
$mail = S::linkHtml($links[3], 'x');
$ok(strpos($mail, 'target="_blank"') === false && strpos($mail, 'support@example.com') !== false, 'mailto stays in the tab and shows the address');

$home = S::homePanelHtml('Support', 'Hi', 'Chat with us', '', true, true, $links);
$ok(strpos($home, 'sdv-home-links') !== false && substr_count($home, 'sdv-home-link ') === 5, 'Home screen lists the links');
$ok(strpos($home, 'sdvcHomeMenu') !== false, 'Home screen has the menu button');

$hooks = file_get_contents(dirname(__DIR__) . '/hooks.php');
foreach (['sdv-hmenu-whatsapp', 'sdv-hmenu-links', 'sdv-cl-links-drawer', 'window.sdvcToggleLinks', 'window.sdvcOpenWhatsApp'] as $needle) {
    $ok(strpos($hooks, $needle) !== false, 'widget has ' . $needle);
}

echo $fails ? "\n{$fails} FAILED\n" : "\nAll chat link checks passed\n";
exit($fails ? 1 : 0);
