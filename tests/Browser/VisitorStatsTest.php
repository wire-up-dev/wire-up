<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Models\ElementStat;
use App\Models\Page;
use App\Models\PageView;

it('counts a page view and a button click from a visitor', function (): void {
    $page = Page::factory()->create([
        'metadata' => ['published_locales' => ['en']],
        'status' => ContentStatus::PUBLISHED,
        'published_at' => now()->subDay(),
        'title' => 'Pricing',
    ]);
    $page->slugs()->create(['locale' => 'en', 'slug' => 'pricing']);
    $page->updateBlocks([
        ['id' => 'new-1', 'type' => 'buttons', 'content' => ['items' => [
            ['id' => 'a', 'text' => ['en' => 'Book a call'], 'variant' => 'primary', 'link' => ['type' => 'anchor', 'value' => 'contact']],
        ]]],
    ]);

    $browser = visit('/pricing')->withUserAgent('Mozilla/5.0 (Macintosh; Intel Mac OS X 15_2) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.2 Safari/605.1.15');

    $browser->assertSee('Book a call')
        ->script('Object.defineProperty(navigator, "webdriver", { get: () => false }); document.dispatchEvent(new Event("livewire:navigated")); void 0');

    $browser->click('Book a call')
        ->wait(2)
        ->assertNoJavaScriptErrors();

    expect(PageView::query()->where('path', '/pricing')->value('views'))->toBe(1)
        ->and(ElementStat::query()->where('name', 'book-a-call')->first())
        ->impressions->toBe(1)
        ->clicks->toBe(1);
});
