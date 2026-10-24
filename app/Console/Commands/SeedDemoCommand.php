<?php

namespace App\Console\Commands;

use App\Console\Concerns\GuardsProductionRuns;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Seed the demo walkthrough data (Database\Seeders\DemoDataSeeder). Idempotent: jobs
 * already seeded are skipped. Also makes sure a PR account exists, since the demo
 * walks through PR requests; its password is generated and printed once.
 */
class SeedDemoCommand extends Command
{
    use GuardsProductionRuns;

    private const PR_EMAIL = 'pr@agency.local';

    protected $signature = 'agency:seed-demo
        {--force : Required in production, where the command still asks for confirmation}';

    protected $description = 'Seed demo port calls and invoices from the PT. AST samples (remove with agency:purge-demo)';

    public function handle(): int
    {
        if (! $this->confirmProductionRun('Seed DEMO data into this PRODUCTION database?')) {
            return self::FAILURE;
        }

        (new DemoDataSeeder)->setContainer($this->laravel)->setCommand($this)->__invoke();

        $this->ensurePrAccount();

        $this->info('Demo data is in place. Remove it before go-live with: php artisan agency:purge-demo');

        return self::SUCCESS;
    }

    private function ensurePrAccount(): void
    {
        if (User::where('email', self::PR_EMAIL)->exists()) {
            $this->line(self::PR_EMAIL.' already exists; its password is unchanged.');

            return;
        }

        $password = Str::password(16);
        User::create([
            'name' => 'Agency PR (Public Relations)',
            'email' => self::PR_EMAIL,
            'role' => 'PR',
            'password' => $password, // hashed by the model cast
            'is_active' => true,
        ]);

        $this->warn('Password for '.self::PR_EMAIL." (shown once, store it now): {$password}");
    }
}
