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

use Pimcore\Bundle\GenericDataIndexBundle\Enum\QueryLanguage\QueryTokenType;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\InvalidArgumentException;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\QueryLanguage\PqlAdapterInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathSet;

/**
 * Turns one comparison against a classification store key into one query over every group the key
 * is assigned to.
 *
 * The comparison is always built in its positive form and negated as a whole afterwards. Negating
 * each address instead would make any object that holds the value in one group satisfy the
 * negation through all the others, which reads as the right answer and is not one.
 *
 * @internal
 */
final readonly class ClassificationStoreQueryBuilder
{
    /** The positive counterpart of each operator that asks for the absence of a match. */
    private const NEGATED_OPERATORS = [
        QueryTokenType::T_NEQ->value => QueryTokenType::T_EQ,
        QueryTokenType::T_NOT_LIKE->value => QueryTokenType::T_LIKE,
    ];

    public function __construct(
        private PqlAdapterInterface $pqlAdapter,
    ) {
    }

    public function build(QueryTokenType $operator, KeyPathSet $keyPaths, mixed $value): array
    {
        $negated = isset(self::NEGATED_OPERATORS[$operator->value]);
        $positive = self::NEGATED_OPERATORS[$operator->value] ?? $operator;

        // `= NULL` and `= EMPTY` are themselves absences: what the groups are asked is the
        // presence they deny, and the denial is the negation around the disjunction
        if ($value === QueryTokenType::T_NULL || $value === QueryTokenType::T_EMPTY) {
            $this->assertEqualityOperator($operator);
            $negated = $operator === QueryTokenType::T_EQ;
            $branches = array_map(
                fn (string $path): array => $this->presence($path, $value),
                $keyPaths->getValuePaths()
            );
        } else {
            $branches = array_map(
                fn (string $path): array => $this->pqlAdapter->translateOperatorToSearchQuery($positive, $path, $value),
                $keyPaths->getValuePaths()
            );
        }

        $query = [
            'nested' => [
                'path' => $keyPaths->getNestedPath(),
                'query' => ['bool' => ['should' => $branches, 'minimum_should_match' => 1]],
            ],
        ];

        return $negated ? ['bool' => ['must_not' => $query]] : $query;
    }

    /**
     * What one address has to hold for the key to count as present there: any value for `NULL`,
     * a value that is not the empty string for `EMPTY`.
     */
    private function presence(string $path, QueryTokenType $value): array
    {
        $exists = ['exists' => ['field' => $path]];
        if ($value === QueryTokenType::T_NULL) {
            return $exists;
        }

        return [
            'bool' => [
                'must' => $exists,
                'must_not' => $this->pqlAdapter->translateOperatorToSearchQuery(QueryTokenType::T_EQ, $path, ''),
            ],
        ];
    }

    private function assertEqualityOperator(QueryTokenType $operator): void
    {
        if ($operator !== QueryTokenType::T_EQ && $operator !== QueryTokenType::T_NEQ) {
            throw new InvalidArgumentException(
                'Operator ' . $operator->value . ' does not support null/empty values'
            );
        }
    }
}
