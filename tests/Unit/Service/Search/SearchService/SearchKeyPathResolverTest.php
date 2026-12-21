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

namespace Pimcore\Bundle\GenericDataIndexBundle\Tests\Unit\Service\Search\SearchService;

use Codeception\Test\Unit;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\InvalidArgumentException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Asset\AssetSearch;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\DataObject\DataObjectSearch;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\IndexNameResolverInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\SearchKeyPathResolver;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\CachedSearchIndexMappingServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathResolverInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathSet;
use Pimcore\Model\DataObject\ClassDefinition;

/**
 * A key addressed by its name is looked up in the store of one class, so the search has to name
 * one. A search that names none reads the global alias, which is not a class: the lookup then
 * finds no key configuration, and the filter used to answer the empty result as if the key were
 * simply not indexed. That answer is indistinguishable from a real miss, so the caller is told
 * instead.
 *
 * A key addressed by its index segment reads no configuration at all and needs no class.
 *
 * @internal
 */
final class SearchKeyPathResolverTest extends Unit
{
    private const STORE = 'technicalAttributes';

    private const NESTED = 'standard_fields.technicalAttributes';

    public function testAKeyNamedOnASearchThatNamesNoClassIsRefusedRatherThanAnsweredEmpty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/length/');

        $this->resolver()->resolveForSearch(new DataObjectSearch(), self::STORE, 'length', null, null);
    }

    public function testAKeyNamedOnASearchOfAnotherElementTypeIsRefusedToo(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->resolver()->resolveForSearch(new AssetSearch(), self::STORE, 'length', null, null);
    }

    public function testAKeyNamedOnAClassScopedSearchIsLookedUpInThatClass(): void
    {
        $seen = null;
        $resolver = $this->resolver($seen);

        $result = $resolver->resolveForSearch($this->searchForClass('AccessoryPart'), self::STORE, 'length', null, null);

        self::assertSame('AccessoryPart', $seen);
        self::assertNotNull($result);
    }

    public function testAKeyAddressedBySegmentNeedsNoClass(): void
    {
        $seen = null;

        $result = $this->resolver($seen)->resolveForSearch(new DataObjectSearch(), self::STORE, null, 'keyA', null);

        self::assertNull($seen);
        self::assertNotNull($result);
    }

    public function testASearchAddressingNeitherResolvesToNothing(): void
    {
        self::assertNull(
            $this->resolver()->resolveForSearch(new DataObjectSearch(), self::STORE, null, null, null)
        );
    }

    private function searchForClass(string $className): DataObjectSearch
    {
        return (new DataObjectSearch())->setClassDefinition((new ClassDefinition())->setName($className));
    }

    /**
     * @param string|null $seenClassName receives the class name the key lookup was asked about
     */
    private function resolver(?string &$seenClassName = null): SearchKeyPathResolver
    {
        $keyPathSet = new KeyPathSet(self::NESTED, [self::NESTED . '.groupA.default.keyA' => '']);

        $keyPathResolver = $this->createMock(KeyPathResolverInterface::class);
        $keyPathResolver
            ->method('resolve')
            ->willReturnCallback(
                function (string $className) use (&$seenClassName, $keyPathSet): KeyPathSet {
                    $seenClassName = $className;

                    return $keyPathSet;
                }
            );
        $keyPathResolver->method('resolveBySegment')->willReturn($keyPathSet);

        return new SearchKeyPathResolver(
            $this->makeEmpty(IndexNameResolverInterface::class, ['resolveIndexName' => 'pimcore_data-object']),
            $this->makeEmpty(CachedSearchIndexMappingServiceInterface::class, ['getMapping' => []]),
            $keyPathResolver
        );
    }
}
