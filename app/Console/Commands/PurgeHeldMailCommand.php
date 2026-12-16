<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Command;
use App\Services\Auth\EmailVerification;
use Psr\Log\LoggerInterface;

/**
 * Deletes the held emails of sign-ups that never confirmed their email, once
 * their last link has been expired for HELD_MAIL_DAYS (default 7) days.
 * Confirmed workspaces are never touched.
 */
final class PurgeHeldMailCommand extends Command
{
    public function __construct(
        private readonly EmailVerification $verification,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function name(): string
    {
        return 'mail:purge-held';
    }

    public function description(): string
    {
        return 'Delete held emails of never-confirmed sign-ups (--days=N after the link expired, default HELD_MAIL_DAYS).';
    }

    public function handle(array $arguments): int
    {
        $days = $this->days($arguments);
        $deleted = $this->verification->purgeAbandonedMail($days);

        $this->logger->info('Purged held emails of unconfirmed workspaces', [
            'deleted' => $deleted,
            'days_after_expiry' => $days,
        ]);
        fwrite(STDOUT, sprintf("deleted=%d days_after_expiry=%d\n", $deleted, $days));

        return 0;
    }

    /**
     * @param list<string> $arguments
     */
    private function days(array $arguments): int
    {
        foreach ($arguments as $index => $argument) {
            if (str_starts_with($argument, '--days=')) {
                return max(0, (int) substr($argument, 7));
            }

            if ($argument === '--days' && isset($arguments[$index + 1])) {
                return max(0, (int) $arguments[$index + 1]);
            }
        }

        return max(0, (int) config('security.signup.held_mail_days', 7));
    }
}
