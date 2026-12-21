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

namespace Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService;

use Pimcore\Bundle\GenericDataIndexBundle\Exception\InvalidArgumentException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Interfaces\SearchInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathSet;

/**
 * @internal
 */
interface SearchKeyPathResolverInterface
{
    /**
     * Exactly one of $keyName and $keySegment addresses the key; a segment is preferred where the
     * caller has one, because it is the address itself rather than a name to look up.
     *
     * @throws InvalidArgumentException when the key is named on a search that names no class, in
     *                                  which store the name would be looked up, or when it
     *                                  occupies more addresses than one query may hold
     */
    public function resolveForSearch(
        SearchInterface $search,
        string $storeField,
        ?string $keyName,
        ?string $keySegment,
        ?string $locale
    ): ?KeyPathSet;
}
