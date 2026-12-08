<?php

namespace Tests\Unit;

use App\Support\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every amount in an invoice passes through here: exact decimals, two places, HalfUp. No float, no round(), no bcmath. */
final class MoneyTest extends TestCase
{
    /** @return array<string, array{0: mixed, 1: string}> */
    public static function values(): array
    {
        return [
            'a decimal string, as PostgreSQL reads it' => ['123.45', '123.45'],
            'a whole string' => ['100', '100.00'],
            'an int, as SQLite reads a whole sum' => [100, '100.00'],
            'a float, as SQLite reads a sum' => [12.5, '12.50'],
            'a negative string' => ['-10.5', '-10.50'],
            'zero' => [0, '0.00'],
            'the ceiling as a string' => ['9999999999999.99', '9999999999999.99'],
            // (string) on this float prints 1234567890123.4 (14-digit precision): it would lose a cent.
            'a big float stays exact' => [1234567890123.45, '1234567890123.45'],
            'float noise from a sum disappears' => [0.30000000000000004, '0.30'],
            'a BigDecimal' => [BigDecimal::of('7.1'), '7.10'],
        ];
    }

    #[DataProvider('values')]
    public function test_of_reads_every_form_a_number_arrives_in(mixed $value, string $expected): void
    {
        $this->assertSame($expected, (string) Money::of($value));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function halves(): array
    {
        return [
            'half a cent up' => ['0.005', '0.01'],
            'half a cent away from zero below zero' => ['-0.005', '-0.01'],
            'just under half a cent' => ['0.0049', '0.00'],
            'a longer tail' => ['50.005', '50.01'],
        ];
    }

    #[DataProvider('halves')]
    public function test_rounding_is_half_up(string $value, string $expected): void
    {
        $this->assertSame($expected, (string) Money::of($value));
    }

    public function test_format_always_keeps_two_decimals(): void
    {
        $this->assertSame('5.00', Money::format(BigDecimal::of('5')));
        $this->assertSame('5.10', Money::format(BigDecimal::of('5.1')));
        $this->assertSame('5.13', Money::format(BigDecimal::of('5.125')));
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function displayed(): array
    {
        return [
            'a string with cents' => ['1234567.5', '1,234,567.50'],
            'IDR millions' => ['14000000', '14,000,000.00'],
            'below a thousand' => ['999', '999.00'],
            'exactly a thousand' => ['1000', '1,000.00'],
            'zero' => ['0', '0.00'],
            'a negative' => ['-1234.5', '-1,234.50'],
            'a negative below a thousand' => ['-0.5', '-0.50'],
            'rounds half up before it groups' => ['999.995', '1,000.00'],
            'a negative that rounds up to a thousand' => ['-999.995', '-1,000.00'],
            'the ceiling' => ['9999999999999.99', '9,999,999,999,999.99'],
            'a float from SQLite' => [1500.0, '1,500.00'],
            'a BigDecimal' => [BigDecimal::of('1234567.891'), '1,234,567.89'],
        ];
    }

    #[DataProvider('displayed')]
    public function test_display_groups_thousands_and_always_keeps_two_decimals(mixed $value, string $expected): void
    {
        $this->assertSame($expected, Money::display(Money::of($value)));

        if (is_string($value)) {
            $this->assertSame($expected, Money::display($value), 'a string is read the same way');
        }
    }

    public function test_sum_adds_every_form_exactly(): void
    {
        $this->assertSame('0.30', (string) Money::sum(['0.10', 0.2]));
        $this->assertSame('0.00', Money::format(Money::sum([])));
        $this->assertSame('90.00', (string) Money::sum(['100.00', '-10.00']));
        $this->assertSame('19999999999999.98', (string) Money::sum(['9999999999999.99', '9999999999999.99']));
    }

    /** @return array<string, array{0: mixed, 1: string, 2: string}> */
    public static function wordsCases(): array
    {
        return [
            'AST 0035 USD sample' => ['53739.72', 'USD', 'USD : Fifty three thousand seven hundred thirty nine dollar and seventy two cents only'],
            'AST 0063 USD sample' => ['15354.05', 'USD', 'USD : Fifteen thousand three hundred fifty four dollar and five cents only'],
            'AST 0376 IDR sample' => ['290640220.00', 'IDR', 'IDR : Two hundred ninety million six hundred forty thousand two hundred twenty rupiah'],
            'whole USD without cents' => ['1200.00', 'USD', 'USD : One thousand two hundred dollar only'],
            'single cent USD' => ['10.01', 'USD', 'USD : Ten dollar and one cent only'],
            'SGD with cents' => ['4588.11', 'SGD', 'SGD : Four thousand five hundred eighty eight dollar and eleven cents only'],
            'IDR with sen' => ['1500.50', 'IDR', 'IDR : One thousand five hundred rupiah and fifty sen only'],
            'zero USD' => ['0', 'USD', 'USD : Zero dollar only'],
            'zero IDR' => ['0', 'IDR', 'IDR : Zero rupiah'],
            'zero dollars with cents' => ['0.75', 'USD', 'USD : Zero dollar and seventy five cents only'],
            'negative value' => ['-25.40', 'USD', 'USD : Minus twenty five dollar and forty cents only'],
            'trillions scale' => ['1000000000001.00', 'IDR', 'IDR : One trillion one rupiah'],
        ];
    }

    #[DataProvider('wordsCases')]
    public function test_to_words_formats_usd_sgd_and_idr_deterministically(mixed $amount, string $currency, string $expected): void
    {
        $this->assertSame($expected, Money::toWords($amount, $currency));
    }
}
