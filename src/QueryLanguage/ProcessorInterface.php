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
