<?php

declare(strict_types=1);

namespace App\Filter;

/**
 * A shop search term, read the way the old shop read it
 * (ProductGroupManager::searchProducts, DefaultScommerceManager::getProductSearchCompositeFilterForCode):
 * tags stripped, ' and % removed, white space collapsed, trimmed, lower case.
 */
final class ProductSearchTerm
{
    /** Words shorter than this are left out of the word search (old shop: 2). */
    private const MIN_WORD_LENGTH = 2;

    /** Caps the generated SQL for pasted text; the old shop had no cap. */
    private const MAX_WORDS = 10;

    /**
     * @param list<string> $words
     */
    private function __construct(
        /** The whole normalised term. */
        public readonly string $phrase,
        /** A two-word term with its words swapped ("blank filter" for "filter blank"), else null. */
        public readonly ?string $swapped,
        /** Distinct words of at least two characters, in input order. */
        public readonly array $words,
        /** Lower-case letters and digits only: how part numbers are compared (SEARCH_KEY in SQL). */
        public readonly string $codeKey,
        /** True when the term looks like a part number: then part-number hits alone are the answer. */
        public readonly bool $looksLikeCode,
        /** The term as a product id, when it is all digits. */
        public readonly ?int $id,
    ) {
    }

    public static function parse(string $input): ?self
    {
        $phrase = strip_tags(mb_scrub($input, 'UTF-8'));
        $phrase = str_replace(["'", '%'], '', $phrase);
        $phrase = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $phrase)));
        if ($phrase === '') {
            return null;
        }

        $parts = explode(' ', $phrase);
        $words = array_values(array_unique(array_filter(
            $parts,
            static fn (string $word) => mb_strlen($word) >= self::MIN_WORD_LENGTH,
        )));

        return new self(
            $phrase,
            count($parts) === 2 ? $parts[1] . ' ' . $parts[0] : null,
            array_slice($words, 0, self::MAX_WORDS),
            (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $phrase),
            self::looksLikeCode($phrase),
            ctype_digit($phrase) ? (int) $phrase : null,
        );
    }

    /**
     * The old shop's two patterns, letters and digits with at least three digits
     * ("azre01002") or segments joined by ".", "/" or "-" ("azre-01002"), plus a part
     * number typed with spaces or other separators ("azre 01002", "z4k_07602a"),
     * which needs three digits so that ordinary words do not count as one.
     */
    private static function looksLikeCode(string $phrase): bool
    {
        return preg_match('/^(?=(?:.*\d){3})[\p{L}\d]+$/u', $phrase) === 1
            || preg_match('/^[\p{L}\d]+(?:[.\/-][\p{L}\d]+)+$/u', $phrase) === 1
            || (preg_match('/^[\p{L}\d]+(?:[\s.\/_-]+[\p{L}\d]+)+$/u', $phrase) === 1 && preg_match_all('/\d/', $phrase) >= 3);
    }
}
