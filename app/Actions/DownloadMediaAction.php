<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Media;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

final class DownloadMediaAction
{
    /**
     * @param  Collection<int, Media>  $medias
     */
    public function handle(Collection $medias): StreamedResponse
    {
        if ($medias->count() === 1) {
            return $this->downloadSingle($medias->first());
        }

        return $this->downloadMultiple($medias);
    }

    private function downloadSingle(Media $media): StreamedResponse
    {
        return $media->disk()
            ->download(
                $media->source,
                $media->filename,
                ['Content-Type' => $media->mime_type]
            );
    }

    /**
     * @param  Collection<int, Media>  $medias
     */
    private function downloadMultiple(Collection $medias): StreamedResponse
    {
        $zipFileName = 'media-'.now()->format('Y-m-d-H-i-s').'.zip';

        return response()->streamDownload(function () use ($medias, $zipFileName): void {

            $tmpDir = storage_path('app/tmp');
            if (! is_dir($tmpDir)) {
                mkdir($tmpDir, 0755, true);
            }

            $zipFilePath = $tmpDir.'/'.$zipFileName;

            $zip = new ZipArchive();
            $zip->open($zipFilePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

            $usedNames = [];

            foreach ($medias as $media) {
                $stream = $media->disk()->readStream($media->source);
                if ($stream) {
                    $name = $this->uniqueName($media->filename, $usedNames);
                    $usedNames[mb_strtolower($name)] = true;
                    $zip->addFromString($name, stream_get_contents($stream));
                    fclose($stream);
                }
            }

            $zip->close();

            readfile($zipFilePath);
            File::delete($zipFilePath);
        }, $zipFileName, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.$zipFileName.'"',
        ]);
    }

    /**
     * @param  array<string, true>  $usedNames
     */
    private function uniqueName(string $filename, array $usedNames): string
    {
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $base = $extension === '' ? $filename : mb_substr($filename, 0, -(mb_strlen($extension) + 1));
        $name = $filename;
        $copy = 2;

        while (isset($usedNames[mb_strtolower($name)])) {
            $name = $extension === '' ? "{$base} ({$copy})" : "{$base} ({$copy}).{$extension}";
            $copy++;
        }

        return $name;
    }
}
