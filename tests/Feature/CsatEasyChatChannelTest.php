<?php

namespace Tests\Feature;

use App\Models\{Invitation, Survey, SurveyResponse, User, Workspace};
use App\Services\Csat\CsatChannelRouter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, Queue};
use Tests\TestCase;

class CsatEasyChatChannelTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cxp.launch_api_key' => 'test-link-key',
            'cxp.external_source' => 'transcxp',
        ]);

        Queue::fake();
        Cache::flush();

        // Kode 23 = Panasonic di staging.
        $this->workspace = Workspace::create(['name' => 'Panasonic', 'code' => '23']);

        $user = User::create([
            'name' => 'Operator',
            'email' => 'operator@example.test',
            'password' => 'OnlyTesting123!',
            'role' => 'operation',
        ]);

        $template = new Survey([
            'title' => 'CSAT Panasonic', 'description' => 'Bantu kami.', 'type' => 'csat', 'status' => 'active',
            'starts_at' => today(), 'is_template' => true, 'version' => 1, 'created_by' => $user->id,
        ]);
        $template->workspace_id = $this->workspace->id;
        $template->save();
        $template->questions()->create([
            'text' => 'Seberapa puas Anda?', 'category' => 'Kepuasan', 'type' => 'rating', 'required' => true, 'position' => 1,
        ]);

        $this->workspace->default_csat_survey_id = $template->id;
        $this->workspace->save();
    }

    private function payload(string $channel, array $customer = []): array
    {
        return [
            'user' => ['id' => 'agent-1', 'name' => 'Agent A', 'email' => 'agent@cxp.test'],
            'project' => ['code' => '23', 'name' => 'Panasonic'],
            'ticket' => [
                'id' => '773355',
                'status' => 'Close',
                'channel' => $channel,
                'customer' => array_replace(['name' => 'Budi', 'email' => 'budi@example.test'], $customer),
            ],
        ];
    }

    public function test_easychat_source_is_recognised_in_any_spelling(): void
    {
        foreach (['Livechat', 'livechat', 'LIVECHAT', ' EasyChat ', 'easychat', 'EASYCHAT'] as $source) {
            $this->assertTrue(CsatChannelRouter::isEasyChatSource($source), $source);
        }

        foreach (['Email', 'WhatsApp', 'Instagram', '', null] as $source) {
            $this->assertFalse(CsatChannelRouter::isEasyChatSource($source), (string) $source);
        }
    }

    public function test_easychat_is_sent_by_email_when_available_and_skipped_otherwise_never_whatsapp(): void
    {
        $router = app(CsatChannelRouter::class);

        foreach (['Livechat', 'EasyChat'] as $source) {
            $this->assertSame('email', $router->route($source, 'budi@example.test', '0811-1087-7088', $this->workspace)['channel']);
            $this->assertSame('skip', $router->route($source, null, null, $this->workspace)['channel']);
            // Peralihan dari WhatsApp (hanya nomor): tidak dikirim lewat WA, dilewati.
            $this->assertSame('skip', $router->route($source, null, '0811-1087-7088', $this->workspace)['channel']);
        }
    }

    public function test_easychat_stays_email_fallback_even_if_env_list_is_overridden(): void
    {
        config(['cxp.csat.email_fallback_sources' => ['Instagram'], 'cxp.csat.default_channel' => 'whatsapp']);

        $router = app(CsatChannelRouter::class);

        $this->assertSame('email', $router->route('Livechat', 'budi@example.test', '0811-1087-7088', $this->workspace)['channel']);
        $this->assertSame('skip', $router->route('Livechat', null, '0811-1087-7088', $this->workspace)['channel']);
    }

    public function test_link_api_accepts_livechat_ticket_and_reports_easychat_channel(): void
    {
        $response = $this->postJson('/api/cxp/csat-links', $this->payload('Livechat'), ['Authorization' => 'Bearer test-link-key'])
            ->assertCreated()
            ->assertJsonPath('channel', 'easychat')
            ->assertJsonPath('ticket_id', '773355')
            ->assertJsonPath('status', 'available');

        $this->assertNotEmpty($response->json('url'));
        $this->assertNotEmpty($response->json('message.text'));
        $this->assertStringContainsString((string) $response->json('url'), (string) $response->json('message.text'));

        $invitation = Invitation::where('ticket_id', '773355')->sole();
        $this->assertSame('Livechat', $invitation->channel);
        $this->assertSame('EasyChat', $invitation->csatChannelLabel());

        // Panggilan ulang untuk tiket yang sama memakai tautan yang sama.
        $this->postJson('/api/cxp/csat-links', $this->payload('Livechat'), ['Authorization' => 'Bearer test-link-key'])
            ->assertOk()->assertJsonPath('created', false)->assertJsonPath('url', $response->json('url'));
    }

    public function test_link_api_works_for_livechat_customer_without_email(): void
    {
        $this->postJson('/api/cxp/csat-links', $this->payload('Livechat', ['email' => null, 'wa' => '081234567890']), ['Authorization' => 'Bearer test-link-key'])
            ->assertCreated()
            ->assertJsonPath('channel', 'easychat');
    }

    public function test_other_channels_keep_their_labels(): void
    {
        $this->postJson('/api/cxp/csat-links', $this->payload('Email'), ['Authorization' => 'Bearer test-link-key'])
            ->assertCreated()->assertJsonPath('channel', 'email');

        $second = $this->payload('WhatsApp');
        $second['ticket']['id'] = '773356';
        $this->postJson('/api/cxp/csat-links', $second, ['Authorization' => 'Bearer test-link-key'])
            ->assertCreated()->assertJsonPath('channel', 'whatsapp');
    }

    public function test_link_api_reads_ticket_source_when_channel_is_missing(): void
    {
        // Kolom asli TransCXP bernama `source` (lihat ekspor tiket livechat).
        $payload = $this->payload('Livechat');
        unset($payload['ticket']['channel']);
        $payload['ticket']['source'] = 'Livechat';

        $this->postJson('/api/cxp/csat-links', $payload, ['Authorization' => 'Bearer test-link-key'])
            ->assertCreated()
            ->assertJsonPath('channel', 'easychat');

        $this->assertSame('Livechat', Invitation::where('ticket_id', '773355')->sole()->channel);
    }

    public function test_ticket_channel_still_wins_over_ticket_source(): void
    {
        // Integrasi lama yang sudah mengirim ticket.channel tidak boleh berubah perilaku.
        $payload = $this->payload('WhatsApp');
        $payload['ticket']['source'] = 'Livechat';

        $this->postJson('/api/cxp/csat-links', $payload, ['Authorization' => 'Bearer test-link-key'])
            ->assertCreated()
            ->assertJsonPath('channel', 'whatsapp');

        $this->assertSame('WhatsApp', Invitation::where('ticket_id', '773355')->sole()->channel);
    }

    public function test_invalid_ticket_source_is_ignored_instead_of_rejected(): void
    {
        // Field cadangan yang formatnya aneh tidak boleh membuat request lama gagal.
        foreach ([['id' => 9, 'name' => 'Livechat'], str_repeat('x', 150)] as $i => $source) {
            $payload = $this->payload('Email');
            unset($payload['ticket']['channel']);
            $payload['ticket']['id'] = (string) (880000 + $i);
            $payload['ticket']['source'] = $source;

            $this->postJson('/api/cxp/csat-links', $payload, ['Authorization' => 'Bearer test-link-key'])
                ->assertCreated()
                ->assertJsonPath('channel', 'email');
        }
    }

    public function test_completed_response_also_reports_channel(): void
    {
        $this->postJson('/api/cxp/csat-links', $this->payload('Livechat'), ['Authorization' => 'Bearer test-link-key'])
            ->assertCreated();

        $invitation = Invitation::where('ticket_id', '773355')->sole();
        $invitation->forceFill(['completed_at' => now()])->save();
        SurveyResponse::create([
            'invitation_id' => $invitation->id,
            'survey_id' => $invitation->survey_id,
            'client_id' => $invitation->client_id,
            'score' => 5,
            'submitted_at' => now(),
        ]);

        $this->postJson('/api/cxp/csat-links', $this->payload('Livechat'), ['Authorization' => 'Bearer test-link-key'])
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('url', null)
            ->assertJsonPath('channel', 'easychat');
    }
}
