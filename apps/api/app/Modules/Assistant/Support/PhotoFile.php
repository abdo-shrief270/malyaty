<?php

namespace App\Modules\Assistant\Support;

use App\Modules\Kernel\Http\Errors\ApiException;
use Closure;
use GdImage;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * A photo from a member, drawn anew: only what can be seen on it is left. Where and with what it was taken, which a phone
 * writes into the file, is never kept and never sent on.
 */
final class PhotoFile
{
    public const string MIME = 'image/jpeg';

    /** The longer side. Claude reads no more than this. */
    private const int MAX_SIDE = 2000;

    /**
     * Unpacked, a pixel takes up to twelve bytes of memory, however small the file is. The clients make a photo much smaller
     * than this before they send it.
     */
    private const int MAX_PIXELS = 8_000_000;

    /** A JPEG may be drawn in several rounds, ten or so. One made of thousands takes half a minute. */
    private const int MAX_ROUNDS = 100;

    /** How long to wait while others are drawn. One takes about half a second. */
    private const string WAIT = '4s';

    /** Of PostgreSQL, when the wait is over. */
    private const string LOCK_NOT_AVAILABLE = '55P03';

    private const int QUALITY = 85;

    /**
     * @return string the bytes of a JPEG
     *
     * @throws ApiException `422 validation_failed` on `photo`, or `503 service_unavailable` when too many come at once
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

        return self::inTurn(fn (): string => self::draw($path, $width, $height, self::orientation((string) ($segments['APP1'] ?? ''))));
    }

    /**
     * One at a time on the whole server, which is one process with memory for only a few. The turn ends with the transaction,
     * also when the process does.
     *
     * @param  Closure(): string  $draw
     */
    private static function inTurn(Closure $draw): string
    {
        return DB::transaction(function (Connection $db) use ($draw): string {
            try {
                self::takeTurn($db);
            } catch (QueryException $e) {
                throw $e->getCode() === self::LOCK_NOT_AVAILABLE ? ApiException::make(503, 'service_unavailable') : $e;
            }

            return $draw();
        });
    }

    /** Until the end of the transaction. */
    public static function takeTurn(Connection $db): void
    {
        $db->statement("set local lock_timeout = '".self::WAIT."'");
        $db->select("select pg_advisory_xact_lock(hashtextextended('assistant-photo', 0))");
    }

    private static function draw(string $path, int $width, int $height, int $orientation): string
    {
        $bytes = (string) file_get_contents($path);
        $source = substr_count($bytes, "\xFF\xDA") > self::MAX_ROUNDS ? false : @imagecreatefromstring($bytes);
        unset($bytes);
        if ($source === false) {
            throw self::refused('photo_unreadable');
        }

        $scale = min(1, self::MAX_SIDE / max($width, $height));
        $image = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        // Behind what is transparent. A JPEG would make it black.
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
        imagecopyresampled($image, $source, 0, 0, 0, 0, imagesx($image), imagesy($image), $width, $height);
        unset($source);

        $image = self::upright($image, $orientation);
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
