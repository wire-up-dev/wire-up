<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Models\ElementStat;
use App\Models\Page;
use App\Models\PageView;
use App\Models\User;
use App\Services\Impersonation;
use App\Services\VisitorStats;
use Illuminate\Testing\TestResponse;

const VISITOR_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 15_2) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.2 Safari/605.1.15';

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, string>  $headers
 */
function postStats(array $payload, array $headers = ['Sec-Fetch-Site' => 'same-origin']): TestResponse
{
    return test()->postJson(route('visitor-stats'), $payload, ['User-Agent' => VISITOR_AGENT, ...$headers]);
}

/**
 * @param  list<array{type: string, name: string}>  $events
 * @return array{path: string, events: list<array{type: string, name: string}>}
 */
function statsBatch(string $path = '/pricing', array $events = [['type' => 'view', 'name' => 'page']]): array
{
    return ['path' => $path, 'events' => $events];
}

/**
 * @param  array<int, array<string, mixed>>  $blocks
 */
function statsPage(string $slug, array $blocks = []): Page
{
    $page = Page::factory()->create([
        'metadata' => ['published_locales' => ['en']],
        'status' => ContentStatus::PUBLISHED,
        'published_at' => now()->subDay(),
        'title' => ucfirst($slug),
    ]);
    $page->slugs()->create(['locale' => 'en', 'slug' => $slug]);
    $page->updateBlocks($blocks);

    return $page;
}

it('counts page views and button events sent by the site', function (): void {
    postStats(statsBatch('/pricing', [
        ['type' => 'view', 'name' => 'page'],
        ['type' => 'impression', 'name' => 'book-a-call'],
        ['type' => 'hover', 'name' => 'book-a-call'],
        ['type' => 'click', 'name' => 'book-a-call'],
    ]))->assertNoContent();
    postStats(statsBatch('/pricing'))->assertNoContent();

    expect(PageView::query()->sole())
        ->path->toBe('/pricing')
        ->views->toBe(2)
        ->day->toDateString()->toBe(now()->utc()->toDateString())
        ->and(ElementStat::query()->sole())
        ->name->toBe('book-a-call')
        ->impressions->toBe(1)
        ->hovers->toBe(1)
        ->clicks->toBe(1);
});

it('sets no cookie when counting', function (): void {
    expect(postStats(statsBatch())->headers->getCookies())->toBeEmpty();
});

it('accepts a same-host origin from browsers that do not send fetch metadata', function (): void {
    postStats(statsBatch(), ['Origin' => config()->string('app.url')])->assertNoContent();

    expect(PageView::query()->count())->toBe(1);
});

it('records nothing that did not come from a visitor on this site', function (array $headers): void {
    postStats(statsBatch(), $headers)->assertNoContent();

    expect(PageView::query()->count())->toBe(0);
})->with([
    'another site' => [['Sec-Fetch-Site' => 'cross-site']],
    'a foreign origin' => [['Origin' => 'https://elsewhere.test']],
    'no origin at all' => [[]],
    'a crawler' => [['Sec-Fetch-Site' => 'same-origin', 'User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)']],
    'a script' => [['Sec-Fetch-Site' => 'same-origin', 'User-Agent' => 'reqwest/0.12']],
]);

it('records nothing for paths that are not public pages or for malformed batches', function (array $payload): void {
    postStats($payload)->assertNoContent();

    expect(PageView::query()->count())->toBe(0)
        ->and(ElementStat::query()->count())->toBe(0);
})->with([
    'the admin' => [statsBatch('/admin/pages')],
    'a path that is too long' => [statsBatch('/'.str_repeat('a', 500))],
    'a path that is not text' => [['path' => ['/pricing'], 'events' => [['type' => 'view', 'name' => 'page']]]],
    'events that are not a list' => [['path' => '/pricing', 'events' => 'view']],
]);

it('ignores unknown events and names that are not slugs', function (): void {
    postStats(statsBatch('/', [
        ['type' => 'view', 'name' => 'page'],
        ['type' => 'click', 'name' => 'Book a call!'],
        ['type' => 'click', 'name' => str_repeat('a', 65)],
        ['type' => 'scroll', 'name' => 'footer'],
        ['type' => 'click'],
        'click',
    ]))->assertNoContent();

    expect(PageView::query()->count())->toBe(1)
        ->and(ElementStat::query()->count())->toBe(0);
});

it('counts a repeated event in one batch once and reads at most fifty events', function (): void {
    $events = array_map(fn (int $index): array => ['type' => 'impression', 'name' => 'button-'.$index], range(1, 60));

    postStats(statsBatch('/', [['type' => 'click', 'name' => 'twice'], ['type' => 'click', 'name' => 'twice']]));
    postStats(statsBatch('/', $events));

    expect(ElementStat::query()->where('name', 'twice')->value('clicks'))->toBe(1)
        ->and(ElementStat::query()->where('name', 'like', 'button-%')->count())->toBe(50);
});

it('stores the path without its query, fragment, case or trailing slash', function (): void {
    postStats(statsBatch('/Pricing/?ref=newsletter#plans'));

    expect(PageView::query()->value('path'))->toBe('/pricing');
});

it('stops adding new paths and buttons after the daily cap but keeps counting known ones', function (): void {
    $today = now()->utc()->toDateString();
    PageView::query()->insert(array_map(fn (int $index): array => ['day' => $today, 'path' => '/page-'.$index, 'views' => 1], range(1, 2000)));
    ElementStat::query()->insert(array_map(fn (int $index): array => ['day' => $today, 'path' => '/', 'name' => 'button-'.$index, 'impressions' => 1, 'hovers' => 0, 'clicks' => 0], range(1, 500)));

    postStats(statsBatch('/new-page', [['type' => 'view', 'name' => 'page'], ['type' => 'click', 'name' => 'new-button']]));
    postStats(statsBatch('/page-1'));
    postStats(statsBatch('/', [['type' => 'click', 'name' => 'button-1']]));

    expect(PageView::query()->count())->toBe(2000)
        ->and(PageView::query()->where('path', '/page-1')->value('views'))->toBe(2)
        ->and(ElementStat::query()->count())->toBe(500)
        ->and(ElementStat::query()->where('name', 'button-1')->value('clicks'))->toBe(1);
});

it('prunes stats older than a year', function (): void {
    PageView::factory()->create(['day' => now()->utc()->subDays(366)->toDateString()]);
    PageView::factory()->create(['day' => now()->utc()->subDays(364)->toDateString()]);
    ElementStat::factory()->create(['day' => now()->utc()->subDays(366)->toDateString()]);
    ElementStat::factory()->create(['day' => now()->utc()->subDays(364)->toDateString()]);

    $this->artisan('model:prune', ['--model' => [PageView::class, ElementStat::class]])->assertSuccessful();

    expect(PageView::query()->count())->toBe(1)
        ->and(ElementStat::query()->count())->toBe(1);
});

it('sums views per day, page and button for a period', function (): void {
    $today = now()->utc();
    PageView::factory()->create(['day' => $today->toDateString(), 'path' => '/', 'views' => 3]);
    PageView::factory()->create(['day' => $today->copy()->subDays(2)->toDateString(), 'path' => '/', 'views' => 2]);
    PageView::factory()->create(['day' => $today->toDateString(), 'path' => '/about', 'views' => 4]);
    PageView::factory()->create(['day' => $today->copy()->subDays(10)->toDateString(), 'path' => '/old', 'views' => 9]);
    ElementStat::factory()->create(['day' => $today->toDateString(), 'path' => '/', 'name' => 'quiet', 'impressions' => 9, 'clicks' => 0]);
    ElementStat::factory()->create(['day' => $today->toDateString(), 'path' => '/', 'name' => 'popular', 'impressions' => 2, 'clicks' => 1]);
    ElementStat::factory()->create(['day' => $today->copy()->subDay()->toDateString(), 'path' => '/', 'name' => 'popular', 'impressions' => 2, 'clicks' => 1]);

    $report = resolve(VisitorStats::class)->report($today->copy()->subDays(2), $today);

    expect($report['views'])->toBe(9)
        ->and($report['series'])->toBe([
            ['date' => $today->copy()->subDays(2)->toDateString(), 'views' => 2],
            ['date' => $today->copy()->subDay()->toDateString(), 'views' => 0],
            ['date' => $today->toDateString(), 'views' => 7],
        ])
        ->and($report['pages'])->toBe([['path' => '/', 'views' => 5], ['path' => '/about', 'views' => 4]])
        ->and($report['elements'])->toBe([
            ['path' => '/', 'name' => 'popular', 'impressions' => 4, 'clicks' => 2],
            ['path' => '/', 'name' => 'quiet', 'impressions' => 9, 'clicks' => 0],
        ]);
});

it('turns button text into a short element name', function (string $text, string $name): void {
    expect(VisitorStats::elementName($text))->toBe($name);
})->with([
    'plain words' => ['Book a call', 'book-a-call'],
    'markup' => ['<strong>Get</strong> started', 'get-started'],
    'long text' => [str_repeat('abc ', 30), mb_rtrim(str_repeat('abc-', 16), '-')],
]);

it('asks public pages to send stats only for visitors', function (): void {
    statsPage('counted', [
        ['id' => 'new-1', 'type' => 'buttons', 'content' => ['items' => [
            ['id' => 'a', 'text' => ['en' => 'Book a call'], 'variant' => 'primary', 'link' => ['type' => 'url', 'value' => 'https://example.test']],
        ]]],
    ]);

    $this->get('/counted')->assertOk()->assertSee('<meta name="wire-stats"', false)->assertSee('data-pan="book-a-call"', false);

    $this->actingAs(User::factory()->member()->create(['active' => true]))
        ->get('/counted')->assertSee('<meta name="wire-stats"', false);
});

it('does not ask staff, impersonated visits or error pages to send stats', function (): void {
    statsPage('counted');

    $this->get('/missing-page')->assertNotFound()->assertDontSee('wire-stats', false);

    $this->actingAs(User::factory()->owner()->create(['active' => true]))
        ->get('/counted')->assertOk()->assertDontSee('wire-stats', false);

    $owner = User::factory()->owner()->create(['active' => true]);
    $this->actingAs(User::factory()->member()->create(['active' => true]))
        ->withSession([Impersonation::SESSION_KEY => $owner->id])
        ->get('/counted')->assertOk()->assertDontSee('wire-stats', false);
});
