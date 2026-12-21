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

namespace Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType;

use Pimcore\Bundle\GenericDataIndexBundle\Enum\Search\ClassificationStoreGroupScope;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\InvalidArgumentException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\Basic\BooleanFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\Basic\IntegerFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\Basic\NumberFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\FullTextSearch\FullTextSearch;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\FullTextSearch\WildcardSearch;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\SearchModifierInterface;

/**
 * Filters one classification store key across every group it is assigned to, where
 * {@see ClassificationStoreFilter} filters it in one named group.
 *
 * The key is named rather than addressed, because its address is per group and the point of this
 * filter is not to have to name them: the groups are read from the index mapping of the search.
 * The locale is the language node to restrict to, and null - the default - means every node the
 * key is indexed under, which for a key that is not localized is the non-localized one alone.
 *
 * A filter may carry several sub-modifiers - a quantity value's value and unit, an RGBA colour's
 * four channels - and they are one condition on one group: a group satisfies the filter only by
 * satisfying all of them, never by one group answering for another.
 *
 * A sub-modifier's own field name names the key in its first segment and, in the rest, whatever
 * it reads below the key - `<key>.value` for a quantity value. The first segment is replaced by
 * each address the key resolved to, so a caller holding a name rather than an index segment
 * writes the name there, and a name standing for several keys of one group is asked of each.
 *
 * A key assigned across a very large store occupies more addresses than one query may hold; the
 * search then fails with an explanatory exception rather than silently, and the limit is the
 * `classification_store_max_filter_paths` search setting.
 *
 * The aliases below are the accepted sub-modifiers, which PHP repeats in every signature because
 * it has no type alias of its own; they are split only to keep the lines readable.
 *
 * @phpstan-type ValueSubModifier BooleanFilter|IntegerFilter|NumberFilter|NumberRangeFilter|DateFilter|TimeFilter
 * @phpstan-type TextSubModifier FullTextSearch|WildcardSearch|MultiSelectFilter|BooleanMultiSelectFilter
 * @phpstan-type SubModifier ValueSubModifier|TextSubModifier
 */
final readonly class ClassificationStoreKeyFilter implements SearchModifierInterface
{
    /**
     * @param list<SubModifier> $subModifiers
     */
    private function __construct(
        private string $fieldName,
        private ?string $keyName,
        private ?string $keySegment,
        private array $subModifiers,
        private ?string $locale = null,
        private ClassificationStoreGroupScope $groupScope = ClassificationStoreGroupScope::ANY,
    ) {
    }

    /**
     * Addresses the key by the name a person knows it under, which is looked up against the store
     * the field belongs to. A name is not an address: it may stand for several keys of one store,
     * and every one of them is then spanned.
     *
     * @param SubModifier|list<SubModifier> $subModifiers
     */
    public static function byName(
        string $fieldName,
        string $keyName,
        BooleanFilter|DateFilter|FullTextSearch|IntegerFilter|MultiSelectFilter|BooleanMultiSelectFilter|
        NumberFilter|NumberRangeFilter|WildcardSearch|TimeFilter|array $subModifiers,
        ?string $locale = null,
        ClassificationStoreGroupScope $groupScope = ClassificationStoreGroupScope::ANY
    ): self {
        return new self(
            $fieldName,
            $keyName,
            null,
            self::normalizeSubModifiers($subModifiers),
            $locale,
            $groupScope
        );
    }

    /**
     * Addresses the key by its index segment, for a caller that resolved one already - which is
     * unambiguous, reads no configuration, and is what a caller holding a key id should use.
     *
     * @param SubModifier|list<SubModifier> $subModifiers
     */
    public static function bySegment(
        string $fieldName,
        string $keySegment,
        BooleanFilter|DateFilter|FullTextSearch|IntegerFilter|MultiSelectFilter|BooleanMultiSelectFilter|
        NumberFilter|NumberRangeFilter|WildcardSearch|TimeFilter|array $subModifiers,
        ?string $locale = null,
        ClassificationStoreGroupScope $groupScope = ClassificationStoreGroupScope::ANY
    ): self {
        return new self(
            $fieldName,
            null,
            $keySegment,
            self::normalizeSubModifiers($subModifiers),
            $locale,
            $groupScope
        );
    }

    public function getFieldName(): string
    {
        return $this->fieldName;
    }

    /** The key's name, null when it was addressed by segment. */
    public function getKeyName(): ?string
    {
        return $this->keyName;
    }

    /** The key's index segment, null when it was addressed by name. */
    public function getKeySegment(): ?string
    {
        return $this->keySegment;
    }

    /**
     * The first condition, kept for callers that pass and read exactly one.
     */
    public function getSubModifier(): BooleanFilter|DateFilter|FullTextSearch|IntegerFilter|
    MultiSelectFilter|BooleanMultiSelectFilter|NumberFilter|NumberRangeFilter|WildcardSearch|TimeFilter
    {
        return $this->subModifiers[0];
    }

    /**
     * Every condition the filter carries. They are one question about one group, so a group
     * satisfies the filter only by satisfying all of them.
     *
     * @return list<SubModifier>
     */
    public function getSubModifiers(): array
    {
        return $this->subModifiers;
    }

    public function getLocale(): ?string
    {
        return $this->locale;
    }

    /**
     * How many of the key's groups have to answer the conditions; ANY unless the caller says so.
     */
    public function getGroupScope(): ClassificationStoreGroupScope
    {
        return $this->groupScope;
    }

    /**
     * The array form is documented as mixed on purpose: the signature cannot type its elements, so
     * they are checked here rather than failing much later, inside the query builder, with nothing
     * naming this filter.
     *
     * @param SubModifier|array<array-key, mixed> $subModifiers
     *
     * @return list<SubModifier>
     */
    private static function normalizeSubModifiers(
        BooleanFilter|DateFilter|FullTextSearch|IntegerFilter|MultiSelectFilter|BooleanMultiSelectFilter|
        NumberFilter|NumberRangeFilter|WildcardSearch|TimeFilter|array $subModifiers
    ): array {
        if (!is_array($subModifiers)) {
            return [$subModifiers];
        }

        if ($subModifiers === []) {
            throw new InvalidArgumentException('A classification store key filter needs at least one sub-modifier.');
        }

        $normalized = [];
        foreach ($subModifiers as $subModifier) {
            if (!$subModifier instanceof BooleanFilter
                && !$subModifier instanceof DateFilter
                && !$subModifier instanceof FullTextSearch
                && !$subModifier instanceof IntegerFilter
                && !$subModifier instanceof MultiSelectFilter
                && !$subModifier instanceof BooleanMultiSelectFilter
                && !$subModifier instanceof NumberFilter
                && !$subModifier instanceof NumberRangeFilter
                && !$subModifier instanceof WildcardSearch
                && !$subModifier instanceof TimeFilter
            ) {
                throw new InvalidArgumentException(sprintf(
                    'Sub-modifier of type "%s" is not supported by a classification store key filter.',
                    get_debug_type($subModifier)
                ));
            }

            $normalized[] = $subModifier;
        }

        return $normalized;
    }
}
