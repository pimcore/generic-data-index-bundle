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

use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Interfaces\SearchInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\CachedSearchIndexMappingServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathResolverInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathSet;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexEntityServiceInterface;

/**
 * Answers {@see KeyPathResolverInterface} for the indices one search actually reads, which is
 * what a search modifier has in hand instead of a class name and a mapping.
 *
 * @internal
 */
final readonly class SearchKeyPathResolver implements SearchKeyPathResolverInterface
{
    public function __construct(
        private IndexNameResolverInterface $indexNameResolver,
        private IndexEntityServiceInterface $indexEntityService,
        private CachedSearchIndexMappingServiceInterface $searchIndexMappingService,
        private KeyPathResolverInterface $keyPathResolver,
    ) {
    }

    public function resolveForSearch(
        SearchInterface $search,
        string $storeField,
        ?string $keyName,
        ?string $keySegment,
        ?string $locale
    ): ?KeyPathSet {
        $indexName = $this->indexNameResolver->resolveIndexName($search);
        $indexMappings = $this->searchIndexMappingService->getMapping($indexName);

        if ($keySegment !== null) {
            return $this->keyPathResolver->resolveBySegment($storeField, $keySegment, $locale, $indexMappings);
        }

        if ($keyName === null) {
            return null;
        }

        return $this->keyPathResolver->resolve(
            $this->indexEntityService->getByIndexName($indexName)->getEntityName(),
            $storeField,
            $keyName,
            $locale,
            $indexMappings
        );
    }
}
