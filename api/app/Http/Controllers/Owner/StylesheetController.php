<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\Response;

/** `GET /owner.css`: the portal's one stylesheet (no session, no audit). */
final class StylesheetController extends Controller
{
    public function __invoke(): Response
    {
        $css = @file_get_contents(resource_path('css/owner.css'));

        return response((string) $css, 200, ['Content-Type' => 'text/css; charset=UTF-8']);
    }
}
