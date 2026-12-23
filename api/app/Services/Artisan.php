<?php

namespace App\Services;

use Symfony\Component\Process\Process;

/** Start an artisan command detached (setsid nohup), from PHP-FPM or the CLI alike. */
class Artisan
{
    /** The PHP CLI: under PHP-FPM, PHP_BINARY is php-fpm itself. */
    public static function php(): string
    {
        $versioned = PHP_BINDIR . '/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;

        return PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server' ? PHP_BINARY : (is_executable($versioned) ? $versioned : PHP_BINDIR . '/php');
    }

    /** @param array<string, scalar> $options --name => value */
    public static function queueLike(string $command, array $options = [], ?string $log = null): void
    {
        if (config('panel.helper.mode') === 'fake' && app()->runningUnitTests()) {
            return;
        }
        $args = collect($options)->map(fn ($v, $k) => $v === true ? $k : $k . '=' . $v)->map(fn ($a) => escapeshellarg($a))->implode(' ');
        $cmd = 'setsid nohup ' . escapeshellarg(self::php()) . ' artisan ' . $command . ' ' . $args
            . ' > ' . ($log ? escapeshellarg($log) : '/dev/null') . ' 2>&1 < /dev/null &';
        // PHP-FPM clears the environment: give the job a normal PATH (setsid, sudo, the helper).
        Process::fromShellCommandline($cmd, base_path(), ['PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'])->run();
    }
}
