<?php

namespace App\Support;

use RuntimeException;

/**
 * Turns whatever a teacher uploads into a plain, small avatar JPEG.
 *
 * Phones hand us camera originals: a Galaxy S24 photo is 1348x1858, half a
 * megabyte, and an "Ultra HDR" JPEG — a second gain-map image appended after
 * the first, which tells HDR displays to push highlights up to ~5x SDR white.
 * On a Mac's XDR screen that made one teacher's photo glow brighter than the
 * page around it. Re-encoding through GD keeps only the primary image and
 * drops every metadata segment (XMP, MPF, EXIF), so the gain map is gone; the
 * resize takes the file from ~540 KB to a few dozen, for a 96px circle.
 *
 * GD does not read ICC profiles, so a Display P3 photo comes out marginally
 * less saturated than the original. For a face in a circle that is invisible;
 * a correct conversion would need Imagick, which the image does not ship.
 */
class AvatarImage
{
    /** Longest side, in pixels: the largest avatar is 96 CSS px, so 3x retina plus headroom. */
    public const MAX_SIDE = 512;

    public const QUALITY = 85;

    /** @return string JPEG bytes */
    public static function normalize(string $bytes): string
    {
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            throw new RuntimeException('Not a readable image.');
        }

        $source = self::orient($source, $bytes);

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, self::MAX_SIDE / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));

        // A white canvas, so a transparent PNG does not turn black as JPEG.
        $canvas = imagecreatetruecolor($w, $h);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $w, $h, $width, $height);

        ob_start();
        imagejpeg($canvas, null, self::QUALITY);

        return (string) ob_get_clean();
    }

    /**
     * Apply the EXIF orientation, which is about to be stripped along with the
     * rest of the metadata — without this a portrait taken sideways would
     * lose the flag that turned it upright.
     */
    private static function orient(\GdImage $image, string $bytes): \GdImage
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($bytes, "\xFF\xD8")) {
            return $image;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
        $rotated = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };

        return $rotated ?: $image;
    }
}
