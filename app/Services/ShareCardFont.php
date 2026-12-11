<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final readonly class ShareCardFont
{
    public const int TITLE = 700;

    public const int FOOT = 600;

    /**
     * @return array{title: string, foot: string}
     */
    public function local(): array
    {
        $family = $this->family();

        return [
            'title' => $this->pathFor($family, self::TITLE),
            'foot' => $this->pathFor($family, self::FOOT),
        ];
    }

    public function download(): void
    {
        $family = $this->family();

        if ($family === '') {
            return;
        }

        foreach ([self::TITLE, self::FOOT] as $weight) {
            $this->fetch($family, $weight);
        }
    }

    private function family(): string
    {
        return SettingsService::current()->fontFor('heading')['google'];
    }

    private function pathFor(string $family, int $weight): string
    {
        if ($family !== '' && is_file($cached = $this->cached($family, $weight))) {
            return $cached;
        }

        return resource_path('fonts/Inter-'.($weight === self::TITLE ? 'Bold' : 'SemiBold').'.ttf');
    }

    private function cached(string $family, int $weight): string
    {
        $name = Str::slug($family) ?: hash('xxh32', $family);

        return config()->string('wireup.font_path').'/'.$name.'-'.$weight.'.ttf';
    }

    private function fetch(string $family, int $weight): void
    {
        $target = $this->cached($family, $weight);
        $failure = 'share-card-font-failed:'.basename($target);

        if (is_file($target) || Cache::has($failure)) {
            return;
        }

        $font = $this->ttf($family.':wght@'.$weight) ?? $this->ttf($family);

        if ($font === null) {
            Cache::put($failure, true, now()->addDay());

            return;
        }

        File::ensureDirectoryExists(dirname($target));
        File::put($target.'.tmp', $font);
        File::move($target.'.tmp', $target);
    }

    private function ttf(string $family): ?string
    {
        try {
            $css = Http::withUserAgent('Wire Up')->timeout(10)->get('https://fonts.googleapis.com/css2', ['family' => $family]);

            if (! $css->successful() || preg_match('~url\((https://fonts\.gstatic\.com/[^)\s]+\.ttf)\)~', $css->body(), $match) !== 1) {
                return null;
            }

            $font = Http::timeout(20)->get($match[1]);
        } catch (ConnectionException) {
            return null;
        }

        $body = $font->body();

        return $font->successful() && Str::startsWith($body, ["\x00\x01\x00\x00", 'true', 'OTTO']) ? $body : null;
    }
}
