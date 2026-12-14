<?php

declare(strict_types=1);

it('fades the main area when moving between admin screens', function (): void {
    $this->actingAsAdmin();

    $page = visit(route('admin.dashboard'));

    $page->script("window.adminTransitions = []; const start = document.startViewTransition.bind(document); document.startViewTransition = (options) => { window.adminTransitions.push(document.querySelector('[data-flux-main]').style.viewTransitionName); return start(options); }; void 0");

    $page->click('Pages');

    $page->assertPathIs('/admin/pages')
        ->assertScript('window.adminTransitions', ['admin-main'])
        ->assertNoJavaScriptErrors();
});
