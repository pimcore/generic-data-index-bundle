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
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\IndexSegmentServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyLocaleServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyLookup;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyLookupListingFactoryInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\LanguageServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;

/**
 * @internal
 */
final class KeyLookupTest extends Unit
{
    private const STORE_FIELD = 'technicalAttributes';

    public function testAKeyNameResolvesToItsIndexSegmentAndLanguageNodes(): void
    {
        $result = $this->lookup()->findSegmentsWithLocales('AccessoryPart', self::STORE_FIELD, 'length');

        self::assertSame(['SEG3' => ['default']], $result);
    }

    /**
     * The entity name of a class index is not a class name - it is the index name with the prefix
     * stripped - so the lookup hands on whatever the search named and leaves resolving it to the
     * factory, which is where that knowledge sits.
     */
    public function testTheEntityNameIsHandedToTheFactoryUnchanged(): void
    {
        $seen = null;
        $lookup = $this->lookup($seen);

        $lookup->findSegmentsWithLocales('data-object_accessorypart', self::STORE_FIELD, 'length');

        self::assertSame('data-object_accessorypart', $seen);
    }

    public function testAFieldThatIsNoClassificationStoreResolvesToNothing(): void
    {
        self::assertSame([], $this->lookup()->findSegmentsWithLocales('AccessoryPart', 'someOtherField', 'length'));
    }

    public function testAnUnknownClassResolvesToNothing(): void
    {
        self::assertSame([], $this->lookup()->findSegmentsWithLocales('NoSuchClass', self::STORE_FIELD, 'length'));
    }

    private function lookup(?string &$seenName = null): KeyLookup
    {
        $storeField = new Classificationstore();
        $storeField->setName(self::STORE_FIELD);
        $storeField->setStoreId(1);

        $classDefinition = new ClassDefinition();
        $classDefinition->setName('AccessoryPart');
        $classDefinition->setFieldDefinitions([self::STORE_FIELD => $storeField]);

        $keyConfig = new KeyConfig();
        $keyConfig->setId(3);

        return new KeyLookup(
            $this->makeEmpty(KeyLookupListingFactoryInterface::class, [
                'findClassDefinitionByName' => static function (string $name) use (
                    $classDefinition,
                    &$seenName
                ): ?ClassDefinition {
                    $seenName = $name;

                    return $name === 'AccessoryPart' ? $classDefinition : null;
                },
                'findKeyConfigs' => [$keyConfig],
            ]),
            $this->makeEmpty(IndexSegmentServiceInterface::class, ['getKeySegment' => 'SEG3']),
            $this->makeEmpty(KeyLocaleServiceInterface::class, ['getLocalesForKey' => ['default']]),
            $this->makeEmpty(LanguageServiceInterface::class, ['getValidLanguages' => ['de', 'en']]),
        );
    }
}
