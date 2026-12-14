<?php

declare(strict_types=1);

use App\Models\Media;

it('marks a file as selected before the server answers', function (): void {
    $media = Media::factory()->create(['filename' => 'quick.jpg']);

    $this->actingAsAdmin();

    $page = visit(route('admin.dashboard'));

    $page->assertSee('Published items')
        ->script("Livewire.dispatch('select-media', { target: 'media-gallery', type: null, max: 50, media: null }); void 0");

    $tile = "document.querySelector('[data-media-id=\"{$media->id}\"]')";

    $page->assertPresent("[data-media-id=\"{$media->id}\"]")
        ->assertScript("(async () => { const tile = {$tile}; tile.click(); for (let i = 0; i < 5; i++) { await Promise.resolve(); } const library = Livewire.all().find((component) => component.name === 'admin.media-library'); return [tile.hasAttribute('data-selected'), tile.getAttribute('aria-pressed'), library.\$wire.selectedIds.length]; })()", [true, 'true', 0])
        ->assertScript("Livewire.all().find((component) => component.name === 'admin.media-library').\$wire.selectedIds.includes({$media->id})", true)
        ->assertScript("{$tile}.hasAttribute('data-selected')", true)
        ->assertNoJavaScriptErrors();
});
