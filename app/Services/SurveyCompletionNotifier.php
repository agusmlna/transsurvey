<?php

namespace App\Services;

use App\Jobs\SendSurveyCompletionEmail;
use App\Models\{AdminSurveyNotification, SurveyResponse, User};
use Illuminate\Support\Facades\{DB, Log};

class SurveyCompletionNotifier
{
    /**
     * CSAT completion notification is internal to the response workspace.
     * Superadmin is deliberately excluded (legacy satisfaction survey is unaffected).
     */
    public const CSAT_NOTIFICATION_ROLES = ['operation'];

    /**
     * Effective CSAT roles: configured roles intersected with the allowed set.
     * Keeping this shared prevents a queued notification from being delivered
     * to a role that is no longer allowed at send time.
     *
     * @return array<int, string>
     */
    public static function csatNotificationRoles(): array
    {
        $configured = (array) config('survey.csat_notification_roles', self::CSAT_NOTIFICATION_ROLES);

        return array_values(array_intersect($configured, self::CSAT_NOTIFICATION_ROLES));
    }

    // Called inside the response transaction: rollback also removes these records.
    public function record(SurveyResponse $response): void
    {
        $invitation = $response->invitation;
        if ($invitation->is_demo || $response->survey->is_demo || $response->client->is_demo) {
            return;
        }

        $isCsat = ($response->survey->type ?? 'client') === 'csat';

        // Notifikasi respons CSAT dimatikan (hemat biaya). Survei client lama tidak terpengaruh.
        if ($isCsat && ! config('survey.csat_completion_notification')) {
            return;
        }

        // Survei client lama tetap hanya memberi tahu admin data lama.
        if (! $isCsat && $response->workspace_id !== app(CurrentWorkspace::class)->legacyId()) {
            return;
        }

        $recipients = $isCsat ? $this->csatRecipients($response) : $this->recipients();
        $ids = [];
        foreach ($recipients as $email => $userId) {
            $notification = AdminSurveyNotification::firstOrCreate([
                'survey_response_id' => $response->id,
                'recipient_email' => $email,
            ], ['user_id' => $userId]);
            if ($notification->wasRecentlyCreated) {
                $ids[] = $notification->id;
            }
        }

        DB::afterCommit(function () use ($ids) {
            foreach ($ids as $id) {
                $this->dispatch($id);
            }
        });
    }

    /**
     * Penerima notifikasi CSAT: hanya operation pada workspace respons.
     * Superadmin dan admin legacy tidak pernah menerima notifikasi CSAT.
     *
     * @return array<string, int> [email => user id]
     */
    public function csatRecipients(SurveyResponse $response): array
    {
        $roles = self::csatNotificationRoles();
        $recipients = [];

        if (in_array('operation', $roles, true)) {
            $operations = User::query()
                ->where('role', 'operation')
                ->whereHas('workspaces', fn ($query) => $query->where('workspaces.id', $response->workspace_id))
                ->get();

            foreach ($operations as $user) {
                if (filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
                    $recipients[$user->email] = $user->id;
                }
            }
        }

        return $recipients;
    }

    /**
     * Configured addresses (no user account needed) or, when none are configured, every admin.
     * Returns [email => user id or null].
     */
    public function recipients(): array
    {
        $configured = config('survey.completion_recipients', []);
        if ($configured !== []) {
            return array_fill_keys($configured, null);
        }
        $recipients = [];
        foreach (User::where('role', 'admin')->get() as $admin) {
            if (filter_var($admin->email, FILTER_VALIDATE_EMAIL)) {
                $recipients[$admin->email] = $admin->id;
            }
        }
        return $recipients;
    }

    public function dispatch(int $id): bool
    {
        if (! config('survey.email_enabled') || config('mail.default') !== 'smtp') {
            return false;
        }
        // A recoverable queue problem must not turn a saved response into a failed submission.
        try {
            $claimed = AdminSurveyNotification::whereKey($id)
                ->whereIn('status', ['pending', 'failed'])
                ->where(fn ($q) => $q->whereNull('queued_at')->orWhere('queued_at', '<=', now()->subMinutes(10)))
                ->update(['status' => 'pending', 'queued_at' => now()]);
            if (! $claimed) {
                return false;
            }
            // Explicit database connection keeps SMTP outside the public HTTP request,
            // even if a local .env accidentally uses QUEUE_CONNECTION=sync.
            SendSurveyCompletionEmail::dispatch($id)->onConnection('database');
            return true;
        } catch (\Throwable $exception) {
            AdminSurveyNotification::whereKey($id)->where('status', 'pending')->update(['queued_at' => null]);
            Log::warning('Notifikasi survei belum masuk antrean; jalankan surveys:retry-admin-notifications.', [
                'notification_id' => $id, 'exception_type' => get_class($exception),
            ]);
            return false;
        }
    }
}
