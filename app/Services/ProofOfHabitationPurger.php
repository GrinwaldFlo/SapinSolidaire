<?php

namespace App\Services;

use App\Models\GiftRequest;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

/**
 * Deletes the proofs of habitation once their season is over: the files of the requests, the stored files
 * no longer linked to a request (e.g. deleted season) and the abandoned temporary uploads.
 */
class ProofOfHabitationPurger
{
    /** Folder of the proofs on the local disk */
    public const DIRECTORY = 'proof-of-habitation';

    /** Days after the last day of the season */
    public const RETENTION_DAYS = 7;

    /** A file without request may belong to a form being submitted: kept for this time */
    public const UNLINKED_FILE_HOURS = 24;

    /**
     * Requests holding a proof, whose season ended at least RETENTION_DAYS ago.
     *
     * @return Builder<GiftRequest>
     */
    public function expiredRequests(): Builder
    {
        $lastEndDate = now()->subDays(self::RETENTION_DAYS)->toDateString();

        return GiftRequest::query()
            ->whereNotNull('proof_of_habitation_path')
            ->whereHas('season', fn ($query) => $query->whereDate('end_date', '<=', $lastEndDate));
    }

    /**
     * Stored proofs that no request references.
     *
     * @return Collection<int, string>
     */
    public function unlinkedFiles(): Collection
    {
        // Files first: a proof linked in the meantime is then found in the database
        $files = $this->oldFiles(Storage::disk('local'), self::DIRECTORY);

        return $files
            ->diff(GiftRequest::whereNotNull('proof_of_habitation_path')->pluck('proof_of_habitation_path'))
            ->values();
    }

    /**
     * Uploads never submitted. Livewire only cleans them at the next upload, so not between two seasons.
     *
     * @return Collection<int, string>
     */
    public function abandonedUploads(): Collection
    {
        if (FileUploadConfiguration::isUsingS3()) {
            return collect();
        }

        return $this->oldFiles(FileUploadConfiguration::storage(), FileUploadConfiguration::path());
    }

    /**
     * Delete everything listed above. A request keeps its path when its file could not be deleted, so that
     * the next run tries again.
     *
     * @return array{proofs: int, unlinked: int, uploads: int, failed: array<int, string>}
     */
    public function purge(): array
    {
        $proofs = 0;
        $failed = [];

        $this->expiredRequests()->select(['id', 'proof_of_habitation_path'])->lazyById()
            ->each(function (GiftRequest $request) use (&$proofs, &$failed): void {
                $notDeleted = FamilyDeletionService::deleteLocalFiles([$request->proof_of_habitation_path]);

                if ($notDeleted !== []) {
                    array_push($failed, ...$notDeleted);

                    return;
                }

                // Query builder: the family did not change, updated_at is kept
                GiftRequest::whereKey($request->id)->toBase()->update(['proof_of_habitation_path' => null]);
                $proofs++;
            });

        $unlinked = $this->unlinkedFiles();
        $unlinkedFailed = FamilyDeletionService::deleteLocalFiles($unlinked);

        $uploads = $this->abandonedUploads();
        $uploadsFailed = $uploads
            ->reject(fn (string $path) => FileUploadConfiguration::storage()->delete($path))
            ->values()
            ->all();

        return [
            'proofs' => $proofs,
            'unlinked' => $unlinked->count() - count($unlinkedFailed),
            'uploads' => $uploads->count() - count($uploadsFailed),
            'failed' => [...$failed, ...$unlinkedFailed, ...$uploadsFailed],
        ];
    }

    /**
     * @return Collection<int, string>
     */
    private function oldFiles(Filesystem $disk, string $directory): Collection
    {
        $limit = now()->subHours(self::UNLINKED_FILE_HOURS)->timestamp;

        return collect($disk->allFiles($directory))
            ->reject(fn (string $path) => str_starts_with(basename($path), '.'))
            ->filter(fn (string $path) => $disk->exists($path) && $disk->lastModified($path) < $limit)
            ->values();
    }
}
