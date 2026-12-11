<?php

declare(strict_types=1);

namespace App\Services;

use GdImage;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use RuntimeException;

final readonly class ShareCardRenderer
{
    public const string VERSION = 'gd-1';

    public const int WIDTH = 1200;

    public const int HEIGHT = 630;

    private const int PADDING = 72;

    private const int ACCENT_WIDTH = 96;

    private const int ACCENT_HEIGHT = 10;

    private const int FOOT_SIZE = 28;

    /**
     * @param  array{title: string, titleSize: int, brand: string, logo: array{source: string, crop: array<string, int>|null}|null, background: string, foreground: string, accent: string, ...}  $card
     * @param  array{title: string, foot: string}  $fonts
     */
    public function render(array $card, array $fonts): string
    {
        $image = ImageManager::usingDriver(Driver::class)->createImage(self::WIDTH, self::HEIGHT);
        $canvas = $image->core()->native();

        throw_unless($canvas instanceof GdImage, RuntimeException::class, 'The share card needs the GD image driver.');

        imagealphablending($canvas, true);
        imagefilledrectangle($canvas, 0, 0, self::WIDTH - 1, self::HEIGHT - 1, $this->color($canvas, $card['background'], opaque: true));
        $this->accent($canvas, $this->color($canvas, $card['accent']));

        $logo = $this->logo($card['logo']);
        $footHeight = $logo instanceof ImageInterface ? $logo->height() : self::FOOT_SIZE * 1.2;

        $size = $card['titleSize'];
        $lineHeight = $size * 1.1;
        $lines = $this->wrap($card['title'], $size, $fonts['title'], self::WIDTH - self::PADDING * 2);
        $free = self::HEIGHT - self::PADDING * 2 - self::ACCENT_HEIGHT - $lineHeight * count($lines) - $footHeight;
        $top = self::PADDING + self::ACCENT_HEIGHT + max($free / 2, 0);
        $foreground = $this->color($canvas, $card['foreground']);

        foreach ($lines as $index => $line) {
            $this->text($canvas, $line, $size, $fonts['title'], $this->baseline($top + $lineHeight * $index, $lineHeight, $size), $foreground);
        }

        $footTop = self::HEIGHT - self::PADDING - $footHeight;

        if ($logo instanceof ImageInterface) {
            $image->insert($logo, self::PADDING, (int) round($footTop));
        } else {
            $this->text($canvas, $card['brand'], self::FOOT_SIZE, $fonts['foot'], $this->baseline($footTop, $footHeight, self::FOOT_SIZE), $this->color($canvas, $card['foreground'], opacity: 0.75));
        }

        return $image->encodeUsingMediaType('image/png')->toString();
    }

    /**
     * @return list<string>
     */
    public function wrap(string $title, int $size, string $font, int $maxWidth): array
    {
        $lines = [];
        $current = '';

        foreach (preg_split('/\s+/u', $title, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $candidate = $current === '' ? $word : $current.' '.$word;

            if ($this->width($candidate, $size, $font) <= $maxWidth) {
                $current = $candidate;

                continue;
            }

            if ($current !== '') {
                $lines[] = $current;
                $current = '';
            }

            foreach (mb_str_split($word) as $character) {
                if ($current !== '' && $this->width($current.$character, $size, $font) > $maxWidth) {
                    $lines[] = $current;
                    $current = $character;
                } else {
                    $current .= $character;
                }
            }
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines;
    }

    private function width(string $text, int $size, string $font): int
    {
        $box = imagettfbbox($this->points($size), 0, $font, $text);

        throw_if($box === false, RuntimeException::class, 'Could not measure the share card text.');

        return max($box[2], $box[4]) - min($box[0], $box[6]);
    }

    private function text(GdImage $canvas, string $text, int $size, string $font, float $baseline, int $color): void
    {
        imagettftext($canvas, $this->points($size), 0, self::PADDING, (int) round($baseline), $color, $font, $text);
    }

    private function accent(GdImage $canvas, int $color): void
    {
        $radius = intdiv(self::ACCENT_HEIGHT, 2);
        $middle = self::PADDING + $radius;

        imagefilledrectangle($canvas, self::PADDING + $radius, self::PADDING, self::PADDING + self::ACCENT_WIDTH - $radius, self::PADDING + self::ACCENT_HEIGHT - 1, $color);
        imagefilledellipse($canvas, self::PADDING + $radius, $middle, self::ACCENT_HEIGHT, self::ACCENT_HEIGHT, $color);
        imagefilledellipse($canvas, self::PADDING + self::ACCENT_WIDTH - $radius, $middle, self::ACCENT_HEIGHT, self::ACCENT_HEIGHT, $color);
    }

    /**
     * @param  array{source: string, crop: array<string, int>|null}|null  $logo
     */
    private function logo(?array $logo): ?ImageInterface
    {
        if ($logo === null) {
            return null;
        }

        $bytes = Storage::disk(config()->string('filesystems.media'))->get($logo['source']);

        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $image = ImageManager::usingDriver(Driver::class)->decodeBinary($bytes);
        $crop = $logo['crop'];

        if ($crop !== null && ($crop['crop_w'] ?? 0) > 0 && ($crop['crop_h'] ?? 0) > 0) {
            $image->crop($crop['crop_w'], $crop['crop_h'], $crop['crop_x'] ?? 0, $crop['crop_y'] ?? 0);
        }

        return $image->scaleDown(320, 56);
    }

    private function baseline(float $top, float $lineHeight, int $size): float
    {
        return $top + $lineHeight / 2 + $size * 0.35;
    }

    private function points(int $pixels): float
    {
        return $pixels * 0.75;
    }

    private function color(GdImage $canvas, string $hex, float $opacity = 1.0, bool $opaque = false): int
    {
        $hex = mb_ltrim($hex, '#');

        if (mb_strlen($hex) <= 4) {
            $hex = implode('', array_map(fn (string $digit): string => $digit.$digit, mb_str_split($hex)));
        }

        [$red, $green, $blue, $alpha] = array_map(hexdec(...), mb_str_split(mb_str_pad($hex, 8, 'f'), 2));
        $visibility = $opaque ? 1.0 : ($alpha / 255) * $opacity;

        return (int) imagecolorallocatealpha($canvas, (int) $red, (int) $green, (int) $blue, 127 - (int) round(127 * $visibility));
    }
}
