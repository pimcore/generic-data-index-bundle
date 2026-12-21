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

namespace Pimcore\Bundle\GenericDataIndexBundle\Enum\Search;

/**
 * How many of the groups a classification store key is assigned to have to answer a filter on it.
 *
 * ALL ignores the groups that hold no value for the key, rather than demanding one from every
 * assigned group: keys are assigned far more widely than they are filled, so the strict reading
 * would match nothing. What it rules out is a group that holds a value and does not match it.
 */
enum ClassificationStoreGroupScope: string
{
    case ANY = 'any';
    case ALL = 'all';
}
