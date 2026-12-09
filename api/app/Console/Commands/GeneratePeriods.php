<?php

namespace App\Console\Commands;

use App\Models\Conference;
use App\Services\PeriodService;
use Illuminate\Console\Command;

class GeneratePeriods extends Command
{
    protected $signature = 'periods:generate {--conference= : Conference id, defaults to all}';

    protected $description = 'Create reporting periods (monthly, quarterly, biannual) one year ahead';

    public function handle(): int
    {
        $query = Conference::query()->where('status', 'active');
        if ($id = $this->option('conference')) {
            $query->where('id', $id);
        }
        $total = 0;
        foreach ($query->get() as $conference) {
            $created = PeriodService::generate($conference->id);
            $this->info("{$conference->name}: {$created} periods created");
            $total += $created;
        }
        $this->info("Total: {$total}");

        return self::SUCCESS;
    }
}
