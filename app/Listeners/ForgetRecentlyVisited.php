<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Services\RecentlyVisited;
use Illuminate\Auth\Events\Logout;

final readonly class ForgetRecentlyVisited
{
    public function __construct(private RecentlyVisited $recentlyVisited) {}

    public function handle(Logout $event): void
    {
        $userId = $event->user->getAuthIdentifier();

        if (is_int($userId) || is_string($userId)) {
            $this->recentlyVisited->forget($userId);
        }
    }
}
