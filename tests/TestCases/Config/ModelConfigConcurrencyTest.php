<?php

declare(strict_types=1);

namespace TestCases\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The model config cache is generated on first use by whichever process gets there first, while others already load it.
 */
final class ModelConfigConcurrencyTest extends TestCase
{
    private string $directory;

    private string $cacheFile;

    protected function setUp(): void {
        $this->directory = TMP_DIR . 'model-config-' . bin2hex(random_bytes(6));
        $this->cacheFile = $this->directory . '/models/Mocks_Models_ModelA_Config.php';
        mkdir($this->directory, 0777, true);
    }

    protected function tearDown(): void {
        if (is_dir($this->directory . '/models')) {
            chmod($this->directory . '/models', 0777);
            array_map(unlink(...), glob($this->directory . '/models/*') ?: []);
            rmdir($this->directory . '/models');
        }
        rmdir($this->directory);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function cutPoints(): iterable {
        yield 'nothing written yet' => ['empty'];
        yield 'cut inside the class' => ['half'];
        yield 'class written, return missing' => ['before-return'];
    }

    #[DataProvider('cutPoints')]
    public function test_processes_load_the_config_while_another_one_is_writing_it(string $cutPoint): void {
        [$writer, $writerPipes] = $this->startWorker($cutPoint);
        self::assertSame('paused' . PHP_EOL, fgets($writerPipes[1]), 'The writer did not stop in the middle of the write.');

        $readers = [$this->startWorker(), $this->startWorker(), $this->startWorker()];
        foreach ($readers as [$reader, $readerPipes]) {
            $this->assertWorkerLoadedConfig($reader, $readerPipes);
        }
        $published = file_get_contents($this->cacheFile);

        fwrite($writerPipes[0], PHP_EOL);
        $this->assertWorkerLoadedConfig($writer, $writerPipes);

        // Without locks the last writer wins, which is only safe while all of them write the same contents.
        self::assertSame($published, file_get_contents($this->cacheFile));
        self::assertSame([$this->cacheFile], glob($this->directory . '/models/*'));
    }

    public function test_unwritable_cache_directory_is_reported(): void {
        mkdir($this->directory . '/models', 0555);
        if (is_writable($this->directory . '/models')) {
            self::markTestSkipped('Directory permissions are not enforced for this user.');
        }

        [$worker, $pipes] = $this->startWorker();
        $output = stream_get_contents($pipes[1]);

        self::assertNotSame(0, proc_close($worker));
        self::assertStringContainsString('Cannot save file: ' . $this->cacheFile, (string) $output);
    }

    /**
     * @return array{resource, array<int, resource>}
     */
    private function startWorker(?string $cutPoint = null): array {
        $command = [PHP_BINARY, ROOT . 'tests/Fixtures/model-config-worker.php', $this->directory];
        if ($cutPoint !== null) {
            $command[] = $cutPoint;
        }
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($process);
        return [$process, $pipes];
    }

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function assertWorkerLoadedConfig($process, array $pipes): void {
        $output = (string) stream_get_contents($pipes[1]);
        self::assertSame(0, proc_close($process), $output);
        self::assertSame('loaded' . PHP_EOL, $output);
    }
}
