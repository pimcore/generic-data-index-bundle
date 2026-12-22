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
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathSet;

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

    /**
     * The addresses occupied by the name, or null when it is not a store key at all.
     *
     * Resolution is a question about the NAME - the mapping and the class answer it, the compared
     * value takes no part in it - so a caller comparing one name against several values asks this
     * once and builds a query per value from the one answer.
     */
    public function tryResolve(
        string $fieldName,
        array $indexMappings,
        ?IndexEntity $indexEntity
    ): ?KeyPathSet {
        if ($indexEntity === null) {
            return null;
        }

        $parts = explode('.', $fieldName);
        if (count($parts) < self::MIN_SEGMENTS || count($parts) > self::MAX_SEGMENTS) {
            return null;
        }

        return $this->keyPathResolver->resolve(
            $indexEntity->getEntityName(),
            $parts[0],
            $parts[1],
            $parts[2] ?? null,
            $indexMappings
        );
    }

    public function build(QueryTokenType $operator, KeyPathSet $keyPaths, mixed $value): array
    {
        return $this->queryBuilder->build($operator, $keyPaths, $value);
    }
}
