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

use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;

/**
 * The model reads {@see KeyLookup} needs, behind a contract, so the lookup itself stays a unit.
 *
 * @internal
 */
interface KeyLookupListingFactoryInterface
{
    /**
     * The class a search names, which is either its class name or the entity name of its index -
     * the index name with the prefix stripped, which has been lowercased on the way in.
     */
    public function findClassDefinitionByName(string $name): ?ClassDefinition;

    /**
     * @return KeyConfig[] every key of this store carrying this name
     */
    public function findKeyConfigs(string $keyName, int $storeId): array;
}
