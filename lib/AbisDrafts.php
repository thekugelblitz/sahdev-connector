<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/Abis.php';
require_once __DIR__ . '/AbisCopy.php';
require_once __DIR__ . '/AbisCards.php';
require_once __DIR__ . '/AbisFacts.php';

/**
 * ABIS content drafts: what clients keep asking about and no knowledge base article covers, and a first draft
 * of an article, a predefined reply or a blog post written from how staff really solved those tickets.
 *
 * A draft is text for a person to read, correct and paste where it belongs. ABIS saves nothing into WHMCS.
 */
final class AbisDrafts
{
    const KINDS = ['article' => 'Knowledge base article', 'reply' => 'Predefined reply', 'blog' => 'Blog post'];
    /** Solved tickets a draft is written from. */
    const CARDS = 12;
    const TIMEOUT = 40;

    /** Topics by how many tickets they have, each with the article or predefined reply that seems to cover it. */
    public static function topics(): array
    {
        if (!Abis::get('cards_made')) {
            return [];
        }
        $have = [];
        foreach (['kb_articles' => ['title', 'article'], 'predefined_replies' => ['name', 'reply']] as $table => $pair) {
            if (!AbisFacts::has($table)) {
                continue;
            }
            foreach (AbisFacts::rows('SELECT `' . $pair[0] . '` AS t FROM ' . Abis::t($table)) as $row) {
                $have[] = [$pair[1], (string) $row->t, mb_strtolower((string) $row->t)];
            }
        }
        $out = [];
        foreach (AbisFacts::rows('SELECT `topic` AS t, COUNT(*) AS n, SUM(`solved`) AS s FROM ' . Abis::t('cards') . " WHERE `state` = 'done' AND `topic` <> '' GROUP BY `topic` ORDER BY n DESC LIMIT 40") as $row) {
            $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $row->t)), function ($w) { return mb_strlen($w) >= 3; });
            $covered = ['article' => '', 'reply' => ''];
            foreach ($have as $h) {
                $all = (bool) $words;
                foreach ($words as $word) {
                    $all = $all && mb_strpos($h[2], $word) !== false;
                }
                if ($all && $covered[$h[0]] === '') {
                    $covered[$h[0]] = $h[1];
                }
            }
            $out[] = ['topic' => (string) $row->t, 'tickets' => (int) $row->n, 'solved' => (int) $row->s, 'article' => $covered['article'], 'reply' => $covered['reply']];
        }

        return $out;
    }

    /** A first draft: {title, body, tickets: ids it was written from, model}. */
    public static function draft(string $topic, string $as): array
    {
        $topic = trim(mb_substr($topic, 0, 120));
        if ($topic === '' || !isset(self::KINDS[$as])) {
            return ['status' => 'error', 'code' => 'bad_request', 'message' => 'Choose a topic and what to draft.'];
        }
        $cards = AbisCards::search($topic, self::CARDS, true);
        if (count($cards) < 2) {
            return ['status' => 'error', 'code' => 'too_few', 'message' => 'There are not yet 2 solved tickets on this topic to write from.'];
        }
        try {
            $answer = Cloud\CloudProvider::current()->abis('draft', ['as' => $as, 'topic' => $topic, 'facts' => array_map([AbisCards::class, 'fact'], $cards)], self::TIMEOUT);
        } catch (\Throwable $e) {
            return ['status' => 'error', 'code' => 'ai_failed', 'message' => 'The AI did not write the draft: ' . mb_substr((string) preg_replace('/\s+/', ' ', $e->getMessage()), 0, 200)];
        }
        $body = trim((string) ($answer['body'] ?? ''));
        if ($body === '') {
            return ['status' => 'error', 'code' => 'ai_failed', 'message' => 'The AI returned no draft. Try again.'];
        }

        return ['status' => 'success', 'as' => $as, 'topic' => $topic, 'title' => trim((string) ($answer['title'] ?? $topic)), 'body' => $body,
            'tickets' => array_map(function ($c) { return $c['id']; }, $cards), 'model' => (string) ($answer['model'] ?? '')];
    }
}
