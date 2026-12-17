<?php

declare(strict_types=1);

use App\Actions\CreateCategoryAction;
use App\Models\RecordType;
use App\Models\Role;
use App\Models\User;
use Livewire\Livewire;

function viewOnlyStaff(array $abilities): User
{
    $role = Role::query()->create(['key' => 'view-only', 'name' => 'View only', 'abilities' => $abilities, 'bypass' => false, 'is_protected' => false]);

    return User::factory()->role($role)->create(['active' => true]);
}

it('hides the save button from staff who can only view a settings screen', function (string $component): void {
    $this->actingAs(viewOnlyStaff(['settings.view']));

    Livewire::test($component)->assertOk()->assertDontSeeHtml('type="submit"');

    $this->actingAsAdmin();

    Livewire::test($component)->assertSeeHtml('type="submit"');
})->with([
    'pages::admin.settings-general',
    'pages::admin.settings-identity',
    'pages::admin.settings-social',
    'pages::admin.settings-cookie-consent',
    'pages::admin.settings-design',
    'pages::admin.settings-menus',
    'pages::admin.settings-content-types',
    'pages::admin.settings-integrations',
    'pages::admin.settings-bookings',
    'pages::admin.settings-shop',
    'pages::admin.settings-assistant',
    'pages::admin.settings-backups',
    'admin.integrations.pexels',
    'admin.integrations.mail',
]);

it('hides the actions that change things from settings viewers', function (): void {
    RecordType::factory()->create();
    $this->actingAs(viewOnlyStaff(['settings.view']));

    Livewire::test('pages::admin.settings-general')->assertDontSee('Clear saved copies');
    Livewire::test('pages::admin.settings-bookings')->assertDontSee('Make a calendar link');
    Livewire::test('pages::admin.settings-export-import')
        ->assertDontSee('Download bundle')
        ->assertDontSee('Check bundle');
    $this->get(route('admin.settings-export-download'))->assertForbidden();
    Livewire::test('pages::admin.settings-integrations')->assertDontSeeHtml('wire:click="disconnect"');
    Livewire::test('admin.integrations.pexels')->assertDontSee('Disconnect');

    Livewire::test('pages::admin.settings-content-types')
        ->assertDontSeeHtml('wire:click="confirmRemove(')
        ->call('confirmRemove', 'any')
        ->assertForbidden();

    Livewire::test('pages::admin.settings-backups')->assertSeeHtml('disabled');
    Livewire::test('admin.offsite-backups')->assertSeeHtml('disabled');
    Livewire::test('pages::admin.settings-translations')->assertDontSeeHtml('$wire.saveString');
});

it('shows only the role controls each ability allows', function (): void {
    $this->actingAs(viewOnlyStaff(['roles.view']));

    Livewire::test('pages::admin.settings-roles')
        ->assertDontSeeHtml('type="submit"')
        ->assertDontSeeHtml('wire:click="addRole"')
        ->assertDontSeeHtml('wire:click="confirmRemove(');
});

it('lists categories as plain text with no menu for viewers', function (): void {
    $category = resolve(CreateCategoryAction::class)->handle(['name' => ['en' => 'Recipes']]);
    $this->actingAs(viewOnlyStaff(['categories.view']));

    Livewire::test('pages::admin.categories-index')
        ->assertSee('Recipes')
        ->assertDontSeeHtml('href="'.route('admin.categories-edit', $category).'"')
        ->assertDontSeeHtml('icon="ellipsis-horizontal"');
});

it('lists users as plain text with no menu for staff who cannot edit them', function (): void {
    $other = User::factory()->create(['name' => 'Grace Hopper', 'active' => true]);
    $this->actingAs(viewOnlyStaff(['users.view']));

    Livewire::test('pages::admin.users-index')
        ->assertSee('Grace Hopper')
        ->assertDontSeeHtml('href="'.route('admin.users-edit', $other->id).'"');
});
