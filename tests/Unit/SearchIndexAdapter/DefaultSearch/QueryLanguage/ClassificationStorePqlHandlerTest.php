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
use Pimcore\Bundle\GenericDataIndexBundle\Model\SearchIndex\IndexEntity;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage\ClassificationStorePqlHandler;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage\ClassificationStoreQueryBuilder;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage\PqlAdapter;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage\SubQueriesProcessorInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathResolverInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathSet;

/**
 * @internal
 */
final class ClassificationStorePqlHandlerTest extends Unit
{
    public function testAKeyNameIsSplitIntoStoreFieldAndKey(): void
    {
        $seen = [];
        $handler = $this->handler($seen, new KeyPathSet('nested', ['nested.g.default.k' => '']));

        $handler->tryResolve('technicalAttributes.length', [], $this->entity());

        self::assertSame(['AccessoryPart', 'technicalAttributes', 'length', null], $seen);
    }

    public function testAThirdSegmentIsTakenAsTheLanguageNode(): void
    {
        $seen = [];
        $handler = $this->handler($seen, new KeyPathSet('nested', ['nested.g.de.k' => '']));

        $handler->tryResolve('technicalAttributes.length.de', [], $this->entity());

        self::assertSame(['AccessoryPart', 'technicalAttributes', 'length', 'de'], $seen);
    }

    public function testAFieldNameThatIsNotAStoreKeyIsLeftToTheOrdinaryResolution(): void
    {
        $seen = [];
        $handler = $this->handler($seen, null);

        self::assertNull(
            $handler->tryResolve('technicalAttributes.nosuchkey', [], $this->entity())
        );
    }

    public function testASingleSegmentFieldNameIsNeverAStoreKey(): void
    {
        $seen = [];
        $handler = $this->handler($seen, new KeyPathSet('nested', ['nested.g.default.k' => '']));

        self::assertNull($handler->tryResolve('id', [], $this->entity()));
        self::assertSame([], $seen, 'the resolver must not even be asked');
    }

    public function testAFullyQualifiedIndexPathIsNeverAStoreKey(): void
    {
        $seen = [];
        $handler = $this->handler($seen, new KeyPathSet('nested', ['nested.g.default.k' => '']));

        self::assertNull($handler->tryResolve(
            'standard_fields.technicalAttributes.group.default.key.value',
            [],
            $this->entity()
        ));
        self::assertSame([], $seen, 'the resolver must not even be asked');
    }

    public function testWithoutAnEntityThereIsNoClassToResolveTheKeyAgainst(): void
    {
        $seen = [];
        $handler = $this->handler($seen, new KeyPathSet('nested', ['nested.g.default.k' => '']));

        self::assertNull($handler->tryResolve('technicalAttributes.length', [], null));
        self::assertSame([], $seen, 'the resolver must not even be asked');
    }

    private function handler(array &$seen, ?KeyPathSet $result): ClassificationStorePqlHandler
    {
        $resolver = $this->makeEmpty(KeyPathResolverInterface::class, [
            'resolve' => function (
                string $className,
                string $storeField,
                string $keyName,
                ?string $locale
            ) use (&$seen, $result): ?KeyPathSet {
                $seen = [$className, $storeField, $keyName, $locale];

                return $result;
            },
        ]);

        return new ClassificationStorePqlHandler(
            $resolver,
            new ClassificationStoreQueryBuilder(
                new PqlAdapter($this->makeEmpty(SubQueriesProcessorInterface::class), [], [], [])
            )
        );
    }

    private function entity(): IndexEntity
    {
        return new IndexEntity('AccessoryPart', 'pimcore_data-object_accessorypart', null);
    }
}
