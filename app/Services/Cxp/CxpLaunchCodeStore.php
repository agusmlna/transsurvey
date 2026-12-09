<?php

namespace App\Services\Cxp;

use Illuminate\Support\Facades\Cache;

/**
 * Kode peluncuran sekali pakai untuk alur tanpa JWT.
 *
 * TransCXP mengirim payload lewat API server-to-server, lalu browser hanya
 * membawa kode acak ini di URL. Kode disimpan sebentar di cache dan diambil
 * sekali; tidak ada email customer yang beredar di query string.
 */
class CxpLaunchCodeStore
{
    /**
     * @return array{code: string, ttl: int}
     */
    public function issue(array $payload, bool $requireTicketEmail = true): array
    {
        $code = bin2hex(random_bytes(32));
        $ttl = max(30, (int) config('cxp.launch_code_ttl', 120));

        Cache::put($this->key($code), [
            'payload' => $payload,
            'require_ticket_email' => $requireTicketEmail,
        ], $ttl);

        return ['code' => $code, 'ttl' => $ttl];
    }

    /**
     * @return array{payload: array<string, mixed>, require_ticket_email: bool}|null
     */
    public function pull(string $code): ?array
    {
        $code = trim($code);
        if ($code === '' || strlen($code) > 128) {
            return null;
        }

        $stored = Cache::pull($this->key($code));

        if (! is_array($stored)) {
            return null;
        }

        // Kompatibilitas dengan kode yang terbit sebelum envelope ini dipakai:
        // anggap payload lama sebagai alur yang mewajibkan email customer.
        if (! array_key_exists('payload', $stored)) {
            return ['payload' => $stored, 'require_ticket_email' => true];
        }

        return [
            'payload' => is_array($stored['payload'] ?? null) ? $stored['payload'] : [],
            'require_ticket_email' => (bool) ($stored['require_ticket_email'] ?? true),
        ];
    }

    private function key(string $code): string
    {
        // Simpan berdasarkan hash supaya kode mentah tidak muncul di cache key.
        return 'cxp:launch-code:'.hash('sha256', $code);
    }
}
