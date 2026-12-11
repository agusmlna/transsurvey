<?php

namespace Tests\Feature;

use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CxpCsatConfigApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cxp.launch_api_key' => 'test-link-key']);
    }

    public function test_returns_manual_enabled_for_manual_mode(): void
    {
        Workspace::create([
            'name' => 'Brand A',
            'code' => '5',
            'settings' => ['csat' => ['send_mode' => 'manual', 'autosend' => false]],
        ]);

        $this->getJson('/api/cxp/csat-config?project=5', [
            'Authorization' => 'Bearer test-link-key',
        ])->assertOk()
            ->assertJsonPath('project', '5')
            ->assertJsonPath('send_mode', 'manual')
            ->assertJsonPath('manual_enabled', true)
            ->assertJsonPath('autosend_enabled', false);
    }

    public function test_returns_manual_disabled_for_auto_mode(): void
    {
        Workspace::create([
            'name' => 'Brand A',
            'code' => '5',
            'settings' => ['csat' => ['send_mode' => 'auto', 'autosend' => true, 'auto_statuses' => ['Close']]],
        ]);

        $this->getJson('/api/cxp/csat-config?project=5', [
            'Authorization' => 'Bearer test-link-key',
        ])->assertOk()
            ->assertJsonPath('manual_enabled', false)
            ->assertJsonPath('autosend_enabled', true)
            ->assertJsonPath('auto_statuses', ['Close']);
    }

    public function test_returns_both_enabled(): void
    {
        Workspace::create([
            'name' => 'Brand A',
            'code' => '5',
            'settings' => ['csat' => ['send_mode' => 'both', 'autosend' => true]],
        ]);

        $this->getJson('/api/cxp/csat-config?project=5', [
            'Authorization' => 'Bearer test-link-key',
        ])->assertOk()
            ->assertJsonPath('send_mode', 'both')
            ->assertJsonPath('manual_enabled', true)
            ->assertJsonPath('autosend_enabled', true);
    }

    public function test_missing_project_is_rejected(): void
    {
        $this->getJson('/api/cxp/csat-config', [
            'Authorization' => 'Bearer test-link-key',
        ])->assertStatus(422)->assertJsonPath('reason', 'missing_project');
    }

    public function test_unknown_project_is_not_found(): void
    {
        $this->getJson('/api/cxp/csat-config?project=999', [
            'Authorization' => 'Bearer test-link-key',
        ])->assertStatus(404)->assertJsonPath('reason', 'workspace_not_found');
    }

    public function test_bad_api_key_is_rejected(): void
    {
        Workspace::create(['name' => 'Brand A', 'code' => '5']);

        $this->getJson('/api/cxp/csat-config?project=5', [
            'Authorization' => 'Bearer wrong',
        ])->assertStatus(401)->assertJsonPath('reason', 'bad_api_key');
    }
}
