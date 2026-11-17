<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * One profile picture per person, used everywhere: sidebar, staff directory and profile, Agent Business Cards and the
 * public digital business card. Photos are straightened (phone EXIF rotation) and resized to 800px JPEGs.
 */
class ProfilePhoto
{
    public const RULES = ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192'];

    public static function store(User $user, UploadedFile $file): void
    {
        $jpeg = self::resized($file->getRealPath(), 800);
        $path = 'profile-photos/'.$user->id.'-'.bin2hex(random_bytes(6)).($jpeg !== null ? '.jpg' : '.'.$file->extension());
        Storage::put($path, $jpeg ?? file_get_contents($file->getRealPath()));
        $old = $user->photo_path;
        $user->forceFill(['photo_path' => $path])->save();
        if ($old) {
            rescue(fn () => Storage::delete($old), report: false);
        }
    }

    public static function remove(User $user): void
    {
        if ($user->photo_path) {
            $old = $user->photo_path;
            $user->forceFill(['photo_path' => null])->save();
            rescue(fn () => Storage::delete($old), report: false);
        }
    }

    /** Straightened and scaled JPEG bytes, or null when GD can't read the image (it is then stored as uploaded). */
    public static function resized(string $file, int $max): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! ($img = @imagecreatefromstring((string) file_get_contents($file)))) {
            return null;
        }
        if (function_exists('exif_read_data') && ($exif = @exif_read_data($file)) && ! empty($exif['Orientation'])) {
            $img = match ((int) $exif['Orientation']) { 3 => imagerotate($img, 180, 0), 6 => imagerotate($img, -90, 0), 8 => imagerotate($img, 90, 0), default => $img };
        }
        [$w, $h] = [imagesx($img), imagesy($img)];
        $scale = min(1, $max / max($w, $h));
        $out = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255)); // transparent PNGs get a white background
        imagecopyresampled($out, $img, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);
        ob_start();
        imagejpeg($out, null, 86);

        return ob_get_clean() ?: null;
    }
}
