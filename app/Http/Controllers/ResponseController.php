<?php

namespace App\Http\Controllers;

use App\Services\DataTableService;

use App\Models\{SurveyResponse, Client, Survey};
use App\Services\Cxp\CxpLaunchContext;
use App\Services\ReportService;
use Illuminate\Http\Request;

class ResponseController
{
    public function index(Request $r, ReportService $reports, DataTableService $tables)
    {
        $reports->validateFilters($r);
        if ($r->boolean('_table')) return $tables->respond($r, $reports->responses($r)->latest('submitted_at'), 'responses');

        // Dua tab: CSAT (undangan + hasilnya digabung) dan survei client lama.
        // Tanpa parameter type: buka tab CSAT bila workspace sudah punya template CSAT, selain itu survei client.
        $tab = in_array($r->input('type'), ['csat', 'client'], true)
            ? (string) $r->input('type')
            : (Survey::where('type', 'csat')->exists() ? 'csat' : 'client');

        return view('responses.index', [
            'tab' => $tab,
            'responses' => $tab === 'client'
                ? $reports->responses($r)->latest('submitted_at')->paginate(20)->withQueryString()
                : null,
            'csatInvitations' => $tab === 'csat'
                ? $reports->csatInvitations($r)->latest()->paginate(20, ['*'], 'csat_page')->withQueryString()
                : null,
            'csatStatus' => (string) $r->input('csat_status', 'all'),
            'clients' => Client::orderBy('name')->get(),
            'surveys' => Survey::where('type', $tab)->latest()->get(),
        ]);
    }
    public function show(Request $request, SurveyResponse $response)
    {
        $response->load(['answers', 'client', 'survey', 'followUp', 'invitation']);

        return view('responses.show', [
            'response' => $response,
            'agent' => $this->agent($request, $response),
        ]);
    }

    /**
     * Tampilkan agent TransCXP hanya bila konteks SSO masih cocok dengan
     * tiket pada hasil ini. Konteks workspace/tiket lain tidak boleh bocor
     * lewat halaman hasil.
     *
     * @return array<string, string>|null
     */
    private function agent(Request $request, SurveyResponse $response): ?array
    {
        $invitation = $response->invitation;
        $stored = [
            'id' => trim((string) ($invitation?->agent_id ?? '')),
            'name' => trim((string) ($invitation?->agent_name ?? '')),
            'email' => mb_strtolower(trim((string) ($invitation?->agent_email ?? ''))),
        ];

        if ($stored['id'] !== '' || $stored['name'] !== '' || $stored['email'] !== '') {
            return $stored;
        }

        // Undangan lama belum punya kolom agent. Untuk itu, data dari sesi SSO
        // tetap dipakai selama workspace dan tiketnya cocok.
        $context = CxpLaunchContext::get($request->session());
        $ticketId = trim((string) ($invitation?->ticket_id ?? ''));

        if (! is_array($context)
            || $ticketId === ''
            || (int) data_get($context, 'workspace_id', 0) !== (int) $response->workspace_id
            || trim((string) data_get($context, 'ticket.id', '')) !== $ticketId
            || ! is_array(data_get($context, 'ticket.agent'))) {
            return null;
        }

        $agent = data_get($context, 'ticket.agent');

        return [
            'id' => (string) ($agent['id'] ?? ''),
            'name' => (string) ($agent['name'] ?? ''),
            'email' => (string) ($agent['email'] ?? ''),
        ];
    }
}
