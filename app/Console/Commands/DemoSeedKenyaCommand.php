<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Command;
use App\Services\Demo\KenyaDemoSeeder;

final class DemoSeedKenyaCommand extends Command
{
    public function __construct(private readonly KenyaDemoSeeder $seeder)
    {
    }

    public function name(): string
    {
        return 'demo:seed-kenya';
    }

    public function description(): string
    {
        return 'Demo only: seed two Kenyan workspaces with ~380 tickets (--password=, --with-uptime adds 90 days of status history). Refused in production.';
    }

    public function handle(array $arguments): int
    {
        $password = '';

        foreach ($arguments as $index => $argument) {
            if (str_starts_with($argument, '--password=')) {
                $password = substr($argument, 11);
            } elseif ($argument === '--password' && isset($arguments[$index + 1])) {
                $password = $arguments[$index + 1];
            }
        }

        $generated = false;

        if ($password === '') {
            $password = 'Demo-' . bin2hex(random_bytes(6)) . '!';
            $generated = true;
        }

        foreach ($this->seeder->seed($password) as $workspace) {
            fwrite(STDOUT, sprintf(
                "%s  slug=%s  tickets=%d\n  owner=%s\n  staff=%s\n",
                $workspace['name'],
                $workspace['slug'],
                $workspace['tickets'],
                $workspace['owner'],
                implode(', ', $workspace['staff']),
            ));
        }

        if (in_array('--with-uptime', $arguments, true)) {
            fwrite(STDOUT, 'uptime_checks=' . $this->seeder->seedUptime() . PHP_EOL);
        }

        fwrite(STDOUT, 'password=' . $password . ($generated ? ' (generated, same for every demo account)' : '') . PHP_EOL);
        fwrite(STDOUT, 'note=Demo data only. Addresses use the .example domain and no email is queued.' . PHP_EOL);

        return 0;
    }
}
