<?php

namespace App\Http\Controllers;

use App\Exceptions\CxpSsoException;
use App\Models\{Invitation, Workspace};
use App\Services\Csat\{CsatChannelRouter, CsatEmailTemplate, CsatInvitationService, CsatSettings, CsatWhatsAppTemplate};
use App\Services\Cxp\{CxpAccountProvisioner, CxpClaimNormalizer, CxpLaunchCodeStore, CxpTicketResolver};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/cxp/csat-links
 *
 * Server-to-server: TransCXP meminta tautan CSAT untuk satu tiket, lalu
 * mengirimkannya sendiri ke customer (kanal manual TransCXP). TransSurvey
 * tidak mengantrekan email pada jalur ini.
 *
 * Balasan `available` berisi `url` form survey. Balasan `completed` berisi
 * `result_url`, yaitu tautan SSO sekali pakai ke halaman hasil survey yang
 * sudah diisi customer.
 *
 * Payload sama dengan launch session (user + project + ticket + customer)
 * supaya TransCXP memakai kontrak yang sudah ada. Aturan "satu tiket satu
 * tautan" dijaga oleh CsatInvitationService::issueLink().
 */
class CxpCsatLinkController
{
    public function __invoke(
        Request $request,
        CxpClaimNormalizer $normalizer,
        CxpAccountProvisioner $provisioner,
        CsatInvitationService $invitations,
        CxpLaunchCodeStore $codes,
        CsatEmailTemplate $emailTemplate,
        CsatWhatsAppTemplate $waTemplate,
        CsatChannelRouter $router,
    ) {
        $expected = (string) config('cxp.launch_api_key', '');
        if ($expected === '') {
            return response()->json([
                'message' => __('Konfigurasi API peluncuran belum lengkap.'),
            ], 500);
        }

        $provided = $request->bearerToken() ?: $request->header('X-CXP-Key');
        if (! is_string($provided) || $provided === '' || ! hash_equals($expected, $provided)) {
            Log::warning('CXP CSAT link rejected', [
                'reason' => 'bad_api_key',
                'ip' => $request->ip(),
            ]);

            return $this->error(__('API key tidak valid.'), 'bad_api_key', 401);
        }

        try {
            $payload = $normalizer->normalize($request->all());
            $identity = $provisioner->identity($payload, false);
        } catch (CxpSsoException $e) {
            return $this->error($e->getMessage(), $e->reason, $e->status >= 500 ? 500 : 422);
        }

        // Catat ketersediaan klaim agent saja untuk diagnosis integrasi. Jangan
        // log nilai identitas atau payload customer/token.
        $rawTicket = $payload['ticket'] ?? [];
        $rawAgent = is_array($rawTicket) ? ($rawTicket['agent'] ?? []) : [];
        $rawAgent = is_array($rawAgent) ? $rawAgent : [];
        Log::info('CXP CSAT agent claim diagnostics', [
            'agent_object_present' => is_array($rawTicket) && array_key_exists('agent', $rawTicket),
            'agent_id_present' => (string) ($rawAgent['id'] ?? $rawTicket['agent_id'] ?? '') !== '',
            'agent_name_present' => (string) ($rawAgent['name'] ?? $rawTicket['agent_name'] ?? '') !== '',
            'agent_email_present' => (string) ($rawAgent['email'] ?? $rawTicket['agent_email'] ?? '') !== '',
        ]);

        // Jangan pernah membuat workspace dari endpoint ini: kode project yang
        // salah harus gagal, bukan diam-diam membuat workspace baru.
        $workspace = Workspace::query()
            ->where('is_legacy', false)
            ->whereRaw('lower(code) = ?', [mb_strtolower($identity['project_code'])])
            ->first();

        if ($workspace === null) {
            return $this->error(
                __('Project TransCXP belum terdaftar di TransSurvey.'),
                'workspace_not_found',
                404,
            );
        }

        // Saklar CSAT: workspace yang dimatikan (atau dinonaktifkan server)
        // tidak boleh menerbitkan tautan baru dari tombol TransCXP.
        if (! CsatSettings::isActive($workspace)) {
            Log::info('CXP CSAT link rejected', [
                'reason' => 'csat_disabled',
                'workspace' => $workspace->code,
            ]);

            return $this->error(CsatSettings::inactiveMessage($workspace), 'csat_disabled', 403);
        }

        // Tombol CSAT di TransCXP hanya mengirim `ticket.id` (ID internal),
        // sedangkan auto-send memakai nomor tiket. Terjemahkan di sini supaya
        // tiket yang sama tidak mendapat undangan kedua. Kalau pemetaan gagal,
        // nilai asli tetap dipakai dan command auto-send masih mencocokkan ID
        // internal dari sisi sebaliknya.
        $resolver = CxpTicketResolver::fromConfig();
        $rawTicketId = (string) ($identity['ticket_id'] ?? '');

        if ($resolver->looksLikeInternalId($rawTicketId)) {
            $resolvedTicketId = $resolver->ticketNumberForInternalId(
                $rawTicketId,
                (string) ($identity['customer_email'] ?? ''),
            );

            if ($resolvedTicketId !== '' && $resolvedTicketId !== $rawTicketId) {
                Log::info('CXP CSAT internal ticket id resolved', [
                    'workspace' => $workspace->code,
                    'internal_id' => $rawTicketId,
                    'ticket' => $resolvedTicketId,
                ]);

                $identity['ticket_id'] = $resolvedTicketId;
            }
        }

        $template = $invitations->defaultTemplate($workspace);
        if ($template === null) {
            return $this->error(
                __('Workspace belum punya template CSAT aktif sebagai default.'),
                'template_not_ready',
                409,
            );
        }

        try {
            $result = $invitations->issueLink(
                $workspace,
                [
                    'ticket_id' => $identity['ticket_id'],
                    'ticket_status' => $identity['ticket_status'],
                    'channel' => $identity['channel'],
                ],
                [
                    'name' => $identity['customer_name'],
                    'email' => $identity['customer_email'],
                    'wa' => $identity['customer_wa'],
                ],
                $template,
                [
                    'id' => $identity['agent_id'],
                    'name' => $identity['agent_name'],
                    'email' => $identity['agent_email'],
                ],
            );
        } catch (ValidationException $e) {
            return $this->error(
                $e->validator->errors()->first(),
                'invalid_claim',
                422,
            );
        }

        $invitation = $result['invitation'];

        if ($result['completed']) {
            $response = $invitation->response;

            if ($response === null) {
                return $this->error(
                    __('CSAT sudah diisi, tetapi data hasil belum tersedia.'),
                    'result_not_ready',
                    409,
                );
            }

            // Tiket CSAT boleh hanya punya nomor WA/nama. Hasil survei tetap
            // bisa dibuka lewat SSO tanpa email customer.
            $issued = $codes->issue($payload, false);
            $resultUrl = route('cxp.launch', [
                'code' => $issued['code'],
                'redirect' => 'responses.show',
                'response' => $response->id,
            ]);

            Log::info('CXP CSAT result link issued', [
                'workspace' => $workspace->code,
                'ticket' => $identity['ticket_id'],
                'actor' => $identity['external_id'],
                'response' => $response->id,
            ]);

            return response()->json([
                'project' => $workspace->code,
                'ticket_id' => $identity['ticket_id'],
                'survey_id' => $invitation->survey_id,
                'status' => 'completed',
                'url' => null,
                'result_url' => $resultUrl,
                'expires_in' => $issued['ttl'],
                'created' => false,
                'channel' => $invitation->csatChannel(),
            ])->header('Cache-Control', 'no-store');
        }

        $invitation->loadMissing(['survey', 'workspace', 'client']);

        $message = [
            'type' => 'chat',
            'subject' => $emailTemplate->subjectFor($invitation),
            'text' => $this->messageText(
                $invitation,
                $workspace,
                (string) ($identity['channel'] ?? ''),
                $emailTemplate,
                $waTemplate,
                $router,
            ),
            'html' => $emailTemplate->htmlBodyFor($invitation),
            'customer_name' => (string) ($invitation->recipient_name ?: $invitation->client?->name ?: ''),
            'ticket_id' => (string) ($invitation->ticket_id ?: ''),
            'survey_url' => $invitation->surveyUrl(),
        ];

        Log::info('CXP CSAT link issued', [
            'workspace' => $workspace->code,
            'ticket' => $identity['ticket_id'],
            'actor' => $identity['external_id'],
            'created' => $result['created'],
        ]);

        return response()->json([
            'project' => $workspace->code,
            'ticket_id' => $identity['ticket_id'],
            'survey_id' => $invitation->survey_id,
            'status' => 'available',
            'url' => $invitation->surveyUrl(),
            'result_url' => null,
            'expires_at' => $invitation->expires_at?->toIso8601String(),
            // Waktu tombol meminta link, bukan bukti pesan berhasil terkirim.
            'requested_at' => now()->toIso8601String(),
            'created' => $result['created'],
            'channel' => $invitation->csatChannel(),
            'message' => $message,
        ], $result['created'] ? 201 : 200)->header('Cache-Control', 'no-store');
    }

    /**
     * Wording pesan mengikuti source tiket, sama seperti autosend:
     * - source WhatsApp memakai template WhatsApp yang dipilih di template CSAT;
     * - source lain (Email, Instagram, Facebook, chat, ...) memakai template email.
     *
     * Kalau template WhatsApp belum punya wording yang bisa dirender, pesan
     * kembali ke wording email supaya TransCXP tetap menerima teks yang siap
     * dipakai.
     */
    private function messageText(
        Invitation $invitation,
        Workspace $workspace,
        string $source,
        CsatEmailTemplate $emailTemplate,
        CsatWhatsAppTemplate $waTemplate,
        CsatChannelRouter $router,
    ): string {
        if (! $router->isWhatsAppSource($source)) {
            return $emailTemplate->plainBodyFor($invitation);
        }

        $text = $waTemplate->plainText($invitation, $workspace);

        return $text !== '' ? $text : $emailTemplate->plainBodyFor($invitation);
    }

    private function error(string $message, string $reason, int $status)
    {
        return response()->json([
            'message' => $message,
            'reason' => $reason,
        ], $status)->header('Cache-Control', 'no-store');
    }
}
