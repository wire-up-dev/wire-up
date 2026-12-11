<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ElementStat;
use App\Models\PageView;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class VisitorStats
{
    public const int MAX_EVENTS = 50;

    private const int MAX_PATH_LENGTH = 500;

    private const int MAX_PATHS_PER_DAY = 2000;

    private const int MAX_ELEMENTS_PER_DAY = 500;

    private const int TOP_PAGES = 10;

    private const int TOP_ELEMENTS = 20;

    private const array ELEMENT_COLUMNS = ['impression' => 'impressions', 'hover' => 'hovers', 'click' => 'clicks'];

    public static function elementName(string $text): string
    {
        return mb_rtrim(mb_substr(Str::slug(strip_tags($text)), 0, 64), '-');
    }

    /**
     * @param  list<array{type: string, name: string}>  $events
     */
    public function record(string $path, array $events): void
    {
        $path = RedirectService::normalizePath(Str::before(Str::before($path, '#'), '?'));

        if (mb_strlen($path) > self::MAX_PATH_LENGTH || ! RedirectService::isPublicPath($path)) {
            return;
        }

        $day = now()->utc()->toDateString();
        $unique = collect($events)->take(self::MAX_EVENTS)->unique(fn (array $event): string => $event['type'].' '.$event['name']);

        foreach ($unique as $event) {
            if ($event['type'] === 'view') {
                $this->addView($day, $path);
            } elseif (isset(self::ELEMENT_COLUMNS[$event['type']]) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $event['name']) === 1) {
                $this->addElement($day, $path, $event['name'], self::ELEMENT_COLUMNS[$event['type']]);
            }
        }
    }

    /**
     * @return array{views: int, series: list<array{date: string, views: int}>, pages: list<array{path: string, views: int}>, elements: list<array{path: string, name: string, impressions: int, clicks: int}>}
     */
    public function report(CarbonInterface $start, CarbonInterface $end): array
    {
        $from = $start->toDateString();
        $until = $end->toDateString();

        $daily = PageView::query()
            ->whereBetween('day', [$from, $until])
            ->selectRaw('day, SUM(views) as total')
            ->groupBy('day')
            ->pluck('total', 'day')
            ->mapWithKeys(fn (mixed $total, string $day): array => [mb_substr($day, 0, 10) => (int) $total]);

        $series = array_map(
            fn (CarbonInterface $day): array => ['date' => $day->toDateString(), 'views' => $daily->get($day->toDateString(), 0)],
            CarbonPeriod::create($from, $until)->toArray(),
        );

        $pages = PageView::query()
            ->whereBetween('day', [$from, $until])
            ->selectRaw('path, SUM(views) as total')
            ->groupBy('path')
            ->orderByDesc('total')
            ->orderBy('path')
            ->limit(self::TOP_PAGES)
            ->get()
            ->map(fn (PageView $row): array => ['path' => $row->path, 'views' => (int) $row->getAttribute('total')])
            ->all();

        $elements = ElementStat::query()
            ->whereBetween('day', [$from, $until])
            ->selectRaw('path, name, SUM(impressions) as impression_total, SUM(clicks) as click_total')
            ->groupBy('path', 'name')
            ->orderByDesc('click_total')
            ->orderByDesc('impression_total')
            ->orderBy('name')
            ->limit(self::TOP_ELEMENTS)
            ->get()
            ->map(fn (ElementStat $row): array => [
                'path' => $row->path,
                'name' => $row->name,
                'impressions' => (int) $row->getAttribute('impression_total'),
                'clicks' => (int) $row->getAttribute('click_total'),
            ])
            ->all();

        return ['views' => $daily->sum(), 'series' => $series, 'pages' => $pages, 'elements' => $elements];
    }

    private function addView(string $day, string $path): void
    {
        $known = PageView::query()->where('day', $day)->where('path', $path)->exists();

        if (! $known && PageView::query()->where('day', $day)->count() >= self::MAX_PATHS_PER_DAY) {
            return;
        }

        PageView::query()->upsert(
            ['day' => $day, 'path' => $path, 'views' => 1],
            ['day', 'path'],
            ['views' => $this->plusOne('page_views', 'views')],
        );
    }

    private function addElement(string $day, string $path, string $name, string $column): void
    {
        $known = ElementStat::query()->where('day', $day)->where('path', $path)->where('name', $name)->exists();

        if (! $known && ElementStat::query()->where('day', $day)->count() >= self::MAX_ELEMENTS_PER_DAY) {
            return;
        }

        ElementStat::query()->upsert(
            ['day' => $day, 'path' => $path, 'name' => $name, 'impressions' => 0, 'hovers' => 0, 'clicks' => 0, $column => 1],
            ['day', 'path', 'name'],
            [$column => $this->plusOne('element_stats', $column)],
        );
    }

    private function plusOne(string $table, string $column): Expression
    {
        return DB::raw(DB::table($table)->getGrammar()->wrap($table.'.'.$column).' + 1');
    }
}
