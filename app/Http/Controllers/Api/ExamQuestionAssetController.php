<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExamQuestionAsset;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class ExamQuestionAssetController extends Controller
{
    public function upload(Request $request, AuditLogger $audit)
    {
        $this->requireExamAuthor($request);
        $data = $request->validate([
            'file' => 'required|file|mimes:jpg,jpeg,png,webp,mp3,wav,ogg,m4a,mp4,webm|max:30720',
            'alt' => 'nullable|string|max:180',
        ]);
        $file = $data['file'];
        $mime = $file->getMimeType();
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'audio/mpeg' => 'mp3', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'audio/ogg' => 'ogg', 'audio/mp4' => 'm4a', 'video/mp4' => 'mp4', 'video/webm' => 'webm'];
        abort_unless(isset($extensions[$mime]), 422, 'قالب رسانه پذیرفته نیست؛ تصویر، صوت MP3/WAV/OGG یا ویدئوی MP4/WebM مجاز است.');
        $dimensions = null;
        if (str_starts_with($mime, 'image/')) {
            $dimensions = @getimagesize($file->getRealPath());
            abort_unless($dimensions && $dimensions[0] <= 6000 && $dimensions[1] <= 6000, 422, 'ابعاد تصویر باید حداکثر ۶۰۰۰ در ۶۰۰۰ پیکسل باشد.');
            abort_if($file->getSize() > 4 * 1024 * 1024, 422, 'حجم تصویر حداکثر ۴ مگابایت است.');
        }
        abort_if(str_starts_with($mime, 'audio/') && $file->getSize() > 20 * 1024 * 1024, 422, 'حجم صوت حداکثر ۲۰ مگابایت است.');
        abort_if(str_starts_with($mime, 'video/') && $file->getSize() > 30 * 1024 * 1024, 422, 'حجم ویدئو حداکثر ۳۰ مگابایت است.');

        $id = (string) Str::ulid();
        $directory = 'exam-questions/'.(string) $request->attributes->get('organization')->id;
        $path = $directory.'/'.$id.'.'.$extensions[$mime];
        $disk = Storage::disk('private');
        abort_unless($disk->putFileAs($directory, $file, $id.'.'.$extensions[$mime]), 500, 'ذخیره‌ی امن رسانه انجام نشد.');

        try {
            $asset = ExamQuestionAsset::create([
                'id' => $id,
                'organization_id' => $request->attributes->get('organization')->id,
                'uploaded_by' => $request->user()->id,
                'storage_path' => $path,
                'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 180),
                'mime_type' => $mime,
                'size_bytes' => $file->getSize(),
                'sha256' => hash_file('sha256', $file->getRealPath()),
            ]);
        } catch (\Throwable $error) {
            $disk->delete($path);
            throw $error;
        }

        $audit->record('exam.question_asset_uploaded', $asset->organization_id, $asset, [
            'mime_type' => $asset->mime_type,
            'size_bytes' => $asset->size_bytes,
            'alt_present' => trim((string) ($data['alt'] ?? '')) !== '',
        ]);

        return response()->json([
            'asset_id' => $asset->id,
            'alt' => trim((string) ($data['alt'] ?? '')),
            'preview_url' => $this->signedUrl($asset, now()->addHours(2)),
            'mime_type' => $asset->mime_type,
            'size_bytes' => $asset->size_bytes,
            'dimensions' => $dimensions ? array_slice($dimensions, 0, 2) : null,
        ], 201)->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request, ExamQuestionAsset $asset)
    {
        $size = (int) $asset->size_bytes;
        $start = 0;
        $end = max(0, $size - 1);
        $status = 200;
        $range = $request->header('Range');
        if ($range !== null) {
            abort_unless(preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $match) === 1 && ($match[1] !== '' || $match[2] !== ''), 416, 'بازهٔ رسانه معتبر نیست.');
            if ($match[1] === '') {
                $suffix = (int) $match[2];
                abort_if($suffix <= 0 || $size <= 0, 416, 'بازهٔ رسانه معتبر نیست.');
                $start = max(0, $size - $suffix);
            } else {
                $start = (int) $match[1];
                $end = $match[2] === '' ? $end : min((int) $match[2], $end);
            }
            abort_if($start >= $size || $end < $start, 416, 'بازهٔ رسانه خارج از فایل است.');
            $status = 206;
        }

        $stream = Storage::disk('private')->readStream($asset->storage_path);
        abort_if($stream === false, 404, 'فایل رسانه موجود نیست.');
        if ($start > 0 && fseek($stream, $start) !== 0) {
            fclose($stream);
            abort(500, 'خواندن بازهٔ رسانه ممکن نشد.');
        }
        $length = $end - $start + 1;
        $headers = [
            'Content-Type' => $asset->mime_type,
            'Content-Length' => (string) $length,
            'Content-Disposition' => 'inline; filename="exam-question-media"',
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Accept-Ranges' => 'bytes',
        ];
        if ($status === 206) {
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        return response()->stream(function () use ($stream, $length) {
            $remaining = $length;
            while ($remaining > 0 && ! feof($stream)) {
                $chunk = fread($stream, min(8192, $remaining));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
                flush();
            }
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, $status, $headers);
    }

    public function signedUrl(ExamQuestionAsset $asset, $expiresAt): string
    {
        return URL::temporarySignedRoute('api.exam-question-assets.show', $expiresAt, ['asset' => $asset->id]);
    }

    private function requireExamAuthor(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless(
            $request->user()->is_platform_admin
                || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'teacher'], true)
                || ($membership?->hasPermission('exams.manage') ?? false),
            403,
            'فقط طراح یا مدیر مجاز می‌تواند رسانهٔ سؤال بارگذاری کند.'
        );
    }
}
