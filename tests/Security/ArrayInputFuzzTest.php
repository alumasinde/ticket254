<?php

declare(strict_types=1);

namespace Tests\Security;

use App\Core\Request;
use App\Core\Route;
use App\Core\Router;
use Tests\Support\BuildsPublicAccess;
use Tests\Support\BuildsTickets;
use Tests\Support\BuildsWorkspaces;
use Tests\TestCase;

/**
 * Every route must answer bad input with a 4xx, never a 500. PHP turns
 * ?email[]=x into an array, and a bare (string) cast on that is a warning
 * the error handler promotes to a crash.
 */
final class ArrayInputFuzzTest extends TestCase
{
    use BuildsPublicAccess;
    use BuildsTickets;
    use BuildsWorkspaces;

    private const FIELDS = [
        'email', 'password', 'body', 'token', 'slug', 'role', 'subject', 'description',
        'requester_name', 'requester_email', 'requester_phone', 'website', 'status', 'note',
        'priority', 'visibility', 'name', 'timezone', 'contact_email', 'contact_phone', 'mode',
        'first_name', 'last_name', 'workspace_name', 'reason', 'plan_code', 'notes',
        'current_period_end', 'q', 'team_id', 'assigned_user_id', 'category_id', 'site_id',
        'version', 'user_id', 'address', 'per_page', 'page', 'sort', 'idempotency_key',
    ];

    protected function tearDown(): void
    {
        $this->cleanupTempUploads();
        parent::tearDown();
    }

    public function test_no_route_crashes_when_fields_arrive_as_arrays(): void
    {
        $fixture = $this->registerWorkspaceFixture('Glee Hotel');
        $this->db()->statement('UPDATE users SET is_platform_admin = 1 WHERE email = ?', [$fixture['email']]);
        $created = $this->createPublicRequest($fixture['slug']);
        $token = $this->tokenFromUrl($created['tracking_url']);
        $this->loginAs($fixture);

        $arrays = array_fill_keys(self::FIELDS, ['x' => ['y']]);
        $failures = [];

        /** @var Router $router */
        $router = $this->app->container()->get(Router::class);

        foreach ($router->routes() as $route) {
            if (!$route instanceof Route) {
                continue;
            }

            $uri = strtr($route->uri(), [
                '{ref}' => $created['reference'],
                '{token}' => $token,
                '{identifier}' => $fixture['slug'],
                '{id}' => (string) $fixture['tenant_id'],
                '{userId}' => '1',
                '{attachmentId}' => '1',
            ]);
            $uri = (string) preg_replace('/\{[^}]+\}/', '1', $uri);
            $api = str_starts_with($uri, '/api/');

            foreach ($route->methods() as $method) {
                if ($method === 'HEAD' || str_contains($uri, '/logout')) {
                    continue;
                }

                $headers = $api
                    ? ['Accept' => 'application/json', 'Content-Type' => 'application/json']
                    : ['Referer' => $uri];
                $data = $arrays;

                if ($method === 'GET') {
                    $uri .= (str_contains($uri, '?') ? '&' : '?') . http_build_query($arrays);
                    $data = [];
                } elseif (!$api) {
                    $data['_token'] = csrf_token();
                    if ($method !== 'POST') {
                        $data['_method'] = $method;
                    }
                }

                $response = $this->app->handle(Request::create(
                    $method === 'GET' || $api ? $method : 'POST',
                    $uri,
                    $data,
                    $headers,
                ));

                if ($response->status() >= 500) {
                    $failures[] = sprintf('%s %s -> %d %s', $method, $route->uri(), $response->status(), getenv('FUZZ_DEBUG') ? substr(strip_tags($response->content()), 0, 400) : '');
                }
            }
        }

        $this->assertSame([], $failures, implode("\n", $failures));
    }
}
