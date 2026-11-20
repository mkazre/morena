<?php

namespace App\Services;

use App\Support\BunnyStorageAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Uploaded files on the configured disk (FILESYSTEM_DISK): "bunny" (Bunny.net Storage) in production, "local" in dev.
 * Files are always private — they reach users only through these responses, after the app has checked access.
 */
class FileStore
{
    public const ALLOWED_MIMES = 'pdf,jpg,jpeg,png,doc,docx';

    public const MAX_KB = 10240; // 10MB, matches the client upload page copy

    public function put(UploadedFile $file, string $folder): string
    {
        return $file->store($folder);
    }

    /** Download, or with $inline open it in the browser (PDFs and images show in a new tab). */
    public function download(string $path, string $name, bool $inline = false): Response
    {
        $ext = pathinfo($path, PATHINFO_EXTENSION);
        $filename = str_ends_with(strtolower($name), '.'.$ext) ? $name : $name.'.'.$ext;

        return self::serve($path, null, $filename, $inline);
    }

    /** The Bunny adapter when files live on Bunny, else null. */
    public static function bunny(): ?BunnyStorageAdapter
    {
        $adapter = Storage::disk()->getAdapter();

        return $adapter instanceof BunnyStorageAdapter ? $adapter : null;
    }

    /**
     * Stream a stored file to the browser, passing Range requests through so videos can be scrubbed.
     * Files not yet copied to Bunny are served from the old server folder.
     */
    public static function serve(string $path, ?string $mime = null, ?string $filename = null, bool $inline = true, array $headers = []): Response
    {
        $mime ??= Storage::mimeType($path) ?: 'application/octet-stream';
        $disposition = $filename ? HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment', $filename, preg_replace('/[^\x20-\x7e]/', '_', $filename)) : null;
        // The caller's headers win (e.g. public caching for branding images).
        $headers = $headers + ['Content-Type' => $mime, 'Cache-Control' => 'private, max-age=3600'] + ($disposition ? ['Content-Disposition' => $disposition] : []);

        $bunny = self::bunny();
        if ($bunny) {
            $r = $bunny->fetch($path, request()->header('Range'));
            if ($r) {
                $body = $r->toPsrResponse()->getBody();
                foreach (['Content-Length', 'Content-Range'] as $h) {
                    if ($r->header($h) !== '') {
                        $headers[$h] = $r->header($h);
                    }
                }
                $headers['Accept-Ranges'] = 'bytes';

                return new StreamedResponse(function () use ($body) {
                    while (! $body->eof()) {
                        echo $body->read(1024 * 256);
                        flush();
                    }
                }, $r->status() === 206 ? 206 : 200, $headers);
            }
            // Agencies on the platform have no files from before Bunny: never look in the server folder for them.
            abort_if(app(\App\Platform\Tenancy::class)->active(), 404, 'File not found.');
            $local = storage_path('app/private/'.ltrim($path, '/'));
            abort_unless(is_file($local), 404, 'File not found.');

            return response()->file($local, $headers);
        }

        abort_unless(Storage::exists($path), 404, 'File not found.');

        return response()->file(Storage::path($path), $headers);
    }

    /** A local copy of a stored file (e.g. to attach to an email); the caller deletes it. */
    public static function tempCopy(string $path): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mrn');
        $in = Storage::readStream($path);
        $out = fopen($tmp, 'wb');
        stream_copy_to_stream($in, $out);
        fclose($out);
        is_resource($in) && fclose($in);

        return $tmp;
    }
}
