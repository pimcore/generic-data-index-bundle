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

namespace Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage;

use Pimcore\Bundle\GenericDataIndexBundle\Exception\QueryLanguage\ParsingException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\SearchIndex\IndexEntity;
use Pimcore\Model\User;

interface ProcessorInterface
{
    /**
     * @param User|null $user The user the query is processed for. The elements matched by relation filters
     *                        (`<relation>:<entity>.<field> ...`) are limited to the permissions and workspaces of
     *                        this user. Without a user, they are not limited.
     *
     * @throws ParsingException
     */
    public function process(string $query, IndexEntity $indexEntity, ?User $user = null): array;
}
