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

use Pimcore\Bundle\GenericDataIndexBundle\Enum\Permission\PermissionTypes;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\Permission\UserPermissionTypes;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\DefaultSearch\ConditionType;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\IndexType;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\InvalidArgumentException;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\QueryLanguage\ParsingException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Query\BoolQuery;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Search;
use Pimcore\Bundle\GenericDataIndexBundle\Model\QueryLanguage\SubQueryResultList;
use Pimcore\Bundle\GenericDataIndexBundle\Model\SearchIndex\IndexEntity;
use Pimcore\Bundle\GenericDataIndexBundle\Permission\Workspace\AssetWorkspace;
use Pimcore\Bundle\GenericDataIndexBundle\Permission\Workspace\DataObjectWorkspace;
use Pimcore\Bundle\GenericDataIndexBundle\Permission\Workspace\DocumentWorkspace;
use Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage\ProcessorInterface;
use Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage\UserAwareProcessorInterface;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\Search\FetchIdsBySearchServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\SearchIndexServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\Workspace\QueryServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Permission\UserPermissionServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexEntityServiceInterface;
use Pimcore\Model\User;

/**
 * @internal
 */
final readonly class SubQueriesProcessor implements SubQueriesProcessorInterface
{
    public function __construct(
        private IndexEntityServiceInterface $indexEntityService,
        private SearchIndexServiceInterface $searchIndexService,
        private FetchIdsBySearchServiceInterface $fetchIdsBySearchService,
        private UserPermissionServiceInterface $userPermissionService,
        private QueryServiceInterface $workspaceQueryService,
    ) {

    }

    public function processSubQueries(
        ProcessorInterface $processor,
        string $originalQuery,
        array $subQueries,
        ?User $user = null
    ): SubQueryResultList {
        $restrictToUser = $user !== null && !$user->isAdmin();

        if ($restrictToUser && !$processor instanceof UserAwareProcessorInterface) {
            throw new InvalidArgumentException(
                'Relation sub-queries for a user need a processor implementing ' .
                UserAwareProcessorInterface::class
            );
        }

        $list = new SubQueryResultList();
        foreach ($subQueries as $subQuery) {

            $indexEntity = $this->indexEntityService->getByEntityName($subQuery->getTargetType());

            if (!$this->searchIndexService->existsAlias($indexEntity->getIndexName())) {
                throw new ParsingException(
                    $originalQuery,
                    'a valid entity name',
                    '`' . $subQuery->getTargetType(). '`',
                    null,
                    null,
                    $subQuery->getPositionInOriginalQuery() - strlen($subQuery->getTargetType()) - 1,
                );
            }

            try {
                $query = $processor instanceof UserAwareProcessorInterface
                    ? $processor->process($subQuery->getTargetQuery(), $indexEntity, $user)
                    : $processor->process($subQuery->getTargetQuery(), $indexEntity);
            } catch (ParsingException $e) {
                throw new ParsingException(
                    $originalQuery,
                    $e->getExpected(),
                    $e->getFound(),
                    $e->getToken(),
                    $e->getMessage(),
                    $subQuery->getPositionInOriginalQuery() + $e->getPosition(),
                    $e
                );
            }

            $search = new Search();
            $search
                ->addQuery(new BoolQuery([ConditionType::FILTER->value => $query]));

            if ($restrictToUser && !$this->restrictSearchToUser($search, $indexEntity, $user)) {
                $list->addResult($subQuery->getSubQueryId(), []);

                continue;
            }

            $list->addResult(
                $subQuery->getSubQueryId(),
                $this->fetchIdsBySearchService->fetchAllIds(
                    $search,
                    $indexEntity->getIndexName()
                )
            );
        }

        return $list;
    }

    /**
     * Adds the workspace restriction of the user to the search.
     * Returns false if the user may not search the target element type at all.
     */
    private function restrictSearchToUser(Search $search, IndexEntity $indexEntity, User $user): bool
    {
        [$userPermission, $workspaceType] = match ($indexEntity->getIndexType()) {
            IndexType::ASSET => [UserPermissionTypes::ASSETS->value, AssetWorkspace::WORKSPACE_TYPE],
            IndexType::DOCUMENT => [UserPermissionTypes::DOCUMENTS->value, DocumentWorkspace::WORKSPACE_TYPE],
            IndexType::DATA_OBJECT => [UserPermissionTypes::OBJECTS->value, DataObjectWorkspace::WORKSPACE_TYPE],
            null => [null, null],
        };

        if ($userPermission === null || !$this->userPermissionService->hasPermission($user, $userPermission)) {
            return false;
        }

        $search->addQuery(
            $this->workspaceQueryService->getWorkspaceQuery(
                $workspaceType,
                $user,
                PermissionTypes::VIEW->value
            )
        );

        return true;
    }
}
