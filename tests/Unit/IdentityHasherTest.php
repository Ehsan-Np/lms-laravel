<?php

namespace Tests\Unit;

use App\Services\IdentityHasher;
use Tests\TestCase;

class IdentityHasherTest extends TestCase
{
    public function test_normalizes_arabic_and_persian_digits_and_spaces(): void
    {
        $hasher = app(IdentityHasher::class);
        $this->assertSame('09123456789', $hasher->normalize(' ۰۹۱۲ ۳۴۵۶۷۸۹ '));
        $this->assertSame($hasher->hash('۰۹۱۲۳۴۵۶۷۸۹'), $hasher->hash('09123456789'));
    }
}
