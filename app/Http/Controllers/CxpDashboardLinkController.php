<?php

namespace App\Http\Controllers;

use App\Exceptions\CxpSsoException;
use App\Services\Cxp\{CxpAccountProvisioner, CxpClaimNormalizer, CxpLaunchCodeStore};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/cxp/dashboard-links
 *
 * Server-to-server: TransCXP meminta tautan SSO langsung ke halaman dashboard
 * (atau reports / responses) TransSurvey untuk satu project. Workspace dipilih
 * dari id project TransCXP (id_project), yang sama dengan kode workspace.
 *
 * Alurnya sama dengan /api/cxp/launch-sessions: balasan berisi kode sekali pakai
 * dan URL /cxp/launch?code=<kode>. Browser dibuka ke URL itu, lalu user otomatis
 * login dan mendarat di halaman yang diminta. Tanpa data tiket.
 */
class CxpDashboardLinkController
{
    /** page => nama route tujuan */
    private const PAGES = [
        'dashboard' => 'dashboard',
        'reports' => 'reports.index',
        'responses' => 'responses.index',
    ];

    public function __invoke(
        Request $request,
        CxpClaimNormalizer $normalizer,
        CxpAccountProvisioner $provisioner,
        CxpLaunchCodeStore $codes,
    ) {
        $expected = (string) config('cxp.launch_api_key', '');
        if ($expected === '') {
            return response()->json([
                'message' => __('Konfigurasi API peluncuran belum lengkap.'),
                'reason' => 'api_not_configured',
            ], 500);
        }

        $provided = $request->bearerToken() ?: $request->header('X-CXP-Key');
        if (! is_string($provided) || $provided === '' || ! hash_equals($expected, $provided)) {
            Log::warning('CXP dashboard link rejected', [
                'reason' => 'bad_api_key',
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'message' => __('API key tidak valid.'),
                'reason' => 'bad_api_key',
            ], 401);
        }

        $page = mb_strtolower(trim((string) $request->input('page', 'dashboard')));
        if ($page === '') {
            $page = 'dashboard';
        }
        if (! array_key_exists($page, self::PAGES)) {
            return response()->json([
                'message' => __('Halaman tidak dikenal. Pilih: dashboard, reports, atau responses.'),
                'reason' => 'invalid_page',
            ], 422);
        }

        $input = $request->all();

        // id_project TransCXP = kode workspace. Terima beberapa nama field supaya
        // TransCXP tidak perlu mengubah bentuk datanya.
        $project = $input['project'] ?? null;
        $projectCode = '';
        if (is_array($project)) {
            $projectCode = $project['code'] ?? $project['id'] ?? $project['id_project'] ?? '';
        } elseif (is_scalar($project)) {
            $projectCode = $project;
        }
        if ($projectCode === '' || $projectCode === null) {
            $projectCode = $input['id_project'] ?? $input['project_id'] ?? $input['project_code'] ?? '';
        }
        if (! is_scalar($projectCode) || trim((string) $projectCode) === '') {
            return response()->json([
                'message' => __('Id project wajib diisi.'),
                'reason' => 'missing_project',
            ], 422);
        }

        $input['project'] = array_merge(is_array($project) ? $project : [], ['code' => trim((string) $projectCode)]);
        // Tautan dashboard tidak membawa tiket; abaikan kalau TransCXP ikut mengirimnya.
        unset($input['ticket'], $input['customer']);

        try {
            $payload = $normalizer->normalize($input);
            $provisioner->validate($payload);
        } catch (CxpSsoException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'reason' => $e->reason,
            ], $e->status >= 500 ? 500 : 422);
        }

        $issued = $codes->issue($payload, true, self::PAGES[$page]);

        return response()->json([
            'code' => $issued['code'],
            'url' => route('cxp.launch', ['code' => $issued['code']]),
            'expires_in' => $issued['ttl'],
            'page' => $page,
            'project' => mb_strtolower(trim((string) $projectCode)),
        ], 201)->header('Cache-Control', 'no-store');
    }
}
