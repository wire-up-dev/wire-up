<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\Settings;

function publishHomeCandidate(string $slug, array $attributes = []): Page
{
    $page = Page::factory()->create([
        'metadata' => ['published_locales' => ['en']],
        'status' => ContentStatus::PUBLISHED,
        'published_at' => now()->subDay(),
        ...$attributes,
    ]);
    $page->slugs()->create(['locale' => 'en', 'slug' => $slug]);

    return $page;
}

it('shows the built-in welcome screen at the site root until the Home page is published', function (): void {
    $this->get(route('home'))
        ->assertOk()
        ->assertSee('data-welcome', false)
        ->assertSee('Let’s get started')
        ->assertSee('href="'.route('admin.pages-index').'"', false)
        ->assertSee('https://wire-up.dev', false)
        ->assertSee('href="'.route('login').'"', false)
        ->assertSee('(PHP '.PHP_VERSION.')')
        ->assertDontSee('data-site-header', false);

    expect($this->get(route('home'))->headers->get('X-Page-Cache'))->toBe('miss');
});

it('offers the way into the admin on the welcome screen to someone signed in', function (): void {
    $this->actingAsAdmin()
        ->get(route('home'))
        ->assertOk()
        ->assertSee('Open the admin')
        ->assertSee('href="'.route('admin.dashboard').'"', false)
        ->assertDontSee('href="'.route('login').'"', false);
});

it('seeds the starter pages as drafts, with Home as the homepage', function (): void {
    $home = Page::query()->whereRelation('slugs', 'slug', 'home')->firstOrFail();

    expect(Page::query()->count())->toBe(3)
        ->and(Page::query()->published()->count())->toBe(0)
        ->and(Settings::get('home_page_id'))->toBe($home->id);

    $this->get(route('page', ['slug' => 'home']))->assertNotFound();
    $this->get(route('page', ['slug' => 'about']))->assertNotFound();
    $this->get(route('page', ['slug' => 'contact']))->assertNotFound();
    $this->get(route('page', ['slug' => 'welcome']))->assertNotFound();
});

it('serves the Home page at the site root once it is published', function (): void {
    publishSeededHome();

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('Welcome to our website!')
        ->assertDontSee('data-welcome', false);
});

it('renders the configured homepage at the site root', function (): void {
    $page = publishHomeCandidate('landing', ['title' => 'Landing Page', 'description' => 'Our landing.']);
    Settings::set(['home_page_id' => $page->id]);

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('Landing Page')
        ->assertSee('Our landing.');
});

it('shows the welcome screen when no homepage can be resolved', function (): void {
    Page::query()->delete();

    $this->get(route('home'))->assertOk()->assertSee('data-welcome', false);
});

it('redirects the homepage slug to the site root with a 301', function (): void {
    publishSeededHome();

    $response = $this->get(route('page', ['slug' => 'home']));

    $response->assertRedirect(route('home'));
    expect($response->getStatusCode())->toBe(301);
});

it('redirects the configured homepage slug, and leaves the old one reachable', function (): void {
    publishSeededHome();
    $page = publishHomeCandidate('landing', ['title' => 'Landing Page']);
    Settings::set(['home_page_id' => $page->id]);

    $this->get(route('page', ['slug' => 'landing']))
        ->assertStatus(301)
        ->assertRedirect(route('home'));

    $this->get(route('page', ['slug' => 'home']))->assertOk();
});

it('does not redirect a normal page', function (): void {
    publishHomeCandidate('company', ['title' => 'About Us']);

    $this->get(route('page', ['slug' => 'company']))
        ->assertOk()
        ->assertSee('About Us');
});
