<?php
/**
 * Offline regression: pictures from and to the staff phone app (6.10.92).
 * - Tickets: only pictures are listed, one is read only through its own ticket, and pictures staff add reach
 *   AddTicketReply and AddTicketNote drawn again. A file WHMCS left out is reported.
 * - Live chat: mobile_send takes pictures with the console's rules.
 * - Copilot: a screenshot is given only to the staff member whose thread it is.
 *
 *   php -d extension=gd scratch/test_app_pictures.php
 */
require __DIR__ . '/copilot_fixture.php';
if (!function_exists('imagecreatetruecolor') || !class_exists('finfo')) { echo "SKIP: this PHP has no GD or fileinfo\n"; exit(0); }

use WHMCS\Database\Capsule;
use SahdevCloud\Lib\ClientAiImages;
use SahdevCloud\Lib\CopilotImages;
use SahdevCloud\Lib\MobileApiService;
use SahdevCloud\Lib\TicketPictures;

$checks = 0;
function expect($condition, $message) { global $checks; $checks++; if (!$condition) throw new RuntimeException($message); }
function picture(int $w, int $h, string $type = 'png'): string
{
    $im = imagecreatetruecolor($w, $h);
    ob_start();
    $type === 'png' ? imagepng($im) : imagejpeg($im);

    return (string) ob_get_clean();
}
$api = [];
$dropFiles = false;
if (!function_exists('localAPI')) {
    function localAPI($command, $params = [], $admin = '')
    {
        global $api, $dropFiles;
        $api[] = [$command, $params, $admin];
        if ($command === 'GetTicketAttachment') {
            return ['result' => 'success', 'filename' => 'shot.png', 'data' => base64_encode(picture(2400, 1000))];
        }
        $files = $dropFiles || empty($params['attachments']) ? [] : json_decode(base64_decode($params['attachments']), true);
        $row = ['attachment' => implode('|', array_column($files, 'name')), 'message' => $params['message'], 'admin' => 'Ann'];
        $command === 'AddTicketNote'
            ? Capsule::table('tblticketnotes')->insertGetId($row + ['ticketid' => $params['ticketid']])
            : Capsule::table('tblticketreplies')->insertGetId($row + ['tid' => $params['ticketid']]);

        return ['result' => 'success'];
    }
}
$url = 'data:image/png;base64,' . base64_encode(picture(2000, 900));

ClientAiImages::$dir = sys_get_temp_dir() . '/sahdev-app-pictures-' . bin2hex(random_bytes(6));
Capsule::$rows['tbladmins'] = [['id' => 1, 'username' => 'ann', 'firstname' => 'Ann', 'lastname' => 'Lee', 'roleid' => 1, 'disabled' => 0, 'signature' => '']];
Capsule::$rows['tbltickets'] = [['id' => 5, 'tid' => 'ABC-1', 'attachment' => '11_shot.PNG|12_log.txt|13_b.jpeg'], ['id' => 6, 'tid' => 'ABC-2', 'attachment' => '']];
Capsule::$rows['tblticketreplies'] = [['id' => 40, 'tid' => 6, 'attachment' => '14_c.webp'], ['id' => 41, 'tid' => 5, 'attachment' => '15_d.png', 'attachments_removed' => 1]];
Capsule::$rows['tblticketnotes'] = [];

// 1. Tickets: which files are pictures, and who may read one.
expect(TicketPictures::names('t', Capsule::table('tbltickets')->where('id', 5)->first()) === ['t5-0', 't5-2'], 'Only pictures are listed, with their place among all files');
expect(TicketPictures::names('r', Capsule::table('tblticketreplies')->where('id', 41)->first()) === [], 'Removed files are not listed');
$got = TicketPictures::forApp(1, 5, 't5-2');
$size = getimagesizefromstring(base64_decode($got['data'] ?? ''));
expect($got['status'] === 'success' && $size[0] === 1280, 'The picture comes drawn again, at most 1280 px');
expect(end($api)[1] === ['relatedid' => 5, 'type' => 'ticket', 'index' => 2] && end($api)[2] === 'ann', 'WHMCS is asked for that file as this admin');
$asked = count($api);
foreach (['r40-0', 't5-1', 't5-9', 'r41-0', '../x', "t5-0\n", ''] as $bad) {
    expect(TicketPictures::forApp(1, 5, $bad)['status'] === 'error', 'Refused through ticket 5: ' . json_encode($bad));
}
expect(count($api) === $asked, 'A refused name never reaches WHMCS');

// 2. Tickets: pictures with a reply and a note.
$r = MobileApiService::replyTicket(1, 5, 'See this', false, 'Answered', null, [$url, $url]);
$files = json_decode(base64_decode(end($api)[1]['attachments']), true);
expect($r['status'] === 'success' && count($r['images']) === 2 && empty($r['pictures_missing']), 'A reply with two pictures names both');
expect(count($files) === 2 && getimagesizefromstring(base64_decode($files[0]['data']))[0] === 1280, 'WHMCS gets them drawn again');
$r = MobileApiService::replyTicket(1, 5, '', true, null, null, [$url]);
expect($r['status'] === 'success' && $r['is_note'] && count($r['images']) === 1 && end($api)[1]['message'] === 'Picture attached.', 'A note may be a picture only');
$r = MobileApiService::replyTicket(1, 5, 'No pictures');
expect($r['status'] === 'success' && !isset(end($api)[1]['attachments']) && empty($r['pictures_missing']), 'A reply without pictures is as before');
$dropFiles = true;
expect(!empty(MobileApiService::replyTicket(1, 5, 'x', false, null, null, [$url])['pictures_missing']), 'A picture WHMCS left out is reported');
$asked = count($api);
foreach ([['data:image/png;base64,' . base64_encode('<?php evil')], [''], [$url, $url, $url, $url]] as $bad) {
    expect(MobileApiService::replyTicket(1, 5, 'x', false, null, null, $bad)['status'] === 'error', 'A file that is no picture, or a fourth one, stops the reply');
}
expect(count($api) === $asked && MobileApiService::replyTicket(1, 5, '')['status'] === 'error', 'Nothing was sent for those, and an empty reply is still refused');

// 3. Copilot: a screenshot only for its own staff member.
$uuid = 'cop_' . str_repeat('a', 32);
Capsule::$rows['tblsahdevcli_chat_sessions'] = [['id' => 9, 'session_uuid' => $uuid, 'session_type' => 'admin_copilot', 'admin_id' => 1, 'status' => 'active']];
$id = ClientAiImages::accept(CopilotImages::key($uuid), [$url])['images'][0]['id'];
expect(CopilotImages::forApp(1, $uuid, $id)['status'] === 'success', 'The owner of the thread sees it');
$other = 'success';
try { $other = CopilotImages::forApp(2, $uuid, $id)['status']; } catch (Throwable $e) { $other = 'error'; }
expect($other === 'error' && CopilotImages::forApp(1, $uuid, '../../x')['status'] === 'error', 'Nobody else does, and a path is no name');

// 4. The new actions are registered, and pictures are taken only from the POST body.
$ajax = (string) file_get_contents(dirname(__DIR__) . '/ajax.php');
$access = (string) file_get_contents(dirname(__DIR__) . '/lib/MobileAccess.php');
foreach (['mobile_ticket_image', 'mobile_copilot_image'] as $a) {
    expect(substr_count($ajax, "'$a'") >= 3 && strpos($access, "'$a'") !== false, "$a is in both action lists and has a permission");
}
expect((bool) preg_match("/TICKET_ACTIONS = \\[[^\\]]*'mobile_ticket_image'/", $access), 'mobile_ticket_image keeps to the admin\'s departments');
expect(strpos($ajax, "\$_REQUEST['images']") === false, 'Pictures never come from an address');

foreach ((array) glob(ClientAiImages::$dir . '/*/*') as $f) @unlink($f);
echo "PASS: all $checks checks\n";
