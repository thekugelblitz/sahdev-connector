<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use SahdevCloud\Lib\Cloud\CloudClient;

/**
 * 6.10.9: Telegram and Discord bots run on Sahdev Cloud. WHMCS tells Cloud what to send:
 * - reply(): POST /api/v1/bots/send, a staff or ticket reply to one linked bot user (customer bot).
 * - send():  POST /api/v1/bots/notify, a staff alert (new ticket, client reply, chat message, summon) for the staff bot.
 *
 * Calls are queued and sent after WHMCS has answered the page (fastcgi_finish_request), with a short timeout,
 * and every failure is swallowed: a slow or missing Cloud never delays or breaks a ticket or chat.
 * When Cloud answers {"status":"disabled"} (bots add-on off), calls stop for 10 minutes.
 */
final class BotNotify
{
    const DISABLED_SETTING = 'SahdevBotsDisabledUntil';
    const DISABLED_SECONDS = 600;
    const TIMEOUT = 5;

    /** @var CloudClient|null test seam; null = CloudClient::fromSettings() */
    public static $client = null;
    /** @var bool false in tests: send at once instead of after the response */
    public static $defer = true;

    /** @var array<int,array{0:string,1:array}> */
    private static $queue = [];
    private static $registered = false;

    /** A staff alert for the staff bot. $event: ticket_open, ticket_reply, chat_new_visitor, chat_message, chat_summon. */
    public static function send(string $event, array $payload): void
    {
        self::queue('bots/notify', ['event' => $event] + $payload);
    }

    /** A message for one bot user: {channel, external_user_id, text, session_uuid|ticket_id, ...}. */
    public static function reply(array $body): void
    {
        self::queue('bots/send', $body);
    }

    private static function queue(string $path, array $body): void
    {
        try {
            if (self::disabled()) {
                return;
            }
            if (!self::$defer) {
                self::post($path, $body);

                return;
            }
            self::$queue[] = [$path, $body];
            if (!self::$registered) {
                self::$registered = true;
                register_shutdown_function([self::class, 'flush']);
            }
        } catch (\Throwable $e) {
            // Never break the WHMCS request.
        }
    }

    /** Shutdown: answer the browser first, then talk to Cloud. */
    public static function flush(): void
    {
        if (!self::$queue) {
            return;
        }
        if (PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        $queue = self::$queue;
        self::$queue = [];
        foreach ($queue as $item) {
            if (self::disabled()) {
                return;
            }
            self::post($item[0], $item[1]);
        }
    }

    private static function post(string $path, array $body): void
    {
        try {
            $client = self::$client ?: CloudClient::fromSettings();
            if (!$client) {
                return;
            }
            $res = $client->post($path, $body, self::TIMEOUT, false);
            if ((string) ($res['json']['status'] ?? '') === 'disabled') {
                self::setDisabledUntil(time() + self::DISABLED_SECONDS);
            } elseif ((int) ($res['code'] ?? 0) >= 400) {
                ModuleLogger::warning('bots', 'Sahdev Cloud refused ' . $path . ': HTTP ' . (int) $res['code'] . ' ' . (string) ($res['json']['code'] ?? ''));
            }
        } catch (\Throwable $e) {
            // Never break the WHMCS request.
        }
    }

    public static function disabled(): bool
    {
        return self::disabledUntil() > time();
    }

    private static function disabledUntil(): int
    {
        try {
            return class_exists('\WHMCS\Config\Setting') ? (int) \WHMCS\Config\Setting::getValue(self::DISABLED_SETTING) : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private static function setDisabledUntil(int $until): void
    {
        try {
            if (class_exists('\WHMCS\Config\Setting')) {
                \WHMCS\Config\Setting::setValue(self::DISABLED_SETTING, (string) $until);
            }
        } catch (\Throwable $e) {
            // Calls go on; Cloud answers "disabled" again.
        }
    }

    /** Admin page: when calls are paused because Cloud said the add-on is off (0 = not paused). */
    public static function pausedUntil(): int
    {
        $until = self::disabledUntil();

        return $until > time() ? $until : 0;
    }
}
