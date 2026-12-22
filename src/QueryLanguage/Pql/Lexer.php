<?php
declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage\Pql;

use Doctrine\Common\Lexer\AbstractLexer;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\QueryLanguage\QueryTokenType;
use Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage\LexerInterface;

/**
 * CONDITION = EXPRESSION | EXPRESSION ("AND" | "OR") EXPRESSION
 * EXPRESSION = "(" CONDITION ")" | COMPARISON | QUERY_STRING_QUERY
 * COMPARISON = FIELDNAME OPERATOR VALUE | FIELDNAME "IN" VALUE_LIST | RELATION_COMPARISON
 * RELATION_COMPARISON = RELATION_FIELD_NAME (OPERATOR VALUE | "IN" VALUE_LIST)
 * FIELDNAME = IDENTIFIER{.IDENTIFIER}
 * RELATION_FIELD_NAME = FIELDNAME:IDENTIFIER{.FIELDNAME}
 * IDENTIFIER = [a-zA-Z_]\w*
 * OPERATOR = "="|"!="|"<"|">"|">="|"<="|"LIKE"|"NOT LIKE"
 * NULL = "NULL"
 * EMPTY = "EMPTY"
 * VALUE = INTEGER | FLOAT | "'" STRING "'" | '"' STRING '"' | NULL | EMPTY
 * VALUE_LIST = "(" VALUE {"," VALUE} ")"
 * QUERY_STRING_QUERY = 'QUERY("' STRING '")'
 */
class Lexer extends AbstractLexer implements LexerInterface
{
    private const REGEX_FIELD_NAME = '[a-zA-Z_]\w*(?:\.[a-zA-Z_]\w*)*';

    private const REGEX_RELATION_FIELD = self::REGEX_FIELD_NAME . '(?:\:[a-zA-Z_]\w*)(?:\.[a-zA-Z_]\w*)+';

    private const REGEX_QUERY_STRING = 'query\(\"(?:.*?)\"\)';

    private const REGEX_NUMBERS = '(?:[0-9]+(?:[\.][0-9]+)*)(?:e[+-]?[0-9]+)?';

    private const REGEX_STRING_SINGLE_QUOTE = "'(?:[^']|'')*'";

    private const REGEX_STRING_DOUBLE_QUOTE = '"(?:[^"]|"")*"';

    private const REGEX_EMPTY = '\bnull\b|\bempty\b';

    private const REGEX_OPERATOR = '>=|<=|!=|=|>|<|\bnot\s+like\b|\blike\b|\bin\b';

    private const REGEX_PARANTHESES = '\(|\)';

    private const REGEX_COMMA = ',';

    private const TOKEN_MAP = [
        '=' => QueryTokenType::T_EQ,
        '!=' => QueryTokenType::T_NEQ,
        '>' => QueryTokenType::T_GT,
        '<' => QueryTokenType::T_LT,
        '>=' => QueryTokenType::T_GTE,
        '<=' => QueryTokenType::T_LTE,
        'like' => QueryTokenType::T_LIKE,
        'not like' => QueryTokenType::T_NOT_LIKE,
        'in' => QueryTokenType::T_IN,
        'and' => QueryTokenType::T_AND,
        'or' => QueryTokenType::T_OR,
        '(' => QueryTokenType::T_LPAREN,
        ')' => QueryTokenType::T_RPAREN,
        ',' => QueryTokenType::T_COMMA,
        'null' => QueryTokenType::T_NULL,
        'empty' => QueryTokenType::T_EMPTY,
    ];

    /**
     * Lexical catchable patterns.
     */
    protected function getCatchablePatterns(): array
    {
        return [
            self::REGEX_QUERY_STRING,
            self::REGEX_STRING_SINGLE_QUOTE,
            self::REGEX_STRING_DOUBLE_QUOTE,
            self::REGEX_OPERATOR,
            self::REGEX_EMPTY,
            self::REGEX_RELATION_FIELD,
            self::REGEX_FIELD_NAME,
            self::REGEX_NUMBERS,
            self::REGEX_PARANTHESES,
            self::REGEX_COMMA,
        ];
    }

    /**
     * Lexical non-catchable patterns.
     */
    protected function getNonCatchablePatterns(): array
    {
        return ['\s+', '(.)'];
    }

    /**
     * Retrieve token type. Also processes the token value if necessary.
     */
    protected function getType(&$value): QueryTokenType
    {
        // Check for specific words or characters to assign token types
        switch (true) {
            case is_numeric($value):
                $typeToken = $this->isIntegerString($value) ? QueryTokenType::T_INTEGER : QueryTokenType::T_FLOAT;

                break;
            case strlen($value)>1 && in_array($value[0], ["'", '"']) && $value[strlen($value)-1] === $value[0]:
                $value = substr($value, 1, -1);
                $value = str_replace(["''", '""'], ["'", '"'], $value);
                $typeToken = QueryTokenType::T_STRING;

                break;
            case str_starts_with(strtolower($value), 'query("'):
                $value = substr($value, 7, -2);
                $typeToken = QueryTokenType::T_QUERY_STRING;

                break;
            case isset(self::TOKEN_MAP[$this->normalizeKeyword($value)]):
                $typeToken = self::TOKEN_MAP[$this->normalizeKeyword($value)];

                break;
            case preg_match('#' . self::REGEX_RELATION_FIELD . '#', $value):
                $typeToken = QueryTokenType::T_RELATION_FIELD;

                break;
            case preg_match('#' . self::REGEX_FIELD_NAME . '#', $value):
                $typeToken = QueryTokenType::T_FIELDNAME;

                break;
            default:
                $typeToken = QueryTokenType::T_NONE;
        }

        return $typeToken;
    }

    public function getTokens(): array
    {
        $tokens = [];
        $this->moveNext();
        while ($this->lookahead !== null) {
            $tokens[] = $this->lookahead;
            $this->moveNext();
        }

        return $tokens;
    }

    public function setQuery(string $query): void
    {
        $this->setInput($query);
    }

    private function normalizeKeyword(string $value): string
    {
        return preg_replace('/\s+/u', ' ', strtolower($value)) ?? '';
    }

    private function isIntegerString(string $value): bool
    {
        return ctype_digit($value)
            || (strlen($value) > 1 && $value[0] === '-' && ctype_digit(substr($value, 1)));
    }
}
