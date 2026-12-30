<?php

namespace App\SystemTests\Report;

use App\Services\RoleAccessMap;
use App\SystemTests\SystemTestJournal;
use App\SystemTests\SystemTestPaths;
use Illuminate\Support\Collection;

/**
 * French HTML guide of the application, written from the journal of a guide run (tests/Browser/Guide):
 * chapters and explained steps with their screenshots.
 */
class IllustratedGuide
{
    public function __construct(private readonly RoleAccessMap $roleAccessMap)
    {
        //
    }

    /**
     * @return string Path of the page (public folder, config system_tests.guide_public_path)
     */
    public function write(): string
    {
        $target = (string) config('system_tests.guide_public_path');

        $html = view('system-tests.guide', [
            'generatedAt' => now(),
            'chapters' => $this->chapters(),
            'roles' => RoleAccessMap::ROLES,
            'pages' => $this->productionPages(),
        ])->render();

        PublicFolder::replace($target, $html, ['screenshots' => SystemTestPaths::screenshots()]);

        return rtrim($target, '/').'/index.html';
    }

    /**
     * @return Collection<int, array<string, mixed>> Chapters by number, with their steps
     */
    private function chapters(): Collection
    {
        $events = collect(SystemTestJournal::read());
        $steps = $events->where('event', SystemTestJournal::GUIDE_STEP)->groupBy('chapter');

        return $events->where('event', SystemTestJournal::GUIDE_CHAPTER)
            ->map(fn (array $chapter): array => [...$chapter, 'steps' => $steps->get($chapter['number'], collect())->all()])
            ->values();
    }

    /**
     * Pages and their roles, without the development pages (they do not exist in production).
     *
     * @return array<int, array{label: string, roles: array<int, string>}>
     */
    private function productionPages(): array
    {
        $development = [RoleAccessMap::PAGES['admin.dev-tools'], RoleAccessMap::PAGES['admin.css-showcase']];

        return array_values(array_filter(
            $this->roleAccessMap->pages(),
            fn (array $page): bool => ! in_array($page['label'], $development, true)
        ));
    }
}
