<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Enums\MediaType;
use App\Jobs\GenerateOgImage;
use App\Models\Media;
use App\Models\Page;
use App\Models\Record;
use App\Models\RecordType;
use App\Models\Settings;
use App\Services\OgImageService;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config()->set('wireup.og_path', storage_path('framework/testing/og-'.Str::random(8)));
    config()->set('wireup.og_images', true);
    Settings::set(['heading_font' => 'system']);
    Queue::fake();
});

afterEach(function (): void {
    File::deleteDirectory(config()->string('wireup.og_path'));
    File::deleteDirectory(config()->string('wireup.font_path'));
});

function sharedPage(string $slug = 'shared', string $title = 'A page worth sharing'): Page
{
    $page = Page::factory()->create([
        'title' => $title,
        'status' => ContentStatus::PUBLISHED,
        'published_at' => now()->subDay(),
        'metadata' => ['published_locales' => ['en']],
    ]);
    $page->slugs()->create(['locale' => 'en', 'slug' => $slug]);

    return $page;
}

function fakeGoogleFonts(): void
{
    Http::fake([
        'fonts.googleapis.com/*' => Http::response("@font-face { src: url(https://fonts.gstatic.com/s/heading/v1/heading.ttf) format('truetype'); }"),
        'fonts.gstatic.com/*' => Http::response(File::get(resource_path('fonts/Inter-Bold.ttf'))),
    ]);
}

function cardPixel(string $file, int $x, int $y): string
{
    $image = imagecreatefromstring((string) file_get_contents($file));
    $rgb = imagecolorsforindex($image, (int) imagecolorat($image, $x, $y));

    return sprintf('#%02x%02x%02x', $rgb['red'], $rgb['green'], $rgb['blue']);
}

/**
 * @param  array<int, array{int, int, int}>  $halves
 */
function twoColourPng(array $halves): string
{
    $image = imagecreatetruecolor(200, 100);

    foreach ($halves as $index => [$red, $green, $blue]) {
        imagefilledrectangle($image, $index * 100, 0, $index * 100 + 99, 99, (int) imagecolorallocate($image, $red, $green, $blue));
    }

    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

it('queues a share image when published content is saved', function (): void {
    sharedPage();

    Queue::assertPushed(GenerateOgImage::class);
});

it('queues nothing for content that is not published anywhere', function (): void {
    Page::factory()->create(['status' => ContentStatus::DRAFT, 'metadata' => ['published_locales' => []]]);

    Queue::assertNotPushed(GenerateOgImage::class);
});

it('draws the card at the size social networks expect, in the theme colours', function (): void {
    Settings::set(['theme' => 'custom', 'colors' => ['body_bg' => '#0b1020', 'body_text' => '#f8fafc', 'accent' => '#38b6ff']]);

    $page = sharedPage();
    $images = resolve(OgImageService::class);

    expect($images->generate($page, 'en'))->toBeTrue();

    $file = (string) $images->file($page, 'en');

    expect(getimagesize($file))->toMatchArray([0 => 1200, 1 => 630, 'mime' => 'image/png'])
        ->and(cardPixel($file, 10, 10))->toBe('#0b1020')
        ->and(cardPixel($file, 120, 77))->toBe('#38b6ff');
});

it('reuses the cached card instead of drawing it again', function (): void {
    $page = sharedPage();
    $images = resolve(OgImageService::class);

    $images->generate($page, 'en');
    File::put((string) $images->file($page, 'en'), 'cached');

    expect($images->generate($page, 'en'))->toBeTrue()
        ->and(File::get((string) $images->file($page, 'en')))->toBe('cached');
});

it('rebuilds the card when the title changes and drops the old one', function (): void {
    $page = sharedPage();
    $images = resolve(OgImageService::class);
    $images->generate($page, 'en');

    $first = $images->file($page, 'en');

    $page->update(['title' => 'A different headline']);
    $images->generate($page->fresh(), 'en');

    $second = $images->file($page->fresh(), 'en');

    expect($second)->not->toBe($first)
        ->and(File::glob(config()->string('wireup.og_path').'/page-'.$page->id.'/en-*.png'))->toHaveCount(1);
});

it('serves the generated card over a public url without cookies', function (): void {
    $page = sharedPage();
    resolve(OgImageService::class)->generate($page, 'en');

    $this->get('/shared')->assertOk()->assertSee('/og/page/'.$page->id.'/en.png', false);

    $response = $this->get(route('og.show', ['type' => 'page', 'id' => $page->id, 'locale' => 'en']))
        ->assertOk()
        ->assertHeader('content-type', 'image/png');

    expect($response->headers->getCookies())->toBeEmpty();
});

it('refuses the card for content that is not live', function (): void {
    $page = sharedPage('draft-card');
    resolve(OgImageService::class)->generate($page, 'en');
    $page->update(['status' => ContentStatus::DRAFT, 'metadata' => ['published_locales' => []]]);

    $this->get(route('og.show', ['type' => 'page', 'id' => $page->id, 'locale' => 'en']))->assertNotFound();
});

it('keeps an uploaded share image ahead of the generated one', function (): void {
    $page = sharedPage('own-image');
    resolve(OgImageService::class)->generate($page, 'en');

    $media = Media::factory()->create(['type' => MediaType::IMAGE]);
    $page->media()->attach($media->id, [
        'role' => 'og_image',
        'locale' => 'en',
        'position' => 0,
        'crop' => ['desktop' => ['crop_w' => 1200, 'crop_h' => 630, 'crop_x' => 0, 'crop_y' => 0]],
    ]);

    $this->get('/own-image')->assertOk()->assertDontSee('/og/page/', false);
});

it('reports a card that cannot be drawn and falls back to the site default', function (): void {
    Exceptions::fake();
    Settings::set([
        'heading_font' => 'playfair-display',
        'default_og_image' => ['source' => 'fallback.jpg', 'crop' => ['default' => ['crop_w' => 1200, 'crop_h' => 630, 'crop_x' => 0, 'crop_y' => 0]]],
    ]);
    File::ensureDirectoryExists(config()->string('wireup.font_path'));
    File::put(config()->string('wireup.font_path').'/playfair-display-700.ttf', 'not a font');
    File::put(config()->string('wireup.font_path').'/playfair-display-600.ttf', 'not a font');

    $page = sharedPage('broken');

    expect(resolve(OgImageService::class)->generate($page, 'en'))->toBeFalse();

    Exceptions::assertReported(ErrorException::class);
    $this->get('/broken')->assertOk()->assertDontSee('/og/page/', false)->assertSee('fallback.jpg', false);
});

it('never puts the generated card in the media library', function (): void {
    resolve(OgImageService::class)->generate(sharedPage(), 'en');

    expect(Media::query()->count())->toBe(0);
});

it('leaves no temporary files behind', function (): void {
    fakeGoogleFonts();
    Settings::set(['heading_font' => 'playfair-display']);

    $page = sharedPage();
    resolve(OgImageService::class)->generate($page, 'en');

    expect(File::glob(config()->string('wireup.og_path').'/page-'.$page->id.'/*.tmp'))->toBeEmpty()
        ->and(File::glob(config()->string('wireup.font_path').'/*.tmp'))->toBeEmpty();
});

it('skips content with no usable title', function (): void {
    $page = sharedPage('untitled', '');

    expect(resolve(OgImageService::class)->generate($page, 'en'))->toBeFalse();
});

it('forgets the cards when the content is deleted', function (): void {
    $page = sharedPage('to-delete');
    resolve(OgImageService::class)->generate($page, 'en');

    $directory = config()->string('wireup.og_path').'/page-'.$page->id;
    expect(File::isDirectory($directory))->toBeTrue();

    $page->delete();

    expect(File::isDirectory($directory))->toBeFalse();
});

it('generates for every published page and record from the command', function (): void {
    $first = sharedPage('one', 'First page');
    $second = sharedPage('two', 'Second page');

    $this->artisan('wireup:og:generate')->assertSuccessful();

    $images = resolve(OgImageService::class);

    expect($images->file($first, 'en'))->not->toBeNull()
        ->and($images->file($second, 'en'))->not->toBeNull();
});

it('runs the job for each published locale', function (): void {
    $page = sharedPage('jobbed');

    new GenerateOgImage('page', (int) $page->id)->handle(resolve(OgImageService::class));

    expect(resolve(OgImageService::class)->file($page->fresh(), 'en'))->not->toBeNull();
});

function sharedRecord(string $title = 'A record worth sharing'): Record
{
    $type = RecordType::factory()->create(['key' => 'guide', 'slug_prefix' => 'guides', 'fields' => []]);

    $record = Record::factory()->create([
        'record_type_id' => $type->id,
        'title' => ['en' => $title],
        'status' => ContentStatus::PUBLISHED,
        'published_at' => now()->subDay(),
        'metadata' => ['published_locales' => ['en']],
    ]);
    $record->setSlugs();

    return $record;
}

it('makes and serves a card for a record too', function (): void {
    $record = sharedRecord();

    expect(resolve(OgImageService::class)->generate($record, 'en'))->toBeTrue();

    $this->get(route('og.show', ['type' => 'record', 'id' => $record->id, 'locale' => 'en']))
        ->assertOk()
        ->assertHeader('content-type', 'image/png');
});

it('runs the job for a record', function (): void {
    $record = sharedRecord();

    new GenerateOgImage('record', (int) $record->id)->handle(resolve(OgImageService::class));

    expect(resolve(OgImageService::class)->file($record->fresh(), 'en'))->not->toBeNull();
});

it('does nothing when the job runs for content that is gone', function (): void {
    new GenerateOgImage('page', 999999)->handle(resolve(OgImageService::class));

    expect(File::isDirectory(config()->string('wireup.og_path')))->toBeFalse();
});

it('keeps one job per piece of content on the queue', function (): void {
    $job = new GenerateOgImage('page', 7);

    expect($job->middleware())->toHaveCount(1)
        ->and($job->middleware()[0])->toBeInstanceOf(WithoutOverlapping::class);
});

it('rebuilds every card when the command is forced', function (): void {
    $page = sharedPage('forced', 'Forced page');
    $images = resolve(OgImageService::class);
    $images->generate($page, 'en');

    $before = $images->file($page, 'en');

    $this->artisan('wireup:og:generate', ['--force' => true])->assertSuccessful();

    expect($images->file($page->fresh(), 'en'))->not->toBeNull()
        ->and(basename((string) $before))->toBe(basename((string) $images->file($page->fresh(), 'en')));
});

it('reports what it had to skip', function (): void {
    sharedPage('skipped', '');

    $this->artisan('wireup:og:generate')
        ->expectsOutputToContain('Skipped')
        ->assertSuccessful();
});

it('has no card for a record without a page of its own', function (): void {
    $record = sharedRecord();
    $record->recordType->update(['has_detail_page' => false]);

    $this->get(route('og.show', ['type' => 'record', 'id' => $record->id, 'locale' => 'en']))->assertNotFound();
});

it('draws the title in the site heading font, fetched from Google once', function (): void {
    fakeGoogleFonts();
    Settings::set(['heading_font' => 'playfair-display']);

    $images = resolve(OgImageService::class);
    $images->generate(sharedPage('first'), 'en');
    $images->generate(sharedPage('second', 'Another page'), 'en');

    expect(File::exists(config()->string('wireup.font_path').'/playfair-display-700.ttf'))->toBeTrue()
        ->and(File::exists(config()->string('wireup.font_path').'/playfair-display-600.ttf'))->toBeTrue();

    Http::assertSentCount(4);
    Http::assertSent(fn (Request $request): bool => ($request->data()['family'] ?? null) === 'Playfair Display:wght@700');
});

it('falls back to the regular weight of a font that has no bold', function (): void {
    Http::fake([
        'fonts.googleapis.com/*' => fn (Request $request) => str_contains($request['family'], ':wght@')
            ? Http::response('Font family not found', 400)
            : Http::response("@font-face { src: url(https://fonts.gstatic.com/s/bebasneue/v1/regular.ttf) format('truetype'); }"),
        'fonts.gstatic.com/*' => Http::response(File::get(resource_path('fonts/Inter-Bold.ttf'))),
    ]);
    Settings::set(['heading_font' => 'bebas-neue']);

    resolve(OgImageService::class)->generate(sharedPage(), 'en');

    expect(File::exists(config()->string('wireup.font_path').'/bebas-neue-700.ttf'))->toBeTrue();
});

it('uses the bundled font when Google cannot supply one, and asks again a day later', function (Closure $google): void {
    Http::fake(['fonts.googleapis.com/*' => $google, 'fonts.gstatic.com/*' => Http::response('<html>Not a font</html>')]);
    Settings::set(['heading_font' => 'playfair-display']);

    $images = resolve(OgImageService::class);
    $page = sharedPage();

    expect($images->generate($page, 'en'))->toBeTrue()
        ->and(File::glob(config()->string('wireup.font_path').'/*.ttf'))->toBeEmpty();

    $sent = count(Http::recorded());
    $images->generate(sharedPage('again', 'Another page'), 'en');
    expect(Http::recorded())->toHaveCount($sent);

    $this->travel(25)->hours();
    $images->generate(sharedPage('later', 'A later page'), 'en');
    expect(count(Http::recorded()))->toBeGreaterThan($sent);
})->with([
    'refused' => [fn (): Closure => fn () => Http::response('Font family not found', 400)],
    'no font file listed' => [fn (): Closure => fn () => Http::response('@font-face { font-family: x; }')],
    'download is not a font' => [fn (): Closure => fn () => Http::response("@font-face { src: url(https://fonts.gstatic.com/s/x/v1/x.ttf) format('truetype'); }")],
    'offline' => [fn (): Closure => fn () => Http::failedConnection()],
]);

it('rebuilds the card when the heading font changes', function (): void {
    fakeGoogleFonts();

    $page = sharedPage();
    $images = resolve(OgImageService::class);
    $images->generate($page, 'en');
    $before = $images->file($page, 'en');

    Settings::set(['heading_font' => 'playfair-display']);
    $images->generate($page, 'en');

    expect($images->file($page, 'en'))->not->toBe($before)
        ->and(File::glob(config()->string('wireup.og_path').'/page-'.$page->id.'/en-*.png'))->toHaveCount(1);
});

it('puts a raster header logo in the footer, cropped like the site', function (): void {
    Storage::fake('public');
    Storage::disk('public')->put('logo.png', twoColourPng([[255, 0, 0], [0, 0, 255]]));
    Settings::set(['logo_header' => ['source' => 'logo.png', 'crop' => ['default' => ['crop_w' => 100, 'crop_h' => 100, 'crop_x' => 100, 'crop_y' => 0]]]]);

    $page = sharedPage();
    $images = resolve(OgImageService::class);
    $images->generate($page, 'en');

    expect(cardPixel((string) $images->file($page, 'en'), 90, 540))->toBe('#0000ff');
});

it('shows the site name when the logo cannot be drawn', function (string $source): void {
    Storage::fake('public');
    $images = resolve(OgImageService::class);

    $plain = sharedPage('plain');
    $images->generate($plain, 'en');

    Settings::set(['logo_header' => ['source' => $source]]);
    $logo = sharedPage('with-logo');
    $images->generate($logo, 'en');

    expect(File::get((string) $images->file($logo, 'en')))->toBe(File::get((string) $images->file($plain, 'en')));
})->with([
    'svg logo' => ['logo.svg'],
    'missing file' => ['missing.png'],
]);
