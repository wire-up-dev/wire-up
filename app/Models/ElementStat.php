<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\ElementStatFactory;
use Illuminate\Database\Eloquent\Attributes\DateFormat;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property-read int $id
 * @property-read CarbonInterface $day
 * @property-read string $path
 * @property-read string $name
 * @property-read int $impressions
 * @property-read int $hovers
 * @property-read int $clicks
 */
#[DateFormat('Y-m-d')]
#[WithoutTimestamps]
final class ElementStat extends Model
{
    /** @use HasFactory<ElementStatFactory> */
    use HasFactory, MassPrunable;

    /**
     * @return array<string, string>
     */
    public function casts(): array
    {
        return [
            'id' => 'integer',
            'day' => 'date',
            'impressions' => 'integer',
            'hovers' => 'integer',
            'clicks' => 'integer',
        ];
    }

    /**
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::query()->where('day', '<', now()->utc()->subDays(PageView::DAYS_KEPT)->toDateString());
    }
}
