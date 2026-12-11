<?php

namespace App\Console\Commands;

use App\Exceptions\CxpApiException;
use App\Models\{CxpTicketSeen, Invitation, Survey, WhatsAppDelivery, Workspace};
use App\Services\Csat\CsatChannelRouter;
use App\Services\Csat\CsatInvitationService;
use App\Services\Csat\CsatMail;
use App\Services\Csat\CsatSettings;
use App\Services\Csat\CsatWhatsAppTemplate;
use App\Services\Csat\WhatsAppNumber;
use App\Services\Cxp\CxpApiClient;
use App\Services\Cxp\CxpTicketResolver;
use App\Services\Cxp\CxpWhatsAppClient;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Kirim CSAT otomatis untuk tiket TransCXP yang BARU masuk status pilihan
 * workspace (default: Close).
 *
 * Sumber data: GET /api/v1/dataTicketByStatus?status=<status>&project=<kode>.
 * Endpoint ini menyaring status dan project di server (dibuktikan pada probe
 * production 12 Nov 2026), jadi command tidak lagi membaca 1 juta baris.
 *
 * Setiap project (kode workspace) dibandingkan dengan snapshot di tabel
 * cxp_ticket_seen:
 * - run pertama untuk project hanya mengisi snapshot (baseline), tidak kirim;
 * - run berikutnya mengirim tiket yang belum ada di snapshot.
 *
 * Kanal ditentukan CsatChannelRouter dari kolom source tiket:
 * - WhatsApp  -> API WhatsApp TransCXP, fallback email bila nomor/akun kosong;
 * - Email     -> antrean mailer `csat` (SMTP kedua);
 * - Instagram/Facebook/Google_business/Twitter/Livechat/TikTok -> email bila ada, kalau tidak dilewati;
 * - Call/Outbound Call/WAG/Whatsapp Call/Whatsapp Call Outbound -> dilewati.
 *
 * Email CSAT memakai mailer `csat` (MAIL_CSAT_*), bukan SMTP operasi (MAIL_*).
 *
 * Tanpa opsi --send command hanya simulasi: tidak ada baris database yang
 * ditulis, tidak ada email diantrekan, dan tidak ada WhatsApp dikirim.
 */
class SendCsatFromCxp extends Command
{
    // Server membatasi per_page di 100, walaupun nilai lebih besar diterima.
    private const MAX_PER_PAGE = 100;

    protected $signature = 'cxp:csat-send
        {--send : Kirim sungguhan; tanpa opsi ini hanya simulasi}
        {--workspace= : Batasi ke satu kode workspace; default semua workspace bertemplate}
        {--ticket= : Proses satu id_ticket saja, untuk uji (melewati snapshot)}
        {--max-pages= : Batas halaman per project (0 = semua; default CXP_CSAT_MAX_PAGES)}
        {--limit=0 : Batas pesan yang dikirim (0 = semua)}
        {--only-autosend : Hanya workspace dengan settings.csat.autosend = true}
        {--all-workspaces : Abaikan settings.csat.autosend pada run terjadwal}';

    protected $description = 'Kirim CSAT untuk tiket TransCXP yang baru masuk status pilihan workspace.';

    public function handle(
        CsatInvitationService $invitations,
        CsatChannelRouter $router,
        CxpWhatsAppClient $waClient,
        CsatWhatsAppTemplate $waTemplate,
    ): int {
        $client = CxpApiClient::fromConfig();
        $resolver = new CxpTicketResolver($client);

        $send = (bool) $this->option('send');
        $ticketId = trim((string) $this->option('ticket'));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) config('cxp.csat.per_page', self::MAX_PER_PAGE)));
        $maxPagesOption = $this->option('max-pages');
        $maxPages = $maxPagesOption === null || trim((string) $maxPagesOption) === ''
            ? max(0, (int) config('cxp.csat.max_pages', 0))
            : max(0, (int) $maxPagesOption);
        $limit = max(0, (int) $this->option('limit'));

        if ($ticketId !== '' && trim((string) ($this->option('workspace') ?: config('cxp.csat.workspace'))) === '') {
            $this->error('Opsi --ticket wajib disertai --workspace=<kode> atau isi CXP_CSAT_WORKSPACE.');

            return self::FAILURE;
        }

        if (! $client->isConfigured()) {
            $this->error('Kredensial API TransCXP belum lengkap. Isi CXP_API_BASE_URL, CXP_API_EMAIL, dan CXP_API_PASSWORD.');

            return self::FAILURE;
        }

        if ($send && ! CsatMail::isReady()) {
            $this->error('SMTP CSAT belum aktif. Isi SURVEY_EMAIL_ENABLED=true dan MAIL_CSAT_HOST, MAIL_CSAT_PORT, MAIL_CSAT_USERNAME, MAIL_CSAT_PASSWORD, MAIL_CSAT_FROM_ADDRESS sebelum memakai --send.');

            return self::FAILURE;
        }

        $waReady = $waClient->isConfigured();

        if ($send && ! $waReady && $router->hasAnyAccount()) {
            $this->warn('Akun WhatsApp tersedia tetapi CXP_WA_BASE_URL belum lengkap; tiket WhatsApp akan memakai email.');
        }

        // Gate autosend: saklar global hanya mengatur jadwal. Run manual tetap
        // memproses semua workspace supaya backfill dan uji satu tiket tidak
        // tiba-tiba kosong.
        $gateAutosend = (bool) $this->option('only-autosend')
            || ((bool) config('cxp.csat.enabled') && ! (bool) $this->option('all-workspaces'));

        $workspaces = $this->workspaces();
        if ($workspaces === null) {
            return self::FAILURE;
        }

        $targets = [];
        $counts = [
            'project' => 0,
            'baseline' => 0,
            'dibaca' => 0,
            'bukan_close' => 0,
            'tanpa_id' => 0,
            'tiket_tidak_ditemukan' => 0,
            'tanpa_email' => 0,
            'email_tidak_valid' => 0,
            'tanpa_nomor_wa' => 0,
            'tanpa_template' => 0,
            'autosend_off' => 0,
            'csat_nonaktif' => 0,
            'project_gagal' => 0,
            'sudah_ada' => 0,
            'cocok_id_internal' => 0,
            'wa_dikirim' => 0,
            'wa_gagal' => 0,
            'wa_belum_siap' => 0,
            'fallback_email' => 0,
            'dilewati_kanal' => 0,
            'dikirim' => 0,
            'akan_dikirim' => 0,
            'gagal' => 0,
        ];

        foreach ($workspaces as $workspace) {
            // Saklar CSAT per workspace: berlaku untuk run terjadwal maupun manual.
            if (! CsatSettings::isActive($workspace)) {
                $counts['csat_nonaktif']++;
                $this->line('Workspace '.$workspace->code.' dilewati: CSAT dinonaktifkan.');

                continue;
            }

            if ($gateAutosend && ! CsatSettings::autosend($workspace)) {
                $counts['autosend_off']++;
                $this->line('Workspace '.$workspace->code.' dilewati: autosend belum diaktifkan.');

                continue;
            }

            $template = $invitations->defaultTemplate($workspace);

            if ($template === null) {
                $counts['tanpa_template']++;
                $this->warn('Workspace '.$workspace->code.' dilewati: belum punya template CSAT aktif sebagai default.');

                continue;
            }

            $targets[] = [$workspace, $template];
        }

        if ($targets === []) {
            if ($counts['autosend_off'] > 0 || $counts['csat_nonaktif'] > 0) {
                $this->line($counts['csat_nonaktif'] > 0 && $counts['autosend_off'] === 0
                    ? 'Semua workspace yang dipilih menonaktifkan CSAT; tidak ada yang dikirim.'
                    : 'Tidak ada workspace dengan autosend aktif; tidak ada yang dikirim.');

                return self::SUCCESS;
            }

            $this->error('Tidak ada workspace dengan template CSAT aktif sebagai default.');

            return self::FAILURE;
        }

        $this->line('Endpoint  : '.$client->statusPath().' (status per workspace, per_page='.$perPage.')');
        $this->line('Workspace : '.count($targets).' diproses');
        $this->line('Snapshot  : cxp_ticket_seen (run pertama = baseline, tidak mengirim)');
        $this->line('WhatsApp  : '.($waReady ? 'siap (template dipilih per template CSAT / konfigurasi server)' : 'belum siap, memakai email'));
        $this->line('Mode      : '.($send ? 'KIRIM' : 'SIMULASI (tidak menulis database)'));

        if ($gateAutosend) {
            $this->line('Autosend  : hanya workspace dengan settings.csat.autosend = true');
        }

        $this->newLine();

        try {
            $login = $client->login();
        } catch (CxpApiException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $handled = [];
        $stop = false;

        foreach ($targets as [$workspace, $template]) {
            if ($stop) {
                break;
            }

            $counts['project']++;

            try {
                $stop = $this->processWorkspace(
                    $client,
                    $resolver,
                    $invitations,
                    $router,
                    $waClient,
                    $waTemplate,
                    $login['token'],
                    $workspace,
                    $template,
                    $ticketId,
                    $send,
                    $waReady,
                    $perPage,
                    $maxPages,
                    $limit,
                    $counts,
                    $handled,
                );
            } catch (CxpApiException $e) {
                // Error satu project tidak menghentikan project lain. Snapshot
                // project ini tidak ditulis, jadi tiket yang terlewat akan
                // dianggap baru pada run berikutnya.
                $counts['project_gagal']++;
                $this->warn('Project '.$workspace->code.' gagal: '.$e->getMessage());
                Log::warning('cxp.csat-send.project-failed', [
                    'workspace' => $workspace->code,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $this->newLine();
        $this->table(
            ['Hasil', 'Jumlah'],
            [
                ['Project dibaca', $counts['project']],
                ['Tiket sesuai status dibaca', $counts['dibaca']],
                ['Status tidak sesuai pilihan', $counts['bukan_close']],
                ['Tanpa id_ticket', $counts['tanpa_id']],
                ['Baseline (snapshot awal)', $counts['baseline']],
                ['Tiket tidak ditemukan', $counts['tiket_tidak_ditemukan']],
                ['Tanpa email', $counts['tanpa_email']],
                ['Email tidak valid', $counts['email_tidak_valid']],
                ['Tanpa nomor WA', $counts['tanpa_nomor_wa']],
                ['Workspace tanpa template aktif', $counts['tanpa_template']],
                ['Workspace autosend OFF', $counts['autosend_off']],
                ['Workspace CSAT nonaktif', $counts['csat_nonaktif']],
                ['Project gagal diproses', $counts['project_gagal']],
                ['Sudah pernah dibuatkan CSAT', $counts['sudah_ada']],
                ['Cegah dobel lewat ID internal', $counts['cocok_id_internal']],
                [$send ? 'Email diantrekan' : 'Akan diantrekan', $send ? $counts['dikirim'] : $counts['akan_dikirim']],
                ['WhatsApp dikirim', $counts['wa_dikirim']],
                ['WhatsApp gagal', $counts['wa_gagal']],
                ['Fallback ke email', $counts['fallback_email']],
                ['Dilewati menurut kanal', $counts['dilewati_kanal']],
                ['WhatsApp belum siap (nomor/akun/template)', $counts['wa_belum_siap']],
                ['Gagal', $counts['gagal']],
            ],
        );

        if ($handled !== []) {
            $shown = array_slice($handled, 0, 30);
            $this->line('Tiket: '.implode(', ', $shown).(count($handled) > count($shown) ? ', ...' : ''));
        }

        $this->newLine();
        if ($send) {
            $this->info('CSAT dikirim untuk '.($counts['dikirim'] + $counts['wa_dikirim']).' tiket.');
        } else {
            $this->comment('Simulasi selesai. Tidak ada data yang disimpan dan tidak ada pesan yang dikirim.');
            $this->line('Jalankan ulang dengan --send untuk mengirim CSAT.');
        }

        Log::info('cxp.csat-send', [
            'send' => $send,
            'ticket' => $ticketId !== '' ? $ticketId : null,
            'counts' => $counts,
        ]);

        return self::SUCCESS;
    }

    /**
     * Proses satu workspace/project. Mengembalikan true kalau batas --limit
     * tercapai sehingga project berikutnya tidak perlu diproses.
     *
     * @param  array<string, int>  $counts
     * @param  array<int, string>  $handled
     */
    private function processWorkspace(
        CxpApiClient $client,
        CxpTicketResolver $resolver,
        CsatInvitationService $invitations,
        CsatChannelRouter $router,
        CxpWhatsAppClient $waClient,
        CsatWhatsAppTemplate $waTemplate,
        string $token,
        Workspace $workspace,
        Survey $template,
        string $ticketId,
        bool $send,
        bool $waReady,
        int $perPage,
        int $maxPages,
        int $limit,
        array &$counts,
        array &$handled,
    ): bool {
        $project = trim((string) $workspace->code);
        $projectKey = mb_strtolower($project);

        if ($project === '') {
            return false;
        }

        $statuses = CsatSettings::statuses($workspace);
        $this->line('Project '.$project.': status '.implode(', ', $statuses));

        $rows = $this->rowsForStatuses($client, $token, $project, $statuses, $perPage, $maxPages, $counts);

        $hasSnapshot = CxpTicketSeen::query()
            ->where('project_code', $projectKey)
            ->exists();

        if ($ticketId === '') {
            if (! $hasSnapshot) {
                // Baseline: simpan semua tiket Close saat ini, jangan kirim.
                $counts['baseline']++;
                if ($send) {
                    $this->remember($projectKey, array_keys($rows));
                }
                $this->line('Project '.$project.': baseline '.count($rows).' tiket Close (tidak mengirim).');

                return false;
            }

            $seen = CxpTicketSeen::query()
                ->where('project_code', $projectKey)
                ->pluck('ticket_id')
                ->flip();

            $newRows = array_filter(
                $rows,
                fn (array $row, string $id) => ! isset($seen[$id]),
                ARRAY_FILTER_USE_BOTH,
            );
        } else {
            if (! $hasSnapshot && $send) {
                // Uji satu tiket tidak boleh membuat sisa project terlihat
                // "baru" pada run berikutnya. Tetap simpan baseline penuh.
                $this->remember($projectKey, array_keys($rows));
            }

            if (! $hasSnapshot) {
                $counts['baseline']++;
            }

            if (! isset($rows[$ticketId])) {
                $counts['tiket_tidak_ditemukan']++;

                return false;
            }

            $newRows = [$ticketId => $rows[$ticketId]];
        }

        $statusKeys = array_map(static fn (string $status): string => mb_strtolower(trim($status)), $statuses);

        $newRows = array_filter(
            $newRows,
            fn (array $row) => in_array(
                mb_strtolower(trim($this->value($row, ['status_name', 'status_ticket', 'status']))),
                $statusKeys,
                true,
            ),
        );

        $existing = $this->existingTicketIds($workspace->id, array_keys($newRows));

        // SSO/tautan manual bisa menyimpan id internal TransCXP (`id`),
        // sedangkan auto-send memakai `id_ticket`. Undangan yang sudah ada
        // lewat ID internal tetap harus dianggap ada supaya tiket yang sama
        // tidak dibuatkan undangan kedua.
        $internalIds = [];

        foreach ($newRows as $row) {
            $internalId = $this->internalTicketId($row);

            if ($internalId !== '') {
                $internalIds[] = $internalId;
            }
        }

        $existingByInternalId = $this->existingTicketIds($workspace->id, $internalIds, true);
        $toRemember = [];

        foreach ($newRows as $rowTicketId => $row) {
            $rowTicketId = (string) $rowTicketId;
            $internalTicketId = $this->internalTicketId($row);
            $rawEmail = mb_strtolower($this->value($row, ['customer.email', 'email', 'customer_email']));
            $email = $rawEmail;

            if ($email === '') {
                $counts['tanpa_email']++;
            } elseif (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $counts['email_tidak_valid']++;
                // Email tidak valid tidak boleh dipakai untuk fallback.
                $email = '';
            }

            $wa = $this->wa($row);

            if ($wa === '') {
                $counts['tanpa_nomor_wa']++;
            }

            $name = $this->value($row, ['customer.name_customer', 'name_customer', 'customer.name', 'customer_name']);
            $channel = $this->value($row, ['source', 'channel']);

            $route = $router->route($channel, $email, $wa, $workspace);
            $route = $this->applyChannelPreference(
                $router,
                $workspace,
                $route,
                $email,
                $wa,
            );

            if ($route['channel'] === CsatChannelRouter::CHANNEL_WHATSAPP && ! $waReady) {
                $route = $email !== ''
                    ? ['channel' => CsatChannelRouter::CHANNEL_EMAIL, 'reason' => 'fallback_email', 'account' => null, 'number' => '']
                    : ['channel' => CsatChannelRouter::CHANNEL_SKIP, 'reason' => 'wa_not_ready', 'account' => null, 'number' => ''];
                $counts['wa_belum_siap']++;
            }

            if ($route['channel'] === CsatChannelRouter::CHANNEL_SKIP) {
                $counts['dilewati_kanal']++;
                // Kekurangan konfigurasi (akun/template) tidak disimpan ke
                // snapshot supaya bisa dicoba lagi setelah diperbaiki.
                if (! in_array($route['reason'], ['skip_no_account', 'wa_not_ready'], true)) {
                    $toRemember[] = $rowTicketId;
                }

                continue;
            }

            $matchedInternalId = $internalTicketId !== ''
                && isset($existingByInternalId[$internalTicketId]);
            $alreadyExists = isset($existing[$rowTicketId]) || $matchedInternalId;

            // Sumber status tidak mengirim `id` internal, jadi ID internal hanya
            // bisa diketahui lewat pencarian nomor tiket di /api/v2/tickets.
            // Lakukan hanya untuk tiket yang belum punya undangan nomor tiket.
            if (! $alreadyExists && $internalTicketId === '') {
                $internalTicketId = $resolver->internalIdFor($rowTicketId, $token);
            }

            if (! $alreadyExists && $internalTicketId !== '') {
                $matchedInternalId = isset($existingByInternalId[$internalTicketId])
                    || $this->existingTicketIds($workspace->id, [$internalTicketId], true) !== [];

                $alreadyExists = $matchedInternalId;
            }

            if ($alreadyExists) {
                $counts['sudah_ada']++;

                if ($matchedInternalId) {
                    $counts['cocok_id_internal']++;
                }

                $toRemember[] = $rowTicketId;

                continue;
            }

            $handled[] = $project.':'.$rowTicketId;

            if (! $send) {
                $counts['akan_dikirim']++;

                if ($route['channel'] === CsatChannelRouter::CHANNEL_EMAIL && $route['reason'] === 'fallback_email') {
                    $counts['fallback_email']++;
                }

                if ($limit > 0 && $counts['akan_dikirim'] >= $limit) {
                    return true;
                }

                continue;
            }

            $ticket = [
                'ticket_id' => $rowTicketId,
                'ticket_status' => $this->value($row, ['status_name', 'status_ticket', 'status']),
                'channel' => $channel,
            ];
            $customer = ['name' => $name, 'email' => $email, 'wa' => $wa];
            $agent = $this->agent($row);

            if ($route['channel'] === CsatChannelRouter::CHANNEL_WHATSAPP) {
                $outcome = $this->sendWhatsApp(
                    $invitations,
                    $waClient,
                    $waTemplate,
                    $workspace,
                    $ticket,
                    $customer,
                    $template,
                    $route,
                    $counts,
                    $agent,
                );

                if ($outcome === 'remember') {
                    $toRemember[] = $rowTicketId;
                }

                if ($limit > 0 && ($counts['dikirim'] + $counts['wa_dikirim']) >= $limit) {
                    $this->remember($projectKey, $toRemember);

                    return true;
                }

                continue;
            }

            if ($route['reason'] === 'fallback_email') {
                $counts['fallback_email']++;
            }

            try {
                $result = $invitations->send($workspace, $ticket, $customer, $template, $agent);

                if (in_array($result['outcome'], [
                    CsatInvitationService::OUTCOME_CREATED,
                    CsatInvitationService::OUTCOME_QUEUED,
                ], true)) {
                    $counts['dikirim']++;
                } else {
                    $counts['sudah_ada']++;
                }

                $toRemember[] = $rowTicketId;
            } catch (ValidationException $e) {
                // Data yang memang tidak valid tidak perlu dicoba ulang tiap jam.
                $counts['gagal']++;
                $toRemember[] = $rowTicketId;
                $this->warn('Tiket '.$rowTicketId.' dilewati: '.$e->validator->errors()->first());
            } catch (\Throwable $e) {
                // Kegagalan sementara tidak dimasukkan snapshot supaya dicoba
                // lagi pada run berikutnya. Undangan yang sudah ada tetap
                // mencegah duplikat.
                report($e);
                $counts['gagal']++;
                $this->warn('Tiket '.$rowTicketId.' gagal diproses. Detail aman ada di log server.');
            }

            if ($limit > 0 && ($counts['dikirim'] + $counts['wa_dikirim']) >= $limit) {
                $this->remember($projectKey, $toRemember);

                return true;
            }
        }

        if ($send && $toRemember !== []) {
            $this->remember($projectKey, $toRemember);
        }

        return false;
    }

    /**
     * Kirim satu pesan WhatsApp dan catat hasilnya.
     *
     * @param  array{ticket_id: string, ticket_status?: string, channel?: string}  $ticket
     * @param  array{name?: string, email?: string, wa?: string}  $customer
     * @param  array{channel: string, reason: string, account: array<string, mixed>|null, number: string}  $route number di sini = nomor PENERIMA
     * @param  array<string, int>  $counts
     * @param  array{id?: string, name?: string, email?: string}  $agent
     * @return string "remember" bila tiket harus masuk snapshot
     */
    private function sendWhatsApp(
        CsatInvitationService $invitations,
        CxpWhatsAppClient $waClient,
        CsatWhatsAppTemplate $waTemplate,
        Workspace $workspace,
        array $ticket,
        array $customer,
        Survey $template,
        array $route,
        array &$counts,
        array $agent = [],
    ): string {
        $account = $route['account'];
        $senderAuditNumber = is_array($account) ? (string) ($account['number'] ?? '') : '';
        $recipientNumber = $route['number'];

        if (! is_array($account)) {
            $counts['wa_belum_siap']++;

            return 'retry';
        }

        try {
            $templateId = $waTemplate->templateId($workspace, $template);
            if ($templateId === '') {
                $counts['wa_belum_siap']++;
                if ($send) {
                    $outcome = $invitations->send($workspace, $ticket, $customer, $template, $agent);
                    $counts[$outcome === CsatInvitationService::OUTCOME_QUEUED ? 'email_fallback' : 'sudah_ada']++;
                } else {
                    $counts['email_fallback']++;
                }

                return 'remember';
            }

            $prepared = $invitations->prepareWhatsApp(
                $workspace,
                $ticket,
                $customer,
                $template,
                $senderAuditNumber,
                $templateId,
                $agent,
            );

            if (in_array($prepared['outcome'], [
                CsatInvitationService::OUTCOME_COMPLETED,
                CsatInvitationService::OUTCOME_ALREADY_SENT,
                CsatInvitationService::OUTCOME_WHATSAPP_PENDING,
            ], true)) {
                $counts['sudah_ada']++;

                return 'remember';
            }

            $delivery = $prepared['delivery'];
            $invitation = $prepared['invitation'];

            if ($delivery === null) {
                $counts['wa_gagal']++;

                return 'retry';
            }

            $components = $waTemplate->components($invitation, $workspace);

            $result = $waClient->sendTemplate(
                $account,
                $templateId,
                (string) $invitation->recipient_name,
                $recipientNumber,
                $components,
            );

            $invitations->markWhatsAppSent($workspace, $invitation, $delivery, $result['message_id']);
            $counts['wa_dikirim']++;

            return 'remember';
        } catch (CxpApiException $e) {
            $counts['wa_gagal']++;

            if (isset($delivery) && $delivery instanceof WhatsAppDelivery) {
                $invitations->markWhatsAppFailed($delivery, $e->getMessage());
            }

            if ($this->isTransient($e)) {
                $this->warn('WhatsApp tiket '.$ticket['ticket_id'].' gagal sementara: '.$e->getMessage());

                // Tidak dimasukkan snapshot: run berikutnya mencoba lagi.
                return 'retry';
            }

            $this->warn('WhatsApp tiket '.$ticket['ticket_id'].' ditolak: '.$e->getMessage());

            // Penolakan permanen: kalau ada email, kirim lewat email sebagai
            // cadangan supaya customer tetap menerima tautan.
            if (($customer['email'] ?? '') !== '') {
                try {
                    $result = $invitations->send($workspace, $ticket, $customer, $template, $agent);
                    if (in_array($result['outcome'], [
                        CsatInvitationService::OUTCOME_CREATED,
                        CsatInvitationService::OUTCOME_QUEUED,
                    ], true)) {
                        $counts['dikirim']++;
                        $counts['fallback_email']++;
                    }
                } catch (\Throwable $mailError) {
                    report($mailError);
                    $counts['gagal']++;
                }
            }

            return 'remember';
        } catch (ValidationException $e) {
            $counts['gagal']++;
            $this->warn('Tiket '.$ticket['ticket_id'].' dilewati: '.$e->validator->errors()->first());

            return 'remember';
        } catch (\Throwable $e) {
            report($e);
            $counts['wa_gagal']++;
            $this->warn('WhatsApp tiket '.$ticket['ticket_id'].' gagal diproses. Detail aman ada di log server.');

            return 'retry';
        }
    }

    /**
     * Batasi hasil routing kanal berdasarkan pilihan di pengaturan workspace.
     * Source tiket tetap dipakai; pengaturan hanya menentukan kanal yang boleh
     * dipakai workspace tersebut.
     *
     * @param  array{channel: string, reason: string, account: array<string, mixed>|null, number: string}  $route
     * @return array{channel: string, reason: string, account: array<string, mixed>|null, number: string}
     */
    private function applyChannelPreference(
        CsatChannelRouter $router,
        Workspace $workspace,
        array $route,
        string $email,
        string $wa,
    ): array {
        $allowed = CsatSettings::channels($workspace);

        if ($route['channel'] === CsatChannelRouter::CHANNEL_SKIP || in_array($route['channel'], $allowed, true)) {
            return $route;
        }

        $emailRoute = static fn (): array => [
            'channel' => CsatChannelRouter::CHANNEL_EMAIL,
            'reason' => 'fallback_email',
            'account' => null,
            'number' => '',
        ];

        if (in_array('email', $allowed, true) && CsatChannelRouter::isValidEmail($email)) {
            return $emailRoute();
        }

        if (in_array('whatsapp', $allowed, true)) {
            $forced = $router->route('WhatsApp', $email, $wa, $workspace);

            if ($forced['channel'] === CsatChannelRouter::CHANNEL_WHATSAPP) {
                return $forced;
            }
        }

        return [
            'channel' => CsatChannelRouter::CHANNEL_SKIP,
            'reason' => 'channel_not_allowed',
            'account' => null,
            'number' => '',
        ];
    }

    /**
     * Gangguan jaringan/5xx/rate limit boleh dicoba ulang pada run berikutnya.
     */
    private function isTransient(CxpApiException $e): bool
    {
        return $e->reason === 'connection'
            || $e->status === 0
            || $e->status === 429
            || $e->status >= 500;
    }

    /**
     * Baca semua halaman untuk setiap status pilihan workspace pada satu project.
     *
     * Kalau satu halaman gagal, seluruh project dianggap gagal (exception naik
     * ke handle) supaya snapshot tidak terisi dari data yang tidak lengkap.
     *
     * @param  array<int, string>  $statuses
     * @param  array<string, int>  $counts
     * @return array<string, array<string, mixed>>
     */
    private function rowsForStatuses(
        CxpApiClient $client,
        string $token,
        string $project,
        array $statuses,
        int $perPage,
        int $maxPages,
        array &$counts,
    ): array {
        $rows = [];
        $statusKeys = array_map(static fn (string $status): string => mb_strtolower(trim($status)), $statuses);

        foreach ($statuses as $status) {
            $page = 1;
            $lastPage = 1;

            do {
                $response = $client->ticketsByStatus($token, $project, $status, $page, $perPage);
                $lastPage = max($page, $this->lastPage($response, $page));

                foreach ((array) ($response['data'] ?? []) as $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $counts['dibaca']++;
                    $id = trim((string) ($row['id_ticket'] ?? ''));

                    if ($id === '') {
                        $counts['tanpa_id']++;

                        continue;
                    }

                    if (! in_array(
                        mb_strtolower(trim($this->value($row, ['status_name', 'status_ticket', 'status']))),
                        $statusKeys,
                        true,
                    )) {
                        $counts['bukan_close']++;

                        continue;
                    }

                    // Kunci per id_ticket: duplikat antar status/halaman tidak
                    // pernah memicu dua undangan.
                    $rows[$id] = $row;
                }

                $page++;
            } while ($page <= $lastPage && ($maxPages === 0 || $page <= $maxPages));
        }

        return $rows;
    }

    /**
     * Semua workspace non-legacy dengan template CSAT default.
     *
     * Opsi --workspace (atau CXP_CSAT_WORKSPACE) membatasi ke satu kode.
     *
     * @return Collection<int, Workspace>|null
     */
    private function workspaces(): ?Collection
    {
        $code = trim((string) ($this->option('workspace') ?: config('cxp.csat.workspace')));
        $disabled = $this->disabledProjects();

        if (in_array($code, $disabled, true)) {
            $this->error('Workspace dengan kode '.$code.' sudah dinonaktifkan untuk CSAT TransCXP.');

            return null;
        }

        if ($code !== '') {
            $workspace = Workspace::query()
                ->where('is_legacy', false)
                ->whereRaw('lower(code) = ?', [mb_strtolower($code)])
                ->first();

            if ($workspace === null) {
                $this->error('Workspace dengan kode '.$code.' tidak ditemukan.');

                return null;
            }

            return collect([$workspace]);
        }

        return Workspace::query()
            ->where('is_legacy', false)
            ->whereNotNull('code')
            ->where('code', '<>', '')
            ->whereNotNull('default_csat_survey_id')
            ->whereNotIn('code', $disabled)
            ->orderBy('code')
            ->get();
    }

    /**
     * @return array<int, string>
     */
    private function disabledProjects(): array
    {
        return array_values(array_filter(array_map(
            static fn ($code): string => trim((string) $code),
            (array) config('cxp.csat.disabled_projects', []),
        ), static fn (string $code): bool => $code !== ''));
    }

    /**
     * Simpan snapshot tiket tanpa menimpa baris yang sudah ada.
     *
     * @param  array<int, string>  $ticketIds
     */
    private function remember(string $projectKey, array $ticketIds): void
    {
        $ticketIds = array_values(array_unique(array_filter(
            array_map(fn ($id) => trim((string) $id), $ticketIds),
            fn (string $id) => $id !== '',
        )));

        if ($ticketIds === []) {
            return;
        }

        $now = now();
        $rows = array_map(fn (string $id) => [
            'project_code' => $projectKey,
            'ticket_id' => $id,
            'first_seen_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ], $ticketIds);

        foreach (array_chunk($rows, 500) as $chunk) {
            CxpTicketSeen::query()->insertOrIgnore($chunk);
        }
    }

    /**
     * Kumpulkan id_ticket yang sudah selesai diproses di workspace ini.
     *
     * Undangan yang dibuat tetapi belum terkirim (tidak punya sent_at dan
     * tidak punya delivery aktif) sengaja tidak dihitung supaya bisa dicoba
     * ulang setelah gangguan sementara. Delivery berstatus failed juga tidak
     * dihitung: belum ada pesan yang diterima customer.
     *
     * $includeUnsent dipakai untuk ID internal: undangan dari SSO/tautan manual
     * tidak punya sent_at milik TransSurvey, tetapi tetap berarti tiket sudah
     * pernah dibuatkan tautan.
     *
     * @param  array<int, string>  $ticketIds
     * @return array<string, true>
     */
    private function existingTicketIds(int $workspaceId, array $ticketIds, bool $includeUnsent = false): array
    {
        $ticketIds = array_values(array_filter($ticketIds, fn ($id) => trim((string) $id) !== ''));

        if ($ticketIds === []) {
            return [];
        }

        $invitations = Invitation::withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->whereIn('ticket_id', $ticketIds)
            ->whereHas('survey', fn ($query) => $query->withoutGlobalScopes()->where('type', 'csat'))
            ->withExists([
                'deliveries as active_email_exists' => fn ($query) => $query->whereIn('status', ['pending', 'sent']),
                'whatsapp as settled_whatsapp_exists' => fn ($query) => $query->whereIn('status', [
                    WhatsAppDelivery::STATUS_SENT,
                    WhatsAppDelivery::STATUS_DELIVERED,
                    WhatsAppDelivery::STATUS_READ,
                    'replied',
                ]),
            ])
            ->get();

        $existing = [];

        foreach ($invitations as $invitation) {
            if (
                $includeUnsent
                || $invitation->completed_at !== null
                || $invitation->sent_at !== null
                || (bool) $invitation->active_email_exists
                || (bool) $invitation->settled_whatsapp_exists
            ) {
                $existing[(string) $invitation->ticket_id] = true;
            }
        }

        return $existing;
    }

    /**
     * ID internal tiket TransCXP (`id`), kalau dikirim API.
     */
    private function internalTicketId(array $row): string
    {
        return trim((string) ($row['id'] ?? ''));
    }

    /**
     * Nomor halaman terakhir. Endpoint status memakai kunci "pagination";
     * kunci "meta" tetap didukung untuk endpoint lama.
     *
     * @param  array<string, mixed>  $response
     */
    private function lastPage(array $response, int $current): int
    {
        return (int) data_get($response, 'pagination.last_page')
            ?: (int) data_get($response, 'meta.last_page')
            ?: $current;
    }

    /**
     * Ambil nilai pertama yang tidak kosong dari beberapa path.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $paths
     */
    private function value(array $row, array $paths): string
    {
        foreach ($paths as $path) {
            $value = data_get($row, $path);

            if ($value !== null && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return '';
    }

    /**
     * Agent penangani tiket dari baris API.
     *
     * `/api/v2/tickets` memakai objek `agent.id|name|email`, sedangkan
     * `/api/v1/dataTicketByStatus` (sumber autosend) memakai satu kolom teks
     * `agent` berisi email atau identitas agent. Keduanya dibaca di sini.
     *
     * @param  array<string, mixed>  $row
     * @return array{id: string, name: string, email: string}
     */
    private function agent(array $row): array
    {
        $id = $this->value($row, ['agent.id', 'agent_id', 'assignee.id', 'assignee_id']);
        $name = $this->value($row, ['agent.name', 'agent_name', 'assignee.name', 'assignee_name', 'handled_by']);
        $email = mb_strtolower($this->value($row, ['agent.email', 'agent_email', 'assignee.email', 'assignee_email']));

        $scalar = data_get($row, 'agent');

        if (is_string($scalar)) {
            $scalar = trim($scalar);

            if ($scalar !== '') {
                if (filter_var($scalar, FILTER_VALIDATE_EMAIL)) {
                    if ($email === '') {
                        $email = mb_strtolower($scalar);
                    }
                } elseif (ctype_digit($scalar)) {
                    if ($id === '') {
                        $id = $scalar;
                    }
                } elseif ($name === '') {
                    $name = $scalar;
                }
            }
        }

        return ['id' => $id, 'name' => $name, 'email' => $email];
    }

    /**
     * Nomor WA memakai urutan fallback yang sama dengan cxp:inspect.
     *
     * @param  array<string, mixed>  $row
     */
    private function wa(array $row): string
    {
        foreach (['customer.wa', 'customer.phone_no', 'customer.mobile_phone', 'wa', 'phone_no', 'mobile_phone'] as $path) {
            $value = WhatsAppNumber::normalize($this->value($row, [$path]));

            if ($value !== '' && WhatsAppNumber::isValid($value)) {
                return $value;
            }
        }

        return '';
    }
}
