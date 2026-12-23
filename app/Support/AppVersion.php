<?php

namespace App\Support;

/**
 * Which deploy this server is running, so an open page can tell that a newer
 * one went live and refresh itself at a safe moment (panels, the rider page).
 *
 * deploy.sh rebuilds the config cache and the front-end files every time, so
 * their file times change with each deploy; nothing has to remember to bump a
 * number. Read from the disk, a few microseconds, no database.
 */
final class AppVersion
{
    public static function current(): string
    {
        $times = array_map(
            fn (string $path) => is_file($path) ? (string) filemtime($path) : '-',
            [
                base_path('bootstrap/cache/config.php'),
                public_path('build/manifest.json'),
            ],
        );

        return substr(md5(implode('|', $times)), 0, 12);
    }
}
