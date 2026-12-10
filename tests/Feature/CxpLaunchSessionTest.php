<?php

namespace Tests\Feature;

use App\Models\{Client, Invitation, Survey, SurveyResponse, User, Workspace};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CxpLaunchSessionTest extends TestCase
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
            'cxp.allow_operation_password' => false,
        ]);

        Cache::flush();
    }

    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'user' => [
                'id' => 'cx-user-1',
                'name' => 'Operator CXP',
                'email' => 'operator@cxp.test',
            ],
            'project' => [
                'code' => 'brand-a',
                'name' => 'Brand A',
            ],
        ], $overrides);
    }

    private function requestSession(array $payload, ?string $apiKey = 'test-launch-key'): TestResponse
    {
        $headers = $apiKey === null ? [] : ['Authorization' => 'Bearer '.$apiKey];

        return $this->postJson('/api/cxp/launch-sessions', $payload, $headers);
    }

    public function test_launch_session_returns_single_use_code_and_logs_in(): void
    {
        $response = $this->requestSession($this->payload());

        $response->assertCreated()
            ->assertJsonStructure(['code', 'url', 'expires_in']);

        $code = (string) $response->json('code');

        $this->assertNotSame('', $code);
        $this->assertStringContainsString('/cxp/launch?code=', (string) $response->json('url'));

        $this->get(route('cxp.launch', ['code' => $code]))
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticated();
        $this->assertSame('cx-user-1', session('cxp.context.user.external_id'));
        $this->assertSame('brand-a', session('cxp.context.project.code'));
        $this->assertSame(1, Workspace::where('code', 'brand-a')->count());

        $this->get(route('cxp.launch', ['code' => $code]))
            ->assertStatus(401)
            ->assertSee(__('Kode peluncuran tidak valid atau sudah kedaluwarsa.'));
    }

    public function test_ticket_with_nested_customer_is_carried_into_session(): void
    {
        $payload = $this->payload([
            'ticket' => [
                'id' => 'TCK-9',
                'status' => 'open',
                'channel' => 'chat',
                'customer' => [
                    'id' => 'CUST-9',
                    'name' => 'Sari',
                    'email' => 'sari@example.test',
                    'wa' => '0812-3456-7890',
                ],
            ],
        ]);

        $code = (string) $this->requestSession($payload)->assertCreated()->json('code');

        $this->get(route('cxp.launch', ['code' => $code]))->assertRedirect(route('csat.send.index'));

        $this->assertSame('TCK-9', session('cxp.context.ticket.id'));
        $this->assertSame('Sari', session('cxp.context.customer.name'));
        $this->assertSame('sari@example.test', session('cxp.context.customer.email'));
        $this->assertSame('6281234567890', session('cxp.context.customer.wa'));
    }

    public function test_id_ticket_is_preferred_over_internal_ticket_id(): void
    {
        $payload = $this->payload([
            'ticket' => [
                'id' => 1377617,
                'id_ticket' => '001206',
                'customer' => ['name' => 'Sari', 'email' => 'sari@example.test'],
            ],
        ]);

        $code = (string) $this->requestSession($payload)->assertCreated()->json('code');

        $this->get(route('cxp.launch', ['code' => $code]))->assertRedirect(route('csat.send.index'));

        $this->assertSame('001206', session('cxp.context.ticket.id'));
    }

    public function test_result_redirect_opens_the_response_in_the_project_workspace(): void
    {
        $workspace = Workspace::create(['name' => 'Brand A', 'code' => 'brand-a']);
        $owner = User::create([
            'name' => 'Operator',
            'email' => 'operator-'.uniqid().'@example.test',
            'password' => 'OnlyTesting123!',
            'role' => 'operation',
        ]);

        $survey = new Survey([
            'title' => 'CSAT',
            'type' => 'csat',
            'status' => 'active',
            'starts_at' => today(),
            'ends_at' => null,
            'is_template' => true,
            'version' => 1,
            'created_by' => $owner->id,
        ]);
        $survey->workspace_id = $workspace->id;
        $survey->save();

        $client = new Client([
            'name' => 'Brand A',
            'project' => 'Brand A',
            'contact' => 'Sari',
            'email' => 'sari@example.test',
        ]);
        $client->workspace_id = $workspace->id;
        $client->save();

        $token = Str::random(64);
        $invitation = Invitation::create([
            'survey_id' => $survey->id,
            'client_id' => $client->id,
            'ticket_id' => 'TCK-RESULT',
            'token' => $token,
            'token_hash' => hash('sha256', $token),
            'recipient_name' => 'Sari',
            'recipient_email' => 'sari@example.test',
            'completed_at' => now(),
        ]);

        $response = SurveyResponse::create([
            'invitation_id' => $invitation->id,
            'survey_id' => $survey->id,
            'client_id' => $client->id,
            'score' => 5,
            'submitted_at' => now(),
        ]);

        $code = (string) $this->requestSession($this->payload([
            'ticket' => [
                'id' => 'TCK-RESULT',
                'status' => 'Close',
                'channel' => 'whatsapp',
                'customer' => ['name' => 'Sari', 'email' => 'sari@example.test'],
                'agent' => ['id' => 'A-42', 'name' => 'Rina', 'email' => 'rina@example.test'],
            ],
        ]))->assertCreated()->json('code');

        $this->get(route('cxp.launch', [
            'code' => $code,
            'redirect' => 'responses.show',
            'response' => $response->id,
        ]))->assertRedirect(route('responses.show', $response));

        $this->assertSame([
            'id' => 'A-42',
            'name' => 'Rina',
            'email' => 'rina@example.test',
        ], session('cxp.context.ticket.agent'));

        $this->get(route('responses.show', $response))
            ->assertOk()
            ->assertSee('Agent penangani')
            ->assertSee('Rina')
            ->assertSee('rina@example.test');
    }

    public function test_result_page_hides_agent_from_another_ticket(): void
    {
        $workspace = Workspace::create(['name' => 'Brand A', 'code' => 'brand-a']);
        $owner = User::create([
            'name' => 'Operator',
            'email' => 'operator-'.uniqid().'@example.test',
            'password' => 'OnlyTesting123!',
            'role' => 'operation',
        ]);
        $owner->workspaces()->attach($workspace);

        $survey = new Survey([
            'title' => 'CSAT',
            'type' => 'csat',
            'status' => 'active',
            'starts_at' => today(),
            'ends_at' => null,
            'is_template' => true,
            'version' => 1,
            'created_by' => $owner->id,
        ]);
        $survey->workspace_id = $workspace->id;
        $survey->save();

        $client = new Client(['name' => 'Brand A', 'project' => 'Brand A', 'contact' => 'Sari']);
        $client->workspace_id = $workspace->id;
        $client->save();

        $token = Str::random(64);
        $invitation = Invitation::create([
            'survey_id' => $survey->id,
            'client_id' => $client->id,
            'ticket_id' => 'TCK-RESULT',
            'token' => $token,
            'token_hash' => hash('sha256', $token),
            'recipient_name' => 'Sari',
            'completed_at' => now(),
        ]);
        $response = SurveyResponse::create([
            'invitation_id' => $invitation->id,
            'survey_id' => $survey->id,
            'client_id' => $client->id,
            'score' => 5,
            'submitted_at' => now(),
        ]);

        $code = (string) $this->requestSession($this->payload([
            'ticket' => [
                'id' => 'TCK-OTHER',
                'status' => 'Close',
                'channel' => 'whatsapp',
                'customer' => ['name' => 'Sari', 'email' => 'sari@example.test'],
                'agent' => ['id' => 'A-99', 'name' => 'Agent Lain', 'email' => 'lain@example.test'],
            ],
        ]))->assertCreated()->json('code');

        $this->get(route('cxp.launch', [
            'code' => $code,
            'redirect' => 'responses.show',
            'response' => $response->id,
        ]))->assertRedirect(route('responses.show', $response));

        $this->get(route('responses.show', $response))
            ->assertOk()
            ->assertDontSee('Agent penangani')
            ->assertDontSee('Agent Lain');
    }

    public function test_result_redirect_requires_a_numeric_response_id(): void
    {
        $code = (string) $this->requestSession($this->payload())->assertCreated()->json('code');

        $this->get(route('cxp.launch', [
            'code' => $code,
            'redirect' => 'responses.show',
            'response' => 'not-a-number',
        ]))->assertRedirect(route('dashboard'));
    }

    public function test_invalid_customer_whatsapp_is_rejected(): void
    {
        $payload = $this->payload([
            'ticket' => [
                'id' => 'TCK-9',
                'status' => 'open',
                'channel' => 'whatsapp',
                'customer' => [
                    'email' => 'sari@example.test',
                    'wa' => 'bukan-nomor',
                ],
            ],
        ]);

        $this->requestSession($payload)
            ->assertStatus(422)
            ->assertJsonPath('reason', 'invalid_claim');
    }

    public function test_invalid_api_key_is_rejected(): void
    {
        $this->requestSession($this->payload(), 'wrong-key')
            ->assertStatus(401)
            ->assertJsonPath('message', __('API key tidak valid.'));

        $this->assertSame(0, User::count());
    }

    public function test_missing_api_key_is_rejected(): void
    {
        $this->requestSession($this->payload(), null)
            ->assertStatus(401)
            ->assertJsonPath('message', __('API key tidak valid.'));
    }

    public function test_missing_launch_api_configuration_is_rejected(): void
    {
        config(['cxp.launch_api_key' => null]);

        $this->requestSession($this->payload())
            ->assertStatus(500)
            ->assertJsonPath('message', __('Konfigurasi API peluncuran belum lengkap.'));
    }

    public function test_missing_user_or_project_is_rejected_before_code_is_issued(): void
    {
        $payload = $this->payload();
        unset($payload['user']);

        $this->requestSession($payload)
            ->assertStatus(422)
            ->assertJsonPath('reason', 'invalid_claim');
    }

    public function test_ticket_without_customer_is_rejected_before_code_is_issued(): void
    {
        $payload = $this->payload([
            'ticket' => ['id' => 'TCK-1', 'status' => 'open', 'channel' => 'chat'],
        ]);

        $this->requestSession($payload)
            ->assertStatus(422)
            ->assertJsonPath('reason', 'invalid_claim');
    }

    public function test_unknown_or_expired_code_is_rejected(): void
    {
        $this->get(route('cxp.launch', ['code' => str_repeat('a', 64)]))
            ->assertStatus(401)
            ->assertSee(__('Kode peluncuran tidak valid atau sudah kedaluwarsa.'));
    }
}
