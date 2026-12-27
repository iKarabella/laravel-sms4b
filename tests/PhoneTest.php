<?php

declare(strict_types=1);

namespace Karabella\Sms4b\Tests;

use Karabella\Sms4b\Exceptions\Sms4bException;
use Karabella\Sms4b\Phone;
use PHPUnit\Framework\TestCase as BaseTestCase;

final class PhoneTest extends BaseTestCase
{
    public function test_normalizes_russian_numbers(): void
    {
        $this->assertSame('+79991112233', Phone::normalize('8 (999) 111-22-33'));
        $this->assertSame('+79991112233', Phone::normalize('9991112233'));
        $this->assertSame('+79991112233', Phone::normalize('+7 999 111 22 33'));
    }

    public function test_keeps_foreign_numbers(): void
    {
        $this->assertSame('+375291234567', Phone::normalize('+375 29 123-45-67'));
    }

    public function test_empty_number_throws(): void
    {
        $this->expectException(Sms4bException::class);

        Phone::normalize('abc');
    }

    public function test_try_normalize_returns_null_for_empty_number(): void
    {
        $this->assertNull(Phone::tryNormalize(''));
    }

    public function test_mask_hides_all_but_last_four_digits(): void
    {
        $this->assertSame('*******2233', Phone::mask('+79991112233'));
        $this->assertSame('***', Phone::mask('123'));
    }
}