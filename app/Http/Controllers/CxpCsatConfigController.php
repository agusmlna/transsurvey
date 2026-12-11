<?php

namespace App\Http\Controllers;

use App\Models\Workspace;
use App\Services\Csat\CsatSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * GET /api/cxp/csat-config?project=<kode>
 *
 * Server-to-server: TransCXP membaca konfigurasi CSAT per project/workspace.
 * Dipakai agar TransCXP tahu apakah tombol kirim CSAT manual boleh dipakai.
 */
class CxpCsatConfigController
{
    public function __invoke(Request $request)
    {
        $expected = (string) config('cxp.launch_api_key', '');
        if ($expected === '') {
            return response()->json([
                'message' => __('Konfigurasi API peluncuran belum lengkap.'),
            ], 500);
        }

        $provided = $request->bearerToken() ?: $request->header('X-CXP-Key');
        if (! is_string($provided) || $provided === '' || ! hash_equals($expected, $provided)) {
            Log::warning('CXP CSAT config rejected', [
                'reason' => 'bad_api_key',
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'message' => __('API key tidak valid.'),
                'reason' => 'bad_api_key',
            ], 401);
        }

        $project = trim((string) ($request->query('project')
            ?? $request->query('project_code')
            ?? $request->input('project.code')
            ?? $request->input('project_code')
            ?? ''));

        if ($project === '') {
            return response()->json([
                'message' => __('Kode project wajib diisi.'),
                'reason' => 'missing_project',
            ], 422);
        }

        $workspace = Workspace::query()
            ->where('is_legacy', false)
            ->whereRaw('lower(code) = ?', [mb_strtolower($project)])
            ->first();

        if ($workspace === null) {
            return response()->json([
                'message' => __('Project TransCXP belum terdaftar di TransSurvey.'),
                'reason' => 'workspace_not_found',
            ], 404);
        }

        $settings = CsatSettings::for($workspace);
        $mode = $settings['send_mode'];

        return response()->json([
            'project' => $workspace->code,
            'workspace_name' => $workspace->name,
            'send_mode' => $mode,
            // Yang dibutuhkan TransCXP: boleh kirim manual dari tombol/tiket?
            'manual_enabled' => in_array($mode, ['manual', 'both'], true),
            'autosend_enabled' => CsatSettings::autosend($workspace),
            'auto_statuses' => $settings['statuses'],
            'auto_channels' => $settings['channels'],
        ])->header('Cache-Control', 'no-store');
    }
}
