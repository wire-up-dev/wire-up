<?php

declare(strict_types=1);

use App\Models\User;

it('renders the dashboard islands without javascript errors', function (): void {
    $this->actingAsAdmin();

    $page = visit(route('admin.dashboard'));

    $page->assertNoJavascriptErrors()
        ->assertSee('Published items')
        ->assertSee('Content')
        ->assertSee('Recent activity')
        ->assertDontSee('New this period')
        ->assertMissing('[data-flux-date-picker]');
});

it('counts stat numbers up from zero, keeping their prefix, suffix and decimals', function (): void {
    $this->actingAsAdmin();

    $page = visit(route('admin.dashboard'));

    $page->assertSee('Published items')
        ->script("document.body.insertAdjacentHTML('beforeend', '<span id=\"count-probe\" x-data=\"countUp\">$1,234.50 total</span>'); void 0");

    $page->assertScript("document.getElementById('count-probe').textContent !== '$1,234.50 total'", true)
        ->wait(1)
        ->assertScript("document.getElementById('count-probe').textContent", '$1,234.50 total')
        ->assertNoJavaScriptErrors();
});

it('counts from the old number to the new one when a stat changes', function (): void {
    $this->actingAsAdmin();

    $page = visit(route('admin.dashboard'));

    $page->assertSee('Published items')
        ->script("document.body.insertAdjacentHTML('beforeend', '<span id=\"count-probe\" x-data=\"countUp\">100</span>'); void 0");

    $page->wait(1)->assertScript("document.getElementById('count-probe').textContent", '100');

    $page->script("window.countFrames = []; const probe = document.getElementById('count-probe'); new MutationObserver(() => window.countFrames.push(probe.textContent)).observe(probe, { childList: true, characterData: true, subtree: true }); probe.textContent = '200'; void 0");

    $page->wait(1)
        ->assertScript("document.getElementById('count-probe').textContent", '200')
        ->assertScript('window.countFrames.some((frame) => Number(frame) > 100 && Number(frame) < 200)', true)
        ->assertScript('window.countFrames.every((frame) => Number(frame) >= 100)', true)
        ->assertNoJavaScriptErrors();
});

it('shows stat numbers straight away when motion is reduced', function (): void {
    $this->actingAsAdmin();

    $page = visit(route('admin.dashboard'));

    $page->assertSee('Published items')
        ->script("window.matchMedia = (query) => ({ matches: query.includes('reduce') }); document.body.insertAdjacentHTML('beforeend', '<span id=\"count-probe\" x-data=\"countUp\">2.5 MB</span>'); void 0");

    $page->assertScript("document.getElementById('count-probe').textContent", '2.5 MB')
        ->assertNoJavaScriptErrors();
});

it('keeps dark mode colours steady while moving to another admin screen', function (): void {
    $this->actingAs(User::factory()->owner()->create(['active' => true, 'metadata' => ['appearance' => 'dark']]));

    $page = visit(route('admin.settings-general'));

    $page->script("window.colourTransitions = []; document.addEventListener('transitionrun', (event) => window.colourTransitions.push(event.propertyName), true); window.Livewire.navigate('/admin'); void 0");

    $page->assertSee('Unread messages')
        ->assertScript("document.documentElement.classList.contains('dark')", true)
        ->wait(0.5);

    $page->assertNoJavascriptErrors()
        ->assertScript("window.colourTransitions.filter((property) => property.includes('color')).join(', ')", '')
        ->assertScript("getComputedStyle(document.querySelector('[class~=\"transition\"]')).transitionProperty !== 'none'", true);
});
