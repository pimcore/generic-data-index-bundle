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

namespace Pimcore\Bundle\GenericDataIndexBundle\Tests\Unit\QueryLanguage\Pql;

use Codeception\Test\Unit;
use Doctrine\Common\Lexer\Token;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\QueryLanguage\QueryTokenType;
use Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage\Pql\Lexer;

/**
 * @internal
 */
final class LexerTest extends Unit
{
    public function testGetTokensOperators(): void
    {
        $lexer = new Lexer();

        $testCases = [
            'my_field = "foo"' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
            ],
            'my_field != "foo"' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_NEQ, 'value' => '!='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
            ],
            'my_field LIKE "foo*"' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_LIKE, 'value' => 'LIKE'],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo*'],
            ],
            'my_field NOT LIKE "foo*"' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_NOT_LIKE, 'value' => 'NOT LIKE'],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo*'],
            ],
            'my_field >= 42' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_GTE, 'value' => '>='],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '42'],
            ],
            'my_field <= 42' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_LTE, 'value' => '<='],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '42'],
            ],
            'my_field > 42' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_GT, 'value' => '>'],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '42'],
            ],
            'my_field < 42' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_LT, 'value' => '<'],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '42'],
            ],
        ];

        foreach ($testCases as $testCase => $expected) {
            $lexer->setQuery($testCase);
            $tokens = $lexer->getTokens();
            $this->assertTokens($expected, $tokens, $testCase);
        }
    }

    public function testGetTokensValueTypes(): void
    {
        $lexer = new Lexer();

        $testCases = [
            'my_field = "foo"' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
            ],
            'my_field = 42' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '42'],
            ],
            'my_field = 42.42' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_FLOAT, 'value' => '42.42'],
            ],
            'my_field = null' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_NULL, 'value' => 'null'],
            ],
            'my_field = empty' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_EMPTY, 'value' => 'empty'],
            ],
        ];

        foreach ($testCases as $testCase => $expected) {
            $lexer->setQuery($testCase);
            $tokens = $lexer->getTokens();
            $this->assertTokens($expected, $tokens, $testCase);
        }
    }

    public function testGetTokensStringValue(): void
    {
        $lexer = new Lexer();

        $testCases = [
            'my_field = "foo"' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
            ],
            "my_field = 'foo'" => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
            ],
        ];

        foreach ($testCases as $testCase => $expected) {
            $lexer->setQuery($testCase);
            $tokens = $lexer->getTokens();
            $this->assertTokens($expected, $tokens, $testCase);
        }
    }

    public function testGetTokensQueryString(): void
    {
        $lexer = new Lexer();

        $testCases = [
            'Query("standard_fields.color:(red or blue)")' => [
                ['type' => QueryTokenType::T_QUERY_STRING, 'value' => 'standard_fields.color:(red or blue)'],
            ],
            'price > 100 and Query("standard_fields.color:(red or blue)")' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'price'],
                ['type' => QueryTokenType::T_GT, 'value' => '>'],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '100'],
                ['type' => QueryTokenType::T_AND, 'value' => 'and'],
                ['type' => QueryTokenType::T_QUERY_STRING, 'value' => 'standard_fields.color:(red or blue)'],
            ],
            'Query("standard_fields.color:(red or blue)") and age < 1970' => [
                ['type' => QueryTokenType::T_QUERY_STRING, 'value' => 'standard_fields.color:(red or blue)'],
                ['type' => QueryTokenType::T_AND, 'value' => 'and'],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'age'],
                ['type' => QueryTokenType::T_LT, 'value' => '<'],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '1970'],
            ],
        ];

        foreach ($testCases as $testCase => $expected) {
            $lexer->setQuery($testCase);
            $tokens = $lexer->getTokens();
            $this->assertTokens($expected, $tokens, $testCase);
        }
    }

    public function testGetTokensCombined(): void
    {
        $lexer = new Lexer();

        $testCases = [
            'my_field = "foo"' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
            ],
            "my_field = 'foo'" => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
            ],
            '(my_field = "foo" or name = "bar")' => [
                ['type' => QueryTokenType::T_LPAREN, 'value' => '('],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
                ['type' => QueryTokenType::T_OR, 'value' => 'or'],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'name'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'bar'],
                ['type' => QueryTokenType::T_RPAREN, 'value' => ')'],
            ],
            'my_field = "foo" and name = "bar"' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
                ['type' => QueryTokenType::T_AND, 'value' => 'and'],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'name'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'bar'],
            ],
            'my_field = "foo" and name = "bar" and age = 42' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
                ['type' => QueryTokenType::T_AND, 'value' => 'and'],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'name'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'bar'],
                ['type' => QueryTokenType::T_AND, 'value' => 'and'],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'age'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '42'],
            ],
            'my_field = "foo" and name = "bar" and age = 42 and price = 42.42' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
                ['type' => QueryTokenType::T_AND, 'value' => 'and'],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'name'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'bar'],
                ['type' => QueryTokenType::T_AND, 'value' => 'and'],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'age'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '42'],
                ['type' => QueryTokenType::T_AND, 'value' => 'and'],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'price'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_FLOAT, 'value' => '42.42'],
            ],
            'my_field = "foo" and (name = "bar" or age = 42)' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
                ['type' => QueryTokenType::T_AND, 'value' => 'and'],
                ['type' => QueryTokenType::T_LPAREN, 'value' => '('],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'name'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'bar'],
                ['type' => QueryTokenType::T_OR, 'value' => 'or'],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'age'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '42'],
                ['type' => QueryTokenType::T_RPAREN, 'value' => ')'],
            ],
            'my_field = "foo" and (name = "bar" or age = 42) and price = 42.42' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
                ['type' => QueryTokenType::T_AND, 'value' => 'and'],
                ['type' => QueryTokenType::T_LPAREN, 'value' => '('],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'name'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'bar'],
                ['type' => QueryTokenType::T_OR, 'value' => 'or'],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'age'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '42'],
                ['type' => QueryTokenType::T_RPAREN, 'value' => ')'],
                ['type' => QueryTokenType::T_AND, 'value' => 'and'],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'price'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_FLOAT, 'value' => '42.42'],
            ],
            'my_field = "foo" and (name = "bar" or (age > 42 and price > 42.42))' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
                ['type' => QueryTokenType::T_AND, 'value' => 'and'],
                ['type' => QueryTokenType::T_LPAREN, 'value' => '('],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'name'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'bar'],
                ['type' => QueryTokenType::T_OR, 'value' => 'or'],
                ['type' => QueryTokenType::T_LPAREN, 'value' => '('],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'age'],
                ['type' => QueryTokenType::T_GT, 'value' => '>'],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '42'],
                ['type' => QueryTokenType::T_AND, 'value' => 'and'],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'price'],
                ['type' => QueryTokenType::T_GT, 'value' => '>'],
                ['type' => QueryTokenType::T_FLOAT, 'value' => '42.42'],
                ['type' => QueryTokenType::T_RPAREN, 'value' => ')'],
                ['type' => QueryTokenType::T_RPAREN, 'value' => ')'],
            ],
            'my_field LIKE "foo"' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_LIKE, 'value' => 'LIKE'],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
            ],
            'my_field LIKE "foo" and name = "bar"' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_LIKE, 'value' => 'LIKE'],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo'],
                ['type' => QueryTokenType::T_AND, 'value' => 'and'],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'name'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'bar'],
            ],
            'my_field LIKE "foo*"' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_LIKE, 'value' => 'LIKE'],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo*'],
            ],
            'age >= 42' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'age'],
                ['type' => QueryTokenType::T_GTE, 'value' => '>='],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '42'],
            ],
            '(my_field LIKE "LIKE" AND my_field != "!=")' => [
                ['type' => QueryTokenType::T_LPAREN, 'value' => '('],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_LIKE, 'value' => 'LIKE'],
                ['type' => QueryTokenType::T_STRING, 'value' => 'LIKE'],
                ['type' => QueryTokenType::T_AND, 'value' => 'AND'],
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_NEQ, 'value' => '!='],
                ['type' => QueryTokenType::T_STRING, 'value' => '!='],
                ['type' => QueryTokenType::T_RPAREN, 'value' => ')'],
            ],
            'likes = 5' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'likes'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '5'],
            ],
            'nullable = 5' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'nullable'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '5'],
            ],
            'emptyish = 5' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'emptyish'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '5'],
            ],
            'intake = 5' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'intake'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '5'],
            ],
            'liked.de = "x"' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'liked.de'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'x'],
            ],
            'description.in = "x"' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'description.in'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'x'],
            ],
            'innovation = 5' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'innovation'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '5'],
            ],
            'my_field NOT  LIKE "foo*"' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'my_field'],
                ['type' => QueryTokenType::T_NOT_LIKE, 'value' => 'NOT  LIKE'],
                ['type' => QueryTokenType::T_STRING, 'value' => 'foo*'],
            ],
            'color IN ("red", 5)' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'color'],
                ['type' => QueryTokenType::T_IN, 'value' => 'IN'],
                ['type' => QueryTokenType::T_LPAREN, 'value' => '('],
                ['type' => QueryTokenType::T_STRING, 'value' => 'red'],
                ['type' => QueryTokenType::T_COMMA, 'value' => ','],
                ['type' => QueryTokenType::T_INTEGER, 'value' => '5'],
                ['type' => QueryTokenType::T_RPAREN, 'value' => ')'],
            ],
            'color = "a,b"' => [
                ['type' => QueryTokenType::T_FIELDNAME, 'value' => 'color'],
                ['type' => QueryTokenType::T_EQ, 'value' => '='],
                ['type' => QueryTokenType::T_STRING, 'value' => 'a,b'],
            ],
        ];

        foreach ($testCases as $testCase => $expected) {
            $lexer->setQuery($testCase);
            $tokens = $lexer->getTokens();
            $this->assertTokens($expected, $tokens, $testCase);
        }
    }

    /**
     * @param Token[] $tokens
     */
    private function assertTokens(array $expected, array $tokens, string $query): void
    {
        $this->assertCount(count($expected), $tokens, $query);

        foreach ($expected as $index => $expect) {
            $this->assertSame($expect['type'], $tokens[$index]->type, $query);
            $this->assertSame($expect['value'], $tokens[$index]->value, $query);
        }
    }
}
