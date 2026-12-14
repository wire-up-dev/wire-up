<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Models\Locale;
use App\Models\Page;
use App\Models\Settings;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

function menuItem(array $overrides = []): array
{
    return array_merge([
        '_key' => '0',
        'type' => 'page',
        'appearance' => 'link',
        'target' => '_self',
        'label' => 'Home',
        'page_id' => null,
        'url' => '',
        'icon' => '',
        'badge' => '',
        'badgeColor' => 'zinc',
        'open' => true,
    ], $overrides);
}

function savedMenuItems(string $key, string $locale = 'en'): array
{
    return collect(Settings::get('menus'))->firstWhere('key', $key)['items'][$locale] ?? [];
}

it('keeps the locale from the query string instead of resetting to the default', function (): void {
    Locale::query()->where('code', 'nl')->update(['active' => true]);
    cache()->forget('site-locales');

    $this->actingAsAdmin();

    Livewire::withQueryParams(['locale' => 'nl'])
        ->test('pages::admin.settings-menus')
        ->assertSet('locale', 'nl');
});

it('falls back to the default locale when the query string locale is not active', function (): void {
    $this->actingAsAdmin();

    Livewire::withQueryParams(['locale' => 'ro'])
        ->test('pages::admin.settings-menus')
        ->assertSet('locale', 'en');
});

it('cycles to the next active locale on the change-locale event', function (): void {
    Locale::query()->where('code', 'nl')->update(['active' => true]);
    cache()->forget('site-locales');

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->assertSet('locale', 'en')
        ->call('changeLocale')
        ->assertSet('locale', 'nl')
        ->call('changeLocale')
        ->assertSet('locale', 'en');
});

it('can render the menus settings screen', function (): void {
    $this->actingAsAdmin()
        ->get(route('admin.settings-menus'))
        ->assertOk()
        ->assertSeeLivewire('pages::admin.settings-menus');
});

it('redirects authenticated non-admin users away from menus settings', function (): void {
    $nonAdmin = User::factory()->create(['active' => true, 'role' => 'member']);

    $this->actingAs($nonAdmin)
        ->fromRoute('home')
        ->get(route('admin.settings-menus'))
        ->assertRedirectToRoute('home');
});

it('redirects guests away from menus settings', function (): void {
    $this->fromRoute('home')
        ->get(route('admin.settings-menus'))
        ->assertRedirectToRoute('login');
});

it('always exposes the header and footer built-ins, empty, when nothing is saved', function (): void {
    $this->actingAsAdmin();

    $menus = Livewire::test('pages::admin.settings-menus')->get('menus');

    expect(collect($menus)->pluck('key')->all())->toBe(['header', 'footer'])
        ->and($menus[0]['items']['en'])->toBe([])
        ->and($menus[1]['items']['en'])->toBe([]);
});

it('hydrates the locale menus from metadata on mount', function (): void {
    Settings::set(['menus' => menusPayload([
        'header' => ['en' => [['type' => 'link', 'appearance' => 'button', 'target' => '_blank', 'label' => 'Docs', 'url' => 'https://example.com']]],
    ])]);

    $this->actingAsAdmin();

    $menus = Livewire::test('pages::admin.settings-menus')->get('menus');

    expect($menus[0]['items']['en'])->toHaveCount(1)
        ->and($menus[0]['items']['en'][0])->toMatchArray([
            'type' => 'link',
            'appearance' => 'button',
            'target' => '_blank',
            'label' => 'Docs',
            'url' => 'https://example.com',
        ]);
});

it('adds a header menu item to the current locale', function (): void {
    $this->actingAsAdmin();

    $menus = Livewire::test('pages::admin.settings-menus')
        ->call('addItem', 'header')
        ->get('menus');

    expect($menus[0]['items']['en'])->toHaveCount(1)
        ->and($menus[0]['items']['en'][0]['type'])->toBe('page');
});

it('saves a header account link without requiring a label', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->call('addItem', 'header', 'account')
        ->set('menus.0.items.en.0.label', '')
        ->call('update')
        ->assertHasNoErrors();

    expect(savedMenuItems('header')[0]['type'])->toBe('account');
});

it('persists an icon-only header link with its fetched svg', function (): void {
    Http::fake(['unpkg.com/*' => Http::response('<svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="8" /></svg>')]);

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem([
            'type' => 'link',
            'appearance' => 'icon',
            'label' => 'Search',
            'url' => '/search',
            'icon_name' => 'search',
        ])])
        ->call('update')
        ->assertHasNoErrors();

    $item = savedMenuItems('header')[0];

    expect($item['appearance'])->toBe('icon')
        ->and($item['icon_name'])->toBe('search')
        ->and($item['icon_svg'])->toContain('<svg')
        ->and($item['icon_svg'])->toContain('circle');
});

it('rejects an unknown lucide icon name', function (): void {
    Http::fake(['unpkg.com/*' => Http::response('Not found', 404)]);

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem([
            'type' => 'link',
            'appearance' => 'icon',
            'label' => 'Nope',
            'url' => '/x',
            'icon_name' => 'notarealicon',
        ])])
        ->call('update')
        ->assertHasErrors('menus.0.items.en.0.icon_name')
        ->assertSee('No Lucide icon named');
});

it('requires an icon name when the appearance is icon', function (): void {
    Http::fake();

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem([
            'type' => 'link',
            'appearance' => 'icon',
            'label' => 'Search',
            'url' => '/search',
            'icon_name' => '',
        ])])
        ->call('update')
        ->assertHasErrors('menus.0.items.en.0.icon_name');

    Http::assertNothingSent();
});

it('does not allow the icon appearance on the footer menu', function (): void {
    Http::fake();

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.1.items.en', [menuItem([
            'type' => 'link',
            'appearance' => 'icon',
            'label' => 'Search',
            'url' => '/search',
            'icon_name' => 'search',
        ])])
        ->call('update')
        ->assertHasErrors('menus.1.items.en.0.appearance');
});

it('keeps menus separate per language', function (): void {
    Locale::query()->where('code', 'nl')->update(['active' => true]);
    cache()->forget('site-locales');

    $this->actingAsAdmin();

    $menus = Livewire::test('pages::admin.settings-menus')
        ->call('addItem', 'header')
        ->get('menus');

    expect($menus[0]['items']['en'])->toHaveCount(1)
        ->and($menus[0]['items']['nl'])->toBeEmpty();
});

it('adds a custom menu with its own items for each active locale', function (): void {
    Locale::query()->where('code', 'nl')->update(['active' => true]);
    cache()->forget('site-locales');

    $this->actingAsAdmin();

    $menus = Livewire::test('pages::admin.settings-menus')
        ->call('addMenu')
        ->get('menus');

    expect($menus)->toHaveCount(3)
        ->and($menus[2]['builtin'])->toBeFalse()
        ->and($menus[2]['items'])->toHaveKeys(['en', 'nl']);
});

it('lets the page and icon pickers be searched', function (): void {
    $this->actingAsAdmin();

    $component = Livewire::test('pages::admin.settings-menus')->call('addMenu');
    $before = mb_substr_count($component->html(), 'data-flux-select-search>');
    $html = $component->set('menus.2.items.en', [menuItem()])->html();

    expect(mb_substr_count($html, 'data-flux-select-search>'))->toBe($before + 2)
        ->and($html)->toContain('question mark circle');
});

it('persists a named custom menu under the menus key', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->call('addMenu')
        ->set('menus.2.name', 'Docs nav')
        ->set('menus.2.items.en', [menuItem(['type' => 'link', 'label' => 'Guide', 'url' => 'https://example.com/guide'])])
        ->call('update')
        ->assertHasNoErrors();

    $custom = collect(Settings::get('menus'))->firstWhere('name', 'Docs nav');

    expect($custom)->not->toBeNull()
        ->and($custom['builtin'])->toBeFalse()
        ->and($custom['items']['en'][0])->toMatchArray(['type' => 'link', 'url' => 'https://example.com/guide']);
});

it('persists a group heading item in a custom menu', function (): void {
    $this->actingAsAdmin();

    $component = Livewire::test('pages::admin.settings-menus')
        ->call('addMenu')
        ->set('menus.2.name', 'Docs');

    $key = $component->get('menus')[2]['key'];

    $component->call('addItem', $key, 'heading')
        ->set('menus.2.items.en.0.label', 'Guides')
        ->call('update')
        ->assertHasNoErrors();

    $custom = collect(Settings::get('menus'))->firstWhere('name', 'Docs');

    expect($custom['items']['en'][0])->toMatchArray(['type' => 'heading', 'label' => 'Guides']);
});

it('requires a name for a custom menu', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->call('addMenu')
        ->set('menus.2.name', '')
        ->call('update')
        ->assertHasErrors(['menus.2.name'])
        ->assertSee('Give this menu a name.');
});

it('deletes a custom menu straight away, offers to undo it and leaves built-ins intact', function (): void {
    $this->actingAsAdmin();

    $component = Livewire::test('pages::admin.settings-menus')
        ->call('addMenu')
        ->set('menus.2.name', 'Temporary');

    $key = $component->get('menus')[2]['key'];

    $component->call('removeMenu', $key)
        ->assertDispatched('toast-show', fn (string $name, array $params): bool => $params['slots']['text'] === '"Temporary" deleted.'
            && $params['action']['event'] === 'undo-remove-menu');

    expect(collect($component->get('menus'))->pluck('key')->all())->toBe(['header', 'footer']);

    $component->dispatch('undo-remove-menu', key: $key);

    expect(collect($component->get('menus'))->pluck('key')->all())->toBe(['header', 'footer', $key])
        ->and($component->get('menus')[2]['name'])->toBe('Temporary');

    $component->call('undoRemoveMenu', $key)
        ->call('addMenu');

    $unnamed = $component->get('menus')[3]['key'];

    $component->call('removeMenu', $unnamed)
        ->assertDispatched('toast-show', fn (string $name, array $params): bool => $params['slots']['text'] === 'Menu deleted.');

    expect($component->get('menus'))->toHaveCount(3);
});

it('ignores a request to delete a built-in menu', function (): void {
    $this->actingAsAdmin();

    $component = Livewire::test('pages::admin.settings-menus')
        ->call('removeMenu', 'header')
        ->assertNotDispatched('toast-show');

    expect(collect($component->get('menus'))->pluck('key')->all())->toBe(['header', 'footer']);
});

it('removes a menu item from the current locale and puts it back on undo', function (): void {
    $this->actingAsAdmin();

    $component = Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['_key' => '0']), menuItem(['_key' => '1', 'label' => 'About']), menuItem(['_key' => '2', 'label' => ''])])
        ->call('removeItem', 'header', 0)
        ->assertDispatched('toast-show', fn (string $name, array $params): bool => $params['slots']['text'] === '"Home" removed.'
            && $params['action'] === ['label' => 'Undo', 'event' => 'undo-remove-menu-item', 'params' => ['itemKey' => '0']]);

    expect(array_column($component->get('menus')[0]['items']['en'], 'label'))->toBe(['About', '']);

    $component->call('removeItem', 'header', 5)
        ->call('removeItem', 'missing', 0)
        ->dispatch('undo-remove-menu-item', itemKey: '0');

    expect(array_column($component->get('menus')[0]['items']['en'], 'label'))->toBe(['Home', 'About', ''])
        ->and($component->get('removedItems'))->toBe([]);

    $component->call('undoRemoveItem', '0')
        ->call('removeItem', 'header', 2)
        ->assertDispatched('toast-show', fn (string $name, array $params): bool => $params['slots']['text'] === 'Menu item removed.');

    expect($component->get('menus')[0]['items']['en'])->toHaveCount(2);
});

it('puts an undone menu item back at the end when the menu has shrunk', function (): void {
    $this->actingAsAdmin();

    $component = Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['_key' => '0']), menuItem(['_key' => '1', 'label' => 'About'])])
        ->call('removeItem', 'header', 1)
        ->call('removeItem', 'header', 0)
        ->call('undoRemoveItem', '1');

    expect(array_column($component->get('menus')[0]['items']['en'], 'label'))->toBe(['About']);
});

it('persists header and footer menus per locale to metadata', function (): void {
    $page = Page::factory()->create(['status' => ContentStatus::PUBLISHED, 'published_at' => now()->subDay()]);

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['page_id' => $page->id])])
        ->set('menus.1.items.en', [menuItem(['type' => 'link', 'label' => 'Privacy', 'url' => 'https://example.com/privacy'])])
        ->call('update')
        ->assertHasNoErrors();

    expect(savedMenuItems('header')[0])->toMatchArray(['type' => 'page', 'page_id' => $page->id, 'label' => 'Home'])
        ->and(savedMenuItems('footer')[0])->toMatchArray(['type' => 'link', 'url' => 'https://example.com/privacy']);
});

it('strips ui-only keys when saving', function (): void {
    $page = Page::factory()->create(['status' => ContentStatus::PUBLISHED, 'published_at' => now()->subDay()]);

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['page_id' => $page->id])])
        ->call('update')
        ->assertHasNoErrors();

    expect(savedMenuItems('header')[0])
        ->not->toHaveKey('_key')
        ->not->toHaveKey('open');
});

it('validates type, appearance and target are known values', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['type' => 'bogus', 'appearance' => 'bogus', 'target' => 'bogus'])])
        ->call('update')
        ->assertHasErrors(['menus.0.items.en.0.type', 'menus.0.items.en.0.appearance', 'menus.0.items.en.0.target']);
});

it('requires a label', function (): void {
    $page = Page::factory()->create(['status' => ContentStatus::PUBLISHED, 'published_at' => now()->subDay()]);

    $this->actingAsAdmin();

    $component = Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['page_id' => $page->id, 'label' => ''])])
        ->call('update')
        ->assertHasErrors(['menus.0.items.en.0.label']);

    expect($component->errors()->first('menus.0.items.en.0.label'))->toBe('Give this menu item a label.');
});

it('requires a url when the item type is a custom link', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['type' => 'link', 'url' => ''])])
        ->call('update')
        ->assertHasErrors(['menus.0.items.en.0.url']);
});

it('accepts anchor and path links for a custom link', function (string $url): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['type' => 'link', 'label' => 'Contact', 'url' => $url])])
        ->call('update')
        ->assertHasNoErrors();

    expect(savedMenuItems('header')[0]['url'])->toBe($url);
})->with([
    'anchor' => '#contact',
    'path' => '/about',
    'path with anchor' => '/about#team',
    'absolute url' => 'https://example.com/privacy',
]);

it('rejects a url that is not a link, path or anchor', function (string $url): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['type' => 'link', 'label' => 'Bad', 'url' => $url])])
        ->call('update')
        ->assertHasErrors(['menus.0.items.en.0.url']);
})->with([
    'bare word' => 'contact',
    'spaces' => '/foo bar',
    'unsupported scheme' => 'javascript:alert(1)',
]);

it('switches to the errored locale and expands the offending item on save', function (): void {
    Locale::query()->where('code', 'fr')->update(['active' => true]);

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->assertSet('locale', 'en')
        ->set('menus.1.items.fr', [menuItem(['type' => 'link', 'label' => 'Bad', 'url' => 'nope', 'open' => false])])
        ->call('update')
        ->assertHasErrors(['menus.1.items.fr.0.url'])
        ->assertSet('locale', 'fr')
        ->assertSet('menus.1.items.fr.0.open', true)
        ->assertDispatched('menu-errors-revealed');
});

it('stays on the current locale when it already shows an error', function (): void {
    Locale::query()->where('code', 'fr')->update(['active' => true]);

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('locale', 'fr')
        ->set('menus.1.items.fr', [menuItem(['type' => 'link', 'label' => 'Bad', 'url' => 'nope'])])
        ->set('menus.0.items.en', [menuItem(['type' => 'link', 'label' => 'Also bad', 'url' => 'nope'])])
        ->call('update')
        ->assertHasErrors(['menus.1.items.fr.0.url', 'menus.0.items.en.0.url'])
        ->assertSet('locale', 'fr');
});

it('shows friendly validation messages instead of raw field paths', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['type' => 'page', 'page_id' => null])])
        ->call('update')
        ->assertHasErrors(['menus.0.items.en.0.page_id'])
        ->assertSee('Choose a page for this menu item.')
        ->assertDontSee('menus.0.items.en.0.page_id field is required');
});

it('shows a friendly message for an invalid custom link url', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['type' => 'link', 'label' => 'Bad', 'url' => 'nope'])])
        ->call('update')
        ->assertHasErrors(['menus.0.items.en.0.url'])
        ->assertSee('Enter a full URL');
});

it('requires a page to be selected when the item type is page', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['type' => 'page', 'page_id' => null])])
        ->call('update')
        ->assertHasErrors(['menus.0.items.en.0.page_id']);
});

it('requires an existing page when the item type is page', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['type' => 'page', 'page_id' => 999999])])
        ->call('update')
        ->assertHasErrors(['menus.0.items.en.0.page_id']);
});

it('persists the sidebar display settings for a menu', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->call('addMenu')
        ->set('menus.2.name', 'Docs nav')
        ->set('menus.2.display.background', false)
        ->set('menus.2.display.position', 'right')
        ->set('menus.2.display.sticky', true)
        ->set('menus.2.display.mobile', 'hide')
        ->call('update')
        ->assertHasNoErrors();

    $custom = collect(Settings::get('menus'))->firstWhere('name', 'Docs nav');

    expect($custom['display'])->toMatchArray([
        'background' => false,
        'position' => 'right',
        'sticky' => true,
        'mobile' => 'hide',
    ]);
});

it('persists an icon and badge for a menu item', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['type' => 'link', 'label' => 'Docs', 'url' => 'https://example.com', 'icon' => 'book-open', 'badge' => 'New', 'badgeColor' => 'green'])])
        ->call('update')
        ->assertHasNoErrors();

    expect(savedMenuItems('header')[0])->toMatchArray([
        'icon' => 'book-open',
        'badge' => 'New',
        'badgeColor' => 'green',
    ]);
});

it('rejects an icon that is not in the allow-list', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['type' => 'link', 'label' => 'Docs', 'url' => 'https://example.com', 'icon' => 'definitely-not-an-icon'])])
        ->call('update')
        ->assertHasErrors(['menus.0.items.en.0.icon']);
});

it('reorders header menu items via the drag handle', function (): void {
    $this->actingAsAdmin();

    $menus = Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', [menuItem(['_key' => '0']), menuItem(['_key' => '1', 'label' => 'About'])])
        ->call('reorder', '1', 0)
        ->get('menus');

    expect($menus[0]['items']['en'][0]['_key'])->toBe('1')
        ->and($menus[0]['items']['en'][1]['_key'])->toBe('0');
});

it('says when a menu has too many items or a badge is too long', function (): void {
    $this->actingAsAdmin();

    $items = array_map(fn (int $index): array => menuItem(['_key' => (string) $index, 'type' => 'link', 'url' => '/page-'.$index]), range(0, 20));
    $items[0]['badge'] = str_repeat('b', 21);

    Livewire::test('pages::admin.settings-menus')
        ->set('menus.0.items.en', $items)
        ->call('update')
        ->assertHasErrors(['menus.0.items.en' => 'max', 'menus.0.items.en.0.badge' => 'max'])
        ->assertSee('A menu can have up to 20 items.')
        ->assertSee('Keep the badge under 20 characters.')
        ->assertDontSee('The menus.');
});
