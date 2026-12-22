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

namespace Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage\Pql;

use Doctrine\Common\Lexer\Token;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\QueryLanguage\QueryTokenType;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\QueryLanguage\ParsingException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\QueryLanguage\ParseResult;
use Pimcore\Bundle\GenericDataIndexBundle\Model\QueryLanguage\ParseResultSubQuery;
use Pimcore\Bundle\GenericDataIndexBundle\Model\SearchIndex\IndexEntity;
use Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage\ParserInterface;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\QueryLanguage\ClassificationStorePqlHandler;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\QueryLanguage\PqlAdapterInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathSet;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexEntityServiceInterface;

/**
 * @internal
 */
final class Parser implements ParserInterface
{
    private const FIELD_NAME_TOKENS = [
        QueryTokenType::T_FIELDNAME,
        QueryTokenType::T_RELATION_FIELD,
    ];

    private const OPERATOR_TOKENS = [
        QueryTokenType::T_EQ,
        QueryTokenType::T_NEQ,
        QueryTokenType::T_GT,
        QueryTokenType::T_LT,
        QueryTokenType::T_GTE,
        QueryTokenType::T_LTE,
        QueryTokenType::T_LIKE,
        QueryTokenType::T_NOT_LIKE,
        QueryTokenType::T_IN,
    ];

    private const NUMERIC_TOKENS = [
        QueryTokenType::T_INTEGER,
        QueryTokenType::T_FLOAT,
    ];

    private const VALUE_TOKENS = [
        QueryTokenType::T_STRING,
        QueryTokenType::T_NULL,
        QueryTokenType::T_EMPTY,
        ...self::NUMERIC_TOKENS,
    ];

    private int $index = 0;

    /**
     * Classification store addresses already resolved in this parse, by field name. The resolution
     * reads the key configuration and walks every searched index's mapping, and it depends only on
     * the name, the mapping and the entity - none of which change while one query is parsed - so a
     * name asked for a second time (every value of an `IN` list, or the same field compared twice)
     * is answered from here instead of from another round trip.
     *
     * @var array<string, KeyPathSet|null>
     */
    private array $storeKeyPaths = [];

    public function __construct(
        private readonly PqlAdapterInterface $pqlAdapter,
        private readonly IndexEntityServiceInterface $indexEntityService,
        private readonly string $query = '',
        /** @var Token[] */
        private readonly array $tokens = [],
        private readonly array $indexMapping = [],
        private readonly ?ClassificationStorePqlHandler $classificationStoreHandler = null,
        private readonly ?IndexEntity $indexEntity = null,
    ) {
    }

    public function apply(
        string $query,
        array $tokens,
        array $indexMapping,
        ?IndexEntity $indexEntity = null
    ): ParserInterface {
        return new Parser(
            $this->pqlAdapter,
            $this->indexEntityService,
            $query,
            $tokens,
            $indexMapping,
            $this->classificationStoreHandler,
            $indexEntity
        );
    }

    private function currentToken(): ?Token
    {
        return $this->tokens[$this->index] ?? null;
    }

    private function advance(): void
    {
        ++$this->index;
    }

    /**
     * @throws ParsingException
     */
    private function validateCurrentTokenNotEmpty(): void
    {
        if ($this->currentToken() === null) {
            $this->throwParsingException('some token', 'end of input. Seems query is truncated');
        }
    }

    /**
     * @throws ParsingException
     */
    private function expectRightParenthesis(): void
    {
        $this->validateCurrentTokenNotEmpty();
        $token = $this->currentToken();
        if (!$token || !$token->isA(QueryTokenType::T_RPAREN)) {
            $this->throwParsingException(
                'token type `' . QueryTokenType::T_RPAREN->value . '`',
                '`' . ($token->type ?? 'null') . '`'
            );
        }
        $this->advance();
    }

    /**
     * @throws ParsingException
     */
    private function parseCondition(array &$subQueries): array|ParseResultSubQuery
    {
        $expr = $this->parseExpression($subQueries);
        while ($token = $this->currentToken()) {
            $this->validateCurrentTokenNotEmpty(); // Ensure the loop hasn't encountered unexpected end of input
            if ($token->isA(QueryTokenType::T_AND, QueryTokenType::T_OR)) {
                $this->advance(); // Skip the logical operator
                $rightExpr = $this->parseExpression($subQueries);
                if ($token->isA(QueryTokenType::T_AND)) {
                    $expr = ['bool' => ['must' => [$expr, $rightExpr]]];
                } else {
                    $expr = ['bool' => ['should' => [$expr, $rightExpr], 'minimum_should_match' => 1]];
                }
            } else {
                break;
            }
        }

        return $expr;
    }

    /**
     * @throws ParsingException
     */
    private function parseExpression(array &$subQueries): array|ParseResultSubQuery
    {
        $this->validateCurrentTokenNotEmpty(); // Check before attempting to parse the expression
        $token = $this->currentToken();

        if ($token?->isA(QueryTokenType::T_LPAREN)) {
            $this->advance(); // Skip '('
            $expr = $this->parseCondition($subQueries);
            $this->expectRightParenthesis(); // Ensure ')' is present

            return $expr;
        }

        if ($token?->isA(QueryTokenType::T_QUERY_STRING)) {
            $this->advance();

            return $this->pqlAdapter->translateToQueryStringQuery($token?->value); //@phpstan-ignore-line
        }

        return $this->parseComparison($subQueries);
    }

    /**
     * @throws ParsingException
     */
    private function parseComparison(array &$subQueries): array|ParseResultSubQuery
    {
        $this->validateCurrentTokenNotEmpty();

        if (!$this->currentToken() || !$this->currentToken()->isA(...self::FIELD_NAME_TOKENS)) {
            $tokenValue = $this->currentToken()->value ?? 'null';
            $message = null;
            if (in_arrayi($tokenValue, ['and', 'or', 'like', 'not like', 'in', 'null', 'empty'])) {
                $message = sprintf('Expected %s, found %s.', 'a field name', '`' . $tokenValue . '`')
                    . ' Reserved keywords cannot be used as field name.';
            }
            $this->throwParsingException('a field name', '`' . $tokenValue . '`', $message);
        }

        /** @var Token $fieldToken */
        $fieldToken = $this->currentToken();
        $fieldType = $fieldToken->type;
        $field = $fieldToken->value;
        $this->advance(); // Move to operator
        $this->validateCurrentTokenNotEmpty();

        $operatorToken = $this->currentToken();

        if ($operatorToken === null || !$operatorToken->isA(...self::OPERATOR_TOKENS)) {
            $this->throwParsingException('a comparison operator', '`' . $operatorToken->value . '`');
        }

        $this->advance(); // Move to value
        $this->validateCurrentTokenNotEmpty();

        if ($operatorToken->isA(QueryTokenType::T_IN)) {
            return $this->parseInComparison($subQueries, $fieldToken, $operatorToken);
        }

        $valueToken = $this->currentToken();
        $this->validateValueToken($valueToken, $operatorToken);

        $this->advance(); // Prepare for next

        if ($fieldType === QueryTokenType::T_RELATION_FIELD) {
            return $this->createSubQuery($subQueries, $field, $fieldToken, $operatorToken, [$valueToken]);
        }

        $operatorTokenType = $operatorToken->type;
        if (!$operatorTokenType instanceof QueryTokenType) {
            $this->throwParsingException(QueryTokenType::class, get_debug_type($operatorTokenType));
        }

        /** @var QueryTokenType $operatorTokenType */
        return $this->buildComparisonQuery(
            $operatorTokenType,
            $fieldToken,
            $field,
            $this->comparisonValue($valueToken)
        );
    }

    /**
     * @throws ParsingException
     */
    private function validateValueToken(?Token $valueToken, Token $operatorToken): void
    {
        // Adjusting expectation for the value type to include both strings and numerics
        if (!$valueToken || !$valueToken->isA(...self::VALUE_TOKENS)) {
            $this->throwParsingException(
                'a string, numeric value or a empty/null keyword',
                '`' . ($valueToken->value ?? 'null') . '`'
            );
        }

        if (!$operatorToken->isA(QueryTokenType::T_EQ, QueryTokenType::T_NEQ)
            && $valueToken->isA(QueryTokenType::T_NULL, QueryTokenType::T_EMPTY)
        ) {
            $this->throwParsingException(
                'a valid value',
                '`' . $valueToken->value . '`',
                'Operator `' . $operatorToken->value . '` does not support null/empty values'
            );
        }
    }

    /**
     * `IN` is `=` joined by `OR`: every listed value is translated exactly as `= value` would be.
     *
     * @throws ParsingException
     */
    private function parseInComparison(
        array &$subQueries,
        Token $fieldToken,
        Token $operatorToken
    ): array|ParseResultSubQuery {
        $valueTokens = $this->parseValueList($operatorToken);

        if ($fieldToken->isA(QueryTokenType::T_RELATION_FIELD)) {
            return $this->createSubQuery($subQueries, $fieldToken->value, $fieldToken, $operatorToken, $valueTokens);
        }

        $clauses = array_map(
            fn (Token $valueToken) => $this->buildComparisonQuery(
                QueryTokenType::T_EQ,
                $fieldToken,
                $fieldToken->value,
                $this->comparisonValue($valueToken)
            ),
            $valueTokens
        );

        return ['bool' => ['should' => $clauses, 'minimum_should_match' => 1]];
    }

    /**
     * @return Token[]
     *
     * @throws ParsingException
     */
    private function parseValueList(Token $operatorToken): array
    {
        $token = $this->currentToken();
        if (!$token || !$token->isA(QueryTokenType::T_LPAREN)) {
            $this->throwParsingException(
                'token type `' . QueryTokenType::T_LPAREN->value . '`',
                '`' . ($token->value ?? 'null') . '`'
            );
        }

        $valueTokens = [];
        do {
            $this->advance(); // Skip '(' or ','
            $this->validateCurrentTokenNotEmpty();
            $valueToken = $this->currentToken();
            $this->validateValueToken($valueToken, $operatorToken);
            $valueTokens[] = $valueToken;
            $this->advance();
            $this->validateCurrentTokenNotEmpty();
            $separator = $this->currentToken();
            if (!$separator->isA(QueryTokenType::T_COMMA, QueryTokenType::T_RPAREN)) {
                $this->throwParsingException('a `,` or `)`', '`' . $separator->value . '`');
            }
        } while ($separator->isA(QueryTokenType::T_COMMA));

        $this->advance(); // Skip ')'

        return $valueTokens;
    }

    /**
     * What the comparison compares against: a number where the token carries one, and the keyword
     * itself where it is `null` or `empty`, which the adapters translate on their own.
     */
    private function comparisonValue(Token $valueToken): mixed
    {
        if ($valueToken->isA(QueryTokenType::T_NULL)) {
            return QueryTokenType::T_NULL;
        }

        if ($valueToken->isA(QueryTokenType::T_EMPTY)) {
            return QueryTokenType::T_EMPTY;
        }

        return $valueToken->isA(...self::NUMERIC_TOKENS)
            ? $this->stringToNumber($valueToken->value)
            : $valueToken->value;
    }

    /**
     * A classification store key is an address of its own, so it is resolved before the field name
     * resolution that would reject it for not existing under any single group.
     *
     * @throws ParsingException
     */
    private function buildComparisonQuery(
        QueryTokenType $operatorTokenType,
        Token $fieldToken,
        string $field,
        mixed $value
    ): array {
        $handler = $this->classificationStoreHandler;
        if ($handler !== null) {
            $keyPaths = $this->storeKeyPaths($handler, $field);
            if ($keyPaths !== null) {
                return $handler->build($operatorTokenType, $keyPaths, $value);
            }
        }

        return $this->pqlAdapter->translateOperatorToSearchQuery(
            $operatorTokenType,
            $this->handleFieldName($fieldToken, $field, $this->indexMapping, null),
            $value
        );
    }

    /**
     * The store addresses of one field name, resolved on the first comparison that asks for them
     * and reused by every later one in the same parse.
     */
    private function storeKeyPaths(ClassificationStorePqlHandler $handler, string $field): ?KeyPathSet
    {
        if (!array_key_exists($field, $this->storeKeyPaths)) {
            $this->storeKeyPaths[$field] = $handler->tryResolve(
                $field,
                $this->indexMapping,
                $this->indexEntity
            );
        }

        return $this->storeKeyPaths[$field];
    }

    /**
     * @throws ParsingException
     */
    private function handleFieldName(
        Token $fieldToken,
        string $fieldName,
        array $indexMapping,
        ?IndexEntity $targetEntity
    ): string {
        $originalFieldName = $fieldName;
        $fieldName = $this->pqlAdapter->transformFieldName($fieldName, $indexMapping, $targetEntity);

        if (empty($indexMapping)) {
            return $fieldName;
        }

        $errorMessage = $this->pqlAdapter->validateFieldName(
            $originalFieldName,
            $fieldName,
            $indexMapping,
            $targetEntity
        );

        if ($errorMessage) {
            $this->throwParsingException(
                $targetEntity ? 'a valid relation field name' : 'a valid field name',
                '`' . $originalFieldName . '`',
                $errorMessage,
                $fieldToken
            );
        }

        return $fieldName;
    }

    private function stringToNumber(string $string): int|float
    {
        if (!is_numeric($string)) {
            return 0;
        }

        return str_contains($string, '.') ? (float)$string : (int)$string;
    }

    /**
     * @throws ParsingException
     */
    private function createSubQuery(
        array &$subQueries,
        string $field,
        Token $fieldToken,
        Token $operatorToken,
        array $valueTokens
    ): ParseResultSubQuery {

        $subQueryId = uniqid('subquery_', true);
        $fieldParts = explode(':', $field);
        [$relationFieldPath, $targetPath] = $fieldParts;

        $targetPathParts = explode('.', $targetPath);

        $targetType = array_shift($targetPathParts);
        $targetFieldname = implode('.', $targetPathParts);

        // The sub-query is re-lexed before it is parsed, and the lexer that produced these tokens
        // has already unescaped them - it collapses a doubled quote of EITHER kind to a single one
        // (Lexer.php:116) - so re-emitting a value as a literal has to double both again. Without
        // that, a value holding a quote renders a target query the sub-query lexer reads
        // differently from the one the user wrote, or cannot read at all.
        $values = array_map(
            fn (Token $valueToken) => $valueToken->type === QueryTokenType::T_STRING
                ? '"' . str_replace(['"', "'"], ['""', "''"], (string) $valueToken->value) . '"'
                : $valueToken->value,
            $valueTokens
        );
        $value = $operatorToken->isA(QueryTokenType::T_IN) ? '(' . implode(',', $values) . ')' : $values[0];

        $relationFieldPath = $this->handleFieldName(
            $fieldToken,
            $relationFieldPath,
            $this->indexMapping,
            $this->indexEntityService->getByEntityName($targetType)
        );

        $subQuery = new ParseResultSubQuery(
            $subQueryId,
            $relationFieldPath,
            $targetType,
            $targetFieldname . ' ' . $operatorToken->value . ' ' . $value,
            $fieldToken->position + strlen($field) - strlen($targetFieldname),
        );

        $subQueries[$subQueryId] = $subQuery;

        return $subQuery;

    }

    /**
     * @throws ParsingException
     */
    public function parse(): ParseResult
    {
        $subQueries = [];
        $query = $this->parseCondition($subQueries);

        if ($token = $this->currentToken()) {
            $this->throwParsingException('end of input', '`' . $token->value . '`');
        }

        return new ParseResult($query, $subQueries);
    }

    /**
     * @throws ParsingException
     */
    private function throwParsingException(
        string $expected,
        string $found,
        ?string $message = null,
        ?Token $token = null
    ): void {
        $token = $token ?? $this->currentToken();

        throw new ParsingException($this->query, $expected, $found, $token, $message);
    }
}
