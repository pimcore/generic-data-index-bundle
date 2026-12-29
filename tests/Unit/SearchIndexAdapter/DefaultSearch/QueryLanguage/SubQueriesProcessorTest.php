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

namespace Pimcore\Bundle\GenericDataIndexBundle\Tests\Unit\SearchIndexAdapter\DefaultSearch\QueryLanguage;

use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\DefaultSearch\ConditionType;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\IndexType;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\InvalidArgumentException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\DefaultSearchInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Query\BoolQuery;
use Pimcore\Bundle\GenericDataIndexBundle\Model\QueryLanguage\ParseResultSubQuery;
use Pimcore\Bundle\GenericDataIndexBundle\Model\SearchIndex\IndexEntity;
use Pimcore\Bundle\GenericDataIndexBundle\Permission\Workspace\DataObjectWorkspace;
use Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage\ProcessorInterface;
use Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage\UserAwareProcessorInterface;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage\SubQueriesProcessor;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\Search\FetchIdsBySearchServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\SearchIndexServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\Workspace\QueryServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Permission\UserPermissionServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexEntityServiceInterface;
use Pimcore\Model\User;

/**
 * Relation sub-queries of a non-admin user only match the elements the user may view.
 *
 * @internal
 */
final class SubQueriesProcessorTest extends Unit
{
    private const WORKSPACE_MARKER = 'workspace-restriction-marker';

    public function testNonAdminSubQueryIsRestrictedToTheUserWorkspaces(): void
    {
        $user = $this->user(false);
        $searchedWith = null;

        $processor = $this->createProcessor(
            hasPermission: true,
            fetchAllIds: function (DefaultSearchInterface $search) use (&$searchedWith) {
                $searchedWith = json_encode($search->toArray(), JSON_THROW_ON_ERROR);

                return [7, 8];
            },
            workspaceQueryCalls: Expected::once(function (string $workspaceType, ?User $forUser) use ($user) {
                $this->assertSame(DataObjectWorkspace::WORKSPACE_TYPE, $workspaceType);
                $this->assertSame($user, $forUser);

                return new BoolQuery([ConditionType::FILTER->value => ['term' => ['marker' => self::WORKSPACE_MARKER]]]);
            }),
        );

        $passedUser = false;
        $result = $processor->processSubQueries(
            $this->userAwareProcessor(function (string $query, IndexEntity $entity, ?User $forUser = null) use (&$passedUser, $user) {
                $passedUser = $forUser === $user;

                return ['term' => ['name' => 'x']];
            }),
            'original',
            [$this->subQuery()],
            $user
        );

        $this->assertTrue($passedUser, 'the user is passed on to nested sub-queries');
        $this->assertStringContainsString(self::WORKSPACE_MARKER, (string) $searchedWith);
        $this->assertSame([7, 8], $result->getSubQueryResult('sq1'));
    }

    public function testNonAdminWithoutPermissionForTheTargetTypeGetsNoResults(): void
    {
        $processor = $this->createProcessor(
            hasPermission: false,
            fetchAllIds: Expected::never(),
            workspaceQueryCalls: Expected::never(),
        );

        $result = $processor->processSubQueries(
            $this->userAwareProcessor(fn () => ['term' => ['name' => 'x']]),
            'original',
            [$this->subQuery()],
            $this->user(false)
        );

        $this->assertSame([], $result->getSubQueryResult('sq1'));
    }

    public function testAdminSubQueryIsNotRestricted(): void
    {
        $processor = $this->createProcessor(
            hasPermission: Expected::never(),
            fetchAllIds: fn () => [1],
            workspaceQueryCalls: Expected::never(),
        );

        $result = $processor->processSubQueries(
            $this->userAwareProcessor(fn () => ['term' => ['name' => 'x']]),
            'original',
            [$this->subQuery()],
            $this->user(true)
        );

        $this->assertSame([1], $result->getSubQueryResult('sq1'));
    }

    public function testNonAdminWithProcessorThatCannotRestrictIsRefused(): void
    {
        $processor = $this->createProcessor(
            hasPermission: Expected::never(),
            fetchAllIds: Expected::never(),
            workspaceQueryCalls: Expected::never(),
        );

        $this->expectException(InvalidArgumentException::class);

        $processor->processSubQueries(
            $this->makeEmpty(ProcessorInterface::class),
            'original',
            [$this->subQuery()],
            $this->user(false)
        );
    }

    private function createProcessor(mixed $hasPermission, mixed $fetchAllIds, mixed $workspaceQueryCalls): SubQueriesProcessor
    {
        return new SubQueriesProcessor(
            $this->makeEmpty(IndexEntityServiceInterface::class, [
                'getByEntityName' => new IndexEntity('Car', 'pimcore_car', IndexType::DATA_OBJECT),
            ]),
            $this->makeEmpty(SearchIndexServiceInterface::class, ['existsAlias' => true]),
            $this->makeEmpty(FetchIdsBySearchServiceInterface::class, ['fetchAllIds' => $fetchAllIds]),
            $this->makeEmpty(UserPermissionServiceInterface::class, ['hasPermission' => $hasPermission]),
            $this->makeEmpty(QueryServiceInterface::class, ['getWorkspaceQuery' => $workspaceQueryCalls]),
        );
    }

    private function userAwareProcessor(callable $process): UserAwareProcessorInterface
    {
        return $this->makeEmpty(UserAwareProcessorInterface::class, ['process' => $process]);
    }

    private function user(bool $admin): User
    {
        $user = new User();
        $user->setAdmin($admin);

        return $user;
    }

    private function subQuery(): ParseResultSubQuery
    {
        return new ParseResultSubQuery('sq1', 'manufacturer', 'Car', 'name = "x"', 10);
    }
}
