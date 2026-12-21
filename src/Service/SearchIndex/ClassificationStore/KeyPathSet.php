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

namespace Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore;

/**
 * Every address one classification store key occupies in the index, across all groups it is
 * assigned to, together with the nested path they all sit under.
 *
 * The paths stop at the key node. What a query compares against is one field below for a key
 * whose value is an object - the `.value` of a quantity value, for instance - and that suffix
 * stays the caller's, the same way the sub-modifier of
 * {@see \Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\ClassificationStoreFilter}
 * carries it rather than the group path.
 *
 * The suffix belongs to the address rather than to the set: a name can stand for several key
 * configurations, and one of them being object-valued says nothing about the others. The set is
 * therefore keyed by address, which also makes the same address found in two of the searched
 * indices the one address it is.
 */
final readonly class KeyPathSet
{
    /**
     * @param array<string, string> $paths every address the key occupies, mapped to the suffix
     *                                     below it that holds the comparable value - empty for an
     *                                     address that is the comparable value itself
     */
    public function __construct(
        private string $nestedPath,
        private array $paths,
    ) {
    }

    public function getNestedPath(): string
    {
        return $this->nestedPath;
    }

    /**
     * @return list<string>
     */
    public function getPaths(): array
    {
        return array_keys($this->paths);
    }

    /**
     * The language nodes the key lives under, one per group, with the key segment left off.
     *
     * This is the address a search modifier filters against: its sub-modifier carries the key
     * segment in its own field name, exactly as
     * {@see \Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\ClassificationStoreFilter}
     * is given it, which is what lets one sub-modifier be rendered against every group unchanged.
     *
     * @return list<string>
     */
    public function getPrefixes(): array
    {
        return array_keys($this->getPathsByPrefix());
    }

    /**
     * The key paths of each language node, keyed by that node.
     *
     * A node holds more than one path when the addressed name stands for several keys of the same
     * group, so the paths and the nodes are not two lists to zip - this is what keeps them paired.
     *
     * @return array<string, list<string>>
     */
    public function getPathsByPrefix(): array
    {
        $pathsByPrefix = [];
        foreach ($this->getPaths() as $path) {
            $pathsByPrefix[substr($path, 0, (int) strrpos($path, '.'))][] = $path;
        }

        return $pathsByPrefix;
    }

    /**
     * Each address extended by the suffix that holds its comparable value, which is what a
     * comparison is built against.
     *
     * @return list<string>
     */
    public function getValuePaths(): array
    {
        $valuePaths = [];
        foreach ($this->paths as $path => $valueSuffix) {
            $valuePaths[] = $path . $valueSuffix;
        }

        return $valuePaths;
    }
}
