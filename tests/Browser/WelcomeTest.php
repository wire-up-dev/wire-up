<?php

declare(strict_types=1);

it('shows the welcome screen without javascript errors until the home page is published', function (): void {
    $page = visit('/');

    $page->assertNoJavascriptErrors()
        ->assertSee('Let’s get started')
        ->assertSee('Documentation')
        ->assertVisible('[data-welcome] .artwork svg')
        ->assertDontSee('Made with Wire Up');
});
