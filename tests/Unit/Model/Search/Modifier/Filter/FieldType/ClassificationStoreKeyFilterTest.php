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

namespace Pimcore\Bundle\GenericDataIndexBundle\Tests\Unit\Model\Search\Modifier\Filter\FieldType;

use Codeception\Test\Unit;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\Search\ClassificationStoreGroupScope;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\InvalidArgumentException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\Basic\IdFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\ClassificationStoreKeyFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\MultiSelectFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\NumberRangeFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\FullTextSearch\WildcardSearch;

/**
 * A key is addressed either by the name a person knows it under, or by the index segment a caller
 * that resolved it already holds. The two are not interchangeable - a name is looked up and may
 * stand for several keys, a segment is the address itself - so the filter records which it was
 * given rather than guessing from the string.
 *
 * A filter may also carry several conditions at once, which the handler asks of one group together.
 *
 * @internal
 */
final class ClassificationStoreKeyFilterTest extends Unit
{
    public function testAKeyAddressedByNameReportsOnlyAName(): void
    {
        $filter = ClassificationStoreKeyFilter::byName('store', 'length', $this->subModifier());

        self::assertSame('length', $filter->getKeyName());
        self::assertNull($filter->getKeySegment());
    }

    public function testAKeyAddressedBySegmentReportsOnlyASegment(): void
    {
        $filter = ClassificationStoreKeyFilter::bySegment('store', '01M7SEG', $this->subModifier());

        self::assertSame('01M7SEG', $filter->getKeySegment());
        self::assertNull($filter->getKeyName());
    }

    public function testTheLanguageNodeDefaultsToEveryNodeTheKeyIsIndexedUnder(): void
    {
        self::assertNull(ClassificationStoreKeyFilter::byName('store', 'length', $this->subModifier())->getLocale());
    }

    public function testTheLanguageNodeIsKeptWhenOneIsGiven(): void
    {
        $filter = ClassificationStoreKeyFilter::bySegment('store', '01M7SEG', $this->subModifier(), 'de');

        self::assertSame('de', $filter->getLocale());
    }

    public function testOneSubModifierIsReportedAsAOneElementList(): void
    {
        $subModifier = $this->subModifier();

        $filter = ClassificationStoreKeyFilter::byName('store', 'length', $subModifier);

        self::assertSame([$subModifier], $filter->getSubModifiers());
        self::assertSame($subModifier, $filter->getSubModifier());
    }

    public function testEverySubModifierOfAListIsKeptInOrder(): void
    {
        $value = new NumberRangeFilter('01M7SEG.value', max: 400);
        $unit = new MultiSelectFilter('01M7SEG.unit', ['mm']);

        $filter = ClassificationStoreKeyFilter::bySegment('store', '01M7SEG', [$value, $unit]);

        self::assertSame([$value, $unit], $filter->getSubModifiers());
    }

    public function testOneMatchingGroupIsEnoughUnlessTheCallerSaysOtherwise(): void
    {
        $filter = ClassificationStoreKeyFilter::byName('store', 'length', $this->subModifier());

        self::assertSame(ClassificationStoreGroupScope::ANY, $filter->getGroupScope());
    }

    public function testTheGroupScopeIsKeptWhenOneIsGiven(): void
    {
        $filter = ClassificationStoreKeyFilter::bySegment(
            'store',
            '01M7SEG',
            $this->subModifier(),
            'de',
            ClassificationStoreGroupScope::ALL
        );

        self::assertSame(ClassificationStoreGroupScope::ALL, $filter->getGroupScope());
    }

    public function testAFilterWithoutAConditionIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ClassificationStoreKeyFilter::byName('store', 'length', []);
    }

    public function testASubModifierTheFilterCannotRenderIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ClassificationStoreKeyFilter::byName('store', 'length', [$this->subModifier(), new IdFilter(1)]);
    }

    private function subModifier(): WildcardSearch
    {
        return new WildcardSearch('01M7SEG', 'red*');
    }
}
