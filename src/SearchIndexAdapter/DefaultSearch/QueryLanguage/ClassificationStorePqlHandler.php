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

namespace Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage;

use Pimcore\Bundle\GenericDataIndexBundle\Enum\QueryLanguage\QueryTokenType;
use Pimcore\Bundle\GenericDataIndexBundle\Model\SearchIndex\IndexEntity;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathResolverInterface;

/**
 * Reads `<storeField>.<keyName>[.<locale>]` as a classification store key and answers the query
 * that asks every group the key is assigned to.
 *
 * A name of any other shape is not a store key and is handed back to the ordinary field name
 * resolution, which is what keeps every query that does not address a store key unchanged.
 *
 * @internal
 */
final readonly class ClassificationStorePqlHandler
{
    private const MIN_SEGMENTS = 2;

    private const MAX_SEGMENTS = 3;

    public function __construct(
        private KeyPathResolverInterface $keyPathResolver,
        private ClassificationStoreQueryBuilder $queryBuilder,
    ) {
    }

    public function tryBuild(
        QueryTokenType $operator,
        string $fieldName,
        mixed $value,
        array $indexMappings,
        ?IndexEntity $indexEntity
    ): ?array {
        if ($indexEntity === null) {
            return null;
        }

        $parts = explode('.', $fieldName);
        if (count($parts) < self::MIN_SEGMENTS || count($parts) > self::MAX_SEGMENTS) {
            return null;
        }

        $keyPaths = $this->keyPathResolver->resolve(
            $indexEntity->getEntityName(),
            $parts[0],
            $parts[1],
            $parts[2] ?? null,
            $indexMappings
        );

        return $keyPaths === null ? null : $this->queryBuilder->build($operator, $keyPaths, $value);
    }
}
