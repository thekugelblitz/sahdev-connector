<?php

namespace SahdevCloud\Lib\Cloud;

if (!defined("WHMCS")) die("This file cannot be accessed directly");

use WHMCS\Database\Capsule;

/**
 * The parallel Cloud connector (addon "sahdevcloud", tables tblsahdevcli_*) installs beside the
 * production module (addon "sahdev", tables with the plain Sahdev prefix). On its first activation it copies the
 * production data across once, so staff can switch between the two without losing anything.
 * The production tables are only read. The Cloud connection is not copied: the new install
 * connects to Sahdev Cloud as its own installation.
 *
 * In the normal build both prefixes are the same and this does nothing.
 */
class ParallelImport
{
    /** Rewritten to tblsahdevcli_ by scripts/package_release.php --parallel. */
    const PREFIX = 'tblsahdevcli_';
    const DONE_SETTING = 'SahdevCliImportedFrom';
    /** Settings that belong to the Cloud connection of one install. */
    const SKIP_SETTINGS = '/^(cloud_\w+|processing_mode)$/';

    /** @return string one line for the activation message, '' when there was nothing to do */
    public static function run()
    {
        $from = 'tblsahdev' . '_'; // split so the parallel build does not rewrite it
        if (self::PREFIX === $from || \WHMCS\Config\Setting::getValue(self::DONE_SETTING)) {
            return '';
        }
        $copied = [];
        $failed = [];
        foreach (self::tables(self::PREFIX) as $table) {
            $source = $from . substr($table, strlen(self::PREFIX));
            if (!Capsule::schema()->hasTable($source) || !Capsule::table($source)->exists()) {
                continue;
            }
            try {
                $columns = array_values(array_intersect(Capsule::schema()->getColumnListing($table), Capsule::schema()->getColumnListing($source)));
                if (substr($table, -9) === '_settings') {
                    $columns = array_values(array_filter($columns, function ($c) { return !preg_match(self::SKIP_SETTINGS, $c); }));
                }
                $list = implode(', ', array_map(function ($c) { return '`' . str_replace('`', '', $c) . '`'; }, $columns));
                Capsule::connection()->transaction(function () use ($table, $source, $list) {
                    Capsule::table($table)->delete(); // the rows activation just seeded
                    Capsule::statement("INSERT INTO `{$table}` ({$list}) SELECT {$list} FROM `{$source}`");
                });
                $copied[] = $table;
            } catch (\Throwable $e) {
                $failed[] = $table . ' (' . $e->getMessage() . ')';
            }
        }
        \WHMCS\Config\Setting::setValue(self::DONE_SETTING, date('c'));
        if (function_exists('logActivity')) {
            logActivity('Sahdev Cloud connector: copied ' . count($copied) . ' tables from the production module' . ($failed ? '; failed: ' . implode('; ', $failed) : '') . '.');
        }

        return 'Copied ' . count($copied) . ' tables from the production Sahdev module' . ($failed ? ' (' . count($failed) . ' failed, see the activity log)' : '') . '.';
    }

    /** @return string[] */
    private static function tables($prefix)
    {
        $like = str_replace('_', '\\_', $prefix) . '%';
        $out = [];
        foreach (Capsule::select('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE ?', [$like]) as $row) {
            $out[] = (string) array_values((array) $row)[0];
        }

        return $out;
    }
}
