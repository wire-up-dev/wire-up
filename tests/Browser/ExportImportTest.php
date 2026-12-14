<?php

declare(strict_types=1);

it('shows a progress bar while a bundle uploads', function (): void {
    $this->actingAsAdmin();

    $page = visit(route('admin.settings-export-import'));
    $input = "document.querySelector('[data-upload-progress]').closest('[x-data]').querySelector('input[type=file]')";

    $page->assertSee('Bundle file')
        ->assertScript("getComputedStyle(document.querySelector('[data-upload-progress]')).display", 'none')
        ->script("{$input}.dispatchEvent(new CustomEvent('livewire-upload-start', { bubbles: true, detail: { id: 'probe' } })); {$input}.dispatchEvent(new CustomEvent('livewire-upload-progress', { bubbles: true, detail: { id: 'probe', progress: 40 } })); void 0");

    $page->assertVisible('[data-upload-progress]')
        ->assertScript("document.querySelector('[data-upload-progress] > div').style.width", '40%')
        ->script("{$input}.dispatchEvent(new CustomEvent('livewire-upload-finish', { bubbles: true, detail: { id: 'probe' } })); void 0");

    $page->assertScript("getComputedStyle(document.querySelector('[data-upload-progress]')).display", 'none')
        ->assertNoJavaScriptErrors();
});
