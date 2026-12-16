<?php

declare(strict_types=1);

namespace App\Services\PublicAccess;

use App\Core\Exceptions\HttpException;
use App\Core\ValidationException;
use App\Database\Database;
use App\Repositories\CategoryRepository;
use App\Repositories\SiteRepository;
use App\Repositories\TicketRepository;
use App\Repositories\TicketTokenRepository;
use App\Services\Tickets\CreateTicket;
use App\Services\Tickets\TicketAttachmentService;
use App\Services\Tenants\TenantSettings;
use App\Support\Input;
use App\Support\PublicUrl;
use App\Support\RateLimiter;
use App\Support\TicketReference;
use PDOException;

final class PublicRequestService
{
    public function __construct(
        private readonly CategoryRepository $categories,
        private readonly SiteRepository $sites,
        private readonly CreateTicket $createTicket,
        private readonly TicketAttachmentService $attachments,
        private readonly TenantSettings $settings,
        private readonly RateLimiter $limiter,
        private readonly Database $db,
        private readonly TicketRepository $tickets,
        private readonly TicketTokenRepository $tokens,
        private readonly PublicUrl $urls,
    ) {
    }

    /**
     * @param array<string, mixed> $tenant
     * @return array<string, mixed>
     */
    public function configuration(array $tenant): array
    {
        $settings = $this->settings->all($tenant);
        $domains = $settings['allowed_email_domains'];

        return [
            'name' => (string) $tenant['name'],
            'categories' => array_map(
                static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']],
                $this->categories->activeForTenant((int) $tenant['id']),
            ),
            'sites' => array_map(
                static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']],
                $this->sites->activeForTenant((int) $tenant['id']),
            ),
            'requires_work_email' => $domains !== [],
            'email_domain_hint' => $domains[0] ?? null,
            'attachments_enabled' => $settings['attachments_enabled'],
        ];
    }

    /**
     * @param array<string, mixed> $tenant
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $photo
     * @return array{reference: string, tracking_url: string, tracking_token: string, message: string}
     */
    public function submit(array $tenant, array $input, ?array $photo, string $ip): array
    {
        $tenantId = (int) $tenant['id'];

        if (trim(\App\Support\Input::text($input['website'] ?? '')) !== '') {
            throw new ValidationException(['website' => 'Leave this field empty.']);
        }

        $this->validate($input);

        $email = strtolower(trim(\App\Support\Input::text($input['requester_email'] ?? '')));

        if ($email !== '' && !$this->settings->allowsEmailDomain($tenant, $email)) {
            $hint = $this->settings->all($tenant)['allowed_email_domains'][0] ?? '';
            throw new HttpException(
                422,
                'Use your work email address' . ($hint === '' ? '.' : ' on ' . $hint . '.'),
                [],
                'email_domain_not_allowed',
                ['fields' => ['requester_email' => 'Use an email address on ' . $hint . '.']],
            );
        }

        // A retry of a submission that already went through (double tap, a
        // dropped connection on mobile data) returns the first ticket. This
        // runs before the rate limit so honest retries are never refused.
        $intakeKey = self::intakeKeyHash($input['intake_key'] ?? null);

        if ($intakeKey !== null) {
            $replay = $this->replay($tenant, $intakeKey, $email);

            if ($replay !== null) {
                return $replay;
            }

            // The key is taken by someone else's ticket (a copied link or a
            // shared device). Treat this as a new, unrelated request.
            if ($this->tickets->findByIntakeKey($tenantId, $intakeKey) !== null) {
                $intakeKey = null;
            }
        }

        $this->guardRate($ip, $tenantId);

        $hasPhoto = $photo !== null && (int) ($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

        if ($hasPhoto && !$this->settings->attachmentsEnabled($tenant)) {
            throw new ValidationException(['photo' => 'Attachments are not enabled for this request form.']);
        }

        if ($hasPhoto) {
            $this->attachments->validate($photo, 'photo');
        }

        // The ticket and its photo succeed or fail together, so a failed
        // upload never leaves a ticket the requester was told did not save.
        try {
            $result = $this->db->transaction(function () use ($tenant, $tenantId, $input, $intakeKey, $hasPhoto, $photo): array {
                $result = $this->createTicket->executePublic($tenant, $input, $intakeKey);

                if ($hasPhoto) {
                    $this->attachments->store($tenantId, (int) $result['row']['id'], $photo, null, null, 'photo');
                }

                return $result;
            });
        } catch (PDOException $exception) {
            // Two copies of the same submission raced; the other one won.
            $replay = $intakeKey !== null && self::isDuplicateKey($exception)
                ? $this->replay($tenant, $intakeKey, $email)
                : null;

            if ($replay === null) {
                throw $exception;
            }

            return $replay;
        }

        $reference = (string) TicketReference::format($result['number']);

        return [
            'reference' => $reference,
            'tracking_url' => $result['tracking_url'],
            'tracking_token' => $result['tracking_token'],
            'message' => 'We have received your request.',
        ];
    }

    private function validate(array $input): void
    {
        $errors = [];
        $name = trim(\App\Support\Input::text($input['requester_name'] ?? ''));
        $email = strtolower(trim(\App\Support\Input::text($input['requester_email'] ?? '')));
        $subject = trim(\App\Support\Input::text($input['subject'] ?? ''));
        $description = trim(\App\Support\Input::text($input['description'] ?? ''));
        $phone = trim(\App\Support\Input::text($input['requester_phone'] ?? ''));

        if ($name === '') {
            $errors['requester_name'] = 'Enter your name.';
        } elseif (mb_strlen($name) > 160) {
            $errors['requester_name'] = 'The name may not be greater than 160 characters.';
        }

        if ($email === '') {
            $errors['requester_email'] = 'Enter your email address.';
        } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 254) {
            $errors['requester_email'] = 'Enter a valid email address.';
        }

        if ($phone !== '' && mb_strlen($phone) > 32) {
            $errors['requester_phone'] = 'The phone number may not be greater than 32 characters.';
        }

        if ($subject === '') {
            $errors['subject'] = 'Enter a short subject.';
        } elseif (mb_strlen($subject) > 200) {
            $errors['subject'] = 'The subject may not be greater than 200 characters.';
        }

        if ($description === '') {
            $errors['description'] = 'Describe the problem.';
        } elseif (mb_strlen($description) > 20000) {
            $errors['description'] = 'The description may not be greater than 20000 characters.';
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }
    }

    /**
     * Clients send a random key per form (hidden field intake_key, or the
     * Idempotency-Key header on the API). Anything that is not 16-128 URL-safe
     * characters is ignored rather than rejected, so old clients still work.
     */
    public static function intakeKeyHash(mixed $raw): ?string
    {
        $key = trim(Input::text($raw));

        if (preg_match('/^[A-Za-z0-9_-]{16,128}$/', $key) !== 1) {
            return null;
        }

        return hash('sha256', $key);
    }

    /**
     * @param array<string, mixed> $tenant
     * @return array{reference: string, tracking_url: string, tracking_token: string, message: string}|null
     */
    private function replay(array $tenant, string $intakeKey, string $email): ?array
    {
        $tenantId = (int) $tenant['id'];
        $ticket = $this->tickets->findByIntakeKey($tenantId, $intakeKey);

        // The key alone is not proof of ownership: the email must match too.
        if ($ticket === null || strtolower((string) $ticket['requester_email']) !== $email) {
            return null;
        }

        // Only token hashes are stored, so the first link cannot be shown
        // again; the retry gets a fresh link to the same ticket.
        $token = TicketTokenRepository::newToken();
        $this->tokens->create($tenantId, (int) $ticket['id'], $token);

        return [
            'reference' => (string) TicketReference::format((int) $ticket['ticket_number']),
            'tracking_url' => $this->urls->track($tenant, $token),
            'tracking_token' => $token,
            'message' => 'We have received your request.',
        ];
    }

    private static function isDuplicateKey(PDOException $exception): bool
    {
        return $exception->getCode() === '23000' || (int) ($exception->errorInfo[1] ?? 0) === 1062;
    }

    private function guardRate(string $ip, int $tenantId): void
    {
        $retry = $this->limiter->attempt(['public_ticket:ip:' . $ip], 5, 600);

        if ($retry === null) {
            $retry = $this->limiter->attempt(['public_ticket:tenant:' . $tenantId], 100, 86400);
        }

        if ($retry !== null) {
            throw new HttpException(
                429,
                'Too many requests from this connection. Try again later.',
                ['Retry-After' => (string) $retry],
                'rate_limited',
            );
        }
    }
}
