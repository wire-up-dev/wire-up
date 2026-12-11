<?php

declare(strict_types=1);

use App\Models\Booking;
use App\Models\Category;
use App\Models\Page;
use App\Models\Record;
use App\Models\RecordType;
use App\Models\Submission;
use App\Models\User;
use App\Services\BookingService;
use App\Services\GoogleAnalyticsDataService;
use App\Services\RecentlyVisited;
use App\Services\UserGuard;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;

return new class extends Component
{
    private const int PER_GROUP = 5;

    public string $query = '';

    public string $here = '';

    /**
     * @return array<int, array{heading: string, items: array<int, array{label: string, description: string, icon: string, url: string}>}>
     */
    #[Computed]
    public function groups(): array
    {
        $term = mb_trim($this->query);

        $groups = [
            ['heading' => __('Recent'), 'items' => $this->recent($term)],
            ['heading' => __('Pages'), 'items' => $this->pages($term)],
            ...$this->recordGroups($term),
            ['heading' => __('Categories'), 'items' => $this->categories($term)],
            ['heading' => __('Bookings'), 'items' => $this->bookings($term)],
            ['heading' => __('Users'), 'items' => $this->users($term)],
            ['heading' => __('Actions'), 'items' => $this->matching($this->actions(), $term)],
            ['heading' => __('Go to'), 'items' => $this->matching($this->places(), $term)],
        ];

        return array_values(array_filter($groups, fn (array $group): bool => $group['items'] !== []));
    }

    public function saveAppearance(string $appearance): void
    {
        validator(['appearance' => $appearance], ['appearance' => ['required', Rule::in(['light', 'dark'])]])->validate();

        $user = auth()->user();

        if ($user instanceof User) {
            $user->update(['metadata' => [...$user->metadata ?? [], 'appearance' => $appearance]]);
        }
    }

    public function render(): View
    {
        return $this->view();
    }

    /**
     * @return array<int, array{label: string, description: string, icon: string, url: string}>
     */
    private function recent(string $term): array
    {
        if ($term !== '') {
            return [];
        }

        return collect(resolve(RecentlyVisited::class)->models((int) auth()->id()))
            ->filter(fn (Page|Record|User|Category $model): bool => $this->canEdit($model))
            ->map(fn (Page|Record|User|Category $model): array => $this->recentItem($model))
            ->reject(fn (array $item): bool => parse_url($item['url'], PHP_URL_PATH) === $this->here)
            ->take(self::PER_GROUP)
            ->values()
            ->all();
    }

    private function canEdit(Page|Record|User|Category $model): bool
    {
        $user = auth()->user();

        return match (true) {
            $model instanceof Page => (bool) $user?->can('pages.edit'),
            $model instanceof Record => (bool) $user?->can("records.{$model->recordType->key}.edit"),
            $model instanceof User => (bool) $user?->can('users.edit') && resolve(UserGuard::class)->canManage($user, $model),
            default => (bool) $user?->can('categories.edit'),
        };
    }

    /**
     * @return array{label: string, description: string, icon: string, url: string}
     */
    private function recentItem(Page|Record|User|Category $model): array
    {
        return match (true) {
            $model instanceof Page => ['label' => $model->title ?: __('Untitled'), 'description' => __('Page'), 'icon' => 'document', 'url' => route('admin.pages-edit', $model)],
            $model instanceof Record => ['label' => $model->title ?: __('Untitled'), 'description' => Str::singular($model->recordType->name), 'icon' => 'rectangle-stack', 'url' => route('admin.records-edit', [$model->recordType, $model])],
            $model instanceof User => ['label' => $model->name ?: $model->email, 'description' => __('User'), 'icon' => 'user', 'url' => route('admin.users-edit', $model)],
            default => ['label' => $model->name ?: __('Untitled'), 'description' => __('Category'), 'icon' => 'tag', 'url' => route('admin.categories-edit', $model)],
        };
    }

    /**
     * @return array<int, array{label: string, description: string, icon: string, url: string}>
     */
    private function pages(string $term): array
    {
        if ($term === '' || ! auth()->user()?->can('pages.view')) {
            return [];
        }

        return Page::query()
            ->with(['translations', 'slugs'])
            ->whereTranslationLike('title', $term)
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (Page $page): array => [
                'label' => $page->title ?: __('Untitled'),
                'description' => $page->isLiveInLocale() ? __('Published') : __('Draft'),
                'icon' => 'document',
                'url' => route('admin.pages-edit', $page),
            ])
            ->all();
    }

    /**
     * @return array<int, array{heading: string, items: array<int, array{label: string, description: string, icon: string, url: string}>}>
     */
    private function recordGroups(string $term): array
    {
        if ($term === '') {
            return [];
        }

        return RecordType::ordered()
            ->filter(fn (RecordType $type): bool => (bool) auth()->user()?->can("records.{$type->key}.view"))
            ->map(fn (RecordType $type): array => [
                'heading' => $type->name,
                'items' => $this->records($type, $term),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{label: string, description: string, icon: string, url: string}>
     */
    private function records(RecordType $type, string $term): array
    {
        return Record::query()
            ->with('translations')
            ->where('record_type_id', $type->id)
            ->matchingSearch($term, $type)
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (Record $record): array => [
                'label' => $record->title ?: __('Untitled'),
                'description' => $record->isLiveInLocale() ? __('Published') : __('Draft'),
                'icon' => 'rectangle-stack',
                'url' => route('admin.records-edit', [$type, $record]),
            ])
            ->all();
    }

    /**
     * @return array<int, array{label: string, description: string, icon: string, url: string}>
     */
    private function categories(string $term): array
    {
        if ($term === '' || ! auth()->user()?->can('categories.view')) {
            return [];
        }

        return Category::query()
            ->with('translations')
            ->whereTranslationLike('name', $term)
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (Category $category): array => [
                'label' => $category->name ?: __('Untitled'),
                'description' => __('Category'),
                'icon' => 'tag',
                'url' => route('admin.categories-edit', $category),
            ])
            ->all();
    }

    /**
     * @return array<int, array{label: string, description: string, icon: string, url: string}>
     */
    private function bookings(string $term): array
    {
        if ($term === '' || ! auth()->user()?->can('bookings.view')) {
            return [];
        }

        $service = resolve(BookingService::class);

        return Booking::query()
            ->where(fn (Builder $inner): Builder => $inner->whereLike('name', "%{$term}%")->orWhereLike('email', "%{$term}%")->orWhereLike('reference', "%{$term}%"))
            ->latest('starts_at')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (Booking $booking): array => [
                'label' => $booking->label(),
                'description' => $service->formatTime($booking->starts_at, $service->timezone(), app()->getLocale()),
                'icon' => 'calendar-days',
                'url' => route('admin.bookings-show', $booking),
            ])
            ->all();
    }

    /**
     * @return array<int, array{label: string, description: string, icon: string, url: string}>
     */
    private function users(string $term): array
    {
        if ($term === '' || ! auth()->user()?->can('users.view')) {
            return [];
        }

        return User::query()
            ->where(fn ($inner) => $inner->whereLike('name', "%{$term}%")->orWhereLike('email', "%{$term}%"))
            ->orderBy('name')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (User $user): array => [
                'label' => $user->name ?: $user->email,
                'description' => $user->email,
                'icon' => 'user',
                'url' => route('admin.users-edit', $user),
            ])
            ->all();
    }

    /**
     * @param  array<int, array{label: string, description: string, icon: string, keywords: string, url: string, can: ?string}>  $places
     * @return array<int, array{label: string, description: string, icon: string, url: string}>
     */
    private function matching(array $places, string $term): array
    {
        return collect($places)
            ->filter(fn (array $place): bool => $place['can'] === null || (bool) auth()->user()?->can($place['can']))
            ->filter(fn (array $place): bool => $term === '' || $this->matches($place, $term))
            ->map(fn (array $place): array => [
                'label' => $place['label'],
                'description' => $place['description'],
                'icon' => $place['icon'],
                'url' => $place['url'],
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{label: string, description: string, icon: string, keywords: string, url: string, can: ?string}>
     */
    private function actions(): array
    {
        $recordTypes = RecordType::ordered()
            ->map(fn (RecordType $type): array => [
                'label' => __('New :name', ['name' => Str::lower(Str::singular($type->name))]),
                'description' => '',
                'icon' => 'plus',
                'keywords' => 'add create record',
                'url' => route('admin.records-index', $type).'#add-new',
                'can' => "records.{$type->key}.create",
            ])
            ->all();

        return [
            ['label' => __('New page'), 'description' => '', 'icon' => 'plus', 'keywords' => 'add create page', 'url' => route('admin.pages-index').'#add-new', 'can' => 'pages.create'],
            ...$recordTypes,
            ['label' => __('New user'), 'description' => '', 'icon' => 'user-plus', 'keywords' => 'add invite create user', 'url' => route('admin.users-index').'#add-new', 'can' => 'users.create'],
            ['label' => __('Upload media'), 'description' => '', 'icon' => 'arrow-up-tray', 'keywords' => 'add image file photo media library', 'url' => '#media', 'can' => null],
            ['label' => __('Switch light or dark mode'), 'description' => '', 'icon' => 'moon', 'keywords' => 'appearance theme dark light', 'url' => '#appearance', 'can' => null],
        ];
    }

    /**
     * @return array<int, array{label: string, description: string, icon: string, keywords: string, url: string, can: ?string}>
     */
    private function places(): array
    {
        $settings = fn (string $label, string $route, string $keywords): array => [
            'label' => $label,
            'description' => __('Settings'),
            'icon' => 'cog-6-tooth',
            'keywords' => $keywords,
            'url' => route("admin.{$route}"),
            'can' => 'settings.view',
        ];

        $recordTypes = RecordType::ordered()
            ->map(fn (RecordType $type): array => [
                'label' => $type->name,
                'description' => __('Content'),
                'icon' => 'rectangle-stack',
                'keywords' => 'records content '.mb_strtolower($type->name),
                'url' => route('admin.records-index', $type),
                'can' => "records.{$type->key}.view",
            ])
            ->all();

        $bookingService = resolve(BookingService::class);
        $bookings = $bookingService->isOpen() || Booking::hasAny()
            ? [['label' => __('Bookings'), 'description' => '', 'icon' => 'calendar-days', 'keywords' => 'appointments sessions calendar schedule clients', 'url' => route('admin.bookings-index'), 'can' => 'bookings.view']]
            : [];
        $availability = $bookingService->isOpen()
            ? [$settings(__('Availability'), 'settings-bookings', 'bookings hours schedule calendar feed time zone notice')]
            : [];

        $inbox = Submission::inboxInUse()
            ? [['label' => __('Inbox'), 'description' => '', 'icon' => 'inbox', 'keywords' => 'messages contact form submissions enquiries', 'url' => route('admin.inbox-index'), 'can' => 'inbox.view']]
            : [];

        $analytics = resolve(GoogleAnalyticsDataService::class)->configured()
            ? [['label' => __('Analytics'), 'description' => '', 'icon' => 'chart-pie', 'keywords' => 'stats reports visitors traffic', 'url' => route('admin.analytics'), 'can' => null]]
            : [];

        return [
            ['label' => __('Dashboard'), 'description' => '', 'icon' => 'home', 'keywords' => 'home overview start', 'url' => route('admin.dashboard'), 'can' => null],
            ...$analytics,
            ['label' => __('Pages'), 'description' => __('Content'), 'icon' => 'document', 'keywords' => 'content blocks', 'url' => route('admin.pages-index'), 'can' => 'pages.view'],
            ...$recordTypes,
            ['label' => __('Categories'), 'description' => __('Content'), 'icon' => 'tag', 'keywords' => 'taxonomy grouping tags', 'url' => route('admin.categories-index'), 'can' => 'categories.view'],
            ['label' => __('Orders'), 'description' => '', 'icon' => 'shopping-bag', 'keywords' => 'shop sales purchases checkout stripe customers', 'url' => route('admin.orders-index'), 'can' => 'orders.view'],
            ...$bookings,
            ...$inbox,
            ['label' => __('Redirects'), 'description' => '', 'icon' => 'arrow-uturn-right', 'keywords' => 'redirect 301 302 old address moved url broken links not found 404', 'url' => route('admin.redirects-index'), 'can' => 'settings.view'],
            ['label' => __('Users'), 'description' => '', 'icon' => 'user', 'keywords' => 'accounts members staff people', 'url' => route('admin.users-index'), 'can' => 'users.view'],
            ['label' => __('Roles'), 'description' => __('Settings'), 'icon' => 'shield-check', 'keywords' => 'permissions abilities access', 'url' => route('admin.settings-roles'), 'can' => 'roles.view'],
            ['label' => __('Activity log'), 'description' => __('Settings'), 'icon' => 'clock', 'keywords' => 'audit history who changed sign-ins logins events', 'url' => route('admin.settings-activity'), 'can' => 'activity.view'],
            $settings(__('General'), 'settings-general', 'homepage timezone contact email registration'),
            $settings(__('Content types'), 'settings-content-types', 'records blueprint fields presets'),
            $settings(__('Identity'), 'settings-identity', 'title tagline favicon share image seo noindex'),
            $settings(__('Design'), 'settings-design', 'theme colours colors fonts logo appearance css width'),
            $settings(__('Menus'), 'settings-menus', 'navigation header footer sidebar links'),
            $settings(__('Translations'), 'settings-translations', 'languages locales interface strings'),
            $settings(__('Social'), 'settings-social', 'facebook instagram youtube linkedin x links'),
            $settings(__('Integrations'), 'settings-integrations', 'slack email smtp pexels analytics maps assistant api keys turnstile captcha'),
            $settings(__('Webhooks'), 'settings-webhooks', 'zapier make n8n crm automation integrations hooks'),
            $settings(__('AI Assistant'), 'settings-assistant', 'guides skills house style instructions ai'),
            ...$availability,
            $settings(__('Shop'), 'settings-shop', 'shipping countries rates tax stripe checkout'),
            $settings(__('Updates'), 'settings-updates', 'version upgrade release changelog'),
            $settings(__('Export and import'), 'settings-export-import', 'bundle migrate transfer move'),
            $settings(__('Backups'), 'settings-backups', 'backup restore download schedule automatic disk'),
            ['label' => __('Developer'), 'description' => __('Settings'), 'icon' => 'code-bracket', 'keywords' => 'error reports exceptions bugs crashes logs slack email', 'url' => route('admin.settings-developer'), 'can' => 'developer'],
            ['label' => __('Monitoring'), 'description' => __('Settings'), 'icon' => 'signal', 'keywords' => 'sentry nightwatch monitoring performance traces apm errors', 'url' => route('admin.settings-monitoring'), 'can' => 'developer'],
            ['label' => __('Error log'), 'description' => __('Settings'), 'icon' => 'bug-ant', 'keywords' => 'errors exceptions bugs crashes resolved unresolved', 'url' => route('admin.settings-errors'), 'can' => 'developer'],
            ['label' => __('Help'), 'description' => '', 'icon' => 'question-mark-circle', 'keywords' => 'docs documentation guide support', 'url' => route('admin.help'), 'can' => null],
            ['label' => __('Your profile'), 'description' => __('Account'), 'icon' => 'user-circle', 'keywords' => 'name email avatar photo', 'url' => route('admin.account-profile'), 'can' => null],
            ['label' => __('Your password'), 'description' => __('Account'), 'icon' => 'key', 'keywords' => 'change password security', 'url' => route('admin.account-password'), 'can' => null],
            ['label' => __('Two-factor authentication'), 'description' => __('Account'), 'icon' => 'lock-closed', 'keywords' => 'security 2fa authenticator recovery codes', 'url' => route('admin.account-security'), 'can' => null],
            ['label' => __('Appearance'), 'description' => __('Account'), 'icon' => 'swatch', 'keywords' => 'dark light theme mode', 'url' => route('admin.account-appearance'), 'can' => null],
        ];
    }

    /**
     * @param  array{label: string, description: string, keywords: string, url: string, can: ?string, icon: string}  $place
     */
    private function matches(array $place, string $term): bool
    {
        $haystack = mb_strtolower($place['label'].' '.$place['description'].' '.$place['keywords']);

        return str_contains($haystack, mb_strtolower($term));
    }
};
?>

<div x-on:modal-show.document="$event.detail.name === 'admin-search' && $wire.set('here', location.pathname)">
    <flux:modal name="admin-search" variant="bare" class="w-full max-w-xl" x-on:close="$wire.set('query', '')">
        <flux:command filter="manual">
            <flux:command.input
                :placeholder="__('Search pages, records, users, settings…')"
                closable
                autofocus
                wire:model.live.debounce.250ms="query"
            />

            <flux:command.items class="max-h-96">
                @foreach ($this->groups as $group)
                    <div
                        class="px-2 pt-3 pb-1 text-xs font-medium text-zinc-400 dark:text-zinc-400"
                        wire:key="heading-{{ $loop->index }}"
                    >
                        {{ $group['heading'] }}
                    </div>

                    @foreach ($group['items'] as $item)
                        <flux:command.item
                            :icon="$item['icon']"
                            wire:key="item-{{ $loop->parent->index }}-{{ $loop->index }}"
                            data-url="{{ $item['url'] }}"
                            x-on:click="
                                $flux.modal('admin-search').close();
                                if ($el.dataset.url === '#media') {
                                    Livewire.dispatch('select-media', {
                                        target: 'media-gallery',
                                        type: null,
                                        max: 50,
                                        media: null,
                                    });
                                } else if ($el.dataset.url === '#appearance') {
                                    const appearance = document.documentElement.classList.contains('dark')
                                        ? 'light'
                                        : 'dark';
                                    $flux.appearance = appearance;
                                    $wire.saveAppearance(appearance);
                                } else {
                                    Livewire.navigate($el.dataset.url);
                                }
                            "
                        >
                            <span class="truncate">{{ $item['label'] }}</span>

                            @if ($item['description'] !== '')
                                <span class="ms-2 truncate text-xs text-zinc-400">{{ $item['description'] }}</span>
                            @endif
                        </flux:command.item>
                    @endforeach
                @endforeach

                @if ($this->groups === [])
                    <div class="flex h-10 items-center justify-center text-sm font-medium text-zinc-500 dark:text-zinc-400">
                        {{ __('No results found') }}
                    </div>
                @endif
            </flux:command.items>
        </flux:command>
    </flux:modal>
</div>
