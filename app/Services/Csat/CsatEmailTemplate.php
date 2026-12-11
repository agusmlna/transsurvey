<?php

namespace App\Services\Csat;

use App\Models\Invitation;
use App\Models\Survey;

/**
 * Subjek dan isi email CSAT per template.
 *
 * Kolom kosong berarti memakai konten default (email bawaan yang memakai
 * tombol dan tabel). Wording kustom disimpan sebagai teks biasa dan dirender
 * dengan variabel otomatis seperti {customer_name} dan {survey_url}.
 */
final class CsatEmailTemplate
{
    public const DEFAULT_SUBJECT = 'Survei Kepuasan – Tiket {ticket_id} / Satisfaction Survey – Ticket {ticket_id}';

    public function defaultSubject(): string
    {
        return self::DEFAULT_SUBJECT;
    }

    public function defaultBody(): string
    {
        return <<<'TEXT'
Dear {customer_name},

Thank you for contacting us. We would like to hear about your experience with the handling of ticket {ticket_id}.
Please open the survey link below to share your rating. It only takes about a minute.

Survey link: {survey_url}
Link valid until: {expires_at_en}

This link is unique to you. Please do not share it with others. If you have already submitted the survey, no further action is required.

Best regards,
Customer Care Team

---

Yth. {customer_name},

Terima kasih telah menghubungi kami. Kami ingin mengetahui pengalaman Bapak/Ibu atas penanganan tiket {ticket_id}.
Silakan buka tautan survei di bawah ini untuk memberikan penilaian. Pengisian hanya membutuhkan waktu sekitar satu menit.

Link survei: {survey_url}
Tautan berlaku sampai: {expires_at}

Tautan ini khusus untuk Bapak/Ibu. Mohon tidak membagikannya kepada pihak lain. Jika survei sudah diisi, tidak diperlukan tindakan lebih lanjut.

Hormat kami,
Tim Customer Care
TEXT;
    }

    public function subjectTemplate(?Survey $template): string
    {
        $subject = $this->normaliseSubject($template?->csat_email_subject);

        return $subject !== '' ? $subject : $this->defaultSubject();
    }

    public function bodyTemplate(?Survey $template): ?string
    {
        $body = $this->normaliseBody($template?->csat_email_body);

        return $body !== '' ? $body : null;
    }

    public function subjectFor(Invitation $invitation): string
    {
        return $this->render($this->subjectTemplate($invitation->survey), $invitation);
    }

    /**
     * Null berarti email memakai tampilan default (dengan tombol).
     */
    public function bodyFor(Invitation $invitation): ?string
    {
        $body = $this->bodyTemplate($invitation->survey);

        return $body === null ? null : $this->render($body, $invitation);
    }

    /**
     * Teks plain untuk kanal chat/API. Selalu mengembalikan string (default
     * plain text bila template tidak punya body custom).
     */
    public function plainBodyFor(Invitation $invitation): string
    {
        $body = $this->bodyTemplate($invitation->survey) ?? $this->defaultBody();

        return $this->render($body, $invitation);
    }

    /**
     * Versi HTML dari teks wording: aman (di-escape), URL menjadi tautan, dan
     * setiap baris baru menjadi <br> supaya jarak antarparagraf tidak hilang
     * di email client yang mengabaikan baris baru pada HTML.
     */
    public function toHtml(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $escaped = e($text);
        $linked = preg_replace_callback(
            '/https?:\/\/[^\s<]+/i',
            fn ($m) => '<a href="'.e($m[0]).'" style="color:#c8102e;word-break:break-all">'.e($m[0]).'</a>',
            $escaped
        );

        return str_replace("\n", '', nl2br($linked ?? $escaped, false));
    }

    /**
     * HTML siap pakai untuk kanal email (TransCXP/API).
     */
    public function htmlBodyFor(Invitation $invitation): string
    {
        return '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.7">'
            .$this->toHtml($this->plainBodyFor($invitation))
            .'</div>';
    }

    public function render(string $text, Invitation $invitation): string
    {
        $replacements = [];

        foreach ($this->values($invitation) as $key => $value) {
            $replacements['{'.$key.'}'] = (string) $value;
        }

        return strtr($text, $replacements);
    }

    public function normaliseSubject(?string $subject): string
    {
        return trim(str_replace(["\r\n", "\r"], ' ', (string) $subject));
    }

    public function normaliseBody(?string $body): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", (string) $body));
    }

    /**
     * Daftar variabel yang ditampilkan di editor.
     *
     * @return array<string, array{label: string, description: string}>
     */
    public function variables(): array
    {
        return [
            'customer_name' => [
                'label' => __('Nama customer'),
                'description' => __('Nama penerima. Otomatis menjadi "Bapak/Ibu" bila nama kosong.'),
            ],
            'ticket_id' => [
                'label' => __('Nomor tiket'),
                'description' => __('Nomor tiket dari TransCXP.'),
            ],
            'survey_url' => [
                'label' => __('Tautan survei'),
                'description' => __('Tautan unik yang otomatis dibuat untuk tiket ini.'),
            ],
            'expires_at' => [
                'label' => __('Masa berlaku (Indonesia)'),
                'description' => __('Tanggal dan jam kedaluwarsa dalam format Indonesia.'),
            ],
            'expires_at_en' => [
                'label' => __('Masa berlaku (Inggris)'),
                'description' => __('Tanggal dan jam kedaluwarsa dalam format Inggris.'),
            ],
            'ticket_status' => [
                'label' => __('Status tiket'),
                'description' => __('Status tiket saat CSAT dibuat.'),
            ],
            'channel' => [
                'label' => __('Kanal tiket'),
                'description' => __('Kanal asal tiket, misalnya WhatsApp atau Email.'),
            ],
            'agent_name' => [
                'label' => __('Nama agent'),
                'description' => __('Nama agent penangani tiket, bila tersedia.'),
            ],
            'agent_email' => [
                'label' => __('Email agent'),
                'description' => __('Email agent penangani tiket, bila tersedia.'),
            ],
            'project_name' => [
                'label' => __('Nama project'),
                'description' => __('Nama workspace/project TransCXP.'),
            ],
            'survey_title' => [
                'label' => __('Judul template'),
                'description' => __('Judul template CSAT ini.'),
            ],
            'app_name' => [
                'label' => __('Nama aplikasi'),
                'description' => __('Nama aplikasi dari konfigurasi server.'),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function values(Invitation $invitation): array
    {
        $survey = $invitation->survey;
        $workspace = $invitation->workspace;
        $expires = $invitation->expires_at?->copy()->timezone('Asia/Jakarta');

        $expiresId = $expires
            ? $expires->copy()->locale('id')->translatedFormat('j F Y, H:i').' WIB'
            : __('Tanpa batas waktu');

        $expiresEn = $expires
            ? $expires->copy()->locale('en')->translatedFormat('j F Y, H:i').' WIB'
            : __('No time limit');

        $customerName = trim((string) ($invitation->recipient_name ?: $invitation->client?->name ?: ''));

        return [
            'customer_name' => $customerName !== '' ? $customerName : __('Bapak/Ibu'),
            'ticket_id' => (string) ($invitation->ticket_id ?: '-'),
            'survey_url' => $invitation->surveyUrl(),
            'expires_at' => $expiresId,
            'expires_at_en' => $expiresEn,
            'ticket_status' => (string) ($invitation->ticket_status ?: '-'),
            'channel' => (string) ($invitation->channel ?: '-'),
            'agent_name' => (string) ($invitation->agent_name ?: '-'),
            'agent_email' => (string) ($invitation->agent_email ?: '-'),
            'project_name' => (string) ($workspace?->name ?: $survey?->workspace?->name ?: ''),
            'survey_title' => (string) ($survey?->title ?: ''),
            'app_name' => (string) config('app.name', 'TransSurvey'),
        ];
    }
}
