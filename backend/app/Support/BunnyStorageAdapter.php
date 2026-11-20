<?php

namespace App\Support;

use GuzzleHttp\Psr7\StreamWrapper;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use League\MimeTypeDetection\ExtensionMimeTypeDetector;

/**
 * Bunny.net Storage zone as a Laravel disk (driver "bunny"), using Bunny's Storage HTTP API:
 *   PUT / GET / DELETE https://{region.}storage.bunnycdn.com/{zone}/{path}   (header AccessKey: zone password)
 * Files stay private: the app streams them to signed-in users (no public Pull Zone needed).
 *
 * $fallback (the old cPanel folder) is read when a file is not on Bunny yet, so switching over is seamless while
 * `php artisan morena:files-to-bunny` copies the existing files across. New files are only written to Bunny.
 */
class BunnyStorageAdapter implements FilesystemAdapter
{
    private ExtensionMimeTypeDetector $mime;

    /** $root: a folder inside the zone that this disk is limited to (SaaS: tenants/{id}). */
    public function __construct(private string $zone, private string $key, private string $region = '', private ?LocalFilesystemAdapter $fallback = null, private string $root = '')
    {
        $this->mime = new ExtensionMimeTypeDetector;
    }

    public function baseUrl(): string
    {
        $host = ($this->region !== '' && $this->region !== 'de' ? $this->region.'.' : '').'storage.bunnycdn.com';
        $root = trim($this->root, '/');

        return 'https://'.$host.'/'.$this->zone.'/'.($root !== '' ? implode('/', array_map('rawurlencode', explode('/', $root))).'/' : '');
    }

    private function url(string $path): string
    {
        return $this->baseUrl().implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
    }

    private function http(bool $retry = true): PendingRequest
    {
        $h = Http::withHeaders(['AccessKey' => $this->key])->timeout(300)->connectTimeout(15);

        return $retry ? $h->retry(2, 500, throw: false) : $h; // a stream body can only be sent once
    }

    /** GET as a stream (optionally a byte range) — null when the file is not on Bunny. */
    public function fetch(string $path, ?string $range = null): ?Response
    {
        $r = $this->http()->withOptions(['stream' => true])->withHeaders($range ? ['Range' => $range] : [])->get($this->url($path));
        if ($r->status() === 404) {
            return null;
        }
        if (! $r->successful()) {
            throw UnableToReadFile::fromLocation($path, 'Bunny storage answered '.$r->status());
        }

        return $r;
    }

    public function existsOnBunny(string $path): bool
    {
        $r = $this->fetch($path, 'bytes=0-0');
        $r?->toPsrResponse()->getBody()->close();

        return $r !== null;
    }

    // ---- writing --------------------------------------------------------------------------------

    public function write(string $path, string $contents, Config $config): void
    {
        $r = $this->http()->withBody($contents, 'application/octet-stream')
            ->withHeaders(['Checksum' => strtoupper(hash('sha256', $contents))])->put($this->url($path));
        if (! $r->successful()) {
            throw UnableToWriteFile::atLocation($path, 'Bunny storage answered '.$r->status().' '.$r->body());
        }
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $r = $this->http(false)->withBody(Utils::streamFor($contents), 'application/octet-stream')->put($this->url($path));
        if (! $r->successful()) {
            throw UnableToWriteFile::atLocation($path, 'Bunny storage answered '.$r->status().' '.$r->body());
        }
    }

    public function delete(string $path): void
    {
        $r = $this->http()->delete($this->url($path));
        if (! $r->successful() && $r->status() !== 404) {
            throw UnableToDeleteFile::atLocation($path, 'Bunny storage answered '.$r->status());
        }
        if ($this->fallback && $this->fallback->fileExists($path)) {
            $this->fallback->delete($path);
        }
    }

    public function deleteDirectory(string $path): void
    {
        $this->http()->delete($this->url(rtrim($path, '/').'/'));
        $this->fallback?->deleteDirectory($path);
    }

    public function createDirectory(string $path, Config $config): void
    {
        // Bunny creates folders automatically when a file is uploaded into them.
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $this->writeStream($destination, $this->readStream($source), $config);
        } catch (\Throwable $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e);
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $this->copy($source, $destination, $config);
            $this->delete($source);
        } catch (\Throwable $e) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $e);
        }
    }

    // ---- reading --------------------------------------------------------------------------------

    public function fileExists(string $path): bool
    {
        return $this->existsOnBunny($path) || (bool) $this->fallback?->fileExists($path);
    }

    public function directoryExists(string $path): bool
    {
        $r = $this->http()->get($this->url(rtrim($path, '/').'/'));

        return ($r->successful() && is_array($r->json()) && $r->json() !== []) || (bool) $this->fallback?->directoryExists($path);
    }

    public function read(string $path): string
    {
        $r = $this->fetch($path);
        if ($r) {
            return $r->toPsrResponse()->getBody()->getContents();
        }
        if ($this->fallback?->fileExists($path)) {
            return $this->fallback->read($path);
        }
        throw UnableToReadFile::fromLocation($path, 'Not found');
    }

    public function readStream(string $path)
    {
        $r = $this->fetch($path);
        if ($r) {
            return StreamWrapper::getResource($r->toPsrResponse()->getBody());
        }
        if ($this->fallback?->fileExists($path)) {
            return $this->fallback->readStream($path);
        }
        throw UnableToReadFile::fromLocation($path, 'Not found');
    }

    public function fileSize(string $path): FileAttributes
    {
        $r = $this->fetch($path, 'bytes=0-0');
        if ($r) {
            $range = $r->header('Content-Range');
            $r->toPsrResponse()->getBody()->close();
            $size = $range && preg_match('#/(\d+)$#', $range, $m) ? (int) $m[1] : (int) $r->header('Content-Length');

            return new FileAttributes($path, $size);
        }
        if ($this->fallback?->fileExists($path)) {
            return $this->fallback->fileSize($path);
        }
        throw UnableToRetrieveMetadata::fileSize($path, 'Not found');
    }

    public function mimeType(string $path): FileAttributes
    {
        return new FileAttributes($path, null, null, null, $this->mime->detectMimeTypeFromPath($path) ?? 'application/octet-stream');
    }

    public function lastModified(string $path): FileAttributes
    {
        return new FileAttributes($path, null, null, time());
    }

    public function visibility(string $path): FileAttributes
    {
        return new FileAttributes($path, null, 'private');
    }

    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, 'Bunny storage files are always private.');
    }

    public function listContents(string $path, bool $deep): iterable
    {
        $r = $this->http()->get($this->url(rtrim($path, '/').'/'));
        if (! $r->successful()) {
            return;
        }
        foreach ($r->json() ?? [] as $o) {
            $p = trim(substr($o['Path'] ?? '', strlen('/'.$this->zone.'/')).($o['ObjectName'] ?? ''), '/');
            if (! empty($o['IsDirectory'])) {
                yield new DirectoryAttributes($p);
                if ($deep) {
                    yield from $this->listContents($p, true);
                }
            } else {
                yield new FileAttributes($p, (int) ($o['Length'] ?? 0), null, isset($o['LastChanged']) ? strtotime($o['LastChanged']) : null);
            }
        }
    }
}
