<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Staff live chat console (addonmodules.php?module=sahdevcloud&action=live_console). Markup only: the
 * behaviour is ui/live-console.js, the data comes from the admin_live_console_* actions in ajax.php.
 */
class LiveConsolePage
{
    public static function render(int $adminId, string $moduleLink): string
    {
        $admin = Capsule::table('tbladmins')->where('id', $adminId)->first(['firstname', 'lastname']);
        $adminName = $admin ? trim($admin->firstname . ' ' . $admin->lastname) : 'Staff';
        $settings = Capsule::table('tblsahdevcli_settings')->first();
        $standalone = !empty($_GET['standalone']);
        $config = [
            'ajax' => 'addonmodules.php?module=sahdevcloud&sahdev_act=ajax_handler',
            'popout' => $moduleLink . '&action=live_console&standalone=1',
            'adminId' => $adminId,
            'poll' => max(1, min(10, (int) ($settings->client_chat_console_poll_interval ?? 2))) * 1000,
            'sound' => !isset($settings->client_chat_sound_admin_alert) || !empty($settings->client_chat_sound_admin_alert),
            'soundType' => (string) ($settings->client_chat_sound_type ?? 'chime'),
            'alertDuration' => max(3, min(120, (int) ($settings->client_chat_alert_duration ?? 15))),
            'session' => trim((string) ($_GET['session_uuid'] ?? '')),
            'autoClaim' => !empty($_GET['auto_claim']),
            // 6.10.10: the AI's own name, and who this admin can join chats as (My Preferences > Chat profile)
            'aiName' => ChatService::assistantName(),
            'identities' => array_map(function ($who) {
                return ['key' => $who['key'], 'name' => $who['name'], 'alias' => $who['alias']];
            }, ChatAgentProfile::identities($adminId)),
            'joinAs' => ChatAgentProfile::load($adminId)['join_as'],
            'profileUrl' => $moduleLink . '&action=my_preferences#sdv-chat-profile',
        ];

        $departments = '';
        foreach (Capsule::table('tblticketdepartments')->orderBy('order', 'asc')->get(['id', 'name']) as $d) {
            $departments .= '<option value="' . (int) $d->id . '">' . DisplayText::label($d->name) . '</option>';
        }
        $ui = dirname(__DIR__) . '/ui/';

        ob_start();
        ?>
<style><?php echo file_get_contents($ui . 'live-console.css'); ?></style>
<div class="sahdev-page-container sdv-lc<?php echo $standalone ? ' is-standalone' : ''; ?>" id="liveConsoleApp" data-view="queue" data-config="<?php echo self::esc(json_encode($config)); ?>">
    <header class="sdv-lc-bar">
        <h2>Live chat</h2>
        <span class="sdv-lc-conn" id="sdv-lc-conn" role="status" data-state="connecting">Connecting…</span>
        <div class="sdv-lc-tools">
            <button type="button" class="btn btn-default btn-sm" id="sdv-lc-sound" aria-pressed="true"><i class="fas fa-volume-up" aria-hidden="true"></i> <span>Sound on</span></button>
            <a class="btn btn-default btn-sm" href="<?php echo self::esc($moduleLink); ?>&amp;action=mobile_app"<?php echo $standalone ? ' target="_blank" rel="noopener"' : ''; ?>><i class="fas fa-mobile-alt" aria-hidden="true"></i> Pair phone</a>
            <?php if ($standalone): ?>
            <button type="button" class="btn btn-default btn-sm" id="sdv-lc-close"><i class="fas fa-times" aria-hidden="true"></i> Close window</button>
            <?php else: ?>
            <button type="button" class="btn btn-default btn-sm" id="sdv-lc-popout"><i class="fas fa-external-link-alt" aria-hidden="true"></i> Pop out</button>
            <?php endif; ?>
        </div>
    </header>

    <div class="sdv-lc-body">
        <section class="sdv-lc-queue" aria-label="Conversations">
            <div class="sdv-lc-filters">
                <label class="sr-only" for="sdv-lc-search">Search conversations</label>
                <input type="search" id="sdv-lc-search" class="form-control" placeholder="Search name, email or site" autocomplete="off">
                <div class="sdv-lc-tabs" role="group" aria-label="Filter conversations">
                    <button type="button" data-filter="all" aria-pressed="true">All</button>
                    <button type="button" data-filter="summoned" aria-pressed="false">Waiting</button>
                    <button type="button" data-filter="taken_over" aria-pressed="false">Staff</button>
                    <button type="button" data-filter="active" aria-pressed="false">AI</button>
                    <button type="button" data-filter="closed" aria-pressed="false">History</button>
                </div>
            </div>
            <div class="sdv-lc-list" id="sdv-lc-list"><p class="sdv-lc-empty">Loading conversations…</p></div>
        </section>

        <section class="sdv-lc-chat" aria-label="Conversation">
            <header class="sdv-lc-head" id="sdv-lc-head" hidden>
                <button type="button" class="btn btn-default btn-sm sdv-lc-back" id="sdv-lc-back" aria-label="Back to conversations"><i class="fas fa-arrow-left" aria-hidden="true"></i></button>
                <div class="sdv-lc-who" id="sdv-lc-who"></div>
                <div class="sdv-lc-actions" id="sdv-lc-actions"></div>
            </header>
            <div class="sdv-lc-notice" id="sdv-lc-notice" role="status" hidden></div>
            <div class="sdv-lc-thread" id="sdv-lc-thread" role="log" aria-label="Messages" tabindex="0">
                <p class="sdv-lc-empty">Choose a conversation to read it. Visitors who asked for a person are at the top of the list.</p>
            </div>
            <button type="button" class="btn btn-primary btn-sm sdv-lc-jump" id="sdv-lc-jump" hidden>New messages</button>
            <form class="sdv-lc-composer" id="sdv-lc-composer" hidden>
                <div class="sdv-lc-popup" id="sdv-lc-popup" role="listbox" aria-label="Canned responses" hidden></div>
                <div id="sdv-lc-pics" hidden></div>
                <label class="sr-only" for="sdv-lc-input">Reply as <?php echo self::esc($adminName); ?></label>
                <textarea id="sdv-lc-input" class="form-control" rows="3" maxlength="20000" placeholder="Reply as <?php echo self::esc($adminName); ?>. Type / for canned responses." aria-controls="sdv-lc-popup"></textarea>
                <div class="sdv-lc-row">
                    <button type="button" class="btn btn-default btn-sm" id="sdv-lc-canned"><i class="fas fa-bolt" aria-hidden="true"></i> Canned responses</button>
                    <?php if (ChatImages::staffMay()) { // 6.10.85: a picture for the visitor ?><button type="button" class="btn btn-default btn-sm" id="sdv-lc-attach"><i class="fas fa-image" aria-hidden="true"></i> Add a picture</button><?php } ?>
                    <button type="button" class="btn btn-default btn-sm" id="sdv-lc-suggest"><i class="fas fa-magic" aria-hidden="true"></i> <span>Draft with AI</span></button>
                    <span class="sdv-lc-hint" id="sdv-lc-hint"></span>
                    <button type="submit" class="btn btn-primary" id="sdv-lc-send">Send</button>
                </div>
            </form>
        </section>

        <div class="sdv-lc-backdrop" id="sdv-lc-backdrop"></div>
        <aside class="sdv-lc-info" aria-label="Visitor and account">
            <div class="sdv-lc-infohead"><h3>Visitor</h3><button type="button" class="btn btn-default btn-sm" id="sdv-lc-info-close" aria-label="Close visitor details"><i class="fas fa-times" aria-hidden="true"></i></button></div>
            <div id="sdv-lc-info"><p class="sdv-lc-empty">Account, services and tickets show here.</p></div>
        </aside>
    </div>

    <dialog class="sdv-lc-dialog" id="sdv-lc-ticket" aria-labelledby="sdv-lc-ticket-t">
        <form method="dialog">
            <h3 id="sdv-lc-ticket-t">Convert to ticket</h3>
            <p class="help-block">The full transcript is added to the ticket.</p>
            <div class="form-group"><label for="sdv-lc-t-subject">Subject</label><input type="text" class="form-control" id="sdv-lc-t-subject" name="subject" maxlength="200" required></div>
            <div class="sdv-lc-cols">
                <div class="form-group"><label for="sdv-lc-t-dept">Department</label><select class="form-control" id="sdv-lc-t-dept" name="dept_id" required><?php echo $departments; ?></select></div>
                <div class="form-group"><label for="sdv-lc-t-prio">Priority</label><select class="form-control" id="sdv-lc-t-prio" name="priority"><option>Low</option><option selected>Medium</option><option>High</option></select></div>
            </div>
            <div class="sdv-lc-cols" id="sdv-lc-t-guest">
                <div class="form-group"><label for="sdv-lc-t-name">Visitor name</label><input type="text" class="form-control" id="sdv-lc-t-name" name="client_name" maxlength="120"></div>
                <div class="form-group"><label for="sdv-lc-t-email">Visitor email</label><input type="email" class="form-control" id="sdv-lc-t-email" name="client_email" maxlength="190"></div>
            </div>
            <p class="sdv-lc-error" role="alert" hidden></p>
            <div class="sdv-lc-foot"><button type="button" class="btn btn-default" data-close>Cancel</button><button type="submit" class="btn btn-primary">Create ticket</button></div>
        </form>
    </dialog>

    <dialog class="sdv-lc-dialog" id="sdv-lc-edit" aria-labelledby="sdv-lc-edit-t">
        <form method="dialog">
            <h3 id="sdv-lc-edit-t">Edit message</h3>
            <div class="form-group"><label for="sdv-lc-e-text">Message</label><textarea class="form-control" id="sdv-lc-e-text" name="message" rows="5" maxlength="20000" required></textarea></div>
            <p class="sdv-lc-error" role="alert" hidden></p>
            <div class="sdv-lc-foot"><button type="button" class="btn btn-default" data-close>Cancel</button><button type="submit" class="btn btn-primary">Save message</button></div>
        </form>
    </dialog>

    <dialog class="sdv-lc-dialog" id="sdv-lc-delete" aria-labelledby="sdv-lc-delete-t">
        <form method="dialog">
            <h3 id="sdv-lc-delete-t">Delete message</h3>
            <div class="radio"><label><input type="radio" name="mode" value="silent" checked> Remove it from the chat without a notice</label></div>
            <div class="radio"><label><input type="radio" name="mode" value="notify"> Replace it with a “message deleted” note</label></div>
            <p class="sdv-lc-error" role="alert" hidden></p>
            <div class="sdv-lc-foot"><button type="button" class="btn btn-default" data-close>Cancel</button><button type="submit" class="btn btn-danger">Delete message</button></div>
        </form>
    </dialog>

    <dialog class="sdv-lc-dialog is-wide" id="sdv-lc-library" aria-labelledby="sdv-lc-library-t">
        <h3 id="sdv-lc-library-t">Canned responses</h3>
        <div class="sdv-lc-row">
            <label class="sr-only" for="sdv-lc-l-search">Search canned responses</label>
            <input type="search" class="form-control" id="sdv-lc-l-search" placeholder="Search title, shortcut or text" autocomplete="off">
            <button type="button" class="btn btn-default" id="sdv-lc-l-add">New response</button>
        </div>
        <form id="sdv-lc-l-form" hidden>
            <input type="hidden" name="id" value="0">
            <div class="sdv-lc-cols">
                <div class="form-group"><label for="sdv-lc-l-title">Title</label><input type="text" class="form-control" id="sdv-lc-l-title" name="title" maxlength="190" required></div>
                <div class="form-group"><label for="sdv-lc-l-short">Shortcut</label><input type="text" class="form-control" id="sdv-lc-l-short" name="shortcut" maxlength="60" placeholder="/hello"></div>
                <div class="form-group"><label for="sdv-lc-l-cat">Category</label><input type="text" class="form-control" id="sdv-lc-l-cat" name="category" maxlength="60"></div>
            </div>
            <div class="form-group"><label for="sdv-lc-l-text">Text</label><textarea class="form-control" id="sdv-lc-l-text" name="content" rows="4" required></textarea></div>
            <div class="sdv-lc-foot"><button type="button" class="btn btn-default" id="sdv-lc-l-cancel">Cancel</button><button type="submit" class="btn btn-primary">Save response</button></div>
        </form>
        <p class="sdv-lc-error" role="alert" hidden></p>
        <div class="sdv-lc-library" id="sdv-lc-l-list"></div>
        <div class="sdv-lc-foot"><button type="button" class="btn btn-default" data-close>Close</button></div>
    </dialog>
</div>
<?php echo AdminTheme::notifyAssets(); ?>
<script>window.sahdevDraftAdmin=<?php echo (int) $adminId; ?>;<?php echo file_get_contents($ui . 'draft-keeper.js'); ?></script>
<script><?php echo file_get_contents($ui . 'chat-pictures.js'); ?></script>
<script><?php echo file_get_contents($ui . 'live-console.js'); ?></script>
        <?php

        return ob_get_clean();
    }

    private static function esc($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}
