<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\GoogleAnalyticsDataService;
use App\Services\SiteActivity;
use App\Services\VisitorStats;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Flux\DateRange;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

return new class extends Component
{
    public ?DateRange $datesFilter = null;

    #[Url(except: '')]
    public string $start = '';

    #[Url(except: '')]
    public string $end = '';

    public function mount(): void
    {
        $start = $this->urlDate($this->start);
        $end = $this->urlDate($this->end);

        $this->datesFilter = $start instanceof CarbonImmutable && $end instanceof CarbonImmutable && $start->lte($end) && $end->lte(now())
            ? new DateRange($start->startOfDay(), $end->endOfDay())
            : new DateRange(now()->subDays(30)->startOfDay(), now()->endOfDay());
    }

    public function updatedDatesFilter(): void
    {
        $this->start = $this->datesFilter?->start()?->format('Y-m-d') ?? '';
        $this->end = $this->datesFilter?->end()?->format('Y-m-d') ?? '';
    }

    #[Computed]
    public function google(): bool
    {
        return resolve(GoogleAnalyticsDataService::class)->configured();
    }

    #[Computed]
    public function canConnectGoogle(): bool
    {
        return ! $this->google() && (auth()->user()?->can('settings.edit') ?? false);
    }

    /**
     * @return array{
     *     totals: array{activeUsers: int, newUsers: int, sessions: int, pageViews: int},
     *     timeseries: array<int, array{date: string, users: int}>,
     *     countries: array<int, array{country: string, users: int}>,
     *     pages: array<int, array{path: string, title: string, views: int}>,
     * }|null
     */
    #[Computed]
    public function report(): ?array
    {
        ['start' => $start, 'end' => $end] = $this->period();
        $analytics = resolve(GoogleAnalyticsDataService::class);

        try {
            return [
                'totals' => $analytics->totals($start, $end),
                'timeseries' => $analytics->usersOverTime($start, $end),
                'countries' => $analytics->topCountries($start, $end),
                'pages' => $analytics->topPages($start, $end),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{views: int, series: list<array{date: string, views: int}>, pages: list<array{path: string, views: int}>, elements: list<array{path: string, name: string, label: string, clicks: int, rate: string}>}
     */
    #[Computed]
    public function visitors(): array
    {
        ['start' => $start, 'end' => $end] = $this->period();
        $report = resolve(VisitorStats::class)->report($start, $end);

        return [
            ...$report,
            'elements' => array_map(fn (array $element): array => [
                'path' => $element['path'],
                'name' => $element['name'],
                'label' => Str::ucfirst(str_replace(['-', '_'], ' ', $element['name'])),
                'clicks' => $element['clicks'],
                'rate' => $element['impressions'] > 0 ? round($element['clicks'] / $element['impressions'] * 100).'%' : '—',
            ], $report['elements']),
        ];
    }

    /**
     * @return list<array{key: string, label: string, value: string, detail: string, icon: string, tone: string, chart: string, series: list<array{date: string, value: int|float}>, byService: list<array{name: string, count: int}>}>
     */
    #[Computed]
    public function metrics(): array
    {
        ['start' => $start, 'end' => $end] = $this->period();
        $viewer = auth()->user();
        $activity = $viewer instanceof User ? resolve(SiteActivity::class)->report($viewer, $start, $end) : [];
        $metrics = [];

        if (isset($activity['bookings'])) {
            $metrics[] = [
                'key' => 'bookings',
                'label' => __('Bookings'),
                'value' => number_format($activity['bookings']['total']),
                'detail' => $activity['bookings']['cancelled'] > 0 ? __(':count cancelled', ['count' => number_format($activity['bookings']['cancelled'])]) : '',
                'icon' => 'calendar-days',
                'tone' => 'bg-violet-500/10 text-violet-600 dark:text-violet-400',
                'chart' => 'text-violet-500',
                'series' => $activity['bookings']['series'],
                'byService' => $activity['bookings']['byService'],
            ];
        }

        if (isset($activity['orders'])) {
            $metrics[] = [
                'key' => 'orders',
                'label' => __('Revenue'),
                'value' => $activity['orders']['revenue'],
                'detail' => trans_choice(':count order|:count orders', $activity['orders']['total'], ['count' => number_format($activity['orders']['total'])]),
                'icon' => 'banknotes',
                'tone' => 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400',
                'chart' => 'text-emerald-500',
                'series' => $activity['orders']['series'],
                'byService' => [],
            ];
        }

        if (isset($activity['members'])) {
            $metrics[] = [
                'key' => 'members',
                'label' => __('New members'),
                'value' => number_format($activity['members']['total']),
                'detail' => '',
                'icon' => 'user-plus',
                'tone' => 'bg-amber-500/10 text-amber-600 dark:text-amber-400',
                'chart' => 'text-amber-500',
                'series' => $activity['members']['series'],
                'byService' => [],
            ];
        }

        return $metrics;
    }

    public function render(): View
    {
        return $this->view()
            ->title(__('Analytics'))
            ->layout('layouts::admin');
    }

    private function urlDate(string $value): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        return $date?->format('Y-m-d') === $value ? $date : null;
    }

    /**
     * @return array{start: CarbonInterface, end: CarbonInterface}
     */
    private function period(): array
    {
        $start = $this->datesFilter?->getStartDate() ?? now()->subDays(30);
        $end = $this->datesFilter?->getEndDate() ?? now();

        return ['start' => $start->copy()->startOfDay(), 'end' => $end->copy()->endOfDay()];
    }
};
?>

<div class="space-y-6 md:space-y-8">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl">{{ __('Analytics') }}</flux:heading>
            <flux:subheading>{{ __('Visitors and site activity.') }}</flux:subheading>
        </div>
        <div class="flex w-full items-center gap-3 sm:w-auto">
            <flux:icon.loading wire:loading wire:target="datesFilter" class="size-5 shrink-0 text-zinc-400" />
            <div class="ml-4 w-full sm:w-64">
                <flux:date-picker
                    mode="range"
                    wire:model.live="datesFilter"
                    presets="today yesterday thisWeek last7Days thisMonth last30Days last3Months last6Months yearToDate"
                    :max="now()->format('Y-m-d')"
                />
            </div>
        </div>
    </div>

    @if ($this->canConnectGoogle)
        <flux:callout inline icon="chart-bar" color="blue" data-analytics-connect>
            <flux:callout.heading>{{ __('Get more detail from Google Analytics') }}</flux:callout.heading>
            <flux:callout.text>
                {{ __('Add visitors, new users, sessions, top countries and page titles to this page.') }}</flux:callout.text>
            <x-slot name="actions">
                <flux:button
                    :href="route('admin.settings-integrations')"
                    wire:navigate
                    icon:trailing="arrow-right"
                >{{ __('Connect Google') }}</flux:button>
            </x-slot>
        </flux:callout>
    @endif

    @if ($this->google)
        @island(name: 'google', defer: true, always: true)
            @placeholder
                <div class="space-y-6 md:space-y-8" data-google-loading>
                    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        @foreach (range(1, 4) as $card)
                            <flux:card class="flex items-center gap-4">
                                <flux:skeleton animate="shimmer" class="size-12 shrink-0 rounded-xl" />
                                <div class="grid flex-1 gap-2">
                                    <flux:skeleton animate="shimmer" class="h-6 w-16" />
                                    <flux:skeleton animate="shimmer" class="h-4 w-28" />
                                </div>
                            </flux:card>
                        @endforeach
                    </div>
                    <flux:skeleton animate="shimmer" class="aspect-[3/1] w-full rounded-xl" />
                </div>
            @endplaceholder

            <div
                class="space-y-6 transition-opacity md:space-y-8"
                wire:loading.class="opacity-50"
                wire:target="datesFilter"
            >
                @if ($this->report === null)
                    <flux:callout icon="exclamation-triangle" variant="warning">
                        <flux:callout.heading>{{ __('Analytics unavailable') }}</flux:callout.heading>
                        <flux:callout.text>
                            {{ __('Google Analytics did not respond. Check the connection in Settings → Integrations.') }}</flux:callout.text>
                        @can('settings.view')
                            <x-slot name="actions">
                                <flux:button
                                    size="sm"
                                    :href="route('admin.settings-integrations')"
                                    wire:navigate
                                >{{ __('Open integrations') }}</flux:button>
                            </x-slot>
                        @endcan
                    </flux:callout>
                @else
                    @php($totals = $this->report['totals'])

                    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        <flux:card class="flex items-center gap-4">
                            <div class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-sky-500/10 text-sky-600 dark:text-sky-400">
                                <flux:icon name="users" class="size-6" />
                            </div>
                            <div class="min-w-0">
                                <flux:heading
                                    size="xl"
                                    class="tabular-nums"
                                    x-data="countUp"
                                >{{ number_format($totals['activeUsers']) }}</flux:heading>
                                <flux:subheading>{{ __('Active users') }}</flux:subheading>
                            </div>
                        </flux:card>

                        <flux:card class="flex items-center gap-4">
                            <div class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-emerald-500/10 text-emerald-600 dark:text-emerald-400">
                                <flux:icon name="user-plus" class="size-6" />
                            </div>
                            <div class="min-w-0">
                                <flux:heading
                                    size="xl"
                                    class="tabular-nums"
                                    x-data="countUp"
                                >{{ number_format($totals['newUsers']) }}</flux:heading>
                                <flux:subheading>{{ __('New users') }}</flux:subheading>
                            </div>
                        </flux:card>

                        <flux:card class="flex items-center gap-4">
                            <div class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-violet-500/10 text-violet-600 dark:text-violet-400">
                                <flux:icon name="cursor-arrow-rays" class="size-6" />
                            </div>
                            <div class="min-w-0">
                                <flux:heading
                                    size="xl"
                                    class="tabular-nums"
                                    x-data="countUp"
                                >{{ number_format($totals['sessions']) }}</flux:heading>
                                <flux:subheading>{{ __('Sessions') }}</flux:subheading>
                            </div>
                        </flux:card>

                        <flux:card class="flex items-center gap-4">
                            <div class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-amber-500/10 text-amber-600 dark:text-amber-400">
                                <flux:icon name="eye" class="size-6" />
                            </div>
                            <div class="min-w-0">
                                <flux:heading
                                    size="xl"
                                    class="tabular-nums"
                                    x-data="countUp"
                                >{{ number_format($totals['pageViews']) }}</flux:heading>
                                <flux:subheading>{{ __('Page views') }}</flux:subheading>
                            </div>
                        </flux:card>
                    </div>

                    <flux:card class="space-y-4">
                        <flux:heading size="lg">{{ __('Users over time') }}</flux:heading>
                        @if ($this->report['timeseries'] === [])
                            <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No data for this period.') }}</flux:text>
                        @else
                            <flux:chart :value="$this->report['timeseries']" class="aspect-[3/1]">
                                <flux:chart.svg>
                                    <flux:chart.line field="users" class="text-sky-500" curve="smooth" />
                                    <flux:chart.area field="users" class="text-sky-500/15" curve="smooth" />
                                    <flux:chart.axis axis="x" field="date">
                                        <flux:chart.axis.line />
                                        <flux:chart.axis.tick />
                                    </flux:chart.axis>
                                    <flux:chart.axis axis="y">
                                        <flux:chart.axis.grid />
                                        <flux:chart.axis.tick />
                                    </flux:chart.axis>
                                    <flux:chart.cursor />
                                </flux:chart.svg>
                                <flux:chart.tooltip>
                                    <flux:chart.tooltip.heading field="date" :format="['dateStyle' => 'medium']" />
                                    <flux:chart.tooltip.value field="users" :label="__('Users')" />
                                </flux:chart.tooltip>
                            </flux:chart>
                        @endif
                    </flux:card>

                    <div class="grid gap-6 lg:grid-cols-2">
                        <flux:card class="space-y-4">
                            <flux:heading size="lg">{{ __('Top countries') }}</flux:heading>
                            @if ($this->report['countries'] === [])
                                <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No data for this period.') }}</flux:text>
                            @else
                                <div class="divide-y divide-zinc-100 dark:divide-white/10">
                                    @foreach ($this->report['countries'] as $row)
                                        <div
                                            wire:key="country-{{ $loop->index }}"
                                            class="flex items-center justify-between gap-3 py-2.5"
                                        >
                                            <flux:text class="truncate">{{ $row['country'] }}</flux:text>
                                            <flux:text class="font-medium tabular-nums">{{ number_format($row['users']) }}</flux:text>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </flux:card>

                        <flux:card class="space-y-4">
                            <flux:heading size="lg">{{ __('Top pages') }}</flux:heading>
                            @if ($this->report['pages'] === [])
                                <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No data for this period.') }}</flux:text>
                            @else
                                <div class="divide-y divide-zinc-100 dark:divide-white/10">
                                    @foreach ($this->report['pages'] as $row)
                                        <div
                                            wire:key="page-{{ $loop->index }}"
                                            class="flex items-center justify-between gap-3 py-2.5"
                                        >
                                            <div class="min-w-0 flex-1">
                                                <flux:heading
                                                    size="sm"
                                                    class="truncate"
                                                >{{ $row['title'] }}</flux:heading>
                                                <flux:text
                                                    size="sm"
                                                    class="truncate text-zinc-500 dark:text-zinc-400"
                                                >{{ $row['path'] }}</flux:text>
                                            </div>
                                            <flux:text class="font-medium tabular-nums">{{ number_format($row['views']) }}</flux:text>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </flux:card>
                    </div>
                @endif
            </div>
        @endisland
    @endif

    @php($visitors = $this->visitors)

    @unless ($this->google)
        <flux:card
            class="space-y-4 transition-opacity"
            wire:loading.class="opacity-50"
            wire:target="datesFilter"
            data-page-views
        >
            <div class="flex items-baseline justify-between gap-3">
                <flux:heading size="lg">{{ __('Page views') }}</flux:heading>
                <flux:heading
                    size="xl"
                    class="tabular-nums"
                    x-data="countUp"
                >{{ number_format($visitors['views']) }}</flux:heading>
            </div>
            <flux:chart :value="$visitors['series']" class="aspect-[3/1]">
                <flux:chart.svg>
                    <flux:chart.line field="views" class="text-sky-500" curve="smooth" />
                    <flux:chart.area field="views" class="text-sky-500/15" curve="smooth" />
                    <flux:chart.axis axis="x" field="date">
                        <flux:chart.axis.line />
                        <flux:chart.axis.tick />
                    </flux:chart.axis>
                    <flux:chart.axis axis="y">
                        <flux:chart.axis.grid />
                        <flux:chart.axis.tick />
                    </flux:chart.axis>
                    <flux:chart.cursor />
                </flux:chart.svg>
                <flux:chart.tooltip>
                    <flux:chart.tooltip.heading field="date" :format="['dateStyle' => 'medium']" />
                    <flux:chart.tooltip.value field="views" :label="__('Page views')" />
                </flux:chart.tooltip>
            </flux:chart>
        </flux:card>
    @endunless

    <div class="grid gap-6 transition-opacity lg:grid-cols-2" wire:loading.class="opacity-50" wire:target="datesFilter">
        @unless ($this->google)
            <flux:card class="space-y-4" data-top-pages>
                <flux:heading size="lg">{{ __('Top pages') }}</flux:heading>
                @if ($visitors['pages'] === [])
                    <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No page views in this period.') }}</flux:text>
                @else
                    <div class="divide-y divide-zinc-100 dark:divide-white/10">
                        @foreach ($visitors['pages'] as $row)
                            <div
                                wire:key="visited-{{ $loop->index }}"
                                class="flex items-center justify-between gap-3 py-2.5"
                            >
                                <flux:text class="truncate">{{ $row['path'] }}</flux:text>
                                <flux:text class="font-medium tabular-nums">{{ number_format($row['views']) }}</flux:text>
                            </div>
                        @endforeach
                    </div>
                @endif
            </flux:card>
        @endunless

        <flux:card class="space-y-4" data-clicks>
            <flux:heading size="lg">{{ __('Button clicks') }}</flux:heading>
            @if ($visitors['elements'] === [])
                <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No button clicks in this period.') }}</flux:text>
            @else
                <div class="divide-y divide-zinc-100 dark:divide-white/10">
                    @foreach ($visitors['elements'] as $row)
                        <div
                            wire:key="element-{{ $loop->index }}"
                            class="flex items-center justify-between gap-3 py-2.5"
                        >
                            <div class="min-w-0 flex-1">
                                <flux:heading size="sm" class="truncate">{{ $row['label'] }}</flux:heading>
                                <flux:text
                                    size="sm"
                                    class="truncate text-zinc-500 dark:text-zinc-400"
                                >{{ $row['path'] }}</flux:text>
                            </div>
                            <div class="text-end">
                                <flux:text class="font-medium tabular-nums">{{ number_format($row['clicks']) }}</flux:text>
                                <flux:text
                                    size="sm"
                                    class="text-zinc-500 tabular-nums dark:text-zinc-400"
                                >{{ $row['rate'] }}</flux:text>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </flux:card>
    </div>

    @if ($this->metrics !== [])
        <div
            x-data="{ metric: @js($this->metrics[0]['key']) }"
            class="space-y-6 transition-opacity"
            wire:loading.class="opacity-50"
            wire:target="datesFilter"
            data-site-activity
        >
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                @foreach ($this->metrics as $item)
                    <button
                        type="button"
                        wire:key="metric-{{ $item['key'] }}"
                        x-on:click="metric = @js($item['key'])"
                        x-bind:aria-pressed="metric === @js($item['key'])"
                        x-bind:class="metric === @js($item['key']) ? 'border-zinc-800 dark:border-white' : 'border-zinc-200 hover:border-zinc-300 dark:border-white/10 dark:hover:border-white/20'"
                        class="flex items-center gap-4 rounded-xl border bg-white p-6 text-start shadow-xs dark:bg-white/10"
                    >
                        <div class="flex size-12 shrink-0 items-center justify-center rounded-xl {{ $item['tone'] }}">
                            <flux:icon :name="$item['icon']" class="size-6" />
                        </div>
                        <div class="min-w-0">
                            <flux:heading
                                size="xl"
                                class="truncate tabular-nums"
                                x-data="countUp"
                            >{{ $item['value'] }}</flux:heading>
                            <flux:subheading class="truncate">
                                {{ $item['detail'] === '' ? $item['label'] : $item['label'].' · '.$item['detail'] }}
                            </flux:subheading>
                        </div>
                    </button>
                @endforeach
            </div>

            @foreach ($this->metrics as $item)
                <flux:card
                    wire:key="metric-chart-{{ $item['key'] }}"
                    x-show="metric === @js($item['key'])"
                    class="space-y-4"
                    data-activity-chart
                >
                    <flux:heading size="lg">{{ __(':label over time', ['label' => $item['label']]) }}</flux:heading>
                    <flux:chart :value="$item['series']" class="aspect-[3/1]">
                        <flux:chart.svg>
                            <flux:chart.line field="value" class="{{ $item['chart'] }}" curve="none" />
                            <flux:chart.axis axis="x" field="date">
                                <flux:chart.axis.line />
                                <flux:chart.axis.tick />
                            </flux:chart.axis>
                            <flux:chart.axis axis="y">
                                <flux:chart.axis.grid />
                                <flux:chart.axis.tick />
                            </flux:chart.axis>
                            <flux:chart.cursor />
                        </flux:chart.svg>
                        <flux:chart.tooltip>
                            <flux:chart.tooltip.heading field="date" :format="['dateStyle' => 'medium']" />
                            <flux:chart.tooltip.value field="value" :label="$item['label']" />
                        </flux:chart.tooltip>
                    </flux:chart>
                </flux:card>
            @endforeach

            @php($bookings = collect($this->metrics)->firstWhere('key', 'bookings'))
            @if ($bookings !== null)
                <div class="grid gap-6 lg:grid-cols-2">
                    <flux:card class="space-y-4" data-bookings-by-service>
                        <flux:heading size="lg">{{ __('Bookings by service') }}</flux:heading>
                        @if ($bookings['byService'] === [])
                            <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No bookings in this period.') }}</flux:text>
                        @else
                            <div class="divide-y divide-zinc-100 dark:divide-white/10">
                                @foreach ($bookings['byService'] as $row)
                                    <div
                                        wire:key="service-{{ $loop->index }}"
                                        class="flex items-center justify-between gap-3 py-2.5"
                                    >
                                        <flux:text class="truncate">{{ $row['name'] }}</flux:text>
                                        <flux:text class="font-medium tabular-nums">{{ number_format($row['count']) }}</flux:text>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </flux:card>
                </div>
            @endif
        </div>
    @endif
</div>

@section('header-content')
    <flux:breadcrumbs>
        <flux:breadcrumbs.item class="pl-3 md:pl-0">{{ __('Analytics') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>
@endsection
