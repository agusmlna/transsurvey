<?php

namespace App\Services\Cxp;

use App\Exceptions\CxpSsoException;
use App\Models\{User, Workspace};
use App\Services\Csat\WhatsAppNumber;
use Illuminate\Support\Facades\DB;

/**
 * Membuat/mencocokkan workspace dan akun operation dari klaim token TransCXP.
 *
 * Aturan keamanan:
 * - akun SSO selalu dicocokkan lewat external_id, bukan email;
 * - akun yang sudah ada dengan role admin/superadmin tidak pernah ditautkan;
 * - workspace_id tidak pernah diambil dari input request.
 */
class CxpAccountProvisioner
{
    public function provision(array $payload, bool $requireTicketEmail = true): CxpLaunchResult
    {
        $identity = $this->identity($payload, $requireTicketEmail);

        return DB::transaction(function () use ($identity): CxpLaunchResult {
            $source = (string) config('cxp.external_source', 'transcxp');
            $user = User::query()
                ->where('external_source', $source)
                ->where('external_id', $identity['external_id'])
                ->first();

            if ($user !== null) {
                if ($user->role !== 'operation') {
                    throw CxpSsoException::forbidden(
                        'account_not_operation',
                        __('Akun SSO ini bukan akun operation.')
                    );
                }
            } else {
                // Jangan pernah menautkan akun yang sudah ada berdasarkan email.
                if (User::query()->where('email', $identity['email'])->exists()) {
                    throw CxpSsoException::conflict(
                        'email_conflict',
                        __('Email :email sudah dipakai akun lain. Hubungi administrator TransSurvey.', ['email' => $identity['email']])
                    );
                }
            }

            $workspace = Workspace::firstOrCreate(
                ['code' => $identity['project_code']],
                ['name' => $identity['project_name']]
            );

            if ($workspace->is_legacy) {
                throw CxpSsoException::conflict(
                    'reserved_workspace',
                    __('Kode project TransCXP tidak dapat memakai workspace data lama.')
                );
            }

            if ($user === null) {
                $user = User::create([
                    'name' => $identity['name'],
                    'email' => $identity['email'],
                    'password' => \Illuminate\Support\Str::random(64),
                    'role' => 'operation',
                    'external_source' => $source,
                    'external_id' => $identity['external_id'],
                ]);
            }

            $user->workspaces()->syncWithoutDetaching([$workspace->id]);

            $context = [
                'user' => [
                    'external_id' => $identity['external_id'],
                    'name' => $identity['name'],
                    'email' => $identity['email'],
                ],
                'project' => [
                    'code' => $identity['project_code'],
                    'name' => $identity['project_name'],
                ],
            ];

            // Token login saja tidak memuat tiket; halaman Kirim CSAT akan
            // mengambil data tiket lewat API pada Fase 4.
            if ($identity['ticket_id'] !== '' || $identity['customer_email'] !== '') {
                $context['ticket'] = [
                    'id' => $identity['ticket_id'],
                    'status' => $identity['ticket_status'],
                    'channel' => $identity['channel'],
                ];

                // Agent penangani dari TransCXP ditampilkan di halaman Kirim
                // CSAT dan detail hasil. Datanya opsional dan tidak mengubah
                // aturan identitas tiket/customer.
                if ($identity['agent_id'] !== '' || $identity['agent_name'] !== '' || $identity['agent_email'] !== '') {
                    $context['ticket']['agent'] = [
                        'id' => $identity['agent_id'],
                        'name' => $identity['agent_name'],
                        'email' => $identity['agent_email'],
                    ];
                }

                $context['customer'] = [
                    'id' => $identity['customer_id'],
                    'name' => $identity['customer_name'],
                    'email' => $identity['customer_email'],
                    'wa' => $identity['customer_wa'],
                ];
            }

            return new CxpLaunchResult($user->fresh(), $workspace->fresh(), $context);
        });
    }

    /**
     * Validasi klaim tanpa menyentuh database. Dipakai endpoint launch session
     * supaya payload yang tidak valid ditolak sebelum kode dibuat.
     */
    public function validate(array $payload): void
    {
        $this->identity($payload);
    }

    /**
     * Validasi klaim dan kembalikan bentuk internalnya.
     *
     * Dipakai endpoint launch session dan endpoint tautan CSAT supaya aturan
     * validasi payload TransCXP hanya ada di satu tempat.
     *
     * $requireTicketEmail = false dipakai endpoint tautan CSAT: tiket yang
     * hanya punya nomor WA (banyak tiket TransCXP) tetap boleh membuat
     * tautan, karena TransCXP yang mengirim tautannya sendiri. Jalur email
     * dan SSO tetap mewajibkan email.
     */
    public function identity(array $payload, bool $requireTicketEmail = true): array
    {
        $externalId = $this->claim($payload, 'user.id', 191, true);
        $email = mb_strtolower($this->claim($payload, 'user.email', 255, true));
        $name = $this->claim($payload, 'user.name', 255) ?: $email;

        $projectCode = mb_strtolower($this->claim($payload, 'project.code', 100, true));
        $projectName = $this->claim($payload, 'project.name', 255) ?: $projectCode;

        // TransCXP punya dua identitas tiket: `id` (internal) dan `id_ticket`
        // (nomor tiket yang tampil). Auto-send memakai id_ticket, jadi jalur
        // SSO/tautan manual harus memprioritaskan id_ticket supaya undangan
        // untuk tiket yang sama tidak dibuat dua kali.
        $ticketId = $this->firstClaim($payload, [
            'ticket.id_ticket',
            'ticket.ticket_number',
            'ticket.number',
            'ticket.id',
        ], 100);
        $ticketStatus = $this->claim($payload, 'ticket.status', 100);
        $channel = $this->claim($payload, 'ticket.channel', 100);
        if ($channel === '') {
            // Cadangan: di database TransCXP kanal tiket disimpan di kolom `source`
            // (mis. "Livechat"). Hanya dibaca bila ticket.channel kosong, jadi
            // integrasi yang sudah mengirim ticket.channel tidak berubah perilaku.
            $channel = $this->optionalClaim($payload, 'ticket.source', 100);
        }

        $customerId = $this->claim($payload, 'customer.id', 191);
        $customerEmail = mb_strtolower($this->claim($payload, 'customer.email', 255));
        $customerName = $this->claim($payload, 'customer.name', 255) ?: $customerEmail;
        $customerWa = $this->whatsapp($payload);
        $agent = $this->agent($payload);

        // Identitas customer: email, nomor WA, atau minimal nama. Name-only
        // diterima khusus untuk tautan manual; jalur email tetap butuh email.
        $hasCustomerIdentity = $customerEmail !== ''
            || $customerWa !== ''
            || $customerName !== '';

        // Token boleh hanya berisi identitas login (user + project). Data tiket
        // menyusul lewat API pada Fase 4. Tapi kalau salah satu dikirim, keduanya
        // harus lengkap supaya tiket dan customer tidak tertukar.
        if ($ticketId === '' && ! $hasCustomerIdentity) {
            // Login saja.
        } elseif ($ticketId === '') {
            throw CxpSsoException::invalid(
                'invalid_claim',
                __('Data pada token SSO tidak lengkap.'),
                ['claim' => 'ticket.id']
            );
        } elseif ($requireTicketEmail ? $customerEmail === '' : ! $hasCustomerIdentity) {
            throw CxpSsoException::invalid(
                'invalid_claim',
                __('Data pada token SSO tidak lengkap.'),
                ['claim' => 'customer.email']
            );
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw CxpSsoException::invalid('invalid_claim', __('Data pengguna pada token SSO tidak valid.'), ['claim' => 'user.email']);
        }
        if ($customerEmail !== '' && ! filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
            throw CxpSsoException::invalid('invalid_claim', __('Data customer pada token SSO tidak valid.'), ['claim' => 'customer.email']);
        }

        return [
            'external_id' => $externalId,
            'email' => $email,
            'name' => $name,
            'project_code' => $projectCode,
            'project_name' => $projectName,
            'ticket_id' => $ticketId,
            'ticket_status' => $ticketStatus,
            'channel' => $channel,
            'customer_id' => $customerId,
            'customer_email' => $customerEmail,
            'customer_name' => $customerName,
            'customer_wa' => $customerWa,
            'agent_id' => $agent['id'],
            'agent_name' => $agent['name'],
            'agent_email' => $agent['email'],
        ];
    }

    /**
     * Agent penangani tiket dari TransCXP. Bentuk utama adalah
     * `ticket.agent.id|name|email`; bentuk datar `ticket.agent_*` juga
     * diterima karena beberapa sumber data memakai nama itu.
     *
     * @return array{id: string, name: string, email: string}
     */
    private function agent(array $payload): array
    {
        $email = mb_strtolower($this->firstClaim($payload, ['ticket.agent.email', 'ticket.agent_email'], 255));

        if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw CxpSsoException::invalid(
                'invalid_claim',
                __('Data agent pada tiket tidak valid.'),
                ['claim' => 'ticket.agent.email']
            );
        }

        return [
            'id' => $this->firstClaim($payload, ['ticket.agent.id', 'ticket.agent_id'], 191),
            'name' => $this->firstClaim($payload, ['ticket.agent.name', 'ticket.agent_name'], 255),
            'email' => $email,
        ];
    }

    /**
     * @param  array<int, string>  $paths
     */
    private function firstClaim(array $payload, array $paths, int $max): string
    {
        foreach ($paths as $path) {
            $value = $this->claim($payload, $path, $max);

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * Seperti claim(), tetapi nilai yang tidak valid diabaikan (dianggap kosong)
     * alih-alih menolak request. Dipakai untuk field cadangan agar payload lama
     * yang kebetulan membawa field tersebut dalam format lain tidak ikut gagal.
     */
    private function optionalClaim(array $payload, string $path, int $max): string
    {
        try {
            return $this->claim($payload, $path, $max);
        } catch (CxpSsoException) {
            return '';
        }
    }

    /**
     * Nomor WhatsApp dinormalisasi ke format 62... supaya siap dipakai
     * broadcast. Beberapa nama field diterima karena sumber datanya bisa
     * berbeda-beda.
     */
    private function whatsapp(array $payload): string
    {
        foreach (['customer.wa', 'customer.whatsapp', 'customer.phone', 'customer.mobile_phone', 'customer.phone_no'] as $path) {
            $raw = $this->claim($payload, $path, 30);

            if ($raw === '') {
                continue;
            }

            $normalized = WhatsAppNumber::normalize($raw);

            if ($normalized === '' || ! WhatsAppNumber::isValid($normalized)) {
                throw CxpSsoException::invalid(
                    'invalid_claim',
                    __('Nomor WhatsApp customer tidak valid.'),
                    ['claim' => $path]
                );
            }

            return $normalized;
        }

        return '';
    }

    private function claim(array $payload, string $path, int $max, bool $required = false): string
    {
        $value = data_get($payload, $path);

        if ($value === null) {
            if ($required) {
                throw CxpSsoException::invalid('invalid_claim', __('Data pada token SSO tidak lengkap.'), ['claim' => $path]);
            }

            return '';
        }
        if (! is_scalar($value)) {
            throw CxpSsoException::invalid('invalid_claim', __('Data pada token SSO tidak valid.'), ['claim' => $path]);
        }

        $value = trim((string) $value);
        if ($required && $value === '') {
            throw CxpSsoException::invalid('invalid_claim', __('Data pada token SSO tidak lengkap.'), ['claim' => $path]);
        }
        if (mb_strlen($value) > $max || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw CxpSsoException::invalid('invalid_claim', __('Data pada token SSO tidak valid.'), ['claim' => $path]);
        }

        return $value;
    }
}
