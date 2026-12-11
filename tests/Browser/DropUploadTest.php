<?php

declare(strict_types=1);

$dragFile = <<<'JS'
    (type) => {
        const transfer = new DataTransfer();
        transfer.items.add(new File(['image'], 'dropped.png', { type: 'image/png' }));
        document.querySelector('[data-flux-main]').dispatchEvent(new DragEvent(type, { dataTransfer: transfer, bubbles: true, cancelable: true }));
    }
    JS;

it('hands files dropped anywhere in the admin to the media library', function () use ($dragFile): void {
    $this->actingAsAdmin();

    $page = visit('/admin');

    $page->script("window.addEventListener('media-library-upload', (event) => { window.droppedFiles = event.detail.files.map((file) => file.name); }); void 0");

    $page->assertScript("document.querySelector('[data-drop-upload]').offsetParent === null", true);

    $page->script("({$dragFile})('dragover'); void 0");

    $page->assertVisible('[data-drop-upload]')
        ->assertSee('Drop to upload');

    $page->script("({$dragFile})('drop'); void 0");

    $page->assertSee('Media Library')
        ->assertScript('window.droppedFiles', ['dropped.png'])
        ->assertScript("document.querySelector('[data-drop-upload]').offsetParent === null", true);

    $page->script("({$dragFile})('dragover'); void 0");

    $page->assertScript("document.querySelector('[data-drop-upload]').offsetParent === null", true)
        ->assertNoJavaScriptErrors();
});
