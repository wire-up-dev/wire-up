@php
    $user = auth()->user();
    $settingsRoute = $user?->can('settings.view') ? resolve(\App\Services\SettingsNavigation::class)->sections()[0]['route'] ?? null : null;
    $settingsHref = $settingsRoute === null ? null : route($settingsRoute);

    $destinations = [
        ['d', route('admin.dashboard'), __('Go to the dashboard'), true],
        ['a', route('admin.analytics'), __('Go to Analytics'), resolve(\App\Services\GoogleAnalyticsDataService::class)->configured()],
        ['i', route('admin.inbox-index'), __('Go to the inbox'), $user?->can('inbox.view') && \App\Models\Submission::inboxInUse()],
        ['p', route('admin.pages-index'), __('Go to Pages'), $user?->can('pages.view')],
        ['u', route('admin.users-index'), __('Go to Users'), $user?->can('users.view')],
        ['c', route('admin.categories-index'), __('Go to Categories'), $user?->can('categories.view')],
        ['r', route('admin.redirects-index'), __('Go to Redirects'), $user?->can('settings.view')],
        ['s', $settingsHref, __('Go to Settings'), $settingsHref !== null],
    ];

    $shortcuts = [];

    foreach ($destinations as [$key, $url, $label, $allowed]) {
        if ($allowed) {
            $shortcuts[] = ['keys' => ['g', $key], 'label' => $label, 'url' => $url];
        }
    }

    array_push(
        $shortcuts,
        ['keys' => ['g', 'm'], 'label' => __('Open the media library'), 'action' => 'media'],
        ['keys' => ['/'], 'label' => __('Search'), 'action' => 'admin-search'],
        ['keys' => ['n'], 'label' => __('Add new on this page'), 'action' => 'add-new'],
        ['keys' => ['?'], 'label' => __('Show keyboard shortcuts'), 'action' => 'shortcuts'],
    );
@endphp

<div x-data="adminShortcuts(@js($shortcuts))" x-on:keydown.window="handle($event)">
    <flux:modal name="shortcuts" class="w-full md:max-w-md">
        <div class="space-y-6">
            <flux:heading size="lg">{{ __('Keyboard shortcuts') }}</flux:heading>

            <ul class="divide-y divide-zinc-100 dark:divide-zinc-700">
                @foreach ($shortcuts as $shortcut)
                    <li
                        class="flex items-center justify-between gap-4 py-2"
                        data-shortcut="{{ implode(' ', $shortcut['keys']) }}"
                    >
                        <flux:text>{{ $shortcut['label'] }}</flux:text>
                        <span class="flex shrink-0 items-center gap-1.5 text-xs text-zinc-500 dark:text-zinc-400">
                            @foreach ($shortcut['keys'] as $index => $key)
                                @if ($index > 0)
                                    <span>{{ __('then') }}</span>
                                @endif
                                <kbd class="min-w-6 rounded-md border border-zinc-200 bg-zinc-50 px-1.5 py-0.5 text-center font-sans text-xs font-medium text-zinc-700 dark:border-zinc-600 dark:bg-zinc-700 dark:text-zinc-200">{{ $key }}</kbd>
                            @endforeach
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    </flux:modal>
</div>
