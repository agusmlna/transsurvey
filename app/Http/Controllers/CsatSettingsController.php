<?php

namespace App\Http\Controllers;

use App\Models\{CxpTicketSeen, Workspace};
use App\Services\Csat\CsatSettings;
use App\Services\CurrentWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CsatSettingsController
{
    public function edit()
    {
        $workspace = $this->workspace();
        $settings = CsatSettings::for($workspace);
        $raw = is_array($workspace->settings['csat'] ?? null) ? $workspace->settings['csat'] : [];
        $legacyAutosend = filter_var($raw['autosend'] ?? false, FILTER_VALIDATE_BOOL);

        return view('csat.settings', [
            'workspace' => $workspace,
            'csatEnabled' => CsatSettings::enabled($workspace),
            'expiryUnit' => $settings['expiry_unit'],
            'expiryValue' => $settings['expiry_value'],
            'autosend' => $settings['autosend'],
            // Workspace lama yang sudah autosend=true tetapi belum punya
            // send_mode tetap tampil sebagai auto supaya tidak mati sendiri.
            'sendMode' => $legacyAutosend && $settings['send_mode'] === 'manual'
                ? 'auto'
                : $settings['send_mode'],
            'autoStatuses' => implode(', ', $settings['statuses']),
            'autoChannels' => $settings['channels'],
            'emailOnly' => CsatSettings::isEmailOnly($workspace),
            'disabled' => CsatSettings::isDisabled($workspace),
            'serverAutosend' => (bool) config('cxp.csat.enabled', false),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'expiry_unit' => 'required|in:minutes,hours,days,unlimited',
            'expiry_value' => 'nullable|integer|min:1|max:525600|required_unless:expiry_unit,unlimited',
            'autosend' => 'nullable|boolean',
            'send_mode' => 'nullable|in:manual,auto,both',
            'auto_statuses' => 'nullable|string|max:500',
            'auto_channels' => 'nullable|array',
            'auto_channels.*' => 'nullable|in:email,whatsapp',
        ]);

        $workspace = $this->workspace();
        $settings = $workspace->settings ?? [];
        $current = is_array($settings['csat'] ?? null) ? $settings['csat'] : [];

        $statuses = CsatSettings::statuses($workspace, $current);
        if (array_key_exists('auto_statuses', $data)) {
            $statuses = CsatSettings::statuses($workspace, ['auto_statuses' => $data['auto_statuses']]);
            if ($statuses === CsatSettings::DEFAULT_STATUSES && trim((string) $data['auto_statuses']) === '') {
                throw ValidationException::withMessages([
                    'auto_statuses' => __('Isi minimal satu status tiket, misalnya Close.'),
                ]);
            }
        }

        $channels = CsatSettings::channels($workspace, $current);
        if ($request->has('auto_channels')) {
            $channels = array_values(array_unique(array_filter(
                is_array($data['auto_channels'] ?? null) ? $data['auto_channels'] : [],
                static fn ($value): bool => is_string($value) && $value !== '',
            )));

            if ($channels === []) {
                throw ValidationException::withMessages([
                    'auto_channels' => __('Pilih minimal satu kanal: email atau WhatsApp.'),
                ]);
            }
        }

        if (CsatSettings::isEmailOnly($workspace)) {
            $channels = ['email'];
        }

        // Keep other workspace settings untouched (kunci lain yang mungkin
        // ditambahkan fase berikutnya).
        $settings['csat'] = array_merge($current, [
            'expiry_unit' => $data['expiry_unit'],
            'expiry_value' => $data['expiry_unit'] === 'unlimited' ? null : (int) $data['expiry_value'],
            'autosend' => (bool) ($data['autosend'] ?? false),
            'send_mode' => $data['send_mode'] ?? ($current['send_mode'] ?? 'manual'),
            'auto_statuses' => $statuses,
            'auto_channels' => $channels,
        ]);

        $workspace->settings = $settings;
        $workspace->save();

        return back()->with('success', __('Pengaturan CSAT disimpan.'));
    }

    /**
     * Saklar CSAT untuk workspace yang sedang dipilih. Hanya memengaruhi
     * workspace ini; mematikan seluruh server tetap lewat .env.
     */
    public function toggle(Request $request)
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $workspace = $this->workspace();

        if (CsatSettings::isDisabled($workspace)) {
            throw ValidationException::withMessages([
                'enabled' => __('CSAT dinonaktifkan oleh server untuk workspace ini dan tidak bisa diubah dari sini.'),
            ]);
        }

        $enable = (bool) $data['enabled'];

        if ($enable === CsatSettings::enabled($workspace)) {
            return back();
        }

        $settings = $workspace->settings ?? [];
        $current = is_array($settings['csat'] ?? null) ? $settings['csat'] : [];

        $settings['csat'] = array_merge($current, [
            'enabled' => $enable,
            'enabled_changed_by' => $request->user()?->id,
            'enabled_changed_at' => now()->toIso8601String(),
        ]);

        $workspace->settings = $settings;
        $workspace->save();

        if ($enable) {
            // Tiket yang ditutup selama CSAT mati tidak boleh tiba-tiba
            // dikirimi survei: hapus snapshot supaya run autosend berikutnya
            // menjadi baseline baru (mencatat tanpa mengirim).
            CxpTicketSeen::query()->where('project_code', $workspace->code)->delete();
        }

        Log::info('CSAT workspace '.($enable ? 'diaktifkan' : 'dinonaktifkan'), [
            'workspace' => $workspace->code,
            'user' => $request->user()?->id,
        ]);

        return back()->with('success', $enable
            ? __('CSAT diaktifkan. Hanya tiket yang ditutup mulai sekarang yang akan dikirimi survei otomatis.')
            : __('CSAT dinonaktifkan untuk workspace ini. Pengiriman baru dihentikan.'));
    }

    private function workspace(): Workspace
    {
        return Workspace::findOrFail(app(CurrentWorkspace::class)->filterId());
    }
}
