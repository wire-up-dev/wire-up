<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\OrderStatus;
use App\Models\Booking;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;

final readonly class SiteActivity
{
    private const int LIST_SIZE = 8;

    public function __construct(private ShopService $shop) {}

    /**
     * @return array{
     *     bookings?: array{total: int, cancelled: int, series: list<array{date: string, value: int|float}>, byService: list<array{name: string, count: int}>},
     *     orders?: array{total: int, revenue: string, series: list<array{date: string, value: int|float}>},
     *     members?: array{total: int, series: list<array{date: string, value: int|float}>},
     * }
     */
    public function report(User $viewer, CarbonInterface $start, CarbonInterface $end): array
    {
        $from = $start->copy()->startOfDay();
        $until = $end->copy()->endOfDay();
        $sections = [];

        if ($viewer->can('bookings.view') && Booking::hasAny()) {
            $sections['bookings'] = $this->bookings($from, $until);
        }

        if ($viewer->can('orders.view') && Order::hasAny()) {
            $sections['orders'] = $this->orders($from, $until);
        }

        $members = User::query()->whereRelation('role', 'key', 'member');

        if ($viewer->can('users.view') && $members->clone()->exists()) {
            $joined = $members->whereBetween('created_at', [$from, $until])->pluck('created_at');

            $sections['members'] = [
                'total' => $joined->count(),
                'series' => $this->series($from, $until, $joined->map(fn (CarbonInterface $at): array => [$at, 1])),
            ];
        }

        return $sections;
    }

    /**
     * @return array{total: int, cancelled: int, series: list<array{date: string, value: int|float}>, byService: list<array{name: string, count: int}>}
     */
    private function bookings(CarbonInterface $from, CarbonInterface $until): array
    {
        $rows = Booking::query()
            ->whereBetween('created_at', [$from, $until])
            ->whereNotNull('name')
            ->whereIn('status', [BookingStatus::CONFIRMED, BookingStatus::CANCELLED])
            ->get(['created_at', 'status', 'service_name']);

        return [
            'total' => $rows->count(),
            'cancelled' => $rows->where('status', BookingStatus::CANCELLED)->count(),
            'series' => $this->series($from, $until, $rows->map(fn (Booking $booking): array => [$booking->created_at, 1])),
            'byService' => $rows->countBy('service_name')
                ->map(fn (int $count, string $name): array => ['name' => $name, 'count' => $count])
                ->sortBy([['count', 'desc'], ['name', 'asc']])
                ->take(self::LIST_SIZE)
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array{total: int, revenue: string, series: list<array{date: string, value: int|float}>}
     */
    private function orders(CarbonInterface $from, CarbonInterface $until): array
    {
        $currency = SettingsService::current()->currency();
        $unit = 10 ** config()->integer('currencies.'.$currency.'.decimals', 2);

        $rows = Order::query()
            ->whereIn('status', [OrderStatus::PAID, OrderStatus::FULFILLED, OrderStatus::REFUNDED])
            ->where('currency', $currency)
            ->whereBetween('paid_at', [$from, $until])
            ->get(['paid_at', 'total_amount', 'refunded_amount']);

        return [
            'total' => $rows->count(),
            'revenue' => $this->shop->formatMinor((int) $rows->sum(fn (Order $order): int => $order->total_amount - $order->refunded_amount), $currency),
            'series' => $this->series($from, $until, $rows->map(fn (Order $order): array => [$order->paid_at, ($order->total_amount - $order->refunded_amount) / $unit])),
        ];
    }

    /**
     * @param  Collection<int, array{0: CarbonInterface|null, 1: int|float}>  $moments
     * @return list<array{date: string, value: int|float}>
     */
    private function series(CarbonInterface $from, CarbonInterface $until, Collection $moments): array
    {
        $totals = $moments->groupBy(fn (array $moment): string => (string) $moment[0]?->toDateString())
            ->map(fn (Collection $group): int|float => $group->sum(fn (array $moment): int|float => $moment[1]));

        return array_map(
            fn (CarbonInterface $day): array => ['date' => $day->toDateString(), 'value' => $totals->get($day->toDateString(), 0)],
            CarbonPeriod::create($from->toDateString(), $until->toDateString())->toArray(),
        );
    }
}
