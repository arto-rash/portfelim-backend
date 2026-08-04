<?php

namespace App\Support;

/**
 * Brand artwork for generated documents.
 *
 * Exports are the one place our branding leaves the product — a printed exam
 * gets handed to thirty students who may never see the site. dompdf resolves
 * <img src> against the filesystem, which means chroot and open_basedir get a
 * vote; a data URI sidesteps that entirely and keeps the PDF self-contained.
 *
 * The ink build is deliberate: exam sheets are printed, often on a mono laser,
 * and the violet mark would come out as indeterminate grey. See
 * logo-assets/README.md — ink is the one-colour print variant.
 */
class BrandAssets
{
    private static ?string $markInk = null;

    /** Ink mark as a base64 data URI, read once per request. */
    public static function markInkDataUri(): string
    {
        if (self::$markInk !== null) {
            return self::$markInk;
        }

        $path = resource_path('brand/mark-ink.png');
        $bytes = is_readable($path) ? file_get_contents($path) : false;

        // A missing logo must never take an export down with it: the caller
        // renders an <img> with an empty src, which draws nothing.
        return self::$markInk = $bytes === false
            ? ''
            : 'data:image/png;base64,'.base64_encode($bytes);
    }
}
