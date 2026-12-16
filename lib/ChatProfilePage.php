<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * 6.10.10: the "Chat profile" card on My Preferences: the photo live chat visitors see beside this admin, the
 * aliases they can join a chat as, the default pick, and a live preview of the visitor's chat header.
 * Logic and validation: ChatAgentProfile. Behaviour of the card: ui/chat-profile.js.
 */
final class ChatProfilePage
{
    /** Saves a posted card. @return array{0:string,1:string} [success message, error message] */
    public static function handlePost(int $adminId, array $post): array
    {
        $errors = [];
        $mode = (string) ($post['cp_photo_mode'] ?? 'initials');
        $url = trim((string) ($post['cp_photo_url'] ?? ''));
        if ($mode === 'url' && ChatAgentProfile::httpsUrl($url) === '') {
            $errors[] = 'Your picture address must start with https:// and be at most 500 characters.';
        }
        $ids = (array) ($post['cp_alias_id'] ?? []);
        $names = (array) ($post['cp_alias_name'] ?? []);
        $photos = (array) ($post['cp_alias_photo'] ?? []);
        $aliases = [];
        $seen = [];
        foreach ($names as $i => $rawName) {
            $rawName = trim((string) $rawName);
            $photo = trim((string) ($photos[$i] ?? ''));
            if ($rawName === '' && $photo === '') {
                continue; // an empty row
            }
            $n = count($aliases) + 1;
            $name = ChatAgentProfile::validName($rawName);
            if ($name === '') {
                $errors[] = 'Alias ' . $n . ': use 2 to 40 letters, digits, spaces and . - \' characters.';
                continue;
            }
            if (isset($seen[mb_strtolower($name)])) {
                $errors[] = 'Alias ' . $n . ': "' . $name . '" is already in the list.';
                continue;
            }
            $seen[mb_strtolower($name)] = true;
            $alias = ['id' => (string) ($ids[$i] ?? ''), 'name' => $name, 'photo_url' => '', 'gravatar_email' => ''];
            if ($photo !== '') {
                if (filter_var($photo, FILTER_VALIDATE_EMAIL) && strlen($photo) <= 190) {
                    $alias['gravatar_email'] = strtolower($photo);
                } elseif (ChatAgentProfile::httpsUrl($photo) !== '') {
                    $alias['photo_url'] = $photo;
                } else {
                    $errors[] = 'Alias ' . $n . ' (' . $name . '): the picture must be an https:// address or an email for its Gravatar.';
                    continue;
                }
            }
            $aliases[] = $alias;
        }
        if (count($aliases) > ChatAgentProfile::MAX_ALIASES) {
            $errors[] = 'You can keep at most ' . ChatAgentProfile::MAX_ALIASES . ' aliases.';
        }
        if ($errors) {
            return ['', 'Your chat profile was not saved. ' . implode(' ', $errors)];
        }
        ChatAgentProfile::save($adminId, [
            'photo_mode' => $mode,
            'photo_url' => $url,
            'aliases' => $aliases,
            'join_as' => (string) ($post['cp_join_as'] ?? ChatAgentProfile::SELF),
        ]);

        return ['Your chat profile has been saved. It applies from the next chat you join or reply to.', ''];
    }

    public static function render(int $adminId, string $csrfToken, string $actionUrl): string
    {
        $profile = ChatAgentProfile::load($adminId);
        $identities = ChatAgentProfile::identities($adminId, $profile);
        $admin = Capsule::table('tbladmins')->where('id', $adminId)->first(['firstname', 'lastname', 'email']);
        $email = (string) ($admin->email ?? '');
        $self = [
            'name' => $identities[0]['name'],
            'gravatar' => ChatAgentProfile::gravatar($email),
        ];
        $brand = '#0d6efd';
        try {
            $c = (string) Capsule::table('tblsahdevcli_settings')->value('client_chat_brand_color');
            if (preg_match('/^#[0-9a-f]{3}([0-9a-f]{3})?$/i', $c)) {
                $brand = $c;
            }
        } catch (\Throwable $e) {
        }
        $aiName = ChatService::assistantName();
        $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
        $masked = preg_replace('/^(.).*(@.*)$/', '$1•••$2', $email);
        $row = function (array $a) use ($e) {
            $photo = $a['photo_url'] !== '' ? $a['photo_url'] : $a['gravatar_email'];
            $saved = $a['photo_url'] !== '' ? $a['photo_url'] : ChatAgentProfile::gravatar($a['gravatar_email']);
            return '<tr class="sdv-cp-row" data-saved-photo="' . $e($saved) . '" data-saved-email="' . $e($a['gravatar_email']) . '">'
                . '<td><input type="hidden" name="cp_alias_id[]" value="' . $e($a['id']) . '">'
                . '<label class="sr-only">Alias name</label><input type="text" class="form-control input-sm" name="cp_alias_name[]" value="' . $e($a['name']) . '" maxlength="40" pattern=".{2,40}" placeholder="e.g. Sam from Support" autocomplete="off"></td>'
                . '<td><label class="sr-only">Picture</label><input type="text" class="form-control input-sm" name="cp_alias_photo[]" value="' . $e($photo) . '" maxlength="500" placeholder="https://… or an email for Gravatar" autocomplete="off"></td>'
                . '<td class="text-right" style="white-space:nowrap"><button type="button" class="btn btn-default btn-sm" data-cp="preview" title="Preview this alias"><i class="fas fa-eye" aria-hidden="true"></i><span class="sr-only">Preview</span></button> '
                . '<button type="button" class="btn btn-default btn-sm" data-cp="remove" title="Remove this alias"><i class="fas fa-trash-alt" aria-hidden="true"></i><span class="sr-only">Remove</span></button></td></tr>';
        };
        $rows = '';
        foreach ($profile['aliases'] as $a) {
            $rows .= $row($a);
        }
        $template = $row(['id' => '', 'name' => '', 'photo_url' => '', 'gravatar_email' => '']);
        $config = ['self' => $self, 'max' => ChatAgentProfile::MAX_ALIASES, 'joinAs' => $profile['join_as'], 'aiName' => $aiName];

        ob_start();
        ?>
<style>
.sdv-cp-grid{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(260px,1fr);gap:24px;align-items:start}
@media (max-width:900px){.sdv-cp-grid{grid-template-columns:1fr}}
.sdv-cp-modes label{font-weight:400;margin-right:16px;display:inline-flex;align-items:center;gap:6px}
.sdv-cp-table td{vertical-align:middle!important}
.sdv-cp-count{opacity:.7;font-size:12px;margin-left:8px}
.sdv-cp-preview{position:sticky;top:12px;border-radius:14px;overflow:hidden;border:1px solid rgba(127,127,127,.25);background:#fff;color:#0f172a;box-shadow:0 12px 30px -18px rgba(15,23,42,.45)}
.sdv-cp-head{display:flex;align-items:center;gap:10px;padding:12px 14px;color:#fff;background:var(--sdv-cp-brand)}
.sdv-cp-face{width:36px;height:36px;border-radius:50%;flex:none;overflow:hidden;display:flex;align-items:center;justify-content:center;background:rgba(255,255,255,.22);color:#fff;font-weight:700;font-size:13px;position:relative}
.sdv-cp-face img{width:100%;height:100%;object-fit:cover;display:block}
.sdv-cp-face.is-small{width:18px;height:18px;font-size:8.5px;background:#2563eb}
.sdv-cp-name{font-weight:600;font-size:14.5px;line-height:1.2;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.sdv-cp-status{font-size:11.5px;opacity:.85}
.sdv-cp-status i{display:inline-block;width:7px;height:7px;border-radius:50%;background:#38bdf8;margin-right:5px;vertical-align:1px}
.sdv-cp-body{padding:14px;background:#f8fafc;display:flex;flex-direction:column;gap:10px;min-height:150px}
.sdv-cp-sys{font-size:11.5px;color:#64748b;text-align:center}
.sdv-cp-msg{align-self:flex-start;max-width:88%;background:#fff;border:1px solid #e2e8f0;border-radius:14px 14px 14px 5px;padding:9px 12px;font-size:13px;line-height:1.45}
.sdv-cp-msg b{display:flex;align-items:center;gap:6px;font-size:11.5px;margin-bottom:3px;color:#0f172a}
.sdv-cp-note{padding:10px 14px;font-size:12px;color:#475569;background:#fff;border-top:1px solid #e2e8f0}
.sdv-cp-note.is-warn{color:#92400e;background:#fffbeb}
</style>
<div class="panel panel-default" id="sdv-chat-profile" style="margin-bottom:20px;" data-config="<?php echo $e(json_encode($config)); ?>">
    <div class="panel-heading"><strong><i class="fas fa-id-badge" aria-hidden="true"></i> Live chat profile</strong></div>
    <div class="panel-body">
        <p class="text-muted" style="margin-top:0">How visitors see you when you join a live chat: in the chat header, beside your replies and in the transcript. Use an alias to keep your real name private; staff still see who sent each reply.</p>
        <form method="post" action="<?php echo $actionUrl; ?>" class="sdv-cp-grid">
            <?php echo $csrfToken; ?>
            <input type="hidden" name="save_chat_profile" value="1">
            <div>
                <div class="form-group">
                    <label>Your photo</label>
                    <div class="sdv-cp-modes" role="radiogroup" aria-label="Your photo">
                        <?php foreach (['initials' => 'Initials', 'gravatar' => 'Gravatar', 'url' => 'Picture address'] as $k => $l): ?>
                        <label><input type="radio" name="cp_photo_mode" value="<?php echo $k; ?>"<?php echo $profile['photo_mode'] === $k ? ' checked' : ''; ?>> <?php echo $l; ?></label>
                        <?php endforeach; ?>
                    </div>
                    <input type="url" class="form-control" name="cp_photo_url" id="sdv-cp-url" value="<?php echo $e($profile['photo_url']); ?>" maxlength="500" placeholder="https://example.com/me.jpg" style="max-width:520px;margin-top:8px;<?php echo $profile['photo_mode'] === 'url' ? '' : 'display:none;'; ?>">
                    <p class="help-block">Gravatar uses the picture linked to your admin email (<?php echo $e($masked); ?>). A picture that does not load shows your initials.</p>
                </div>

                <div class="form-group">
                    <label>Aliases <span class="sdv-cp-count" id="sdv-cp-count"></span></label>
                    <table class="table table-condensed sdv-cp-table" style="margin-bottom:8px">
                        <thead><tr><th>Name visitors see</th><th>Picture (optional)</th><th></th></tr></thead>
                        <tbody id="sdv-cp-rows"><?php echo $rows; ?></tbody>
                    </table>
                    <template id="sdv-cp-row-tpl"><?php echo $template; ?></template>
                    <button type="button" class="btn btn-default btn-sm" id="sdv-cp-add"><i class="fas fa-plus" aria-hidden="true"></i> Add alias</button>
                    <p class="help-block">2 to 40 letters, digits, spaces and . - ' characters. Up to <?php echo ChatAgentProfile::MAX_ALIASES; ?> aliases. With an email as the picture, visitors see that email's Gravatar.</p>
                </div>

                <div class="form-group">
                    <label for="sdv-cp-join">Join chats as</label>
                    <select class="form-control" name="cp_join_as" id="sdv-cp-join" style="max-width:360px">
                        <?php foreach ($identities as $who): ?>
                        <option value="<?php echo $e($who['key']); ?>"<?php echo $who['key'] === $profile['join_as'] ? ' selected' : ''; ?>><?php echo $e($who['name'] . ($who['alias'] ? ' (alias)' : ' (your name)')); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="help-block">The default in the Live Console's "Join as" list, and the name used when you join from an alert or the staff app. The Live Console remembers your last pick.</p>
                </div>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Save chat profile</button>
            </div>

            <div aria-live="polite">
                <div class="sdv-cp-preview" style="--sdv-cp-brand:<?php echo $e($brand); ?>">
                    <div class="sdv-cp-head">
                        <span class="sdv-cp-face" id="sdv-cp-face"></span>
                        <div style="min-width:0"><div class="sdv-cp-name" id="sdv-cp-name"></div><div class="sdv-cp-status"><i></i>Online &bull; Support agent</div></div>
                    </div>
                    <div class="sdv-cp-body">
                        <div class="sdv-cp-sys" id="sdv-cp-sys"></div>
                        <div class="sdv-cp-msg"><b><span class="sdv-cp-face is-small" id="sdv-cp-face-sm"></span><span id="sdv-cp-name-sm"></span></b>Hi, thanks for waiting. I'm here to help with your account.</div>
                    </div>
                    <div class="sdv-cp-note" id="sdv-cp-note">Preview: what the visitor sees.</div>
                </div>
            </div>
        </form>
    </div>
</div>
<script><?php echo file_get_contents(dirname(__DIR__) . '/ui/chat-profile.js'); ?></script>
        <?php

        return (string) ob_get_clean();
    }
}
