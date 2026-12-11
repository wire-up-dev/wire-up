<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\VisitorCounter;
use App\Services\VisitorStats;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class VisitorStatsController
{
    public function __invoke(Request $request, VisitorStats $stats): Response
    {
        $path = $request->input('path');
        $events = $request->input('events');

        if (is_string($path) && is_array($events) && $this->sentByThisSite($request) && ! VisitorCounter::looksAutomated($request->userAgent())) {
            $stats->record($path, $this->events($events));
        }

        return response()->noContent();
    }

    private function sentByThisSite(Request $request): bool
    {
        $site = $request->header('Sec-Fetch-Site');

        if ($site !== null) {
            return $site === 'same-origin';
        }

        $origin = $request->header('Origin');

        return is_string($origin) && parse_url($origin, PHP_URL_HOST) === $request->getHost();
    }

    /**
     * @param  array<mixed>  $events
     * @return list<array{type: string, name: string}>
     */
    private function events(array $events): array
    {
        return collect($events)
            ->take(VisitorStats::MAX_EVENTS)
            ->filter(fn (mixed $event): bool => is_array($event) && is_string($event['type'] ?? null) && is_string($event['name'] ?? null))
            ->map(fn (array $event): array => ['type' => $event['type'], 'name' => $event['name']])
            ->values()
            ->all();
    }
}
