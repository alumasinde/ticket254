<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Command;
use App\Services\Demo\DemoResetter;

final class DemoResetCommand extends Command
{
    public function __construct(private readonly DemoResetter $demo)
    {
    }

    public function name(): string
    {
        return 'demo:reset';
    }

    public function description(): string
    {
        return 'Rebuild the Glee Hotel demo workspace data (accounts and logins are kept).';
    }

    public function handle(array $arguments): int
    {
        $tenant = $this->demo->provision();

        if ($tenant === null) {
            fwrite(STDERR, "The demo workspace could not be provisioned.\n");

            return 1;
        }

        $this->demo->reset($tenant);

        fwrite(STDOUT, 'Demo workspace reset. Accounts and logins were kept.' . PHP_EOL);

        return 0;
    }
}
