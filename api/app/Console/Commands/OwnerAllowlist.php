<?php

namespace App\Console\Commands;

use App\Services\AuditLogger;
use App\Support\Settings\Settings;
use Illuminate\Console\Command;

/**
 * L267.4: the way back in when the owners have shut themselves out of the portal. Run at the
 * server's console only; empties `portal.ip_allowlist`, audited as a settings change.
 */
class OwnerAllowlist extends Command
{
    protected $signature = 'owner:allowlist {--clear : Empty the owner portal\'s IP allow-list}';

    protected $description = 'Show or empty the owner portal\'s IP allow-list';

    public function handle(): int
    {
        $settings = Settings::instance();
        $conferenceId = $settings->homeConferenceId();
        $current = (array) $settings->system('portal.ip_allowlist');
        if (! $this->option('clear')) {
            $this->line($current === [] ? 'The allow-list is empty: any address may reach the portal.' : 'Allowed: '.implode(', ', $current));

            return self::SUCCESS;
        }
        if ($conferenceId === null) {
            $this->error('There is no active conference to keep the setting with.');

            return self::FAILURE;
        }
        if ($current === []) {
            $this->line('The allow-list is already empty.');

            return self::SUCCESS;
        }
        $settings->write($conferenceId, 'portal.ip_allowlist', []);
        AuditLogger::record('settings.update', $conferenceId, null, 'conference', $conferenceId,
            ['key' => 'portal.ip_allowlist', 'old' => $current, 'new' => [], 'via' => 'console']);
        $this->info('The allow-list is empty now: any address may reach the portal.');

        return self::SUCCESS;
    }
}
