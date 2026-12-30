<?php

namespace App\Support\Logging;

use Illuminate\Log\Logger;

/**
 * The tap of every log channel (config/logging.php, L269.2): the request's context first, then the
 * masking, so nothing reaches a handler before MaskSensitive has run. Monolog runs the processor
 * pushed last first.
 */
final class Masking
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();
        if (! method_exists($monolog, 'pushProcessor')) {
            return;
        }
        $monolog->pushProcessor(new MaskSensitive);
        $monolog->pushProcessor(new RequestContext);
    }
}
