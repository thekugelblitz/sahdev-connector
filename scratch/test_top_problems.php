<?php
/**
 * Top problems (lib/TopProblems.php): topic keys and labels, offline.
 *
 *   php scratch/test_top_problems.php
 */
namespace {
    define('WHMCS', true);
    require __DIR__ . '/../lib/WhmcsTicketTagHelper.php';
    require __DIR__ . '/../lib/TopProblems.php';

    use SahdevCloud\Lib\TopProblems;

    $fail = 0;
    function check($ok, $what) { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n"; if (!$ok) $fail++; }

    check(TopProblems::key(['ai-needs-human', 'ai-email-delivery'], 'Support', 'x') === 'tag:email-delivery', 'first topic tag wins, needs-human skipped');
    check(TopProblems::key([], 'Billing', 'Urgent: please help with invoice #123') === 'subject:Billing|invoice', 'subject word skips filler and numbers');
    check(TopProblems::key([], 'Billing', 'Help!') === 'subject:Billing|', 'no useful word: department only');
    check(TopProblems::key([], 'Support', 'SSL ERROR on site') === TopProblems::key([], 'Support', 'ssl error'), 'case does not split a topic');
    check(TopProblems::label('tag:email-delivery') === 'Email delivery', 'tag label in words');
    check(TopProblems::label('subject:Billing|invoice') === 'Billing: invoice', 'subject label');
    check(TopProblems::label('subject:Billing|') === 'Billing', 'department-only label');

    echo $fail ? "\n$fail failed\n" : "\nall passed\n";
    exit($fail ? 1 : 0);
}
