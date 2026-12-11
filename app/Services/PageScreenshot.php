<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class PageScreenshot
{
    public const int BROWSER_MISSING = 1;

    private const array VIEWPORTS = [
        'desktop' => '1280,900',
        'tablet' => '834,1112',
        'mobile' => '390,844',
    ];

    public function capture(string $url, string $viewport = 'desktop', bool $fullPage = false): string
    {
        $directory = storage_path('framework/screenshots');
        File::ensureDirectoryExists($directory);

        $file = $directory.'/'.Str::uuid()->toString().'.png';

        $command = [
            base_path('node_modules/.bin/playwright'), 'screenshot',
            '--browser=chromium',
            '--viewport-size='.$this->viewportSize($viewport),
            '--wait-for-timeout=1500',
        ];

        if ($fullPage) {
            $command[] = '--full-page';
        }

        $result = Process::path(base_path())->timeout(90)->run([...$command, $url, $file]);

        if (! $result->successful()) {
            File::delete($file);

            throw $this->failure(mb_trim($result->output()."\n".$result->errorOutput()));
        }

        throw_unless(is_file($file), RuntimeException::class, 'The browser ran but produced no image. Check that the URL is reachable from the server.');

        $png = (string) file_get_contents($file);

        File::delete($file);

        return $png;
    }

    private function viewportSize(string $viewport): string
    {
        if (preg_match('/^\d{2,5},\d{2,5}$/', $viewport) === 1) {
            return $viewport;
        }

        return self::VIEWPORTS[$viewport] ?? self::VIEWPORTS['desktop'];
    }

    private function failure(string $output): RuntimeException
    {
        if (str_contains($output, 'Executable doesn\'t exist') || str_contains($output, 'playwright install')) {
            return new RuntimeException('The headless browser is not installed on this server. Run "bunx playwright install chromium" once, then try again.', self::BROWSER_MISSING);
        }

        if (str_contains($output, 'not found') || str_contains($output, 'ENOENT')) {
            return new RuntimeException('Playwright is not available on this server. Run "bun install" and "bunx playwright install chromium", then try again.', self::BROWSER_MISSING);
        }

        return new RuntimeException('The screenshot failed: '.Str::limit($output, 300));
    }
}
