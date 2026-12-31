<?php

namespace App\Modules\Assistant\Support;

use App\Modules\Kernel\Http\Errors\ApiException;
use GdImage;

/**
 * A photo from a member, drawn anew: only what can be seen on it is left. Where and with what it was taken, which a phone
 * writes into the file, is never kept and never sent on.
 */
final class PhotoFile
{
    public const string MIME = 'image/jpeg';

    /** The longer side. Claude reads no more than this. */
    private const int MAX_SIDE = 2000;

    /** Unpacked, a pixel takes four bytes of memory, however small the file is. */
    private const int MAX_PIXELS = 25_000_000;

    private const int QUALITY = 85;

    /**
     * @return string the bytes of a JPEG
     *
     * @throws ApiException `422 validation_failed` on `photo`
     */
    public static function clean(string $path): string
    {
        $size = @getimagesize($path, $segments);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw self::refused('photo_unreadable');
        }
        [$width, $height] = $size;
        if ($width * $height > self::MAX_PIXELS) {
            throw self::refused('photo_pixels');
        }
        $source = @imagecreatefromstring((string) file_get_contents($path));
        if ($source === false) {
            throw self::refused('photo_unreadable');
        }

        $scale = min(1, self::MAX_SIDE / max($width, $height));
        $image = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        // Behind what is transparent. A JPEG would make it black.
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
        imagecopyresampled($image, $source, 0, 0, 0, 0, imagesx($image), imagesy($image), $width, $height);
        unset($source);

        $image = self::upright($image, self::orientation((string) ($segments['APP1'] ?? '')));
        ob_start();
        imagejpeg($image, null, self::QUALITY);

        return (string) ob_get_clean();
    }

    /** Phones save a photo as the sensor saw it, with a note of how to turn it. */
    private static function upright(GdImage $image, int $orientation): GdImage
    {
        $angle = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0;
        if ($angle !== 0) {
            $image = imagerotate($image, $angle, 0) ?: throw self::refused('photo_unreadable');
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        return $image;
    }

    /** The note, 1 to 8, out of the EXIF of a JPEG. PHP's `exif` extension is not there everywhere the tests run. */
    private static function orientation(string $exif): int
    {
        if (! str_starts_with($exif, "Exif\0\0")) {
            return 1;
        }
        $tiff = substr($exif, 6);
        [$short, $long] = str_starts_with($tiff, 'II') ? ['v', 'V'] : ['n', 'N'];
        $read = fn (string $format, int $at): int => strlen($tiff) >= $at + 4 ? (int) (unpack($format, $tiff, $at)[1] ?? 0) : 0;

        $directory = $read($long, 4);
        for ($i = 0, $count = $read($short, $directory); $i < $count; $i++) {
            $entry = $directory + 2 + 12 * $i;
            if ($read($short, $entry) === 0x0112) {
                return $read($short, $entry + 8);
            }
        }

        return 1;
    }

    private static function refused(string $why): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => ['photo' => [(string) __('assistant::validation.'.$why)]]]);
    }
}
