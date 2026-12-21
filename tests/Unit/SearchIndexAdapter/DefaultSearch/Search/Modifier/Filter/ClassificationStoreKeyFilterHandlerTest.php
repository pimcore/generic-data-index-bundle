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

namespace Pimcore\Bundle\GenericDataIndexBundle\Tests\Unit\SearchIndexAdapter\DefaultSearch\Search\Modifier\Filter;

use Codeception\Test\Unit;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\Search\ClassificationStoreGroupScope;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\DefaultSearchInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Modifier\SearchModifierContext;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Query\AsSubQueryInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Query\QueryInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Interfaces\SearchInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\Basic\BooleanFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\ClassificationStoreKeyFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\MultiSelectFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\NumberRangeFilter;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\Search\Modifier\Filter\BasicFilters;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\Search\Modifier\Filter\FieldTypeFilters;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\Search\Modifier\Filter\NestedTypeFilters;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\Search\Modifier\FullTextSearch\FullTextSearchHandlers;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\MappedFieldPathServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\SearchKeyPathResolverInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\SearchPqlFieldNameTransformationServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathSet;

/**
 * A key spanning several groups is one question asked of several addresses, and a filter carrying
 * several conditions asks all of them of the SAME address: a quantity value whose value condition
 * holds in one group and whose unit condition holds in another is not a match, because no single
 * group holds a value that satisfies the filter.
 *
 * The scope then says how many groups have to answer. ANY takes one matching group. ALL lets no
 * group that holds a value fail, and ignores the groups that hold none - keys are assigned far
 * more widely than they are filled - with a guard that some group holds one at all.
 *
 * @internal
 */
final class ClassificationStoreKeyFilterHandlerTest extends Unit
{
    private const NESTED = 'standard_fields.store';

    private const PREFIX_A = 'standard_fields.store.dimensions.default';

    private const PREFIX_B = 'standard_fields.store.rims.default';

    private const KEY_SEGMENT = 'keyA';

    /** A second key of the same group, which one key name can also stand for. */
    private const OTHER_KEY_SEGMENT = 'keyB';

    private const KEY_NAME = 'length';

    private const PATH_A = self::PREFIX_A . '.' . self::KEY_SEGMENT;

    private const OTHER_PATH_A = self::PREFIX_A . '.' . self::OTHER_KEY_SEGMENT;

    public function testSeveralConditionsAreAndedWithinEachGroupRatherThanAcrossGroups(): void
    {
        $filter = ClassificationStoreKeyFilter::bySegment(
            'store',
            self::KEY_SEGMENT,
            [
                new NumberRangeFilter(self::KEY_SEGMENT . '.value', max: 400),
                new MultiSelectFilter(self::KEY_SEGMENT . '.unit', ['mm']),
            ]
        );

        self::assertSame(
            [
                'nested' => [
                    'path' => self::NESTED,
                    'query' => [
                        'bool' => [
                            'should' => [
                                ['bool' => ['must' => [
                                    $this->expectedRange(self::PREFIX_A),
                                    $this->expectedTerms(self::PREFIX_A),
                                ]]],
                                ['bool' => ['must' => [
                                    $this->expectedRange(self::PREFIX_B),
                                    $this->expectedTerms(self::PREFIX_B),
                                ]]],
                            ],
                            'minimum_should_match' => 1,
                        ],
                    ],
                ],
            ],
            $this->handle($filter)
        );
    }

    public function testASingleConditionStaysABareSubQueryInTheDisjunction(): void
    {
        $filter = ClassificationStoreKeyFilter::bySegment(
            'store',
            self::KEY_SEGMENT,
            new NumberRangeFilter(self::KEY_SEGMENT . '.value', max: 400)
        );

        self::assertSame(
            [
                'nested' => [
                    'path' => self::NESTED,
                    'query' => [
                        'bool' => [
                            'should' => [
                                $this->expectedRange(self::PREFIX_A),
                                $this->expectedRange(self::PREFIX_B),
                            ],
                            'minimum_should_match' => 1,
                        ],
                    ],
                ],
            ],
            $this->handle($filter)
        );
    }

    public function testASingleConditionPassedAsAOneElementListIsTheSameQuery(): void
    {
        $single = ClassificationStoreKeyFilter::bySegment(
            'store',
            self::KEY_SEGMENT,
            new NumberRangeFilter(self::KEY_SEGMENT . '.value', max: 400)
        );
        $asList = ClassificationStoreKeyFilter::bySegment(
            'store',
            self::KEY_SEGMENT,
            [new NumberRangeFilter(self::KEY_SEGMENT . '.value', max: 400)]
        );

        self::assertSame($this->handle($single), $this->handle($asList));
    }

    public function testAValueHeldByAnotherGroupCannotAnswerForAGroupThatFails(): void
    {
        $filter = ClassificationStoreKeyFilter::bySegment(
            'store',
            self::KEY_SEGMENT,
            new BooleanFilter(self::KEY_SEGMENT, true),
            null,
            ClassificationStoreGroupScope::ALL
        );

        self::assertSame(
            [
                'bool' => [
                    'filter' => $this->expectedNested([
                        $this->expectedExists(self::PREFIX_A),
                        $this->expectedExists(self::PREFIX_B),
                    ]),
                    'must_not' => $this->expectedNested([
                        $this->expectedFailingGroup(self::PREFIX_A),
                        $this->expectedFailingGroup(self::PREFIX_B),
                    ]),
                ],
            ],
            $this->handle($filter)
        );
    }

    public function testAllOverASingleGroupAsksThatGroupAlone(): void
    {
        $filter = ClassificationStoreKeyFilter::bySegment(
            'store',
            self::KEY_SEGMENT,
            new BooleanFilter(self::KEY_SEGMENT, true),
            null,
            ClassificationStoreGroupScope::ALL
        );

        self::assertSame(
            [
                'bool' => [
                    'filter' => $this->expectedNested([$this->expectedExists(self::PREFIX_A)]),
                    'must_not' => $this->expectedNested([$this->expectedFailingGroup(self::PREFIX_A)]),
                ],
            ],
            $this->handle($filter, [self::PREFIX_A . '.' . self::KEY_SEGMENT])
        );
    }

    public function testEveryConditionOfAGroupIsAskedOfThatGroupUnderAllAsWell(): void
    {
        $filter = ClassificationStoreKeyFilter::bySegment(
            'store',
            self::KEY_SEGMENT,
            [
                new NumberRangeFilter(self::KEY_SEGMENT . '.value', max: 400),
                new MultiSelectFilter(self::KEY_SEGMENT . '.unit', ['mm']),
            ],
            null,
            ClassificationStoreGroupScope::ALL
        );

        $conjunction = ['bool' => ['must' => [
            $this->expectedRange(self::PREFIX_A),
            $this->expectedTerms(self::PREFIX_A),
        ]]];

        $failingGroup = ['bool' => [
            'must' => [$this->expectedExists(self::PREFIX_A)],
            'must_not' => [$conjunction],
        ]];

        self::assertSame(
            ['bool' => ['should' => [$failingGroup], 'minimum_should_match' => 1]],
            $this->handle($filter, [self::PREFIX_A . '.' . self::KEY_SEGMENT])['bool']['must_not']['nested']['query']
        );
    }

    public function testEveryKeyOfAGroupCountsAsThatGroupHoldingAValue(): void
    {
        $filter = ClassificationStoreKeyFilter::bySegment(
            'store',
            self::KEY_SEGMENT,
            new BooleanFilter(self::KEY_SEGMENT, true),
            null,
            ClassificationStoreGroupScope::ALL
        );

        // A name can stand for several keys of one group, so a group's paths outnumber its prefixes:
        // the two lists must not be zipped, they must be paired.
        $query = $this->handle($filter, [
            self::PREFIX_A . '.' . self::KEY_SEGMENT,
            self::OTHER_PATH_A,
            self::PREFIX_B . '.' . self::KEY_SEGMENT,
        ]);

        self::assertSame(
            [
                ['bool' => [
                    'should' => [
                        ['exists' => ['field' => self::PREFIX_A . '.' . self::KEY_SEGMENT]],
                        ['exists' => ['field' => self::OTHER_PATH_A]],
                    ],
                    'minimum_should_match' => 1,
                ]],
                $this->expectedExists(self::PREFIX_B),
            ],
            $query['bool']['filter']['nested']['query']['bool']['should']
        );
    }

    /**
     * A name can stand for several keys of one group, and the condition has to be asked of each
     * address it resolved to. Rendered once against the language node, it carries the single key
     * the caller named in the sub-modifier's own field name and can never match the other - while
     * the "holds a value" half of the ALL scope already sees it, so the two halves disagree.
     */
    public function testANameStandingForTwoKeysOfOneGroupIsAskedOfBothOfThem(): void
    {
        $filter = ClassificationStoreKeyFilter::byName('store', self::KEY_NAME, new BooleanFilter(self::KEY_NAME, true));

        self::assertSame(
            $this->expectedNested([
                $this->expectedAnyOf([
                    $this->expectedTerm(self::PATH_A),
                    $this->expectedTerm(self::OTHER_PATH_A),
                ]),
            ]),
            $this->handle($filter, [self::PATH_A, self::OTHER_PATH_A])
        );
    }

    public function testUnderAllAGroupIsJudgedOnEveryKeyItsValueGuardCovers(): void
    {
        $filter = ClassificationStoreKeyFilter::byName(
            'store',
            self::KEY_NAME,
            new BooleanFilter(self::KEY_NAME, true),
            null,
            ClassificationStoreGroupScope::ALL
        );

        $query = $this->handle($filter, [self::PATH_A, self::OTHER_PATH_A]);

        $holdsAValue = $this->expectedAnyOf([
            ['exists' => ['field' => self::PATH_A]],
            ['exists' => ['field' => self::OTHER_PATH_A]],
        ]);
        $matches = $this->expectedAnyOf([
            $this->expectedTerm(self::PATH_A),
            $this->expectedTerm(self::OTHER_PATH_A),
        ]);

        self::assertSame(
            [['bool' => ['must' => [$holdsAValue], 'must_not' => [$matches]]]],
            $query['bool']['must_not']['nested']['query']['bool']['should']
        );
    }

    public function testTheDefaultScopeIsAnyGroup(): void
    {
        $filter = ClassificationStoreKeyFilter::bySegment(
            'store',
            self::KEY_SEGMENT,
            new NumberRangeFilter(self::KEY_SEGMENT . '.value', max: 400)
        );

        self::assertSame(ClassificationStoreGroupScope::ANY, $filter->getGroupScope());
        self::assertSame(
            $this->expectedNested([
                $this->expectedRange(self::PREFIX_A),
                $this->expectedRange(self::PREFIX_B),
            ]),
            $this->handle($filter)
        );
    }

    /**
     * The disjunction over the groups, inside the one nested clause they share.
     */
    private function expectedNested(array $branches): array
    {
        return [
            'nested' => [
                'path' => self::NESTED,
                'query' => ['bool' => ['should' => $branches, 'minimum_should_match' => 1]],
            ],
        ];
    }

    /** The disjunction over whatever is listed, which is how the handler ORs branches. */
    private function expectedAnyOf(array $branches): array
    {
        return ['bool' => ['should' => $branches, 'minimum_should_match' => 1]];
    }

    private function expectedTerm(string $path): array
    {
        return ['term' => [$path => true]];
    }

    private function expectedExists(string $prefix): array
    {
        return ['exists' => ['field' => $prefix . '.' . self::KEY_SEGMENT]];
    }

    /**
     * A group that holds a value for the key and does not match it, which is what excludes the element.
     */
    private function expectedFailingGroup(string $prefix): array
    {
        return [
            'bool' => [
                'must' => [$this->expectedExists($prefix)],
                'must_not' => [['term' => [$prefix . '.' . self::KEY_SEGMENT => true]]],
            ],
        ];
    }

    private function expectedRange(string $prefix): array
    {
        return ['range' => [$prefix . '.' . self::KEY_SEGMENT . '.value' => ['gt' => null, 'lt' => 400]]];
    }

    private function expectedTerms(string $prefix): array
    {
        return ['terms' => [$prefix . '.' . self::KEY_SEGMENT . '.unit' => ['mm']]];
    }

    /**
     * Runs the handler and returns the one query it emitted, as the engine would see it.
     *
     * @param list<string>|null $keyPaths the addresses the key resolves to, defaulting to one per group
     */
    private function handle(ClassificationStoreKeyFilter $filter, ?array $keyPaths = null): array
    {
        $queries = [];
        $adapterSearch = $this->createMock(DefaultSearchInterface::class);
        $adapterSearch
            ->method('addQuery')
            ->willReturnCallback(
                function (?QueryInterface $query = null) use (&$queries, $adapterSearch): DefaultSearchInterface {
                    $queries[] = $query;

                    return $adapterSearch;
                }
            );

        $this->buildHandler($keyPaths)->handleClassificationStoreKeyFilter(
            $filter,
            new SearchModifierContext($adapterSearch, $this->createMock(SearchInterface::class))
        );

        self::assertCount(1, $queries);
        $query = $queries[0];

        return $query instanceof AsSubQueryInterface ? $query->toArrayAsSubQuery() : $query->toArray(true);
    }

    /**
     * @param list<string>|null $keyPaths
     */
    private function buildHandler(?array $keyPaths): NestedTypeFilters
    {
        $fieldNameTransformation = $this->createMock(SearchPqlFieldNameTransformationServiceInterface::class);
        $fieldNameTransformation->method('transformFieldnameForSearch')->willReturnArgument(1);

        $paths = $keyPaths ?? [
            self::PREFIX_A . '.' . self::KEY_SEGMENT,
            self::PREFIX_B . '.' . self::KEY_SEGMENT,
        ];

        $keyPathResolver = $this->createMock(SearchKeyPathResolverInterface::class);
        $keyPathResolver->method('resolveForSearch')->willReturn(new KeyPathSet(
            self::NESTED,
            array_fill_keys($paths, '')
        ));

        return new NestedTypeFilters(
            new BasicFilters($fieldNameTransformation),
            new FieldTypeFilters($fieldNameTransformation),
            new FullTextSearchHandlers($fieldNameTransformation),
            $this->createMock(MappedFieldPathServiceInterface::class),
            $keyPathResolver
        );
    }
}
