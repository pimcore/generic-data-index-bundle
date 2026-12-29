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

namespace Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage;

use Pimcore\Bundle\GenericDataIndexBundle\Exception\QueryLanguage\ParsingException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\QueryLanguage\ParseResultSubQuery;
use Pimcore\Bundle\GenericDataIndexBundle\Model\QueryLanguage\SubQueryResultList;
use Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage\ProcessorInterface;
use Pimcore\Model\User;

/**
 * @internal
 */
interface SubQueriesProcessorInterface
{
    /**
     * @param ParseResultSubQuery[] $subQueries
     * @param User|null $user if set, the sub-queries only match elements this user may view
     *
     * @throws ParsingException
     */
    public function processSubQueries(
        ProcessorInterface $processor,
        string $originalQuery,
        array $subQueries,
        ?User $user = null
    ): SubQueryResultList;
}
