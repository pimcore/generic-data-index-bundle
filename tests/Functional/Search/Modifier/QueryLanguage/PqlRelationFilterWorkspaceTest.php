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

namespace Pimcore\Bundle\GenericDataIndexBundle\Tests\Functional\Search\Modifier\QueryLanguage;

use Pimcore\Bundle\GenericDataIndexBundle\Exception\UserPermissionException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\QueryLanguage\PqlFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\DataObject\DataObjectSearchServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\SearchProviderInterface;
use Pimcore\Db;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\DataObject\Service;
use Pimcore\Model\DataObject\Unittest;
use Pimcore\Model\User;
use Pimcore\Tests\Support\Util\TestHelper;

/**
 * The element search applies the permissions and workspaces of the user to the main query. The
 * queries behind a relation filter ("<relation>:<entity>.<field> ...") have to be restricted in the same way.
 */
class PqlRelationFilterWorkspaceTest extends \Codeception\Test\Unit
{
    private const ALLOWED_FOLDER = '/pql-allowed';

    private const OTHER_FOLDER = '/pql-other';

    /**
     * @var \Pimcore\Bundle\GenericDataIndexBundle\Tests\IndexTester
     */
    protected $tester;

    /**
     * @var User[]
     */
    private array $createdUsers = [];

    protected function _before()
    {
        $this->tester->enableSynchronousProcessing();
    }

    protected function _after()
    {
        try {
            foreach ($this->createdUsers as $createdUser) {
                $createdUser->delete();
            }
        } finally {
            $this->createdUsers = [];

            TestHelper::cleanUp();
            $this->tester->flushIndex();
            $this->tester->cleanupIndex();
            $this->tester->flushIndex();
        }
    }

    public function testRelationFilterOnlyMatchesRelatedElementsInTheWorkspacesOfTheUser(): void
    {
        $data = $this->createTestData();
        $user = $this->createUser(['objects'], [self::ALLOWED_FOLDER]);

        // the related element of $data['ownerOfOther'] is outside the workspaces of the user
        $this->assertSearchResult(
            [],
            'multihref:Unittest.input = "other-value"',
            $user
        );
        $this->assertSearchResult(
            [],
            'multihref:Unittest.input like "other-*"',
            $user
        );
        $this->assertSearchResult(
            [],
            'multihref:Unittest.input >= "other"',
            $user
        );

        // a related element inside the workspaces still matches
        $this->assertSearchResult(
            [$data['ownerOfAllowed']->getId()],
            'multihref:Unittest.input = "allowed-value"',
            $user
        );
        $this->assertSearchResult(
            [$data['ownerOfAllowed']->getId()],
            'multihref:Unittest.input like "allowed-*"',
            $user
        );
        $this->assertSearchResult(
            [$data['ownerOfAllowed']->getId()],
            '(multihref:Unittest.input = "allowed-value" or multihref:Unittest.input = "other-value")',
            $user
        );
    }

    public function testRelationFilterWithoutRestrictionsForAdminAndWithoutUser(): void
    {
        $data = $this->createTestData();

        $this->assertSearchResult(
            [$data['ownerOfOther']->getId()],
            'multihref:Unittest.input = "other-value"',
            User::getByName('admin')
        );
        $this->assertSearchResult(
            [$data['ownerOfOther']->getId()],
            'multihref:Unittest.input = "other-value"',
            null
        );
    }

    public function testRelationFilterRequiresPermissionForTheRelatedElementType(): void
    {
        $this->createTestData();
        $user = $this->createUser(['objects'], [self::ALLOWED_FOLDER]);

        $this->expectException(UserPermissionException::class);
        $this->searchIds('multihref:document.key = "pql-allowed"', $user);
    }

    private function assertSearchResult(array $expectedIds, string $query, ?User $user): void
    {
        $this->assertEqualsCanonicalizing($expectedIds, $this->searchIds($query, $user), $query);
    }

    /**
     * @return int[]
     */
    private function searchIds(string $query, ?User $user): array
    {
        /** @var DataObjectSearchServiceInterface $searchService */
        $searchService = $this->tester->grabService('generic-data-index.test.service.data-object-search-service');
        /** @var SearchProviderInterface $searchProvider */
        $searchProvider = $this->tester->grabService(SearchProviderInterface::class);

        $search = $searchProvider
            ->createDataObjectSearch()
            ->addModifier(new PqlFilter($query))
            ->setClassDefinition(ClassDefinition::getByName('unittest'))
        ;
        if ($user) {
            $search->setUser($user);
        }

        return $searchService->search($search)->getIds();
    }

    /**
     * @return array<string, Unittest>
     */
    private function createTestData(): array
    {
        $allowedFolder = Service::createFolderByPath(self::ALLOWED_FOLDER);
        $otherFolder = Service::createFolderByPath(self::OTHER_FOLDER);

        $allowedTarget = $this->createObject($allowedFolder, 'allowed-target', 'allowed-value');
        $otherTarget = $this->createObject($otherFolder, 'other-target', 'other-value');

        return [
            'ownerOfAllowed' => $this->createObject($allowedFolder, 'owner-of-allowed', 'owner-1', [$allowedTarget]),
            'ownerOfOther' => $this->createObject($allowedFolder, 'owner-of-other', 'owner-2', [$otherTarget]),
        ];
    }

    private function createObject(Folder $parent, string $key, string $input, array $related = []): Unittest
    {
        /** @var Unittest $object */
        $object = TestHelper::createEmptyObject();
        $object
            ->setParent($parent)
            ->setKey($key)
            ->setInput($input)
            ->setMultihref($related)
            ->save()
        ;

        return $object;
    }

    /**
     * @param string[] $permissions
     * @param string[] $objectWorkspaces
     */
    private function createUser(array $permissions, array $objectWorkspaces): User
    {
        $user = new User();
        $user->setUsername('test-user-' . uniqid());
        foreach ($permissions as $permission) {
            $user->setPermission($permission, true);
        }
        $user->save();
        $this->createdUsers[] = $user;

        $workspaces = [];
        foreach ($objectWorkspaces as $path) {
            $workspace = (new User\Workspace\DataObject())
                ->setList(true)
                ->setView(true)
                ->setCpath($path)
                ->setCid(Db::get()->fetchOne('select id from objects where concat(path, `key`) = ?', [$path]))
                ->setUserId($user->getId());
            $workspace->save();
            $workspaces[] = $workspace;
        }
        $user->setWorkspacesObject($workspaces);

        return $user;
    }
}
