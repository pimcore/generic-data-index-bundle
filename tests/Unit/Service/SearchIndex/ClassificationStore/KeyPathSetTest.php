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
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathSet;

/**
 * A language node holds as many key paths as the addressed name stands for keys there. Paths and
 * nodes are therefore not two lists of the same length, and a caller that needs both must read
 * them paired.
 *
 * Each address carries its own comparable leaf, because the key configurations one name stands
 * for need not be indexed alike.
 *
 * @internal
 */
final class KeyPathSetTest extends Unit
{
    private const NESTED = 'standard_fields.store';

    public function testEveryKeyOfALanguageNodeIsKeptUnderThatNode(): void
    {
        $set = new KeyPathSet(self::NESTED, [
            self::NESTED . '.dimensions.default.keyA' => '',
            self::NESTED . '.dimensions.default.keyB' => '',
            self::NESTED . '.rims.default.keyA' => '',
        ]);

        self::assertSame(
            [
                self::NESTED . '.dimensions.default' => [
                    self::NESTED . '.dimensions.default.keyA',
                    self::NESTED . '.dimensions.default.keyB',
                ],
                self::NESTED . '.rims.default' => [self::NESTED . '.rims.default.keyA'],
            ],
            $set->getPathsByPrefix()
        );
    }

    /**
     * The set is keyed by address, so an address two of the searched indices declare cannot be
     * carried twice - and the comparable leaf of one address says nothing about the next.
     */
    public function testEachAddressCarriesItsOwnComparableLeaf(): void
    {
        $set = new KeyPathSet(self::NESTED, [
            self::NESTED . '.dimensions.default.keyA' => '.value',
            self::NESTED . '.rims.default.keyA' => '',
        ]);

        self::assertSame(
            [
                self::NESTED . '.dimensions.default.keyA.value',
                self::NESTED . '.rims.default.keyA',
            ],
            $set->getValuePaths()
        );
    }

    public function testTheLanguageNodesAreTheKeysOfThatPairing(): void
    {
        $set = new KeyPathSet(self::NESTED, [
            self::NESTED . '.dimensions.default.keyA' => '',
            self::NESTED . '.dimensions.default.keyB' => '',
            self::NESTED . '.rims.default.keyA' => '',
        ]);

        self::assertSame(
            [self::NESTED . '.dimensions.default', self::NESTED . '.rims.default'],
            $set->getPrefixes()
        );
    }
}
