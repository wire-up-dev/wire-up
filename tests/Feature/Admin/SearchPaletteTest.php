<?php

declare(strict_types=1);

use App\Enums\BlockType;
use App\Models\Block;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Page;
use App\Models\Record;
use App\Models\RecordType;
use App\Models\Role;
use App\Models\Submission;
use App\Models\User;
use App\Services\BookingService;
use App\Services\RecentlyVisited;
use Carbon\CarbonImmutable;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function palette(?User $user = null): Testable
{
    return $user instanceof User
        ? Livewire::actingAs($user)->test('admin.search')
        : Livewire::test('admin.search');
}

/**
 * @param  array<int, array{heading: string, items: array<int, array<string, string>>}>  $groups
 * @return array<int, string>
 */
function labelsUnder(array $groups, string $heading): array
{
    return array_column(collect($groups)->firstWhere('heading', $heading)['items'] ?? [], 'label');
}

/**
 * @param  array<int, string>  $abilities
 */
function limitedTo(array $abilities): User
{
    return User::factory()->for(Role::factory()->create(['abilities' => $abilities, 'bypass' => false]))->create();
}

beforeEach(function (): void {
    $this->actingAsAdmin();
});

it('offers actions and somewhere to go before anything is typed', function (): void {
    $groups = palette()->get('groups');

    expect(array_column($groups, 'heading'))->toBe(['Actions', 'Go to'])
        ->and($groups[1]['items'])->not->toBeEmpty();
});

it('finds a page by its title', function (): void {
    $page = Page::factory()->create(['title' => 'Pricing and plans']);

    $items = palette()->set('query', 'pricing')->get('groups')[0]['items'];

    expect($items[0]['label'])->toBe('Pricing and plans')
        ->and($items[0]['description'])->toBe('Draft')
        ->and($items[0]['url'])->toBe(route('admin.pages-edit', $page));
});

it('groups records under the name of their content type', function (): void {
    $type = RecordType::factory()->create(['key' => 'guide', 'name' => 'Guides', 'slug_prefix' => 'guides', 'fields' => []]);
    $record = Record::factory()->create(['record_type_id' => $type->id, 'title' => ['en' => 'Alpha guide']]);

    $groups = collect(palette()->set('query', 'alpha guide')->get('groups'))->firstWhere('heading', 'Guides');

    expect($groups['items'][0]['label'])->toBe('Alpha guide')
        ->and($groups['items'][0]['url'])->toBe(route('admin.records-edit', [$type, $record]));
});

it('finds categories and users', function (): void {
    Category::factory()->create(['name' => ['en' => 'Alpha category']]);
    User::factory()->create(['name' => 'Alpha person', 'email' => 'alpha@wire-up.test']);

    $headings = array_column(palette()->set('query', 'alpha')->get('groups'), 'heading');

    expect($headings)->toContain('Categories')->toContain('Users');
});

it('matches a destination on its keywords, not just its name', function (): void {
    expect(labelsUnder(palette()->set('query', 'logo')->get('groups'), 'Go to'))->toContain('Design');
});

it('says nothing was found when nothing matches', function (): void {
    expect(palette()->set('query', 'zzzznothing')->get('groups'))->toBe([]);
});

it('hides content a role cannot reach', function (): void {
    $type = RecordType::factory()->create(['key' => 'guide', 'name' => 'Guides', 'slug_prefix' => 'guides', 'fields' => []]);
    Record::factory()->create(['record_type_id' => $type->id, 'title' => ['en' => 'Alpha guide']]);
    Page::factory()->create(['title' => 'Alpha page']);
    Category::factory()->create(['name' => ['en' => 'Alpha category']]);
    User::factory()->create(['name' => 'Alpha person', 'email' => 'alpha@wire-up.test']);

    $headings = array_column(palette(limitedTo(['pages.view']))->set('query', 'alpha')->get('groups'), 'heading');

    expect($headings)->toBe(['Pages']);
});

it('hides destinations a role cannot reach', function (): void {
    $labels = labelsUnder(palette(limitedTo(['pages.view']))->get('groups'), 'Go to');

    expect($labels)->toContain('Pages')
        ->not->toContain('Users')
        ->not->toContain('Design')
        ->not->toContain('Roles');
});

it('finds bookings by name, email or reference and offers the booking screens', function (): void {
    openBookingHours();
    RecordType::factory()->bookable()->create();
    $booking = Booking::factory()->create(['name' => 'Grace Hopper', 'email' => 'grace@example.com', 'reference' => 'REFABC12', 'starts_at' => CarbonImmutable::parse('2026-11-20 15:00', 'UTC')]);

    foreach (['grace h', 'grace@example', 'refabc'] as $term) {
        $items = collect(palette()->set('query', $term)->get('groups'))->firstWhere('heading', 'Bookings')['items'];

        expect($items[0])->toBe([
            'label' => 'Grace Hopper',
            'description' => resolve(BookingService::class)->formatTime($booking->starts_at, 'UTC', 'en'),
            'icon' => 'calendar-days',
            'url' => route('admin.bookings-show', $booking),
        ]);
    }

    expect(labelsUnder(palette()->get('groups'), 'Go to'))->toContain('Bookings')->toContain('Availability');
});

it('leaves bookings out until they are in use, and away from roles without access', function (): void {
    expect(labelsUnder(palette()->get('groups'), 'Go to'))->not->toContain('Bookings')->not->toContain('Availability');

    Booking::factory()->create(['name' => 'Grace Hopper']);

    expect(array_column(palette(limitedTo(['pages.view']))->set('query', 'grace')->get('groups'), 'heading'))->not->toContain('Bookings');
});

it('leaves the inbox out until the site has a form or a message', function (): void {
    Block::query()->where('type', BlockType::CONTACT_FORM)->delete();

    expect(labelsUnder(palette()->get('groups'), 'Go to'))->not->toContain('Inbox');

    Submission::factory()->create();

    expect(labelsUnder(palette()->get('groups'), 'Go to'))->toContain('Inbox');
});

it('puts the palette and its shortcut in the admin header', function (): void {
    $html = (string) $this->get(route('admin.dashboard'))->assertOk()->getContent();

    expect($html)->toContain('admin-search')
        ->toContain('cmd.k')
        ->toContain('⌘K')
        ->toContain('x-persist="admin-search"');
});

it('forgets the term once the palette closes', function (): void {
    $component = palette()->set('query', 'pricing');

    expect($component->get('query'))->toBe('pricing');

    $component->set('query', '');

    expect(array_column($component->get('groups'), 'heading'))->toBe(['Actions', 'Go to']);
});

it('only offers analytics once reports are configured', function (): void {
    expect(labelsUnder(palette()->get('groups'), 'Go to'))->not->toContain('Analytics');

    config()->set('services.google_analytics.property_id', '123456');
    config()->set('services.google_analytics.credentials', ['type' => 'service_account']);

    expect(labelsUnder(palette()->get('groups'), 'Go to'))->toContain('Analytics');
});

it('offers the actions a role is allowed to take', function (): void {
    $type = RecordType::factory()->create(['key' => 'guide', 'name' => 'Guides', 'slug_prefix' => 'guides', 'fields' => []]);

    $actions = collect(palette()->get('groups'))->firstWhere('heading', 'Actions')['items'];

    expect(array_column($actions, 'label'))->toBe(['New page', 'New guide', 'New user', 'Upload media', 'Switch light or dark mode'])
        ->and(array_column($actions, 'url'))->toBe([
            route('admin.pages-index').'#add-new',
            route('admin.records-index', $type).'#add-new',
            route('admin.users-index').'#add-new',
            '#media',
            '#appearance',
        ])
        ->and(labelsUnder(palette()->set('query', 'invite')->get('groups'), 'Actions'))->toBe(['New user'])
        ->and(labelsUnder(palette(limitedTo(['pages.view', 'records.guide.view']))->get('groups'), 'Actions'))->toBe(['Upload media', 'Switch light or dark mode']);
});

it('lists the edit screens opened most recently first, once each', function (): void {
    $pages = Page::factory()->count(7)->sequence(fn ($sequence): array => ['title' => 'Visited '.($sequence->index + 1)])->create();

    foreach ($pages as $page) {
        $this->get(route('admin.pages-edit', $page))->assertOk();
    }

    $this->get(route('admin.pages-edit', $pages[2]))->assertOk();

    $recent = collect(palette()->get('groups'))->firstWhere('heading', 'Recent')['items'];

    expect(array_column($recent, 'label'))->toBe(['Visited 3', 'Visited 7', 'Visited 6', 'Visited 5', 'Visited 4'])
        ->and($recent[0])->toBe(['label' => 'Visited 3', 'description' => 'Page', 'icon' => 'document', 'url' => route('admin.pages-edit', $pages[2])])
        ->and(array_column(palette()->set('query', 'visited')->get('groups'), 'heading'))->not->toContain('Recent');
});

it('remembers records, users and categories as well as pages', function (): void {
    $type = RecordType::factory()->create(['key' => 'guide', 'name' => 'Guides', 'slug_prefix' => 'guides', 'fields' => []]);
    $record = Record::factory()->create(['record_type_id' => $type->id, 'title' => ['en' => 'Alpha guide']]);
    $category = Category::factory()->create(['name' => ['en' => 'Alpha category']]);
    $person = User::factory()->create(['name' => 'Alpha person']);

    $this->get(route('admin.records-edit', [$type, $record]))->assertOk();
    $this->get(route('admin.categories-edit', $category))->assertOk();
    $this->get(route('admin.users-edit', $person))->assertOk();

    $recent = collect(palette()->get('groups'))->firstWhere('heading', 'Recent')['items'];

    expect($recent)->toBe([
        ['label' => 'Alpha person', 'description' => 'User', 'icon' => 'user', 'url' => route('admin.users-edit', $person)],
        ['label' => 'Alpha category', 'description' => 'Category', 'icon' => 'tag', 'url' => route('admin.categories-edit', $category)],
        ['label' => 'Alpha guide', 'description' => 'Guide', 'icon' => 'rectangle-stack', 'url' => route('admin.records-edit', [$type, $record])],
    ]);
});

it('leaves out the current screen and anything deleted or out of reach', function (): void {
    $kept = Page::factory()->create(['title' => 'Kept']);
    $deleted = Page::factory()->create(['title' => 'Deleted']);
    $current = Page::factory()->create(['title' => 'Current']);

    foreach ([$kept, $deleted, $current] as $page) {
        $this->get(route('admin.pages-edit', $page))->assertOk();
    }

    $deleted->delete();

    $groups = palette()->set('here', parse_url(route('admin.pages-edit', $current), PHP_URL_PATH))->get('groups');

    expect(labelsUnder($groups, 'Recent'))->toBe(['Kept']);

    $viewer = limitedTo(['pages.view']);
    $this->actingAs($viewer);
    resolve(RecentlyVisited::class)->remember($kept);

    expect(array_column(palette($viewer)->get('groups'), 'heading'))->not->toContain('Recent');
});

it('forgets the recent screens on logout', function (): void {
    $page = Page::factory()->create(['title' => 'Visited']);

    $userId = (int) auth()->id();

    $this->get(route('admin.pages-edit', $page))->assertOk();

    expect(resolve(RecentlyVisited::class)->models($userId))->toHaveCount(1);

    $this->post(route('logout'));

    expect(resolve(RecentlyVisited::class)->models($userId))->toBeEmpty();
});

it('saves the appearance switched from the palette', function (): void {
    palette()->call('saveAppearance', 'dark')->assertHasNoErrors();

    expect(data_get(auth()->user()->fresh()->metadata, 'appearance'))->toBe('dark');

    palette()->call('saveAppearance', 'sepia')->assertHasErrors(['appearance']);

    expect(data_get(auth()->user()->fresh()->metadata, 'appearance'))->toBe('dark');
});
