<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Page;
use App\Models\Record;
use App\Models\RecordType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function editingPage(User $user, Page $page): Testable
{
    return Livewire::actingAs($user)->test('admin.editing-presence', ['channel' => 'presence:admin.pages-edit:'.$page->id]);
}

function staff(string $name, string $role = 'owner'): User
{
    return User::factory()->for(Role::query()->where('key', $role)->firstOrFail())->create(['name' => $name, 'active' => true]);
}

beforeEach(function (): void {
    $this->page = Page::factory()->create();
});

it('shows who else has the same page open', function (): void {
    $ada = staff('Ada Lovelace');
    $grace = staff('Grace Hopper');

    editingPage($ada, $this->page)->assertDontSee('is also editing');

    editingPage($grace, $this->page)
        ->assertSee('Ada Lovelace is also editing')
        ->assertSee('wire:poll.20s.visible="beat"', false);

    editingPage($ada, $this->page)->assertSee('Grace Hopper is also editing');
});

it('keeps different pages apart', function (): void {
    editingPage(staff('Ada Lovelace'), $this->page);

    editingPage(staff('Grace Hopper'), Page::factory()->create())->assertDontSee('is also editing');
});

it('forgets editors whose heartbeat stopped and those who left', function (): void {
    $ada = staff('Ada Lovelace');
    $grace = staff('Grace Hopper');
    $adaScreen = editingPage($ada, $this->page);

    $this->travel(46)->seconds();

    editingPage($grace, $this->page)->assertDontSee('Ada Lovelace');

    $this->actingAs($ada);
    $adaScreen->call('beat');

    editingPage($grace, $this->page)->assertSee('Ada Lovelace is also editing');

    $this->actingAs($ada);
    $adaScreen->call('leave');

    editingPage($grace, $this->page)->assertDontSee('Ada Lovelace');
});

it('sums up more than three other editors', function (): void {
    foreach (['Ada Lovelace', 'Grace Hopper', 'Katherine Johnson', 'Margaret Hamilton'] as $name) {
        editingPage(staff($name), $this->page);
    }

    editingPage(staff('Radia Perlman'), $this->page)
        ->assertSee('4 others are also editing')
        ->assertSee('Ada Lovelace is also editing')
        ->assertSee('+1')
        ->assertSee('Margaret Hamilton');
});

it('keeps developers out of sight of other roles', function (): void {
    editingPage(staff('Dev One', Role::DEVELOPER), $this->page);

    editingPage(staff('Ada Lovelace'), $this->page)->assertDontSee('Dev One');

    editingPage(staff('Dev Two', Role::DEVELOPER), $this->page)->assertSee('Dev One');
});

it('stays empty and silent away from edit screens', function (): void {
    $this->actingAsAdmin();

    $html = (string) $this->get(route('admin.dashboard'))->assertOk()->getContent();

    expect($html)->not->toContain('data-editing-presence');

    Livewire::test('admin.editing-presence')
        ->assertSet('channel', '')
        ->call('beat')
        ->call('leave')
        ->assertDontSee('is also editing');

    expect(Cache::get(''))->toBeNull();
});

it('starts a heartbeat when an edit screen opens', function (): void {
    $this->actingAs(staff('Ada Lovelace'));

    $this->get(route('admin.pages-edit', $this->page))->assertOk()->assertSee('data-editing-presence', false);

    editingPage(staff('Grace Hopper'), $this->page)->assertSee('Ada Lovelace is also editing');
});

it('watches the record, user and category edit screens too', function (string $route, Closure $parameters): void {
    $this->actingAsAdmin();

    $this->get(route($route, $parameters()))->assertOk()->assertSee('data-editing-presence', false);
})->with([
    'records' => ['admin.records-edit', function (): array {
        $type = RecordType::factory()->create(['key' => 'guide', 'name' => 'Guides', 'slug_prefix' => 'guides', 'fields' => []]);

        return [$type, Record::factory()->create(['record_type_id' => $type->id])];
    }],
    'users' => ['admin.users-edit', fn (): array => [User::factory()->create()]],
    'categories' => ['admin.categories-edit', fn (): array => [Category::factory()->create()]],
]);
