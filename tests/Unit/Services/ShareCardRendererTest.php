<?php

declare(strict_types=1);

use App\Services\ShareCardRenderer;

mutates(ShareCardRenderer::class);

function interBold(): string
{
    return resource_path('fonts/Inter-Bold.ttf');
}

it('wraps a title between words', function (): void {
    expect(new ShareCardRenderer()->wrap('How we price our consulting work', 84, interBold(), 1056))
        ->toBe(['How we price our', 'consulting work']);
});

it('breaks a word that is wider than the card by letters', function (): void {
    $word = 'Supercalifragilisticexpialidociousandthensomemoreletters';

    $lines = new ShareCardRenderer()->wrap('A '.$word, 84, interBold(), 1056);

    expect($lines[0])->toBe('A')
        ->and($lines)->toHaveCount(4)
        ->and(implode('', array_slice($lines, 1)))->toBe($word);
});

it('reads short and translucent theme colours', function (): void {
    $png = new ShareCardRenderer()->render([
        'title' => 'Colours',
        'titleSize' => 84,
        'brand' => 'Wire Up',
        'logo' => null,
        'background' => '#fff',
        'foreground' => '#000',
        'accent' => '#0000ff80',
    ], ['title' => interBold(), 'foot' => resource_path('fonts/Inter-SemiBold.ttf')]);

    $image = imagecreatefromstring($png);
    $pixel = fn (int $x, int $y): array => array_slice(imagecolorsforindex($image, (int) imagecolorat($image, $x, $y)), 0, 3);

    expect($pixel(10, 10))->toBe(['red' => 255, 'green' => 255, 'blue' => 255])
        ->and($pixel(120, 77))->toBe(['red' => 126, 'green' => 126, 'blue' => 255]);
});
