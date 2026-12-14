<?php

declare(strict_types=1);

it('jumps to pages with g then p and lists the shortcuts with ?', function (): void {
    $this->actingAsAdmin();

    $page = visit('/admin');

    $page->keys('body.min-h-screen', 'g')->keys('body.min-h-screen', 'p');

    $page->assertPathIs('/admin/pages')->assertNoJavaScriptErrors();

    $page->keys('body.min-h-screen', '?');

    $page->assertSee('Keyboard shortcuts')
        ->assertSee('Go to Pages')
        ->assertSee('Open the media library');
});

it('opens the add new dialog with n on a page that has one', function (): void {
    $this->actingAsAdmin();

    $page = visit('/admin/pages');

    $page->keys('body.min-h-screen', 'n');

    $page->assertVisible('dialog[data-modal="add-new"]')->assertNoJavaScriptErrors();
});

it('ignores shortcut keys while typing in a field', function (): void {
    $this->actingAsAdmin();

    $page = visit('/admin/pages');

    $page->click('[data-flux-main] input[name="search"]')
        ->keys('[data-flux-main] input[name="search"]', ['g', 'd']);

    $page->wait(1.2)->assertPathIs('/admin/pages')->assertNoJavaScriptErrors();
});

it('opens the shortcuts list from the user menu', function (): void {
    $this->actingAsAdmin();

    $page = visit('/admin');

    $page->script("[...document.querySelectorAll('[data-flux-profile]')].find(el => el.offsetParent !== null).click(); void 0");
    $page->click('Keyboard shortcuts');

    $page->assertVisible('dialog[data-modal="shortcuts"]')
        ->assertSee('Go to Pages')
        ->assertNoJavaScriptErrors();
});
