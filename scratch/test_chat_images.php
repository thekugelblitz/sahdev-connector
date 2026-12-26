<?php
/**
 * Offline regression: pictures in the website live chat, both ways (lib/ChatImages.php, 6.10.88).
 * - The setting client_chat_images decides who may attach one: off, clients (signed-in customers, the default) or
 *   everyone. Anything else reads as the default. Off stops staff too.
 * - Only real pictures are taken, at most 3 a message, with a daily cap per chat for each side; each is drawn again.
 * - A picture is given only to the visitor whose chat it is (the client, or the guest's visitor token) and to staff;
 *   never from another chat, and never from a deleted message.
 * - Only the visitor's pictures go to the AI.
 * - The new actions are registered everywhere an action must be; the visitor's one is POST only.
 *
 *   php -d extension=gd scratch/test_chat_images.php
 */
require __DIR__ . '/copilot_fixture.php';
if (!function_exists('imagecreatetruecolor') || !class_exists('finfo')) { echo "SKIP: this PHP has no GD or fileinfo\n"; exit(0); }

use WHMCS\Database\Capsule;
use SahdevCloud\Lib\ChatImages;
use SahdevCloud\Lib\ClientAiImages;

error_reporting(E_ALL);
set_error_handler(function ($level, $message, $file, $line) {
    if ($level & error_reporting()) throw new ErrorException($message, 0, $level, $file, $line);
});
$checks = 0;
function expect($condition, $message) { global $checks; $checks++; if (!$condition) throw new RuntimeException($message); }
function png(int $w, int $h): string
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 250, 250, 250));
    imagestring($im, 5, 10, 10, 'Error 508', imagecolorallocate($im, 20, 20, 20));
    ob_start();
    imagepng($im);

    return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
}
function mode(string $value): void { Capsule::$rows['tblsahdevcli_settings'] = [['id' => 1, 'client_chat_images' => $value]]; }
function message(int $sessionId, string $sender, array $images, array $more = []): int
{
    return Capsule::table('tblsahdevcli_chat_messages')->insertGetId($more + ['session_id' => $sessionId, 'sender_type' => $sender, 'message_text' => 'Picture attached.',
        'images_json' => json_encode($images), 'created_at' => date('Y-m-d H:i:s')]);
}

ClientAiImages::$dir = sys_get_temp_dir() . '/sahdev-chat-images-' . bin2hex(random_bytes(6));
$shot = png(2000, 900);
$guestToken = str_repeat('g', 32);
$guest = ['id' => 1, 'session_uuid' => 'chat_' . str_repeat('a', 32), 'session_type' => 'client_livechat', 'client_id' => 0, 'visitor_token' => $guestToken];
$client = ['id' => 2, 'session_uuid' => 'chat_' . str_repeat('b', 32), 'session_type' => 'client_livechat', 'client_id' => 7, 'visitor_token' => str_repeat('c', 32)];
Capsule::$rows['tblsahdevcli_chat_sessions'] = [$guest, $client];

// 1. The setting.
Capsule::$rows['tblsahdevcli_settings'] = [['id' => 1]];
expect(ChatImages::mode() === 'clients', 'With nothing saved, signed-in customers only');
expect(ChatImages::visitorMay(7) && !ChatImages::visitorMay(null) && !ChatImages::visitorMay(0) && ChatImages::staffMay(), 'Default: customers and staff may, guests may not');
mode('everyone');
expect(ChatImages::visitorMay(null) && ChatImages::visitorMay(7) && ChatImages::staffMay(), 'Everyone: guests may too');
mode('off');
expect(!ChatImages::visitorMay(7) && !ChatImages::visitorMay(null) && !ChatImages::staffMay(), 'Off: nobody may, staff included');
mode('<anything>');
expect(ChatImages::mode() === 'clients' && !ChatImages::visitorMay(null), 'An unknown value reads as the default, never as everyone');

// 2. What is taken.
mode('clients');
$no = ChatImages::accept($guest, [$shot], false, null);
expect(!$no['ok'] && $no['images'] === [] && strpos($no['error'], 'cannot be added') !== false, 'A guest is refused while only customers may');
$one = ChatImages::accept($client, [$shot], false, 7);
expect($one['ok'] && count($one['images']) === 1 && max($one['images'][0]['w'], $one['images'][0]['h']) === ClientAiImages::SIDE, 'A customer picture is kept drawn again, at most ' . ClientAiImages::SIDE . ' px');
$picId = $one['images'][0]['id'];
$file = ClientAiImages::path(ChatImages::key($client['session_uuid']), $picId);
expect($file !== null && strpos($file, ClientAiImages::$dir) === 0, 'It is kept in the guarded pictures folder, under a name made from the chat');
expect(ChatImages::accept($client, [], false, 7) === ['ok' => true, 'error' => '', 'images' => []], 'No pictures is fine');
expect(!ChatImages::accept($client, [$shot, $shot, $shot, $shot], false, 7)['ok'], 'More than ' . ClientAiImages::PER_MESSAGE . ' in one message is refused');
expect(!ChatImages::accept($client, ['data:image/png;base64,' . base64_encode('<?php echo 1; ?>')], false, 7)['ok'], 'A file that is not a picture is refused');
expect(!ChatImages::accept($client, ['https://example.test/x.png'], false, 7)['ok'], 'An address is refused: only picture data is taken');
$staff = ChatImages::accept($guest, [$shot], true);
expect($staff['ok'] && count($staff['images']) === 1, 'Staff may send a picture to a guest while guests may not send one');
mode('off');
expect(!ChatImages::accept($client, [$shot], false, 7)['ok'] && !ChatImages::accept($guest, [$shot], true)['ok'], 'Off refuses both sides');

// 3. The daily cap per chat, each side counted apart.
mode('clients');
Capsule::$rows['tblsahdevcli_chat_messages'] = [];
$userMsg = message(2, 'user', $one['images']);
for ($i = 0; $i < ChatImages::VISITOR_DAY - 1; $i++) message(2, 'user', [['id' => str_repeat('0', 24)]]);
expect(ChatImages::usedToday(2, false) === ChatImages::VISITOR_DAY && ChatImages::usedToday(2, true) === 0, 'Pictures are counted per chat and per side');
$full = ChatImages::accept($client, [$shot], false, 7);
expect(!$full['ok'] && strpos($full['error'], 'most pictures for today') !== false, 'The visitor cap is held');
expect(ChatImages::accept($client, [$shot], true)['ok'], 'Staff still may in that chat');

// 4. Who gets a picture.
$staffMsg = message(1, 'staff', $staff['images']);
$staffPic = $staff['images'][0]['id'];
expect(ChatImages::visitorFile($client['session_uuid'], '', 7, $picId) === $file, 'The customer gets a picture of their own chat');
expect(ChatImages::visitorFile($client['session_uuid'], $client['visitor_token'], null, $picId) === null, 'A guest does not get a customer chat picture, even with its token');
expect(ChatImages::visitorFile($client['session_uuid'], '', 8, $picId) === null, 'Another customer does not get it');
expect(ChatImages::visitorFile($guest['session_uuid'], $guestToken, null, $staffPic) !== null, 'A guest gets the picture staff sent them');
expect(ChatImages::visitorFile($guest['session_uuid'], str_repeat('x', 32), null, $staffPic) === null && ChatImages::visitorFile($guest['session_uuid'], '', null, $staffPic) === null, 'Not with another or an empty visitor token');
expect(ChatImages::visitorFile($guest['session_uuid'], $guestToken, null, $picId) === null, 'A picture of another chat is never given');
expect(ChatImages::visitorFile($guest['session_uuid'], $guestToken, null, '../../etc/passwd') === null, 'A made-up picture name is never given');
expect(ChatImages::staffFile($client['session_uuid'], $picId) === $file && ChatImages::staffFile($guest['session_uuid'], $picId) === null, 'Staff get a picture only from the chat that holds it');
expect(ChatImages::staffFile('chat_' . str_repeat('z', 32), $picId) === null, 'No chat, no picture');
$app = ChatImages::forApp((int) $client['id'], $picId);
expect($app['status'] === 'success' && base64_decode($app['data']) === file_get_contents($file) && in_array($app['type'], ['image/png', 'image/jpeg'], true), 'The staff app gets the picture as text it can decode');
expect(ChatImages::forApp((int) $guest['id'], $picId)['status'] === 'error' && ChatImages::forApp(0, $picId)['status'] === 'error' && ChatImages::forApp((int) $client['id'], '../../etc/passwd')['status'] === 'error', 'The staff app gets no picture of another chat, of no chat, or by a made-up name');

// 5. A deleted message shows no picture.
$row = Capsule::table('tblsahdevcli_chat_messages')->where('id', $staffMsg)->first();
expect(ChatImages::ids($row) === [$staffPic], 'A message lists its picture names');
Capsule::table('tblsahdevcli_chat_messages')->where('id', $staffMsg)->update(['is_deleted' => 1]);
$row = Capsule::table('tblsahdevcli_chat_messages')->where('id', $staffMsg)->first();
expect(ChatImages::ids($row) === [], 'A deleted message lists none');
expect(ChatImages::visitorFile($guest['session_uuid'], $guestToken, null, $staffPic) === null && ChatImages::staffFile($guest['session_uuid'], $staffPic) === null, 'Its picture is no longer given to anyone');

// 6. Only the visitor's pictures go to the AI.
$forAi = ChatImages::forModel($client['session_uuid'], [
    (object) ['id' => 90, 'sender_type' => 'staff', 'images_json' => json_encode($one['images'])],
    (object) ['id' => $userMsg, 'sender_type' => 'user', 'images_json' => json_encode($one['images'])],
]);
expect(array_keys($forAi) === [$userMsg] && strpos($forAi[$userMsg][0], 'data:image/') === 0, 'The visitor picture goes to the AI as picture data; a staff picture does not');

// 7. The actions are registered where an action must be, and the widget and console are wired.
$ajax = file_get_contents(__DIR__ . '/../ajax.php');
expect(substr_count($ajax, "'admin_live_console_image'") >= 5, 'The staff picture action is allowed, readable by GET, guarded by the live chat permission and handled');
expect(strpos($ajax, "'admin_live_console_image'            => \\SahdevCloud\\Lib\\PermissionService::PERM_CLIENT_CHAT_MANAGE") !== false, 'It needs the live chat permission');
expect(preg_match('/\$isClientChatAction = in_array\(\$action, \[[^\]]*\'client_chat_image\'/s', $ajax) === 1, 'The visitor picture action is a live chat action');
$visitor = substr($ajax, strpos($ajax, "if (\$action === 'client_chat_image')"), 700);
expect(strpos($visitor, "\$_SERVER['REQUEST_METHOD'] === 'POST'") !== false && strpos($visitor, '$_POST[\'i\']') !== false && strpos($visitor, '$_GET') === false, 'It is POST only: the visitor token never travels in an address');
expect(preg_match('/\$getAllowedActions = \[[^\]]*client_chat_image/s', $ajax) === 0, 'It is not in the GET list');
expect(strpos($ajax, 'ChatImages::visitorMay($clientId)') !== false && strpos($ajax, "'chat_pictures', 30, 86400") !== false, 'A message with pictures is checked against the setting and a daily cap across chats');
$hooks = file_get_contents(__DIR__ . '/../hooks.php');
expect(strpos($hooks, "ChatImages::visitorMay(empty(\$vars['is_embed']) ? \$clientId : 0)") !== false && strpos($hooks, '{$attachHtml}') !== false, 'The widget shows the button only to visitors who may send a picture');
expect(strpos($hooks, "form.append('images', JSON.stringify(pics))") !== false && substr_count($hooks, 'sdvShowPictures(') >= 4, 'The widget sends pictures and shows them wherever messages arrive');
$console = file_get_contents(__DIR__ . '/../ui/live-console.js');
expect(strpos($console, 'params.images = JSON.stringify(sentPics)') !== false && strpos($console, 'SahdevChatPictures.show(el, m.images, pictureUrl)') !== false, 'The staff console sends and shows pictures');
$page = file_get_contents(__DIR__ . '/../lib/LiveConsolePage.php');
expect(strpos($page, 'ChatImages::staffMay()') !== false && strpos($page, "chat-pictures.js") !== false, 'The console shows its button only while pictures are on');
$js = file_get_contents(__DIR__ . '/../ui/chat-pictures.js');
expect(strpos($js, '=>') === false && strpos($js, 'const ') === false && strpos($js, '</script') === false, 'The shared script stays plain ES5 and safe to place in a page');

ClientAiImages::remove(ChatImages::key($client['session_uuid']));
ClientAiImages::remove(ChatImages::key($guest['session_uuid']));
echo "PASS: all {$checks} checks\n";
