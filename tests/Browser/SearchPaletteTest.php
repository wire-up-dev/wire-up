<?php

declare(strict_types=1);

it('opens the add dialog after picking a new item action', function (): void {
    $this->actingAsAdmin();

    $page = visit('/admin');

    $page->keys('body.min-h-screen', '/');
    $page->type('[data-flux-command] input', 'new page');
    $page->click('New page');

    $page->assertPathIs('/admin/pages')
        ->assertVisible('dialog[data-modal="add-new"]')
        ->assertScript('window.location.hash', '')
        ->assertNoJavaScriptErrors();
});

it('switches between light and dark mode from the palette', function (): void {
    $this->actingAsAdmin();

    $page = visit('/admin');

    $page->assertScript("document.documentElement.classList.contains('dark')", false);

    $page->keys('body.min-h-screen', '/');
    $page->type('[data-flux-command] input', 'dark mode');
    $page->click('Switch light or dark mode');

    $page->assertScript("document.documentElement.classList.contains('dark')", true)
        ->assertNoJavaScriptErrors();

    $page->wait(1);

    expect(data_get(auth()->user()->fresh()->metadata, 'appearance'))->toBe('dark');
});
