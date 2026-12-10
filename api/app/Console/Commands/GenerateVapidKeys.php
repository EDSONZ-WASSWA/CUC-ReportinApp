<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

/** Generate a VAPID keypair for Web Push (`php artisan push:vapid-keys`). */
class GenerateVapidKeys extends Command
{
    protected $signature = 'push:vapid-keys';

    protected $description = 'Generate VAPID public/private keys for Web Push and print the .env lines';

    public function handle(): int
    {
        if (! extension_loaded('gmp')) {
            $this->error('The gmp extension is required for Web Push and is not installed.');

            return self::FAILURE;
        }
        $keys = VAPID::createVapidKeys();
        $this->line('Add these to .env (never commit them):');
        $this->line('VAPID_PUBLIC_KEY='.$keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY='.$keys['privateKey']);

        return self::SUCCESS;
    }
}
