<?php
/**
 * Offline regression: screenshots staff give Ops Copilot (lib/CopilotImages.php, 6.10.80).
 * - Only real PNG, JPEG, WebP and GIF pictures are taken, at most 3 a message and CopilotImages::PER_DAY a day per
 *   staff member; each is drawn again and kept outside the web root. A refused message records nothing.
 * - The pictures go to Sahdev Cloud as picture parts of the staff member's own message, the newest only.
 * - A picture is shown only to the staff member whose thread it is, and goes when the thread is deleted.
 * - The new AJAX action is registered everywhere an action must be, and reads only.
 *
 *   php -d extension=gd scratch/test_copilot_images.php
 */
require __DIR__ . '/copilot_fixture.php';
if (!function_exists('imagecreatetruecolor') || !class_exists('finfo')) { echo "SKIP: this PHP has no GD or fileinfo\n"; exit(0); }

use WHMCS\Database\Capsule;
use SahdevCloud\Lib\ChatService;
use SahdevCloud\Lib\ClientAiImages;
use SahdevCloud\Lib\CopilotImages;
use SahdevCloud\Lib\MobileCopilot;
use SahdevCloud\Lib\CopilotHttpFixture as Http;

error_reporting(E_ALL);
set_error_handler(function ($level, $message, $file, $line) {
    if ($level & error_reporting()) throw new ErrorException($message, 0, $level, $file, $line);
});
$checks = 0;
function expect($condition, $message) { global $checks; $checks++; if (!$condition) throw new RuntimeException($message); }
function reply($content) { return ['status' => 'success', 'content' => $content, 'tool_calls' => []]; }
function png(int $w, int $h): string
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 250, 250, 250));
    imagestring($im, 5, 10, 10, 'Error 508', imagecolorallocate($im, 20, 20, 20));
    ob_start();
    imagepng($im);

    return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
}
function messages() { return Capsule::$rows['tblsahdevcli_chat_messages'] ?? []; }
function sent(int $i): array { return json_decode((string) (Http::$requests[$i]->options[CURLOPT_POSTFIELDS] ?? '{}'), true) ?: []; }

ClientAiImages::$dir = sys_get_temp_dir() . '/sahdev-copilot-images-' . bin2hex(random_bytes(6));
$shot = png(2000, 900);

// 1. What the request field may hold.
expect(CopilotImages::posted(null) === [] && CopilotImages::posted('') === [], 'No field means no pictures');
expect(CopilotImages::posted('not json') === null && CopilotImages::posted('"text"') === null && CopilotImages::posted(['x']) === null, 'Anything that is not a JSON list is refused');
expect(CopilotImages::posted(json_encode(['a' => $shot])) === [$shot], 'A list of data: URLs is taken');
// 6.10.81: a real WHMCS escapes quotes in posted values; 6.10.80 refused every screenshot there.
expect(CopilotImages::posted(htmlspecialchars(json_encode([$shot]), ENT_QUOTES)) === [$shot], 'A list WHMCS has escaped is taken too');

// 2. A message with a screenshot: kept redrawn and small, sent to Cloud as a picture part of the staff message.
Http::$responses = [reply('The page shows error 508.')];
$one = ChatService::handleAdminMessage(1, '', 'What does this say?', [], [$shot]);
expect(!empty($one['success']) && $one['reply'] === 'The page shows error 508.', 'A message with a screenshot is answered');
$row = messages()[0];
$kept = json_decode((string) $row['images_json'], true);
expect(count($kept) === 1 && preg_match('/^[a-f0-9]{24}$/', $kept[0]['id']) && max($kept[0]['w'], $kept[0]['h']) === ClientAiImages::SIDE, 'The screenshot is kept drawn again, at most ' . ClientAiImages::SIDE . ' pixels');
$file = ClientAiImages::path(CopilotImages::key($one['session_uuid']), $kept[0]['id']);
expect($file !== null && strpos($file, ClientAiImages::$dir) === 0 && is_file(ClientAiImages::$dir . '/.htaccess'), 'It is kept in the guarded pictures folder');
$body = sent(count(Http::$requests) - 1);
$content = $body['messages'][0]['content'] ?? null;
expect(is_array($content) && $content[0] === ['type' => 'text', 'text' => 'What does this say?'] && ($content[1]['type'] ?? '') === 'image_url'
    && preg_match('#^data:image/(png|jpeg);base64,#', $content[1]['image_url']['url']), 'Sahdev Cloud gets the text and the picture as parts of the staff message');
expect(strlen($content[1]['image_url']['url']) < strlen($shot), 'The picture sent is the small one, not the upload');

// 3. Text-only messages are sent as plain text, as before.
Http::$responses = [reply('Sure.')];
ChatService::handleAdminMessage(1, $one['session_uuid'], 'Thanks');
$body = sent(count(Http::$requests) - 1);
expect(is_array($body['messages'][0]['content']) && $body['messages'][2]['content'] === 'Thanks', 'A later text message is plain text; the screenshot still goes along with its own message');

// 4. Only the newest messages carry their pictures again: an older one becomes a note.
for ($i = 0; $i < 2; $i++) {
    Http::$responses = [reply('Ok ' . $i)];
    ChatService::handleAdminMessage(1, $one['session_uuid'], 'More ' . $i);
}
$body = sent(count(Http::$requests) - 1);
expect(is_string($body['messages'][0]['content']) && strpos($body['messages'][0]['content'], '1 screenshot(s) were attached here, not sent again.') !== false
    && strpos(json_encode($body), 'image_url') === false, 'An older screenshot is not sent again: the AI gets a note');

// 5. Refused: not a picture, a file that only claims to be one, too many, a link. Nothing is recorded.
$before = count(messages());
$requests = count(Http::$requests);
foreach ([
    'a script named as a picture' => ['data:image/png;base64,' . base64_encode('<?php echo 1; ?>')],
    'an SVG' => ['data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')],
    'a link' => ['https://evil.test/x.png'],
    'four pictures' => [$shot, $shot, $shot, $shot],
    'something that is not text' => [['url' => $shot]],
] as $what => $urls) {
    $bad = ChatService::handleAdminMessage(1, $one['session_uuid'], 'Look', [], $urls);
    expect(empty($bad['success']) && $bad['error'] !== '' && count(messages()) === $before && count(Http::$requests) === $requests, "Refused and nothing recorded or sent: {$what}");
}
$fresh = ChatService::handleAdminMessage(1, '', 'Look', [], ['https://evil.test/x.png']);
expect(empty($fresh['success']) && count(Capsule::$rows['tblsahdevcli_chat_sessions']) === 1, 'A refused first message leaves no empty thread behind');

// 6. The daily limit counts this staff member's pictures of today, also in deleted threads; another staff member has their own.
Capsule::$rows['tblsahdevcli_chat_messages'][0]['images_json'] = json_encode(array_fill(0, CopilotImages::PER_DAY - 1, ['id' => 'x']));
expect(CopilotImages::usedToday(1) === CopilotImages::PER_DAY - 1 && CopilotImages::usedToday(2) === 0, 'Pictures are counted per staff member');
$over = CopilotImages::accept(1, $one['session_uuid'], [$shot, $shot]);
expect(!$over['ok'] && strpos($over['error'], 'for today') !== false, 'One more than the daily limit is refused');
expect(CopilotImages::accept(1, $one['session_uuid'], [$shot])['ok'], 'The last one of the day is still taken');
Capsule::$rows['tblsahdevcli_chat_messages'][0]['images_json'] = json_encode($kept);

// 7. Only the staff member whose thread it is gets the picture.
expect(ChatService::findAdminSession(2, $one['session_uuid']) === null, "Another staff member's request finds no thread, so no picture is sent");
expect(ClientAiImages::path(CopilotImages::key('copilot_' . str_repeat('0', 32)), $kept[0]['id']) === null, 'A picture id is no use with another thread');
expect(ClientAiImages::path(CopilotImages::key($one['session_uuid']), '../../../etc/passwd') === null, 'A path instead of a picture id finds nothing');

// 8. Deleting the thread deletes its pictures.
MobileCopilot::delete(1, $one['session_uuid']);
expect(!is_file($file) && !is_dir(dirname($file)), 'The pictures go with the thread');

// 9. The new action is registered where an action must be, and it reads only.
$ajax = (string) file_get_contents(dirname(__DIR__) . '/ajax.php');
expect(substr_count($ajax, "'copilot_send_message', 'copilot_image',") === 4, 'copilot_image is in the four action lists beside copilot_send_message');
expect(strpos($ajax, "'copilot_image'               => \\SahdevCloud\\Lib\\PermissionService::PERM_COPILOT_USE") !== false, 'copilot_image needs the Copilot permission');
expect(preg_match('/\$getAllowedActions = \[[^\]]*\'copilot_image\'/s', $ajax) === 1, 'copilot_image may be read with GET (an <img> cannot POST)');
expect(preg_match('/\$_POST\[\'images\'\]/', $ajax) === 1 && strpos($ajax, "\$_REQUEST['images']") === false && strpos($ajax, "\$_GET['images']") === false, 'Pictures are read from the POST body only');

@rmdir(ClientAiImages::$dir);
echo "PASS: all {$checks} checks\n";
