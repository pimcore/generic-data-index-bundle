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

namespace Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore;

/**
 * Answers which index segments a classification store key is addressed by, and which language
 * nodes each of them is indexed under. It is the only part of resolving a key by its name that
 * reads configuration rather than the index mapping, which is why it is a contract of its own.
 */
interface KeyLookupInterface
{
    /**
     * The segments of every key of this store field carrying this name, each mapped to the
     * language nodes that key is indexed under - the non-localized node alone for a key that is
     * not localized in this field, every valid language for one that is.
     *
     * @return array<string, string[]> segment => language nodes, empty when the name is not a key
     */
    public function findSegmentsWithLocales(string $className, string $storeField, string $keyName): array;
}
