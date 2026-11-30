<?php

namespace Tests\Unit;

use App\Support\Money;
use PHPUnit\Framework\TestCase;

final class MoneyDisplayTest extends TestCase
{
    public function test_compact_counts_keep_significant_zeros(): void
    {
        foreach ([
            0 => '0', 999 => '999', 1000 => '1K', 1500 => '1.5K', 12400 => '12.4K', 100000 => '100K',
            120000 => '120K', 668400 => '668K', 1000000 => '1M', 2050000 => '2.1M', 100000000 => '100M',
            1000000000 => '1B', -100000 => '-100K',
        ] as $value => $expected) {
            $this->assertSame($expected, Money::compactCount($value), (string) $value);
        }
    }

    public function test_display_uses_a_dollar_sign_only_for_us_dollars(): void
    {
        $this->assertSame('$1,284.50', Money::display(128450));
        $this->assertSame('-$0.05', Money::display(-5));
        $this->assertSame('EUR 12.00', Money::display(1200, 'eur'));
    }
}
