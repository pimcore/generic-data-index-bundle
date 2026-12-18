<?php
declare(strict_types=1);

/**
 * Pimcore
 *
 * This source file is available under two different licenses:
 * - GNU General Public License version 3 (GPLv3)
 * - Pimcore Commercial License (PCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (http://www.pimcore.org)
 *  @license    http://www.pimcore.org/license     GPLv3 and PCL
 */

namespace Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage;

use Pimcore\Bundle\GenericDataIndexBundle\Enum\Permission\PermissionTypes;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\Permission\UserPermissionTypes;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\DefaultSearch\ConditionType;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\IndexType;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\QueryLanguage\ParsingException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Query\BoolQuery;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Search;
use Pimcore\Bundle\GenericDataIndexBundle\Model\QueryLanguage\ParseResultSubQuery;
use Pimcore\Bundle\GenericDataIndexBundle\Model\QueryLanguage\SubQueryResultList;
use Pimcore\Bundle\GenericDataIndexBundle\Model\SearchIndex\IndexEntity;
use Pimcore\Bundle\GenericDataIndexBundle\Permission\Workspace\AssetWorkspace;
use Pimcore\Bundle\GenericDataIndexBundle\Permission\Workspace\DataObjectWorkspace;
use Pimcore\Bundle\GenericDataIndexBundle\Permission\Workspace\DocumentWorkspace;
use Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage\ProcessorInterface;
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
        ?User $user
    ): SubQueryResultList {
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
                $query = $processor->process(
                    $subQuery->getTargetQuery(),
                    $indexEntity,
                    $user,
                );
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

            if ($user) {
                $this->addSearchRestrictions($search, $indexEntity, $subQuery, $originalQuery, $user);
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
     * Applies the same restrictions as the search services do for the main query: the user needs the permission
     * for the type of the related elements and, unless admin, only elements in the workspaces of the user match.
     *
     * @throws ParsingException
     */
    private function addSearchRestrictions(
        Search $search,
        IndexEntity $indexEntity,
        ParseResultSubQuery $subQuery,
        string $originalQuery,
        User $user
    ): void {
        [$userPermission, $workspaceType] = match ($indexEntity->getIndexType()) {
            IndexType::DATA_OBJECT => [UserPermissionTypes::OBJECTS->value, DataObjectWorkspace::WORKSPACE_TYPE],
            IndexType::ASSET => [UserPermissionTypes::ASSETS->value, AssetWorkspace::WORKSPACE_TYPE],
            IndexType::DOCUMENT => [UserPermissionTypes::DOCUMENTS->value, DocumentWorkspace::WORKSPACE_TYPE],
            // fail closed: the restrictions of an index of an unknown type cannot be determined
            default => throw new ParsingException(
                $originalQuery,
                'a valid entity name',
                '`' . $subQuery->getTargetType() . '`',
                null,
                null,
                $subQuery->getPositionInOriginalQuery() - strlen($subQuery->getTargetType()) - 1,
            ),
        };

        $this->userPermissionService->canSearch($user, $userPermission);

        if (!$user->isAdmin()) {
            $search->addQuery($this->workspaceQueryService->getWorkspaceQuery(
                $workspaceType,
                $user,
                PermissionTypes::LIST->value
            ));
        }
    }
}
