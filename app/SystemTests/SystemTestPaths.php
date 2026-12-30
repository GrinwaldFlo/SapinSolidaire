<?php

namespace App\SystemTests;

/**
 * Folders and files of a system test run (config system_tests.path).
 */
final class SystemTestPaths
{
    public static function base(string $file = ''): string
    {
        return rtrim(config('system_tests.path'), '/').($file !== '' ? '/'.ltrim($file, '/') : '');
    }

    /**
     * Folder of the current run (config system_tests.run_folder): the base folder for the tests,
     * a subfolder for the guide. The snapshot stays in the base folder, shared by every kind of run.
     */
    public static function run(string $file): string
    {
        $folder = trim((string) config('system_tests.run_folder'), '/');

        return self::base(($folder !== '' ? $folder.'/' : '').ltrim($file, '/'));
    }

    /**
     * Emails written by the "file" mailer.
     */
    public static function mails(): string
    {
        return (string) config('mail.mailers.file.path');
    }

    public static function screenshots(string $file = ''): string
    {
        return self::run('screenshots'.($file !== '' ? '/'.$file : ''));
    }

    /**
     * One JSON line per scenario / step event, written by the tests and read by the report.
     */
    public static function journal(): string
    {
        return self::run('resultats/journal.jsonl');
    }

    public static function junit(): string
    {
        return self::run('resultats/junit.xml');
    }

    /**
     * State of the database before the run (settings, moved seasons), restored by the cleanup.
     */
    public static function snapshot(): string
    {
        return self::base('snapshot.json');
    }

    /**
     * Livewire temporary uploads stored by the tests, deleted by the cleanup.
     */
    public static function temporaryUploads(): string
    {
        return self::base('uploads-temporaires.jsonl');
    }

    public static function report(): string
    {
        return self::base('rapport.html');
    }

    /**
     * Shared copy of the last report (public folder).
     */
    public static function publishedReport(): string
    {
        return rtrim((string) config('system_tests.public_path'), '/').'/index.html';
    }

    /**
     * Empty a folder of the run (created when missing).
     */
    public static function emptyFolder(string $path): void
    {
        if (is_dir($path)) {
            foreach (glob($path.'/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            return;
        }

        mkdir($path, 0775, true);
    }
}
