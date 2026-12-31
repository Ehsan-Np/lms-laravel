<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

class ExamSpreadsheetImporter
{
    private const QUESTION_TYPES = ['single_choice', 'multiple_choice', 'true_false', 'short_answer', 'fill_blank', 'essay', 'ordering'];

    public const MAX_QUESTIONS = 200;

    private const MAX_OPTIONS = 10;

    /** @return array{settings: array<string, mixed>, questions: array<int, array<string, mixed>>} */
    public function parse(UploadedFile $file): array
    {
        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $reader->setLoadSheetsOnly(['Settings', 'Questions']);
            $reader->setReadFilter(new class implements IReadFilter
            {
                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    if ($worksheetName === 'Settings') {
                        return $row <= 40 && in_array($columnAddress, ['A', 'B'], true);
                    }
                    if ($worksheetName === 'Questions') {
                        return $row <= ExamSpreadsheetImporter::MAX_QUESTIONS + 101 && in_array($columnAddress, ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O', 'P', 'Q'], true);
                    }

                    return false;
                }
            });
            $spreadsheet = $reader->load($file->getRealPath());
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'فایل Excel معتبر نیست یا قالب آن پشتیبانی نمی‌شود. از فایل نمونه‌ی سامانه استفاده کنید.']);
        }

        try {
            $settingsSheet = $spreadsheet->getSheetByName('Settings');
            $questionsSheet = $spreadsheet->getSheetByName('Questions');
            if (! $settingsSheet || ! $questionsSheet) {
                throw ValidationException::withMessages(['file' => 'دو برگه‌ی Settings و Questions در فایل لازم است.']);
            }

            $settings = [];
            for ($row = 2; $row <= 40; $row++) {
                $key = trim((string) $this->cellValue($settingsSheet->getCell("A{$row}")));
                if ($key === '') {
                    continue;
                }
                $value = $this->cellValue($settingsSheet->getCell("B{$row}"));
                if (in_array($key, ['opens_at', 'closes_at'], true) && is_numeric($value) && $value !== '') {
                    $value = ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d H:i:s');
                }
                if (in_array($key, ['opens_at', 'closes_at', 'instructions'], true) && ($value === null || trim((string) $value) === '')) {
                    $value = null;
                }
                $settings[$key] = $value;
            }

            $headers = [];
            for ($column = 1; $column <= 17; $column++) {
                $headers[$column] = trim((string) $this->cellValue($questionsSheet->getCell([$column, 1])));
            }
            $requiredHeaders = ['question_no', 'type', 'prompt', 'points', 'option_a', 'option_b', 'option_c', 'option_d', 'option_e', 'option_f', 'option_g', 'option_h', 'option_i', 'option_j', 'answer_key', 'explanation', 'difficulty'];
            if (array_values($headers) !== $requiredHeaders) {
                throw ValidationException::withMessages(['file' => 'سرستون‌های برگه‌ی Questions تغییر کرده‌اند. فایل نمونه‌ی اصلی را دریافت کنید و فقط ردیف‌های سؤال را ویرایش کنید.']);
            }

            $questions = [];
            for ($row = 2; $row <= self::MAX_QUESTIONS + 1; $row++) {
                $number = trim((string) $this->cellValue($questionsSheet->getCell([1, $row])));
                if ($number === '' || str_starts_with(mb_strtolower($number), 'example')) {
                    continue;
                }
                $type = trim((string) $this->cellValue($questionsSheet->getCell([2, $row])));
                $prompt = trim((string) $this->cellValue($questionsSheet->getCell([3, $row])));
                $points = $this->cellValue($questionsSheet->getCell([4, $row]));
                $answerKey = trim((string) $this->cellValue($questionsSheet->getCell([15, $row])));
                $options = [];
                for ($index = 0; $index < self::MAX_OPTIONS; $index++) {
                    $text = trim((string) $this->cellValue($questionsSheet->getCell([5 + $index, $row])));
                    if ($text !== '') {
                        $options[] = ['key' => chr(65 + $index), 'text' => $text];
                    }
                }

                if (! in_array($type, self::QUESTION_TYPES, true)) {
                    throw ValidationException::withMessages(['file' => "نوع سؤال در ردیف {$row} معتبر نیست."]);
                }
                if (in_array($type, ['single_choice', 'multiple_choice', 'ordering'], true)) {
                    if (count($options) < 2) {
                        throw ValidationException::withMessages(['file' => "حداقل دو گزینه برای سؤال ردیف {$row} لازم است."]);
                    }
                    $allowed = array_column($options, 'key');
                    $answers = array_values(array_unique(array_filter(array_map('trim', explode(',', strtoupper($answerKey))))));
                    if (! $answers || array_diff($answers, $allowed)) {
                        throw ValidationException::withMessages(['file' => "کلید پاسخ سؤال ردیف {$row} باید از بین گزینه‌های موجود باشد."]);
                    }
                    if ($type === 'ordering' && (count($answers) !== count($allowed) || count($answers) !== count(array_unique($answers)))) {
                        throw ValidationException::withMessages(['file' => "ترتیب سؤال مرتب‌سازی ردیف {$row} باید همهٔ گزینه‌ها را دقیقاً یک بار شامل شود."]);
                    }
                    if ($type === 'single_choice' && count($answers) !== 1) {
                        throw ValidationException::withMessages(['file' => "سؤال تک‌گزینه‌ای ردیف {$row} باید دقیقاً یک پاسخ صحیح داشته باشد."]);
                    }
                    $answerKey = in_array($type, ['multiple_choice', 'ordering'], true) ? $answers : $answers[0];
                } elseif ($type === 'true_false') {
                    $normalized = mb_strtolower($answerKey);
                    if (in_array($normalized, ['درست', 'صحیح', 'true', '1'], true)) {
                        $answerKey = 'true';
                    } elseif (in_array($normalized, ['نادرست', 'غلط', 'false', '0'], true)) {
                        $answerKey = 'false';
                    } else {
                        throw ValidationException::withMessages(['file' => "پاسخ درست/نادرست در ردیف {$row} باید true یا false باشد."]);
                    }
                    $options = [['key' => 'true', 'text' => 'درست'], ['key' => 'false', 'text' => 'نادرست']];
                } elseif ($type === 'essay') {
                    $answerKey = null;
                    $options = [];
                } elseif ($answerKey === '') {
                    throw ValidationException::withMessages(['file' => "کلید تصحیح سؤال ردیف {$row} خالی است."]);
                }

                $explanation = trim((string) $this->cellValue($questionsSheet->getCell([16, $row])));
                $difficulty = trim((string) $this->cellValue($questionsSheet->getCell([17, $row])));
                $questions[] = [
                    'type' => $type, 'prompt' => $prompt, 'points' => $points,
                    'options' => $options, 'answer_key' => $answerKey,
                    'metadata' => array_filter(['explanation' => $explanation, 'difficulty' => $difficulty], fn ($value) => $value !== ''),
                ];
            }

            for ($row = self::MAX_QUESTIONS + 2; $row <= self::MAX_QUESTIONS + 101; $row++) {
                for ($column = 1; $column <= 17; $column++) {
                    if ($this->cellValue($questionsSheet->getCell([$column, $row])) !== null && trim((string) $this->cellValue($questionsSheet->getCell([$column, $row]))) !== '') {
                        throw ValidationException::withMessages(['file' => 'حداکثر ۲۰۰ سؤال در هر فایل قابل درون‌ریزی است.']);
                    }
                }
            }
            if (! $questions) {
                throw ValidationException::withMessages(['file' => 'هیچ سؤالی برای درون‌ریزی پیدا نشد.']);
            }
            if (count($questions) > self::MAX_QUESTIONS) {
                throw ValidationException::withMessages(['file' => 'حداکثر ۲۰۰ سؤال در هر فایل قابل درون‌ریزی است.']);
            }

            $rawAudience = (string) ($settings['audience'] ?? '');
            $settings['audience'] = array_values(array_filter(array_map('trim', preg_split('/[,،;\r\n]+/u', $rawAudience) ?: [])));
            foreach (['shuffle_questions', 'shuffle_options', 'allow_back_navigation', 'allow_question_palette', 'allow_review_before_submit', 'allow_skip_unanswered', 'allow_answer_change', 'show_correct_answers_after_submit'] as $booleanKey) {
                $value = mb_strtolower(trim((string) ($settings[$booleanKey] ?? '')));
                $settings[$booleanKey] = in_array($value, ['1', 'true', 'yes', 'بله', 'فعال'], true);
            }

            $payload = array_merge($settings, ['questions' => $questions]);
            $validator = Validator::make($payload, [
                'title' => 'required|string|max:200', 'instructions' => 'nullable|string|max:10000',
                'audience' => 'nullable|array|max:500', 'audience.*' => 'string|max:100',
                'opens_at' => 'nullable|date', 'closes_at' => 'nullable|date|after:opens_at',
                'duration_minutes' => 'required|integer|min:1|max:1440', 'attempt_limit' => 'required|integer|min:1|max:10',
                'shuffle_questions' => 'required|boolean', 'shuffle_options' => 'required|boolean',
                'allow_back_navigation' => 'required|boolean', 'allow_question_palette' => 'required|boolean',
                'allow_review_before_submit' => 'required|boolean', 'allow_skip_unanswered' => 'required|boolean',
                'allow_answer_change' => 'required|boolean', 'show_correct_answers_after_submit' => 'required|boolean',
                'questions' => 'required|array|min:1|max:200', 'questions.*.type' => 'required|in:single_choice,multiple_choice,true_false,short_answer,fill_blank,essay,ordering',
                'questions.*.prompt' => 'required|string|max:10000', 'questions.*.points' => 'required|numeric|min:0|max:1000',
                'questions.*.options' => 'array|max:10', 'questions.*.answer_key' => 'nullable', 'questions.*.metadata' => 'array',
            ]);
            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            return ['settings' => $validator->validated(), 'questions' => $questions];
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    private function cellValue(Cell $cell): mixed
    {
        if ($cell->getDataType() === DataType::TYPE_FORMULA) {
            throw ValidationException::withMessages(['file' => 'فرمول‌های Excel در سلول‌ها پذیرفته نمی‌شوند. فرمول ریاضی را به‌صورت متن داخل صورت سؤال بنویسید، مثل \(x^2+1\).']);
        }

        return $cell->getValue();
    }
}
