<?php

namespace Tests\Feature;

use App\Models\{Client, EmailDelivery, Invitation, Survey, SurveyResponse, User, Workspace};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, Http, Queue};
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CxpCsatLinkApiTest extends TestCase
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

        $this->workspace = Workspace::create([
            'name' => 'DIPOOPL',
            'code' => '6',
            'settings' => ['csat' => ['expiry_unit' => 'days', 'expiry_value' => 7]],
        ]);
        $this->workspace->default_csat_survey_id = $this->template($this->workspace)->id;
        $this->workspace->save();
    }

    private function template(Workspace $workspace): Survey
    {
        $user = User::create([
            'name' => 'Operator',
            'email' => 'operator'.uniqid().'@example.test',
            'password' => 'OnlyTesting123!',
            'role' => 'operation',
        ]);

        $template = new Survey([
            'title' => 'Survei Kepuasan Layanan',
            'description' => 'Bantu kami meningkatkan layanan.',
            'type' => 'csat',
            'status' => 'active',
            'starts_at' => today(),
            'ends_at' => null,
            'is_template' => true,
            'version' => 1,
            'created_by' => $user->id,
        ]);
        $template->workspace_id = $workspace->id;
        $template->save();

        $template->questions()->create([
            'text' => 'Seberapa puas Anda dengan penanganan tiket ini?',
            'category' => 'Kepuasan',
            'type' => 'rating',
            'required' => true,
            'position' => 1,
        ]);

        return $template;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function configureWhatsAppTemplate(Survey $template, array $meta): void
    {
        $template->forceFill([
            'csat_wa_template_id' => 'tpl-csat-1',
            'csat_wa_template_name' => 'csat_follow_up',
            'csat_wa_template_meta' => $meta,
        ])->save();
    }

    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'user' => [
                'id' => 'agent-1',
                'name' => 'Agent A',
                'email' => 'agent@cxp.test',
            ],
            'project' => [
                'code' => '6',
                'name' => 'DIPOOPL',
            ],
            'ticket' => [
                'id' => '075750',
                'status' => 'Close',
                'channel' => 'chat',
                'customer' => [
                    'name' => 'Sari',
                    'email' => 'sari@example.test',
                    'wa' => '081234567890',
                ],
            ],
        ], $overrides);
    }

    private function requestLink(array $payload, ?string $apiKey = 'test-link-key'): TestResponse
    {
        $headers = $apiKey === null ? [] : ['Authorization' => 'Bearer '.$apiKey];

        return $this->postJson('/api/cxp/csat-links', $payload, $headers);
    }

    public function test_agent_field_is_accepted_and_validated(): void
    {
        $this->requestLink($this->payload([
            'ticket' => [
                'agent' => ['id' => 'A-42', 'name' => 'Rina', 'email' => 'RINA@Example.test'],
            ],
        ]))->assertCreated();

        $this->requestLink($this->payload([
            'ticket' => [
                'agent' => ['email' => 'bukan-email'],
            ],
        ]))->assertStatus(422)->assertJsonPath('reason', 'invalid_claim');
    }

    public function test_link_is_issued_without_sending_email(): void
    {
        $response = $this->requestLink($this->payload());

        $response->assertCreated()
            ->assertJsonPath('project', '6')
            ->assertJsonPath('ticket_id', '075750')
            ->assertJsonPath('created', true)
            ->assertJsonStructure(['project', 'ticket_id', 'survey_id', 'url', 'expires_at', 'requested_at', 'created']);

        $this->assertStringContainsString('/s/', (string) $response->json('url'));
        $this->assertNotNull($response->json('expires_at'));

        $invitation = Invitation::withoutGlobalScopes()->sole();
        $this->assertSame('sari@example.test', $invitation->recipient_email);
        $this->assertSame('6281234567890', $invitation->client->wa);
        $this->assertNotNull($invitation->sent_at);
        $this->assertSame($response->json('url'), $invitation->surveyUrl());

        // Timestamp pada jalur ini menandai link diterbitkan, bukan delivery email.
        // Jalur manual TransCXP tidak boleh mengantrekan email.
        $this->assertSame(0, EmailDelivery::withoutGlobalScopes()->count());
        Queue::assertNothingPushed();
    }

    public function test_id_ticket_is_preferred_over_internal_ticket_id(): void
    {
        $response = $this->requestLink($this->payload([
            'ticket' => [
                'id' => 1377617,
                'id_ticket' => '001206',
            ],
        ]));

        $response->assertCreated()->assertJsonPath('ticket_id', '001206');

        $this->assertDatabaseHas('invitations', [
            'workspace_id' => $this->workspace->id,
            'ticket_id' => '001206',
        ]);
        $this->assertDatabaseMissing('invitations', ['ticket_id' => '1377617']);
    }

    public function test_internal_ticket_id_is_resolved_to_ticket_number(): void
    {
        config([
            'cxp.api.base_url' => 'https://cxp.test',
            'cxp.api.email' => 'api@cxp.test',
            'cxp.api.password' => 'secret',
        ]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/api/v1/login-user')) {
                return Http::response([
                    'userInfo' => ['token' => 'token-1'],
                ], 200);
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

        $response = $this->requestLink($this->payload([
            'ticket' => [
                'id' => 1379210,
                'status' => 'Close',
                'channel' => 'Email',
                'customer' => [
                    'name' => 'Sari',
                    'email' => 'sari@example.test',
                ],
            ],
        ]));

        $response->assertCreated()->assertJsonPath('ticket_id', '001210');

        $this->assertDatabaseHas('invitations', [
            'workspace_id' => $this->workspace->id,
            'ticket_id' => '001210',
        ]);
        $this->assertDatabaseMissing('invitations', ['ticket_id' => '1379210']);
    }

    public function test_same_ticket_reuses_the_same_link(): void
    {
        $first = $this->requestLink($this->payload())->assertCreated();
        $second = $this->requestLink($this->payload())
            ->assertOk()
            ->assertJsonPath('created', false);

        $this->assertSame($first->json('url'), $second->json('url'));
        $this->assertSame(1, Invitation::withoutGlobalScopes()->count());
    }

    public function test_available_link_includes_rendered_chat_message(): void
    {
        $response = $this->requestLink($this->payload());

        $response->assertCreated()
            ->assertJsonPath('message.type', 'chat')
            ->assertJsonPath('message.customer_name', 'Sari')
            ->assertJsonPath('message.ticket_id', '075750')
            ->assertJsonPath('message.survey_url', $response->json('url'));

        $this->assertNotSame('', (string) $response->json('message.subject'));
        $text = (string) $response->json('message.text');
        $this->assertStringContainsString('Sari', $text);
        $this->assertStringContainsString('075750', $text);
        $this->assertStringContainsString((string) $response->json('url'), $text);
        $this->assertStringNotContainsString('<p>', $text);

        $reused = $this->requestLink($this->payload())->assertOk();
        $this->assertSame($text, $reused->json('message.text'));
    }

    public function test_available_link_message_uses_custom_csat_email_template(): void
    {
        $template = Survey::withoutGlobalScopes()->find($this->workspace->default_csat_survey_id);
        $template->forceFill([
            'csat_email_subject' => 'Subjek {ticket_id}',
            'csat_email_body' => "Halo {customer_name} untuk tiket {ticket_id}\n{survey_url}",
        ])->save();

        $response = $this->requestLink($this->payload())->assertCreated();

        $response->assertJsonPath('message.subject', 'Subjek 075750');
        $this->assertSame(
            "Halo Sari untuk tiket 075750\n".$response->json('url'),
            $response->json('message.text')
        );
    }

    public function test_whatsapp_source_message_uses_whatsapp_template_wording(): void
    {
        $template = Survey::withoutGlobalScopes()->findOrFail($this->workspace->default_csat_survey_id);
        $template->forceFill([
            'csat_email_subject' => 'Subjek email',
            'csat_email_body' => "Wording email {survey_url}",
        ])->save();
        $this->configureWhatsAppTemplate($template, [
            'parameter_format' => 'POSITIONAL',
            'components' => [
                ['type' => 'BODY', 'text' => 'Halo {{1}}, silakan isi survei: {{2}}'],
                ['type' => 'FOOTER', 'text' => 'Terima kasih'],
            ],
        ]);

        $response = $this->requestLink($this->payload([
            'ticket' => ['channel' => 'WhatsApp'],
        ]))->assertCreated();

        $text = (string) $response->json('message.text');
        $url = (string) $response->json('url');

        $this->assertStringContainsString('Halo Sari', $text);
        $this->assertStringContainsString($url, $text);
        $this->assertStringContainsString('Terima kasih', $text);
        $this->assertStringNotContainsString('Wording email', $text);
    }

    public function test_whatsapp_message_uses_real_survey_link_even_when_test_url_is_configured(): void
    {
        config(['cxp.whatsapp.test_survey_url' => 'https://production.example/']);

        $template = Survey::withoutGlobalScopes()->findOrFail($this->workspace->default_csat_survey_id);
        $this->configureWhatsAppTemplate($template, [
            'parameter_format' => 'POSITIONAL',
            'components' => [
                ['type' => 'BODY', 'text' => 'Halo {{1}}, isi survei di {{2}}'],
            ],
        ]);

        $response = $this->requestLink($this->payload([
            'ticket' => ['channel' => 'WhatsApp'],
        ]))->assertCreated();

        $url = (string) $response->json('url');
        $text = (string) $response->json('message.text');

        $this->assertStringContainsString($url, $text);
        $this->assertStringNotContainsString('https://production.example/', $text);
    }

    public function test_whatsapp_named_parameters_are_rendered_in_message(): void
    {
        $template = Survey::withoutGlobalScopes()->findOrFail($this->workspace->default_csat_survey_id);
        $this->configureWhatsAppTemplate($template, [
            'parameter_format' => 'NAMED',
            'components' => [
                ['type' => 'BODY', 'text' => 'Halo {{nama}}, isi survei di {{link}}'],
            ],
        ]);

        $response = $this->requestLink($this->payload([
            'ticket' => ['channel' => 'WhatsApp'],
        ]))->assertCreated();

        $this->assertSame(
            'Halo Sari, isi survei di '.$response->json('url'),
            $response->json('message.text'),
        );
    }

    public function test_non_whatsapp_sources_use_email_template_wording(): void
    {
        $template = Survey::withoutGlobalScopes()->findOrFail($this->workspace->default_csat_survey_id);
        $template->forceFill([
            'csat_email_subject' => 'Subjek email',
            'csat_email_body' => "Wording email {customer_name}: {survey_url}",
        ])->save();
        $this->configureWhatsAppTemplate($template, [
            'parameter_format' => 'POSITIONAL',
            'components' => [
                ['type' => 'BODY', 'text' => 'Halo {{1}}, silakan isi survei: {{2}}'],
            ],
        ]);

        foreach (['Email', 'Instagram', 'Facebook', 'chat'] as $channel) {
            $response = $this->requestLink($this->payload([
                'ticket' => ['channel' => $channel],
            ]))->assertSuccessful();

            $text = (string) $response->json('message.text');

            $this->assertStringContainsString('Wording email Sari', $text, $channel);
            $this->assertStringNotContainsString('Halo Sari, silakan', $text, $channel);
        }
    }

    public function test_whatsapp_source_without_renderable_template_falls_back_to_email_wording(): void
    {
        $template = Survey::withoutGlobalScopes()->findOrFail($this->workspace->default_csat_survey_id);
        $template->forceFill([
            'csat_email_subject' => 'Subjek email',
            'csat_email_body' => "Wording email {survey_url}",
            'csat_wa_template_id' => null,
            'csat_wa_template_name' => null,
            'csat_wa_template_meta' => null,
        ])->save();

        $response = $this->requestLink($this->payload([
            'ticket' => ['channel' => 'WhatsApp'],
        ]))->assertCreated();

        $this->assertStringContainsString('Wording email', (string) $response->json('message.text'));
    }

    public function test_expired_link_is_rotated(): void
    {
        $first = $this->requestLink($this->payload())->assertCreated();

        $invitation = Invitation::withoutGlobalScopes()->sole();
        $invitation->forceFill(['expires_at' => now()->subMinute()])->save();

        $second = $this->requestLink($this->payload())
            ->assertOk()
            ->assertJsonPath('created', false);

        $this->assertNotSame($first->json('url'), $second->json('url'));
        $this->assertTrue($invitation->fresh()->expires_at->isFuture());
    }

    public function test_same_customer_can_have_a_link_per_ticket(): void
    {
        $first = $this->requestLink($this->payload())->assertCreated();

        $second = $this->requestLink($this->payload([
            'ticket' => ['id' => '075751'],
        ]))->assertCreated();

        $this->assertNotSame($first->json('url'), $second->json('url'));

        $invitations = Invitation::withoutGlobalScopes()->get();
        $this->assertCount(2, $invitations);
        $this->assertCount(1, $invitations->pluck('client_id')->unique());
    }

    public function test_ticket_scope_is_per_workspace(): void
    {
        $other = Workspace::create(['name' => 'Brand B', 'code' => '7']);
        $other->default_csat_survey_id = $this->template($other)->id;
        $other->save();

        $this->requestLink($this->payload([
            'project' => ['code' => '7', 'name' => 'Brand B'],
        ]))->assertCreated();

        $response = $this->requestLink($this->payload())->assertCreated();

        $this->assertSame(1, Invitation::withoutGlobalScopes()->where('workspace_id', $other->id)->count());
        $this->assertSame(1, Invitation::withoutGlobalScopes()->where('workspace_id', $this->workspace->id)->count());

        $invitation = Invitation::withoutGlobalScopes()
            ->where('workspace_id', $this->workspace->id)
            ->sole();
        $this->assertSame($response->json('url'), $invitation->surveyUrl());
    }

    public function test_completed_ticket_returns_sso_link_to_survey_result(): void
    {
        $this->requestLink($this->payload())->assertCreated();

        $invitation = Invitation::withoutGlobalScopes()->sole();
        $invitation->forceFill([
            'completed_at' => now(),
        ])->save();

        $response = SurveyResponse::create([
            'invitation_id' => $invitation->id,
            'survey_id' => $invitation->survey_id,
            'client_id' => $invitation->client_id,
            'score' => 5,
            'submitted_at' => now(),
        ]);

        $result = $this->requestLink($this->payload());

        $result->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('url', null)
            ->assertJsonPath('ticket_id', '075750');

        $resultUrl = (string) $result->json('result_url');
        $this->assertStringContainsString('/cxp/launch?', $resultUrl);
        $this->assertStringContainsString('redirect=responses.show', $resultUrl);
        $this->assertStringContainsString('response='.$response->id, $resultUrl);
        $this->assertSame(1, Invitation::withoutGlobalScopes()->count());
    }

    public function test_result_link_for_whatsapp_only_ticket_can_be_opened(): void
    {
        $payload = $this->payload([
            'ticket' => ['customer' => ['email' => null]],
        ]);

        $this->requestLink($payload)->assertCreated();
        $invitation = Invitation::withoutGlobalScopes()->sole();

        $surveyResponse = SurveyResponse::create([
            'invitation_id' => $invitation->id,
            'survey_id' => $invitation->survey_id,
            'client_id' => $invitation->client_id,
            'score' => 5,
            'submitted_at' => now(),
        ]);

        $result = $this->requestLink($payload)
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        $resultUrl = (string) $result->json('result_url');
        $path = parse_url($resultUrl, PHP_URL_PATH).'?'.parse_url($resultUrl, PHP_URL_QUERY);

        // Tanpa perbaikan, provision() menolak payload tanpa customer.email
        // dan halaman hasil tidak bisa dibuka.
        $this->get($path)
            ->assertRedirect(route('responses.show', ['response' => $surveyResponse->id]));
    }

    public function test_completed_duplicate_invitation_wins_over_older_form_link(): void
    {
        $this->requestLink($this->payload())->assertCreated();
        $older = Invitation::withoutGlobalScopes()->sole();

        // Duplikat bisa terjadi saat template default berubah: unique key
        // memakai survey_id + client_id + ticket_id.
        $secondTemplate = $this->template($this->workspace);
        $token = Str::random(64);
        $completed = Invitation::withoutGlobalScopes()->forceCreate([
            'workspace_id' => $this->workspace->id,
            'survey_id' => $secondTemplate->id,
            'client_id' => $older->client_id,
            'ticket_id' => '075750',
            'ticket_status' => 'Close',
            'channel' => 'chat',
            'token' => $token,
            'token_hash' => hash('sha256', $token),
            'recipient_name' => 'Sari',
            'recipient_email' => 'sari@example.test',
            'completed_at' => now(),
        ]);

        $response = SurveyResponse::create([
            'invitation_id' => $completed->id,
            'survey_id' => $secondTemplate->id,
            'client_id' => $completed->client_id,
            'score' => 5,
            'submitted_at' => now(),
        ]);

        $result = $this->requestLink($this->payload());

        $result->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('url', null);

        $this->assertStringContainsString(
            'response='.$response->id,
            (string) $result->json('result_url'),
        );
        $this->assertNull($older->fresh()->completed_at);
    }

    public function test_response_without_completed_at_is_treated_as_completed(): void
    {
        $this->requestLink($this->payload())->assertCreated();
        $invitation = Invitation::withoutGlobalScopes()->sole();

        $response = SurveyResponse::create([
            'invitation_id' => $invitation->id,
            'survey_id' => $invitation->survey_id,
            'client_id' => $invitation->client_id,
            'score' => 5,
            'submitted_at' => now(),
        ]);

        $result = $this->requestLink($this->payload());

        $result->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('url', null);

        $this->assertStringContainsString(
            'response='.$response->id,
            (string) $result->json('result_url'),
        );
    }

    public function test_completed_ticket_without_response_is_reported_as_not_ready(): void
    {
        $this->requestLink($this->payload())->assertCreated();

        Invitation::withoutGlobalScopes()->sole()->forceFill([
            'completed_at' => now(),
        ])->save();

        $this->requestLink($this->payload())
            ->assertStatus(409)
            ->assertJsonPath('reason', 'result_not_ready');
    }

    public function test_unknown_project_is_rejected_without_creating_workspace(): void
    {
        $before = Workspace::count();

        $this->requestLink($this->payload([
            'project' => ['code' => '999999', 'name' => 'Tidak Ada'],
        ]))
            ->assertNotFound()
            ->assertJsonPath('reason', 'workspace_not_found');

        $this->assertSame($before, Workspace::count());
    }

    public function test_workspace_without_default_template_is_rejected(): void
    {
        $empty = Workspace::create(['name' => 'Tanpa Template', 'code' => '8']);

        $this->requestLink($this->payload([
            'project' => ['code' => '8', 'name' => $empty->name],
        ]))
            ->assertStatus(409)
            ->assertJsonPath('reason', 'template_not_ready');
    }

    public function test_ticket_and_customer_must_be_complete(): void
    {
        $payload = $this->payload();
        unset($payload['ticket']['customer']);

        $this->requestLink($payload)
            ->assertStatus(422)
            ->assertJsonPath('reason', 'invalid_claim');

        $this->assertSame(0, Invitation::withoutGlobalScopes()->count());
    }

    public function test_invalid_customer_whatsapp_is_rejected(): void
    {
        $this->requestLink($this->payload([
            'ticket' => ['customer' => ['wa' => 'bukan-nomor']],
        ]))
            ->assertStatus(422)
            ->assertJsonPath('reason', 'invalid_claim');
    }

    public function test_missing_or_wrong_api_key_is_rejected(): void
    {
        $this->requestLink($this->payload(), null)
            ->assertUnauthorized()
            ->assertJsonPath('reason', 'bad_api_key');

        $this->requestLink($this->payload(), 'wrong-key')
            ->assertUnauthorized()
            ->assertJsonPath('reason', 'bad_api_key');

        $this->assertSame(0, Invitation::withoutGlobalScopes()->count());
    }

    public function test_issued_link_opens_the_csat_survey(): void
    {
        $url = (string) $this->requestLink($this->payload())->assertCreated()->json('url');

        $this->get($url)
            ->assertOk()
            ->assertSee('Survei Kepuasan Layanan');
    }

    public function test_link_is_issued_without_email_using_whatsapp(): void
    {
        $response = $this->requestLink($this->payload([
            'ticket' => ['customer' => ['email' => null]],
        ]));

        $response->assertCreated()
            ->assertJsonPath('created', true)
            ->assertJsonStructure(['url', 'expires_at']);

        $invitation = Invitation::withoutGlobalScopes()->sole();
        $this->assertNull($invitation->recipient_email);
        $this->assertSame('Sari', $invitation->recipient_name);
        $this->assertSame('6281234567890', $invitation->client->wa);
        $this->assertNull($invitation->client->email);

        // Jalur manual tetap tidak mengirim email walau customer punya nomor.
        $this->assertSame(0, EmailDelivery::withoutGlobalScopes()->count());
        Queue::assertNothingPushed();
    }

    public function test_whatsapp_only_ticket_reuses_link_and_client(): void
    {
        $payload = $this->payload([
            'ticket' => ['customer' => ['email' => null]],
        ]);

        $first = $this->requestLink($payload)->assertCreated();
        $second = $this->requestLink($payload)
            ->assertOk()
            ->assertJsonPath('created', false);

        $this->assertSame($first->json('url'), $second->json('url'));
        $this->assertSame(1, Invitation::withoutGlobalScopes()->count());
        $this->assertSame(1, Client::withoutGlobalScopes()->count());
    }

    public function test_link_is_issued_with_name_only_customer(): void
    {
        $this->requestLink($this->payload([
            'ticket' => ['customer' => ['email' => null, 'wa' => null]],
        ]))->assertCreated();

        $invitation = Invitation::withoutGlobalScopes()->sole();
        $this->assertNull($invitation->recipient_email);
        $this->assertSame('Sari', $invitation->recipient_name);
        $this->assertNull($invitation->client->email);
        $this->assertNull($invitation->client->wa);
    }

    public function test_ticket_without_any_customer_identity_is_rejected(): void
    {
        $this->requestLink($this->payload([
            'ticket' => ['customer' => ['email' => null, 'wa' => null, 'name' => null]],
        ]))
            ->assertStatus(422)
            ->assertJsonPath('reason', 'invalid_claim');

        $this->assertSame(0, Invitation::withoutGlobalScopes()->count());
        $this->assertSame(0, Client::withoutGlobalScopes()->count());
    }

    public function test_two_tickets_with_the_same_whatsapp_number_share_one_client(): void
    {
        $this->requestLink($this->payload([
            'ticket' => ['id' => 'WA-1', 'customer' => ['email' => null]],
        ]))->assertCreated();

        $this->requestLink($this->payload([
            'ticket' => ['id' => 'WA-2', 'customer' => ['email' => null]],
        ]))->assertCreated();

        $this->assertSame(2, Invitation::withoutGlobalScopes()->count());
        $this->assertSame(1, Client::withoutGlobalScopes()->count());
    }
}
