<?php

namespace App\Console\Concerns;

/**
 * For commands that write demo data: in production they refuse without --force and
 * then still ask, so a stray call or a copied command line never runs them blind.
 * Anywhere else they simply go ahead.
 */
trait GuardsProductionRuns
{
    protected function confirmProductionRun(string $question): bool
    {
        if (! $this->laravel->isProduction()) {
            return true;
        }

        if (! $this->option('force')) {
            $this->error('This is a production environment. Re-run with --force to continue.');

            return false;
        }

        return $this->confirm($question);
    }
}
