<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LaporanSpreadsheet
{
    public const MIME_XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /**
     * @param  Collection<int, Category>  $categories
     */
    public static function pos(Collection $categories, int $totalPagu, int $totalBudgetPos, int $totalRealisasi): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Laporan Pos');

        self::writeHeader($sheet, ['No', 'Pos Kegiatan', 'Pagu (Rp)', 'Realisasi (Rp)', 'Sisa (Rp)', '%']);

        $row = 2;

        foreach ($categories as $i => $category) {
            $sheet->setCellValueExplicit("A{$row}", $i + 1, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit("B{$row}", $category->nama, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("C{$row}", (int) $category->budget, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit("D{$row}", (int) $category->terpakai_saat_ini, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit("E{$row}", (int) $category->sisa_saat_ini, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit(
                "F{$row}",
                $category->budget > 0 ? $category->terpakai_saat_ini / $category->budget : 0,
                DataType::TYPE_NUMERIC,
            );
            $row++;
        }

        $lastDataRow = max(1, $row - 1);

        $totalPosRow = $row;
        $sheet->fromArray(['', 'TOTAL POS', $totalBudgetPos, $totalRealisasi, $totalBudgetPos - $totalRealisasi, null], null, "A{$totalPosRow}");
        $sheet->getStyle("A{$totalPosRow}:F{$totalPosRow}")->getFont()->setBold(true);

        $totalPaguRow = $totalPosRow + 1;
        $sheet->fromArray(['', 'TOTAL PAGU KANTOR', $totalPagu, null, null, null], null, "A{$totalPaguRow}");
        $sheet->getStyle("A{$totalPaguRow}:F{$totalPaguRow}")->getFont()->setBold(true);

        self::styleTable($sheet, "A1:F{$totalPaguRow}");
        $sheet->getStyle("C2:E{$totalPaguRow}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("F2:F{$lastDataRow}")->getNumberFormat()->setFormatCode('0.00%');
        self::setWidths($sheet, ['A' => 6, 'B' => 38, 'C' => 18, 'D' => 18, 'E' => 18, 'F' => 10]);
        $sheet->freezePane('A2');

        if ($lastDataRow > 1) {
            $sheet->setAutoFilter("A1:F{$lastDataRow}");
        }

        return $spreadsheet;
    }

    /**
     * @param  Collection<int, Transaction>  $transactions
     */
    public static function transaksi(Collection $transactions, bool $withStatus = false): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Laporan Transaksi');

        $headers = ['No', 'Tanggal', 'Sumber Dana', 'Pos Kegiatan', 'Uraian', 'Penerima', 'Nominal (Rp)'];

        if ($withStatus) {
            $headers[] = 'Status';
        }

        self::writeHeader($sheet, $headers);

        $lastColumn = $withStatus ? 'H' : 'G';
        $row = 2;

        foreach ($transactions as $i => $transaction) {
            $sheet->setCellValueExplicit("A{$row}", $i + 1, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit("B{$row}", $transaction->tanggal->format('d/m/Y'), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("C{$row}", $transaction->budgetStage->nama_tahap ?? 'Non-GU', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("D{$row}", $transaction->category->nama ?? 'Umum', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("E{$row}", (string) $transaction->keterangan, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("F{$row}", (string) $transaction->penerima, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("G{$row}", (int) $transaction->nominal, DataType::TYPE_NUMERIC);

            if ($withStatus) {
                $status = match ($transaction->status) {
                    Transaction::STATUS_DISETUJUI => 'Disetujui',
                    Transaction::STATUS_DITOLAK => 'Ditolak',
                    default => 'Menunggu',
                };
                $sheet->setCellValueExplicit("H{$row}", $status, DataType::TYPE_STRING);
            }

            $row++;
        }

        $lastDataRow = max(1, $row - 1);

        $totalRow = $row;
        $total = ['', '', '', '', '', 'TOTAL', (int) $transactions->where('jenis', 'keluar')->sum('nominal')];

        if ($withStatus) {
            $total[] = null;
        }

        $sheet->fromArray($total, null, "A{$totalRow}");
        $sheet->getStyle("A{$totalRow}:{$lastColumn}{$totalRow}")->getFont()->setBold(true);

        self::styleTable($sheet, "A1:{$lastColumn}{$totalRow}");
        $sheet->getStyle("G2:G{$totalRow}")->getNumberFormat()->setFormatCode('#,##0');
        self::setWidths($sheet, ['A' => 6, 'B' => 12, 'C' => 18, 'D' => 28, 'E' => 40, 'F' => 28, 'G' => 16, 'H' => 12]);
        $sheet->freezePane('A2');

        if ($lastDataRow > 1) {
            $sheet->setAutoFilter("A1:{$lastColumn}{$lastDataRow}");
        }

        return $spreadsheet;
    }

    public static function download(Spreadsheet $spreadsheet, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $filename, ['Content-Type' => self::MIME_XLSX]);
    }

    /**
     * @param  array<int, string>  $columns
     */
    private static function writeHeader(Worksheet $sheet, array $columns): void
    {
        foreach ($columns as $index => $label) {
            $sheet->setCellValueExplicit([$index + 1, 1], $label, DataType::TYPE_STRING);
        }

        $lastColumn = chr(ord('A') + count($columns) - 1);
        $range = "A1:{$lastColumn}1";

        $sheet->getStyle($range)->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle($range)->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FF1F4E79');
        $sheet->getStyle($range)->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setVertical(Alignment::VERTICAL_CENTER);
    }

    private static function styleTable(Worksheet $sheet, string $range): void
    {
        $sheet->getStyle($range)->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)
            ->getColor()->setARGB('FFD1D5DB');
        $sheet->getStyle($range)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle($range)->getAlignment()->setWrapText(true);
    }

    /**
     * @param  array<string, int>  $widths
     */
    private static function setWidths(Worksheet $sheet, array $widths): void
    {
        foreach ($widths as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
    }
}
