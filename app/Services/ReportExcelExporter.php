<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\{Coordinate, DataType};
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\{Alignment, Border, Fill};
use PhpOffice\PhpSpreadsheet\Worksheet\{PageSetup, Worksheet};
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ReportExcelExporter
{
    public function write(array $data, string $path): void
    {
        $book = $this->workbook($data);
        try {
            (new Xlsx($book))->save($path);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function workbook(array $data): Spreadsheet
    {
        $book = new Spreadsheet();
        $book->getProperties()->setCreator('TransSurvey')->setTitle(__('Laporan kepuasan klien'));
        $summary = $book->getActiveSheet()->setTitle(__('Ringkasan'));
        $this->base($summary, [30, 30, 24, 12, 12, 12, 12, 12, 14]);
        $this->heading($summary, __('Laporan kepuasan klien'), 9);
        $row = $this->metadata($summary, $data, 9);
        $summary->mergeCells("A$row:I$row");
        $this->text($summary, "A$row", $data['summaryText']);
        $summary->getStyle("A$row")->getAlignment()->setWrapText(true);
        $summary->getRowDimension($row)->setRowHeight(max(44, 16 * ceil(mb_strlen($data['summaryText']) / 100)));
        $row += 2;
        $this->header($summary, $row++, [__('Indikator'), __('Nilai'), __('Keterangan'), '', '', '', '', '', '']);
        foreach ([
            [__('Total respons'), $data['responses']->count(), __('Respons pada periode yang dipilih'), '0'],
            [__('Survei terkirim'), $data['sent'], __('Undangan yang emailnya sudah dikirim ke PIC'), '0'],
            [__('Belum diisi'), $data['pending'], __('Survei terkirim yang belum diisi PIC'), '0'],
            [__('Undangan pada periode'), $data['invCount'], __('Berdasarkan tanggal pembuatan undangan'), '0'],
            [__('Undangan selesai'), $data['complete'], __('Dari undangan pada periode yang dipilih'), '0'],
            ['Response rate', $data['invCount'] ? $data['rate'] / 100 : null, __('Undangan selesai / undangan pada periode'), '0.0%'],
            [__('Skor rata-rata'), $data['average'], __('Rata-rata skor respons, skala 1-5'), '0.00'],
            [__('Persentase skor'), $data['average'] === null ? null : $data['average'] / 5, __('Skor rata-rata / 5'), '0.0%'],
        ] as [$label, $value, $note, $format]) {
            $this->text($summary, "A$row", $label);
            $this->number($summary, "B$row", $value, $format);
            $summary->mergeCells("C$row:I$row");
            $this->text($summary, "C$row", $note);
            $this->stripe($summary, $row++, 9);
        }
        $row += 2;
        $this->header($summary, $row++, [__('Klien'), __('PIC'), __('Proyek'), __('Terkirim'), __('Sudah isi'), __('Belum isi'), __('Respons'), __('Skor / 5'), __('Persentase')]);
        foreach ($data['clientRows'] as $client) {
            $this->text($summary, "A$row", $client['name']);
            $this->text($summary, "B$row", $client['pic']);
            $this->text($summary, "C$row", $client['project']);
            $this->number($summary, "D$row", $client['sent'], '0');
            $this->number($summary, "E$row", $client['completed'], '0');
            $this->number($summary, "F$row", $client['pending'], '0');
            $this->number($summary, "G$row", $client['responses'], '0');
            $this->number($summary, "H$row", $client['score'], '0.00');
            $this->number($summary, "I$row", $client['percentage'], '0.0%');
            $summary->getRowDimension($row)->setRowHeight(max(32, 15 * ceil(max(mb_strlen($client['name']), mb_strlen($client['pic']), mb_strlen($client['project'])) / 25)));
            $this->stripe($summary, $row++, 9);
        }
        if ($data['clientRows']->isEmpty()) {
            $this->text($summary, 'A'.$row++, __('Belum ada respons.'));
        }
        $row += 2;
        $this->header($summary, $row++, [__('Kategori'), __('Skor / 5'), __('Persentase'), '', '', '', '', '', '']);
        foreach ($data['categories'] as $name => $score) {
            $this->text($summary, "A$row", $name);
            $this->number($summary, "B$row", $score, '0.00');
            $this->number($summary, "C$row", $score / 5, '0.0%');
            $summary->getRowDimension($row)->setRowHeight(max(30, 15 * ceil(mb_strlen($name) / 27)));
            $this->stripe($summary, $row++, 9);
        }
        if ($data['categories']->isEmpty()) {
            $this->text($summary, 'A'.$row++, __('Belum ada jawaban rating.'));
        }
        $row += 2;
        $summary->mergeCells("A$row:I$row");
        $this->text($summary, "A$row", __('Skor keseluruhan = rata-rata skor respons. Skor kategori = rata-rata jawaban rating dalam kategori. Teks dan pilihan ganda tidak dihitung. Tanggal respons dan tanggal pembuatan undangan dapat berbeda.'));
        $summary->getRowDimension($row)->setRowHeight(48);
        // $summary->freezePane('A15');
        $summary->getPageSetup()->setPrintArea("A1:I$row");

        $detail = $book->createSheet()->setTitle(__('Detail Jawaban'));
        $this->base($detail, [14, 27, 24, 24, 30, 23, 14, 16, 25, 18, 58, 42, 58]);
        $this->heading($detail, __('Detail jawaban survei'), 13);
        $row = $this->metadata($detail, $data, 13);
        $detail->mergeCells("A$row:M$row");
        $this->text($detail, "A$row", __('Satu baris mewakili satu jawaban. ID respons yang sama berarti jawaban berasal dari satu pengisian survei. Tanggal menggunakan WIB.'));
        $detail->getRowDimension($row)->setRowHeight(28);
        $row += 2;
        $headerRow = $row;
        $this->header($detail, $row++, [__('ID Respons'), __('Klien'), __('PIC'), __('Proyek'), __('Kuesioner'), __('Tanggal respons (WIB)'), __('Skor respons'), __('Persentase skor'), __('Kategori'), __('Jenis pertanyaan'), __('Pertanyaan'), __('Jawaban'), __('Komentar')]);
        foreach ($data['responses'] as $response) {
            // Responses without answers remain represented; do not silently lose them.
            $answers = $response->answers->isEmpty() ? [null] : $response->answers;
            foreach ($answers as $answer) {
                $cells = [
                    'A' => (string) $response->id, 'B' => $response->client?->name,
                    'C' => $response->invitation?->recipient_name ?: $response->client?->contact,
                    'D' => $response->client?->project, 'E' => $response->survey?->title,
                    'I' => $answer?->category, 'J' => ['rating' => __('Skala 1-5'), 'choice' => __('Pilihan ganda'), 'text' => __('Teks')][$answer?->type] ?? ($answer?->type ?? ''), 'K' => $answer?->question_text,
                    'L' => $answer?->value, 'M' => $answer?->comment,
                ];
                foreach ($cells as $column => $value) {
                    // All user content is explicitly text: =, +, -, @ never become formulas.
                    $this->text($detail, "$column$row", $value);
                }
                if ($response->submitted_at !== null) {
                    $date = $response->submitted_at->copy()->timezone('Asia/Jakarta');
                    $this->number($detail, "F$row", Date::PHPToExcel($date), 'dd/mm/yyyy hh:mm');
                }
                $this->number($detail, "G$row", $response->score, '0.00');
                $this->number($detail, "H$row", $response->score === null ? null : $response->score / 5, '0.0%');
                if ($answer?->type === 'rating' && in_array((string) $answer->value, ['1','2','3','4','5'], true)) {
                    $this->number($detail, "L$row", (int) $answer->value, '0');
                }
                $length = max(mb_strlen((string) $answer?->question_text), mb_strlen((string) $answer?->value), mb_strlen((string) $answer?->comment));
                $detail->getRowDimension($row)->setRowHeight(min(409, max(34, 15 * ceil($length / 38))));
                $this->stripe($detail, $row++, 13);
            }
        }
        $detail->setAutoFilter("A$headerRow:M".max($headerRow, $row - 1));
        // $detail->freezePane('C'.($headerRow + 1));
        if ($row === $headerRow + 1) {
            $detail->mergeCells("A$row:M$row");
            $this->text($detail, "A$row", __('Belum ada respons yang sesuai dengan filter laporan ini.'));
        }
        $detail->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($headerRow, $headerRow);
        $detail->getPageSetup()->setPrintArea("A1:M$row");

        $csat = $book->createSheet()->setTitle(__('Status CSAT'));
        $this->base($csat, [18, 26, 22, 26, 22, 30, 14, 16, 58, 20, 20]);
        $this->heading($csat, __('Status pengisian CSAT'), 11);
        $row = $this->metadata($csat, $data, 11);
        $csat->mergeCells("A$row:K$row");
        $this->text($csat, "A$row", __('Satu baris mewakili satu undangan CSAT. Sudah diisi berarti customer telah mengirim jawaban; belum diisi berarti tautan sudah dikirim tetapi belum dijawab.'));
        $row += 2;
        $headerRow = $row;
        $this->header($csat, $row++, [__('Tiket'), __('Klien'), __('PIC'), __('Agent'), __('Proyek'), __('Template'), __('Kanal'), __('Status'), __('Tautan'), __('Waktu kirim (WIB)'), __('Waktu isi (WIB)')]);
        foreach ($data['csatInvitations'] as $invitation) {
            $statusLabels = [
                'completed' => __('Sudah diisi'),
                'pending' => __('Belum diisi'),
                'draft' => __('Belum dikirim'),
            ];
            $status = $invitation->csatStatus();
            $cells = [
                'A' => $invitation->ticket_id, 'B' => $invitation->client?->name,
                'C' => $invitation->recipient_name ?: $invitation->client?->contact,
                'D' => trim((string) ($invitation->agent_name ?: ($invitation->agent_email ?: ($invitation->agent_id ?: '')))),
                'E' => $invitation->client?->project, 'F' => $invitation->survey?->title,
                'G' => $invitation->csatChannel() === 'whatsapp' ? __('WhatsApp') : __('Email'),
                'H' => $statusLabels[$status] ?? $status, 'I' => $invitation->surveyUrl(),
                'J' => $invitation->sent_at?->copy()->timezone('Asia/Jakarta')->format('d/m/Y H:i'),
                'K' => $invitation->completed_at?->copy()->timezone('Asia/Jakarta')->format('d/m/Y H:i'),
            ];
            foreach ($cells as $column => $value) {
                $this->text($csat, "$column$row", $value);
            }
            $this->stripe($csat, $row++, 11);
        }
        $csat->setAutoFilter("A$headerRow:K".max($headerRow, $row - 1));
        if ($row === $headerRow + 1) {
            $csat->mergeCells("A$row:K$row");
            $this->text($csat, "A$row", __('Belum ada undangan CSAT yang sesuai dengan filter laporan ini.'));
        }
        $csat->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($headerRow, $headerRow);
        $csat->getPageSetup()->setPrintArea("A1:K$row");

        $book->setActiveSheetIndex(0);
        return $book;
    }

    private function base(Worksheet $sheet, array $widths): void
    {
        $sheet->setShowGridlines(false);
        $sheet->getParent()->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
        $sheet->getDefaultRowDimension()->setRowHeight(25);
        foreach ($widths as $i => $width) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth($width);
        }
        $sheet->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4)->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getHeaderFooter()->setOddFooter('&LTransSurvey&R'.__('Halaman').' &P / &N');
    }

    private function heading(Worksheet $sheet, string $title, int $columns): void
    {
        $end = Coordinate::stringFromColumnIndex($columns);
        $sheet->mergeCells("A1:{$end}1");
        $this->text($sheet, 'A1', 'TRANSSURVEY');
        $sheet->getStyle("A1:{$end}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFB80F35');
        $sheet->getStyle('A1')->getFont()->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFFFFFFF'))->setBold(true)->setSize(12);
        $sheet->getRowDimension(1)->setRowHeight(30);
        $sheet->mergeCells("A3:{$end}3");
        $this->text($sheet, 'A3', $title);
        $sheet->getStyle('A3')->getFont()->setBold(true)->setSize(20);
        $sheet->getRowDimension(3)->setRowHeight(35);
    }

    private function metadata(Worksheet $sheet, array $data, int $columns): int
    {
        $end = Coordinate::stringFromColumnIndex($columns);
        $row = 5;
        foreach ($data['reportFilters'] + [__('Dibuat (WIB)') => $data['generatedAt']->format('d/m/Y H:i')] as $label => $value) {
            $this->text($sheet, "A$row", $label);
            $sheet->mergeCells("B$row:$end$row");
            $this->text($sheet, "B$row", $value);
            $sheet->getStyle("B$row")->getAlignment()->setWrapText(true);
            $sheet->getRowDimension($row)->setRowHeight(max(25, 15 * ceil(mb_strlen((string) $value) / ($columns === 9 ? 100 : 150))));
            $row++;
        }
        return $row + 1;
    }

    private function text(Worksheet $sheet, string $cell, mixed $value): void
    {
        $sheet->setCellValueExplicit($cell, (string) ($value ?? ''), DataType::TYPE_STRING);
        $sheet->getStyle($cell)->getAlignment()->setIndent(1);
    }

    private function number(Worksheet $sheet, string $cell, mixed $value, string $format): void
    {
        if ($value === null) {
            $this->text($sheet, $cell, '-');
            return;
        }
        $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_NUMERIC);
        $sheet->getStyle($cell)->getNumberFormat()->setFormatCode($format);
        $sheet->getStyle($cell)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT)->setIndent(1);
    }

    private function header(Worksheet $sheet, int $row, array $labels): void
    {
        foreach ($labels as $i => $label) {
            $this->text($sheet, Coordinate::stringFromColumnIndex($i + 1).$row, $label);
        }
        $end = Coordinate::stringFromColumnIndex(count($labels));
        $style = $sheet->getStyle("A$row:$end$row");
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF253247');
        $style->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $style->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension($row)->setRowHeight(34);
    }

    private function stripe(Worksheet $sheet, int $row, int $columns): void
    {
        $end = Coordinate::stringFromColumnIndex($columns);
        $style = $sheet->getStyle("A$row:$end$row");
        $style->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $style->getBorders()->getBottom()->setBorderStyle(Border::BORDER_HAIR)->getColor()->setARGB('FFE2E8F0');
        if ($row % 2 === 0) {
            $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFF5F7FA');
        }
    }
}
