<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Category;
use App\Models\Page;
use App\Models\Record;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

final class RecentlyVisited
{
    private const int KEEP = 6;

    public function remember(Page|Record|User|Category $model): void
    {
        $userId = (int) auth()->id();
        $visit = ['type' => $this->type($model), 'id' => (int) $model->getKey()];
        $others = array_filter($this->visits($userId), fn (array $stored): bool => $stored !== $visit);

        Cache::put($this->key($userId), array_slice([$visit, ...$others], 0, self::KEEP), now()->addDays(30));
    }

    public function forget(int|string $userId): void
    {
        Cache::forget($this->key($userId));
    }

    /**
     * @return list<Page|Record|User|Category>
     */
    public function models(int|string $userId): array
    {
        $visits = $this->visits($userId);
        $loaded = [];

        foreach (['page', 'record', 'user', 'category'] as $type) {
            $ids = array_column(array_filter($visits, fn (array $visit): bool => $visit['type'] === $type), 'id');

            if ($ids !== []) {
                $loaded[$type] = $this->load($type, $ids)->keyBy(fn (Page|Record|User|Category $model): int => (int) $model->getKey());
            }
        }

        $models = [];

        foreach ($visits as $visit) {
            $model = isset($loaded[$visit['type']]) ? $loaded[$visit['type']]->get($visit['id']) : null;

            if ($model !== null) {
                $models[] = $model;
            }
        }

        return $models;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Page>|Collection<int, Record>|Collection<int, User>|Collection<int, Category>
     */
    private function load(string $type, array $ids): Collection
    {
        return match ($type) {
            'page' => Page::query()->with('translations')->whereKey($ids)->get(),
            'record' => Record::query()->with(['translations', 'recordType'])->whereKey($ids)->get(),
            'user' => User::query()->whereKey($ids)->get(),
            default => Category::query()->with('translations')->whereKey($ids)->get(),
        };
    }

    private function type(Page|Record|User|Category $model): string
    {
        return match (true) {
            $model instanceof Page => 'page',
            $model instanceof Record => 'record',
            $model instanceof User => 'user',
            default => 'category',
        };
    }

    /**
     * @return list<array{type: string, id: int}>
     */
    private function visits(int|string $userId): array
    {
        /** @var list<array{type: string, id: int}> $visits */
        $visits = Cache::get($this->key($userId), []);

        return $visits;
    }

    private function key(int|string $userId): string
    {
        return 'admin-recent:'.$userId;
    }
}
