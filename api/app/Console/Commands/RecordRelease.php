<?php

namespace App\Console\Commands;

use App\Services\System\Releases;
use Illuminate\Console\Command;

/**
 * L252.3: run by deploy/post-deploy.sh after each deploy. Appends the build's release file
 * (`release.json`: version, commit, build time) to the release history with the deploy time. A
 * re-run for the same release adds nothing; without a release file it changes nothing.
 */
class RecordRelease extends Command
{
    protected $signature = 'release:record';

    protected $description = 'Add this deploy\'s release (release.json) to the release history';

    public function handle(): int
    {
        $entry = Releases::record();
        if ($entry === null) {
            $this->warn('No release file (release.json) was found beside the code; nothing recorded.');
        } elseif ($entry === false) {
            $this->info('This release is already the newest in the history; nothing added.');
        } else {
            $this->info(sprintf('Recorded release %s (%s), deployed %s.', $entry['version'] ?? '?', $entry['commit'] ?? '?', $entry['deployed_at']));
        }

        return self::SUCCESS;
    }
}
