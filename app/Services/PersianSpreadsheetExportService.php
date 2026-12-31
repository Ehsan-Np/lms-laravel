<?php

namespace App\Services;

use App\Models\Organization;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class PersianSpreadsheetExportService
{
    public function __construct(private readonly CustomizationService $customization) {}

    private const STATUS_LABELS = [
        'active' => 'فعال', 'approved' => 'تأییدشده', 'archived' => 'بایگانی‌شده',
        'cancelled' => 'لغوشده', 'changes_requested' => 'نیازمند اصلاح', 'closed' => 'بسته‌شده',
        'excused' => 'موجه', 'graded' => 'تصحیح‌شده', 'in_progress' => 'در حال انجام',
        'locked' => 'قفل‌شده', 'open' => 'باز', 'partial' => 'پرداخت بخشی',
        'paid' => 'پرداخت‌شده', 'pending' => 'در انتظار', 'pending_grading' => 'در انتظار تصحیح',
        'processing' => 'در حال پردازش', 'published' => 'منتشرشده', 'rejected' => 'ردشده',
        'submitted' => 'ثبت‌شده', 'suspended' => 'معلق', 'unlocked' => 'باز', 'unpaid' => 'پرداخت‌نشده',
        'present' => 'حاضر', 'absent' => 'غایب', 'late' => 'تأخیر', 'neutral' => 'خنثی',
        'organization_admin' => 'مدیر سازمان', 'school_manager' => 'مدیر مدرسه', 'teacher' => 'معلم',
        'student' => 'دانش‌آموز', 'guardian' => 'والد / سرپرست', 'finance' => 'مسئول مالی',
    ];

    public function download(string $filename, string $title, array $columns, iterable $rows)
    {
        $organization = request()->attributes->get('organization');
        $organizationId = $organization instanceof Organization ? $organization->id : null;
        $branding = $this->customization->branding($organization instanceof Organization ? $organization : null);
        $title = $this->customization->translate($title, $organizationId);
        $columns = array_map(function (array $column) use ($organizationId): array {
            if (isset($column['label']) && is_string($column['label'])) {
                $column['label'] = $this->customization->translate($column['label'], $organizationId);
            }

            return $column;
        }, $columns);
        $fontFamily = $this->currentFontFamily();
        $brandPrimary = preg_match('/\A#[0-9a-fA-F]{6}\z/', (string) ($branding['primary_color'] ?? '')) === 1
            ? strtoupper(substr($branding['primary_color'], 1))
            : '4D3BAA';
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(mb_substr($title ?: 'گزارش', 0, 31));
        $sheet->setRightToLeft(true);
        $book->getDefaultStyle()->getFont()->setName($fontFamily)->setSize(10)->getColor()->setRGB('263247');
        $book->getDefaultStyle()->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);

        $count = max(1, count($columns));
        $lastColumn = Coordinate::stringFromColumnIndex($count);
        $sheet->mergeCells('A1:'.$lastColumn.'1');
        $sheet->setCellValueExplicit('A1', $title, DataType::TYPE_STRING);
        $sheet->getRowDimension(1)->setRowHeight(30);
        $sheet->getStyle('A1:'.$lastColumn.'1')->applyFromArray([
            'font' => ['name' => $fontFamily, 'bold' => true, 'size' => 15, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $brandPrimary]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);

        foreach (array_values($columns) as $index => $column) {
            $letter = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->setCellValueExplicit($letter.'2', (string) ($column['label'] ?? $column['key'] ?? ''), DataType::TYPE_STRING);
            $sheet->getColumnDimension($letter)->setWidth($this->columnWidth((string) ($column['label'] ?? '')));
        }
        $sheet->getStyle('A2:'.$lastColumn.'2')->applyFromArray([
            'font' => ['name' => $fontFamily, 'bold' => true, 'size' => 10, 'color' => ['rgb' => '33266F']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEEAFE']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'borders' => ['bottom' => ['borderStyle' => 'thin', 'color' => ['rgb' => 'C9C1F1']]],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(30);

        $rowNumber = 3;
        foreach ($rows as $row) {
            foreach (array_values($columns) as $index => $column) {
                $letter = Coordinate::stringFromColumnIndex($index + 1);
                $value = $row[$column['key']] ?? null;
                if (is_string($value)) {
                    $value = $this->customization->translate($value, $organizationId);
                }
                $this->writeCell($sheet, $letter.$rowNumber, $value);
            }
            if ($rowNumber % 2 === 0) {
                $sheet->getStyle('A'.$rowNumber.':'.$lastColumn.$rowNumber)->getFill()
                    ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FAFAFE');
            }
            $rowNumber++;
        }
        $lastRow = max(2, $rowNumber - 1);
        if ($rowNumber > 3 && $columns !== []) {
            $sheet->setAutoFilter('A2:'.$lastColumn.$lastRow);
        }
        $sheet->freezePane('A3');
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageMargins()->setTop(0.45)->setBottom(0.45)->setLeft(0.35)->setRight(0.35);
        $sheet->getHeaderFooter()->setOddHeader('&R&"'.$fontFamily.',Bold"'.$title);
        $sheet->getHeaderFooter()->setOddFooter('&Lصفحهٔ &P از &N');

        return response()->streamDownload(function () use ($book): void {
            $writer = new Xlsx($book);
            $writer->save('php://output');
            $book->disconnectWorksheets();
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function currentFontFamily(): string
    {
        $key = DB::table('system_font_settings')->where('id', 1)->value('family_key') ?: 'aradvf';
        if (str_starts_with($key, 'custom_')) {
            return DB::table('system_font_faces')->where('family_key', $key)->value('family_label') ?: 'Arad';
        }
        $manifestPath = public_path('fonts/builtin/fonts-manifest.json');
        $manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;
        foreach (($manifest['fonts'] ?? []) as $font) {
            if (($font['family'] ?? null) === $key) {
                return (string) ($font['english_name'] ?? 'Arad');
            }
        }

        return 'Arad';
    }

    private function writeCell($sheet, string $coordinate, mixed $value): void
    {
        if ($value instanceof DateTimeInterface) {
            $text = $value->format('Y/m/d H:i');
            $sheet->setCellValueExplicit($coordinate, $this->persianDigits($text), DataType::TYPE_STRING);

            return;
        }
        if (is_bool($value)) {
            $sheet->setCellValueExplicit($coordinate, $value ? 'بله' : 'خیر', DataType::TYPE_STRING);

            return;
        }
        if (is_int($value) || is_float($value)) {
            $sheet->setCellValue($coordinate, $value);
            $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode('#,##0.##');

            return;
        }
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        }
        $text = trim((string) ($value ?? ''));
        $text = self::STATUS_LABELS[$text] ?? $text;
        if ($text !== '' && preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T].*)?$/', $text)) {
            $text = $this->persianDigits(str_replace('-', '/', substr($text, 0, 10)).substr($text, 10));
        }
        $sheet->setCellValueExplicit($coordinate, $text === '' ? '—' : $text, DataType::TYPE_STRING);
    }

    private function persianDigits(string $value): string
    {
        return strtr($value, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    }

    private function columnWidth(string $label): float
    {
        $length = mb_strlen($label);

        return (float) max(14, min(42, $length * 1.45 + 5));
    }
}
