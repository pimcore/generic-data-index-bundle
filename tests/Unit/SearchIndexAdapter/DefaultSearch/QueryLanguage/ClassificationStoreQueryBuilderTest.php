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

namespace Pimcore\Bundle\GenericDataIndexBundle\Tests\Unit\SearchIndexAdapter\DefaultSearch\QueryLanguage;

use Codeception\Test\Unit;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\QueryLanguage\QueryTokenType;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage\ClassificationStoreQueryBuilder;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage\PqlAdapter;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage\SubQueriesProcessorInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathSet;

/**
 * A key spanning several groups is one question asked of several addresses, so a negative
 * operator has to negate the answer and not each address: `must_not` belongs outside the
 * disjunction, where "no group holds this value" is what it means, and not inside it, where
 * every object holding the value in one group satisfies it through all the others.
 *
 * @internal
 */
final class ClassificationStoreQueryBuilderTest extends Unit
{
    private const NESTED = 'standard_fields.store';

    private const PATH_A = 'standard_fields.store.groupA.default.keyA';

    private const PATH_B = 'standard_fields.store.groupB.default.keyA';

    public function testEqualityAsksEveryGroupAndTakesAnyOfThem(): void
    {
        self::assertSame(
            [
                'nested' => [
                    'path' => self::NESTED,
                    'query' => [
                        'bool' => [
                            'should' => [
                                ['match' => [self::PATH_A => 1111]],
                                ['match' => [self::PATH_B => 1111]],
                            ],
                            'minimum_should_match' => 1,
                        ],
                    ],
                ],
            ],
            $this->build(QueryTokenType::T_EQ, 1111)
        );
    }

    public function testInequalityNegatesTheWholeDisjunctionRatherThanEachGroup(): void
    {
        $positive = $this->build(QueryTokenType::T_EQ, 1111);

        self::assertSame(['bool' => ['must_not' => $positive]], $this->build(QueryTokenType::T_NEQ, 1111));
    }

    public function testNotLikeNegatesTheWholeDisjunctionRatherThanEachGroup(): void
    {
        $positive = $this->build(QueryTokenType::T_LIKE, 'red*');

        self::assertSame(['bool' => ['must_not' => $positive]], $this->build(QueryTokenType::T_NOT_LIKE, 'red*'));
    }

    public function testIsNullMeansNoGroupHoldsAValue(): void
    {
        self::assertSame(
            [
                'bool' => [
                    'must_not' => [
                        'nested' => [
                            'path' => self::NESTED,
                            'query' => [
                                'bool' => [
                                    'should' => [
                                        ['exists' => ['field' => self::PATH_A]],
                                        ['exists' => ['field' => self::PATH_B]],
                                    ],
                                    'minimum_should_match' => 1,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            $this->build(QueryTokenType::T_EQ, QueryTokenType::T_NULL)
        );
    }

    public function testIsNotNullMeansSomeGroupHoldsAValue(): void
    {
        $isNull = $this->build(QueryTokenType::T_EQ, QueryTokenType::T_NULL);

        self::assertSame($isNull['bool']['must_not'], $this->build(QueryTokenType::T_NEQ, QueryTokenType::T_NULL));
    }

    public function testIsEmptyMeansNoGroupHoldsANonEmptyValue(): void
    {
        $nonEmptyInA = [
            'bool' => [
                'must' => ['exists' => ['field' => self::PATH_A]],
                'must_not' => ['match' => [self::PATH_A => '']],
            ],
        ];

        $result = $this->build(QueryTokenType::T_EQ, QueryTokenType::T_EMPTY);

        self::assertSame($nonEmptyInA, $result['bool']['must_not']['nested']['query']['bool']['should'][0]);
        self::assertArrayHasKey('must_not', $result['bool']);
    }

    private function build(QueryTokenType $operator, mixed $value): array
    {
        $builder = new ClassificationStoreQueryBuilder(
            new PqlAdapter($this->makeEmpty(SubQueriesProcessorInterface::class), [], [], [])
        );

        return $builder->build($operator, new KeyPathSet(self::NESTED, [self::PATH_A => '', self::PATH_B => '']), $value);
    }
}
