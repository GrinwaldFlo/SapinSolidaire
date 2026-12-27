<?php

namespace App\SystemTests;

use App\Models\AdminActionLog;
use App\Models\EmailToken;
use App\Models\Family;
use App\Models\FamilySubmissionLog;
use App\Models\GeneratedPdf;
use App\Models\Season;
use App\Models\SentMailLog;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\AccessLinkRequestGuard;
use App\Services\FamilyDeletionService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;

/**
 * Removes everything created by the system tests: families and staff accounts of the test
 * email domain, test seasons (with their requests, slots and PDFs), their logs and queued jobs.
 */
class SystemTestCleaner
{
    public function __construct(private readonly FamilyDeletionService $familyDeletion)
    {
        //
    }

    /**
     * @return array<string, int> Number of removed records per kind
     */
    public function purge(): array
    {
        SystemTestGuard::ensureAllowed();

        $emailPattern = '%@'.config('system_tests.email_domain');
        $removed = [];

        $families = Family::where('email', 'like', $emailPattern)->get();
        foreach ($families as $family) {
            $this->familyDeletion->delete($family);
        }
        $removed['familles'] = $families->count();

        $removed['saisons'] = $this->purgeTestSeasons();

        $testUserIds = User::where('email', 'like', $emailPattern)->pluck('id');
        $removed['journal actions admin'] = AdminActionLog::whereIn('user_id', $testUserIds)
            ->orWhere('description', 'like', '%@'.config('system_tests.email_domain').'%')
            ->delete();
        $removed['journal e-mails'] = SentMailLog::where('recipient_email', 'like', $emailPattern)->delete();
        $removed['journal demandes familles'] = FamilySubmissionLog::where('email', 'like', $emailPattern)->delete();
        $removed['jetons'] = EmailToken::where('email', 'like', $emailPattern)->delete();
        $removed['invitations'] = UserInvitation::where('email', 'like', $emailPattern)->delete();
        $removed['utilisateurs'] = User::whereIn('id', $testUserIds)->delete();

        $queue = config('system_tests.queue');
        $removed['tâches en file'] = DB::table('jobs')->where('queue', $queue)->delete();
        $removed['tâches en échec'] = DB::table('failed_jobs')->where('queue', $queue)->delete();

        $removed['fichiers temporaires'] = $this->purgeTemporaryUploads();

        $this->clearRateLimits();

        return $removed;
    }

    /**
     * Note a Livewire temporary upload stored by the tests (removed with its .json metadata by the cleanup).
     */
    public static function rememberTemporaryUpload(string $disk, string $path): void
    {
        file_put_contents(SystemTestPaths::temporaryUploads(), json_encode(['disk' => $disk, 'path' => $path])."\n", FILE_APPEND | LOCK_EX);
    }

    private function purgeTemporaryUploads(): int
    {
        $list = SystemTestPaths::temporaryUploads();

        if (! is_file($list)) {
            return 0;
        }

        $count = 0;
        foreach (file($list, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $upload = json_decode($line, true);
            if (is_array($upload)) {
                Storage::disk($upload['disk'])->delete([$upload['path'], $upload['path'].'.json']);
                $count++;
            }
        }

        unlink($list);

        return $count;
    }

    /**
     * Test seasons, with their requests, pickup slots, funnel counters (cascade) and generated PDF files.
     */
    public function purgeTestSeasons(): int
    {
        $seasons = Season::where('name', 'like', config('system_tests.season_prefix').'%')->get();

        foreach ($seasons as $season) {
            FamilyDeletionService::deleteLocalFiles(
                GeneratedPdf::where('season_id', $season->id)->pluck('path')
            );
            Storage::disk('local')->deleteDirectory('generated-pdfs/'.$season->id);
            $season->delete();
        }

        return $seasons->count();
    }

    /**
     * Access link limits reached by the tests (local IP and global flood counter).
     */
    private function clearRateLimits(): void
    {
        foreach (['127.0.0.1', '::1'] as $ip) {
            RateLimiter::clear('email-request-ip:'.$ip);
        }

        RateLimiter::clear(AccessLinkRequestGuard::FLOOD_COUNTER_KEY);
        Cache::forget(AccessLinkRequestGuard::FLOOD_BLOCK_KEY);
    }
}
