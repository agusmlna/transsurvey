<?php

namespace Tests\Feature;

use App\Models\{Client, Invitation, Survey, SurveyResponse, User, Workspace};
use App\Services\CurrentWorkspace;
use App\Services\Cxp\CxpLaunchContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, Mail, Queue};
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class CsatAgentPersistTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;
    private User $operation;
    private Survey $template;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cxp.launch_api_key' => 'test-link-key',
            'cxp.external_source' => 'transcxp',
            'survey.csat_notification_roles' => ['operation', 'superadmin'],
            'survey.email_enabled' => true,
            'mail.default' => 'smtp',
            'mail.mailers.csat.transport' => 'smtp',
            'mail.mailers.csat.host' => 'smtp-csat.example.test',
            'mail.mailers.csat.port' => 587,
            'mail.mailers.csat.username' => 'csat-user',
            'mail.mailers.csat.password' => 'csat-password',
            'mail.mailers.csat.from.address' => 'csat@example.test',
            'mail.mailers.csat.from.name' => 'CSAT TransSurvey',
        ]);

        Mail::fake();
        Queue::fake();
        Cache::flush();

        $this->workspace = Workspace::create([
            'name' => 'DIPOOPL',
            'code' => '6',
            'settings' => ['csat' => ['expiry_unit' => 'days', 'expiry_value' => 7]],
        ]);

        $this->operation = User::create([
            'name' => 'Operation QA',
            'email' => 'operation-'.Str::random(5).'@example.test',
            'password' => 'OnlyTesting123!',
            'role' => 'operation',
        ]);
        $this->operation->workspaces()->attach($this->workspace);

        $this->template = new Survey([
            'title' => 'Survei Kepuasan Layanan',
            'type' => 'csat',
            'status' => 'active',
            'starts_at' => today(),
            'is_template' => true,
            'version' => 1,
            'created_by' => $this->operation->id,
        ]);
        $this->template->workspace_id = $this->workspace->id;
        $this->template->save();

        $this->workspace->default_csat_survey_id = $this->template->id;
        $this->workspace->save();

        $this->client = new Client([
            'name' => 'Sari',
            'contact' => 'Sari',
            'email' => 'sari@example.test',
            'project' => 'DIPOOPL',
            'wa' => '081234567890',
            'active' => true,
        ]);
        $this->client->workspace_id = $this->workspace->id;
        $this->client->save();
    }

    private function asOperation(?array $context = null): self
    {
        $session = [CurrentWorkspace::SESSION_KEY => $this->workspace->id];

        if ($context !== null) {
            $session[CxpLaunchContext::SESSION_KEY] = $context;
        }

        return $this->actingAs($this->operation)->withSession($session);
    }

    private function context(array $agent): array
    {
        return [
            'workspace_id' => $this->workspace->id,
            'ticket' => [
                'id' => 'TCK-9',
                'status' => 'solved',
                'channel' => 'email',
                'agent' => $agent,
            ],
            'customer' => [
                'name' => 'Sari',
                'email' => 'sari@example.test',
            ],
        ];
    }

    private function payload(array $agent): array
    {
        return [
            'user' => [
                'id' => 'U-1',
                'name' => 'User TransCXP',
                'email' => 'user@cxp.test',
            ],
            'project' => ['code' => '6', 'name' => 'DIPOOPL'],
            'ticket' => [
                'id' => 'TCK-9',
                'status' => 'Close',
                'channel' => 'chat',
                'agent' => $agent,
                'customer' => [
                    'name' => 'Sari',
                    'email' => 'sari@example.test',
                    'wa' => '081234567890',
                ],
            ],
        ];
    }

    private function invitation(array $attributes = []): Invitation
    {
        $token = Str::random(64);

        return Invitation::create(array_merge([
            'survey_id' => $this->template->id,
            'client_id' => $this->client->id,
            'ticket_id' => 'TCK-9',
            'ticket_status' => 'solved',
            'channel' => 'email',
            'agent_id' => 'A-42',
            'agent_name' => 'Rina',
            'agent_email' => 'rina@example.test',
            'token' => $token,
            'token_hash' => hash('sha256', $token),
            'recipient_name' => 'Sari',
            'recipient_email' => 'sari@example.test',
            'is_demo' => false,
            'sent_at' => now()->subDay(),
            'completed_at' => now(),
        ], $attributes));
    }

    private function completedResponse(Invitation $invitation): SurveyResponse
    {
        return SurveyResponse::create([
            'invitation_id' => $invitation->id,
            'survey_id' => $this->template->id,
            'client_id' => $this->client->id,
            'score' => 5,
            'submitted_at' => now(),
        ]);
    }

    public function test_csat_link_api_persists_and_updates_agent(): void
    {
        $headers = ['Authorization' => 'Bearer test-link-key'];
        \Illuminate\Support\Facades\Log::spy();

        $this->postJson('/api/cxp/csat-links', $this->payload([
            'id' => 'A-42', 'name' => 'Rina', 'email' => 'RINA@Example.test',
        ]), $headers)->assertCreated();

        $invitation = Invitation::withoutGlobalScopes()->where('ticket_id', 'TCK-9')->sole();
        $this->assertSame('A-42', $invitation->agent_id);
        $this->assertSame('Rina', $invitation->agent_name);
        $this->assertSame('rina@example.test', $invitation->agent_email);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')
            ->with('CXP CSAT agent claim diagnostics', [
                'agent_object_present' => true,
                'agent_id_present' => true,
                'agent_name_present' => true,
                'agent_email_present' => true,
            ])->once();

        $this->postJson('/api/cxp/csat-links', $this->payload([
            'id' => 'B-7', 'name' => 'Budi', 'email' => 'budi@example.test',
        ]), $headers)->assertOk()->assertJsonPath('created', false);

        $invitation->refresh();
        $this->assertSame('B-7', $invitation->agent_id);
        $this->assertSame('Budi', $invitation->agent_name);
        $this->assertSame('budi@example.test', $invitation->agent_email);
        $this->assertSame(1, Invitation::withoutGlobalScopes()->count());
    }

    public function test_manual_send_persists_agent_from_sso_context(): void
    {
        $this->asOperation($this->context([
            'id' => 'A-42', 'name' => 'Rina', 'email' => 'rina@example.test',
        ]))
            ->post(route('csat.send.store'), ['template_id' => $this->template->id])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $invitation = Invitation::withoutGlobalScopes()->where('ticket_id', 'TCK-9')->sole();
        $this->assertSame('A-42', $invitation->agent_id);
        $this->assertSame('Rina', $invitation->agent_name);
        $this->assertSame('rina@example.test', $invitation->agent_email);
    }

    public function test_agent_is_visible_on_responses_reports_send_history_and_detail_without_sso(): void
    {
        $invitation = $this->invitation();
        $response = $this->completedResponse($invitation);

        // Tab CSAT menggabungkan status pengisian dan hasil, jadi agent tampil sekali per undangan.
        $html = $this->asOperation()->get(route('responses.index'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'Rina'));
        $this->assertStringContainsString('Lihat rating rendah', $html);

        // Laporan memuat agent pada tabel status CSAT.
        $this->asOperation()->get(route('reports.index'))
            ->assertOk()
            ->assertSee('Rina')
            ->assertSee('rina@example.test');

        // Riwayat Kirim CSAT memuat agent tanpa bergantung pada konteks SSO.
        $this->asOperation()->get(route('csat.send.index'))
            ->assertOk()
            ->assertSee('Rina');

        // Detail hasil tetap menampilkan agent dari database walau sesi SSO kosong.
        $this->asOperation()->get(route('responses.show', $response))
            ->assertOk()
            ->assertSee('Agent penangani')
            ->assertSee('Rina')
            ->assertSee('A-42');
    }

    public function test_easychat_channel_is_labelled_in_status_table_send_history_and_report(): void
    {
        $invitation = $this->invitation(['channel' => 'Livechat']);
        $this->completedResponse($invitation);

        $this->assertSame('easychat', $invitation->fresh()->csatChannel());
        $this->assertSame('EasyChat', $invitation->fresh()->csatChannelLabel());

        $this->asOperation()->get(route('responses.index'))->assertOk()->assertSee('EasyChat');
        $this->asOperation()->get(route('csat.send.index'))->assertOk()->assertSee('EasyChat');
        $this->asOperation()->get(route('reports.index'))->assertOk()->assertSee('EasyChat');
    }

    public function test_response_table_can_search_and_sort_by_agent(): void
    {
        $invitation = $this->invitation();
        $this->completedResponse($invitation);

        $query = http_build_query([
            '_table' => 1,
            'draw' => 1,
            'start' => 0,
            'length' => 10,
            'search' => ['value' => 'Rina'],
            'order' => [['column' => 1, 'dir' => 'asc']],
        ]);

        $result = $this->asOperation()->getJson('/responses?'.$query)
            ->assertOk()
            ->assertJsonPath('recordsTotal', 1)
            ->assertJsonPath('recordsFiltered', 1)
            ->json();

        $this->assertStringContainsString('Rina', $result['html']);
    }

    public function test_excel_status_sheet_has_agent_column(): void
    {
        $this->invitation();
        $this->completedResponse(Invitation::where('ticket_id', 'TCK-9')->sole());

        $download = $this->asOperation()->get(route('reports.xlsx'))->assertOk();
        $path = $download->baseResponse->getFile()->getPathname();

        try {
            $book = IOFactory::load($path);
            $sheet = $book->getSheetByName('Status CSAT');
            $this->assertNotNull($sheet);

            $headerRow = null;
            foreach ($sheet->getRowIterator() as $row) {
                if ($sheet->getCell('D'.$row->getRowIndex())->getValue() === 'Agent') {
                    $headerRow = $row->getRowIndex();
                    break;
                }
            }

            $this->assertNotNull($headerRow, 'Header Agent tidak ditemukan pada sheet Status CSAT.');
            $this->assertSame('TCK-9', $sheet->getCell('A'.($headerRow + 1))->getValue());
            $this->assertSame('Rina', $sheet->getCell('D'.($headerRow + 1))->getValue());
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }
    }
}
