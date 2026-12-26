<?php

declare(strict_types=1);

/**
 * Loads one model's config in its own process, generating the cache file if it is missing.
 *
 * Usage: php model-config-worker.php <tmp directory> [empty|half|before-return]
 *
 * With a cut point, the process stops after writing that part of the cache file, prints "paused" and finishes the write
 * once it reads a line from STDIN.
 */

namespace Lsr\Orm\Config {
    // Takes precedence over the global function for the unqualified call in the generator.
    function file_put_contents(string $filename, string $data): int|false {
        $cutPoint = $_SERVER['argv'][2] ?? null;
        if ($cutPoint === null) {
            return \file_put_contents($filename, $data);
        }

        $length = match ($cutPoint) {
            'empty' => 0,
            'half' => \intdiv(\strlen($data), 2),
            'before-return' => (int) \strpos($data, "\nreturn new "),
        };
        $stream = \fopen($filename, 'wb');
        \assert($stream !== false);
        $written = (int) \fwrite($stream, \substr($data, 0, $length));
        \fflush($stream);
        echo 'paused', \PHP_EOL;
        \fgets(\STDIN);
        $written += (int) \fwrite($stream, \substr($data, $length));
        \fclose($stream);
        return $written;
    }
}

namespace {
    use Mocks\Models\ModelA;

    \define('ROOT', \dirname(__DIR__, 2) . '/');
    \define('TMP_DIR', $argv[1] . '/');
    \define('LOG_DIR', $argv[1] . '/logs/');

    require ROOT . 'vendor/autoload.php';

    ModelA::getModelConfig();
    echo 'loaded', \PHP_EOL;
}
