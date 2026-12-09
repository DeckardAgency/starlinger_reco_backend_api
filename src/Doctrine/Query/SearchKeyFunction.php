<?php

declare(strict_types=1);

namespace App\Doctrine\Query;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * "SEARCH_KEY" "(" StringPrimary ")": a part number reduced to its lower-case
 * letters and digits, so "AZRE-01002", "azre 01002" and "AZRE01002" compare equal.
 * The PHP side of the comparison is ProductSearchTerm::$codeKey. MySQL 8 only
 * (REGEXP_REPLACE); NULL stays NULL.
 */
final class SearchKeyFunction extends FunctionNode
{
    public Node $stringPrimary;

    public function getSql(SqlWalker $sqlWalker): string
    {
        return sprintf(
            "LOWER(REGEXP_REPLACE(%s, '[^[:alnum:]]+', ''))",
            $sqlWalker->walkSimpleArithmeticExpression($this->stringPrimary),
        );
    }

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);

        $this->stringPrimary = $parser->StringPrimary();

        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }
}
