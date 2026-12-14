<?php

namespace Tests\Feature;

use App\Models\{User, Workspace};
use App\Services\CurrentWorkspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CxpDashboardLinkApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cxp.launch_api_key' => 'test-launch-key',
            'cxp.launch_code_ttl' => 120,
            'cxp.external_source' => 'transcxp',
            'cxp.redirect_route' => 'dashboard',
        ]);

        Cache::flush();
    }

    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'user' => ['id' => 'cx-user-1', 'name' => 'Operator CXP', 'email' => 'operator@cxp.test'],
            'project' => ['id' => 23, 'name' => 'Brand A'],
        ], $overrides);
    }

    private function request(array $payload, ?string $apiKey = 'test-launch-key'): TestResponse
    {
        $headers = $apiKey === null ? [] : ['Authorization' => 'Bearer '.$apiKey];

        return $this->postJson('/api/cxp/dashboard-links', $payload, $headers);
    }

    public function test_returns_code_and_url_and_lands_on_dashboard_of_the_project_workspace(): void
    {
        $response = $this->request($this->payload());

        $response->assertCreated()
            ->assertJsonStructure(['code', 'url', 'expires_in', 'page', 'project'])
            ->assertJsonPath('page', 'dashboard')
            ->assertJsonPath('project', '23');

        $this->assertStringContainsString('/cxp/launch?code=', (string) $response->json('url'));

        $this->get((string) $response->json('url'))->assertRedirect(route('dashboard'));

        $workspace = Workspace::where('code', '23')->sole();
        $this->assertAuthenticated();
        $this->assertSame($workspace->id, session(CurrentWorkspace::SESSION_KEY));
        $this->assertSame('operation', User::where('email', 'operator@cxp.test')->value('role'));
    }

    public function test_page_option_chooses_reports_or_responses(): void
    {
        foreach (['reports' => 'reports.index', 'responses' => 'responses.index'] as $page => $route) {
            $response = $this->request($this->payload(['page' => $page]))->assertCreated()->assertJsonPath('page', $page);

            $this->get((string) $response->json('url'))->assertRedirect(route($route));
        }
    }

    public function test_project_can_be_sent_as_code_or_top_level_id_project(): void
    {
        $this->request(['user' => $this->payload()['user'], 'project' => ['code' => 'ABC', 'name' => 'ABC']])
            ->assertCreated()->assertJsonPath('project', 'abc');

        $this->request(['user' => $this->payload()['user'], 'id_project' => 8])
            ->assertCreated()->assertJsonPath('project', '8');
    }

    public function test_destination_is_locked_by_server_and_ignores_redirect_query_and_ticket_data(): void
    {
        $response = $this->request($this->payload([
            'ticket' => ['id' => 'T-1', 'status' => 'Close'],
            'customer' => ['email' => 'cust@example.test'],
        ]))->assertCreated();

        // ?redirect= di URL tidak boleh membelokkan tujuan; data tiket tidak membuka halaman Kirim CSAT.
        $this->get((string) $response->json('url').'&redirect=csat.settings.edit')
            ->assertRedirect(route('dashboard'));
    }

    public function test_code_is_single_use(): void
    {
        $url = (string) $this->request($this->payload())->assertCreated()->json('url');

        $this->get($url)->assertRedirect(route('dashboard'));
        $this->post(route('logout'));

        $this->get($url)->assertStatus(401);
    }

    public function test_rejects_bad_key_missing_project_invalid_page_and_missing_user(): void
    {
        $this->request($this->payload(), 'salah')->assertStatus(401)->assertJsonPath('reason', 'bad_api_key');
        $this->request($this->payload(), null)->assertStatus(401);

        $this->request(['user' => $this->payload()['user']])
            ->assertStatus(422)->assertJsonPath('reason', 'missing_project');

        $this->request($this->payload(['page' => 'admin']))
            ->assertStatus(422)->assertJsonPath('reason', 'invalid_page');

        $this->request(['project' => ['id' => 23]])
            ->assertStatus(422)->assertJsonPath('reason', 'invalid_claim');

        $this->assertSame(0, Workspace::where('code', '23')->count());
    }

    public function test_returns_500_when_api_key_is_not_configured(): void
    {
        config(['cxp.launch_api_key' => '']);

        $this->request($this->payload())->assertStatus(500)->assertJsonPath('reason', 'api_not_configured');
    }
}
