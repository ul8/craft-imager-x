<?php
/**
 * Imager X plugin for Craft CMS
 *
 * Temporary stream wrapper used by RaceReproFs.
 */

namespace spacecatninja\imagerx\fs;

class RaceReproStream
{
    private string $source = '';
    private string $control = '';
    private string $worker = '';
    private string $bytes = '';
    private int $position = 0;
    private int $signalAfterBytes = 0;
    private int $sleepUs = 0;
    private int $chunkBytes = 8192;
    private bool $aReadStarted = false;
    private bool $aWaitedForB = false;
    private bool $bSignaled = false;

    public static function register(string $scheme): void
    {
        if (!in_array($scheme, stream_get_wrappers(), true)) {
            stream_wrapper_register($scheme, self::class);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $query = parse_url($path, PHP_URL_QUERY);
        if (!is_string($query)) {
            return false;
        }

        parse_str($query, $params);

        $this->source = (string)($params['source'] ?? '');
        $this->control = (string)($params['control'] ?? '');
        $this->worker = (string)($params['worker'] ?? '');
        $this->signalAfterBytes = (int)($params['signalAfterBytes'] ?? 0);
        $this->sleepUs = (int)($params['sleepUs'] ?? 0);
        $this->chunkBytes = max(1, (int)($params['chunkBytes'] ?? 8192));

        $bytes = is_file($this->source) ? file_get_contents($this->source) : false;
        if (!is_string($bytes)) {
            return false;
        }

        $this->bytes = $bytes;
        if ($this->signalAfterBytes <= 0 || $this->signalAfterBytes > strlen($this->bytes)) {
            $this->signalAfterBytes = (int)floor(strlen($this->bytes) * 0.85);
        }

        return true;
    }

    public function stream_read(int $count): string
    {
        if ($this->position >= strlen($this->bytes)) {
            $this->waitForBIfWorkerA();
            return '';
        }

        if ($this->worker === 'A' && !$this->aReadStarted) {
            $this->touch('a-read-started');
            $this->aReadStarted = true;
        }

        $length = min($count, $this->chunkBytes, strlen($this->bytes) - $this->position);
        $chunk = substr($this->bytes, $this->position, $length);
        $this->position += strlen($chunk);

        if ($this->worker === 'B') {
            if (!$this->bSignaled && $this->position >= $this->signalAfterBytes) {
                $this->touch('b-partial-ready');
                $this->bSignaled = true;
            }

            if ($this->sleepUs > 0) {
                usleep($this->sleepUs);
            }
        }

        return $chunk;
    }

    public function stream_eof(): bool
    {
        if ($this->position >= strlen($this->bytes)) {
            $this->waitForBIfWorkerA();
            return true;
        }

        return false;
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['size' => strlen($this->bytes)];
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        $target = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => strlen($this->bytes) + $offset,
            default => -1,
        };

        if ($target < 0 || $target > strlen($this->bytes)) {
            return false;
        }

        $this->position = $target;
        return true;
    }

    private function waitForBIfWorkerA(): void
    {
        if ($this->worker !== 'A' || $this->aWaitedForB) {
            return;
        }

        $this->waitForFile($this->markerPath('b-partial-ready'), 15.0);
        $this->aWaitedForB = true;
    }

    private function touch(string $marker): void
    {
        if (!is_dir($this->control)) {
            mkdir($this->control, 0775, true);
        }

        touch($this->markerPath($marker));
    }

    private function markerPath(string $marker): string
    {
        return rtrim($this->control, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$marker;
    }

    private function waitForFile(string $path, float $timeoutSeconds): void
    {
        $deadline = microtime(true) + $timeoutSeconds;
        while (!file_exists($path)) {
            if (microtime(true) >= $deadline) {
                return;
            }

            usleep(10000);
        }
    }
}
