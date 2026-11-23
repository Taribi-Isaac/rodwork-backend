<?php

namespace App\Console\Commands;

use App\Models\CallAuthorisationAttempt;
use App\Models\ContactReference;
use App\Models\ProviderLocationObservation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RodworkPruneCommand extends Command
{
    protected $signature = 'rodwork:prune {--dry-run : Report counts without mutating}';

    protected $description = 'Prune stale GPS observations, old call-auth attempts, and expired contact references';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $obsQuery = ProviderLocationObservation::query()
            ->where('captured_at', '<', now()->subDay());
        $obsCount = (clone $obsQuery)->count();

        $attemptQuery = CallAuthorisationAttempt::query()
            ->where('requested_at', '<', now()->subDays(180));
        $attemptCount = (clone $attemptQuery)->count();

        $contactQuery = ContactReference::query()
            ->where('ordinary_reference_expires_at', '<', now())
            ->whereNull('pruned_at');
        $contactCount = (clone $contactQuery)->count();

        $this->info(($dryRun ? '[dry-run] ' : '')."observations={$obsCount} attempts={$attemptCount} contacts={$contactCount}");

        Log::info('rodwork:prune', [
            'dry_run' => $dryRun,
            'observations' => $obsCount,
            'attempts' => $attemptCount,
            'contacts' => $contactCount,
        ]);

        if ($dryRun) {
            return self::SUCCESS;
        }

        $obsQuery->delete();
        $attemptQuery->delete();
        $contactQuery->update(['pruned_at' => now()]);

        return self::SUCCESS;
    }
}
