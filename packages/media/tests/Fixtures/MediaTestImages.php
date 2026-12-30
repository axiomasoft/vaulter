<?php

declare(strict_types=1);

namespace Vaulter\Media\Tests\Fixtures;

use RuntimeException;

/**
 * In-memory raster image generator for media attachment & conversion tests (zero static binary blobs).
 */
final class MediaTestImages
{
    /** Generate a solid-color PNG of the requested dimensions. */
    public static function png(int $width = 320, int $height = 200, int $r = 30, int $g = 120, int $b = 220): string
    {
        $image = imagecreatetruecolor($width, $height);
        if ($image === false) {
            throw new RuntimeException('Unable to allocate GD test canvas.');
        }

        $color = imagecolorallocate($image, $r, $g, $b);
        if ($color !== false) {
            imagefilledrectangle($image, 0, 0, $width, $height, $color);
        }

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /**
     * Generate a horizontal split PNG: left half bright red, right half bright blue.
     * Used to verify focal-point-aware cover crops select the intended region.
     */
    public static function splitRedBluePng(int $width = 400, int $height = 100): string
    {
        $image = imagecreatetruecolor($width, $height);
        if ($image === false) {
            throw new RuntimeException('Unable to allocate GD test canvas.');
        }

        $red = imagecolorallocate($image, 240, 20, 20);
        $blue = imagecolorallocate($image, 20, 40, 240);
        $mid = intdiv($width, 2);
        if ($red !== false) {
            imagefilledrectangle($image, 0, 0, $mid - 1, $height, $red);
        }
        if ($blue !== false) {
            imagefilledrectangle($image, $mid, 0, $width, $height, $blue);
        }

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
