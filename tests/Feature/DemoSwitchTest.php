<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class DemoSwitchTest extends TestCase
{
    public function test_the_demo_is_off_by_default_in_production_and_on_elsewhere(): void
    {
        $this->assertFalse($this->demoEnabledWith(['APP_ENV' => 'production']));
        $this->assertTrue($this->demoEnabledWith(['APP_ENV' => 'local']));
        $this->assertTrue($this->demoEnabledWith(['APP_ENV' => 'production', 'DEMO_ENABLED' => 'true']));
        $this->assertFalse($this->demoEnabledWith(['APP_ENV' => 'local', 'DEMO_ENABLED' => 'false']));
    }

    public function test_a_switched_off_demo_is_not_found_and_not_linked(): void
    {
        $this->app->container()->get('config')->set('app.demo_enabled', false);

        $this->assertSame(404, $this->get('/demo')->status());

        $home = $this->get('/');
        $this->assertSame(200, $home->status());
        $this->assertStringNotContainsString('href="/demo"', $home->content());

        $token = (string) $this->session->get('_token');
        $start = $this->post('/demo', ['role' => 'owner', '_token' => $token], ['Referer' => 'http://localhost/']);
        $this->assertSame(404, $start->status());
        $this->assertSame(0, $this->db()->table('tenants')->where('slug', 'demo-company')->count());
    }

    public function test_the_home_page_links_the_demo_when_it_is_on(): void
    {
        $this->app->container()->get('config')->set('app.demo_enabled', true);

        $this->assertStringContainsString('href="/demo"', $this->get('/')->content());
    }

    /**
     * @param array<string, string> $env
     */
    private function demoEnabledWith(array $env): bool
    {
        $saved = $_ENV;

        try {
            unset($_ENV['DEMO_ENABLED']);
            putenv('DEMO_ENABLED');

            foreach ($env as $key => $value) {
                $_ENV[$key] = $value;
            }

            $config = require BASE_PATH . '/config/app.php';
        } finally {
            $_ENV = $saved;
        }

        return $config['demo_enabled'];
    }
}
