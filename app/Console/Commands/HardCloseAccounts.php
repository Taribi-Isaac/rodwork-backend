<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AccountClosureService;
use Illuminate\Console\Command;

class HardCloseAccounts extends Command
{
    protected $signature = 'rodwork:hard-close-accounts';

    protected $description = 'Hard-close accounts whose 30-day pending_closure grace has expired.';

    public function __construct(
        private readonly AccountClosureService $closure,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $cutoff = now()->subDays(AccountClosureService::GRACE_DAYS);

        $users = User::query()
            ->where('account_status', 'pending_closure')
            ->whereNotNull('closure_requested_at')
            ->where('closure_requested_at', '<', $cutoff)
            ->get();

        $closed = 0;
        foreach ($users as $user) {
            $this->closure->hardClose($user, 'grace_expired');
            $closed++;
        }

        $this->info("Hard-closed accounts: {$closed}");

        return self::SUCCESS;
    }
}
