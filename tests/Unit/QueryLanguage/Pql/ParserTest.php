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
use Pimcore\Bundle\GenericDataIndexBundle\Exception\QueryLanguage\ParsingException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\QueryLanguage\ParseResult;
use Pimcore\Bundle\GenericDataIndexBundle\Model\QueryLanguage\ParseResultSubQuery;
use Pimcore\Bundle\GenericDataIndexBundle\Model\SearchIndex\IndexEntity;
use Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage\Pql\Lexer;
use Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage\Pql\Parser;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage\ClassificationStorePqlHandler;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage\ClassificationStoreQueryBuilder;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage\PqlAdapter;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage\SubQueriesProcessorInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\ElementServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathResolverInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathSet;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexEntityService;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\SearchIndexConfigServiceInterface;

/**
 * @internal
 */
final class ParserTest extends Unit
{
    public function testParseComparison(): void
    {
        $this->assertQueryResult(
            'color = "red"',
            [
                'match' => ['color' => 'red'],
            ]
        );
        $this->assertQueryResult(
            'color != "red"',
            [
                'bool' => ['must_not' => ['match' => ['color' => 'red']]],
            ]
        );

        $this->assertQueryResult(
            'price > 27',
            [
                'range' => ['price' => ['gt' => 27]],
            ]
        );

        $this->assertQueryResult(
            'price < 30',
            [
                'range' => ['price' => ['lt' => 30]],
            ]
        );

        $this->assertQueryResult(
            'price >= 27',
            [
                'range' => ['price' => ['gte' => 27]],
            ]
        );

        $this->assertQueryResult(
            'price <= 30',
            [
                'range' => ['price' => ['lte' => 30]],
            ]
        );

        $this->assertQueryResult(
            'name like "Jaguar*"',
            [
                'wildcard' => ['name' => ['value' => 'Jaguar*', 'case_insensitive' => true]],
            ]
        );

        $this->assertQueryResult(
            'name like "Jag*ar*"',
            [
                'wildcard' => ['name' => ['value' => 'Jag*ar*', 'case_insensitive' => true]],
            ]
        );
        $this->assertQueryResult(
            'name like "Jag?ar"',
            [
                'wildcard' => ['name' => ['value' => 'Jag?ar', 'case_insensitive' => true]],
            ]
        );

        $this->assertQueryResult(
            'name like "Jaguar"',
            [
                'wildcard' => ['name' => ['value' => 'Jaguar', 'case_insensitive' => true]],
            ]
        );

        $this->assertQueryResult(
            'name not like "*Jaguar*"',
            [
                'bool' => ['must_not' => ['wildcard' => ['name' => ['value' => '*Jaguar*', 'case_insensitive' => true]]]],
            ]
        );

        $this->assertQueryResult(
            'color = null',
            [
                'bool' => ['must_not' => ['exists' => ['field' => 'color']]],
            ]
        );

        $this->assertQueryResult(
            'color != null',
            [
                'exists' => ['field' => 'color'],
            ]
        );

        $this->assertQueryResult(
            'color = empty',
            [
                'bool' => [
                    'should' => [
                        ['bool' => ['must_not' => ['exists' => ['field' => 'color']]]],
                        ['match' => ['color' => '']],
                    ],
                ],
            ]
        );

        $this->assertQueryResult(
            'color != empty',
            [
                'bool' => [
                    'filter' => [
                        ['exists' => ['field' => 'color']],
                        ['bool' => ['must_not' => ['match' => ['color' => '']]]],
                    ],
                ],
            ]
        );
    }

    public function testParseCondition(): void
    {
        $this->assertQueryResult(
            'color = "red" or series = "E-Type"',
            [
                'bool' => [
                    'should' => [
                        ['match' => ['color' => 'red']],
                        ['match' => ['series' => 'E-Type']],
                    ],
                    'minimum_should_match' => 1,
                ],
            ]
        );

        $this->assertQueryResult(
            'color = "red" and series = "E-Type"',
            [
                'bool' => [
                    'must' => [
                        ['match' => ['color' => 'red']],
                        ['match' => ['series' => 'E-Type']],
                    ],
                ],
            ]
        );
    }

    public function testParseExpression(): void
    {

        $this->assertQueryResult(
            '(color = "red" or series = "E-Type")',
            [
                'bool' => [
                    'should' => [
                        ['match' => ['color' => 'red']],
                        ['match' => ['series' => 'E-Type']],
                    ],
                    'minimum_should_match' => 1,
                ],
            ]
        );

        $this->assertQueryResult(
            '(color = "red" or series = "E-Type") and name = "Jaguar"',

            [
                'bool' => [
                    'must' => [
                        [
                            'bool' => [
                                'should' => [
                                    ['match' => ['color' => 'red']],
                                    ['match' => ['series' => 'E-Type']],
                                ],
                                'minimum_should_match' => 1,
                            ],
                        ],
                        ['match' => ['name' => 'Jaguar']],
                    ],
                ],
            ]
        );
        $this->assertQueryResult(
            'color = "red" or series = "E-Type" and name = "Jaguar"',

            [
                'bool' => [
                    'must' => [
                        [
                            'bool' => [
                                'should' => [
                                    ['match' => ['color' => 'red']],
                                    ['match' => ['series' => 'E-Type']],
                                ],
                                'minimum_should_match' => 1,
                            ],
                        ],
                        ['match' => ['name' => 'Jaguar']],
                    ],
                ],
            ]
        );

        $this->assertQueryResult(
            'color = "red" or (series = "E-Type" and name = "Jaguar")',
            [
                'bool' => [
                    'should' => [
                        ['match' => ['color' => 'red']],
                        [
                            'bool' => [
                                'must' => [
                                    ['match' => ['series' => 'E-Type']],
                                    ['match' => ['name' => 'Jaguar']],
                                ],
                            ],
                        ],
                    ],
                    'minimum_should_match' => 1,
                ],
            ]
        );

        $this->assertQueryResult(
            'color = "red" or ((series = "E-Type" and name = "Jaguar") or price > 100)',
            [
                'bool' => [
                    'should' => [
                        ['match' => ['color' => 'red']],
                        [
                            'bool' => [
                                'should' => [
                                    [
                                        'bool' => [
                                            'must' => [
                                                ['match' => ['series' => 'E-Type']],
                                                ['match' => ['name' => 'Jaguar']],
                                            ],
                                        ],
                                    ],
                                    ['range' => ['price' => ['gt' => 100]]],
                                ],
                                'minimum_should_match' => 1,
                            ],
                        ],
                    ],
                    'minimum_should_match' => 1,
                ],
            ]
        );
    }

    public function testQueryString(): void
    {
        $this->assertQueryResult(
            'Query("color:(red or blue)")',
            [
                'query_string' => [
                    'query' => 'color:(red or blue)',
                ],
            ]
        );

        $this->assertQueryResult(
            'series="Jaguar" and Query("color:(red or blue)")',
            [
                'bool' => [
                    'must' => [
                        ['match' => ['series' => 'Jaguar']],
                        [
                            'query_string' => [
                                'query' => 'color:(red or blue)',
                            ],
                        ],
                    ],
                ],
            ]
        );

        $this->assertQueryResult(
            '(Query("color:(red or blue)") and price>1000.23)',
            [
                'bool' => [
                    'must' => [
                        [
                            'query_string' => [
                                'query' => 'color:(red or blue)',
                            ],
                        ],
                        ['range' => ['price' => ['gt' => 1000.23]]],
                    ],
                ],
            ]
        );
    }

    public function testSubQueryStringValueStaysSingleLiteral(): void
    {
        $query = 'manufactorer:Manufactorer.name = "x"" OR QUERY(""name:a*"") OR name = ""y"';
        $parser = $this->createParser();
        $lexer = new Lexer();
        $lexer->setQuery($query);
        $parser = $parser->apply($query, $lexer->getTokens(), []);
        $subQueries = array_values($parser->parse()->getSubQueries());
        $this->assertCount(1, $subQueries);

        $subLexer = new Lexer();
        $subLexer->setQuery($subQueries[0]->getTargetQuery());
        $tokens = $subLexer->getTokens();

        // field, operator, one string value
        $this->assertCount(3, $tokens);
        $this->assertSame('x" OR QUERY("name:a*") OR name = "y', $tokens[2]->value);
    }

    public function testCreateSubQuery(): void
    {
        $this->assertSubQueryResult(
            'manufactorer:Manufactorer.name = "Jaguar"',
            [
                'relationFieldPath' => 'manufactorer',
                'targetType' => 'Manufactorer',
                'targetQuery' => 'name = "Jaguar"',
            ]
        );

        $this->assertSubQueryResult(
            'mainImage:Asset.id > 17',
            [
                'relationFieldPath' => 'mainImage',
                'targetType' => 'Asset',
                'targetQuery' => 'id > 17',
            ]
        );

        $this->assertSubQueriesResult(
            'manufactorer:Manufactorer.name = "Jaguar" or mainImage:Asset.id > 17',
            [
                'bool' => [
                    'should' => [
                        [
                            'relationFieldPath' => 'manufactorer',
                            'targetType' => 'Manufactorer',
                            'targetQuery' => 'name = "Jaguar"',
                        ],
                        [
                            'relationFieldPath' => 'mainImage',
                            'targetType' => 'Asset',
                            'targetQuery' => 'id > 17',
                        ],
                    ],
                    'minimum_should_match' => 1,
                ],
            ],
            [
                [
                    'relationFieldPath' => 'manufactorer',
                    'targetType' => 'Manufactorer',
                    'targetQuery' => 'name = "Jaguar"',
                ],
                [
                    'relationFieldPath' => 'mainImage',
                    'targetType' => 'Asset',
                    'targetQuery' => 'id > 17',
                ],
            ]
        );

        $this->assertSubQueriesResult(
            'age < 1980 and ((manufactorer:Manufactorer.name = "Jaguar" or age < 1970) and mainImage:Asset.id > 17)',
            [
                'bool' => [
                    'must' => [
                        ['range' => ['age' => ['lt' => 1980]]],
                        [
                            'bool' => [
                                'must' => [
                                    [
                                        'bool' => [
                                            'should' => [
                                                [
                                                    'relationFieldPath' => 'manufactorer',
                                                    'targetType' => 'Manufactorer',
                                                    'targetQuery' => 'name = "Jaguar"',
                                                ],
                                                ['range' => ['age' => ['lt' => 1970]]],
                                            ],
                                            'minimum_should_match' => 1,
                                        ],
                                    ],
                                    [
                                        'relationFieldPath' => 'mainImage',
                                        'targetType' => 'Asset',
                                        'targetQuery' => 'id > 17',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            [
                [
                    'relationFieldPath' => 'manufactorer',
                    'targetType' => 'Manufactorer',
                    'targetQuery' => 'name = "Jaguar"',
                ],
                [
                    'relationFieldPath' => 'mainImage',
                    'targetType' => 'Asset',
                    'targetQuery' => 'id > 17',
                ],
            ]
        );
    }

    public function testParseError1(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('end of input. Seems query is truncated');
        $this->parseQuery('color = "red" and');
    }

    public function testParseError2(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('Expected a field name, found `or`. Reserved keywords cannot be used as field name.');
        $this->parseQuery('color = "red" and or');
    }

    public function testParseError3(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('end of input. Seems query is truncated');
        $this->parseQuery('color = "red" and (age < 1970 or series = "E-Type"');
    }

    public function testParseError4(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('Expected a string, numeric value or a empty/null keyword, found `red`');
        $this->parseQuery('color = red');
    }

    public function testParseError5(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('Expected a string, numeric value or a empty/null keyword, found `(`');
        $this->parseQuery('color = (Color.name = red)');
    }

    public function testParseError6(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('Expected a comparison operator, found `:`');
        $this->parseQuery('manufacturer:Manufactorer = "Jaguar"');
    }

    public function testParseError7(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('Expected a string, numeric value or a empty/null keyword, found `"`');
        $this->parseQuery('manufacturer:Manufactorer.name = "Jaguar');
    }

    public function testParseError8(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('does not support null/empty values');
        $this->parseQuery('color > null');
    }

    public function testParseError9(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('does not support null/empty values');
        $this->parseQuery('color like empty');
    }

    public function testParseError10(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('Expected a field name, found `null`. Reserved keywords cannot be used as field name.');
        $this->parseQuery('color="red" or null = "foo"');
    }

    public function testParseError11(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('Expected a field name, found `like`. Reserved keywords cannot be used as field name.');
        $this->parseQuery('color="red" or like = "foo"');
    }

    public function testParseIn(): void
    {
        $this->assertQueryResult(
            'color IN ("red", "blue")',
            [
                'bool' => [
                    'should' => [
                        ['match' => ['color' => 'red']],
                        ['match' => ['color' => 'blue']],
                    ],
                    'minimum_should_match' => 1,
                ],
            ]
        );
        $this->assertQueryResult('color in ("red", "blue")', $this->parseResultOf('color IN ("red", "blue")'));
        $this->assertQueryResult('color In ("red", "blue")', $this->parseResultOf('color IN ("red", "blue")'));

        $this->assertQueryResult(
            'color.keyword in ("red", "blue")',
            [
                'bool' => [
                    'should' => [
                        ['term' => ['color.keyword' => 'red']],
                        ['term' => ['color.keyword' => 'blue']],
                    ],
                    'minimum_should_match' => 1,
                ],
            ]
        );

        $this->assertQueryResult(
            'price in (10, 10.5, \'a\', "b")',
            [
                'bool' => [
                    'should' => [
                        ['match' => ['price' => 10]],
                        ['match' => ['price' => 10.5]],
                        ['match' => ['price' => 'a']],
                        ['match' => ['price' => 'b']],
                    ],
                    'minimum_should_match' => 1,
                ],
            ]
        );
    }

    public function testParseInRelation(): void
    {
        $this->assertSubQueryResult(
            'multihref:Unittest.input in ("test1", \'test2\', 3)',
            [
                'relationFieldPath' => 'multihref',
                'targetType' => 'Unittest',
                'targetQuery' => 'input in ("test1","test2",3)',
            ]
        );
    }

    /**
     * A sub-query is handed on as a string and lexed again, so a value holding a quote has to
     * survive the round trip: the lexer unescapes a doubled quote of either kind, and what is
     * re-emitted for the value has to escape back to exactly the value that was parsed. Both the
     * `=` and the `IN` form render through the same place.
     */
    public function testParseRelationValueHoldingAQuoteSurvivesTheSubQueryRoundTrip(): void
    {
        $this->assertSubQueryResult(
            'multihref:Unittest.input = "a""b"',
            [
                'relationFieldPath' => 'multihref',
                'targetType' => 'Unittest',
                'targetQuery' => 'input = "a""b"',
            ]
        );

        $this->assertSubQueryResult(
            'multihref:Unittest.input in ("a""b", \'c\'\'d\')',
            [
                'relationFieldPath' => 'multihref',
                'targetType' => 'Unittest',
                'targetQuery' => 'input in ("a""b","c\'\'d")',
            ]
        );

        $lexer = new Lexer();
        $lexer->setQuery('input in ("a""b","c\'\'d")');

        self::assertSame(
            ['input', 'in', '(', 'a"b', ',', 'c\'d', ')'],
            array_map(static fn (Token $token): string => $token->value, $lexer->getTokens()),
            'the re-lexed sub-query compares against the values the original query held'
        );
    }

    public function testParseInNullInList(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('does not support null/empty values');
        $this->parseQuery('color in ("red", null)');
    }

    public function testParseInEmptyKeywordInList(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('does not support null/empty values');
        $this->parseQuery('color in (empty)');
    }

    public function testParseInEmptyList(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('Expected a string, numeric value or a empty/null keyword, found `)`');
        $this->parseQuery('color in ()');
    }

    public function testParseInUnclosedList(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('end of input. Seems query is truncated');
        $this->parseQuery('color in ("a"');
    }

    public function testParseInTrailingComma(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('Expected a string, numeric value or a empty/null keyword, found `)`');
        $this->parseQuery('color in ("a",)');
    }

    public function testParseInWithoutParentheses(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('Expected token type `T_LPAREN`, found `a`');
        $this->parseQuery('color in "a"');
    }

    public function testParseInMissingSeparator(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('Expected a `,` or `)`, found `b`');
        $this->parseQuery('color in ("a" "b")');
    }

    public function testParseStrayComma(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage('Expected end of input, found `,`');
        $this->parseQuery('color = "red",');
    }

    public function testParseErrorInAsFieldName(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage(
            'Expected a field name, found `in`. Reserved keywords cannot be used as field name.'
        );
        $this->parseQuery('in = 5');
    }

    public function testParseErrorInAsFirstSegmentOfFieldName(): void
    {
        $this->expectException(ParsingException::class);
        $this->expectExceptionMessage(
            'Expected a field name, found `in`. Reserved keywords cannot be used as field name.'
        );
        $this->parseQuery('in.de = 5');
    }

    public function testFieldNamesAroundInStillCompare(): void
    {
        $this->assertQueryResult('description.in = "x"', ['match' => ['description.in' => 'x']]);
        $this->assertQueryResult('innovation = 5', ['match' => ['innovation' => 5]]);
    }

    public function testAStoreKeyIsResolvedOncePerComparisonAndNotOncePerListedValue(): void
    {
        $calls = 0;
        $keyPaths = new KeyPathSet('standard_fields.technicalAttributes', [
            'standard_fields.technicalAttributes.groupA.default.keyA' => '',
        ]);

        $query = 'technicalAttributes.length in (1111, 2222, 3333) '
            . 'or technicalAttributes.length = 4444';
        $lexer = new Lexer();
        $lexer->setQuery($query);

        $this->createParser(static function () use (&$calls, $keyPaths): KeyPathSet {
            ++$calls;

            return $keyPaths;
        })
            ->apply(
                $query,
                $lexer->getTokens(),
                ['index' => ['mappings' => ['properties' => []]]],
                new IndexEntity('AccessoryPart', 'index', null)
            )
            ->parse();

        self::assertSame(
            1,
            $calls,
            'the key configuration and the index mapping are read once for the field name, not once per value'
        );
    }

    public function testAClassificationStoreKeyWithInIsAskedOfEveryGroup(): void
    {
        $lexer = new Lexer();
        $query = 'technicalAttributes.length in (1111, 2222)';
        $lexer->setQuery($query);

        $result = $this->createParser(new KeyPathSet('standard_fields.technicalAttributes', [
            'standard_fields.technicalAttributes.groupA.default.keyA' => '',
            'standard_fields.technicalAttributes.groupB.default.keyA' => '',
        ]))
            ->apply(
                $query,
                $lexer->getTokens(),
                ['index' => ['mappings' => ['properties' => []]]],
                new IndexEntity('AccessoryPart', 'index', null)
            )
            ->parse();

        $nested = static fn (int $value): array => [
            'nested' => [
                'path' => 'standard_fields.technicalAttributes',
                'query' => [
                    'bool' => [
                        'should' => [
                            ['match' => ['standard_fields.technicalAttributes.groupA.default.keyA' => $value]],
                            ['match' => ['standard_fields.technicalAttributes.groupB.default.keyA' => $value]],
                        ],
                        'minimum_should_match' => 1,
                    ],
                ],
            ],
        ];

        self::assertSame(
            ['bool' => ['should' => [$nested(1111), $nested(2222)], 'minimum_should_match' => 1]],
            $result->getQuery()
        );
    }

    private function parseResultOf(string $query): array
    {
        $lexer = new Lexer();
        $lexer->setQuery($query);

        return $this->createParser()->apply($query, $lexer->getTokens(), [])->parse()->getQuery();
    }

    private function parseQuery(string $query): void
    {
        $parser = $this->createParser();
        $lexer = new Lexer();
        $lexer->setQuery($query);
        $tokens = $lexer->getTokens();
        $parser = $parser->apply($query, $tokens, []);
        $parser->parse();
    }

    private function assertQueryResult(string $query, array $result): void
    {
        $parser = $this->createParser();
        $lexer = new Lexer();
        $lexer->setQuery($query);
        $tokens = $lexer->getTokens();
        $parser = $parser->apply($query, $tokens, []);
        $parseResult = $parser->parse();
        $this->assertSame($result, $parseResult->getQuery());
        $this->assertEmpty($parseResult->getSubQueries());
    }

    private function assertSubQueryResult(string $query, array $subQuery): void
    {
        $parser = $this->createParser();
        $lexer = new Lexer();
        $lexer->setQuery($query);
        $tokens = $lexer->getTokens();
        $parser = $parser->apply($query, $tokens, []);
        $parseResult = $parser->parse();
        $this->assertSame($this->subQueryToArray($parseResult->getQuery()), $subQuery);
        $this->assertSame($this->subQueriesToArray($parseResult), [$subQuery]);
    }

    private function assertSubQueriesResult(string $queryString, array $query, array $subQueries): void
    {
        $parser = $this->createParser();
        $lexer = new Lexer();
        $lexer->setQuery($queryString);
        $tokens = $lexer->getTokens();
        $parser = $parser->apply($queryString, $tokens, []);
        $parseResult = $parser->parse();
        $resultQuery = $parseResult->getQuery();
        array_walk_recursive(
            $resultQuery,
            function (&$value) {
                if ($value instanceof ParseResultSubQuery) {
                    $value = $this->subQueryToArray($value);
                }
            }
        );
        $this->assertSame($query, $resultQuery);
        $this->assertSame($subQueries, $this->subQueriesToArray($parseResult));
    }

    private function subQueriesToArray(ParseResult $parseResult): array
    {
        return array_values(array_map(
            fn (ParseResultSubQuery $query) => $this->subQueryToArray($query),
            $parseResult->getSubQueries()
        ));
    }

    private function subQueryToArray(ParseResultSubQuery $query): array
    {
        return [
            'relationFieldPath' => $query->getRelationFieldPath(),
            'targetType' => $query->getTargetType(),
            'targetQuery' => $query->getTargetQuery(),
        ];
    }

    public function testAClassificationStoreKeyIsAskedOfEveryGroupInsteadOfBeingRejected(): void
    {
        // without the store handler this field name does not exist in the mapping and the parser
        // rejects it; with it, the name is an address of its own
        $lexer = new Lexer();
        $lexer->setQuery('technicalAttributes.length = 1111');

        $result = $this->createParser(new KeyPathSet('standard_fields.technicalAttributes', [
            'standard_fields.technicalAttributes.groupA.default.keyA' => '',
            'standard_fields.technicalAttributes.groupB.default.keyA' => '',
        ]))
            ->apply(
                'technicalAttributes.length = 1111',
                $lexer->getTokens(),
                ['index' => ['mappings' => ['properties' => []]]],
                new IndexEntity('AccessoryPart', 'index', null)
            )
            ->parse();

        self::assertSame(
            [
                'nested' => [
                    'path' => 'standard_fields.technicalAttributes',
                    'query' => [
                        'bool' => [
                            'should' => [
                                ['match' => ['standard_fields.technicalAttributes.groupA.default.keyA' => 1111]],
                                ['match' => ['standard_fields.technicalAttributes.groupB.default.keyA' => 1111]],
                            ],
                            'minimum_should_match' => 1,
                        ],
                    ],
                ],
            ],
            $result->getQuery()
        );
    }

    private function createParser(callable|KeyPathSet|null $storeKeyPaths = null): Parser
    {
        $indexEntityService = new IndexEntityService(
            $this->makeEmpty(SearchIndexConfigServiceInterface::class),
            $this->makeEmpty(ElementServiceInterface::class),
        );

        $pqlAdapter = new PqlAdapter(
            $this->makeEmpty(SubQueriesProcessorInterface::class),
            [],
            [],
            []
        );

        return new Parser(
            $pqlAdapter,
            $indexEntityService,
            '',
            [],
            [],
            new ClassificationStorePqlHandler(
                $this->makeEmpty(KeyPathResolverInterface::class, ['resolve' => $storeKeyPaths]),
                new ClassificationStoreQueryBuilder($pqlAdapter)
            )
        );
    }
}
