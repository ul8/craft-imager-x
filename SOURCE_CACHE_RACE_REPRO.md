# Source Cache Race Reproduction

This temporary branch adds a Craft console command that reproduces the suspected Imager X source-cache race through normal Craft/ImagerX APIs.

It does not call `LocalSourceImageModel` directly and does not simulate the final `copy()` in isolation. The command creates a real Craft asset on a temporary non-local Craft filesystem/volume, then starts two separate `php craft` worker processes that both call `ImagerX::$plugin->imagerx->transformImage($asset, ...)`.

## Run

Install this branch in any Craft 5 project with Imager X enabled, then run:

```bash
php craft imager-x/reproduce-source-cache-race --keep
```

In DDEV:

```bash
ddev exec php craft imager-x/reproduce-source-cache-race --keep
```

Expected output includes:

```text
Reproduced: Imager accepted a partial source cache file created by concurrent normal transform requests.
```

## What It Exercises

1. A generated JPEG is indexed as a real `craft\elements\Asset`.
2. The asset lives on a temporary filesystem that is intentionally not `craft\fs\Local`, so Imager X takes the non-local volume source-cache path.
3. Worker A starts a normal transform and writes Imager X's deterministic `~filename` temp file.
4. Worker B starts a normal transform for the same asset, deleting Worker A's still-open temp path and writing a new one.
5. Worker A finishes, copies Worker B's partial temp path into the final source cache, and unlinks Worker B's temp path.
6. Worker B finishes writing to its now-unlinked temp handle, so it cannot replace the partial final source cache.
7. Imager X considers the partial source cache valid because `isValidFile()` only checks for size `>= 1024` bytes.

The run uses a custom temporary filesystem only to make the concurrent volume download timing deterministic. The failing operation itself is still a normal Craft asset transform through Imager X.

## Useful Options

```bash
php craft imager-x/reproduce-source-cache-race --keep --sleepUs=50000
```

Use `--keep` to inspect the generated source fixture, worker logs, and Imager source-cache file after the command exits. Without `--keep`, the command removes its temporary Craft records and runtime files after reporting the result.
