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

namespace Pimcore\Bundle\GenericDataIndexBundle\Tests\Unit\Service\SearchIndex\ClassificationStore;

use Codeception\Test\Unit;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\InvalidArgumentException;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyLookupInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathResolver;

/**
 * @internal
 */
final class KeyPathResolverTest extends Unit
{
    private const STORE = 'technicalAttributes';

    private const NESTED = 'standard_fields.technicalAttributes';

    public function testResolvesOnePathPerGroupTheKeyIsAssignedTo(): void
    {
        $resolver = $this->resolver(['keyA' => ['default']]);

        $result = $resolver->resolve('AccessoryPart', self::STORE, 'length', null, $this->mapping([
            'groupA' => ['default' => ['keyA' => []]],
            'groupB' => ['default' => ['keyA' => []]],
        ]));

        self::assertNotNull($result);
        self::assertSame(self::NESTED, $result->getNestedPath());
        self::assertSame(
            [
                self::NESTED . '.groupA.default.keyA',
                self::NESTED . '.groupB.default.keyA',
            ],
            $result->getPaths()
        );
    }

    public function testSkipsGroupsThatDoNotDeclareTheKey(): void
    {
        $resolver = $this->resolver(['keyA' => ['default']]);

        $result = $resolver->resolve('AccessoryPart', self::STORE, 'length', null, $this->mapping([
            'groupA' => ['default' => ['keyA' => []]],
            'groupB' => ['default' => ['keyB' => []]],
        ]));

        self::assertNotNull($result);
        self::assertSame([self::NESTED . '.groupA.default.keyA'], $result->getPaths());
    }

    public function testASingleLanguageNodeIsSearchedForAKeyThatIsNotLocalized(): void
    {
        // the mapping declares the key under every language node; configuration says it holds
        // its value under the non-localized one alone, and only that is worth a clause
        $resolver = $this->resolver(['keyA' => ['default']]);

        $result = $resolver->resolve('AccessoryPart', self::STORE, 'length', null, $this->mapping([
            'groupA' => [
                'de' => ['keyA' => []],
                'default' => ['keyA' => []],
                'en' => ['keyA' => []],
                'fr' => ['keyA' => []],
            ],
        ]));

        self::assertNotNull($result);
        self::assertSame([self::NESTED . '.groupA.default.keyA'], $result->getPaths());
    }

    public function testAnExplicitLocaleRestrictsTheSearchToThatLanguageNode(): void
    {
        $resolver = $this->resolver(['keyA' => ['de', 'en']]);

        $result = $resolver->resolve('AccessoryPart', self::STORE, 'length', 'de', $this->mapping([
            'groupA' => ['de' => ['keyA' => []], 'en' => ['keyA' => []]],
        ]));

        self::assertNotNull($result);
        self::assertSame([self::NESTED . '.groupA.de.keyA'], $result->getPaths());
    }

    public function testAnUnknownKeyNameResolvesToNothing(): void
    {
        $resolver = $this->resolver([]);

        self::assertNull(
            $resolver->resolve('AccessoryPart', self::STORE, 'nosuchkey', null, $this->mapping([
                'groupA' => ['default' => ['keyA' => []]],
            ]))
        );
    }

    public function testAKeyNoGroupOfTheSearchedIndexDeclaresResolvesToNothing(): void
    {
        $resolver = $this->resolver(['keyA' => ['default']]);

        self::assertNull(
            $resolver->resolve('AccessoryPart', self::STORE, 'length', null, $this->mapping([
                'groupA' => ['default' => ['keyB' => []]],
            ]))
        );
    }

    public function testTheComparableLeafOfAnObjectValuedKeyIsReported(): void
    {
        $resolver = $this->resolver(['keyA' => ['default']]);

        $result = $resolver->resolve('AccessoryPart', self::STORE, 'length', null, $this->mapping([
            'groupA' => ['default' => ['keyA' => ['unitId' => ['type' => 'text'], 'value' => ['type' => 'double']]]],
        ]));

        self::assertNotNull($result);
        self::assertSame([self::NESTED . '.groupA.default.keyA.value'], $result->getValuePaths());
    }

    /**
     * A name can stand for several key configurations, and they need not be indexed alike: one
     * group's key is a scalar and another's is an object. One suffix chosen for the whole result
     * appends `.value` to the scalar address too, and that branch can then never match.
     */
    public function testTheComparableLeafIsSettledPerAddressRatherThanForTheWholeResult(): void
    {
        $resolver = $this->resolver(['keyA' => ['default']]);

        $result = $resolver->resolve('AccessoryPart', self::STORE, 'length', null, $this->mapping([
            'groupA' => ['default' => ['keyA' => []]],
            'groupB' => ['default' => ['keyA' => ['value' => ['type' => 'double']]]],
        ]));

        self::assertNotNull($result);
        self::assertSame(
            [
                self::NESTED . '.groupA.default.keyA',
                self::NESTED . '.groupB.default.keyA.value',
            ],
            $result->getValuePaths()
        );
    }

    /**
     * The indices behind one alias declare the same group under the same name, so the same address
     * is found once per index. It is one address a query is built against, and counting it twice
     * refuses a search that emits a single field address.
     */
    public function testAnAddressTwoIndicesDeclareIsOneAddressAndCountsOnceAgainstTheLimit(): void
    {
        $resolver = $this->resolver(['keyA' => ['default']], maxPaths: 1);

        $result = $resolver->resolve('AccessoryPart', self::STORE, 'length', null, $this->twoIndicesDeclaring([
            'groupA' => ['default' => ['keyA' => []]],
        ]));

        self::assertNotNull($result);
        self::assertSame([self::NESTED . '.groupA.default.keyA'], $result->getPaths());
    }

    public function testAKeyOccupyingMoreAddressesThanAQueryMayHoldIsRejected(): void
    {
        $groups = [];
        for ($i = 0; $i < 4; ++$i) {
            $groups['group' . $i] = ['default' => ['keyA' => []]];
        }

        $resolver = $this->resolver(['keyA' => ['default']], maxPaths: 3);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/length.*4.*3/');

        $resolver->resolve('AccessoryPart', self::STORE, 'length', null, $this->mapping($groups));
    }

    /**
     * A sub-modifier carries the key segment in its own field name, the way
     * {@see \Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\ClassificationStoreFilter}
     * is given it, so the filter layer needs the address of the language node above the key.
     */
    public function testTheLanguageNodesTheKeyLivesUnderAreReportedForTheFilterLayer(): void
    {
        $resolver = $this->resolver(['keyA' => ['default']]);

        $result = $resolver->resolve('AccessoryPart', self::STORE, 'length', null, $this->mapping([
            'groupA' => ['default' => ['keyA' => []]],
            'groupB' => ['default' => ['keyA' => []]],
        ]));

        self::assertNotNull($result);
        self::assertSame(
            [self::NESTED . '.groupA.default', self::NESTED . '.groupB.default'],
            $result->getPrefixes()
        );
    }

    /**
     * A caller that already holds the key's index segment - Studio resolves one from the key id
     * before it builds a sub-modifier - addresses it directly, with no name to look up and no
     * ambiguity about which key of the store was meant.
     */
    public function testAKeyAlreadyResolvedToASegmentNeedsNoNameLookup(): void
    {
        $resolver = $this->resolver([], maxPaths: 512);

        $result = $resolver->resolveBySegment(self::STORE, 'keyA', 'default', $this->mapping([
            'groupA' => ['default' => ['keyA' => []]],
            'groupB' => ['default' => ['keyA' => []]],
            'groupC' => ['default' => ['keyB' => []]],
        ]));

        self::assertNotNull($result);
        self::assertSame(
            [self::NESTED . '.groupA.default', self::NESTED . '.groupB.default'],
            $result->getPrefixes()
        );
    }

    public function testASegmentNoGroupDeclaresResolvesToNothing(): void
    {
        $resolver = $this->resolver([]);

        self::assertNull($resolver->resolveBySegment(self::STORE, 'keyA', 'default', $this->mapping([
            'groupA' => ['default' => ['keyB' => []]],
        ])));
    }

    public function testASegmentIsCappedLikeAName(): void
    {
        $groups = [];
        for ($i = 0; $i < 4; ++$i) {
            $groups['group' . $i] = ['default' => ['keyA' => []]];
        }

        $resolver = $this->resolver([], maxPaths: 3);

        $this->expectException(InvalidArgumentException::class);

        $resolver->resolveBySegment(self::STORE, 'keyA', 'default', $this->mapping($groups));
    }

    private function resolver(array $segmentsWithLocales, int $maxPaths = 512): KeyPathResolver
    {
        return new KeyPathResolver(
            $this->makeEmpty(KeyLookupInterface::class, [
                'findSegmentsWithLocales' => $segmentsWithLocales,
            ]),
            $maxPaths
        );
    }

    /** The same groups declared by two physical indices, as one alias's mappings read. */
    private function twoIndicesDeclaring(array $groups): array
    {
        $index = $this->mapping($groups)['index_name'];

        return ['index_one' => $index, 'index_two' => $index];
    }

    /** Builds the `[indexName => ['mappings' => …]]` shape the index mapping service returns. */
    private function mapping(array $groups, string $type = 'nested'): array
    {
        $groupProperties = [];
        foreach ($groups as $group => $locales) {
            $localeProperties = [];
            foreach ($locales as $locale => $keys) {
                $keyProperties = [];
                foreach ($keys as $key => $subFields) {
                    $keyProperties[$key] = $subFields === []
                        ? ['type' => 'text']
                        : ['properties' => $subFields];
                }

                $localeProperties[$locale] = ['properties' => $keyProperties];
            }

            $groupProperties[$group] = ['properties' => $localeProperties];
        }

        return [
            'index_name' => [
                'mappings' => [
                    'properties' => [
                        'standard_fields' => [
                            'properties' => [
                                self::STORE => ['type' => $type, 'properties' => $groupProperties],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
