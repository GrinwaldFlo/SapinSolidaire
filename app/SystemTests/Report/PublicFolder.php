<?php

namespace App\SystemTests\Report;

use Illuminate\Support\Facades\File;

/**
 * Shared copy of a generated page (test report, illustrated guide) in the public folder.
 */
final class PublicFolder
{
    /**
     * Replace the folder with the page (index.html) and the folders it uses.
     *
     * @param  array<string, string>  $folders  Folder name next to the page => source folder (skipped when missing)
     */
    public static function replace(string $target, string $html, array $folders): void
    {
        File::deleteDirectory($target);
        File::ensureDirectoryExists($target);
        File::put($target.'/index.html', $html);

        foreach ($folders as $folder => $source) {
            if (is_dir($source)) {
                File::copyDirectory($source, $target.'/'.$folder);
            }
        }
    }
}
