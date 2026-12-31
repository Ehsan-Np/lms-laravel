<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlatformFontSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name, bool $platformAdmin = false): User
    {
        return User::query()->create([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'password' => 'long-test-password',
            'status' => 'active',
            'is_platform_admin' => $platformAdmin,
            'password_change_required' => false,
        ]);
    }

    public function test_public_theme_uses_local_arad_fallback_without_custom_font_faces(): void
    {
        $this->getJson('/api/public/font-theme')
            ->assertOk()
            ->assertJsonPath('family_key', 'aradvf')
            ->assertJsonPath('css_family', 'Arad')
            ->assertJsonPath('custom_faces', [])
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');

        $this->assertFileExists(public_path('fonts/builtin/aradvf.woff2'));
    }

    public function test_only_platform_admin_can_list_and_change_the_global_font(): void
    {
        $regularUser = $this->user('School manager');
        $this->actingAs($regularUser)->getJson('/api/platform/appearance/fonts')->assertForbidden();
        $this->actingAs($regularUser)->putJson('/api/platform/appearance/fonts/default', ['family_key' => 'cairo'])->assertForbidden();

        $platformAdmin = $this->user('Platform operator', true);
        $this->actingAs($platformAdmin)->getJson('/api/platform/appearance/fonts')
            ->assertOk()
            ->assertJsonPath('selected_family_key', 'aradvf')
            ->assertJsonCount(22, 'builtins');

        $this->actingAs($platformAdmin)->putJson('/api/platform/appearance/fonts/default', ['family_key' => 'cairo'])
            ->assertOk()
            ->assertJsonPath('family_key', 'cairo');

        $this->getJson('/api/public/font-theme')
            ->assertOk()
            ->assertJsonPath('family_key', 'cairo')
            ->assertJsonPath('css_family', 'Cairo');
    }

    public function test_unknown_global_font_key_is_rejected_without_changing_the_setting(): void
    {
        $platformAdmin = $this->user('Platform operator', true);

        $this->actingAs($platformAdmin)->putJson('/api/platform/appearance/fonts/default', ['family_key' => 'https://example.test/font.woff2'])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('system_font_settings', ['family_key' => 'https://example.test/font.woff2']);
        $this->getJson('/api/public/font-theme')->assertJsonPath('family_key', 'aradvf');
    }

    public function test_every_manifest_font_file_is_vendored_locally(): void
    {
        $manifest = json_decode((string) file_get_contents(public_path('fonts/builtin/fonts-manifest.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(22, $manifest['fonts']);

        foreach ($manifest['fonts'] as $font) {
            foreach ($font['files'] as $file) {
                $this->assertFileExists(public_path('fonts/builtin/'.$file['file']));
            }
        }

        $stylesheet = (string) file_get_contents(public_path('fonts/builtin/faces.css'));
        $this->assertStringContainsString('url("./aradvf.woff2")', $stylesheet, 'Font URLs must resolve relative to faces.css so subdirectory installs load them.');
        preg_match_all('/url\(\"\.\/([^\"]+)\"\)/', $stylesheet, $matches);
        $this->assertNotEmpty($matches[1]);
        foreach ($matches[1] as $fontFile) {
            $this->assertFileExists(public_path('fonts/builtin/'.$fontFile));
        }
        $appView = (string) file_get_contents(resource_path('views/app.blade.php'));
        $this->assertStringContainsString("asset('fonts/builtin/faces.css')", $appView);
        $appCss = (string) file_get_contents(resource_path('js/app.css'));
        $this->assertStringContainsString('--app-font-family:"Arad"', $appCss);
        $this->assertStringNotContainsString('fonts.googleapis.com', $stylesheet);
        $this->assertStringNotContainsString('fonts.gstatic.com', $stylesheet);
    }
}
