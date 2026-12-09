<?php

declare(strict_types=1);

namespace App\Tests\Unit\Filter;

use App\Filter\ProductSearchTerm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How the shop search reads a term: like the old shop (tags, quotes and percent signs
 * out, white space collapsed, lower case), plus the part-number form used to compare
 * codes without their separators.
 */
final class ProductSearchTermTest extends TestCase
{
    public function testTheTermIsReadLikeTheOldShop(): void
    {
        $term = ProductSearchTerm::parse("  <b>Rotor</b>\tKNIFE  5' 100% ");

        self::assertSame('rotor knife 5 100', $term->phrase);
        self::assertSame(['rotor', 'knife', '100'], $term->words, 'words under two characters are left out');
        self::assertNull($term->swapped, 'only a two-word term is also tried swapped');
        self::assertSame('rotorknife5100', $term->codeKey);
        self::assertNull($term->id);
    }

    public function testATwoWordTermIsAlsoTriedSwapped(): void
    {
        $term = ProductSearchTerm::parse('Filter  Blank');

        self::assertSame('filter blank', $term->phrase);
        self::assertSame('blank filter', $term->swapped);
        self::assertSame(['filter', 'blank'], $term->words);
    }

    public function testWordsAreDistinctAndCapped(): void
    {
        $term = ProductSearchTerm::parse('ab ab cd ' . implode(' ', range(10, 30)));

        self::assertSame(['ab', 'cd', '10', '11', '12', '13', '14', '15', '16', '17'], $term->words);
    }

    public function testAnAllDigitTermIsAlsoAnId(): void
    {
        self::assertSame(112357, ProductSearchTerm::parse(' 112357 ')->id);
        self::assertNull(ProductSearchTerm::parse('112 357')->id);
    }

    public function testNothingLeftIsNoSearch(): void
    {
        foreach (['', '   ', "''", '%%', '<br>', "<p> ' </p>"] as $input) {
            self::assertNull(ProductSearchTerm::parse($input), json_encode($input));
        }
    }

    public function testInvalidUtf8DoesNotBreakTheReading(): void
    {
        $term = ProductSearchTerm::parse("knife \xC3\x28");

        self::assertNotNull($term);
        self::assertStringStartsWith('knife', $term->phrase);
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function codes(): iterable
    {
        // The old shop's patterns
        yield 'letters and three digits' => ['AZRE01002', true, 'azre01002'];
        yield 'digits only' => ['01002', true, '01002'];
        yield 'hyphen' => ['AZRE-01002', true, 'azre01002'];
        yield 'hyphen, no digits' => ['AB-CD', true, 'abcd'];
        yield 'dot and slash' => ['Z4K.07602/A', true, 'z4k07602a'];
        // Added: other separators, as long as there are three digits
        yield 'space' => ['AZRE 01002', true, 'azre01002'];
        yield 'underscore' => ['azre_01002', true, 'azre01002'];
        yield 'two separators' => ['azre - 01002', true, 'azre01002'];
        // Not a part number
        yield 'word' => ['knife', false, 'knife'];
        yield 'two digits' => ['ab12', false, 'ab12'];
        yield 'words with a number' => ['rotor knife 10', false, 'rotorknife10'];
        yield 'trailing hyphen' => ['azre-', false, 'azre'];
    }

    #[DataProvider('codes')]
    public function testWhatLooksLikeAPartNumber(string $input, bool $looksLikeCode, string $codeKey): void
    {
        $term = ProductSearchTerm::parse($input);

        self::assertSame($looksLikeCode, $term->looksLikeCode);
        self::assertSame($codeKey, $term->codeKey);
    }
}
