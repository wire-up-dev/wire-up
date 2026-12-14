<?php

declare(strict_types=1);

it('warns before leaving the profile with unsaved changes', function (): void {
    $this->actingAsAdmin();

    $page = visit(route('admin.account-profile'));

    $page->type('[wire\:model="name"]', 'Someone Else');
    $page->script("window.leaveWarnings = []; window.confirm = (message) => { window.leaveWarnings.push(message); return false; }; window.Livewire.navigate('/admin'); void 0");

    $page->assertScript('window.leaveWarnings.length', 1)
        ->assertPathIs('/admin/account')
        ->assertNoJavaScriptErrors();
});

it('does not count the delete-account password as a profile change', function (): void {
    $this->actingAsAdmin();

    $page = visit(route('admin.account-profile'));

    $page->script("Flux.modal('confirm-user-deletion').show(); void 0");
    $page->type('[data-modal="confirm-user-deletion"] input[type="password"]', 'typed-but-not-sent');
    $page->script("Flux.modal('confirm-user-deletion').close(); window.leaveWarnings = []; window.confirm = (message) => { window.leaveWarnings.push(message); return false; }; window.Livewire.navigate('/admin'); void 0");

    $page->assertSee('Unread messages')
        ->assertScript('window.leaveWarnings.length', 0)
        ->assertNoJavaScriptErrors();
});
