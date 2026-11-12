<?php

namespace App\Http\Controllers;

use App\Billing\Services\BrandingImages;
use Symfony\Component\HttpFoundation\Response;

/**
 * Account icons and logos for hosted pages and emails (mail clients fetch them without a session, so the random
 * file name is the only credential). Only re-encoded PNG/JPEG files exist on the disk, and they are served as
 * images that a browser can neither sniff into HTML nor run anything in.
 */
class BrandingImageController extends Controller
{
    public function __invoke(BrandingImages $images, string $file): Response
    {
        $bytes = $images->contents($file);

        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type' => BrandingImages::mime($file),
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
        ]);
    }
}
