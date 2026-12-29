<?php

namespace App\Console\Commands;

use App\Models\Conference;
use App\Support\CurrentConference;
use Database\Seeders\ProposedFormsSeeder;
use Illuminate\Console\Command;
use RuntimeException;

/** Phase 11 (D1, L300): publishes the proposed forms on a scratch database only. */
class SeedProposedForms extends Command
{
    protected $signature = 'forms:seed-proposed';

    protected $description = 'Publish the proposed forms (the weekly report) on a test or screenshot database; refuses production and live names';

    public function handle(): int
    {
        try {
            ProposedFormsSeeder::assertScratch();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $conference = Conference::query()->where('slug', 'cuc')->first() ?? Conference::query()->orderBy('id')->firstOrFail();
        app(CurrentConference::class)->within($conference->id, fn () => (new ProposedFormsSeeder)->setCommand($this)->run());

        return self::SUCCESS;
    }
}
