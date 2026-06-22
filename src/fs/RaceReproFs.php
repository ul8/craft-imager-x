<?php
/**
 * Imager X plugin for Craft CMS
 *
 * Temporary source-cache race reproduction filesystem.
 */

namespace spacecatninja\imagerx\fs;

use Craft;
use craft\base\Fs;
use craft\errors\FsException;
use craft\errors\FsObjectNotFoundException;
use craft\helpers\App;
use craft\helpers\FileHelper;
use craft\helpers\Path;
use craft\helpers\StringHelper;
use craft\models\FsListing;
use Generator;

class RaceReproFs extends Fs
{
    private const STREAM_SCHEME = 'imagerx-race-repro';

    public ?string $rootPath = null;
    public ?string $controlPath = null;
    public int $signalAfterBytes = 0;
    public int $sleepUs = 25000;
    public int $chunkBytes = 8192;

    public static function displayName(): string
    {
        return 'Imager X Race Repro FS';
    }

    public function getSettingsHtml(): ?string
    {
        return null;
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['rootPath', 'controlPath'], 'required'];
        $rules[] = [['signalAfterBytes', 'sleepUs', 'chunkBytes'], 'integer', 'min' => 0];

        return $rules;
    }

    public function getFileList(string $directory = '', bool $recursive = true): Generator
    {
        $targetDir = $this->prefixPath($directory);
        if (!is_dir($targetDir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($targetDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $listing) {
            /** @var \SplFileInfo $listing */
            if (!$recursive && dirname($listing->getPathname()) !== $targetDir) {
                continue;
            }

            $relativePath = StringHelper::removeLeft(FileHelper::normalizePath($listing->getPathname()), $this->prefixPath());

            yield new FsListing([
                'dirname' => pathinfo($relativePath, PATHINFO_DIRNAME),
                'basename' => $listing->getFilename(),
                'type' => $listing->isDir() ? 'dir' : 'file',
                'dateModified' => $listing->getMTime(),
                'fileSize' => $listing->isFile() ? $listing->getSize() : null,
            ]);
        }
    }

    public function getFileSize(string $uri): int
    {
        $fileSize = filesize($this->prefixPath($uri));
        if ($fileSize === false) {
            throw new FsException("Unable to get file size for `$uri`.");
        }

        return $fileSize;
    }

    public function getDateModified(string $uri): int
    {
        $dateModified = filemtime($this->prefixPath($uri));
        if ($dateModified === false) {
            throw new FsException("Unable to get modified date for `$uri`.");
        }

        return $dateModified;
    }

    public function write(string $path, string $contents, array $config = []): void
    {
        $this->createDirectory(pathinfo($path, PATHINFO_DIRNAME));
        if (file_put_contents($this->prefixPath($path), $contents) === false) {
            throw new FsException("Unable to write `$path`.");
        }
    }

    public function read(string $path): string
    {
        $contents = file_get_contents($this->prefixPath($path));
        if ($contents === false) {
            throw new FsException("Unable to read `$path`.");
        }

        return $contents;
    }

    public function writeFileFromStream(string $path, $stream, array $config = []): void
    {
        $this->createDirectory(pathinfo($path, PATHINFO_DIRNAME));
        $targetStream = fopen($this->prefixPath($path), 'wb');

        if (!is_resource($targetStream) || stream_copy_to_stream($stream, $targetStream) === false) {
            throw new FsException("Unable to write stream to `$path`.");
        }

        fclose($targetStream);
    }

    public function fileExists(string $path): bool
    {
        return is_file($this->prefixPath($path));
    }

    public function deleteFile(string $path): void
    {
        $fullPath = $this->prefixPath($path);
        if (is_file($fullPath) && !unlink($fullPath)) {
            throw new FsException("Unable to delete `$path`.");
        }
    }

    public function renameFile(string $path, string $newPath, array $config = []): void
    {
        $this->createDirectory(pathinfo($newPath, PATHINFO_DIRNAME));
        if (!rename($this->prefixPath($path), $this->prefixPath($newPath))) {
            throw new FsException("Unable to rename `$path` to `$newPath`.");
        }
    }

    public function copyFile(string $path, string $newPath, array $config = []): void
    {
        $this->createDirectory(pathinfo($newPath, PATHINFO_DIRNAME));
        if (!copy($this->prefixPath($path), $this->prefixPath($newPath))) {
            throw new FsException("Unable to copy `$path` to `$newPath`.");
        }
    }

    public function getFileStream(string $uriPath)
    {
        $sourcePath = $this->prefixPath($uriPath);
        if (!is_file($sourcePath)) {
            throw new FsObjectNotFoundException("Unable to open `$uriPath`.");
        }

        $worker = getenv('IMAGERX_RACE_WORKER') ?: '';
        if (!in_array($worker, ['A', 'B'], true)) {
            $stream = fopen($sourcePath, 'rb');
            if (!is_resource($stream)) {
                throw new FsObjectNotFoundException("Unable to open `$uriPath`.");
            }

            return $stream;
        }

        RaceReproStream::register(self::STREAM_SCHEME);

        $url = sprintf('%s://read?%s', self::STREAM_SCHEME, http_build_query([
            'source' => $sourcePath,
            'control' => $this->controlPath(),
            'worker' => $worker,
            'signalAfterBytes' => $this->signalAfterBytes,
            'sleepUs' => $this->sleepUs,
            'chunkBytes' => $this->chunkBytes,
        ]));

        $stream = fopen($url, 'rb');
        if (!is_resource($stream)) {
            throw new FsException("Unable to open race stream for `$uriPath`.");
        }

        return $stream;
    }

    public function directoryExists(string $path): bool
    {
        return is_dir($this->prefixPath($path));
    }

    public function createDirectory(string $path, array $config = []): void
    {
        FileHelper::createDirectory(StringHelper::removeRight($this->prefixPath($path), '.'));
    }

    public function deleteDirectory(string $path): void
    {
        FileHelper::removeDirectory($this->prefixPath($path));
    }

    public function renameDirectory(string $path, string $newName): void
    {
        $fullPath = $this->prefixPath($path);
        if (!is_dir($fullPath)) {
            throw new FsObjectNotFoundException("No folder exists at path: `$path`.");
        }

        $newPath = dirname($fullPath).DIRECTORY_SEPARATOR.$newName;
        if (!rename($fullPath, $newPath)) {
            throw new FsException("Unable to rename directory `$path` to `$newName`.");
        }
    }

    private function prefixPath(string $path = ''): string
    {
        $path = FileHelper::normalizePath($path);
        if (!Path::ensurePathIsContained($path)) {
            throw new FsException("The path `$path` is not contained.");
        }

        return $this->rootPath().DIRECTORY_SEPARATOR.$path;
    }

    private function rootPath(): string
    {
        return FileHelper::normalizePath(App::parseEnv($this->rootPath) ?? '');
    }

    private function controlPath(): string
    {
        return FileHelper::normalizePath(App::parseEnv($this->controlPath) ?? '');
    }
}
