<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PlatformFontController extends Controller
{
    private function builtins(): array
    {
        $path = public_path('fonts/builtin/fonts-manifest.json');
        $manifest = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($manifest['fonts'] ?? null) ? $manifest['fonts'] : [];
    }

    private function ensurePlatformAdmin(Request $request): void
    {
        abort_unless($request->user()?->is_platform_admin, 403, 'تنظیم فونت سراسری فقط برای مدیر سامانه مجاز است.');
    }

    public function catalog(Request $request)
    {
        $this->ensurePlatformAdmin($request);
        $selected = DB::table('system_font_settings')->where('id', 1)->value('family_key') ?: 'aradvf';
        $custom = DB::table('system_font_faces')->select('family_key', 'family_label', 'weight_from', 'weight_to', 'font_style', 'font_format', 'file_size', 'sha256', 'created_at')
            ->orderBy('family_label')->orderBy('weight_from')->get();
        $families = $custom->groupBy('family_key')->map(fn ($faces) => [
            'family_key' => $faces->first()->family_key,
            'label' => $faces->first()->family_label,
            'faces' => $faces->map(fn ($face) => [
                'id' => $face->family_key.'-'.$face->font_style.'-'.$face->weight_from.'-'.$face->weight_to,
                'weight_from' => (int) $face->weight_from, 'weight_to' => (int) $face->weight_to,
                'style' => $face->font_style, 'size' => (int) $face->file_size, 'sha256' => $face->sha256,
                'created_at' => $face->created_at,
            ])->values(),
        ])->values();

        return response()->json([
            'selected_family_key' => $selected,
            'builtins' => array_map(fn ($font) => [
                'family_key' => $font['family'], 'label' => $font['label'],
                'english_name' => $font['english_name'], 'license' => $font['license'],
                'variable' => $font['variable'], 'weights' => $font['weights'],
                'files' => array_column($font['files'], 'file'),
            ], $this->builtins()),
            'custom_families' => $families,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function publicTheme()
    {
        $selected = DB::table('system_font_settings')->where('id', 1)->value('family_key') ?: 'aradvf';
        $faces = DB::table('system_font_faces')->select('family_key', 'file_name', 'font_format', 'weight_from', 'weight_to', 'font_style')->orderBy('family_key')->get();
        $customFaces = $faces->map(fn ($face) => [
            'family_key' => $face->family_key,
            'src' => '/fonts/custom/'.$face->file_name,
            'format' => $face->font_format,
            'weight_from' => (int) $face->weight_from,
            'weight_to' => (int) $face->weight_to,
            'style' => $face->font_style,
        ])->values();
        $font = collect($this->builtins())->firstWhere('family', $selected);
        $familyName = $font['english_name'] ?? ($customFaces->firstWhere('family_key', $selected)['family_key'] ?? 'Arad');

        return response()->json([
            'family_key' => $selected,
            'css_family' => $familyName,
            'custom_faces' => $customFaces,
        ])->header('Cache-Control', 'no-store, public, max-age=0');
    }

    public function update(Request $request, AuditLogger $audit)
    {
        $this->ensurePlatformAdmin($request);
        $data = $request->validate(['family_key' => 'required|string|max:80|regex:/^[a-zA-Z0-9_-]+$/']);
        $key = $data['family_key'];
        $isBuiltin = collect($this->builtins())->contains(fn ($font) => $font['family'] === $key);
        abort_unless($isBuiltin || DB::table('system_font_faces')->where('family_key', $key)->exists(), 422, 'خانوادهٔ فونت انتخاب‌شده در فهرست مجاز نیست.');
        DB::table('system_font_settings')->updateOrInsert(['id' => 1], [
            'family_key' => $key, 'updated_by' => $request->user()->id, 'updated_at' => now(), 'created_at' => now(),
        ]);
        $audit->record('platform.font.default_updated', null, null, ['family_key' => $key]);

        return response()->json(['family_key' => $key, 'message' => 'فونت پیش‌فرض سراسری به‌روز شد.'])->header('Cache-Control', 'no-store, private');
    }

    public function upload(Request $request, AuditLogger $audit)
    {
        $this->ensurePlatformAdmin($request);
        $data = $request->validate([
            'family_label' => 'required|string|min:1|max:120',
            'font' => 'required|file|max:8192',
            'weight_from' => 'required|integer|min:100|max:900',
            'weight_to' => 'required|integer|min:100|max:900|gte:weight_from',
            'is_variable' => 'required|boolean',
            'font_style' => 'sometimes|in:normal,italic',
        ]);
        if (! filter_var($data['is_variable'], FILTER_VALIDATE_BOOLEAN)) {
            abort_unless((int) $data['weight_from'] === (int) $data['weight_to'], 422, 'برای وزن ثابت، وزن آغاز و پایان باید یکسان باشند.');
        } else {
            abort_if((int) $data['weight_from'] >= (int) $data['weight_to'], 422, 'بازهٔ وزن فونت متغیر باید بیش از یک وزن را پوشش دهد.');
        }

        $file = $data['font'];
        $realPath = $file->getRealPath();
        $handle = $realPath ? fopen($realPath, 'rb') : false;
        $magic = $handle ? fread($handle, 4) : false;
        if ($handle) {
            fclose($handle);
        }
        $formats = ['wOF2' => ['woff2', 'woff2'], 'wOFF' => ['woff', 'woff'], 'OTTO' => ['otf', 'opentype'], "\x00\x01\x00\x00" => ['ttf', 'truetype']];
        abort_unless(is_string($magic) && isset($formats[$magic]), 422, 'فایل باید یک فونت واقعی WOFF2، WOFF، OTF یا TTF باشد.');
        [$extension, $format] = $formats[$magic];
        $label = trim($data['family_label']);
        $familyKey = 'custom_'.substr(hash('sha256', mb_strtolower($label)), 0, 16);
        $id = (string) Str::ulid();
        $fileName = $id.'.'.$extension;
        $directory = public_path('fonts/custom');
        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            abort(503, 'ذخیره‌سازی فایل فونت در دسترس نیست.');
        }
        abort_unless($file->move($directory, $fileName), 503, 'ذخیره‌سازی فونت انجام نشد.');
        $path = $directory.DIRECTORY_SEPARATOR.$fileName;
        if (! chmod($path, 0644)) {
            @unlink($path);
            abort(503, 'مجوز خواندن فایل فونت در وب‌سرور تنظیم نشد.');
        }
        $size = filesize($path) ?: 0;
        $sha = hash_file('sha256', $path);

        try {
            DB::table('system_font_faces')->insert([
                'id' => $id, 'family_key' => $familyKey, 'family_label' => $label,
                'weight_from' => (int) $data['weight_from'], 'weight_to' => (int) $data['weight_to'],
                'font_style' => $data['font_style'] ?? 'normal', 'file_name' => $fileName,
                'font_format' => $format, 'file_size' => $size, 'sha256' => $sha,
                'uploaded_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            @unlink($path);
            throw $exception;
        }
        $audit->record('platform.font.custom_uploaded', null, null, [
            'family_key' => $familyKey, 'font_style' => $data['font_style'] ?? 'normal',
            'weight_from' => (int) $data['weight_from'], 'weight_to' => (int) $data['weight_to'],
            'file_size' => $size, 'sha256' => $sha,
        ]);

        return response()->json(['family_key' => $familyKey, 'label' => $label, 'sha256' => $sha], 201)->header('Cache-Control', 'no-store, private');
    }

    public function deleteCustomFamily(Request $request, string $familyKey, AuditLogger $audit)
    {
        $this->ensurePlatformAdmin($request);
        abort_unless(str_starts_with($familyKey, 'custom_'), 404);
        abort_if((DB::table('system_font_settings')->where('id', 1)->value('family_key') ?: 'aradvf') === $familyKey, 409, 'فونت پیش‌فرض انتخاب‌شده را نمی‌توان حذف کرد.');
        $faces = DB::table('system_font_faces')->where('family_key', $familyKey)->get();
        abort_if($faces->isEmpty(), 404);
        DB::transaction(function () use ($faces, $familyKey): void {
            DB::table('system_font_faces')->where('family_key', $familyKey)->delete();
            foreach ($faces as $face) {
                $path = public_path('fonts/custom/'.$face->file_name);
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        });
        $audit->record('platform.font.custom_deleted', null, null, ['family_key' => $familyKey, 'face_count' => $faces->count()]);

        return response()->json(['deleted' => true])->header('Cache-Control', 'no-store, private');
    }
}
