<?php

namespace App\Http\Controllers;

use App\Exceptions\CxpSsoException;
use App\Services\Cxp\{CxpAccountProvisioner, CxpLaunchCodeStore, CxpLaunchContext, CxpTokenVerifier};
use App\Services\CurrentWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, Log, Route};
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /cxp/launch?token=<JWT>, ?sso=<JWT>, atau ?code=<kode sekali pakai>
 *
 * Login otomatis dari tombol TransCXP. Endpoint ini tidak memakai middleware
 * workspace: workspace baru ditentukan setelah token/kode diverifikasi.
 */
class CxpLaunchController
{
    public function __invoke(
        Request $request,
        CxpTokenVerifier $verifier,
        CxpAccountProvisioner $provisioner,
        CxpLaunchCodeStore $codes,
    ): Response {
        // TransCXP gaya CakrawalaHub mengirim token di parameter "sso".
        $token = $request->query('token');
        if (! is_string($token) || trim($token) === '') {
            $token = $request->query('sso');
        }

        $code = $request->query('code');

        try {
            $requireTicketEmail = true;
            $storedRedirect = null;

            // Alur tanpa JWT: kode sekali pakai dari POST /api/cxp/launch-sessions.
            if (is_string($code) && trim($code) !== '') {
                $stored = $codes->pull($code);
                if ($stored === null) {
                    throw CxpSsoException::invalid(
                        'invalid_launch_code',
                        __('Kode peluncuran tidak valid atau sudah kedaluwarsa.')
                    );
                }

                $payload = $stored['payload'];
                // Tautan hasil CSAT juga berlaku untuk tiket tanpa email
                // (mis. tiket WhatsApp), sama seperti saat tautan dibuat.
                $requireTicketEmail = $stored['require_ticket_email'];
                $storedRedirect = $stored['redirect'];
            } else {
                if (! is_string($token) || trim($token) === '' || strlen($token) > 8192) {
                    throw CxpSsoException::invalid('missing_token', __('Token SSO tidak ditemukan.'));
                }

                $payload = $verifier->verify(trim($token));
            }

            $result = $provisioner->provision($payload, $requireTicketEmail);

            if (Auth::check()) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            Auth::login($result->user);
            $request->session()->regenerate();
            $request->session()->put(CurrentWorkspace::SESSION_KEY, $result->workspace->id);
            CxpLaunchContext::put($request->session(), $result);

            [$redirect, $parameters] = $this->redirectTarget($request, $result, $storedRedirect);

            return redirect()
                ->route($redirect, $parameters)
                ->with('success', __('Login berhasil melalui TransCXP.'));
        } catch (CxpSsoException $e) {
            Log::warning('CXP SSO rejected', [
                'reason' => $e->reason,
                'context' => $e->context,
                'ip' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ]);

            return response()->view('cxp.error', ['message' => $e->getMessage()], $e->status);
        } catch (\Throwable $e) {
            report($e);

            return response()->view('cxp.error', [
                'message' => __('Terjadi kesalahan saat membuka TransSurvey. Silakan coba lagi atau hubungi administrator.'),
            ], 500);
        }
    }

    /**
     * Tentukan tujuan setelah SSO.
     *
     * TransCXP boleh meminta redirect tertentu lewat ?redirect=<nama route>,
     * tetapi hanya nama yang ada di allowlist config cxp.sso_redirect_allowlist.
     * Parameter tambahan juga dibatasi supaya query string tidak bisa dipakai
     * untuk membuka route di luar workspace yang sedang aktif.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function redirectTarget(Request $request, $result, ?string $storedRedirect = null): array
    {
        $allowlist = (array) config('cxp.sso_redirect_allowlist', []);

        // Tujuan yang dikunci server saat kode terbit (mis. API dashboard-links) lebih utama
        // daripada ?redirect= di URL, dan tetap harus lolos allowlist.
        if ($storedRedirect !== null && array_key_exists($storedRedirect, $allowlist) && Route::has($storedRedirect)) {
            return [$storedRedirect, []];
        }

        $requested = trim((string) $request->query('redirect', ''));

        if ($requested !== '' && array_key_exists($requested, $allowlist) && Route::has($requested)) {
            $parameters = [];

            foreach ((array) $allowlist[$requested] as $key) {
                $value = trim((string) $request->query((string) $key, ''));
                if ($value !== '') {
                    $parameters[(string) $key] = $value;
                }
            }

            $complete = $requested !== 'responses.show'
                || (isset($parameters['response']) && ctype_digit($parameters['response']));

            if ($complete) {
                return [$requested, $parameters];
            }
        }

        $default = (string) config('cxp.redirect_route', 'dashboard');

        // Tiket yang dibuka dari TransCXP langsung mengarah ke halaman Kirim CSAT.
        if (data_get($result->context, 'ticket.id') && data_get($result->context, 'customer.email')) {
            $default = 'csat.send.index';
        }

        return [Route::has($default) ? $default : 'dashboard', []];
    }
}
