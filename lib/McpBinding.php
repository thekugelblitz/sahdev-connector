<?php
namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.9.81: gives Sahdev AI one customer's hosting account through MCP connectors, and only that account. WHMCS makes
 * a cPanel API key for that account (AccountGateway::accountKey) that stops working by itself after
 * mcp_token_hours, and binds it in Sahdev Cloud (POST /api/v1/mcp/bind), which passes it to the MCP and keeps none.
 * A key is reused while it has more than 10 minutes left, then replaced; the old one is revoked. The cron run
 * deletes keys that ran out: cPanel stops them but keeps them in the account's list.
 * 6.10.57: the key is read-only (cPanel refuses changes made with it) until an approved change needs a full one,
 * which lasts one hour. Nothing here is stored but the key's name and when it ends.
 */
class McpBinding
{
    const TABLE = 'tblsahdevcli_mcp_bindings';

    /** A key with less than this left is replaced before use. */
    const MARGIN = 600;

    /** Added to rules_hash when the bound key is read-only. */
    const READ_ONLY = 'r';

    /** Test seams: callable(array $acct, string $op, string $name, int $expiresAt, bool $readOnly): array (AccountGateway::accountKey's shape); callable(array $fields): array ['code', 'json']. */
    public static $keyMaker = null;
    public static $binder = null;

    /** Test seam: callable(int $serviceId, string $cpUser): ?array, AccountGateway::byService's shape. */
    public static $accounts = null;

    /**
     * The active cPanel account of a service, with its server (AccountGateway::byService). 6.9.88: with $cpUser, that
     * user: the service's own, or a sub-account its reseller owns (WHM says so now; a reseller's sub-account has no
     * service of its own). Null when it is neither, so a key is never made for another account.
     */
    public static function account(int $serviceId, string $cpUser = ''): ?array
    {
        if (self::$accounts) {
            return call_user_func(self::$accounts, $serviceId, $cpUser);
        }
        $acct = AccountGateway::byService($serviceId);
        if (!$acct || $cpUser === '' || strcasecmp((string) $acct['cp_user'], $cpUser) === 0) {
            return $acct;
        }

        return AccountGateway::subAccount($acct, $cpUser, microtime(true) + 10);
    }

    /**
     * The Cloud connection id for this service's account, binding it first if needed. Throws with a message staff can
     * read when the account may not be used (server off, role not allowed, not cPanel) or binding failed.
     * $full: an approved change, undo or redo follows; everything else gets a read-only key.
     */
    public static function connection(int $serviceId, int $adminId, bool $renew = false, string $cpUser = '', ?array $server = null, bool $full = false): int
    {
        $acct = self::account($serviceId, $cpUser);
        if (!$acct) {
            throw new \RuntimeException("Service {$serviceId} is not an active cPanel account.");
        }
        // 6.9.94: the customer assistant passes the server it checked (ClientAi::mcpServer); staff go by their role.
        $server = $server ?? McpServers::usableBy((int) $acct['server_id'], $adminId);
        if (!$server) {
            throw new \RuntimeException('MCP connectors are not turned on for this server, or not for your staff role (WHMCS > MCP connectors).');
        }
        $row = Capsule::table(self::TABLE)->where('service_id', $serviceId)->where('cp_user', (string) $acct['cp_user'])->first();
        $fits = [self::rulesHash($server)]; // a full key also reads
        if (!$full) {
            $fits[] = $fits[0] . self::READ_ONLY;
        }
        if (!$renew && $row && (int) $row->connection_id > 0 && strtotime((string) $row->expires_at) > time() + self::MARGIN && in_array((string) $row->rules_hash, $fits, true)) {
            return (int) $row->connection_id;
        }

        return self::bind($acct, $server, $row, $full);
    }

    /** Cron: deletes keys that ran out. A server that does not answer is tried again on the next runs, for a week. */
    public static function sweep(): int
    {
        $done = 0;
        try {
            $rows = Capsule::table(self::TABLE)->where('expires_at', '<', date('Y-m-d H:i:s'))->where('token_name', '!=', '')->limit(50)->get();
        } catch (\Throwable $e) {
            return 0;
        }
        foreach ($rows as $row) {
            $acct = self::account((int) $row->service_id, (string) ($row->cp_user ?? ''));
            if ($acct && !self::clean($acct, (string) $row->token_name) && strtotime((string) $row->expires_at) > time() - 7 * 86400) {
                continue;
            }
            Capsule::table(self::TABLE)->where('id', $row->id)->update(['token_name' => '', 'updated_at' => date('Y-m-d H:i:s')]);
            $done++;
        }

        return $done;
    }

    /** Deletes the account's keys of Sahdev that ran out, and $name. False when one may still be there. */
    private static function clean(array $acct, string $name): bool
    {
        $list = self::key($acct, 'list', '');
        $ok = !empty($list['ok']);
        foreach ((array) ($list['data'] ?? []) as $t) {
            $t = (array) $t;
            $ends = (int) ($t['expires_at'] ?? 0);
            if (preg_match(AccountGateway::KEY_NAME, (string) ($t['name'] ?? '')) && ($t['name'] === $name || ($ends > 0 && $ends <= time()))) {
                $ok = !empty(self::key($acct, 'revoke', (string) $t['name'])['ok']) && $ok;
            }
        }

        return $ok;
    }

    /** "{Company}-Sahdev-Staff-" and 16 random characters: the client sees whose key it is. cPanel allows 50 characters. */
    private static function keyName(): string
    {
        try {
            $company = html_entity_decode((string) Capsule::table('tblconfiguration')->where('setting', 'CompanyName')->value('value'), ENT_QUOTES);
        } catch (\Throwable $e) {
            $company = '';
        }
        $company = trim(substr(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $company), '-'), 0, 20), '-');

        return ($company !== '' ? $company . '-' : '') . 'Sahdev-Staff-' . bin2hex(random_bytes(8));
    }

    private static function bind(array $acct, array $server, $row, bool $full): int
    {
        $hours = $full ? 1 : max(1, min(24, (int) (self::settings()['mcp_token_hours'] ?? 2)));
        $expires = time() + $hours * 3600;
        $name = self::keyName();
        $made = self::key($acct, 'create', $name, $expires, !$full);
        if (!$full && empty($made['ok']) && ($made['stage'] ?? '') === 'cpanel') {
            // A cPanel that does not know read-only keys: a full one, as before 6.10.57.
            $full = true;
            $made = self::key($acct, 'create', $name, $expires);
        }
        $token = is_array($made['data'] ?? null) ? (string) ($made['data']['token'] ?? '') : '';
        if (empty($made['ok']) || $token === '') {
            throw new \RuntimeException('cPanel did not make a key for this account: ' . ($made['error'] ?? 'no key in its answer') . '.');
        }
        $rules = McpServers::rules($server);
        $fields = [
            'server' => 'cpanel', 'service_id' => (int) $acct['service_id'],
            'name' => mb_strimwidth(((string) $acct['domain'] ?: 'service ' . $acct['service_id']) . ' (' . $acct['cp_user'] . ')', 0, 120, '…'),
            'login' => array_filter(['provider' => 'cpanel', 'hostname' => trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? ''))),
                'port' => !empty($acct['port']) ? (int) $acct['port'] : null, 'username' => (string) $acct['cp_user'], 'api_token' => $token],
                function ($v) { return $v !== null && $v !== ''; }),
            'expires_at' => gmdate('c', $expires), 'mode' => $rules['mode'],
            'allowed_tools' => $rules['allowed'], 'blocked_tools' => $rules['blocked'],
        ];
        $resp = self::$binder ? call_user_func(self::$binder, $fields) : self::cloud()->mcpBind($fields);
        $json = (array) ($resp['json'] ?? []);
        if (($resp['code'] ?? 0) !== 200 || ($json['status'] ?? '') !== 'success' || (int) ($json['connection_id'] ?? 0) < 1) {
            self::key($acct, 'revoke', $name); // the new key went nowhere: end it now
            throw new \RuntimeException((string) ($json['message'] ?? 'Sahdev Cloud did not bind the account (HTTP ' . (int) ($resp['code'] ?? 0) . ').'));
        }
        $old = $row ? (string) $row->token_name : '';
        $now = date('Y-m-d H:i:s');
        $values = ['connection_id' => (int) $json['connection_id'], 'token_name' => $name, 'expires_at' => date('Y-m-d H:i:s', $expires),
            'rules_hash' => self::rulesHash($server) . ($full ? '' : self::READ_ONLY), 'updated_at' => $now];
        if ($row) {
            Capsule::table(self::TABLE)->where('id', $row->id)->update($values);
        } else {
            Capsule::table(self::TABLE)->insert($values + ['service_id' => (int) $acct['service_id'], 'cp_user' => (string) $acct['cp_user'], 'created_at' => $now]);
        }
        if ($old !== '' && $old !== $name) {
            self::key($acct, 'revoke', $old); // the MCP has the new key now
        }

        return (int) $json['connection_id'];
    }

    /** A changed mode or template binds again, so Cloud enforces the new rules at once. */
    private static function rulesHash(array $server): string
    {
        return substr(hash('sha256', (string) json_encode(McpServers::rules($server))), 0, 16);
    }

    private static function key(array $acct, string $op, string $name, int $expires = 0, bool $readOnly = false): array
    {
        return self::$keyMaker ? call_user_func(self::$keyMaker, $acct, $op, $name, $expires, $readOnly) : AccountGateway::accountKey($acct, $op, $name, $expires, microtime(true) + 20, $readOnly);
    }

    private static function cloud(): Cloud\CloudProvider
    {
        $cloud = Cloud\CloudProvider::current();
        if (!$cloud) {
            throw new \RuntimeException('Sahdev Cloud is not connected.');
        }

        return $cloud;
    }

    private static function settings(): array
    {
        try {
            return (array) (Capsule::table('tblsahdevcli_settings')->first() ?: []);
        } catch (\Throwable $e) {
            return [];
        }
    }
}
