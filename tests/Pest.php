<?php

declare(strict_types=1);

use App\Enums\ActivityEvent;
use App\Enums\ContentStatus;
use App\Models\Activity;
use App\Models\Page;
use App\Models\Record;
use App\Models\RecordType;
use App\Models\Settings;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteDatabaseDoesNotExistException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Pest\Browser\Api\PendingAwaitablePage;
use Pest\Browser\Playwright\Playwright;
use Tests\Support\FakeStripe;
use Tests\TestCase;

throw_if(file_exists(__DIR__.'/../bootstrap/cache/config.php'), RuntimeException::class, 'bootstrap/cache/config.php exists, which overrides the sqlite test connection and points the suite '
.'at your real database — a parallel run would drop every table in it. Run: php artisan config:clear');

pest()->extend(TestCase::class)
    ->use(LazilyRefreshDatabase::class)
    ->beforeEach(function (): void {
        Str::createRandomStringsNormally();
        Str::createUuidsNormally();
        Http::preventStrayRequests();
        Process::preventStrayProcesses();
        Validator::fakeDnsLookups();
        Sleep::fake();
        $this->app->instance(FakeStripe::class, FakeStripe::install());

        config([
            'media.cache_path' => storage_path('framework/images/test-'.(ParallelTesting::token() ?: 'single')),
            'wireup.build_path' => storage_path('framework/testing/build-'.(ParallelTesting::token() ?: 'single')),
            'wireup.updates_path' => storage_path('framework/testing/updates-'.(ParallelTesting::token() ?: 'single')),
            'wireup.font_path' => storage_path('framework/testing/fonts-'.(ParallelTesting::token() ?: 'single')),
        ]);

        $this->freezeTime();
    })
    ->in('Browser', 'Console', 'Feature', 'Unit');

pest()->beforeEach(function (): void {
    Playwright::setTimeout(ParallelTesting::token() ? 60_000 : 15_000);
})->in('Browser');

function publishSeededHome(): Page
{
    return tap(Page::query()->whereRelation('slugs', 'slug', 'home')->firstOrFail())
        ->update(['status' => ContentStatus::PUBLISHED, 'published_at' => now()->subDay()]);
}

function stripe(): FakeStripe
{
    return resolve(FakeStripe::class);
}

/**
 * @param  array<string, mixed>  $object
 */
function stripeWebhook(string $type, array $object, ?string $secret = null): TestResponse
{
    $payload = (string) json_encode(['id' => 'evt_'.Str::random(14), 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]]);
    $timestamp = time();
    $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret ?? config()->string('cashier.webhook.secret'));

    return test()->call('POST', route('cashier.webhook'), server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
    ], content: $payload);
}

function connectStripe(): void
{
    config(['cashier.key' => 'pk_test_1', 'cashier.secret' => 'sk_test_1', 'cashier.webhook.secret' => 'whsec_1']);
}

/**
 * @param  array<string, mixed>  $data
 * @param  array<string, mixed>  $attributes
 */
function sellableRecord(array $data = ['current_price' => '19.99'], array $attributes = [], bool $sellable = true): Record
{
    $type = $sellable ? RecordType::factory()->sellable()->create() : RecordType::factory()->create();

    $record = Record::factory()->create([
        'record_type_id' => $type->id,
        'data' => $data,
        'status' => ContentStatus::PUBLISHED,
        'published_at' => now()->subDay(),
        ...$attributes,
    ]);

    $record->slugs()->create(['locale' => config()->string('app.default_locale', 'en'), 'slug' => 'item-'.$record->id, 'base_path' => $type->slug_prefix]);

    return $record;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function stripeSession(string $id, array $overrides = []): array
{
    return [
        'id' => $id,
        'object' => 'checkout.session',
        'status' => 'complete',
        'payment_status' => 'paid',
        'amount_subtotal' => 2000,
        'amount_total' => 2650,
        'total_details' => ['amount_shipping' => 500, 'amount_tax' => 150, 'amount_discount' => 0],
        'customer_details' => ['email' => 'buyer@example.com', 'name' => 'Sam Buyer'],
        'collected_information' => ['shipping_details' => ['name' => 'Sam Buyer', 'address' => ['line1' => '1 Main St', 'city' => 'Toronto', 'country' => 'CA']]],
        'shipping_cost' => ['shipping_rate' => ['id' => 'shr_1', 'object' => 'shipping_rate', 'display_name' => 'Standard delivery']],
        'payment_intent' => 'pi_123',
        ...$overrides,
    ];
}

expect()->extend('toBeOne', fn () => $this->toBe(1));

function assertScriptEventually(PendingAwaitablePage $browser, string $expression, mixed $expected, float $seconds = 15.0): void
{
    $deadline = microtime(true) + $seconds;

    while (microtime(true) < $deadline && $browser->script($expression) !== $expected) {
        $browser->wait(0.1);
    }

    $browser->assertScript($expression, $expected);
}

function something(): void
{
    //
}

function unreachableDatabase(): QueryException
{
    return new QueryException(
        'sqlite',
        'select 1',
        [],
        new SQLiteDatabaseDoesNotExistException('/missing/database.sqlite'),
    );
}

/**
 * @param  array<string, array<string, array<int, array<string, mixed>>>>  $menus  keyed by menu key => [locale => items]
 * @return array<int, array{key: string, name: string, builtin: bool, items: array<string, array<int, array<string, mixed>>>}>
 */
function menusPayload(array $menus): array
{
    $payload = [];

    foreach ($menus as $key => $items) {
        $payload[] = [
            'key' => $key,
            'name' => ucfirst($key),
            'builtin' => in_array($key, ['header', 'footer'], true),
            'items' => $items,
        ];
    }

    return $payload;
}

function toastSays(string $text): Closure
{
    return fn (string $event, array $payload): bool => ($payload['slots']['text'] ?? null) === $text;
}

/**
 * @return array<int, array<int, string|null>>
 */
function downloadedCsv(Testable $component): array
{
    $handle = fopen('php://temp', 'r+b');
    fwrite($handle, (string) base64_decode((string) data_get($component->effects, 'download.content'), true));
    rewind($handle);

    expect(fread($handle, 3))->toBe("\xEF\xBB\xBF");

    $rows = [];

    while (($row = fgetcsv($handle, escape: '')) !== false) {
        $rows[] = $row;
    }

    fclose($handle);

    return $rows;
}

/**
 * @return list<ActivityEvent>
 */
function loggedEvents(): array
{
    return Activity::query()->orderBy('id')->get()->map(fn (Activity $activity): ActivityEvent => $activity->event)->values()->all();
}

function reportErrorsTo(string $email = 'dev@example.com', string $slack = 'https://hooks.slack.com/services/T0/B0/dev'): void
{
    Settings::set(['error_report_email' => $email, 'error_report_slack_webhook_url' => $slack]);
}

function errorAtLine(int $line, string $message = 'Something broke'): RuntimeException
{
    $exception = new RuntimeException($message);
    new ReflectionProperty(Exception::class, 'line')->setValue($exception, $line);

    return $exception;
}

function tinyJpeg(): string
{
    return base64_decode('/9j/4AAQSkZJRgABAQEAYABgAAD//gA+Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2NjIpLCBkZWZhdWx0IHF1YWxpdHkK/9sAQwAIBgYHBgUIBwcHCQkICgwUDQwLCwwZEhMPFB0aHx4dGhwcICQuJyAiLCMcHCg3KSwwMTQ0NB8nOT04MjwuMzQy/9sAQwEJCQkMCwwYDQ0YMiEcITIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIy/8AAEQgAAQABAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A+f6KKKAP/9k=', true);
}

function tinyMp4(): string
{
    return "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom".str_repeat("\x00", 64);
}

/**
 * @param  array<string, mixed>  $data
 */
function bookableService(array $data = []): Record
{
    $type = RecordType::query()->where('bookable', true)->first() ?? RecordType::factory()->bookable()->create();

    $record = Record::factory()->create([
        'record_type_id' => $type->id,
        'data' => ['heading' => ['en' => 'Coaching call'], 'duration_minutes' => 60, ...$data],
        'title' => 'Coaching call',
        'status' => ContentStatus::PUBLISHED,
        'published_at' => now()->subDay(),
    ]);

    $record->slugs()->create(['locale' => config()->string('app.default_locale', 'en'), 'slug' => 'service-'.$record->id, 'base_path' => $type->slug_prefix]);

    return $record;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function openBookingHours(array $overrides = []): void
{
    $day = [['start' => '09:00', 'end' => '17:00']];

    Settings::set([
        'booking_timezone' => 'UTC',
        'booking_hours' => [1 => $day, 2 => $day, 3 => $day, 4 => $day, 5 => $day, 6 => $day, 7 => $day],
        'booking_interval' => 60,
        'booking_buffer' => 0,
        'booking_notice_hours' => 0,
        'booking_days_ahead' => 60,
        'booking_reminder_hours' => 24,
        ...$overrides,
    ]);
}
