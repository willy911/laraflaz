<?php

namespace Tests\Unit;

use App\Support\ServiceAverage;
use PHPUnit\Framework\TestCase;

class ServiceAverageTest extends TestCase
{
    public function test_cache_wins_over_service_time_fallback(): void
    {
        $this->assertSame('10 menit', ServiceAverage::resolve('10 menit', 'New Service'));
        $this->assertSame('26 menit', ServiceAverage::resolve('26 menit', 'New Service'));
    }

    public function test_empty_cache_falls_back_to_service_time(): void
    {
        $this->assertSame('5 menit', ServiceAverage::resolve('', '5 menit'));
        $this->assertSame('5 menit', ServiceAverage::resolve(null, '5 menit'));
        $this->assertSame('5 menit', ServiceAverage::resolve('   ', '5 menit'));
    }

    public function test_null_or_non_scalar_inputs_return_empty_string(): void
    {
        $this->assertSame('', ServiceAverage::resolve(null, null));
        $this->assertSame('', ServiceAverage::resolve(['10 menit'], ['5 menit']));
    }

    public function test_scalar_cache_is_trimmed(): void
    {
        $this->assertSame('10 menit', ServiceAverage::resolve('  10 menit  ', 'New Service'));
    }
}
