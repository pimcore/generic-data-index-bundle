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

namespace Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\Search\Modifier\Filter;

use Pimcore\Bundle\GenericDataIndexBundle\Attribute\Search\AsSearchModifierHandler;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\Search\ClassificationStoreGroupScope;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\DefaultSearch\ConditionType;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\FieldCategory;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Modifier\SearchModifierContextInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Query\BoolQuery;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Query\MatchNoneQuery;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Query\NestedFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Query\SimpleQueryStringFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\DefaultSearch\Query\TermsFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Interfaces\SearchInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\MappedFieldPathDeclaration;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\Basic\BooleanFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\Basic\IntegerFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\Basic\NumberFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\BooleanMultiSelectFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\ClassificationStoreFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\ClassificationStoreKeyFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\DateFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\MultiSelectFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\NestedFilter as NestedFilterParam;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\NumberRangeFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\TimeFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\FullTextSearch\FullTextSearch;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\FullTextSearch\WildcardSearch;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\SearchModifierInterface;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\Search\Modifier\FullTextSearch\FullTextSearchHandlers;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\MappedFieldPathServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\SearchKeyPathResolverInterface;

/**
 * @internal
 */
final readonly class NestedTypeFilters
{
    /**
     * The metadata field holding the concrete index a document lives in, which is how a query names
     * a subset of the indices behind an alias.
     */
    private const INDEX_META_FIELD = '_index';

    public function __construct(
        private BasicFilters $basicFilters,
        private FieldTypeFilters $fieldTypeFilters,
        private FullTextSearchHandlers $fullTextSearchHandlers,
        private MappedFieldPathServiceInterface $mappedFieldPathService,
        private SearchKeyPathResolverInterface $searchKeyPathResolver
    ) {
    }

    #[AsSearchModifierHandler]
    public function handleNestedFilter(
        NestedFilterParam $filter,
        SearchModifierContextInterface $context
    ): void {
        $subQuery = $this->getSubQuery($filter, $context->getOriginalSearch());
        if ($subQuery === null) {
            return;
        }

        $context->getSearch()->addQuery(
            new NestedFilter($this->buildFieldPrefix($filter->getFieldName()), $subQuery)
        );
    }

    /**
     * A filter asking for a *missing* value has its group, language node and key checked against the
     * mapping before the sub-modifier is built, and an address the mapping does not declare matches
     * nothing.
     *
     * This is what makes the documented guarantee - a node the key is not indexed under is an empty
     * result, not an error - hold for that filter too. A sub-modifier that compares a value to
     * something cannot match an absent path and gave the empty result on its own, but one that asks
     * for a missing value is `must_not exists` and an absent path *satisfies* it, so under a wrong
     * language node it returned every element that has the group at all - including the ones whose
     * value sits under the node the key really is indexed under, which is the opposite of the promise.
     *
     * The address is settled from the mapping rather than from the key's localization flag, which
     * keeps that rule in the one place that owns it: the mapping is what the write side declared from
     * it, so the read side never re-derives it and the two cannot disagree. It is also the only answer
     * that stays right on an index upgraded in place, where a language node dynamic mapping created
     * before `dynamic: false` is still declared and really does hold values - the flag alone would
     * rule out a node that works. On an index built from scratch the undeclared node is not filterable
     * by design, which the upgrade notes already state.
     *
     * The answer is kept per index, because a search can read more than one. A classless data object
     * search names the global alias - IndexNameResolver::resolveIndexName() falls back to it when the
     * search carries no class - so every class index is behind it at once, and a key that inherits the
     * localized field of one class while being flagged not localized in another is declared under the
     * language node of the first class's index only.
     *
     * One index declaring the address therefore cannot settle it for the rest. The filter is narrowed
     * to the indices that do declare it, which leaves the others contributing nothing instead of
     * contributing every object whose value sits under the node their own key is indexed under. The
     * narrowing is on `_index`, so it also rules out the indices of classes that have no such field at
     * all, which the nested clause cannot be built against.
     */
    #[AsSearchModifierHandler]
    public function handleClassificationStoreFilter(
        ClassificationStoreFilter $filter,
        SearchModifierContextInterface $context
    ): void {
        $declaration = $this->resolveMissingValueDeclaration($filter, $context->getOriginalSearch());

        if ($declaration->isUndeclaredEverywhere()) {
            $context->getSearch()->addQuery(new MatchNoneQuery());

            return;
        }

        $subQuery = $this->getSubQuery($filter, $context->getOriginalSearch());
        if ($subQuery === null) {
            return;
        }

        if ($declaration->isDeclaredByPartOfTheIndices()) {
            $context->getSearch()->addQuery(
                new TermsFilter(
                    field: self::INDEX_META_FIELD,
                    terms: $declaration->getDeclaringIndices()
                )
            );
        }

        $context->getSearch()->addQuery(
            new NestedFilter($this->buildFieldPrefix($filter->getFieldName()), $subQuery)
        );
    }

    /**
     * What the mappings say about the key a missing-value filter addresses, under the node it
     * addresses it in. Only such a filter is asked about, so nothing that already returned the empty
     * result changes behaviour or pays for a mapping lookup - every other sub-modifier gets the
     * unanswered declaration, whose predicates are both false.
     *
     * The sub-modifier's field name resolution setting is passed with the path, because the path is
     * only the address the guard is about if the query reads the same one. The sub-query builders
     * resolve the field name when the sub-modifier asks them to - {@see BasicFilters::getBooleanQuery()}
     * and {@see FieldTypeFilters::getBooleanMultiSelectFilter()} - which can address a sub-field of the
     * key instead: a text key carries a `keyword` multi-field and the query reads that one. Resolution
     * answers over all the indices behind the alias at once, so one index having the multi-field moves
     * the query onto it for every index, and a guard answered on the bare path would still admit an
     * index that declares the key without it - whose objects then satisfy `must_not exists` on a
     * sub-field they do not have, which is the case this guard exists for.
     */
    private function resolveMissingValueDeclaration(
        ClassificationStoreFilter $filter,
        SearchInterface $search
    ): MappedFieldPathDeclaration {
        $subModifier = $filter->getSubModifier();
        $keyName = $this->getMissingValueKeyName($subModifier);
        if ($keyName === null) {
            return MappedFieldPathDeclaration::unanswered();
        }

        return $this->mappedFieldPathService->resolveDeclaration(
            $search,
            $this->buildStoreFieldPrefix($filter) . '.' . $keyName,
            pqlFieldNameResolutionEnabled: $this->isPqlFieldNameResolutionEnabled($subModifier),
        );
    }

    /**
     * Whether the sub-query the missing-value filter builds will have its field name resolved, which
     * is the sub-modifier's own setting and defaults to on. The two sub-modifiers asked about here are
     * the two {@see self::getMissingValueKeyName()} answers for; anything else is not asked.
     */
    private function isPqlFieldNameResolutionEnabled(SearchModifierInterface $subModifier): bool
    {
        return match (true) {
            $subModifier instanceof BooleanFilter => $subModifier->isPqlFieldNameResolutionEnabled(),

            $subModifier instanceof BooleanMultiSelectFilter => $subModifier->isPqlFieldNameResolutionEnabled(),

            default => false,
        };
    }

    /**
     * The key of a sub-modifier that asks for a missing value, and null for every other one - which is
     * what decides whether the address has to be checked at all.
     *
     * These two are the whole set: a null `BooleanFilter` is `must_not exists`
     * ({@see BasicFilters::getBooleanQuery()}), and a null in a `BooleanMultiSelectFilter`'s value list
     * is the same clause, alone or in a `should` beside the terms
     * ({@see FieldTypeFilters::getBooleanMultiSelectFilter()}). Every other sub-modifier compares a
     * value to something and cannot match an absent path, so it gave the empty result already.
     * `MultiSelectFilter` can match a missing value too, but only for a top-level field - it keeps
     * exact matching under a prefix, which is the only way it is reached from here.
     */
    private function getMissingValueKeyName(SearchModifierInterface $subModifier): ?string
    {
        return match (true) {
            $subModifier instanceof BooleanFilter => $subModifier->getSearchTerm() === null
                ? $subModifier->getFieldName()
                : null,

            $subModifier instanceof BooleanMultiSelectFilter => in_array(
                null,
                $subModifier->getValues(),
                true
            ) ? $subModifier->getField() : null,

            default => null,
        };
    }

    /**
     * The same question asked of every group the key is assigned to, inside the one nested clause
     * they all sit under. A key no group of the searched indices declares is not an address at
     * all, and matches nothing rather than everything.
     *
     * A filter carrying several conditions - a quantity value's value and unit, an RGBA colour's
     * four channels - is one question, so all of them are asked of the SAME address and the
     * groups are ORed over those conjunctions. Rendering each condition as its own disjunction
     * instead lets different groups satisfy different conditions, which matches elements no group
     * matches.
     */
    #[AsSearchModifierHandler]
    public function handleClassificationStoreKeyFilter(
        ClassificationStoreKeyFilter $filter,
        SearchModifierContextInterface $context
    ): void {
        $search = $context->getOriginalSearch();
        $keyPaths = $this->searchKeyPathResolver->resolveForSearch(
            $search,
            $filter->getFieldName(),
            $filter->getKeyName(),
            $filter->getKeySegment(),
            $filter->getLocale()
        );

        if ($keyPaths === null) {
            $context->getSearch()->addQuery(new MatchNoneQuery());

            return;
        }

        $matchingGroups = [];
        $groupsWithAValue = [];
        $failingGroups = [];

        foreach ($keyPaths->getPathsByPrefix() as $prefix => $paths) {
            $groupMatches = $this->buildGroupQuery($filter, $prefix, $paths, $search);
            if ($groupMatches === null) {
                continue;
            }

            $hasValue = $this->groupHoldsAValue($paths);

            $matchingGroups[] = $groupMatches;
            $groupsWithAValue[] = $hasValue;
            $failingGroups[] = ['bool' => ['must' => [$hasValue], 'must_not' => [$groupMatches]]];
        }

        if ($matchingGroups === []) {
            return;
        }

        if ($filter->getGroupScope() === ClassificationStoreGroupScope::ALL) {
            $context->getSearch()->addQuery($this->buildAllGroupsQuery(
                $keyPaths->getNestedPath(),
                $groupsWithAValue,
                $failingGroups
            ));

            return;
        }

        $context->getSearch()->addQuery(
            new NestedFilter($keyPaths->getNestedPath(), $this->anyOf($matchingGroups))
        );
    }

    /**
     * What one group has to hold for the filter to be satisfied there: the conditions asked of
     * each address the key occupies in that group, any of which answers for the group.
     *
     * The conditions are rendered per address and not once per group, because an addressed name
     * can stand for several keys of one group and the "holds a value" guard of the ALL scope
     * covers every one of them. Rendered once, the conditions would carry the single key the
     * caller named in the sub-modifier's own field name, and the guard would see a key the
     * conditions could never match.
     *
     * Null when the filter renders to nothing at all for this group.
     *
     * @param list<string> $paths
     */
    private function buildGroupQuery(
        ClassificationStoreKeyFilter $filter,
        string $prefix,
        array $paths,
        SearchInterface $search
    ): ?array {
        $conjunctions = [];
        foreach ($paths as $path) {
            $conjunction = $this->buildKeyConjunction($filter, $prefix, $path, $search);
            if ($conjunction !== null) {
                $conjunctions[] = $conjunction;
            }
        }

        if ($conjunctions === []) {
            return null;
        }

        // A group holding the key once is its own answer, and the bool wrapper would add a level.
        return count($conjunctions) === 1 ? $conjunctions[0] : $this->anyOf($conjunctions);
    }

    /**
     * Every condition of the filter against one address, which that address satisfies only as a
     * whole. Null when the filter renders to nothing at all against it.
     */
    private function buildKeyConjunction(
        ClassificationStoreKeyFilter $filter,
        string $prefix,
        string $path,
        SearchInterface $search
    ): ?array {
        $conditions = [];
        foreach ($filter->getSubModifiers() as $subModifier) {
            $subQuery = $this->buildSubQuery($subModifier, $prefix, $search, $this->addressRead($subModifier, $path));
            if ($subQuery !== null) {
                $conditions[] = $subQuery;
            }
        }

        if ($conditions === []) {
            return null;
        }

        // A lone condition is its own conjunction, and the bool wrapper would only add a level.
        return count($conditions) === 1 ? $conditions[0] : ['bool' => ['must' => $conditions]];
    }

    /**
     * The field one sub-modifier reads for one resolved address: the address itself, plus
     * whatever the sub-modifier names below the key - the `.value` of a quantity value, say.
     *
     * The first segment of a sub-modifier's own field name is how the caller names the key, and
     * the resolved address replaces it. That is what lets the same sub-modifier be asked of every
     * address the key occupies, including the addresses of a caller that holds a name rather than
     * an index segment and cannot write one. Null for a sub-modifier that reads no single field,
     * which is rendered against the whole search instead of an address.
     */
    private function addressRead(SearchModifierInterface $subModifier, string $path): ?string
    {
        $fieldName = match (true) {
            $subModifier instanceof BooleanFilter,
            $subModifier instanceof IntegerFilter,
            $subModifier instanceof NumberFilter,
            $subModifier instanceof WildcardSearch => $subModifier->getFieldName(),

            $subModifier instanceof BooleanMultiSelectFilter,
            $subModifier instanceof DateFilter,
            $subModifier instanceof MultiSelectFilter,
            $subModifier instanceof NumberRangeFilter,
            $subModifier instanceof TimeFilter => $subModifier->getField(),

            default => null,
        };

        if ($fieldName === null) {
            return null;
        }

        $belowTheKey = strstr($fieldName, '.');

        return $belowTheKey === false ? $path : $path . $belowTheKey;
    }

    /**
     * "No group that holds a value for the key fails the conditions", plus the guard that some
     * group holds one - without it an element with no value anywhere would satisfy the negation.
     *
     * The groups that hold nothing are ignored on purpose: a key is assigned to far more groups
     * than it is ever filled in, so demanding a matching value from every assigned group would
     * match nothing at all.
     *
     * @param list<array<string, mixed>> $groupsWithAValue
     * @param list<array<string, mixed>> $failingGroups
     */
    private function buildAllGroupsQuery(string $nestedPath, array $groupsWithAValue, array $failingGroups): BoolQuery
    {
        return new BoolQuery([
            // `filter` rather than `must`: the clause decides membership, it should not score.
            ConditionType::FILTER->value => new NestedFilter($nestedPath, $this->anyOf($groupsWithAValue)),
            ConditionType::MUST_NOT->value => new NestedFilter($nestedPath, $this->anyOf($failingGroups)),
        ]);
    }

    /**
     * One group holds a value for the key, which is any of the addresses it occupies there: an
     * addressed name can stand for several keys of the same group.
     *
     * @param list<string> $paths
     *
     * @return array<string, mixed>
     */
    private function groupHoldsAValue(array $paths): array
    {
        $exists = array_map(static fn (string $path): array => ['exists' => ['field' => $path]], $paths);

        return count($exists) === 1 ? $exists[0] : $this->anyOf($exists);
    }

    /**
     * @param list<array<string, mixed>> $branches
     *
     * @return array<string, mixed>
     */
    private function anyOf(array $branches): array
    {
        return ['bool' => ['should' => $branches, 'minimum_should_match' => 1]];
    }

    private function getSubQuery(ClassificationStoreFilter|NestedFilterParam $filter, SearchInterface $search): ?array
    {
        $fieldName = $filter instanceof ClassificationStoreFilter
            ? $this->buildStoreFieldPrefix($filter)
            : $this->buildFieldPrefix($filter->getFieldName());

        return $this->buildSubQuery($filter->getSubModifier(), $fieldName, $search);
    }

    /**
     * One sub-modifier rendered against one address. The address is a parameter because a key
     * filtered across its groups renders the same sub-modifier once per group.
     *
     * $resolved is the complete field a key filter resolved for this sub-modifier, which replaces
     * the prefix and the sub-modifier's own field name; every other caller leaves it unset and
     * the sub-modifier names the field below the prefix, as it always did.
     */
    private function buildSubQuery(
        SearchModifierInterface $modifier,
        string $fieldName,
        SearchInterface $search,
        ?string $resolved = null
    ): ?array {
        return match (true) {
            $modifier instanceof BooleanFilter =>
            $this->basicFilters->getBooleanQuery($modifier, $fieldName, $search, $resolved)->toArrayAsSubQuery(),

            $modifier instanceof IntegerFilter, $modifier instanceof NumberFilter =>
            $this->basicFilters->getNumberQuery($modifier, $fieldName, $search, $resolved)->toArrayAsSubQuery(),

            $modifier instanceof DateFilter =>
            $this->fieldTypeFilters->getDateFilterQuery($modifier, $fieldName, $search, $resolved)->toArray(true),

            $modifier instanceof TimeFilter =>
            $this->fieldTypeFilters->getTimeFilterQuery($modifier, $fieldName, $search, $resolved)->toArray(true),

            $modifier instanceof MultiSelectFilter =>
            $this->fieldTypeFilters->getMultiSelectQuery($modifier, $fieldName, $search, $resolved)
                ->toArrayAsSubQuery(),

            $modifier instanceof BooleanMultiSelectFilter =>
            $this->fieldTypeFilters->getBooleanMultiSelectFilter($modifier, $fieldName, $search, $resolved)
                ?->toArrayAsSubQuery(),

            $modifier instanceof NumberRangeFilter =>
            $this->fieldTypeFilters->getNumberRangeFilter($modifier, $fieldName, $search, $resolved)->toArray(true),

            $modifier instanceof WildcardSearch =>
            $this->fullTextSearchHandlers->getWildCardSubQuery($modifier, $fieldName, $search, $resolved)
                ?->toArrayAsSubQuery(),

            $modifier instanceof FullTextSearch => $this->handleFullTextSearch($modifier),

            default => null
        };
    }

    private function buildFieldPrefix(string $fieldName): string
    {
        return  FieldCategory::STANDARD_FIELDS->value . '.' . $fieldName;
    }

    private function buildStoreFieldPrefix(ClassificationStoreFilter $filter): string
    {
        return sprintf(
            '%s.%s.%s.%s',
            FieldCategory::STANDARD_FIELDS->value,
            $filter->getFieldName(),
            $filter->getGroup(),
            $filter->getLocale(),
        );
    }

    private function handleFullTextSearch(FullTextSearch $modifier): ?array
    {
        if (empty($modifier->getSearchTerm())) {
            return null;
        }

        return (new SimpleQueryStringFilter(
            $modifier->getSearchTerm(),
            $modifier->getDefaultOperator(),
            $modifier->getFields(),
            $modifier->getFlags(),
        ))->toArrayAsSubQuery();
    }
}
