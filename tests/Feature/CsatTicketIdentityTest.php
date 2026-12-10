<?php

namespace Tests\Feature;

use App\Models\{Invitation, Survey, User, Workspace};
use App\Services\Csat\CsatInvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, Http, Queue};
use Tests\TestCase;

/**
 * Tiket TransCXP punya dua identitas: `id` (1379210) dan `id_ticket` (001210).
 * Kirim manual (id internal) dan autosend (nomor tiket) harus berakhir pada
 * SATU undangan, apa pun urutannya.
 */
class CsatTicketIdentityTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private Survey $template;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cxp.api.base_url' => 'https://cxp.test',
            'cxp.api.email' => 'api@cxp.test',
            'cxp.api.password' => 'secret',
            'survey.email_enabled' => true,
            'mail.mailers.csat.transport' => 'smtp',
            'mail.mailers.csat.host' => 'smtp-csat.example.test',
            'mail.mailers.csat.port' => 587,
            'mail.mailers.csat.username' => 'csat-user',
            'mail.mailers.csat.password' => 'csat-password',
            'mail.mailers.csat.from.address' => 'csat@example.test',
            'mail.mailers.csat.from.name' => 'CSAT TransSurvey',
        ]);

        Queue::fake();
        Cache::flush();

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/api/v1/login-user')) {
                return Http::response(['userInfo' => ['token' => 'token-1']], 200);
            }

            return Http::response([
                'statusCode' => 200,
                'message' => 'ok',
                'data' => [[
                    'id' => 1379210,
                    'id_ticket' => '001210',
                    'customer' => ['email' => 'sari@example.test'],
                ]],
                'meta' => ['current_page' => 1, 'last_page' => 1],
            ], 200);
        });

        $user = User::create([
            'name' => 'Operator',
            'email' => 'operator@example.test',
            'password' => 'OnlyTesting123!',
            'role' => 'operation',
        ]);

        $this->workspace = Workspace::create(['name' => 'Brand A', 'code' => 'brand-a']);

        $this->template = new Survey([
            'title' => 'CSAT',
            'description' => 'x',
            'type' => 'csat',
            'status' => 'active',
            'starts_at' => today(),
            'ends_at' => null,
            'is_template' => true,
            'version' => 1,
            'created_by' => $user->id,
        ]);
        $this->template->workspace_id = $this->workspace->id;
        $this->template->save();
    }

    private function send(string $ticketId): array
    {
        return app(CsatInvitationService::class)->send(
            $this->workspace,
            ['ticket_id' => $ticketId, 'ticket_status' => 'Close', 'channel' => 'Email'],
            ['name' => 'Sari', 'email' => 'sari@example.test'],
            $this->template,
        );
    }

    private function csatInvitations(): int
    {
        return Invitation::withoutGlobalScopes()
            ->where('workspace_id', $this->workspace->id)
            ->count();
    }

    public function test_manual_internal_id_is_stored_as_ticket_number(): void
    {
        $result = $this->send('1379210');

        $this->assertSame(CsatInvitationService::OUTCOME_CREATED, $result['outcome']);
        $this->assertSame('001210', $result['invitation']->ticket_id);
        $this->assertSame(1, $this->csatInvitations());
    }

    public function test_autosend_then_manual_creates_one_invitation(): void
    {
        $this->send('001210');                 // autosend: nomor tiket
        $this->send('1379210');                // manual: id internal

        $this->assertSame(1, $this->csatInvitations());
    }

    public function test_manual_then_autosend_creates_one_invitation(): void
    {
        $this->send('1379210');                // manual: id internal
        $this->send('001210');                 // autosend: nomor tiket

        $this->assertSame(1, $this->csatInvitations());
    }
}
