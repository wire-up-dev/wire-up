<?php

declare(strict_types=1);

use App\Enums\ActivityArea;
use App\Enums\BookingStatus;
use App\Enums\OrderStatus;
use App\Models\Activity;
use App\Models\Booking;
use App\Models\Media;
use App\Models\Order;
use App\Models\Page;
use App\Models\PageView;
use App\Models\Record;
use App\Models\RecordType;
use App\Models\Role;
use App\Models\Submission;
use App\Models\User;
use App\Services\BookingService;
use App\Services\SettingsService;
use App\Services\SiteActivity;
use App\Services\StripeService;
use App\Services\SystemHealth;
use App\Services\VisitorCounter;
use Carbon\CarbonInterface;
use Flux\DateRange;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Livewire\Attributes\Computed;
use Livewire\Component;

return new class extends Component
{
    public ?DateRange $datesFilter = null;

    public function mount(): void
    {
        $this->datesFilter = new DateRange(now()->subDays(30)->startOfDay(), now()->endOfDay());
    }

    /**
     * @return array{showsWarnings: bool, schedulerRunning: bool, schedulerLastRan: ?CarbonInterface, waitingJobs: int, failedJobs: int}
     */
    #[Computed]
    public function health(): array
    {
        $health = resolve(SystemHealth::class);

        return [
            'showsWarnings' => ! app()->environment('local'),
            'schedulerRunning' => $health->schedulerIsRunning(),
            'schedulerLastRan' => $health->schedulerLastRan(),
            'waitingJobs' => $health->waitingJobs(),
            'failedJobs' => $health->failedJobsThisWeek(),
        ];
    }

    public function dismissFailedJobs(): void
    {
        $this->authorize(Role::DEVELOPER);

        resolve(SystemHealth::class)->dismissFailedJobs();

        unset($this->health);
    }

    #[Computed]
    public function mailConfigured(): bool
    {
        return SettingsService::current()->mailConfigured();
    }

    /**
     * @return array<int, array{key: string, name: string, icon: string, total: int, published: int}>
     */
    #[Computed]
    public function recordTypeStats(): array
    {
        $totals = Record::query()
            ->selectRaw('record_type_id, count(*) as total')
            ->groupBy('record_type_id')
            ->pluck('total', 'record_type_id');

        $published = Record::query()
            ->published()
            ->selectRaw('record_type_id, count(*) as total')
            ->groupBy('record_type_id')
            ->pluck('total', 'record_type_id');

        return RecordType::ordered()
            ->map(fn (RecordType $type): array => [
                'key' => $type->key,
                'name' => $type->name,
                'icon' => $type->icon,
                'total' => (int) ($totals[$type->id] ?? 0),
                'published' => (int) ($published[$type->id] ?? 0),
            ])
            ->all();
    }

    #[Computed]
    public function publishedContentCount(): int
    {
        return Record::query()->published()->count() + Page::query()->published()->count();
    }

    /**
     * @return array{count: int, bytes: int}
     */
    #[Computed]
    public function mediaStats(): array
    {
        return [
            'count' => Media::query()->count(),
            'bytes' => (int) Media::query()->sum('size'),
        ];
    }

    #[Computed]
    public function unreadMessages(): int
    {
        return Submission::unreadCount();
    }

    #[Computed]
    public function showsInbox(): bool
    {
        return Submission::inboxInUse();
    }

    #[Computed]
    public function showsOrders(): bool
    {
        return resolve(StripeService::class)->configured() || Order::query()->exists();
    }

    /**
     * @return Collection<int, Order>
     */
    #[Computed]
    public function latestOrders(): Collection
    {
        return Order::query()->whereIn('status', [OrderStatus::PAID, OrderStatus::FULFILLED, OrderStatus::REFUNDED])->latest('paid_at')->limit(5)->get();
    }

    #[Computed]
    public function showsBookings(): bool
    {
        return resolve(BookingService::class)->isOpen() || Booking::hasAny();
    }

    /**
     * @return Collection<int, Booking>
     */
    #[Computed]
    public function upcomingBookings(): Collection
    {
        return Booking::query()->where('status', BookingStatus::CONFIRMED)->where('ends_at', '>=', now())->oldest('starts_at')->limit(5)->get();
    }

    #[Computed]
    public function revenueThisMonth(): int
    {
        return (int) Order::query()
            ->whereIn('status', [OrderStatus::PAID, OrderStatus::FULFILLED, OrderStatus::REFUNDED])
            ->where('currency', SettingsService::current()->currency())
            ->where('paid_at', '>=', now()->startOfMonth())
            ->selectRaw('COALESCE(SUM(total_amount - refunded_amount), 0) as revenue')
            ->value('revenue');
    }

    /**
     * @return Collection<int, Submission>
     */
    #[Computed]
    public function latestMessages(): Collection
    {
        return Submission::query()->latest()->limit(5)->get();
    }

    /**
     * @return Collection<int, User>
     */
    #[Computed]
    public function onlineUsers(): Collection
    {
        return User::query()
            ->visibleToViewer()
            ->whereNotNull('last_seen_at')
            ->where('last_seen_at', '>=', now()->subMinutes(15))
            ->latest('last_seen_at')
            ->limit(8)
            ->get();
    }

    #[Computed]
    public function visitorsOnline(): int
    {
        return VisitorCounter::current()->onlineNow();
    }

    /**
     * @return array{published: list<array{date: string, value: int|float}>, messages: list<array{date: string, value: int|float}>, media: list<array{date: string, value: int|float}>, views: list<array{date: string, value: int|float}>}
     */
    #[Computed]
    public function trends(): array
    {
        $from = now()->subDays(6)->startOfDay();
        $until = now()->endOfDay();
        $once = fn (?CarbonInterface $moment): array => [$moment, 1];

        $published = Page::query()->published()->where('published_at', '>=', $from)->pluck('published_at')
            ->merge(Record::query()->published()->where('published_at', '>=', $from)->pluck('published_at'))
            ->map($once);

        return [
            'published' => SiteActivity::series($from, $until, $published),
            'messages' => SiteActivity::series($from, $until, Submission::query()->where('created_at', '>=', $from)->pluck('created_at')->map($once)),
            'media' => SiteActivity::series($from, $until, Media::query()->where('created_at', '>=', $from)->pluck('created_at')->map($once)),
            'views' => SiteActivity::series($from, $until, PageView::query()->where('day', '>=', $from->toDateString())->get(['day', 'views'])->map(fn (PageView $row): array => [$row->day, $row->views])),
        ];
    }

    /**
     * @return array<int, array{title: string, type: string, updated: CarbonInterface, url: string, status: App\Enums\ContentStatus, editor: string|null}>
     */
    #[Computed]
    public function recentActivity(): array
    {
        $records = Record::query()
            ->with(['recordType', 'editor.role', 'translations'])
            ->latest('updated_at')
            ->limit(8)
            ->get()
            ->map(fn (Record $record): array => [
                'title' => $record->title !== '' ? $record->title : (string) __('Untitled'),
                'type' => $record->recordType->name,
                'updated' => $record->updated_at,
                'url' => route('admin.records-edit', [$record->recordType, $record]),
                'status' => $record->computed_status,
                'editor' => $record->editor?->visibleName(),
            ])
            ->all();

        $pages = Page::query()
            ->with(['editor.role', 'translations'])
            ->latest('updated_at')
            ->limit(8)
            ->get()
            ->map(fn (Page $page): array => [
                'title' => $page->title !== '' ? $page->title : (string) __('Untitled'),
                'type' => (string) __('Page'),
                'updated' => $page->updated_at,
                'url' => route('admin.pages-edit', $page),
                'status' => $page->computed_status,
                'editor' => $page->editor?->visibleName(),
            ])
            ->all();

        $items = [...$records, ...$pages];

        usort($items, fn (array $a, array $b): int => $b['updated'] <=> $a['updated']);

        return array_slice($items, 0, 8);
    }

    /**
     * @return Collection<int, Activity>
     */
    #[Computed]
    public function latestActivity(): Collection
    {
        return Activity::query()
            ->with(['user.role', 'impersonator.role', 'subject' => fn (MorphTo $subject): MorphTo => $subject->morphWith([Record::class => ['recordType']])])
            ->whereNotIn('event', ActivityArea::SIGN_INS->events())
            ->latest('id')
            ->limit(8)
            ->get();
    }

    #[Computed]
    public function hasMultipleStaff(): bool
    {
        $staffRoleIds = Role::query()->get()
            ->filter(fn (Role $role): bool => $role->canAccessAdmin())
            ->pluck('id');

        return User::query()->whereIn('role_id', $staffRoleIds)->count() > 1;
    }

    /**
     * @return array{records: int, pages: int, messages: int, users: int}
     */
    #[Computed]
    public function newInPeriod(): array
    {
        ['start' => $start, 'end' => $end] = $this->period();

        return [
            'records' => Record::query()->whereBetween('created_at', [$start, $end])->count(),
            'pages' => Page::query()->whereBetween('created_at', [$start, $end])->count(),
            'messages' => Submission::query()->whereBetween('created_at', [$start, $end])->count(),
            'users' => User::query()->whereBetween('created_at', [$start, $end])->count(),
        ];
    }

    public function render(): View
    {
        return $this->view()
            ->title(__('Dashboard'))
            ->layout('layouts::admin');
    }

    /**
     * @return array{start: CarbonInterface, end: CarbonInterface}
     */
    private function period(): array
    {
        $start = $this->datesFilter?->getStartDate() ?? now()->subCentury();
        $end = $this->datesFilter?->getEndDate() ?? now();

        return ['start' => $start->copy()->startOfDay(), 'end' => $end->copy()->endOfDay()];
    }
};
?>

<div class="space-y-6 md:space-y-8">
    @php
        $new = $this->newInPeriod();
    @endphp

    @can('settings.edit')
        @unless ($this->mailConfigured)
            <flux:callout inline icon="exclamation-triangle" color="amber">
                <flux:callout.heading>{{ __('No email provider is set up') }}</flux:callout.heading>
                <flux:callout.text>
                    {{ __('Nothing your site sends will reach anyone — invitations, contact form notifications and password resets are all written to a log file instead of being delivered.') }}
                </flux:callout.text>
                <x-slot name="actions">
                    <flux:button
                        :href="route('admin.settings-integrations')"
                        wire:navigate
                    >{{ __('Set up email') }}</flux:button>
                </x-slot>
            </flux:callout>
        @endunless
    @endcan

    @can('developer')
        @php($health = $this->health())
        @if ($health['showsWarnings'] && ! $health['schedulerRunning'])
            <flux:callout inline icon="clock" color="amber">
                <flux:callout.heading>{{ __('The scheduler isn’t running') }}</flux:callout.heading>
                <flux:callout.text>
                    {{ __('Backups, update checks and releasing stock from abandoned checkouts need a cron entry that runs php artisan schedule:run every minute.') }} {{ $health['schedulerLastRan'] ? __('It last ran :time.', ['time' => $health['schedulerLastRan']->diffForHumans()]) : __('It has never run.') }}
                </flux:callout.text>
            </flux:callout>
        @endif

        @if ($health['showsWarnings'] && $health['waitingJobs'] > 0)
            <flux:callout inline icon="inbox-stack" color="amber">
                <flux:callout.heading>
                    {{ trans_choice('{1} :count email or webhook is waiting|[2,*] :count emails and webhooks are waiting', $health['waitingJobs'], ['count' => $health['waitingJobs']]) }}</flux:callout.heading>
                <flux:callout.text>
                    {{ __('They have waited over 15 minutes. Start a queue worker with php artisan queue:work.') }}</flux:callout.text>
            </flux:callout>
        @endif

        @if ($health['failedJobs'] > 0)
            <flux:callout inline icon="exclamation-triangle" color="red">
                <flux:callout.heading>
                    {{ trans_choice('{1} :count background task failed this week|[2,*] :count background tasks failed this week', $health['failedJobs'], ['count' => $health['failedJobs']]) }}</flux:callout.heading>
                <x-slot name="actions">
                    <flux:button wire:click="dismissFailedJobs" variant="ghost">{{ __('Dismiss') }}</flux:button>
                    <flux:button
                        :href="route('admin.settings-errors')"
                        wire:navigate
                    >{{ __('See errors') }}</flux:button>
                </x-slot>
            </flux:callout>
        @endif
    @endcan

    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl">{{ __('Welcome back, :name', ['name' => auth()->user()->name]) }}</flux:heading>
            <flux:subheading>{{ __("Here's what's happening across your site.") }}</flux:subheading>
        </div>
        <div class="flex w-full items-center gap-3 sm:w-auto">
            <flux:icon.loading wire:loading wire:target="datesFilter" class="size-5 shrink-0 text-zinc-400" />
            <div class="ml-4 w-full sm:w-64">
                <flux:date-picker
                    mode="range"
                    wire:model.live="datesFilter"
                    presets="today yesterday thisWeek last7Days thisMonth last30Days last3Months last6Months yearToDate allTime"
                    :max="now()->format('Y-m-d')"
                />
            </div>
        </div>
    </div>

    @can('settings.edit')
        @inject('wireupUpdates', 'App\Services\UpdateService')
        @if ($wireupUpdates->updateAvailable())
            <flux:callout inline icon="arrow-down-tray" color="cyan">
                <flux:callout.heading>
                    {{ __('Update available: :tag', ['tag' => (string) $wireupUpdates->latestVersion()]) }}</flux:callout.heading>
                <x-slot name="actions">
                    <flux:button
                        :href="route('admin.settings-updates')"
                        wire:navigate
                    >{{ __('Review and update') }}</flux:button>
                </x-slot>
            </flux:callout>
        @endif
    @endcan

    @island
        @php($showsUnreadMessages = $this->showsInbox && auth()->user()?->can('inbox.view'))
        <div @class(['grid gap-4 sm:grid-cols-2', 'xl:grid-cols-4' => $showsUnreadMessages, 'xl:grid-cols-3' => ! $showsUnreadMessages])>
            @php($media = $this->mediaStats())
            @php($trends = $this->trends())
            <flux:card class="relative flex items-center gap-4 overflow-hidden pb-10">
                <div class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-sky-500/10 text-sky-600 dark:text-sky-400">
                    <flux:icon name="document-check" class="size-6" />
                </div>
                <div class="min-w-0">
                    <flux:heading
                        size="xl"
                        class="tabular-nums"
                        x-data="countUp"
                    >{{ number_format($this->publishedContentCount) }}</flux:heading>
                    <flux:subheading>{{ __('Published items') }}</flux:subheading>
                </div>
                <x-admin.sparkline :points="$trends['published']" :label="__('Published')" />
            </flux:card>

            @if ($showsUnreadMessages)
                <a href="{{ route('admin.inbox-index') }}" wire:navigate class="block">
                    <flux:card class="relative flex h-full items-center gap-4 overflow-hidden pb-10 transition hover:shadow-md">
                        <div class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-amber-500/10 text-amber-600 dark:text-amber-400">
                            <flux:icon name="envelope" class="size-6" />
                        </div>
                        <div class="min-w-0">
                            <flux:heading
                                size="xl"
                                class="tabular-nums"
                                x-data="countUp"
                            >{{ number_format($this->unreadMessages) }}</flux:heading>
                            <flux:subheading>{{ __('Unread messages') }}</flux:subheading>
                        </div>
                        <x-admin.sparkline
                            :points="$trends['messages']"
                            :label="__('Messages received')"
                            tone="amber"
                        />
                    </flux:card>
                </a>
            @endif

            <flux:card class="relative flex items-center gap-4 overflow-hidden pb-10">
                <div class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-violet-500/10 text-violet-600 dark:text-violet-400">
                    <flux:icon name="photo" class="size-6" />
                </div>
                <div class="min-w-0">
                    <flux:heading
                        size="xl"
                        class="tabular-nums"
                        x-data="countUp"
                    >{{ \Illuminate\Support\Number::fileSize($media['bytes'], precision: 1) }}</flux:heading>
                    <flux:subheading>{{ trans_choice(':count file|:count files', $media['count'], ['count' => number_format($media['count'])]) }}</flux:subheading>
                </div>
                <x-admin.sparkline :points="$trends['media']" :label="__('Uploads')" tone="violet" />
            </flux:card>

            <flux:card class="relative flex items-center gap-4 overflow-hidden pb-10">
                <div class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-emerald-500/10 text-emerald-600 dark:text-emerald-400">
                    <flux:icon name="users" class="size-6" />
                </div>
                <div class="min-w-0">
                    <flux:heading
                        size="xl"
                        class="tabular-nums"
                        x-data="countUp"
                    >{{ number_format($this->onlineUsers->count() + $this->visitorsOnline) }}</flux:heading>
                    <flux:subheading>{{ __('Online now') }}</flux:subheading>
                </div>
                <x-admin.sparkline :points="$trends['views']" :label="__('Page views')" tone="emerald" />
            </flux:card>
        </div>
    @endisland

    <div class="grid gap-6 lg:grid-cols-3">
        @island
            <div class="space-y-6 lg:col-span-2">
                <flux:card class="space-y-4">
                    <flux:heading size="lg">{{ __('Content') }}</flux:heading>
                    <div class="grid gap-3 sm:grid-cols-2">
                        @foreach ($this->recordTypeStats as $stat)
                            @can('records.'.$stat['key'].'.view')
                                <a
                                    href="{{ route('admin.records-index', $stat['key']) }}"
                                    wire:navigate
                                    wire:key="stat-{{ $stat['key'] }}"
                                    class="flex items-center gap-3 rounded-xl border border-zinc-200 p-3 transition hover:bg-zinc-50 dark:border-white/10 dark:hover:bg-white/5"
                                >
                                    <flux:icon :name="$stat['icon']" class="size-5 shrink-0 text-zinc-400" />
                                    <div class="min-w-0 flex-1">
                                        <flux:heading size="sm" class="truncate">{{ $stat['name'] }}</flux:heading>
                                        <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400">
                                            {{ __(':published live', ['published' => number_format($stat['published'])]) }} · {{ __(':total total', ['total' => number_format($stat['total'])]) }}
                                        </flux:text>
                                    </div>
                                </a>
                            @endcan
                        @endforeach

                        @can('pages.view')
                            <a
                                href="{{ route('admin.pages-index') }}"
                                wire:navigate
                                class="flex items-center gap-3 rounded-xl border border-zinc-200 p-3 transition hover:bg-zinc-50 dark:border-white/10 dark:hover:bg-white/5"
                            >
                                <flux:icon name="document" class="size-5 shrink-0 text-zinc-400" />
                                <div class="min-w-0 flex-1">
                                    <flux:heading size="sm" class="truncate">{{ __('Pages') }}</flux:heading>
                                    <flux:text
                                        size="sm"
                                        class="text-zinc-500 dark:text-zinc-400"
                                    >{{ __(':count total', ['count' => number_format(\App\Models\Page::query()->count())]) }}</flux:text>
                                </div>
                            </a>
                        @endcan
                    </div>
                </flux:card>

                @can('activity.view')
                    <flux:card class="space-y-4">
                        <div class="flex items-center justify-between">
                            <flux:heading size="lg">{{ __('Recent activity') }}</flux:heading>
                            <flux:button
                                size="sm"
                                variant="ghost"
                                inset
                                :href="route('admin.settings-activity')"
                                wire:navigate
                            >{{ __('View all') }}</flux:button>
                        </div>
                        @if ($this->latestActivity->isEmpty())
                            <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('Nothing yet.') }}</flux:text>
                        @else
                            <div class="divide-y divide-zinc-100 dark:divide-white/5">
                                @foreach ($this->latestActivity as $activity)
                                    <div
                                        wire:key="log-{{ $activity->id }}"
                                        class="flex items-center gap-3 py-2.5 first:pt-0 last:pb-0"
                                    >
                                        <flux:icon
                                            :name="$activity->event->area()->icon()"
                                            variant="mini"
                                            class="shrink-0 text-zinc-400"
                                        />
                                        <div class="min-w-0 flex-1">
                                            <flux:heading size="sm" class="truncate">
                                                @if ($activity->subjectUrl() !== null)
                                                    <a
                                                        href="{{ $activity->subjectUrl() }}"
                                                        wire:navigate
                                                        class="hover:underline"
                                                    >{{ $activity->subject_label }}</a>
                                                @else
                                                    {{ $activity->subject_label ?? $activity->event->label() }}
                                                @endif
                                            </flux:heading>
                                            <flux:text size="sm" class="truncate text-zinc-500 dark:text-zinc-400">
                                                {{ implode(' · ', array_filter([$activity->subject_label !== null ? $activity->event->label() : null, $activity->actorName(), $activity->created_at->diffForHumans()])) }}
                                            </flux:text>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </flux:card>
                @else
                    <flux:card class="space-y-4">
                        <flux:heading size="lg">{{ __('Recent activity') }}</flux:heading>
                        @if (empty($this->recentActivity))
                            <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('Nothing edited yet.') }}</flux:text>
                        @else
                            <div class="divide-y divide-zinc-100 dark:divide-white/5">
                                @foreach ($this->recentActivity as $item)
                                    <a
                                        href="{{ $item['url'] }}"
                                        wire:navigate
                                        wire:key="activity-{{ $item['url'] }}"
                                        class="flex items-center gap-3 py-2.5 first:pt-0 last:pb-0"
                                    >
                                        <div class="min-w-0 flex-1">
                                            <flux:heading size="sm" class="truncate">{{ $item['title'] }}</flux:heading>
                                            <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400">
                                                {{ $item['type'] }} · {{ $item['updated']?->diffForHumans() }}
                                                @if ($this->hasMultipleStaff && $item['editor']) ·{{ __('by :name', ['name' => $item['editor']]) }}@endif
                                            </flux:text>
                                        </div>
                                        <x-admin.status-badge :color="$item['status']->color()">
                                            {{ $item['status']->label() }}</x-admin.status-badge>
                                    </a>
                                @endforeach
                            </div>
                        @endif
                    </flux:card>
                @endcan
            </div>
        @endisland

        <div class="space-y-6">
            @island
                @can('inbox.view')
                    @if ($this->showsInbox)
                        <flux:card class="space-y-4">
                            <div class="flex items-center justify-between">
                                <flux:heading size="lg">{{ __('Latest messages') }}</flux:heading>
                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    inset
                                    :href="route('admin.inbox-index')"
                                    wire:navigate
                                >{{ __('View all') }}</flux:button>
                            </div>
                            @if ($this->latestMessages->isEmpty())
                                <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No messages yet.') }}</flux:text>
                            @else
                                <div class="divide-y divide-zinc-100 dark:divide-white/5">
                                    @foreach ($this->latestMessages as $message)
                                        <a
                                            href="{{ route('admin.inbox-show', $message) }}"
                                            wire:navigate
                                            wire:key="msg-{{ $message->id }}"
                                            class="flex items-start gap-3 py-2.5 first:pt-0 last:pb-0"
                                        >
                                            <div class="min-w-0 flex-1">
                                                <div class="flex items-center gap-1">
                                                    <flux:heading
                                                        size="sm"
                                                        class="truncate"
                                                    >{{ $message->name ?: ($message->email ?: __('Anonymous')) }}</flux:heading>
                                                    <span
                                                        @class([
                                                            'shrink-0 rounded-full',
                                                            'size-2 bg-sky-500 animate-pulse' => $message->read_at === null,
                                                        ])
                                                    ></span>
                                                </div>
                                                <flux:text
                                                    size="sm"
                                                    class="truncate"
                                                >{{ $message->subject ?: \Illuminate\Support\Str::limit(strip_tags((string) $message->message), 40) }}</flux:text>
                                            </div>
                                            <flux:text
                                                size="sm"
                                                class="shrink-0"
                                                variant="subtle"
                                            >{{ $message->created_at->diffForHumans(short: true) }}</flux:text>
                                        </a>
                                    @endforeach
                                </div>
                            @endif
                        </flux:card>
                    @endif
                @endcan

                @can('bookings.view')
                    @if ($this->showsBookings)
                        @php
                            $bookingZone = resolve(\App\Services\BookingService::class)->timezone();
                        @endphp
                        <flux:card class="space-y-4" data-upcoming-bookings>
                            <div class="flex items-center justify-between">
                                <flux:heading size="lg">{{ __('Upcoming bookings') }}</flux:heading>
                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    inset
                                    :href="route('admin.bookings-index')"
                                    wire:navigate
                                >{{ __('View all') }}</flux:button>
                            </div>
                            @if ($this->upcomingBookings->isEmpty())
                                <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No upcoming bookings.') }}</flux:text>
                            @else
                                <div class="divide-y divide-zinc-100 dark:divide-white/5">
                                    @foreach ($this->upcomingBookings as $booking)
                                        <a
                                            href="{{ route('admin.bookings-show', $booking) }}"
                                            wire:navigate
                                            wire:key="booking-{{ $booking->id }}"
                                            class="flex items-center gap-3 py-2.5 first:pt-0 last:pb-0"
                                        >
                                            <div class="min-w-0 flex-1">
                                                <flux:heading
                                                    size="sm"
                                                    class="truncate"
                                                >{{ $booking->label() }}</flux:heading>
                                                <flux:text
                                                    size="sm"
                                                    class="truncate"
                                                >{{ $booking->service_name }}</flux:text>
                                            </div>
                                            <flux:text
                                                size="sm"
                                                class="shrink-0 tabular-nums"
                                            >{{ $booking->starts_at->setTimezone($bookingZone)->locale(app()->getLocale())->isoFormat('ddd D MMM, LT') }}</flux:text>
                                        </a>
                                    @endforeach
                                </div>
                            @endif
                        </flux:card>
                    @endif
                @endcan

                @can('orders.view')
                    @if ($this->showsOrders)
                        @php
                            $shop = resolve(\App\Services\ShopService::class);
                        @endphp
                        <flux:card class="space-y-4">
                            <div class="flex items-center justify-between">
                                <div>
                                    <flux:heading size="lg">{{ __('Latest orders') }}</flux:heading>
                                    <flux:text size="sm">{{ __(':amount this month', ['amount' => $shop->formatMinor($this->revenueThisMonth)]) }}</flux:text>
                                </div>
                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    inset
                                    :href="route('admin.orders-index')"
                                    wire:navigate
                                >{{ __('View all') }}</flux:button>
                            </div>
                            @if ($this->latestOrders->isEmpty())
                                <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No orders yet.') }}</flux:text>
                            @else
                                <div class="divide-y divide-zinc-100 dark:divide-white/5">
                                    @foreach ($this->latestOrders as $order)
                                        <a
                                            href="{{ route('admin.orders-show', $order) }}"
                                            wire:navigate
                                            wire:key="order-{{ $order->id }}"
                                            class="flex items-center gap-3 py-2.5 first:pt-0 last:pb-0"
                                        >
                                            <div class="min-w-0 flex-1">
                                                <flux:heading
                                                    size="sm"
                                                    class="truncate"
                                                >{{ $order->name ?: ($order->email ?: $order->reference) }}</flux:heading>
                                                <flux:text size="sm">{{ $order->status->label() }}</flux:text>
                                            </div>
                                            <flux:text
                                                size="sm"
                                                class="shrink-0 tabular-nums"
                                            >{{ $shop->formatMinor($order->total_amount, $order->currency) }}</flux:text>
                                        </a>
                                    @endforeach
                                </div>
                            @endif
                        </flux:card>
                    @endif
                @endcan

                @can('users.view')
                    <flux:card class="space-y-4">
                        <flux:heading size="lg">{{ __('Users online') }}</flux:heading>
                        @if ($this->onlineUsers->isEmpty())
                            <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No one else is online.') }}</flux:text>
                        @else
                            <div class="flex flex-col gap-3">
                                @foreach ($this->onlineUsers as $user)
                                    <div class="flex items-center gap-3" wire:key="online-{{ $user->id }}">
                                        <flux:avatar size="sm" :name="$user->name" :src="$user->photo_url" />
                                        <div class="min-w-0 flex-1">
                                            <flux:heading size="sm" class="truncate">{{ $user->name }}</flux:heading>
                                            <flux:text
                                                size="sm"
                                                class="text-zinc-500 dark:text-zinc-400"
                                            >{{ $user->last_seen_at?->diffForHumans() }}</flux:text>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </flux:card>
                @endcan
            @endisland

            <flux:card class="space-y-4">
                <flux:heading size="lg">{{ __('New this period') }}</flux:heading>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <flux:heading size="lg" class="tabular-nums">{{ number_format($new['records']) }}</flux:heading>
                        <flux:subheading>{{ __('Records') }}</flux:subheading>
                    </div>
                    <div>
                        <flux:heading size="lg" class="tabular-nums">{{ number_format($new['pages']) }}</flux:heading>
                        <flux:subheading>{{ __('Pages') }}</flux:subheading>
                    </div>
                    @if ($this->showsInbox)
                        <div>
                            <flux:heading
                                size="lg"
                                class="tabular-nums"
                            >{{ number_format($new['messages']) }}</flux:heading>
                            <flux:subheading>{{ __('Messages') }}</flux:subheading>
                        </div>
                    @endif
                    <div>
                        <flux:heading size="lg" class="tabular-nums">{{ number_format($new['users']) }}</flux:heading>
                        <flux:subheading>{{ __('Users') }}</flux:subheading>
                    </div>
                </div>
            </flux:card>
        </div>
    </div>
</div>

@section('header-content')
    <flux:breadcrumbs>
        <flux:breadcrumbs.item class="pl-3 md:pl-0">{{ __('Dashboard') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>
@endsection
