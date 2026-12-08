<?php

namespace Tests\Unit;

use App\Support\Sst;
use PHPUnit\Framework\TestCase;

class SstTest extends TestCase
{
    public function test_the_sst_inside_a_price_that_includes_it(): void
    {
        $this->assertSame('0.60', Sst::includedIn('10.60', '6.00'));
        $this->assertSame('0.28', Sst::includedIn('4.90', '6'));
        $this->assertSame('0.00', Sst::includedIn('0.00', '6'));
    }

    public function test_the_sst_added_to_a_price_that_does_not_include_it(): void
    {
        $this->assertSame('0.60', Sst::addedTo('10.00', '6'));
        $this->assertSame('0.80', Sst::addedTo('10.00', '8'));
        // Half a sen rounds up.
        $this->assertSame('0.27', Sst::addedTo('4.45', '6'));
    }
}
