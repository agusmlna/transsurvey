<?php

namespace Tests\Feature;

use App\Models\{CxpTicketSeen, Invitation, Survey, User, Workspace};
use App\Services\Csat\CsatSettings;
use App\Services\CurrentWorkspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Artisan, Queue};
use Tests\TestCase;

/**
 * Saklar CSAT per workspace: mematikan CSAT menghentikan pengiriman baru di
 * tiga jalur (form manual, API tautan TransCXP, autosend) tanpa menyentuh
 * workspace lain, template, atau riwayat.
 */
class CsatEnabledToggleTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;
    private User $operation;
    private Survey $template;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cxp.launch_api_key' => 'test-link-key',
            'cxp.api.base_url' => 'https://cxp.example.test',
            'cxp.api.email' => 'api-user@example.test',
            'cxp.api.password' => 'password-rahasia',
            'cxp.api.status_path' => '/api/v1/dataTicketByStatus',
            'cxp.csat.enabled' => false,
            'cxp.csat.workspace' => '',
            'cxp.csat.disabled_projects' => [],
            'cxp.csat.email_only_projects' => [],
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

        Queue::fake();

        $this->workspace = Workspace::create(['name' => 'Brand A', 'code' => 'brand-a']);
        $this->operation = User::create([
            'name' => 'Operation',
            'email' => 'operation@example.test',
            'password' => 'OnlyTesting123!',
            'role' => 'operation',
        ]);
        $this->operation->workspaces()->attach($this->workspace);

        $this->template = new Survey([
            'title' => 'CSAT Standar',
            'type' => 'csat',
            'status' => 'active',
            'starts_at' => today(),
            'ends_at' => null,
            'is_template' => true,
            'version' => 1,
            'created_by' => $this->operation->id,
        ]);
        $this->template->workspace_id = $this->workspace->id;
        $this->template->save();

        $this->workspace->default_csat_survey_id = $this->template->id;
        $this->workspace->save();
    }

    private function acting(): self
    {
        return $this->actingAs($this->operation)
            ->withSession([CurrentWorkspace::SESSION_KEY => $this->workspace->id]);
    }

    private function disable(): void
    {
        $this->acting()->put(route('csat.settings.enabled'), ['enabled' => '0'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }

    private function invitationCount(): int
    {
        return Invitation::withoutGlobalScopes()->count();
    }

    public function test_csat_is_enabled_by_default(): void
    {
        $this->assertTrue(CsatSettings::enabled($this->workspace));
        $this->assertTrue(CsatSettings::isActive($this->workspace));
        $this->assertNull(CsatSettings::inactiveReason($this->workspace));
    }

    public function test_operation_can_disable_and_enable_own_workspace(): void
    {
        $this->disable();

        $workspace = $this->workspace->fresh();
        $this->assertFalse(CsatSettings::enabled($workspace));
        $this->assertFalse(CsatSettings::isActive($workspace));
        $this->assertSame('workspace', CsatSettings::inactiveReason($workspace));

        $this->acting()->put(route('csat.settings.enabled'), ['enabled' => '1'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertTrue(CsatSettings::isActive($this->workspace->fresh()));
    }

    public function test_disabling_does_not_touch_other_workspaces(): void
    {
        $other = Workspace::create(['name' => 'Brand B', 'code' => 'brand-b']);

        $this->disable();

        $this->assertTrue(CsatSettings::isActive($other->fresh()));
    }

    public function test_saving_settings_form_keeps_disabled_state(): void
    {
        $this->disable();

        $this->acting()->put(route('csat.settings.update'), [
            'expiry_unit' => 'days',
            'expiry_value' => 7,
            'send_mode' => 'manual',
            'auto_statuses' => 'Close',
            'auto_channels' => ['email'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertFalse(CsatSettings::enabled($this->workspace->fresh()));
    }

    public function test_manual_send_is_rejected_when_disabled(): void
    {
        $this->disable();

        $this->acting()->post(route('csat.send.store'), [
            'ticket_id' => '001211',
            'customer_name' => 'Sari',
            'customer_email' => 'sari@example.test',
            'channel' => 'email',
            'template_id' => $this->template->id,
        ])->assertSessionHasErrors('csat');

        $this->assertSame(0, $this->invitationCount());
    }

    public function test_send_page_and_template_page_stay_open_when_disabled(): void
    {
        $this->disable();

        $this->acting()->get(route('csat.send.index'))
            ->assertOk()
            ->assertSee('CSAT dinonaktifkan')
            ->assertSee('Riwayat pengiriman CSAT');

        $this->acting()->get(route('csat.templates.index'))->assertOk();
        $this->acting()->get(route('csat.settings.edit'))->assertOk()->assertSee('Aktifkan CSAT');
    }

    public function test_link_api_is_rejected_when_disabled(): void
    {
        $this->disable();

        $this->postJson('/api/cxp/csat-links', [
            'user' => ['id' => 'agent-1', 'name' => 'Agent A', 'email' => 'agent@cxp.test'],
            'project' => ['code' => 'brand-a', 'name' => 'Brand A'],
            'ticket' => [
                'id' => '001211',
                'status' => 'Close',
                'channel' => 'Email',
                'customer' => ['name' => 'Sari', 'email' => 'sari@example.test'],
            ],
        ], ['Authorization' => 'Bearer test-link-key'])
            ->assertStatus(403)
            ->assertJsonPath('reason', 'csat_disabled');

        $this->assertSame(0, $this->invitationCount());
    }

    public function test_autosend_skips_disabled_workspace(): void
    {
        $this->disable();

        $exit = Artisan::call('cxp:csat-send', ['--workspace' => 'brand-a']);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('CSAT dinonaktifkan', Artisan::output());
        $this->assertSame(0, $this->invitationCount());
    }

    public function test_enabling_again_resets_autosend_snapshot(): void
    {
        CxpTicketSeen::create([
            'project_code' => 'brand-a',
            'ticket_id' => '001211',
            'first_seen_at' => now(),
        ]);

        $this->disable();
        $this->assertSame(1, CxpTicketSeen::where('project_code', 'brand-a')->count(), 'dimatikan: snapshot belum diubah');

        $this->acting()->put(route('csat.settings.enabled'), ['enabled' => '1'])->assertRedirect();

        $this->assertSame(0, CxpTicketSeen::where('project_code', 'brand-a')->count(), 'diaktifkan: baseline baru');
    }

    public function test_server_disabled_project_wins_over_workspace_toggle(): void
    {
        config(['cxp.csat.disabled_projects' => ['brand-a']]);

        $this->acting()->put(route('csat.settings.enabled'), ['enabled' => '1'])
            ->assertSessionHasErrors('enabled');

        $workspace = $this->workspace->fresh();
        $this->assertFalse(CsatSettings::isActive($workspace));
        $this->assertSame('server', CsatSettings::inactiveReason($workspace));

        $this->acting()->post(route('csat.send.store'), [
            'ticket_id' => '001211',
            'customer_email' => 'sari@example.test',
            'channel' => 'email',
            'template_id' => $this->template->id,
        ])->assertSessionHasErrors('csat');
    }
}
