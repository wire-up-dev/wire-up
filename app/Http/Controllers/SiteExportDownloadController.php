<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\SiteExporter;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class SiteExportDownloadController
{
    public function __invoke(Request $request, SiteExporter $exporter): BinaryFileResponse
    {
        $withSecrets = $request->boolean('secrets') && (bool) $request->user()?->role?->bypass;
        $path = config()->string('wireup.transfer_path').'/export-'.Str::random(16).'.zip';

        $exporter->export($path, $withSecrets);

        return response()
            ->download($path, SiteExporter::bundleName(), ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend();
    }
}
