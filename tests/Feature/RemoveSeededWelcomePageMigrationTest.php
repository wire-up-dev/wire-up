<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\Settings;
use App\Services\PageCache;
use Illuminate\Support\Facades\DB;

function removeSeededWelcomePageMigration(): object
{
    return require database_path('migrations/'.basename((string) collect(glob(database_path('migrations/*_remove_unedited_seeded_welcome_page.php')))->first()));
}

function seededWelcomePage(): Page
{
    $page = Page::factory()->create([
        'title' => 'Welcome',
        'status' => ContentStatus::PUBLISHED,
        'published_at' => now(),
        'metadata' => ['published_locales' => ['en'], 'noindex' => true],
    ]);
    $page->slugs()->create(['locale' => 'en', 'slug' => 'welcome']);
    $page->blocks()->create(['type' => 'spacer', 'position' => 0, 'content' => ['size' => 'small']]);
    DB::table('settings')->where('key', 'home_page_id')->update(['value' => json_encode($page->id)]);

    return $page;
}

it('removes the untouched seeded welcome page and makes the draft Home page the homepage', function (): void {
    $this->freezeSecond();
    $welcome = seededWelcomePage();
    $home = Page::query()->whereRelation('slugs', 'slug', 'home')->firstOrFail();
    cache()->put('site-config', ['home_page_id' => $welcome->id]);
    $cacheVersion = cache()->get(PageCache::VERSION_KEY, 0);

    removeSeededWelcomePageMigration()->up();

    expect(Page::query()->whereKey($welcome->id)->exists())->toBeFalse()
        ->and(DB::table('blocks')->where('blockable_type', 'page')->where('blockable_id', $welcome->id)->exists())->toBeFalse()
        ->and(DB::table('translations')->where('translatable_type', 'page')->where('translatable_id', $welcome->id)->exists())->toBeFalse()
        ->and(DB::table('slugs')->where('slug', 'welcome')->exists())->toBeFalse()
        ->and(json_decode((string) DB::table('settings')->where('key', 'home_page_id')->value('value')))->toBe($home->id)
        ->and(cache()->has('site-config'))->toBeFalse()
        ->and(cache()->get(PageCache::VERSION_KEY))->toBeGreaterThan($cacheVersion);
});

it('keeps a welcome page the owner has made their own', function (Closure $change): void {
    $this->freezeSecond();
    $welcome = seededWelcomePage();
    $change($welcome);
    $homePageId = DB::table('settings')->where('key', 'home_page_id')->value('value');

    removeSeededWelcomePageMigration()->up();

    expect(Page::query()->whereKey($welcome->id)->exists())->toBeTrue()
        ->and(DB::table('blocks')->where('blockable_type', 'page')->where('blockable_id', $welcome->id)->exists())->toBeTrue()
        ->and(DB::table('settings')->where('key', 'home_page_id')->value('value'))->toBe($homePageId);
})->with([
    'edited later' => [function (Page $page): void {
        test()->travel(1)->minute();
        $page->touch();
    }],
    'saved with a revision' => [function (Page $page): void {
        DB::table('revisions')->insert(['revisionable_type' => 'page', 'revisionable_id' => $page->id, 'source' => 'admin', 'hash' => str_repeat('a', 64), 'content' => '{}', 'created_at' => now()]);
    }],
    'no longer the homepage' => [function (Page $page): void {
        DB::table('settings')->where('key', 'home_page_id')->update(['value' => json_encode(Page::query()->whereRelation('slugs', 'slug', 'about')->value('id'))]);
    }],
    'renamed' => [function (Page $page): void {
        $page->slugs()->update(['slug' => 'hello']);
    }],
    'without a homepage setting' => [function (Page $page): void {
        Settings::query()->where('key', 'home_page_id')->delete();
    }],
]);
