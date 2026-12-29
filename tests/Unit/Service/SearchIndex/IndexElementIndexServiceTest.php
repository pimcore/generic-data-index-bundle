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

namespace Pimcore\Bundle\GenericDataIndexBundle\Tests\Unit\Service\SearchIndex;

use Codeception\Test\Unit;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\ElementType;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\DefaultSearch\SearchFailedException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Debug\SearchInformation;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\DataObject\SearchResult\DataObjectSearchResultItem;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Interfaces\AdapterSearchInterface;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\BulkOperationServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\DataObject\DataObjectSearchServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\Document\DocumentSearchServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexElementIndexService;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\SearchIndexConfigServiceInterface;
use Pimcore\Bundle\StaticResolverBundle\Db\DbResolverInterface;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\Document;
use Psr\Log\LoggerInterface;

/**
 * Issue #389: updateSiblings() and resetChildrenIndexBy() run inside the save request, so every search
 * provider round-trip they make blocks the save.
 *
 * @internal
 */
final class IndexElementIndexServiceTest extends Unit
{
    private const SIBLING_ROWS = [
        ['id' => 11, 'type' => 'object', 'className' => 'Car'],
        ['id' => 12, 'type' => 'folder', 'className' => null],
    ];

    private BulkOperationServiceInterface&MockObject $bulkOperationService;

    private DataObjectSearchServiceInterface&MockObject $dataObjectSearchService;

    private DocumentSearchServiceInterface&MockObject $documentSearchService;

    private Connection&MockObject $connection;

    private LoggerInterface&MockObject $logger;

    protected function _before(): void
    {
        $this->bulkOperationService = $this->createMock(BulkOperationServiceInterface::class);
        $this->dataObjectSearchService = $this->createMock(DataObjectSearchServiceInterface::class);
        $this->documentSearchService = $this->createMock(DocumentSearchServiceInterface::class);
        $this->connection = $this->createMock(Connection::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    /**
     * Data object folders are sorted by key by default. Their sibling indexes are never maintained, so the
     * search lookup of the element's indexed index is not needed and must not block the save.
     */
    public function testUpdateSiblingsSkipsIndexLookupWhenParentIsNotSortedByIndex(): void
    {
        $this->dataObjectSearchService->expects($this->never())->method('byId');
        $this->bulkOperationService->expects($this->never())->method('addUpdate');
        $this->bulkOperationService->expects($this->never())->method('commit');

        $this->createService()->updateSiblings(
            $this->createDataObject(index: 2, parentSortBy: AbstractObject::OBJECT_CHILDREN_SORT_BY_DEFAULT),
            ElementType::DATA_OBJECT->value
        );
    }

    public function testUpdateSiblingsSkipsUpdateWhenIndexIsUnchanged(): void
    {
        $this->dataObjectSearchService->expects($this->once())
            ->method('byId')
            ->with(10)
            ->willReturn($this->createSearchResultItem(index: 2));
        $this->bulkOperationService->expects($this->never())->method('addUpdate');
        $this->bulkOperationService->expects($this->never())->method('commit');

        $this->createService()->updateSiblings(
            $this->createDataObject(index: 2, parentSortBy: AbstractObject::OBJECT_CHILDREN_SORT_BY_INDEX),
            ElementType::DATA_OBJECT->value
        );
    }

    public function testUpdateSiblingsRenumbersSiblingsWhenIndexChanged(): void
    {
        $this->dataObjectSearchService->expects($this->once())
            ->method('byId')
            ->with(10)
            ->willReturn($this->createSearchResultItem(index: 1));
        $this->connection->method('fetchAllAssociative')->willReturn(self::SIBLING_ROWS);

        $updates = [];
        $this->bulkOperationService->method('addUpdate')
            ->willReturnCallback(static function (string $indexName, int $id, array $data) use (&$updates): void {
                $updates[$id] = $data['system_fields']['index'];
            });
        $this->bulkOperationService->expects($this->once())->method('commit');

        $this->createService()->updateSiblings(
            $this->createDataObject(index: 0, parentSortBy: AbstractObject::OBJECT_CHILDREN_SORT_BY_INDEX),
            ElementType::DATA_OBJECT->value
        );

        // the element moved to position 0, so its siblings follow at 1 and 2
        $this->assertSame([11 => 1, 12 => 2], $updates);
    }

    /**
     * The children index updates were only buffered. They reached the search index with the next commit of the
     * shared bulk buffer, which never came in the same request when the save was an auto save or a version only
     * save.
     */
    public function testResetChildrenIndexByCommitsTheChildrenIndexUpdates(): void
    {
        $this->dataObjectSearchService->method('byId')
            ->willReturn($this->createSearchResultItem(index: 0, childrenSortBy: 'key'));
        $this->connection->method('fetchAllAssociative')->willReturn(self::SIBLING_ROWS);
        $this->bulkOperationService->expects($this->exactly(2))->method('addUpdate');
        $this->bulkOperationService->expects($this->once())->method('commit');

        $parent = $this->createMock(AbstractObject::class);
        $parent->method('getId')->willReturn(10);
        $parent->method('hasChildren')->willReturn(true);
        $parent->method('getChildrenSortBy')->willReturn(AbstractObject::OBJECT_CHILDREN_SORT_BY_INDEX);
        $parent->method('getChildrenSortOrder')->willReturn(AbstractObject::OBJECT_CHILDREN_SORT_ORDER_DEFAULT);

        $this->createService()->resetChildrenIndexBy($parent);
    }

    public function testResetChildrenIndexByDoesNothingWhenSortModeIsUnchanged(): void
    {
        $this->dataObjectSearchService->method('byId')
            ->willReturn(
                $this->createSearchResultItem(index: 0, childrenSortBy: AbstractObject::OBJECT_CHILDREN_SORT_BY_INDEX)
            );
        $this->bulkOperationService->expects($this->never())->method('addUpdate');
        $this->bulkOperationService->expects($this->never())->method('commit');

        $parent = $this->createMock(AbstractObject::class);
        $parent->method('getId')->willReturn(10);
        $parent->method('hasChildren')->willReturn(true);
        $parent->method('getChildrenSortBy')->willReturn(AbstractObject::OBJECT_CHILDREN_SORT_BY_INDEX);

        $this->createService()->resetChildrenIndexBy($parent);
    }

    /**
     * An unreachable search index must not fail the save: the element is already stored, and the sibling indexes
     * are repaired by the next reindex.
     */
    public function testUpdateSiblingsSkipsAndLogsWhenSearchIndexIsUnavailable(): void
    {
        $this->dataObjectSearchService->method('byId')->willThrowException($this->createSearchFailedException());
        $this->bulkOperationService->expects($this->never())->method('addUpdate');
        $this->bulkOperationService->expects($this->never())->method('commit');
        $this->logger->expects($this->once())->method('warning');

        $this->createService()->updateSiblings(
            $this->createDataObject(index: 2, parentSortBy: AbstractObject::OBJECT_CHILDREN_SORT_BY_INDEX),
            ElementType::DATA_OBJECT->value
        );
    }

    public function testUpdateSiblingsSkipsAndLogsForDocumentsWhenSearchIndexIsUnavailable(): void
    {
        $this->documentSearchService->method('byId')->willThrowException($this->createSearchFailedException());
        $this->bulkOperationService->expects($this->never())->method('addUpdate');
        $this->bulkOperationService->expects($this->never())->method('commit');
        $this->logger->expects($this->once())->method('warning');

        $document = $this->createMock(Document::class);
        $document->method('getId')->willReturn(10);
        $document->method('getIndex')->willReturn(2);

        $this->createService()->updateSiblings($document, ElementType::DOCUMENT->value);
    }

    public function testResetChildrenIndexBySkipsAndLogsWhenSearchIndexIsUnavailable(): void
    {
        $this->dataObjectSearchService->method('byId')->willThrowException($this->createSearchFailedException());
        $this->bulkOperationService->expects($this->never())->method('addUpdate');
        $this->bulkOperationService->expects($this->never())->method('commit');
        $this->logger->expects($this->once())->method('warning');

        $parent = $this->createMock(AbstractObject::class);
        $parent->method('getId')->willReturn(10);
        $parent->method('hasChildren')->willReturn(true);
        $parent->method('getChildrenSortBy')->willReturn(AbstractObject::OBJECT_CHILDREN_SORT_BY_INDEX);

        $this->createService()->resetChildrenIndexBy($parent);
    }

    private function createSearchFailedException(): SearchFailedException
    {
        return new SearchFailedException(
            new SearchInformation($this->createMock(AdapterSearchInterface::class), false, [], 0, []),
            'Search failed: No alive nodes found in your cluster'
        );
    }

    private function createService(): IndexElementIndexService
    {
        $dbResolver = $this->createMock(DbResolverInterface::class);
        $dbResolver->method('get')->willReturn($this->connection);

        $searchIndexConfigService = $this->createMock(SearchIndexConfigServiceInterface::class);
        $searchIndexConfigService->method('getIndexName')->willReturnArgument(0);

        return new IndexElementIndexService(
            $this->bulkOperationService,
            $dbResolver,
            $this->dataObjectSearchService,
            $this->documentSearchService,
            $searchIndexConfigService,
            $this->logger
        );
    }

    private function createDataObject(int $index, string $parentSortBy): AbstractObject&MockObject
    {
        $parent = $this->createMock(AbstractObject::class);
        $parent->method('getChildrenSortBy')->willReturn($parentSortBy);

        $element = $this->createMock(AbstractObject::class);
        $element->method('getId')->willReturn(10);
        $element->method('getParentId')->willReturn(1);
        $element->method('getIndex')->willReturn($index);
        $element->method('getParent')->willReturn($parent);

        return $element;
    }

    private function createSearchResultItem(
        int $index,
        string $childrenSortBy = AbstractObject::OBJECT_CHILDREN_SORT_BY_DEFAULT
    ): DataObjectSearchResultItem&MockObject {
        $item = $this->createMock(DataObjectSearchResultItem::class);
        $item->method('getIndex')->willReturn($index);
        $item->method('getChildrenSortBy')->willReturn($childrenSortBy);

        return $item;
    }
}
