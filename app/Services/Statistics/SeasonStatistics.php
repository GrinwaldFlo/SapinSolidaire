<?php

namespace App\Services\Statistics;

use App\Models\Child;
use App\Models\GiftRequest;
use App\Models\Season;
use App\Support\LocalTime;
use Carbon\CarbonPeriod;
use DateTimeInterface;
use Illuminate\Support\Collection;

/**
 * Evolution of the gift requests from one season to the next (Statistics page).
 *
 * Intentionally cross-season. Every request counts, whatever its status: the page shows what families ask for.
 */
class SeasonStatistics
{
    /** Seasons before 2026 were imported: incomplete, without real dates nor statuses */
    public const FIRST_YEAR = 2026;

    /** Only the latest seasons are shown, more would not be readable */
    public const MAX_SEASONS = 6;

    public const MAX_TOWNS = 10;

    public const MAX_GIFT_GROUPS = 15;

    /** Different texts listed under each gift group */
    private const MAX_GIFT_EXAMPLES = 12;

    /** Number of chart-series-* CSS classes */
    private const COLORS = 8;

    /** Youngest age of each group => label. An age above MAX_AGE is a typing error. */
    private const AGE_GROUPS = [
        0 => '0 à 2 ans',
        3 => '3 à 5 ans',
        6 => '6 à 8 ans',
        9 => '9 à 11 ans',
        12 => '12 à 14 ans',
        15 => '15 ans et plus',
    ];

    private const MAX_AGE = 18;

    private const UNKNOWN = 'Non renseigné';

    public function __construct(private GiftGrouper $giftGrouper, private TownNames $townNames) {}

    /**
     * @return array{
     *     seasons: array<int, array{id: string, name: string, active: bool, color: int, families: int, children: int,
     *         childrenPerFamily: float, newFamilies: int|null, returningFamilies: int|null, refused: int, given: int}>,
     *     ages: array{rows: array<int, array{label: string, values: array<int, int>}>, others: array<int, int>|null},
     *     towns: array{rows: array<int, array{label: string, values: array<int, int>}>, others: array<int, int>|null},
     *     gifts: array{rows: array<int, array{label: string, values: array<int, int>, details: string}>, others: array<int, int>|null},
     * }
     */
    public function report(): array
    {
        $allSeasons = Season::whereDate('start_date', '>=', self::FIRST_YEAR.'-01-01')
            ->whereHas('giftRequests')
            ->orderBy('start_date')
            ->get();

        // Older seasons are still needed to recognize the returning families
        $requests = GiftRequest::join('families', 'families.id', '=', 'gift_requests.family_id')
            ->whereIn('season_id', $allSeasons->modelKeys())
            ->toBase()
            ->get(['season_id', 'family_id', 'city'])
            ->groupBy('season_id');

        $seasons = $allSeasons->take(-self::MAX_SEASONS);

        $children = Child::join('gift_requests', 'gift_requests.id', '=', 'children.gift_request_id')
            ->whereIn('season_id', $seasons->modelKeys())
            ->toBase()
            ->get(['season_id', 'children.status', 'birth_year', 'gift'])
            ->groupBy('season_id');

        // Same order as the seasons, a season can have requests without children
        $seasonIds = $seasons->values()->modelKeys();
        $childrenBySeason = array_map(fn (string $id): Collection => $children->get($id, collect()), $seasonIds);
        $requestsBySeason = array_map(fn (string $id): Collection => $requests->get($id, collect()), $seasonIds);

        return [
            'seasons' => $this->seasons($allSeasons, $requests, $children),
            'ages' => $this->ages($seasons->values(), $childrenBySeason),
            'towns' => $this->towns($requestsBySeason),
            'gifts' => $this->gifts($childrenBySeason),
        ];
    }

    /**
     * New family requests of each day of a season, days without any included (a later change of a request is not counted).
     * From the season start to its end (today at most), extended to the requests made outside these dates.
     *
     * @return array{days: array<int, string>, values: array<int, int>, titles: array<int, string>}
     */
    public function registrationsByDay(string $seasonId): array
    {
        $season = Season::findOrFail($seasonId);

        $counts = GiftRequest::where('season_id', $season->id)
            ->pluck('created_at')
            ->countBy(fn (DateTimeInterface $date): string => LocalTime::format($date, 'Y-m-d'));

        $lastDay = min($season->end_date->toDateString(), LocalTime::format(now(), 'Y-m-d'));
        $dates = $counts->keys()->push($season->start_date->toDateString());
        $period = CarbonPeriod::create($dates->min(), $dates->push($lastDay)->max());

        $report = ['days' => [], 'values' => [], 'titles' => []];
        $total = 0;

        foreach ($period as $day) {
            $count = $counts->get($day->toDateString(), 0);
            $total += $count;

            $report['days'][] = $day->format('d.m');
            $report['values'][] = $count;
            $report['titles'][] = "{$day->format('d.m.Y')} : {$count} (total : {$total})";
        }

        return $report;
    }

    private function seasons(Collection $allSeasons, Collection $requests, Collection $children): array
    {
        $knownFamilies = [];
        $rows = [];

        foreach ($allSeasons->values() as $index => $season) {
            $familyIds = $requests->get($season->id, collect())->pluck('family_id')->flip()->all();
            $returning = count(array_intersect_key($familyIds, $knownFamilies));
            $statuses = $children->get($season->id, collect())->countBy('status');
            $childrenCount = $statuses->sum();
            $familiesCount = count($familyIds);

            $rows[] = [
                'id' => $season->id,
                'name' => $season->name,
                'active' => $season->isActive(),
                // Position among all the seasons: a season keeps its color when older ones are no longer shown
                'color' => $index % self::COLORS + 1,
                'families' => $familiesCount,
                'children' => $childrenCount,
                'childrenPerFamily' => $familiesCount > 0 ? round($childrenCount / $familiesCount, 1) : 0.0,
                // Nothing to compare the first season with
                'newFamilies' => $index === 0 ? null : $familiesCount - $returning,
                'returningFamilies' => $index === 0 ? null : $returning,
                'refused' => $statuses->get(Child::STATUS_REJECTED, 0) + $statuses->get(Child::STATUS_REJECTED_FINAL, 0),
                'given' => $statuses->get(Child::STATUS_GIVEN, 0),
            ];

            $knownFamilies += $familyIds;
        }

        return array_slice($rows, -self::MAX_SEASONS);
    }

    /**
     * @param  array<int, Collection>  $childrenBySeason
     */
    private function ages(Collection $seasons, array $childrenBySeason): array
    {
        $counts = array_map(
            fn (Season $season, Collection $children): array => $children
                ->countBy(fn (object $child): string => $this->ageGroup($child->birth_year, $season))
                ->all(),
            $seasons->all(),
            $childrenBySeason,
        );

        $labels = array_values(self::AGE_GROUPS);

        if (array_filter($counts, fn (array $count): bool => isset($count[self::UNKNOWN])) !== []) {
            $labels[] = self::UNKNOWN;
        }

        return [
            'rows' => array_map(fn (string $label): array => $this->row($label, $counts, $label), $labels),
            'others' => null,
        ];
    }

    /**
     * Age on 31.12 of the season's year, as the maximum age of the settings.
     */
    private function ageGroup(?int $birthYear, Season $season): string
    {
        $age = $season->start_date->year - (int) $birthYear;

        if ($birthYear === null || $age < 0 || $age > self::MAX_AGE) {
            return self::UNKNOWN;
        }

        $youngest = max(array_filter(array_keys(self::AGE_GROUPS), fn (int $from): bool => $from <= $age));

        return self::AGE_GROUPS[$youngest];
    }

    /**
     * @param  array<int, Collection>  $requestsBySeason
     */
    private function towns(array $requestsBySeason): array
    {
        $names = collect($requestsBySeason)->flatten(1)->pluck('city')->unique()
            ->mapWithKeys(fn (?string $city): array => [(string) $city => $this->townNames->name($city) ?? self::UNKNOWN])
            ->all();

        $counts = array_map(
            fn (Collection $requests): array => $requests
                ->countBy(fn (object $request): string => $names[(string) $request->city])
                ->all(),
            $requestsBySeason,
        );

        $rows = array_map(
            fn (string $name): array => $this->row($name, $counts, $name),
            array_values(array_unique($names)),
        );

        return $this->biggest($rows, $this->totals($requestsBySeason), self::MAX_TOWNS);
    }

    /**
     * @param  array<int, Collection>  $childrenBySeason
     */
    private function gifts(array $childrenBySeason): array
    {
        $counts = array_map(
            fn (Collection $children): array => $children
                ->countBy(fn (object $child): string => trim((string) $child->gift))
                ->all(),
            $childrenBySeason,
        );

        $totals = [];
        foreach ($counts as $seasonCounts) {
            foreach ($seasonCounts as $gift => $count) {
                $totals[$gift] = ($totals[$gift] ?? 0) + $count;
            }
        }

        // Grouped over all the seasons together: a group is the same in each of them
        $rows = array_map(
            fn (array $group): array => [
                ...$this->row($group['label'], $counts, ...$group['gifts']),
                'details' => $this->examples($group['gifts']),
            ],
            array_values($this->giftGrouper->group($totals)),
        );

        return $this->biggest($rows, $this->totals($childrenBySeason), self::MAX_GIFT_GROUPS);
    }

    /**
     * @param  array<int, string>  $gifts
     */
    private function examples(array $gifts): string
    {
        $hidden = count($gifts) - self::MAX_GIFT_EXAMPLES;

        return implode(' · ', array_slice($gifts, 0, self::MAX_GIFT_EXAMPLES))
            .($hidden > 0 ? " · et {$hidden} de plus" : '');
    }

    /**
     * Sum of the counts of the given keys, for each season.
     *
     * @param  array<int, array<string, int>>  $counts
     * @return array{label: string, values: array<int, int>}
     */
    private function row(string $label, array $counts, string ...$keys): array
    {
        return [
            'label' => $label,
            'values' => array_map(
                fn (array $seasonCounts): int => array_sum(array_intersect_key($seasonCounts, array_flip($keys))),
                $counts,
            ),
        ];
    }

    /**
     * Keep the rows with the highest value in any season, so that a new trend is not hidden by the older seasons.
     * « others » is what the kept rows do not count.
     *
     * @param  array<int, array{label: string, values: array<int, int>}>  $rows
     * @param  array<int, int>  $totals
     */
    private function biggest(array $rows, array $totals, int $limit): array
    {
        usort($rows, fn (array $a, array $b): int => max($b['values']) <=> max($a['values'])
            ?: array_sum($b['values']) <=> array_sum($a['values'])
            ?: strcmp($a['label'], $b['label']));

        $rows = array_slice($rows, 0, $limit);
        $others = array_map(
            fn (int $total, int $index): int => $total - array_sum(array_column(array_column($rows, 'values'), $index)),
            $totals,
            array_keys($totals),
        );

        return ['rows' => $rows, 'others' => array_sum($others) > 0 ? $others : null];
    }

    /**
     * @param  array<int, Collection>  $itemsBySeason
     * @return array<int, int>
     */
    private function totals(array $itemsBySeason): array
    {
        return array_map(fn (Collection $items): int => $items->count(), $itemsBySeason);
    }
}
