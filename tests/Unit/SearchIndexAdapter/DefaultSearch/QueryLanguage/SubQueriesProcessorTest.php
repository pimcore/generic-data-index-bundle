<?php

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

namespace Pimcore\Bundle\GenericDataIndexBundle\Tests\Unit\SearchIndexAdapter\DefaultSearch\QueryLanguage;

use Codeception\Test\Unit;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\DefaultSearch\ConditionType;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\IndexType;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\QueryLanguage\ParsingException;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\UserPermissionException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Query\BoolQuery;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Search;
use Pimcore\Bundle\GenericDataIndexBundle\Model\QueryLanguage\ParseResultSubQuery;
use Pimcore\Bundle\GenericDataIndexBundle\Model\SearchIndex\IndexEntity;
use Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage\ProcessorInterface;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage\SubQueriesProcessor;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\Search\FetchIdsBySearchServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\SearchIndexServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\Workspace\QueryServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Permission\UserPermissionServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexEntityServiceInterface;
use Pimcore\Model\User;

/**
 * @internal
 */
final class SubQueriesProcessorTest extends Unit
{
    private const WORKSPACE_MARKER = 'workspace-restriction-marker';

    /**
     * @return array<string, array{IndexType, string, string}>
     */
    public static function entityTypeProvider(): array
    {
        return [
            'data object' => [IndexType::DATA_OBJECT, 'objects', 'object'],
            'asset' => [IndexType::ASSET, 'assets', 'asset'],
            'document' => [IndexType::DOCUMENT, 'documents', 'document'],
        ];
    }

    /**
     * @dataProvider entityTypeProvider
     */
    public function testRestrictsRelatedElementsToThePermissionsOfTheUser(
        IndexType $indexType,
        string $expectedPermission,
        string $expectedWorkspaceType
    ): void {
        $user = $this->createUser(false);

        $userPermissionService = $this->createMock(UserPermissionServiceInterface::class);
        $userPermissionService->expects($this->once())->method('canSearch')->with($user, $expectedPermission);

        $workspaceQueryService = $this->createMock(QueryServiceInterface::class);
        $workspaceQueryService
            ->expects($this->once())
            ->method('getWorkspaceQuery')
            ->with($expectedWorkspaceType, $user, 'list')
            ->willReturn($this->createWorkspaceQuery());

        $search = $this->process($indexType, $user, $userPermissionService, $workspaceQueryService);

        $this->assertStringContainsString(self::WORKSPACE_MARKER, json_encode($search->toArray()));
    }

    public function testAdminIsNotLimitedToWorkspaces(): void
    {
        $user = $this->createUser(true);

        $userPermissionService = $this->createMock(UserPermissionServiceInterface::class);
        $userPermissionService->expects($this->once())->method('canSearch')->with($user, 'objects');

        $workspaceQueryService = $this->createMock(QueryServiceInterface::class);
        $workspaceQueryService->expects($this->never())->method('getWorkspaceQuery');

        $search = $this->process(IndexType::DATA_OBJECT, $user, $userPermissionService, $workspaceQueryService);

        $this->assertStringNotContainsString(self::WORKSPACE_MARKER, json_encode($search->toArray()));
    }

    public function testNoRestrictionsWithoutUser(): void
    {
        $userPermissionService = $this->createMock(UserPermissionServiceInterface::class);
        $userPermissionService->expects($this->never())->method('canSearch');

        $workspaceQueryService = $this->createMock(QueryServiceInterface::class);
        $workspaceQueryService->expects($this->never())->method('getWorkspaceQuery');

        $search = $this->process(IndexType::DATA_OBJECT, null, $userPermissionService, $workspaceQueryService);

        $this->assertStringNotContainsString(self::WORKSPACE_MARKER, json_encode($search->toArray()));
    }

    public function testMissingPermissionForTheTypeOfTheRelatedElements(): void
    {
        $user = $this->createUser(false);

        $userPermissionService = $this->createMock(UserPermissionServiceInterface::class);
        $userPermissionService
            ->method('canSearch')
            ->willThrowException(new UserPermissionException('missing permission'));

        $fetchIdsService = $this->createMock(FetchIdsBySearchServiceInterface::class);
        $fetchIdsService->expects($this->never())->method('fetchAllIds');

        $this->expectException(UserPermissionException::class);
        $this->process(
            IndexType::DOCUMENT,
            $user,
            $userPermissionService,
            $this->createMock(QueryServiceInterface::class),
            fetchIdsService: $fetchIdsService
        );
    }

    public function testRelatedElementsOfAnUnknownTypeAreRejectedForAUser(): void
    {
        $fetchIdsService = $this->createMock(FetchIdsBySearchServiceInterface::class);
        $fetchIdsService->expects($this->never())->method('fetchAllIds');

        $this->expectException(ParsingException::class);
        $this->process(
            null,
            $this->createUser(false),
            $this->createMock(UserPermissionServiceInterface::class),
            $this->createMock(QueryServiceInterface::class),
            fetchIdsService: $fetchIdsService
        );
    }

    public function testUserIsPassedOnToTheProcessingOfTheSubQuery(): void
    {
        $user = $this->createUser(false);

        $processor = $this->createMock(ProcessorInterface::class);
        $processor
            ->expects($this->once())
            ->method('process')
            ->with('name = "test"', $this->isInstanceOf(IndexEntity::class), $this->identicalTo($user))
            ->willReturn(['term' => ['name' => 'test']]);

        $workspaceQueryService = $this->createMock(QueryServiceInterface::class);
        $workspaceQueryService->method('getWorkspaceQuery')->willReturn($this->createWorkspaceQuery());

        $this->process(
            IndexType::DATA_OBJECT,
            $user,
            $this->createMock(UserPermissionServiceInterface::class),
            $workspaceQueryService,
            $processor
        );
    }

    private function process(
        ?IndexType $indexType,
        ?User $user,
        UserPermissionServiceInterface $userPermissionService,
        QueryServiceInterface $workspaceQueryService,
        ?ProcessorInterface $processor = null,
        ?FetchIdsBySearchServiceInterface $fetchIdsService = null,
    ): ?Search {
        $indexEntityService = $this->createMock(IndexEntityServiceInterface::class);
        $indexEntityService
            ->method('getByEntityName')
            ->willReturn(new IndexEntity('Entity', 'entity-index', $indexType));

        $searchIndexService = $this->createMock(SearchIndexServiceInterface::class);
        $searchIndexService->method('existsAlias')->willReturn(true);

        $searchedWith = null;
        if (!$fetchIdsService) {
            $fetchIdsService = $this->createMock(FetchIdsBySearchServiceInterface::class);
            $fetchIdsService
                ->method('fetchAllIds')
                ->willReturnCallback(function (Search $search) use (&$searchedWith) {
                    $searchedWith = $search;

                    return [1, 2];
                });
        }

        if (!$processor) {
            $processor = $this->createMock(ProcessorInterface::class);
            $processor->method('process')->willReturn(['term' => ['name' => 'test']]);
        }

        $subQueriesProcessor = new SubQueriesProcessor(
            $indexEntityService,
            $searchIndexService,
            $fetchIdsService,
            $userPermissionService,
            $workspaceQueryService,
        );

        $result = $subQueriesProcessor->processSubQueries(
            $processor,
            'relation:Entity.name = "test"',
            [new ParseResultSubQuery('sub-query-1', 'relation', 'Entity', 'name = "test"', 20)],
            $user
        );

        $this->assertSame([1, 2], $result->getSubQueryResult('sub-query-1'));

        return $searchedWith;
    }

    private function createUser(bool $admin): User
    {
        $user = new User();
        $user->setAdmin($admin);

        return $user;
    }

    private function createWorkspaceQuery(): BoolQuery
    {
        return new BoolQuery([ConditionType::FILTER->value => ['term' => ['marker' => self::WORKSPACE_MARKER]]]);
    }
}
