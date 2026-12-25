<?php
/**
 * Offline regression: a ticket's pictures as the AI gets them (TicketDataExtractor::pictureUrl, 6.10.72).
 * - A large screenshot is drawn again at most ClientAiImages::SIDE pixels on the longest side, so the request
 *   to Sahdev Cloud stays small and costs fewer AI tokens.
 * - A file that is not a PNG, JPEG, WebP or GIF picture is never sent, whatever its name says.
 * - The pictures of one ticket together stay under ClientAiImages::SEND_BUDGET: one more is left out.
 * The real classes; no database is needed.
 *
 *   php -d extension=gd scratch/test_ticket_pictures.php
 */

define('WHMCS', true);
if (!function_exists('imagecreatetruecolor') || !class_exists('finfo')) { echo "SKIP: this PHP has no GD or fileinfo\n"; exit(0); }
error_reporting(E_ALL);
require dirname(__DIR__) . '/lib/ClientAiImages.php';
require dirname(__DIR__) . '/lib/TicketDataExtractor.php';

use SahdevCloud\Lib\ClientAiImages;
use SahdevCloud\Lib\TicketDataExtractor;

$failed = 0;
$checks = 0;
function check(bool $ok, string $what): void
{
    global $failed, $checks;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    $checks++;
    $failed += $ok ? 0 : 1;
}

/** A picture of random dots (it does not compress well, like a photo), as PNG or JPEG bytes. */
function noise(int $w, int $h, string $as = 'png'): string
{
    $img = imagecreatetruecolor($w, $h);
    mt_srand(7);
    for ($i = 0; $i < 60000; $i++) {
        imagefilledrectangle($img, $x = mt_rand(0, $w - 1), $y = mt_rand(0, $h - 1), $x + 6, $y + 6, imagecolorallocate($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
    }
    ob_start();
    $as === 'png' ? imagepng($img) : imagejpeg($img, null, 95);
    imagedestroy($img);

    return (string) ob_get_clean();
}

$class = new ReflectionClass(TicketDataExtractor::class);
$method = $class->getMethod('pictureUrl');
$method->setAccessible(true);
$fresh = function () use ($class) { return $class->newInstanceWithoutConstructor(); };
$size = function (?string $url): array {
    $info = $url !== null ? @getimagesizefromstring((string) base64_decode(substr($url, strpos($url, ',') + 1))) : false;

    return $info ? [(int) $info[0], (int) $info[1], (string) $info['mime']] : [0, 0, ''];
};

// A large screenshot comes out small.
$big = noise(3000, 1500);
$url = $method->invoke($fresh(), $big);
[$w, $h, $mime] = $size($url);
check($url !== null && $w === ClientAiImages::SIDE && $h === ClientAiImages::SIDE / 2, "a 3000 x 1500 screenshot is drawn again {$w} x {$h}");
check($url !== null && strpos($url, 'data:' . $mime . ';base64,') === 0 && in_array($mime, ['image/png', 'image/jpeg'], true), 'it is sent as the PNG or JPEG it now is');
check($url !== null && strlen($url) < strlen($big), 'it is smaller than the file (' . strlen($big) . ' bytes -> ' . strlen((string) $url) . ' characters)');

// A small picture keeps its size.
[$w, $h] = $size($method->invoke($fresh(), noise(400, 300, 'jpg')));
check($w === 400 && $h === 300, 'a small picture is not made larger');

// Not a picture: never sent.
check($method->invoke($fresh(), '<?php echo "x";') === null, 'a script named like a picture is not sent');
check($method->invoke($fresh(), '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>') === null, 'an SVG is not sent');
check($method->invoke($fresh(), '') === null, 'an empty file is not sent');

// One ticket's pictures together stay under the budget.
$one = $fresh();
$taken = 0;
$sent = 0;
for ($i = 0; $i < 40; $i++) {
    $u = $method->invoke($one, $big);
    if ($u === null) {
        break;
    }
    $sent++;
    $taken += strlen($u);
}
check($sent >= 1 && $sent < 40 && $taken <= ClientAiImages::SEND_BUDGET, "a ticket's pictures stop at the budget ({$sent} sent, {$taken} of " . ClientAiImages::SEND_BUDGET . ' characters)');

echo $failed ? "FAIL: {$failed} of {$checks} ticket picture checks\n" : "PASS: all {$checks} ticket picture checks\n";
exit($failed ? 1 : 0);
