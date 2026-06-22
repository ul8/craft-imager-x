<?php
/**
 * Imager X plugin for Craft CMS
 *
 * Temporary console command to reproduce the source-cache temp-file race.
 */

namespace spacecatninja\imagerx\console\controllers;

use Craft;
use craft\elements\Asset;
use craft\fs\MissingFs;
use craft\helpers\FileHelper;
use craft\models\AssetIndexData;
use craft\models\Volume;
use spacecatninja\imagerx\fs\RaceReproFs;
use spacecatninja\imagerx\ImagerX;
use spacecatninja\imagerx\models\LocalSourceImageModel;
use Throwable;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\BaseConsole;

class ReproduceSourceCacheRaceController extends Controller
{
    public bool $keep = false;
    public int $sleepUs = 25000;
    public int $signalAfterBytes = 0;
    public int $timeout = 45;
    public int $transformWidth = 721;
    public int $assetId = 0;
    public string $worker = '';
    public string $runId = '';

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), [
            'keep',
            'sleepUs',
            'signalAfterBytes',
            'timeout',
            'transformWidth',
            'assetId',
            'worker',
            'runId',
        ]);
    }

    public function optionAliases(): array
    {
        return [
            'k' => 'keep',
        ];
    }

    public function actionIndex(): int
    {
        if (!function_exists('proc_open')) {
            $this->error('proc_open() is required for this reproduction.');
            return ExitCode::UNAVAILABLE;
        }

        if (!extension_loaded('gd')) {
            $this->error('The PHP GD extension is required to generate the visual JPEG fixture.');
            return ExitCode::UNAVAILABLE;
        }

        $runId = 'imagerxRace'.date('YmdHis').bin2hex(random_bytes(3));
        $basePath = Craft::$app->getPath()->getRuntimePath().'/imager-x-source-cache-race/'.$runId;
        $volumeRoot = $basePath.'/volume';
        $controlPath = $basePath.'/control';
        $logPath = $basePath.'/logs';
        $sourceFilename = 'race-source-'.$runId.'.jpg';
        $sourcePath = $volumeRoot.'/'.$sourceFilename;
        $fsHandle = lcfirst($runId).'Fs';
        $volumeHandle = lcfirst($runId).'Volume';
        $fs = null;
        $volume = null;
        $asset = null;

        FileHelper::createDirectory($volumeRoot);
        FileHelper::createDirectory($controlPath);
        FileHelper::createDirectory($logPath);
        $this->createVisualJpeg($sourcePath);

        $sourceBytes = filesize($sourcePath);
        if ($sourceBytes === false) {
            $this->error('Unable to determine generated source image size.');
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $signalAfterBytes = $this->signalAfterBytes > 0
            ? min($this->signalAfterBytes, $sourceBytes)
            : (int)floor($sourceBytes * 0.85);

        try {
            $fs = new RaceReproFs([
                'name' => 'Imager X Race Repro FS '.$runId,
                'handle' => $fsHandle,
                'rootPath' => $volumeRoot,
                'controlPath' => $controlPath,
                'signalAfterBytes' => $signalAfterBytes,
                'sleepUs' => $this->sleepUs,
            ]);

            if (!Craft::$app->getFs()->saveFilesystem($fs)) {
                $this->error('Unable to save temporary repro filesystem.');
                return ExitCode::UNSPECIFIED_ERROR;
            }

            $volume = new Volume([
                'name' => 'Imager X Race Repro Volume '.$runId,
                'handle' => $volumeHandle,
            ]);
            $volume->setFs($fs);

            if (!Craft::$app->getVolumes()->saveVolume($volume)) {
                $this->error('Unable to save temporary repro volume.');
                return ExitCode::UNSPECIFIED_ERROR;
            }

            $volume = Craft::$app->getVolumes()->getVolumeByHandle($volumeHandle);
            if (!$volume) {
                $this->error('Unable to reload temporary repro volume.');
                return ExitCode::UNSPECIFIED_ERROR;
            }

            $asset = Craft::$app->getAssetIndexer()->indexFileByEntry(new AssetIndexData([
                'volumeId' => $volume->id,
                'uri' => $sourceFilename,
                'size' => $sourceBytes,
                'timestamp' => new \DateTime(),
                'isDir' => false,
                'inProgress' => true,
            ]), false, true);
            ImagerX::$plugin->imagerx->removeTransformsForAsset($asset);

            $sourceModel = new LocalSourceImageModel($asset);
            $sourceCachePath = $sourceModel->getFilePath();
            $temporarySourcePath = $sourceModel->getTemporaryFilePath();
            @unlink($sourceCachePath);
            @unlink($temporarySourcePath);

            $this->message('Created real Craft asset '.$asset->id.' on temporary non-local volume '.$volume->handle.'.');
            $this->message('Source fixture: '.$sourcePath.' ('.$sourceBytes.' bytes)');
            $this->message('Imager source cache target: '.$sourceCachePath);

            $workerA = $this->startWorker('A', $asset, $runId, $this->transformWidth, $signalAfterBytes, $logPath);
            if (!$this->waitForFile($controlPath.'/a-read-started', 10.0)) {
                $this->terminateWorker($workerA);
                $this->error('Worker A did not start reading the source file.');
                return ExitCode::UNSPECIFIED_ERROR;
            }

            $workerB = $this->startWorker('B', $asset, $runId, $this->transformWidth + 1, $signalAfterBytes, $logPath);

            $exitA = $this->waitForWorker($workerA, $this->timeout);
            $exitB = $this->waitForWorker($workerB, $this->timeout);

            clearstatcache(true, $sourceCachePath);
            $cacheBytes = is_file($sourceCachePath) ? filesize($sourceCachePath) : false;
            $cacheImageSize = is_file($sourceCachePath) ? @getimagesize($sourceCachePath) : false;

            $this->message('Worker A exit: '.$exitA.'; log: '.$workerA['stdout']);
            $this->message('Worker B exit: '.$exitB.'; log: '.$workerB['stdout']);

            if ($cacheBytes !== false) {
                $this->message('Final Imager source cache size: '.$cacheBytes.' bytes');
            }

            if (is_array($cacheImageSize)) {
                $this->message('Final Imager source cache decodes as '.$cacheImageSize[0].'x'.$cacheImageSize[1].'.');
            } else {
                $this->message('Final Imager source cache does not decode cleanly.');
            }

            if ($cacheBytes !== false && $cacheBytes >= 1024 && $cacheBytes < $sourceBytes) {
                $this->success('Reproduced: Imager accepted a partial source cache file created by concurrent normal transform requests.');
                return ExitCode::OK;
            }

            $this->error('Did not reproduce a partial source cache. Try increasing --sleepUs.');
            return ExitCode::UNSPECIFIED_ERROR;
        } catch (Throwable $throwable) {
            $this->error($throwable::class.': '.$throwable->getMessage());
            return ExitCode::UNSPECIFIED_ERROR;
        } finally {
            if (!$this->keep) {
                $this->cleanup($asset, $volume, $fs, $basePath);
            } else {
                $this->message('Keeping repro files and Craft records for inspection because --keep was passed.');
                $this->message('Run directory: '.$basePath);
            }
        }
    }

    public function actionWorker(): int
    {
        $worker = strtoupper($this->worker);
        if ($this->assetId <= 0 || !in_array($worker, ['A', 'B'], true)) {
            $this->error('Worker mode requires --assetId and --worker=A|B.');
            return ExitCode::USAGE;
        }

        putenv('IMAGERX_RACE_WORKER='.$worker);
        $_ENV['IMAGERX_RACE_WORKER'] = $worker;
        $_SERVER['IMAGERX_RACE_WORKER'] = $worker;

        try {
            $asset = Asset::find()->id($this->assetId)->status(null)->one();
            if (!$asset) {
                $this->error('Unable to find asset '.$this->assetId.'.');
                return ExitCode::NOINPUT;
            }

            $volume = $asset->getVolume();
            if ($this->runId !== '') {
                $basePath = Craft::$app->getPath()->getRuntimePath().'/imager-x-source-cache-race/'.$this->runId;
                $volume->setFs(new RaceReproFs([
                    'name' => 'Imager X Race Repro FS '.$this->runId,
                    'handle' => lcfirst($this->runId).'Fs',
                    'rootPath' => $basePath.'/volume',
                    'controlPath' => $basePath.'/control',
                    'signalAfterBytes' => $this->signalAfterBytes,
                    'sleepUs' => $this->sleepUs,
                ]));
            }

            $fs = $volume->getFs();
            $this->message("Worker $worker env IMAGERX_RACE_WORKER=".(getenv('IMAGERX_RACE_WORKER') ?: ''));
            $this->message("Worker $worker volume FS=".$fs::class);
            if ($fs instanceof MissingFs) {
                $this->message("Worker $worker MissingFs error=".($fs->errorMessage ?? ''));
            }
            $this->message("Worker $worker transforming asset {$asset->id} at width {$this->transformWidth}.");
            $transformedImage = ImagerX::$plugin->imagerx->transformImage($asset, ['width' => $this->transformWidth]);
            $images = is_array($transformedImage) ? $transformedImage : [$transformedImage];

            foreach ($images as $image) {
                if ($image === null) {
                    continue;
                }

                $this->message("Worker $worker wrote {$image->getPath()} (".($image->getSize() ?? 0).' bytes).');
            }

            return ExitCode::OK;
        } catch (Throwable $throwable) {
            $this->error("Worker $worker failed: ".$throwable::class.': '.$throwable->getMessage());
            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    private function startWorker(string $worker, Asset $asset, string $runId, int $width, int $signalAfterBytes, string $logPath): array
    {
        $stdout = $logPath.'/worker-'.$worker.'.out.log';
        $stderr = $logPath.'/worker-'.$worker.'.err.log';
        $craft = $this->craftScriptPath();
        $command = [
            PHP_BINARY,
            $craft,
            'imager-x/reproduce-source-cache-race/worker',
            '--assetId='.$asset->id,
            '--worker='.$worker,
            '--runId='.$runId,
            '--transformWidth='.$width,
            '--signalAfterBytes='.$signalAfterBytes,
            '--sleepUs='.$this->sleepUs,
        ];

        $environment = getenv();
        if (!is_array($environment)) {
            $environment = [];
        }

        $process = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['file', $stdout, 'w'],
            2 => ['file', $stderr, 'w'],
        ], $pipes, dirname($craft), array_merge($environment, [
            'IMAGERX_RACE_WORKER' => $worker,
        ]));

        if (!is_resource($process)) {
            throw new \RuntimeException('Unable to start worker '.$worker.'.');
        }

        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        return [
            'worker' => $worker,
            'process' => $process,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }

    private function waitForWorker(array $worker, int $timeoutSeconds): int
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (true) {
            $status = proc_get_status($worker['process']);
            if (!$status['running']) {
                $exitCode = is_int($status['exitcode']) ? $status['exitcode'] : 0;
                proc_close($worker['process']);

                return $exitCode;
            }

            if (microtime(true) >= $deadline) {
                $this->terminateWorker($worker);
                return 124;
            }

            usleep(100000);
        }
    }

    private function terminateWorker(array $worker): void
    {
        if (isset($worker['process']) && is_resource($worker['process'])) {
            proc_terminate($worker['process']);
            proc_close($worker['process']);
        }
    }

    private function waitForFile(string $path, float $timeoutSeconds): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;
        while (!file_exists($path)) {
            if (microtime(true) >= $deadline) {
                return false;
            }

            usleep(10000);
        }

        return true;
    }

    private function craftScriptPath(): string
    {
        $craft = defined('CRAFT_BASE_PATH') ? CRAFT_BASE_PATH.'/craft' : ($_SERVER['SCRIPT_FILENAME'] ?? 'craft');
        if (!is_file($craft)) {
            throw new \RuntimeException('Unable to determine the Craft console script path.');
        }

        return $craft;
    }

    private function createVisualJpeg(string $path): void
    {
        $width = 1600;
        $height = 1200;
        $image = imagecreatetruecolor($width, $height);
        if (!$image instanceof \GdImage) {
            throw new \RuntimeException('Unable to create JPEG fixture.');
        }

        for ($y = 0; $y < $height; $y++) {
            $red = (int)round(20 + 180 * ($y / $height));
            $green = (int)round(160 - 100 * ($y / $height));
            $blue = (int)round(220 - 140 * ($y / $height));
            $color = imagecolorallocate($image, $red, $green, $blue);
            imageline($image, 0, $y, $width, $y, $color);
        }

        $white = imagecolorallocate($image, 255, 255, 255);
        $black = imagecolorallocate($image, 0, 0, 0);
        $red = imagecolorallocate($image, 220, 40, 35);
        $yellow = imagecolorallocate($image, 255, 230, 70);

        for ($x = 0; $x < $width; $x += 100) {
            imageline($image, $x, 0, $x, $height, $white);
        }

        for ($y = 0; $y < $height; $y += 100) {
            imageline($image, 0, $y, $width, $y, $white);
        }

        imagefilledrectangle($image, 0, $height - 220, $width, $height, $red);
        imagefilledrectangle($image, 0, $height - 220, $width, $height - 170, $yellow);
        imagestring($image, 5, 40, 40, 'Imager X source-cache race repro: complete source image.', $black);
        imagestring($image, 5, 40, $height - 140, 'BOTTOM OF COMPLETE SOURCE IMAGE', $white);

        if (!imagejpeg($image, $path, 92)) {
            imagedestroy($image);
            throw new \RuntimeException('Unable to write JPEG fixture.');
        }

        imagedestroy($image);
    }

    private function cleanup(?Asset $asset, ?Volume $volume, ?RaceReproFs $fs, string $basePath): void
    {
        try {
            if ($asset && $asset->id) {
                $asset->keepFileOnDelete = true;
                Craft::$app->getElements()->deleteElement($asset, true);
            }

            if ($volume && $volume->id) {
                Craft::$app->getVolumes()->deleteVolume($volume);
            }

            if ($fs) {
                Craft::$app->getFs()->removeFilesystem($fs);
            }

            FileHelper::removeDirectory($basePath);
        } catch (Throwable $throwable) {
            $this->error('Cleanup failed: '.$throwable->getMessage());
        }
    }

    private function success(string $text): void
    {
        $this->stdout($text.PHP_EOL, BaseConsole::FG_GREEN);
    }

    private function message(string $text): void
    {
        $this->stdout($text.PHP_EOL, BaseConsole::FG_GREY);
    }

    private function error(string $text): void
    {
        $this->stdout($text.PHP_EOL, BaseConsole::FG_RED);
    }
}
