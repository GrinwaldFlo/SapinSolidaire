<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Geometry of a grouped column chart drawn as SVG (x-admin.chart.columns): one group per category, one column per series.
 */
class ColumnChart
{
    private const WIDTH = 480;

    private const DENSE_WIDTH = 1000;

    /** Room of a label under a dense chart (« 24.12 ») */
    private const DENSE_LABEL_WIDTH = 48;

    public const HEIGHT = 240;

    public const LEFT = 44;

    private const TOP = 20;

    public const BASELINE = 208;

    private const GAP = 2;

    private const MAX_COLUMN_WIDTH = 24;

    private const RADIUS = 4;

    private const CHARACTER_WIDTH = 7;

    public readonly int $width;

    /** @var array<int, array{y: float, label: string}> */
    public array $ticks = [];

    /** @var array<int, array{x: float, label: string, name: string}> */
    public array $labels = [];

    /** @var array<int, array{x: float, y: float, path: string, value: int|null, color: int, title: string}> */
    public array $columns = [];

    /**
     * @param  array<int, string>  $categories
     * @param  array<int, array{label: string, color: int, values: array<int, int|null>, titles?: array<int, string>}>  $series  null: no column
     * @param  bool  $dense  many categories (days): wide chart, some of the labels and only the highest value written
     */
    public function __construct(array $categories, array $series, bool $dense = false)
    {
        $this->width = $dense ? self::DENSE_WIDTH : self::WIDTH;
        $step = $this->step(max([0, ...array_merge(...array_column($series, 'values'))]));
        $highest = max([$step, ...array_merge(...array_column($series, 'values'))]);
        $top = (int) ceil($highest / $step) * $step;

        for ($value = 0; $value <= $top; $value += $step) {
            $this->ticks[] = ['y' => $this->y($value, $top), 'label' => (string) $value];
        }

        $band = ($this->width - self::LEFT) / max(1, count($categories));
        $width = min(self::MAX_COLUMN_WIDTH, ($band * 0.8) / max(1, count($series)) - self::GAP);

        $labelEvery = $dense ? (int) ceil(self::DENSE_LABEL_WIDTH / $band) : 1;
        $peakWritten = false;

        foreach ($categories as $index => $category) {
            $center = self::LEFT + $band * ($index + 0.5);

            if ($index % $labelEvery === 0) {
                $this->labels[] = [
                    'x' => round($center, 1),
                    'label' => Str::limit($category, max(3, (int) ($band * $labelEvery / self::CHARACTER_WIDTH) - 1), '…'),
                    'name' => $category,
                ];
            }

            $left = $center - (count($series) * ($width + self::GAP) - self::GAP) / 2;

            foreach ($series as $position => $serie) {
                $value = $serie['values'][$index] ?? null;

                if ($value === null) {
                    continue;
                }

                $x = $left + $position * ($width + self::GAP);
                $y = $this->y($value, $top);
                $isPeak = ! $peakWritten && $value > 0 && $value === $highest;
                $peakWritten = $peakWritten || $isPeak;

                $this->columns[] = [
                    'x' => round($x + $width / 2, 1),
                    'y' => $y,
                    'path' => $this->path($x, $y, $width),
                    'value' => ! $dense || $isPeak ? $value : null,
                    'color' => $serie['color'],
                    'title' => $serie['titles'][$index] ?? "{$category} — {$serie['label']} : {$value}",
                ];
            }
        }
    }

    /**
     * Round distance between two grid lines (1, 2 or 5 × 10ⁿ), for at most five of them.
     */
    private function step(int $highest): int
    {
        $rough = max(1, $highest / 5);
        $power = 10 ** (int) floor(log10($rough));

        foreach ([1, 2, 5] as $factor) {
            if ($factor * $power >= $rough) {
                return $factor * $power;
            }
        }

        return 10 * $power;
    }

    private function y(int $value, int $top): float
    {
        return round(self::BASELINE - $value / $top * (self::BASELINE - self::TOP), 1);
    }

    /**
     * Column with a rounded top, square on the baseline.
     */
    private function path(float $x, float $y, float $width): string
    {
        $radius = min(self::RADIUS, self::BASELINE - $y, $width / 2);

        return sprintf(
            'M%.1F %d V%.1F Q%.1F %.1F %.1F %.1F H%.1F Q%.1F %.1F %.1F %.1F V%d Z',
            $x, self::BASELINE,
            $y + $radius, $x, $y, $x + $radius, $y,
            $x + $width - $radius, $x + $width, $y, $x + $width, $y + $radius,
            self::BASELINE,
        );
    }
}
