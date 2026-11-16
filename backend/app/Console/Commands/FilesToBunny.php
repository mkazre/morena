<?php

namespace App\Console\Commands;

use App\Services\FileStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Finder\Finder;

/**
 * Moves the files already uploaded on this server (storage/app/private, and listing photos in storage/app/public)
 * to Bunny Storage. Each file is uploaded, checked on Bunny (same size), and only then removed from the server.
 * Runs for --seconds and stops, so it can be run every minute from cron until it reports "Nothing left to move".
 */
class FilesToBunny extends Command
{
    protected $signature = 'morena:files-to-bunny {--seconds=50 : Stop after this long (run it again to continue)} {--keep : Copy only — leave the server copies in place}';

    protected $description = 'Move uploaded files from the server to Bunny Storage (resumable)';

    public function handle(): int
    {
        $bunny = FileStore::bunny();
        if (! $bunny) {
            $this->error('FILESYSTEM_DISK is not "bunny" — set the BUNNY_* values in .env first.');

            return self::FAILURE;
        }
        try { // connection check: zone name, password and region
            $bunny->write('.morena-check', 'ok', new \League\Flysystem\Config);
            $bunny->delete('.morena-check');
        } catch (\Throwable $e) {
            $this->error('Cannot write to Bunny storage zone — check BUNNY_STORAGE_ZONE, BUNNY_STORAGE_PASSWORD and BUNNY_STORAGE_REGION in .env. ('.$e->getMessage().')');

            return self::FAILURE;
        }
        $lock = Cache::lock('files-to-bunny', 600);
        if (! $lock->get()) {
            $this->line('Another run is still busy — skipping.');

            return self::SUCCESS;
        }

        try {
            $stop = microtime(true) + (int) $this->option('seconds');
            $moved = 0;
            $bytes = 0;
            $failed = 0;
            $left = 0;
            $sources = [
                [(string) config('filesystems.disks.bunny.fallback_root', storage_path('app/private')), ''],
                [config('filesystems.disks.public.root').'/listing-photos', 'listing-photos/'],
            ];
            foreach ($sources as [$root, $prefix]) {
                if (! is_dir($root)) {
                    continue;
                }
                $files = Finder::create()->files()->in($root)->ignoreDotFiles(false)->notPath('#^inspections/chunks#')->notName('*.assembled')->notName('.gitignore');
                foreach ($files as $file) {
                    if (microtime(true) > $stop) {
                        $left++;

                        continue;
                    }
                    $path = $prefix.str_replace('\\', '/', $file->getRelativePathname());
                    try {
                        $size = $file->getSize();
                        $there = $bunny->existsOnBunny($path) ? $bunny->fileSize($path)->fileSize() : null;
                        if ($there !== $size) {
                            $in = fopen($file->getRealPath(), 'rb');
                            $bunny->writeStream($path, $in, new \League\Flysystem\Config);
                            is_resource($in) && fclose($in);
                            $there = $bunny->fileSize($path)->fileSize();
                        }
                        if ($there !== $size) {
                            throw new \RuntimeException("size on Bunny ($there) differs from the server ($size)");
                        }
                        if (! $this->option('keep')) {
                            @unlink($file->getRealPath());
                        }
                        $moved++;
                        $bytes += $size;
                    } catch (\Throwable $e) {
                        $failed++;
                        $this->warn($path.': '.$e->getMessage());
                    }
                }
            }
            $this->info(sprintf('Moved %d file(s), %.1f MB%s. %s', $moved, $bytes / 1048576, $failed ? ", $failed failed (will retry)" : '',
                $left ? "$left still to go — run again." : ($failed ? 'Run again to retry the failed ones.' : 'Nothing left to move.')));

            return $failed ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
