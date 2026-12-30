<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /owner.css`: the portal's one stylesheet (no session, no cookie, no audit). L283.14:
 * `Cache-Control: public, max-age=3600`, which the portal's gate keeps.
 */
final class StylesheetController extends Controller
{
    public const CACHE_CONTROL = 'public, max-age=3600';

    public function __invoke(): Response
    {
        $css = @file_get_contents(resource_path('css/owner.css'));

        return response((string) $css, 200, ['Content-Type' => 'text/css; charset=UTF-8', 'Cache-Control' => self::CACHE_CONTROL]);
    }
}
