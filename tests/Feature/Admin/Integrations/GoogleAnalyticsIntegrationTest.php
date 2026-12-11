<?php

declare(strict_types=1);

use App\Models\Settings;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('hydrates the saved measurement and property ids on mount', function (): void {
    Settings::set([
        'google_analytics_id' => 'G-SAVED01',
        'google_analytics_property_id' => '987654321',
    ]);

    $this->actingAsAdmin();

    Livewire::test('admin.integrations.google-analytics')
        ->assertSet('form.google_analytics_id', 'G-SAVED01')
        ->assertSet('form.google_analytics_property_id', '987654321');
});

it('drops the saved analytics key file when the property id is cleared', function (): void {
    Settings::set(['google_analytics_id' => 'G-SAVED01', 'google_analytics_property_id' => '987654321', 'google_analytics_credentials' => '{"client_email":"a@b.c","private_key":"k"}']);

    $this->actingAsAdmin();

    Livewire::test('admin.integrations.google-analytics')
        ->set('form.google_analytics_property_id', '')
        ->call('connect')
        ->assertHasNoErrors();

    expect(Settings::get('google_analytics_credentials'))->toBe('');
});

it('connects google analytics by persisting the measurement id', function (): void {
    $this->actingAsAdmin();

    Livewire::test('admin.integrations.google-analytics')
        ->set('form.google_analytics_id', 'G-NEW0001')
        ->call('connect')
        ->assertHasNoErrors();

    expect(Settings::get('google_analytics_id'))->toBe('G-NEW0001')
        ->and(Settings::get('google_analytics_property_id'))->toBe('')
        ->and(Settings::get('google_analytics_credentials'))->toBe('');
});

it('connects google analytics reports by persisting the property id and credentials', function (): void {
    $this->actingAsAdmin();

    $credentials = '{"client_email":"reports@example.com","private_key":"a-key"}';

    Livewire::test('admin.integrations.google-analytics')
        ->set('form.google_analytics_id', 'G-NEW0001')
        ->set('form.google_analytics_property_id', '123456789')
        ->set('form.google_analytics_credentials', $credentials)
        ->call('connect')
        ->assertHasNoErrors()
        ->assertDispatched('integrations-updated');

    expect(Settings::get('google_analytics_id'))->toBe('G-NEW0001')
        ->and(Settings::get('google_analytics_property_id'))->toBe('123456789')
        ->and(Settings::get('google_analytics_credentials'))->toBe($credentials);
});

it('requires the analytics reports fields together', function (string $field, string $value, string $missing): void {
    $this->actingAsAdmin();

    Livewire::test('admin.integrations.google-analytics')
        ->set('form.google_analytics_id', 'G-NEW0001')
        ->set($field, $value)
        ->call('connect')
        ->assertHasErrors([$missing => 'required_with']);
})->with([
    'property id without credentials' => ['form.google_analytics_property_id', '123456789', 'form.google_analytics_credentials'],
    'credentials without property id' => ['form.google_analytics_credentials', '{"client_email":"a@b.c","private_key":"k"}', 'form.google_analytics_property_id'],
]);

it('rejects a non-numeric property id', function (): void {
    $this->actingAsAdmin();

    Livewire::test('admin.integrations.google-analytics')
        ->set('form.google_analytics_id', 'G-NEW0001')
        ->set('form.google_analytics_property_id', 'G-NEW0001')
        ->set('form.google_analytics_credentials', '{"client_email":"a@b.c","private_key":"k"}')
        ->call('connect')
        ->assertHasErrors(['form.google_analytics_property_id'])
        ->assertSee('Enter the numeric GA4 property ID, like 123456789.');
});

it('rejects credentials that are not a valid service account key', function (string $credentials): void {
    $this->actingAsAdmin();

    Livewire::test('admin.integrations.google-analytics')
        ->set('form.google_analytics_id', 'G-NEW0001')
        ->set('form.google_analytics_property_id', '123456789')
        ->set('form.google_analytics_credentials', $credentials)
        ->call('connect')
        ->assertHasErrors(['form.google_analytics_credentials'])
        ->assertSee('Paste the full service account JSON key file.');
})->with([
    'not json' => ['not-json'],
    'missing client email' => ['{"private_key":"k"}'],
    'missing private key' => ['{"client_email":"a@b.c"}'],
    'empty client email' => ['{"client_email":"","private_key":"k"}'],
]);

it('validates the google analytics id format', function (): void {
    $this->actingAsAdmin();

    Livewire::test('admin.integrations.google-analytics')
        ->set('form.google_analytics_id', 'UA-12345')
        ->call('connect')
        ->assertHasErrors(['form.google_analytics_id'])
        ->assertSee('Enter a valid Google Analytics measurement ID, like G-XXXXXXXXXX.');
});

function analyticsServiceAccount(): string
{
    static $json = null;

    if ($json === null) {
        $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        assert($resource !== false);
        openssl_pkey_export($resource, $key);
        $json = (string) json_encode(['client_email' => 'reports@example.iam.gserviceaccount.com', 'private_key' => $key]);
    }

    return $json;
}

it('tests the typed analytics key with a small report without saving it', function (): void {
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token']),
        'analyticsdata.googleapis.com/*' => Http::response(['rows' => [['metricValues' => [['value' => '4']]]]]),
    ]);

    $this->actingAsAdmin();

    Livewire::test('admin.integrations.google-analytics')
        ->set('form.google_analytics_id', 'G-NEW0001')
        ->set('form.google_analytics_property_id', '123456789')
        ->set('form.google_analytics_credentials', analyticsServiceAccount())
        ->call('test')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', toastSays('Google Analytics answered for property 123456789.'));

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/v1beta/properties/123456789:runReport')
        && $request['dateRanges'] === [['startDate' => today()->toDateString(), 'endDate' => today()->toDateString()]]);

    expect(Settings::get('google_analytics_property_id'))->toBeNull();
});

it('tests the saved analytics key when the field is left blank', function (): void {
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token']),
        'analyticsdata.googleapis.com/*' => Http::response([]),
    ]);
    Settings::set(['google_analytics_id' => 'G-SAVED01', 'google_analytics_property_id' => '987654321', 'google_analytics_credentials' => analyticsServiceAccount()]);

    $this->actingAsAdmin();

    Livewire::test('admin.integrations.google-analytics')
        ->call('test')
        ->assertDispatched('toast-show', toastSays('Google Analytics answered for property 987654321.'));
});

it('shows why google refused the analytics test', function (array $body, string $reason): void {
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token']),
        'analyticsdata.googleapis.com/*' => Http::response($body, 403),
    ]);

    $this->actingAsAdmin();

    Livewire::test('admin.integrations.google-analytics')
        ->set('form.google_analytics_id', 'G-NEW0001')
        ->set('form.google_analytics_property_id', '123456789')
        ->set('form.google_analytics_credentials', analyticsServiceAccount())
        ->call('test')
        ->assertDispatched('toast-show', toastSays('Google Analytics refused the test: '.$reason));
})->with([
    'data api error' => [['error' => ['code' => 403, 'message' => 'User does not have sufficient permissions for this property.']], 'User does not have sufficient permissions for this property.'],
    'token error' => [['error' => 'invalid_grant', 'error_description' => 'Invalid JWT Signature.'], 'Invalid JWT Signature.'],
    'bare error code' => [['error' => 'access_denied'], 'access_denied'],
]);

it('reports a broken analytics key without calling google', function (): void {
    Http::fake();

    $this->actingAsAdmin();

    Livewire::test('admin.integrations.google-analytics')
        ->set('form.google_analytics_id', 'G-NEW0001')
        ->set('form.google_analytics_property_id', '123456789')
        ->set('form.google_analytics_credentials', '{"client_email":"a@b.c","private_key":"not a key"}')
        ->call('test')
        ->assertDispatched('toast-show', toastSays('Google Analytics refused the test: The Google Analytics service account private key is invalid.'));

    Http::assertNothingSent();
});

it('asks for the property id before testing analytics reports', function (): void {
    Http::fake();

    $this->actingAsAdmin();

    Livewire::test('admin.integrations.google-analytics')
        ->set('form.google_analytics_id', 'G-NEW0001')
        ->call('test')
        ->assertHasErrors(['form.google_analytics_property_id']);

    Http::assertNothingSent();
});

it('lets only settings editors test analytics', function (): void {
    $this->actingAs(User::factory()->editor()->create(['active' => true]));

    Livewire::test('admin.integrations.google-analytics')
        ->set('form.google_analytics_id', 'G-NEW0001')
        ->call('test')
        ->assertForbidden();
});
