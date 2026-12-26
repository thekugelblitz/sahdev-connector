<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * 6.10.5: pictures (screenshots) customers add to the AI assistant. Only PNG, JPEG, WebP and GIF are taken: checked
 * by their bytes and opened as a picture, then drawn again with GD (which drops metadata and anything hidden in the
 * file), at most SIDE pixels on the longest side. Kept outside the web root, in a folder of the WHMCS attachments
 * directory, under a random name; served only to the chat's customer and to staff. Deleted with the chat.
 */
final class ClientAiImages
{
    const TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    const PER_MESSAGE = 3;
    const BYTES = 4194304;
    const SIDE = 1280;
    /** Pictures bigger than this many pixels are refused before they are opened (a tiny file can unpack huge). */
    const PIXELS = 40000000;
    /** A redrawn PNG larger than this is kept as JPEG. */
    const KEEP_BYTES = 700000;
    /** At most this much picture data (base64) goes to the AI in one request; the newest pictures first. */
    const SEND_BUDGET = 1600000;

    /** Test seam: the folder to keep pictures in. */
    public static $dir = null;

    /** False when this PHP cannot check and redraw pictures (GD and fileinfo are needed). */
    public static function available(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('finfo_open') && function_exists('getimagesizefromstring');
    }

    /** The folder, made on first use with a deny-all .htaccess in case it sits under the web root. */
    public static function dir(): string
    {
        $base = self::$dir;
        if ($base === null) {
            global $attachments_dir;
            $custom = '';
            try {
                $custom = trim((string) Capsule::table('tblsahdevcli_settings')->value('custom_attachments_dir'));
            } catch (\Throwable $e) {
                // older settings table
            }
            $root = $custom !== '' ? $custom : (string) ($attachments_dir ?? '');
            if ($root === '') {
                $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'attachments';
            }
            $base = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . 'sahdev-ai';
        }
        if (!is_dir($base)) {
            @mkdir($base, 0700, true);
        }
        if (is_dir($base) && !is_file($base . '/.htaccess')) {
            @file_put_contents($base . '/.htaccess', "Require all denied\nDeny from all\n");
            @file_put_contents($base . '/index.html', '');
        }

        return $base;
    }

    /**
     * Checks and keeps the pictures of one message ($urls: data: URLs from the page).
     *
     * @return array ok, error, images: [[id, type, w, h]]
     */
    public static function accept(string $chatUuid, array $urls): array
    {
        $no = function (string $why) { return ['ok' => false, 'error' => $why, 'images' => []]; };
        if (!$urls) {
            return ['ok' => true, 'error' => '', 'images' => []];
        }
        if (!preg_match('/^[a-f0-9-]{36}$/D', $chatUuid)) {
            return $no('This chat is no longer here.');
        }
        $drawn = self::drawn($urls);
        if ($drawn['error'] !== '') {
            return $no($drawn['error']);
        }
        $made = [];
        $dir = self::dir() . DIRECTORY_SEPARATOR . $chatUuid;
        foreach ($drawn['pictures'] as $p) {
            $id = bin2hex(random_bytes(12));
            $ok = (is_dir($dir) || @mkdir($dir, 0700, true))
                && @file_put_contents($dir . DIRECTORY_SEPARATOR . $id . '.' . $p['ext'], $p['bytes']) !== false;
            if (!$ok) {
                return $no('The picture could not be saved. Please try again later.');
            }
            $made[] = ['id' => $id, 'type' => $p['ext'], 'w' => $p['w'], 'h' => $p['h']];
        }

        return ['ok' => true, 'error' => '', 'images' => $made];
    }

    /**
     * The pictures of one message, checked and drawn again, nothing saved ($urls: data: URLs). One bad picture refuses all.
     *
     * @return array error ('' when fine), pictures: [[bytes, ext, w, h]]
     */
    public static function drawn(array $urls): array
    {
        $no = function (string $why) { return ['error' => $why, 'pictures' => []]; };
        if (!self::available()) {
            return $no('Pictures cannot be added on this site. Describe what you see instead.');
        }
        if (count($urls) > self::PER_MESSAGE) {
            return $no('Add at most ' . self::PER_MESSAGE . ' pictures to one message.');
        }
        $made = [];
        foreach ($urls as $url) {
            if (!is_string($url) || !preg_match('#^data:([a-z/+.-]+);base64,([A-Za-z0-9+/=]+)$#D', $url, $m)) {
                return $no('Only pictures can be added (PNG, JPEG, WebP or GIF).');
            }
            $bytes = base64_decode($m[2], true);
            if ($bytes === false || $bytes === '') {
                return $no('A picture could not be read. Try another one.');
            }
            if (strlen($bytes) > self::BYTES) {
                return $no('A picture is too big: at most 4 MB each.');
            }
            $drawn = self::redraw($bytes);
            if ($drawn['error'] !== '') {
                return $no($drawn['error']);
            }
            $made[] = $drawn;
        }

        return ['error' => '', 'pictures' => $made];
    }

    /**
     * One picture, checked by its bytes and drawn again with GD at most SIDE pixels on the longest side (see the
     * class note). Also used for a ticket's pictures (TicketDataExtractor), so every picture the AI gets is small.
     *
     * @return array error ('' when fine), bytes, ext (png or jpg), w, h
     */
    public static function redraw(string $bytes): array
    {
        $no = function (string $why) { return ['error' => $why, 'bytes' => '', 'ext' => '', 'w' => 0, 'h' => 0]; };
        $type = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $size = @getimagesizefromstring($bytes);
        if (!isset(self::TYPES[$type]) || !$size || ($size['mime'] ?? '') !== $type) {
            return $no('Only pictures can be added (PNG, JPEG, WebP or GIF).');
        }
        [$w, $h] = [(int) $size[0], (int) $size[1]];
        if ($w < 1 || $h < 1 || $w * $h > self::PIXELS) {
            return $no('A picture is too large to open. Send a smaller screenshot.');
        }
        $img = @imagecreatefromstring($bytes);
        if (!$img) {
            return $no('A picture could not be opened. Try another one.');
        }
        $scale = min(1, self::SIDE / max($w, $h));
        [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        $out = imagecreatetruecolor($nw, $nh);
        // PNG and GIF keep transparency; the rest become JPEG on white.
        $png = in_array($type, ['image/png', 'image/gif'], true);
        if ($png) {
            imagealphablending($out, false);
            imagesavealpha($out, true);
            imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        } else {
            imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        }
        imagecopyresampled($out, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($img);
        $file = $png ? self::encode($out, 'png') : '';
        // A large PNG goes as JPEG: the AI requests stay small (Sahdev Cloud takes 2 MB a request).
        $ext = $file !== '' && strlen($file) <= self::KEEP_BYTES ? 'png' : 'jpg';
        if ($ext === 'jpg') {
            $file = self::encode($out, 'jpg');
        }
        imagedestroy($out);

        return $file === '' ? $no('The picture could not be saved. Please try again later.') : ['error' => '', 'bytes' => $file, 'ext' => $ext, 'w' => $nw, 'h' => $nh];
    }

    /** A GD picture as PNG or JPEG bytes ('' when GD fails). */
    private static function encode($img, string $ext): string
    {
        ob_start();
        $ok = $ext === 'png' ? imagepng($img, null, 6) : imagejpeg($img, null, 85);
        $bytes = (string) ob_get_clean();

        return $ok ? $bytes : '';
    }

    /** The file of one kept picture, or null. */
    public static function path(string $chatUuid, string $id): ?string
    {
        if (!preg_match('/^[a-f0-9-]{36}$/D', $chatUuid) || !preg_match('/^[a-f0-9]{24}$/D', $id)) {
            return null;
        }
        foreach (['png', 'jpg'] as $ext) {
            $f = self::dir() . DIRECTORY_SEPARATOR . $chatUuid . DIRECTORY_SEPARATOR . $id . '.' . $ext;
            if (is_file($f)) {
                return $f;
            }
        }

        return null;
    }

    /** A kept picture as a data: URL for the AI, or null. */
    public static function dataUrl(string $chatUuid, string $id): ?string
    {
        $f = self::path($chatUuid, $id);
        $bytes = $f ? @file_get_contents($f) : false;

        return $bytes ? 'data:image/' . (substr($f, -3) === 'png' ? 'png' : 'jpeg') . ';base64,' . base64_encode($bytes) : null;
    }

    /** Sends one picture (the caller checked who may see it) and ends the request. */
    public static function send(string $file): void
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: image/' . (substr($file, -3) === 'png' ? 'png' : 'jpeg'));
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Content-Disposition: inline');
        header('Cache-Control: private, max-age=86400');
        header('Content-Length: ' . filesize($file));
        readfile($file);
        exit;
    }

    /** Deletes the pictures of a chat. */
    public static function remove(string $chatUuid): void
    {
        if (!preg_match('/^[a-f0-9-]{36}$/D', $chatUuid)) {
            return;
        }
        $dir = self::dir() . DIRECTORY_SEPARATOR . $chatUuid;
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_merge(glob($dir . DIRECTORY_SEPARATOR . '*.png') ?: [], glob($dir . DIRECTORY_SEPARATOR . '*.jpg') ?: []) as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($dir);
    }
}
