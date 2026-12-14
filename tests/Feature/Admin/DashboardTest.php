<?php

declare(strict_types=1);

use App\Enums\ActivityEvent;
use App\Enums\BlockType;
use App\Enums\ContentStatus;
use App\Models\Activity;
use App\Models\Block;
use App\Models\Media;
use App\Models\Page;
use App\Models\PageView;
use App\Models\Record;
use App\Models\RecordType;
use App\Models\Role;
use App\Models\Submission;
use App\Models\User;
use App\Services\PermissionRegistry;
use App\Services\UpdateService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function staffWithoutActivityLog(string $name): User
{
    $role = Role::query()->firstOrCreate(['key' => 'no-activity-log'], [
        'name' => 'No activity log',
        'abilities' => array_values(array_diff(PermissionRegistry::abilityKeys(), ['activity.view'])),
        'bypass' => false,
        'is_protected' => false,
    ]);

    return User::factory()->role($role)->create(['name' => $name, 'active' => true]);
}

function dashboardStats(Testable $component): string
{
    $component->update(calls: [[
        'method' => '__lazyLoadIsland',
        'params' => [],
        'path' => '',
        'metadata' => ['island' => ['name' => 'stats', 'mode' => 'morph']],
    ]]);

    return implode('', $component->effects['islandFragments'] ?? []);
}

it('can render the dashboard screen', function (): void {
    $response = $this->actingAsAdmin()
        ->fromRoute('home')
        ->get(route('admin.dashboard'));

    $response->assertOk()
        ->assertSeeLivewire('pages::admin.dashboard');
});

it('shows the installed version in the sidebar footer', function (): void {
    config()->set('wireup.version_file', storage_path('framework/testing/wireup-'.Str::random(8).'/version'));
    resolve(UpdateService::class)->writeCurrentVersion('v1.2.3');

    $this->actingAsAdmin()
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee('v1.2.3');

    File::deleteDirectory(dirname((string) config('wireup.version_file')));
});

it('omits the version from the sidebar footer when unknown', function (): void {
    config()->set('wireup.version_file', storage_path('framework/testing/wireup-'.Str::random(8).'/missing'));

    $this->actingAsAdmin()
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee(__('Made with'))
        ->assertDontSee('v1.2.3');
});

it('shows a media gallery launcher in the sidebar', function (): void {
    $this->actingAsAdmin()
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee('Media')
        ->assertSee("Livewire.dispatch('select-media', { target: 'media-gallery'", false);
});

it('redirects authenticated non-admin users away from dashboard', function (): void {
    $user = User::factory()->create([
        'active' => true,
        'role' => 'member',
    ]);

    $response = $this->actingAs($user)
        ->fromRoute('home')
        ->get(route('admin.dashboard'));

    $response->assertRedirectToRoute('home');
});

it('redirects guests away from dashboard', function (): void {
    $response = $this->fromRoute('home')
        ->get(route('admin.dashboard'));

    $response->assertRedirectToRoute('login');
});

it('shows content breakdown and recent activity', function (): void {
    $type = RecordType::factory()->create([
        'key' => 'product', 'slug_prefix' => 'products', 'name' => 'Products', 'fields' => [],
    ]);
    Record::factory()->create([
        'record_type_id' => $type->id,
        'title' => ['en' => 'Live Widget'],
        'status' => ContentStatus::PUBLISHED,
        'published_at' => now()->subDay(),
        'metadata' => ['published_locales' => ['en']],
    ]);

    $this->actingAs(staffWithoutActivityLog('Content Editor'));

    $component = Livewire::test('pages::admin.dashboard')
        ->assertOk()
        ->assertSee('Products')
        ->assertSee('Live Widget');

    expect(dashboardStats($component))->toContain('Published items');
});

it('draws the last seven days under each stat, with empty days as zero', function (): void {
    $this->travelTo(now()->setDate(2026, 12, 11)->setTime(12, 0));
    Page::factory()->create(['status' => ContentStatus::PUBLISHED, 'published_at' => now()->subDays(2)]);
    Page::factory()->create(['status' => ContentStatus::PUBLISHED, 'published_at' => now()->subDays(7)]);
    Page::factory()->create(['status' => ContentStatus::DRAFT, 'published_at' => now()->subDay()]);
    Record::factory()->create(['status' => ContentStatus::PUBLISHED, 'published_at' => now()->subHour()]);
    Submission::factory()->count(2)->create(['created_at' => now()->subDays(6)->startOfDay()]);
    Submission::factory()->create(['created_at' => now()->subDays(7)->endOfDay()]);
    Media::factory()->create(['created_at' => now()->subDay()]);
    PageView::factory()->create(['day' => '2026-12-08', 'views' => 12]);
    PageView::factory()->create(['day' => '2026-12-01', 'views' => 40]);

    $this->actingAsAdmin();

    $component = Livewire::test('pages::admin.dashboard');

    expect(dashboardStats($component))->toContain('data-sparkline');

    $trends = $component->instance()->trends;

    $days = ['2026-12-05', '2026-12-06', '2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'];
    $series = fn (array $values): array => array_map(fn (string $date, int $value): array => ['date' => $date, 'value' => $value], $days, $values);

    expect($trends)->toBe([
        'published' => $series([0, 0, 0, 0, 1, 0, 1]),
        'messages' => $series([2, 0, 0, 0, 0, 0, 0]),
        'media' => $series([0, 0, 0, 0, 0, 1, 0]),
        'views' => $series([0, 0, 0, 12, 0, 0, 0]),
    ]);
});

it('shows unread message count and latest messages', function (): void {
    Submission::factory()->create(['name' => 'Ada Lovelace', 'read_at' => null]);
    Submission::factory()->create(['name' => 'Alan Turing', 'read_at' => now()]);

    $this->actingAsAdmin();

    $component = Livewire::test('pages::admin.dashboard')->assertSee('Ada Lovelace');

    expect(dashboardStats($component))->toContain('Unread messages');
});

it('leaves messages off the dashboard and the sidebar while the site has no form', function (): void {
    Block::query()->where('type', BlockType::CONTACT_FORM)->delete();

    $this->actingAsAdmin()->get(route('admin.dashboard'))
        ->assertOk()
        ->assertDontSee(route('admin.inbox-index'), false)
        ->assertDontSee('Unread messages')
        ->assertDontSee('Latest messages')
        ->assertDontSee('Messages');
});

it('shows messages on the dashboard and the sidebar once a page has a form', function (BlockType $form): void {
    Block::query()->where('type', BlockType::CONTACT_FORM)->delete();
    Page::factory()->create()->blocks()->create(['type' => $form, 'position' => 0, 'content' => $form->defaultContent()]);

    $this->actingAsAdmin()->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee(route('admin.inbox-index'), false)
        ->assertSee('Latest messages')
        ->assertSee('No messages yet.');
})->with([BlockType::CONTACT_FORM, BlockType::NEWSLETTER]);

it('lists users who are currently online', function (): void {
    User::factory()->create(['name' => 'Recently Active', 'last_seen_at' => now()->subMinutes(2)]);
    User::factory()->create(['name' => 'Long Gone', 'last_seen_at' => now()->subDays(3)]);

    $this->actingAsAdmin();

    Livewire::test('pages::admin.dashboard')
        ->assertSee('Recently Active')
        ->assertDontSee('Long Gone');
});

it('shows who edited an item in recent activity when multiple staff exist', function (): void {
    $type = RecordType::factory()->create(['key' => 'product', 'slug_prefix' => 'products', 'fields' => []]);
    $editor = staffWithoutActivityLog('Grace Hopper');
    staffWithoutActivityLog('View Admin');

    $this->actingAs($editor);
    Record::factory()->create(['record_type_id' => $type->id, 'title' => ['en' => 'Team Item']]);

    Livewire::test('pages::admin.dashboard')
        ->assertSee('Team Item')
        ->assertSee('· by Grace Hopper');
});

it('hides the editor in recent activity when only one staff user exists', function (): void {
    $type = RecordType::factory()->create(['key' => 'product', 'slug_prefix' => 'products', 'fields' => []]);
    $admin = staffWithoutActivityLog('Solo Admin');

    $this->actingAs($admin);
    Record::factory()->create(['record_type_id' => $type->id, 'title' => ['en' => 'Solo Item']]);

    Livewire::test('pages::admin.dashboard')
        ->assertSee('Solo Item')
        ->assertDontSee('by Solo Admin');
});

it('shows the latest activity to people who may see the log, leaving out sign-ins', function (): void {
    $page = Page::factory()->create();
    Activity::factory()->create(['event' => ActivityEvent::PAGE_PUBLISHED, 'subject_type' => 'page', 'subject_id' => $page->id, 'subject_label' => 'Spring menu']);
    Activity::factory()->create(['event' => ActivityEvent::BACKUP_CREATED, 'subject_label' => null]);
    Activity::factory()->create(['event' => ActivityEvent::SIGNED_IN, 'subject_label' => 'should-not-show']);

    $this->actingAsAdmin();

    Livewire::test('pages::admin.dashboard')
        ->assertSee(route('admin.settings-activity'))
        ->assertSee(route('admin.pages-edit', $page))
        ->assertSeeInOrder(['Created backup', 'System', 'Spring menu', 'Published page · System'])
        ->assertDontSee('should-not-show')
        ->assertDontSee('Nothing edited yet.');
});

it('says when the activity log is still empty', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.dashboard')->assertSee('Nothing yet.');
});

it('counts distinct anonymous visitors rather than session rows', function (): void {
    config()->set('session.driver', 'database');

    $admin = User::factory()->create(['active' => true, 'role' => 'admin', 'last_seen_at' => now()]);

    DB::table('sessions')->insert([
        ['id' => 'visitor-a-1', 'user_id' => null, 'ip_address' => '10.0.0.1', 'user_agent' => 'Mozilla/5.0 (Macintosh) Chrome/141.0 Safari/537.36', 'payload' => '', 'last_activity' => now()->getTimestamp()],
        ['id' => 'visitor-a-2', 'user_id' => null, 'ip_address' => '10.0.0.1', 'user_agent' => 'Mozilla/5.0 (Macintosh) Chrome/141.0 Safari/537.36', 'payload' => '', 'last_activity' => now()->subMinutes(2)->getTimestamp()],
        ['id' => 'visitor-a-3', 'user_id' => null, 'ip_address' => '10.0.0.1', 'user_agent' => 'Mozilla/5.0 (Macintosh) Chrome/141.0 Safari/537.36', 'payload' => '', 'last_activity' => now()->subMinutes(5)->getTimestamp()],
        ['id' => 'visitor-b', 'user_id' => null, 'ip_address' => '10.0.0.2', 'user_agent' => 'Mozilla/5.0 (Macintosh) Chrome/141.0 Safari/537.36', 'payload' => '', 'last_activity' => now()->getTimestamp()],
        ['id' => 'visitor-c', 'user_id' => null, 'ip_address' => '10.0.0.1', 'user_agent' => 'Mozilla/5.0 (iPhone) Version/18.0 Safari/604.1', 'payload' => '', 'last_activity' => now()->getTimestamp()],
        ['id' => 'stale', 'user_id' => null, 'ip_address' => '10.0.0.9', 'user_agent' => 'Mozilla/5.0 (Macintosh) Chrome/141.0 Safari/537.36', 'payload' => '', 'last_activity' => now()->subHour()->getTimestamp()],
        ['id' => 'signed-in', 'user_id' => $admin->id, 'ip_address' => '10.0.0.3', 'user_agent' => 'Mozilla/5.0 (Macintosh) Chrome/141.0 Safari/537.36', 'payload' => '', 'last_activity' => now()->getTimestamp()],
    ]);

    $component = Livewire::actingAs($admin)->test('pages::admin.dashboard');

    expect($component->instance()->visitorsOnline)->toBe(3);

    $component->assertSee('Users online');

    expect(dashboardStats($component))->toContain('Online now');
});

it('reports no visitors online when sessions are not stored in the database', function (): void {
    config()->set('session.driver', 'array');

    $this->actingAsAdmin();

    expect(Livewire::test('pages::admin.dashboard')->instance()->visitorsOnline)->toBe(0);
});

it('adds users and visitors together in the online tile', function (): void {
    config()->set('session.driver', 'database');

    $admin = User::factory()->create(['active' => true, 'role' => 'admin', 'last_seen_at' => now()]);
    User::factory()->create(['active' => true, 'role' => 'admin', 'last_seen_at' => now()->subMinute()]);

    DB::table('sessions')->insert([
        ['id' => 'visitor-1', 'user_id' => null, 'ip_address' => '10.1.0.1', 'user_agent' => 'Mozilla/5.0 (Macintosh) Chrome/141.0 Safari/537.36', 'payload' => '', 'last_activity' => now()->getTimestamp()],
        ['id' => 'visitor-2', 'user_id' => null, 'ip_address' => '10.1.0.2', 'user_agent' => 'Mozilla/5.0 (Macintosh) Chrome/141.0 Safari/537.36', 'payload' => '', 'last_activity' => now()->getTimestamp()],
        ['id' => 'visitor-3', 'user_id' => null, 'ip_address' => '10.1.0.3', 'user_agent' => 'Mozilla/5.0 (Macintosh) Chrome/141.0 Safari/537.36', 'payload' => '', 'last_activity' => now()->getTimestamp()],
    ]);

    $component = Livewire::actingAs($admin)->test('pages::admin.dashboard');

    expect(dashboardStats($component))->toContain('Online now')
        ->and($component->instance()->onlineUsers->count() + $component->instance()->visitorsOnline)->toBe(5);
});

it('warns on the dashboard when no email provider can deliver', function (): void {
    $this->actingAsAdmin();
    config()->set('mail.default', 'log');

    Livewire::test('pages::admin.dashboard')
        ->assertSee('No email provider is set up')
        ->assertSee('Set up email');
});

it('drops the email warning once a provider is set up', function (): void {
    $this->actingAsAdmin();
    config()->set('mail.default', 'smtp');

    Livewire::test('pages::admin.dashboard')
        ->assertDontSee('No email provider is set up');
});

it('drops the email warning when the site smtp settings are filled in', function (): void {
    $this->actingAsAdmin();
    config()->set('mail.default', 'log');
    config()->set('site.mail_host', 'smtp.example.com');
    config()->set('site.mail_username', 'postmaster');
    config()->set('site.mail_password', 'secret');
    config()->set('site.mail_from_address', 'hello@example.com');

    Livewire::test('pages::admin.dashboard')
        ->assertDontSee('No email provider is set up');
});

it('shows skeletons until the stats load, then refreshes the stats and side cards every 30 seconds', function (): void {
    $this->actingAsAdmin();

    $component = Livewire::test('pages::admin.dashboard')
        ->assertSeeHtml('data-stats-loading')
        ->assertDontSee('Published items')
        ->assertSeeHtml('wire:poll.30s.visible');

    expect(dashboardStats($component))->toContain('Published items')
        ->toContain('wire:poll.30s.visible')
        ->not->toContain('data-stats-loading');
});

it('marks the online tile with a pulsing dot only while someone is online', function (): void {
    config()->set('session.driver', 'array');
    $this->actingAsAdmin();

    expect(dashboardStats(Livewire::test('pages::admin.dashboard')))->not->toContain('data-online-pulse');

    User::factory()->create(['name' => 'Grace Hopper', 'active' => true, 'role' => 'admin', 'last_seen_at' => now()]);

    $component = Livewire::test('pages::admin.dashboard')->assertSeeInOrder(['Users online', 'Grace Hopper']);

    expect(dashboardStats($component))->toContain('data-online-pulse');
});
