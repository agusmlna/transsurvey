<?php

namespace Tests\Feature;

use App\Services\Cxp\CxpTicketResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, Http};
use Tests\TestCase;

/**
 * Resolver memindai per jendela tanggal, jadi tiket yang beberapa hari lalu
 * (di luar halaman terbaru) tetap ketemu.
 */
class CxpTicketResolverWindowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cxp.api.base_url' => 'https://cxp.test',
            'cxp.api.email' => 'api@cxp.test',
            'cxp.api.password' => 'secret',
        ]);

        Cache::flush();
    }

    public function test_ticket_nine_days_old_is_found_in_a_later_window(): void
    {
        $requests = [];

        Http::fake(function ($request) use (&$requests) {
            if (str_contains($request->url(), '/api/v1/login-user')) {
                return Http::response(['userInfo' => ['token' => 'token-1']], 200);
            }

            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $requests[] = $query;

            $start = $query['start_date'] ?? '';
            $nineDaysAgo = now()->subDays(9)->toDateString();

            // Hanya jendela yang mencakup 9 hari lalu berisi tiketnya.
            $covers = $start !== '' && $start <= $nineDaysAgo && ($query['end_date'] ?? '') >= $nineDaysAgo;

            return Http::response([
                'statusCode' => 200,
                'message' => 'ok',
                'data' => $covers
                    ? [['id' => 1357634, 'id_ticket' => '001165', 'customer' => ['email' => 'agus@example.test']]]
                    : [['id' => 1111111, 'id_ticket' => '000001']],
                'meta' => ['current_page' => 1, 'last_page' => 1],
            ], 200);
        });

        $number = CxpTicketResolver::fromConfig()
            ->ticketNumberForInternalId('1357634', 'agus@example.test');

        $this->assertSame('001165', $number);
        $this->assertCount(2, $requests, 'jendela 0-2 hari kosong, jendela 3-13 hari ketemu');
        $this->assertArrayHasKey('start_date', $requests[0]);
    }

    public function test_unknown_internal_id_is_cached_as_miss(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/api/v1/login-user')) {
                return Http::response(['userInfo' => ['token' => 'token-1']], 200);
            }

            return Http::response([
                'statusCode' => 200,
                'message' => 'ok',
                'data' => [['id' => 1111111, 'id_ticket' => '000001']],
                'meta' => ['current_page' => 1, 'last_page' => 1],
            ], 200);
        });

        $resolver = CxpTicketResolver::fromConfig();

        $this->assertSame('', $resolver->ticketNumberForInternalId('1357634'));
        $this->assertTrue(Cache::get('cxp:ticket-number:1357634:miss'));
    }
}
