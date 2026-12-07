<?php

namespace R2MediaSource\Support;

/**
 * Checks that a file named as an image starts like that kind of image.
 *
 * Content-Type is set from the file name, so a file named "photo.jpg" is
 * served as image/jpeg whatever it contains. Modern browsers will not render
 * HTML served as an image, so this is a second line: it stops mislabelled
 * files and simple polyglots (HTML or script named as an image) at upload.
 *
 * Fixed signatures are used rather than finfo, whose answers (AVIF in
 * particular) vary with the libmagic version on the server.
 */
final class ContentCheck
{
    /** Bytes read from the start of a file: enough for every signature below. */
    public const HEAD_BYTES = 64;

    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'jpe', 'png', 'gif', 'webp', 'avif', 'bmp', 'ico', 'tif', 'tiff'];

    /**
     * Whether files with this extension are checked.
     */
    public static function applies(string $extension): bool
    {
        return in_array(strtolower($extension), self::IMAGE_EXTENSIONS, true);
    }

    /**
     * True if the start of the file matches its (image) extension; always true
     * for extensions that are not checked.
     */
    public static function matches(string $extension, string $head): bool
    {
        return match (strtolower($extension)) {
            'jpg', 'jpeg', 'jpe' => str_starts_with($head, "\xFF\xD8\xFF"),
            'png' => str_starts_with($head, "\x89PNG\r\n\x1A\n"),
            'gif' => str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a'),
            'webp' => str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP',
            'avif' => self::isAvif($head),
            'bmp' => str_starts_with($head, 'BM'),
            'ico' => str_starts_with($head, "\x00\x00\x01\x00"),
            'tif', 'tiff' => str_starts_with($head, "II*\x00") || str_starts_with($head, "MM\x00*"),
            default => true,
        };
    }

    /**
     * ISO-BMFF "ftyp" box whose major or compatible brands include avif/avis.
     */
    private static function isAvif(string $head): bool
    {
        if (strlen($head) < 16 || substr($head, 4, 4) !== 'ftyp') {
            return false;
        }
        $boxSize = unpack('N', substr($head, 0, 4))[1];
        $brands = substr($head, 8, max(0, min($boxSize, strlen($head)) - 8));
        // Major brand, minor version, then compatible brands, 4 bytes each.
        foreach (str_split($brands, 4) as $i => $brand) {
            if ($i !== 1 && ($brand === 'avif' || $brand === 'avis')) {
                return true;
            }
        }

        return false;
    }
}
