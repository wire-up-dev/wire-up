<?php

declare(strict_types=1);

use App\Models\Page;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

it('shows other editors and leaves the page when navigating away', function (): void {
    $this->actingAsAdmin();
    $page = Page::factory()->create(['title' => 'Pricing']);
    $other = User::factory()->create(['name' => 'Grace Hopper', 'photo' => null]);
    $channel = 'presence:admin.pages-edit:'.$page->id;

    Cache::put($channel, [$other->id => now()->getTimestamp()], 90);

    $browser = visit(route('admin.pages-edit', $page));

    $browser->assertVisible('[data-editing-presence] [data-flux-avatar]')
        ->assertNoJavaScriptErrors();

    expect(array_keys(Cache::get($channel)))->toContain(auth()->id());

    $browser->click('Categories');

    $browser->assertPathIs('/admin/categories')->wait(0.6);

    expect(array_keys(Cache::get($channel)))->toBe([$other->id]);
});
