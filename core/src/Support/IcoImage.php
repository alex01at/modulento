<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

/**
 * An uploaded .ico file, put together anew from the pictures in it. Kept as
 * an icon file rather than turned into one picture, because it often brings
 * a drawing of its own for each small size.
 */
final class IcoImage
{
    private const MAX_PICTURES = 32;
    private const MAX_EDGE = 1024;

    /** The rebuilt file, or null if anything in it is not a picture. */
    public static function rebuild(string $content): ?string
    {
        $head = strlen($content) >= 6 ? unpack('vreserved/vtype/vcount', $content) : null;
        if (!$head || $head['reserved'] !== 0 || $head['type'] !== 1 || $head['count'] < 1 || $head['count'] > self::MAX_PICTURES
            || strlen($content) < 6 + 16 * $head['count']) {
            return null;
        }

        $directory = '';
        $pictures = '';
        $start = 6 + 16 * $head['count'];
        for ($i = 0; $i < $head['count']; $i++) {
            $entry = unpack('Cwidth/Cheight/Ccolours/Creserved/vplanes/vbits/Vsize/Voffset', $content, 6 + 16 * $i);
            $picture = substr($content, $entry['offset'], $entry['size']);
            if ($entry['size'] < 40 || strlen($picture) !== $entry['size'] || !self::isPicture($picture)) {
                return null;
            }
            $directory .= pack('CCCCvvVV', $entry['width'], $entry['height'], $entry['colours'], 0, $entry['planes'], $entry['bits'], $entry['size'], $start + strlen($pictures));
            $pictures .= $picture;
        }

        return pack('vvv', 0, 1, $head['count']) . $directory . $pictures;
    }

    /** A PNG file, or a bitmap without its file header, as the format has it. */
    private static function isPicture(string $picture): bool
    {
        if (str_starts_with($picture, "\x89PNG\r\n\x1a\n")) {
            $info = @getimagesizefromstring($picture);

            return $info !== false && $info[2] === IMAGETYPE_PNG && max($info[0], $info[1]) <= self::MAX_EDGE && min($info[0], $info[1]) > 0;
        }

        $bitmap = unpack('Vheader/Vwidth/Vheight/vplanes/vbits/Vcompression', $picture);
        // The height counts the picture and its transparency mask.
        $height = intdiv($bitmap['height'], 2);

        return $bitmap['header'] === 40 && $bitmap['compression'] === 0 && in_array($bitmap['bits'], [1, 4, 8, 16, 24, 32], true)
            && $bitmap['width'] > 0 && $bitmap['width'] <= self::MAX_EDGE && $height > 0 && $height <= self::MAX_EDGE
            && strlen($picture) >= 40 + intdiv($bitmap['width'] * $bitmap['bits'] + 31, 32) * 4 * $height;
    }
}
