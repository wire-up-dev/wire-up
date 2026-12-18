<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Jobs\RunSiteImport;
use App\Models\Page;
use App\Models\Role;
use App\Models\Settings;
use App\Models\User;
use App\Services\SiteBundle;
use App\Services\SiteExporter;
use App\Services\TransferService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

beforeEach(function (): void {
    config()->set('wireup.transfer_path', storage_path('framework/testing/screen-'.Str::random(8)));
    Storage::fake(config()->string('filesystems.media'));
});

afterEach(function (): void {
    File::deleteDirectory(config()->string('wireup.transfer_path'));
});

function screenBundle(string $name = 'screen.zip'): string
{
    $path = config()->string('wireup.transfer_path').'/'.$name;
    SiteExporter::current()->export($path);

    return $path;
}

it('can render the export and import screen', function (): void {
    $this->actingAsAdmin()
        ->get(route('admin.settings-export-import'))
        ->assertOk()
        ->assertSeeLivewire('pages::admin.settings-export-import')
        ->assertSee('Export this site')
        ->assertSee('Import a site')
        ->assertSeeInOrder(['data-flux-breadcrumbs', route('admin.settings-general'), 'Settings', 'Export / Import'], false);
});

it('links the screen from the settings sidebar', function (): void {
    $this->actingAsAdmin()
        ->get(route('admin.settings-updates'))
        ->assertOk()
        ->assertSee('Export / Import')
        ->assertSee(route('admin.settings-export-import'));
});

it('redirects non-admins away', function (): void {
    $member = User::factory()->create(['active' => true, 'role' => 'member']);

    $this->actingAs($member)
        ->fromRoute('home')
        ->get(route('admin.settings-export-import'))
        ->assertRedirectToRoute('home');
});

it('streams a bundle download from disk and deletes it once sent', function (): void {
    $response = $this->actingAsAdmin()
        ->get(route('admin.settings-export-download'))
        ->assertOk()
        ->assertDownload(SiteExporter::bundleName());

    expect($response->baseResponse)->toBeInstanceOf(BinaryFileResponse::class)
        ->and(File::glob(config()->string('wireup.transfer_path').'/*.zip'))->toHaveCount(1);

    ob_start();
    $response->baseResponse->sendContent();
    ob_end_clean();

    expect(File::glob(config()->string('wireup.transfer_path').'/*.zip'))->toBeEmpty();
});

it('links the download button to the export route', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->assertSeeHtml('href="'.route('admin.settings-export-download').'"')
        ->set('withSecrets', true)
        ->assertSeeHtml('href="'.route('admin.settings-export-download', ['secrets' => 1]).'"');
});

it('includes secrets in the download when asked', function (): void {
    Settings::set(['pexels_api_key' => 'secret-key']);

    $response = $this->actingAsAdmin()
        ->get(route('admin.settings-export-download', ['secrets' => 1]))
        ->assertDownload();

    expect(downloadedBundleSite($response))->toContain('pexels_api_key');
});

it('leaves secrets out for staff who are not owners, even when asked', function (): void {
    Settings::set(['pexels_api_key' => 'secret-key']);
    $role = Role::query()->create(['key' => 'settings-admin', 'name' => 'Settings admin', 'abilities' => ['settings.view', 'settings.edit'], 'bypass' => false, 'is_protected' => false]);
    $staff = User::factory()->role($role)->create(['active' => true]);

    Livewire::actingAs($staff)->test('pages::admin.settings-export-import')
        ->assertDontSee('Include API keys and mail credentials')
        ->set('withSecrets', true)
        ->assertSeeHtml('href="'.route('admin.settings-export-download').'"');

    $response = $this->actingAs($staff)
        ->get(route('admin.settings-export-download', ['secrets' => 1]))
        ->assertDownload();

    expect(downloadedBundleSite($response))->not->toContain('pexels_api_key');
});

function downloadedBundleSite(TestResponse $response): string
{
    $zip = new ZipArchive;
    $zip->open($response->baseResponse->getFile()->getPathname());
    $site = (string) $zip->getFromName(SiteBundle::SITE_ENTRY);
    $zip->close();

    return $site;
}

it('shows what a bundle at a server path holds', function (): void {
    Page::factory()->create(['status' => ContentStatus::PUBLISHED]);
    $bundle = screenBundle();

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->set('serverPath', $bundle)
        ->call('inspect')
        ->assertSet('inspection.problems', [])
        ->assertSee('Bundle contents')
        ->assertSee('Replace this site');
});

/**
 * @param  array<string, mixed>  $changes
 */
function rewriteBundleManifest(string $bundle, array $changes): void
{
    $zip = new ZipArchive;
    $zip->open($bundle);
    $manifest = json_decode((string) $zip->getFromName(SiteBundle::MANIFEST_ENTRY), true);
    $zip->addFromString(SiteBundle::MANIFEST_ENTRY, (string) json_encode([...$manifest, ...$changes]));
    $zip->close();
}

it('swaps the form for the check result, saying when and where the bundle was exported', function (): void {
    $bundle = screenBundle();
    rewriteBundleManifest($bundle, ['exported_at' => now()->subDays(2)->toIso8601String(), 'app_version' => 'v0.9.6']);

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->assertSee('Bundle file')
        ->set('serverPath', $bundle)
        ->call('inspect')
        ->assertSee('Bundle contents')
        ->assertSee('Exported 2 days ago from Wire Up v0.9.6')
        ->assertDontSee('Bundle file')
        ->assertDontSee('Check bundle')
        ->call('discardInspection')
        ->assertSet('inspection', null)
        ->assertSet('bundle', null)
        ->assertSee('Bundle file')
        ->assertDontSee('Bundle contents');
});

it('leaves out the export line when the bundle carries no usable date', function (mixed $exportedAt): void {
    $bundle = screenBundle();
    rewriteBundleManifest($bundle, ['exported_at' => $exportedAt]);

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->set('serverPath', $bundle)
        ->call('inspect')
        ->assertSee('Bundle contents')
        ->assertDontSee('Exported');
})->with([
    'not a date' => ['sometime last week'],
    'not a string' => [20261214],
]);

it('names only the date when the bundle does not say which version made it', function (): void {
    $bundle = screenBundle();
    rewriteBundleManifest($bundle, ['exported_at' => now()->subHours(3)->toIso8601String(), 'app_version' => null]);

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->set('serverPath', $bundle)
        ->call('inspect')
        ->assertSee('Exported 3 hours ago')
        ->assertDontSee('from Wire Up');
});

it('does not let the browser rewrite the check result', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->set('inspection', ['manifest' => [], 'problems' => [], 'tables' => [], 'media' => ['expected' => 0, 'present' => 0, 'missing' => []], 'imported' => false]);
})->throws(CannotUpdateLockedPropertyException::class);

it('resolves a server path relative to the project root', function (): void {
    $bundle = screenBundle();
    $relative = Str::after($bundle, base_path().'/');

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->set('serverPath', $relative)
        ->call('inspect')
        ->assertSet('inspection.problems', []);
});

it('complains when no bundle is given', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->call('inspect')
        ->assertSet('inspection', null);
});

it('complains when the server path holds no bundle', function (): void {
    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->set('serverPath', 'storage/app/transfers/not-here.zip')
        ->call('inspect')
        ->assertSet('inspection', null);
});

it('reports an unreadable bundle instead of failing', function (): void {
    $path = config()->string('wireup.transfer_path').'/rubbish.zip';
    File::ensureDirectoryExists(dirname($path));
    File::put($path, 'not a zip at all');

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->set('serverPath', $path)
        ->call('inspect')
        ->assertSet('inspection', null);
});

it('queues the import and marks it pending', function (): void {
    Queue::fake();

    $bundle = screenBundle();
    $admin = User::factory()->create(['active' => true, 'role' => 'admin']);

    Livewire::actingAs($admin)->test('pages::admin.settings-export-import')
        ->set('serverPath', $bundle)
        ->call('inspect')
        ->call('startImport')
        ->assertSet('inspection', null);

    Queue::assertPushedOn('system', RunSiteImport::class, fn (RunSiteImport $job): bool => $job->ownerId === $admin->id
        && $job->deleteBundle
        && str_contains($job->path, 'import-'));

    expect(resolve(TransferService::class)->state())->toMatchArray(['status' => 'pending']);
});

it('stages a copy of the bundle so the original is left alone', function (): void {
    Queue::fake();

    $bundle = screenBundle();

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->set('serverPath', $bundle)
        ->call('inspect')
        ->call('startImport');

    expect(File::exists($bundle))->toBeTrue()
        ->and(File::glob(config()->string('wireup.transfer_path').'/import-*.zip'))->toHaveCount(1);
});

it('does not leave the uploaded bundle on disk after staging it', function (): void {
    Queue::fake();

    $this->actingAsAdmin();

    $component = Livewire::test('pages::admin.settings-export-import')
        ->set('bundle', UploadedFile::fake()->createWithContent('site.zip', File::get(screenBundle())));

    $upload = (string) $component->get('bundle')->getRealPath();

    expect(File::exists($upload))->toBeTrue();

    $component->call('inspect')->call('startImport');

    expect(File::exists($upload))->toBeFalse()
        ->and(File::glob(config()->string('wireup.transfer_path').'/import-*.zip'))->toHaveCount(1);
});

it('refuses to start a second import while one is running', function (): void {
    Queue::fake();

    $bundle = screenBundle();
    resolve(TransferService::class)->markRunning('other.zip', 'Replacing site content');

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->set('serverPath', $bundle)
        ->call('startImport');

    Queue::assertNothingPushed();
});

it('will not import a bundle other than the one that was checked', function (): void {
    Queue::fake();

    $checked = screenBundle('checked.zip');
    $other = screenBundle('other.zip');

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->set('serverPath', $checked)
        ->call('inspect')
        ->assertNotSet('inspection', null)
        ->set('serverPath', $other)
        ->assertSet('inspection', null)
        ->call('startImport')
        ->assertDispatched('toast-show', toastSays('Check the bundle again before importing it.'));

    Queue::assertNothingPushed();
});

it('does not queue anything when the bundle path is unusable', function (): void {
    Queue::fake();

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->set('serverPath', 'nope.zip')
        ->call('startImport');

    Queue::assertNothingPushed();

    expect(resolve(TransferService::class)->state()['status'])->toBe('idle');
});

it('shows progress while an import runs', function (): void {
    resolve(TransferService::class)->markRunning('site.zip', 'Replacing site content');

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->assertSee('Importing site.zip')
        ->assertSee('Replacing site content')
        ->assertDontSee('Check bundle');
});

it('lists the import steps, ticking off the ones that are done', function (): void {
    resolve(TransferService::class)->markRunning('site.zip', 'Replacing site content');

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->assertSeeHtmlInOrder([
            'data-step-state="done"', 'Reading the bundle',
            'data-step-state="current"', 'aria-current="step"', 'Replacing site content',
        ]);
});

it('shows the waiting message before the worker picks the import up', function (): void {
    resolve(TransferService::class)->markPending('site.zip');

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->assertSee('Waiting for the scheduler to start the import');
});

it('shows the outcome of a finished import and dismisses it', function (): void {
    resolve(TransferService::class)->markFinished('site.zip', '4 pages, 12 records');

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->assertSee('Imported site.zip')
        ->assertSee('4 pages, 12 records')
        ->assertSee('storage:link')
        ->call('dismissState')
        ->assertDontSee('Imported site.zip');

    expect(resolve(TransferService::class)->state()['status'])->toBe('idle');
});

it('shows a failed import with its output', function (): void {
    resolve(TransferService::class)->markFailed('site.zip', 'The bundle is missing manifest.json.');

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->assertSee('Importing site.zip failed')
        ->assertSee('The bundle is missing manifest.json.');
});

it('warns when an import stops responding', function (): void {
    resolve(TransferService::class)->markPending('site.zip');

    $this->travel(11)->minutes();

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->assertSee('stopped responding');
});

it('clears a stale inspection when the state is refreshed', function (): void {
    $bundle = screenBundle();

    $this->actingAsAdmin();

    Livewire::test('pages::admin.settings-export-import')
        ->set('serverPath', $bundle)
        ->call('inspect')
        ->assertSet('inspection.problems', [])
        ->call('refreshState')
        ->assertSet('inspection', null)
        ->assertDontSee('Bundle contents');
});

it('caps the upload size to what the server accepts', function (): void {
    $this->actingAsAdmin();

    $limit = Livewire::test('pages::admin.settings-export-import')->instance()->maxUploadKilobytes();

    expect($limit)->toBeGreaterThan(0);
});

function accountsBundle(): string
{
    $path = config()->string('wireup.transfer_path').'/accounts.zip';
    SiteExporter::current()->export($path, withSecrets: true);

    return $path;
}

it('warns an owner that importing a bundle with accounts signs them out', function (): void {
    $owner = User::factory()->owner()->create();
    $bundle = accountsBundle();

    Livewire::actingAs($owner)->test('pages::admin.settings-export-import')
        ->set('serverPath', $bundle)
        ->call('inspect')
        ->assertSet('inspection.accounts', true)
        ->assertSee('Every account is replaced too, so you will be signed out.');
});

it('leaves the accounts out of the check for staff who may not change secrets', function (): void {
    $admin = User::factory()->admin()->create();
    $bundle = accountsBundle();

    Livewire::actingAs($admin)->test('pages::admin.settings-export-import')
        ->set('serverPath', $bundle)
        ->call('inspect')
        ->assertSet('inspection.accounts', false)
        ->assertDontSee('Every account is replaced too');
});
