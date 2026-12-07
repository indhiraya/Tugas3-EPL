<?php

namespace Tests\Unit;

use App\Enums\OrderTotalRange;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderTotalRangeTest extends TestCase
{
    /**
     * @return array<string, array{float, OrderTotalRange}>
     */
    public static function boundaryProvider(): array
    {
        return [
            '99,999.99 is under 100k' => [99_999.99, OrderTotalRange::Under100k],
            '100,000 starts the 100k-500k bucket' => [100_000.0, OrderTotalRange::Between100kAnd500k],
            '499,999.99 is still in the 100k-500k bucket' => [499_999.99, OrderTotalRange::Between100kAnd500k],
            '500,000 starts the 500k-1m bucket' => [500_000.0, OrderTotalRange::Between500kAnd1m],
            '999,999.99 is still in the 500k-1m bucket' => [999_999.99, OrderTotalRange::Between500kAnd1m],
            '1,000,000 starts the over-1m bucket' => [1_000_000.0, OrderTotalRange::Over1m],
        ];
    }

    #[DataProvider('boundaryProvider')]
    public function test_from_amount_resolves_the_correct_range(float $amount, OrderTotalRange $expected): void
    {
        $this->assertSame($expected, OrderTotalRange::fromAmount($amount));
    }

    public function test_bounds_round_trip_into_from_amount(): void
    {
        foreach (OrderTotalRange::ordered() as $range) {
            if ($range->lowerBound() !== null) {
                $this->assertSame($range, OrderTotalRange::fromAmount($range->lowerBound()));
            }

            if ($range->upperBound() !== null) {
                $this->assertNotSame($range, OrderTotalRange::fromAmount($range->upperBound()));
            }
        }
    }
}
