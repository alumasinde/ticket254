<?php

declare(strict_types=1);

namespace Tests\Feature\Workspace;

use Tests\Support\BuildsWorkspaces;
use Tests\TestCase;

final class UserGuideLinkTest extends TestCase
{
    use BuildsWorkspaces;

    public function test_staff_menu_links_to_the_user_guide(): void
    {
        $fixture = $this->registerWorkspaceFixture('Guide Hotel');
        $this->loginAs($fixture);

        $page = $this->get('/app');

        $this->assertSame(200, $page->status());
        $this->assertStringContainsString('User guide', $page->content());
        $this->assertStringContainsString('docs/user-guide/README.md', $page->content());
    }

    public function test_link_is_hidden_when_no_guide_address_is_set(): void
    {
        $fixture = $this->registerWorkspaceFixture('Guideless Hotel');
        $this->loginAs($fixture);
        $config = $this->app->container()->get('config');
        $config->set('app.help_url', '');

        $page = $this->get('/app');

        $this->assertSame(200, $page->status());
        $this->assertStringNotContainsString('User guide', $page->content());
    }
}
