<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Core\Request;
use App\Core\Response;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\EmailVerification;
use App\Services\Auth\SessionAuth;
use App\Services\Tenants\TenantContext;
use App\Support\RateLimiter;

final class EmailVerificationController
{
    private const RESEND_MAX = 3;

    private const RESEND_WINDOW = 3600;

    public function __construct(
        private readonly EmailVerification $verification,
        private readonly SessionAuth $auth,
        private readonly RateLimiter $limiter,
        private readonly AuditLogger $audit,
    ) {
    }

    public function confirm(Request $request, string $token): Response
    {
        $result = $this->verification->confirm($token);

        if ($result['status'] === 'verified') {
            $this->audit->record(
                $request,
                $result['tenant_id'],
                $result['user_id'],
                'email.verified',
                'user',
                $result['user_id'],
            );

            $signedIn = $this->auth->check() && $this->auth->userId() === $result['user_id'];

            return redirect(route($signedIn ? 'app.home' : 'login'))->with(
                'success',
                $signedIn
                    ? 'Email confirmed. Your workspace can now send emails and invite teammates.'
                    : 'Email confirmed. Sign in to continue.',
            );
        }

        return Response::html(
            app('view')->render('auth/verify-email.twig', [
                'status' => $result['status'],
                'signed_in' => $this->auth->check(),
            ]),
            $result['status'] === 'invalid' ? 404 : 410,
        );
    }

    public function resend(Request $request, TenantContext $ctx): Response
    {
        if (!$this->verification->isAwaiting($ctx->tenantId)) {
            return redirect(route('app.home'))->with('success', 'Your email is already confirmed.');
        }

        if ($this->verification->pendingUserId($ctx->tenantId) !== $ctx->userId) {
            return redirect(route('app.home'))
                ->with('error', 'Only the person who set up this workspace can confirm its email.');
        }

        $retry = $this->limiter->attempt(
            ['email_verify:user:' . $ctx->userId, 'email_verify:ip:' . $request->ip()],
            self::RESEND_MAX,
            self::RESEND_WINDOW,
        );

        if ($retry !== null) {
            return redirect(route('app.home'))->with(
                'error',
                'We already sent a few links. Check your inbox and spam folder, or try again in '
                    . max(1, (int) ceil($retry / 60)) . ' minutes.',
            );
        }

        $this->verification->issue($ctx->userId, $ctx->tenantId);
        $this->audit->record($request, $ctx->tenantId, $ctx->userId, 'email.verification_sent', 'user', $ctx->userId);

        return redirect(route('app.home'))->with('success', 'We sent a new link. Older links no longer work.');
    }
}
