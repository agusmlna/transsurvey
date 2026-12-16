<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiDocsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_docs_page_is_public_and_lists_every_endpoint(): void
    {
        $this->get('/docs/api')
            ->assertOk()
            ->assertSee('API TransSurvey')
            ->assertSee('/api/cxp/csat-links')
            ->assertSee('/api/cxp/csat-config')
            ->assertSee('/api/cxp/launch-sessions')
            ->assertSee('/api/cxp/dashboard-links')
            ->assertSee('/cxp/launch')
            ->assertSee(route('login'), false);
    }

    public function test_docs_page_never_exposes_the_api_key(): void
    {
        config(['cxp.launch_api_key' => 'rahasia-jangan-tampil-123', 'cxp.sso_secret' => 'sso-rahasia-456']);

        $this->get('/docs/api')
            ->assertOk()
            ->assertDontSee('rahasia-jangan-tampil-123')
            ->assertDontSee('sso-rahasia-456');
    }

    public function test_logged_in_user_sees_docs_and_sidebar_link(): void
    {
        $user = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'password' => 'OnlyTesting123!',
            'role' => 'admin',
        ]);

        $this->actingAs($user)->get('/docs/api')
            ->assertOk()
            ->assertSee(route('dashboard'), false);

        $this->actingAs($user)->get('/')
            ->assertOk()
            ->assertSee(route('docs.api'), false);
    }

    public function test_login_page_links_to_docs(): void
    {
        $this->get('/login')->assertOk()->assertSee(route('docs.api'), false);
    }
}
