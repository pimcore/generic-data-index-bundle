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

use Pimcore\Bundle\GenericDataIndexBundle\Exception\InvalidArgumentException;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\CachedSearchIndexMappingServiceInterface;

/**
 * Resolves a classification store key addressed by its name alone to every group it is assigned
 * to, which is what lets one filter span them instead of naming one group at a time.
 */
interface KeyPathResolverInterface
{
    /**
     * @param array $indexMappings the mappings of the indices being searched, as
     *                             {@see CachedSearchIndexMappingServiceInterface::getMapping()}
     *                             returns them
     * @param string|null $locale the language node to restrict to, null for every node the key
     *                            is indexed under
     *
     * @throws InvalidArgumentException when the key occupies more addresses than one query may hold
     */
    public function resolve(
        string $className,
        string $storeField,
        string $keyName,
        ?string $locale,
        array $indexMappings
    ): ?KeyPathSet;

    /**
     * The same answer for a caller that already holds the key's index segment rather than its name
     * - Studio resolves one from the key id before it builds a sub-modifier. It reads no
     * configuration at all, and so is neither ambiguous about which key of the store was meant nor
     * able to narrow the language nodes by what the key declares: pass the node when you know it.
     *
     * @throws InvalidArgumentException when the key occupies more addresses than one query may hold
     */
    public function resolveBySegment(
        string $storeField,
        string $keySegment,
        ?string $locale,
        array $indexMappings
    ): ?KeyPathSet;
}
