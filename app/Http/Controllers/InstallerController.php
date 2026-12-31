<?php

namespace App\Http\Controllers;

use App\Services\DatabasePortDiscovery;
use App\Services\IdentityHasher;
use App\Services\InstallerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

class InstallerController extends Controller
{
    public function __construct(
        private readonly InstallerService $installer,
        private readonly DatabasePortDiscovery $databasePorts,
    ) {}

    public function welcome()
    {
        if ($this->installer->isInstalled()) {
            return redirect()->route('dashboard');
        }

        return response()->view('installer.welcome', [
            'checks' => $this->installer->requirements(),
            'environmentManaged' => $this->installer->isEnvironmentManaged(),
            'csrfToken' => request()->attributes->get('installer.csrf'),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function database()
    {
        if ($this->installer->isInstalled()) {
            return redirect()->route('dashboard');
        }

        return response()->view('installer.database', [
            'environmentManaged' => $this->installer->isEnvironmentManaged(),
            'driver' => old('driver', 'mysql'),
            'portInfo' => $this->databasePorts->discover(),
            'values' => [],
            'errors' => [],
            'appUrl' => rtrim(request()->getSchemeAndHttpHost().request()->getBaseUrl(), '/') ?: config('app.url'),
            'csrfToken' => request()->attributes->get('installer.csrf'),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function saveDatabase(Request $request)
    {
        if ($this->installer->isInstalled()) {
            return redirect()->route('dashboard');
        }

        if (! $this->installer->requirements()['ok']) {
            return $this->databaseError('پیش‌نیازهای مرحلهٔ اول کامل نیستند. به صفحهٔ بررسی سیستم برگردید.');
        }

        if ($this->installer->isEnvironmentManaged()) {
            try {
                $this->installer->verifyConfiguredDatabaseIsEmpty();
                if (! $this->installer->hasPermanentApplicationKey()) {
                    throw new RuntimeException('APP_KEY در secretهای محیط تنظیم نشده است.');
                }

                return redirect()->route('installer.administrator');
            } catch (Throwable $error) {
                return $this->databaseError($error->getMessage());
            }
        }

        $validator = Validator::make($request->all(), [
            'driver' => ['required', 'in:mysql,mariadb,sqlite'],
            'host' => ['required_if:driver,mysql,mariadb', 'nullable', 'string', 'max:253', 'regex:/\A(?:localhost|[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?)\z/'],
            'port' => ['required_if:driver,mysql,mariadb', 'nullable', 'integer', 'between:1,65535'],
            'database' => ['required_if:driver,mysql,mariadb', 'nullable', 'string', 'regex:/\A[A-Za-z0-9_]{1,64}\z/'],
            'username' => ['required_if:driver,mysql,mariadb', 'nullable', 'string', 'max:64', 'not_regex:/[\r\n\x00;]/'],
            'password' => ['required_if:driver,mysql,mariadb', 'nullable', 'string', 'max:255', 'not_regex:/[\r\n\x00]/'],
            'sqlite_path' => ['required_if:driver,sqlite', 'nullable', 'string', 'max:500', 'not_regex:/\A:memory:\z/'],
            'app_url' => ['required', 'url:http,https', 'max:255'],
        ], [
            'database.regex' => 'نام پایگاه‌داده فقط می‌تواند شامل حروف لاتین، عدد و زیرخط باشد.',
            'host.regex' => 'میزبان پایگاه‌داده باید hostname یا IP ساده باشد؛ آدرس، پورت یا گزینهٔ PDO وارد نکنید.',
        ]);

        $validator->after(function ($validator) use ($request): void {
            $url = (string) $request->input('app_url', '');
            $parts = parse_url($url);
            if (is_array($parts) && ($parts['scheme'] ?? '') === 'http') {
                $host = strtolower((string) ($parts['host'] ?? ''));
                $localHost = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) || str_ends_with($host, '.localhost') || str_ends_with($host, '.test');
                if (! $localHost) {
                    $validator->errors()->add('app_url', 'برای دامنهٔ عمومی، HTTPS الزامی است. HTTP فقط برای localhost و دامنه‌های آزمایشی مجاز است.');
                }
            }
        });

        if ($validator->fails()) {
            return $this->databaseError('اطلاعات را بررسی کنید.', $validator->errors()->all(), $request->except(['password', '_install_csrf']));
        }

        try {
            $this->installer->configureDatabase($validator->validated());

            return redirect()->route('installer.administrator');
        } catch (Throwable $error) {
            return $this->databaseError($error->getMessage(), [], $request->except(['password', '_install_csrf']));
        }
    }

    public function administrator()
    {
        if ($this->installer->isInstalled()) {
            return redirect()->route('dashboard');
        }

        try {
            $this->installer->verifyConfiguredDatabaseIsEmpty();
        } catch (Throwable $error) {
            return redirect()->route('installer.database')->withHeaders(['Cache-Control' => 'no-store, private']);
        }

        return response()->view('installer.administrator', [
            'values' => [],
            'errors' => [],
            'csrfToken' => request()->attributes->get('installer.csrf'),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function complete(Request $request)
    {
        if ($this->installer->isInstalled()) {
            return redirect()->route('dashboard');
        }

        $validator = Validator::make($request->all(), [
            'admin_name' => ['required', 'string', 'min:2', 'max:160'],
            'admin_email' => ['required', 'email:rfc', 'max:190'],
            'admin_phone' => ['nullable', 'string', 'max:24', 'regex:/\A[+0-9۰-۹٠-٩() -]*\z/'],
            'national_id' => ['required', 'string', 'max:32', 'regex:/\A[0-9۰-۹٠-٩]{10}\z/'],
            'admin_password' => ['required', 'string', 'min:12', 'max:200', 'confirmed'],
            'organization_name' => ['required', 'string', 'min:2', 'max:160'],
            'organization_slug' => ['required', 'string', 'min:3', 'max:120', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            'import_demo' => ['sometimes', 'boolean'],
        ], [
            'national_id.regex' => 'شناسهٔ ورود مدیر باید دقیقاً ۱۰ رقم باشد.',
            'organization_slug.regex' => 'شناسهٔ مدرسه را با حروف کوچک انگلیسی، عدد و خط تیره وارد کنید.',
            'admin_password.confirmed' => 'تکرار گذرواژه با گذرواژه یکسان نیست.',
        ]);

        $data = [];
        if (! $validator->fails()) {
            $data = $validator->validated();
            $normalizedNationalId = app(IdentityHasher::class)->normalize((string) $data['national_id']);
            if (! preg_match('/\A[0-9]{10}\z/', $normalizedNationalId)) {
                $validator->errors()->add('national_id', 'شناسهٔ ورود باید دقیقاً ۱۰ رقم باشد.');
            } else {
                $data['national_id'] = $normalizedNationalId;
            }
        }

        if (! $validator->fails()) {
            $data['import_demo'] = (bool) ($data['import_demo'] ?? false);
            if ($data['import_demo'] && ! config('demo.enabled')) {
                $validator->errors()->add('import_demo', 'برای درون‌ریزی دمو، DEMO_MODE را در میزبان فعال کنید؛ نصب اصلی تغییر نمی‌کند.');
            }
        }

        if ($validator->fails()) {
            return $this->administratorError('اطلاعات مدیر یا مدرسه را بررسی کنید.', $validator->errors()->all(), $request->except(['admin_password', 'admin_password_confirmation', '_install_csrf']));
        }

        try {
            $installResult = $this->installer->install($data);
        } catch (Throwable $error) {
            return $this->administratorError($error->getMessage(), [], $request->except(['admin_password', 'admin_password_confirmation', '_install_csrf']));
        }

        return response()->view('installer.complete', [
            'adminEmail' => $data['admin_email'],
            'organizationName' => $data['organization_name'],
            'demoImportRequested' => $installResult['demo_import_requested'],
            'demoImported' => $installResult['demo_imported'],
        ])->header('Cache-Control', 'no-store, private');
    }

    private function databaseError(string $message, array $errors = [], array $values = [])
    {
        return response()->view('installer.database', [
            'environmentManaged' => $this->installer->isEnvironmentManaged(),
            'driver' => $values['driver'] ?? 'mysql',
            'portInfo' => $this->databasePorts->discover(),
            'values' => $values,
            'appUrl' => $values['app_url'] ?? (rtrim(request()->getSchemeAndHttpHost().request()->getBaseUrl(), '/') ?: config('app.url')),
            'errors' => array_merge([$message], $errors),
            'csrfToken' => request()->attributes->get('installer.csrf'),
        ], 422)->header('Cache-Control', 'no-store, private');
    }

    private function administratorError(string $message, array $errors = [], array $values = [])
    {
        return response()->view('installer.administrator', [
            'values' => $values,
            'errors' => array_merge([$message], $errors),
            'csrfToken' => request()->attributes->get('installer.csrf'),
        ], 422)->header('Cache-Control', 'no-store, private');
    }
}
