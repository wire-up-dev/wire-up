<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Booking;
use App\Models\ElementStat;
use App\Models\Order;
use App\Models\PageView;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

function analyticsServiceAccountKey(): string
{
    static $key = null;

    if ($key === null) {
        $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        assert($resource !== false);
        openssl_pkey_export($resource, $key);
    }

    return $key;
}

function configureAnalyticsReports(): void
{
    config()->set('services.google_analytics.property_id', '123456789');
    config()->set('services.google_analytics.credentials', json_encode([
        'client_email' => 'reports@example.iam.gserviceaccount.com',
        'private_key' => analyticsServiceAccountKey(),
    ]));
}

/**
 * @param  array<int, string>  $dimensions
 * @param  array<int, int>  $metrics
 * @return array<string, mixed>
 */
function analyticsReportRow(array $dimensions, array $metrics): array
{
    return [
        'dimensionValues' => array_map(fn (string $value): array => ['value' => $value], $dimensions),
        'metricValues' => array_map(fn (int $value): array => ['value' => (string) $value], $metrics),
    ];
}

function googleReport(): string
{
    $component = Livewire::test('pages::admin.analytics')->update(calls: [[
        'method' => '__lazyLoadIsland',
        'params' => [],
        'path' => '',
        'metadata' => ['island' => ['name' => 'google', 'mode' => 'morph']],
    ]]);

    return implode('', $component->effects['islandFragments'] ?? []);
}

it('shows the built-in visitor stats when google analytics is not connected', function (): void {
    PageView::factory()->create(['path' => '/pricing', 'views' => 7]);
    ElementStat::factory()->create(['path' => '/pricing', 'name' => 'book-a-call', 'impressions' => 4, 'clicks' => 1]);
    ElementStat::factory()->create(['path' => '/', 'name' => 'never_seen', 'impressions' => 0, 'clicks' => 0]);

    $this->actingAsAdmin()
        ->get(route('admin.analytics'))
        ->assertOk()
        ->assertSee('data-page-views', false)
        ->assertSee('/pricing')
        ->assertSeeInOrder(['Book a call', '25%', 'Never seen', '—'])
        ->assertSee(__('Get more detail from Google Analytics'))
        ->assertDontSee('data-google-loading', false);
});

it('keeps the date range in the address', function (): void {
    $this->travelTo(now()->setDate(2026, 12, 14));
    PageView::factory()->create(['day' => '2026-11-05', 'path' => '/in-range', 'views' => 3]);
    PageView::factory()->create(['day' => '2026-12-01', 'path' => '/out-of-range', 'views' => 9]);

    $this->actingAsAdmin();

    $component = Livewire::withQueryParams(['start' => '2026-11-01', 'end' => '2026-11-15'])
        ->test('pages::admin.analytics')
        ->assertSee('/in-range')
        ->assertDontSee('/out-of-range');

    expect($component->get('datesFilter')->start()->format('Y-m-d'))->toBe('2026-11-01')
        ->and($component->get('datesFilter')->end()->format('Y-m-d'))->toBe('2026-11-15');

    $component->set('datesFilter', ['start' => '2026-12-01', 'end' => '2026-12-10'])
        ->assertSet('start', '2026-12-01')
        ->assertSet('end', '2026-12-10');
});

it('falls back to the last 30 days when the address has a range it cannot use', function (array $query): void {
    $this->travelTo(now()->setDate(2026, 12, 14));
    $this->actingAsAdmin();

    $range = Livewire::withQueryParams($query)->test('pages::admin.analytics')->get('datesFilter');

    expect($range->start()->format('Y-m-d'))->toBe('2026-11-14')
        ->and($range->end()->format('Y-m-d'))->toBe('2026-12-14');
})->with([
    'not a date' => [['start' => 'yesterday', 'end' => '2026-12-01']],
    'backwards' => [['start' => '2026-12-10', 'end' => '2026-12-01']],
    'in the future' => [['start' => '2026-12-01', 'end' => '2027-01-01']],
    'impossible day' => [['start' => '2026-02-30', 'end' => '2026-03-01']],
]);

it('offers to connect google only to people who can change settings', function (): void {
    $this->actingAs(User::factory()->editor()->create(['active' => true]))
        ->get(route('admin.analytics'))
        ->assertOk()
        ->assertSee(__('No page views in this period.'))
        ->assertSee(__('No button clicks in this period.'))
        ->assertDontSee(__('Get more detail from Google Analytics'));
});

it('shows bookings, revenue and new members for the period to people who may see them', function (): void {
    Booking::factory()->create(['service_name' => 'Coaching session']);
    Booking::factory()->create(['service_name' => 'Coaching session']);
    Booking::factory()->cancelled()->create(['service_name' => 'Intro call']);
    Booking::factory()->create(['service_name' => 'Old session', 'created_at' => now()->subDays(60)]);
    Order::factory()->create(['status' => OrderStatus::PAID, 'currency' => 'USD', 'total_amount' => 4500, 'refunded_amount' => 500, 'paid_at' => now()]);
    Order::factory()->create(['status' => OrderStatus::PENDING, 'currency' => 'USD', 'total_amount' => 9900]);
    User::factory()->member()->count(2)->create();

    $this->actingAsAdmin()
        ->get(route('admin.analytics'))
        ->assertOk()
        ->assertSee('data-site-activity', false)
        ->assertSeeInOrder(['data-site-activity', __('Bookings'), '1 cancelled', '$40.00', __('Revenue'), '1 order', '2', __('New members')])
        ->assertSeeInOrder([__('Bookings by service'), 'Coaching session', '2', 'Intro call', '1'])
        ->assertDontSee('Old session');

    $this->actingAs(User::factory()->role(Role::factory()->create(['abilities' => ['pages.view'], 'bypass' => false]))->create(['active' => true]))
        ->get(route('admin.analytics'))
        ->assertOk()
        ->assertDontSee('data-site-activity', false);
});

it('leaves out site activity sections that have no data yet', function (): void {
    $this->actingAsAdmin()
        ->get(route('admin.analytics'))
        ->assertOk()
        ->assertDontSee('data-site-activity', false);
});

it('redirects guests to the login screen', function (): void {
    $this->fromRoute('home')
        ->get(route('admin.analytics'))
        ->assertRedirectToRoute('login');
});

it('redirects authenticated non-admin users away', function (): void {
    $nonAdmin = User::factory()->create(['active' => true, 'role' => 'member']);

    $this->actingAs($nonAdmin)
        ->fromRoute('home')
        ->get(route('admin.analytics'))
        ->assertRedirectToRoute('home');
});

it('renders the report widgets from the google analytics data', function (): void {
    configureAnalyticsReports();

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token']),
        'analyticsdata.googleapis.com/*' => Http::sequence()
            ->push(['rows' => [analyticsReportRow([], [321, 45, 654, 987])]])
            ->push(['rows' => [analyticsReportRow([now()->format('Ymd')], [12])]])
            ->push(['rows' => [analyticsReportRow(['Netherlands'], [42]), analyticsReportRow(['Romania'], [17])]])
            ->push(['rows' => [analyticsReportRow(['/pricing', 'Pricing'], [30])]]),
    ]);

    $this->actingAsAdmin()
        ->get(route('admin.analytics'))
        ->assertOk()
        ->assertSee('data-google-loading', false)
        ->assertDontSee('data-page-views', false)
        ->assertDontSee(__('Get more detail from Google Analytics'));

    expect(googleReport())->toContain('321', '45', '654', '987', 'Netherlands', 'Romania', 'Pricing', '/pricing');
});

it('shows a friendly warning when google analytics does not respond', function (): void {
    configureAnalyticsReports();

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_grant'], 401),
        'analyticsdata.googleapis.com/*' => Http::response(['error' => 'forbidden'], 403),
    ]);

    $this->actingAsAdmin();

    expect(googleReport())->toContain(__('Analytics unavailable'), __('Open integrations'), route('admin.settings-integrations'));
});

it('only links to integrations from the warning for people who can open settings', function (): void {
    configureAnalyticsReports();

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_grant'], 401),
        'analyticsdata.googleapis.com/*' => Http::response(['error' => 'forbidden'], 403),
    ]);

    $this->actingAs(User::factory()->editor()->create(['active' => true]));

    expect(googleReport())->toContain(__('Analytics unavailable'))
        ->not->toContain(__('Open integrations'));
});

it('shows the empty state when the period has no data', function (): void {
    configureAnalyticsReports();

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token']),
        'analyticsdata.googleapis.com/*' => Http::response(['rows' => []]),
    ]);

    $this->actingAsAdmin();

    expect(googleReport())->toContain(__('No data for this period.'));
});

it('re-queries the reports when the date range changes', function (): void {
    configureAnalyticsReports();

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token']),
        'analyticsdata.googleapis.com/*' => Http::response(['rows' => []]),
    ]);

    $this->actingAsAdmin();

    Livewire::test('pages::admin.analytics')
        ->set('datesFilter.start', '2026-01-01')
        ->set('datesFilter.end', '2026-01-05');

    Http::assertSent(fn ($request): bool => str_contains((string) $request->url(), 'analyticsdata.googleapis.com')
        && $request['dateRanges'] === [['startDate' => '2026-01-01', 'endDate' => '2026-01-05']]);
});

it('links to analytics from the sidebar with or without google', function (): void {
    $this->actingAsAdmin()
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee('admin/analytics', false);
});
