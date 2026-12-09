<?php

namespace App\Filter;

use ApiPlatform\Doctrine\Orm\Filter\AbstractFilter;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Service\RequestInput;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\PropertyInfo\Type;

/**
 * `?search=` on products, searching like the old shop (ProductGroupManager::searchProducts)
 * and ranking the hits by how they matched:
 *
 *  0  the part number or catalogue code is the term (all digits: also the product id)
 *  1  the part number or catalogue code starts with the term
 *  2  the name starts with the term (two words: also swapped)
 *  3  the name contains the term (two words: also swapped), or the part number contains it
 *  4  the name contains every word
 *  5  a description (short, technical, search text) contains the term or every word
 *  6  the name or a description contains any word
 *
 * Part numbers are compared on their letters and digits only (SEARCH_KEY), so "azre01002"
 * and "AZRE 01002" find AZRE-01002. A term that looks like a part number is answered
 * with the part-number hits (0-1) alone when there are any. Any-word hits (6) are
 * the fallback when nothing else matched. Everything else (0-5) is returned together.
 *
 * Hits are ordered by rank, then by the operation's default order. An explicit
 * `order[...]` (a sort the shopper picked) replaces both: API Platform applies
 * OrderFilter after every other filter, so a rank set here would come first.
 */
final class ProductSearchFilter extends AbstractFilter
{
    private const RANK_ALIAS = 'search_rank';
    private const NO_MATCH = 7;
    /** The highest rank of a part-number hit. */
    private const CODE_RANK = 1;
    /** The highest rank returned without falling back to any-word hits. */
    private const TEXT_RANK = 5;
    /** LIKE escape character (not a backslash: it survives every SQL mode unchanged). */
    private const ESCAPE = '!';

    protected function filterProperty(
        string $property,
               $value,
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = []
    ): void {
        if ($property !== 'search') {
            return;
        }

        // ?search[]=x is not a search term.
        $input = RequestInput::string($value);
        $term = $input === null ? null : ProductSearchTerm::parse($input);
        if ($term === null) {
            return;
        }

        $tiers = $this->tiers($queryBuilder->getRootAliases()[0], $term, $queryBuilder, $queryNameGenerator);
        $rank = 'CASE';
        foreach ($tiers as $tierRank => $condition) {
            $rank .= sprintf(' WHEN %s THEN %d', $condition, $tierRank);
        }
        $rank .= sprintf(' ELSE %d END', self::NO_MATCH);

        // The best rank among the products this query can return (visibility and the
        // other filters are already on it) decides which tiers are the answer.
        $best = (clone $queryBuilder)
            ->select(sprintf('MIN(%s)', $rank))
            ->resetDQLPart('orderBy')
            ->getQuery()
            ->getSingleScalarResult();
        $best = $best === null ? self::NO_MATCH : (int) $best;

        $maxRank = match (true) {
            $term->looksLikeCode && $best <= self::CODE_RANK => self::CODE_RANK,
            $best <= self::TEXT_RANK => self::TEXT_RANK,
            default => self::NO_MATCH - 1,
        };
        $answer = array_filter($tiers, static fn (int $tierRank) => $tierRank <= $maxRank, ARRAY_FILTER_USE_KEY);

        // The rank is selected even when it does not sort: it holds every bound parameter.
        $queryBuilder
            ->andWhere(implode(' OR ', array_map(static fn (string $c) => '(' . $c . ')', $answer)))
            ->addSelect(sprintf('%s AS HIDDEN %s', $rank, self::RANK_ALIAS));

        $order = $context['filters']['order'] ?? null;
        if (\is_array($order) && $order !== []) {
            return;
        }

        $queryBuilder->addOrderBy(self::RANK_ALIAS, 'ASC');

        // The default order no longer applies by itself once an ORDER BY is set
        // (OrderExtension skips it), so it follows the rank here.
        $rootAlias = $queryBuilder->getRootAliases()[0];
        foreach ($operation?->getOrder() ?? [] as $field => $direction) {
            if (\is_int($field)) {
                [$field, $direction] = [$direction, 'ASC'];
            }
            $queryBuilder->addOrderBy($rootAlias . '.' . $field, $direction);
        }
    }

    /**
     * The match conditions by rank; a rank without a condition for this term is left out.
     *
     * @return array<int, string>
     */
    private function tiers(string $o, ProductSearchTerm $term, QueryBuilder $queryBuilder, QueryNameGeneratorInterface $names): array
    {
        $bind = static function (string $name, mixed $value) use ($queryBuilder, $names): string {
            $parameter = $names->generateParameterName($name);
            $queryBuilder->setParameter($parameter, $value);

            return ':' . $parameter;
        };
        $like = static fn (string $field, string $parameter): string => sprintf("%s LIKE %s ESCAPE '%s'", $field, $parameter, self::ESCAPE);
        $any = static fn (array $conditions): string => implode(' OR ', $conditions);
        $all = static fn (array $conditions): string => implode(' AND ', array_map(static fn (string $c) => '(' . $c . ')', $conditions));

        $name = "LOWER($o.name)";
        $descriptions = ["LOWER($o.shortDescription)", "LOWER($o.technicalDescription)", "LOWER($o.searchText)"];
        $codes = ["SEARCH_KEY($o.partNo)", "SEARCH_KEY($o.catalogCode)"];

        $tiers = [];

        if ($term->codeKey !== '') {
            $key = $bind('searchCode', $term->codeKey);
            $exact = array_map(static fn (string $code) => "$code = $key", $codes);
            if ($term->id !== null) {
                $exact[] = sprintf('%s.id = %s', $o, $bind('searchId', $term->id));
            }
            $tiers[0] = $any($exact);

            $prefix = $bind('searchCodePrefix', $term->codeKey . '%');
            $tiers[1] = $any(array_map(static fn (string $code) => "$code LIKE $prefix", $codes));
        }

        $phrases = array_values(array_filter([$term->phrase, $term->swapped]));
        $tiers[2] = $any(array_map(fn (string $p) => $like($name, $bind('searchPrefix', $this->escape($p) . '%')), $phrases));

        $contains = array_map(fn (string $p) => $like($name, $bind('search', '%' . $this->escape($p) . '%')), $phrases);
        if ($term->codeKey !== '') {
            $codeContains = $bind('searchCodeContains', '%' . $term->codeKey . '%');
            foreach ($codes as $code) {
                $contains[] = "$code LIKE $codeContains";
            }
        }
        $tiers[3] = $any($contains);

        $phrase = $bind('searchPhrase', '%' . $this->escape($term->phrase) . '%');
        $inDescriptions = $any(array_map(static fn (string $d) => $like($d, $phrase), $descriptions));

        if ($term->words === []) {
            $tiers[5] = $inDescriptions;

            return $tiers;
        }

        $words = array_map(fn (string $w) => $bind('searchWord', '%' . $this->escape($w) . '%'), $term->words);
        $wordInName = array_map(static fn (string $w) => $like($name, $w), $words);
        $wordInDescriptions = array_map(
            static fn (string $w) => $any(array_map(static fn (string $d) => $like($d, $w), $descriptions)),
            $words,
        );

        $tiers[4] = $all($wordInName);
        $tiers[5] = $inDescriptions . ' OR ' . $all($wordInDescriptions);
        $tiers[6] = $any([...$wordInName, ...$wordInDescriptions]);

        return $tiers;
    }

    private function escape(string $text): string
    {
        return strtr($text, [self::ESCAPE => self::ESCAPE . self::ESCAPE, '%' => self::ESCAPE . '%', '_' => self::ESCAPE . '_']);
    }

    public function getDescription(string $resourceClass): array
    {
        return [
            'search' => [
                'property' => null,
                'type' => Type::BUILTIN_TYPE_STRING,
                'required' => false,
                'description' => 'Search parts like the webshop: part number or catalogue code (also typed without '
                    . 'or with other separators, e.g. AZRE01002), name, then descriptions; best matches first. '
                    . 'An all-digit term also matches the product id.',
                'openapi' => [
                    'example' => 'blade',
                ],
            ],
        ];
    }
}
