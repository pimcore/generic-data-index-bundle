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

namespace Pimcore\Bundle\GenericDataIndexBundle\Tests\Functional\SearchIndex;

use Codeception\Test\Unit;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\FieldCategory;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\DefaultSearchService;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\SearchIndexServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexService\ElementTypeAdapter\DataObjectTypeAdapter;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexService\IndexHandler\DataObjectIndexHandler;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexUpdateServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Tests\IndexTester;
use Pimcore\Db;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\EncryptedField;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Panel;
use Pimcore\Tests\Support\Util\TestHelper;

/**
 * A data object class without a single mappable field: its "standard_fields" mapping node carries no properties,
 * and an empty "properties" array does not reach the engine - the mapping is stripped of empty arrays on its way
 * out. The node has to describe itself with an explicit type, or the engine refuses the whole mapping (OpenSearch 3:
 * "Expect the field config at the path standard_fields should be a map.") and the class ends up without an index.
 *
 * @internal
 */
final class FieldlessClassMappingTest extends Unit
{
    private const ENCRYPTED_FIELD = 'f_secret';

    protected IndexTester $tester;

    private ?ClassDefinition $classDefinition = null;

    protected function _before(): void
    {
        $this->tester->clearQueue();
        $this->tester->enableSynchronousProcessing();
    }

    protected function _after(): void
    {
        $this->tester->enableSynchronousProcessing();
        $this->deleteObjectsWithoutLoading();
        TestHelper::cleanUp();

        if ($this->classDefinition !== null) {
            $alias = $this->getAlias($this->classDefinition);
            $this->classDefinition->delete();
            $this->classDefinition = null;
            $this->deleteIndices($alias);
        }

        $this->tester->clearQueue();
        $this->tester->disableSynchronousProcessing();
    }

    /**
     * @dataProvider unmappableClassProvider
     *
     * @param callable(): Data[] $fields
     */
    public function testAClassWithoutMappableFieldsCreatesItsIndex(string $name, callable $fields): void
    {
        $class = $this->createClass($name, $fields());

        $this->assertSame(
            [],
            $this->getStandardFieldsMapping($class)['properties'] ?? [],
            'Premise: the class contributes no mapped field at all'
        );

        $this->createClassIndex($class);

        $this->assertTrue(
            $this->getSearchIndexService()->existsAlias($this->getAlias($class)),
            'The index of a class without mappable fields is created'
        );
        $this->assertTypedStandardFields($class);
    }

    /**
     * A field the bundle has no adapter for is skipped by the mapping service, so a class holding only such a
     * field is as empty to the index as one holding no field at all.
     *
     * @return array<string, array{string, callable(): Data[]}>
     */
    public static function unmappableClassProvider(): array
    {
        return [
            'no field at all' => ['GdiFclEmpty', static fn (): array => []],
            'only an unmappable field' => [
                'GdiFclEncrypted',
                static function (): array {
                    $delegate = new Input();
                    $delegate->setName(self::ENCRYPTED_FIELD);
                    $field = new EncryptedField();
                    $field->setName(self::ENCRYPTED_FIELD);
                    $field->setDelegate($delegate);

                    return [$field];
                },
            ],
        ];
    }

    /**
     * The rule the engine enforces: a mapping node is self-describing through an explicit type or through a
     * non-empty "properties" it infers "object" from.
     */
    private function assertTypedStandardFields(ClassDefinition $class): void
    {
        $node = $this->getLiveStandardFieldsNode($class);

        $this->assertNotSame([], $node, 'The live index has a standard_fields node');
        $this->assertTrue(
            isset($node['type']) || !empty($node['properties']),
            sprintf('standard_fields describes itself, got %s', json_encode($node))
        );
        // an absent type is the engine's own object, inferred from a properties it did keep
        $this->assertSame(
            'object',
            $node['type'] ?? 'object',
            sprintf('standard_fields is an object container, got %s', json_encode($node))
        );
    }

    /**
     * @param Data[] $fields
     */
    private function createClass(string $name, array $fields): ClassDefinition
    {
        // Leftover of an aborted run.
        ClassDefinition::getByName($name)?->delete();

        $class = new ClassDefinition();
        $class->setId(strtolower($name));
        $class->setName($name);
        // The test database is recreated per run, the search indices are not.
        $this->deleteIndices($this->getAlias($class));
        $class->setLayoutDefinitions($this->layout($fields));
        $class->save();
        $this->classDefinition = $class;

        return $class;
    }

    /**
     * In production the index is created by the class mapping message of the class save; here it is
     * created directly, before the first object is indexed into it.
     */
    private function createClassIndex(ClassDefinition $class): void
    {
        /** @var IndexUpdateServiceInterface $indexUpdateService */
        $indexUpdateService = $this->tester->grabService(IndexUpdateServiceInterface::class);
        $indexUpdateService->setReCreateIndex(false)->updateClassDefinition($class);
        $this->tester->clearQueue();
    }

    /**
     * @param Data[] $fields
     */
    private function layout(array $fields): Panel
    {
        $panel = new Panel();
        $panel->setName('root');
        foreach ($fields as $field) {
            $panel->addChild($field);
        }

        return $panel;
    }

    /** The mapping the bundle builds for the class, before it is sent to the engine. */
    private function getStandardFieldsMapping(ClassDefinition $class): array
    {
        $properties = $this->tester->grabService(DataObjectIndexHandler::class)->getMappingProperties($class);

        return $properties[FieldCategory::STANDARD_FIELDS->value] ?? [];
    }

    /** The mapping the engine stored for the live index. */
    private function getLiveStandardFieldsNode(ClassDefinition $class): array
    {
        $indexName = $this->tester->getIndexName($class->getName(), true);
        $mapping = $this->tester->getIndexMapping($indexName);

        return $mapping[$indexName]['mappings']['properties'][FieldCategory::STANDARD_FIELDS->value] ?? [];
    }

    private function getAlias(ClassDefinition $class): string
    {
        return $this->tester->grabService(DataObjectTypeAdapter::class)->getAliasIndexName($class);
    }

    private function getSearchIndexService(): SearchIndexServiceInterface
    {
        return $this->tester->grabService(SearchIndexServiceInterface::class);
    }

    private function deleteIndices(string $alias): void
    {
        $searchIndexService = $this->getSearchIndexService();
        foreach ([DefaultSearchService::INDEX_VERSION_ODD, DefaultSearchService::INDEX_VERSION_EVEN] as $version) {
            $searchIndexService->deleteIndex($alias . '-' . $version, true);
        }
    }

    /**
     * The PHP class generated for the definition before the change stays loaded in this process and still has
     * the removed field, so the rows are removed directly instead of loading the objects again.
     */
    private function deleteObjectsWithoutLoading(): void
    {
        if ($this->classDefinition === null) {
            return;
        }

        Db::get()->delete('objects', ['classId' => $this->classDefinition->getId()]);
    }
}
