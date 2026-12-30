<?php

namespace Tests\Browser\System\Support;

use App\SystemTests\SystemTestCleaner;
use App\SystemTests\SystemTestGuard;
use App\SystemTests\SystemTestPaths;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Tests\TestCase;

/**
 * Base case of the system tests: real browser on the local development database (no refresh).
 * The database is prepared and cleaned by "php artisan system-test:run".
 */
abstract class SystemTestCase extends TestCase
{
    /**
     * Test-only route (registered in the test process, never in the application) used by BrowserSession::attach().
     */
    public const UPLOAD_ROUTE = '/__system-test/livewire-upload';

    /**
     * Test-only route showing the HTML version of an email of the run as a page (see mailPath()).
     */
    private const MAIL_ROUTE = '/__system-test/mail';

    public static function mailPath(SentMail $mail): string
    {
        return self::MAIL_ROUTE.'/'.$mail->file;
    }

    protected function setUp(): void
    {
        parent::setUp();

        SystemTestGuard::ensurePrepared();
        SystemTestGuard::ensureSafeMailing();
        $this->registerUploadRoute();
        Route::get(self::MAIL_ROUTE.'/{file}', fn (string $file) => response(SentMail::fromFile(SystemTestPaths::mails().'/'.basename($file))->html));
        $this->app->make(HttpKernel::class)
            ->prependMiddleware(IsolateSessionPerRequest::class)
            ->prependMiddleware(KeepSlowResponseConnection::class);

        // Every family of the run requests its link from 127.0.0.1: the per-IP and flood limits
        // would block the next ones (the per-email limit stays active, see LIM-04)
        // The test admin logs in many times a minute
        RateLimiter::for('two-factor', fn () => Limit::none());
        config(['mail.access_link_limits.per_ip_max' => 1000, 'mail.access_link_limits.flood_max' => 1000]);
    }

    /**
     * Pest's in-process server does not pass multipart files to Laravel, so Livewire uploads arrive empty.
     * This route stores the file sent as base64 the same way Livewire's upload controller does, in the
     * browser session (Livewire signs the temporary path with the session id), and returns the signed path
     * that the browser then gives to the component (_finishUpload), as after a real upload.
     */
    private function registerUploadRoute(): void
    {
        Route::post(self::UPLOAD_ROUTE, function (Request $request): array {
            $temporaryFile = tempnam(sys_get_temp_dir(), 'system-test-upload');
            file_put_contents($temporaryFile, base64_decode((string) $request->input('content')));

            $file = new UploadedFile($temporaryFile, (string) $request->input('name'), (string) $request->input('type'), null, true);
            $path = FileUploadConfiguration::storeTemporaryFile($file, FileUploadConfiguration::disk());
            unlink($temporaryFile);
            SystemTestCleaner::rememberTemporaryUpload(FileUploadConfiguration::disk(), $path);

            return ['path' => TemporaryUploadedFile::signPath(str_replace(FileUploadConfiguration::path('/'), '', $path))];
        })->middleware('web')->withoutMiddleware(PreventRequestForgery::class);
    }
}
