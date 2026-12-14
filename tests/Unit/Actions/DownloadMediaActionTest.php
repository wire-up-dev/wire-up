<?php

declare(strict_types=1);

use App\Actions\DownloadMediaAction;
use App\Models\Media;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

it('downloads a single media file via handle', function (): void {
    Storage::fake(config('filesystems.media'));

    $media = Media::factory()->create(['source' => 'media/test.pdf']);

    Storage::disk(config('filesystems.media'))->put('media/test.pdf', 'test content');

    $action = new DownloadMediaAction();
    $response = $action->handle(collect([$media]));

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('content-disposition'))->toContain('attachment')
        ->and($response->headers->get('content-disposition'))->toContain($media->filename);
});

it('creates and downloads multiple media files as zip archive', function (): void {
    Storage::fake(config('filesystems.media'));

    $medias = Media::factory(3)->create();

    foreach ($medias as $media) {
        Storage::disk(config('filesystems.media'))->put($media->source, 'test content '.$media->id);
    }

    $action = new DownloadMediaAction();
    $response = $action->handle($medias);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('content-type'))->toBe('application/zip')
        ->and($response->headers->get('content-disposition'))->toContain('.zip');

    ob_start();
    try {
        $response->sendContent();
        $zipContent = ob_get_clean();

        expect(mb_strlen($zipContent))->toBeGreaterThan(0);
    } catch (Throwable $e) {
        ob_end_clean();
        throw $e;
    }
});

it('numbers files with the same name inside the zip archive', function (): void {
    Storage::fake(config('filesystems.media'));

    $medias = collect(['photo.jpg', 'photo.jpg', 'Photo.jpg', 'notes', 'notes'])
        ->map(function (string $filename, int $index): Media {
            $media = Media::factory()->create(['filename' => $filename, 'source' => "media/file-{$index}"]);
            Storage::disk(config('filesystems.media'))->put($media->source, 'content '.$index);

            return $media;
        });

    ob_start();
    new DownloadMediaAction()->handle($medias)->sendContent();
    $archive = storage_path('framework/testing/download-'.uniqid().'.zip');
    File::ensureDirectoryExists(dirname($archive));
    File::put($archive, (string) ob_get_clean());

    $zip = new ZipArchive();
    $zip->open($archive);
    $names = array_map(fn (int $index): string => (string) $zip->getNameIndex($index), range(0, $zip->numFiles - 1));
    $zip->close();
    File::delete($archive);

    expect($names)->toBe(['photo.jpg', 'photo (2).jpg', 'Photo (3).jpg', 'notes', 'notes (2)']);
});

it('creates tmp directory if it does not exist', function (): void {
    Storage::fake(config('filesystems.media'));

    $tmpDir = storage_path('app/tmp');
    if (is_dir($tmpDir)) {
        array_map(File::delete(...), glob("$tmpDir/*.*"));
        rmdir($tmpDir);
    }

    expect($tmpDir)->not->toBeDirectory();

    $medias = Media::factory(2)->create();
    foreach ($medias as $media) {
        Storage::disk(config('filesystems.media'))->put($media->source, 'test content');
    }

    $action = new DownloadMediaAction();
    $response = $action->handle($medias);

    ob_start();
    try {
        $response->sendContent();
        ob_get_clean();

        expect($tmpDir)->toBeDirectory();
    } catch (Throwable $e) {
        ob_end_clean();
        throw $e;
    }
});
