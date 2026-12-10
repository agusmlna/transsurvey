<?php

namespace App\Services\Cxp;

use App\Exceptions\CxpApiException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Penghubung dua identitas tiket TransCXP.
 *
 * TransCXP punya dua identitas tiket:
 * - `id`        : ID internal database, mis. 1379210;
 * - `id_ticket` : nomor tiket yang tampil, mis. 001210.
 *
 * Auto-send selalu memakai `id_ticket`, sedangkan tombol CSAT di TransCXP
 * hanya mengirim `ticket.id` (ID internal). Tanpa penerjemahan, tiket yang
 * sama bisa punya dua undangan CSAT (lihat UAT 10 Des 2026).
 *
 * Endpoint /api/v2/tickets mendukung filter `id_ticket`, tetapi tidak
 * mendukung filter `id`. Jadi:
 * - nomor -> ID internal : satu request, deterministik;
 * - ID internal -> nomor : pindai halaman terbaru (dibatasi) lalu cache.
 *
 * Kalau pemetaan gagal, pemanggil memakai nilai asli. Jangan pernah
 * menebak nomor tiket dari data customer.
 */
class CxpTicketResolver
{
    public function __construct(private readonly CxpApiClient $client) {}

    public static function fromConfig(): self
    {
        return new self(CxpApiClient::fromConfig());
    }

    /**
     * Apakah nilai ini berbentuk ID internal (angka panjang tanpa nol depan)?
     *
     * Nomor tiket TransCXP berformat 00xxxx (6 digit, nol di depan), jadi
     * tidak ikut dipindai. Kalau format nomor berubah, pemindaian tetap
     * aman karena hasilnya dicek ulang dengan email customer.
     */
    public function looksLikeInternalId(string $value): bool
    {
        return (bool) preg_match('/^[1-9][0-9]{6,}$/', trim($value));
    }

    /**
     * Terjemahkan nomor tiket menjadi ID internal lewat filter `id_ticket`.
     *
     * @param  string|null  $token  Token login yang sudah ada (dipakai command
     *                             supaya tidak login berulang).
     */
    public function internalIdFor(string $ticketNumber, ?string $token = null): string
    {
        $ticketNumber = trim($ticketNumber);

        if ($ticketNumber === '' || ! $this->client->isConfigured()) {
            return '';
        }

        $token ??= $this->login();

        if ($token === '') {
            return '';
        }

        try {
            $response = $this->client->ticketsQuery($token, [
                'id_ticket' => $ticketNumber,
                'page' => 1,
            ]);
        } catch (CxpApiException $e) {
            Log::warning('CXP ticket resolver: gagal membaca tiket', [
                'ticket' => $ticketNumber,
                'message' => $e->getMessage(),
            ]);

            return '';
        }

        foreach ((array) ($response['data'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }

            if (trim((string) ($row['id_ticket'] ?? '')) !== $ticketNumber) {
                continue;
            }

            $internalId = trim((string) ($row['id'] ?? ''));

            if ($internalId !== '') {
                return $internalId;
            }
        }

        return '';
    }

    /**
     * Terjemahkan ID internal menjadi nomor tiket.
     *
     * Pemindaian dibatasi `CXP_CSAT_RESOLVE_MAX_PAGES` halaman (default 10 =
     * 200 tiket terbaru). Tombol CSAT biasanya dipakai untuk tiket yang baru
     * ditutup, jadi tiket ada di halaman awal. Hasil dipetakan 1 hari; hasil
     * "tidak ketemu" disimpan 10 menit agar tidak memindai berulang.
     *
     * @param  string  $expectedEmail  Email customer dari payload; dipakai
     *                                 untuk menolak kecocokan ID yang kebetulan
     *                                 sama dengan nomor tiket lain.
     */
    public function ticketNumberForInternalId(
        string $internalId,
        string $expectedEmail = '',
        ?int $maxPages = null,
    ): string {
        $internalId = trim($internalId);

        if ($internalId === '' || ! $this->looksLikeInternalId($internalId) || ! $this->client->isConfigured()) {
            return '';
        }

        $cacheKey = 'cxp:ticket-number:'.$internalId;

        $cached = Cache::get($cacheKey);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        if (Cache::get($cacheKey.':miss') === true) {
            return '';
        }

        $maxPages = $maxPages ?? max(1, (int) config('cxp.csat.resolve_max_pages', 10));
        $expectedEmail = mb_strtolower(trim($expectedEmail));
        $token = $this->login();

        if ($token === '') {
            return '';
        }

        try {
            for ($page = 1; $page <= $maxPages; $page++) {
                $response = $this->client->ticketsQuery($token, [
                    'page' => $page,
                ]);

                $rows = (array) ($response['data'] ?? []);

                foreach ($rows as $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    if (trim((string) ($row['id'] ?? '')) !== $internalId) {
                        continue;
                    }

                    $number = trim((string) ($row['id_ticket'] ?? ''));

                    if ($number === '' || $number === $internalId) {
                        continue;
                    }

                    // Tolak kecocokan yang jelas berasal dari tiket lain. Kalau
                    // baris tidak memuat email (tiket WhatsApp), ID persis
                    // sudah cukup kuat.
                    $rowEmail = mb_strtolower(trim((string) (
                        data_get($row, 'customer.email')
                        ?: data_get($row, 'email')
                        ?: ''
                    )));

                    if ($expectedEmail !== '' && $rowEmail !== '' && $rowEmail !== $expectedEmail) {
                        continue;
                    }

                    Cache::put($cacheKey, $number, now()->addDay());

                    return $number;
                }

                $lastPage = max(1, (int) data_get($response, 'meta.last_page', $page));

                if ($rows === [] || $page >= $lastPage) {
                    break;
                }
            }
        } catch (CxpApiException $e) {
            Log::warning('CXP ticket resolver: gagal memindai tiket', [
                'internal_id' => $internalId,
                'message' => $e->getMessage(),
            ]);

            return '';
        }

        Cache::put($cacheKey.':miss', true, now()->addMinutes(10));

        Log::warning('CXP ticket resolver: ID internal tidak ditemukan', [
            'internal_id' => $internalId,
            'pages' => $maxPages,
        ]);

        return '';
    }

    private function login(): string
    {
        try {
            return (string) ($this->client->login()['token'] ?? '');
        } catch (CxpApiException $e) {
            Log::warning('CXP ticket resolver: login gagal', [
                'message' => $e->getMessage(),
            ]);

            return '';
        }
    }
}
