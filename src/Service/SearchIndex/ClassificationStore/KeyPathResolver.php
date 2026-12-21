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

use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\FieldCategory;
use Pimcore\Bundle\GenericDataIndexBundle\Exception\InvalidArgumentException;

/**
 * Resolves a classification store key named once to every address it occupies, across all groups
 * it is assigned to.
 *
 * Two sources answer two halves of it and neither can answer alone. Configuration says which
 * segments a name stands for and which language nodes each is indexed under; the mapping says
 * which groups of the searched indices declare them. Only the intersection is an address a query
 * can be built against, and taking the language nodes from configuration rather than from the
 * mapping is what keeps a key that is not localized to one clause per group instead of one per
 * language the store declares.
 */
final readonly class KeyPathResolver implements KeyPathResolverInterface
{
    private const VALUE_LEAF = 'value';

    private const PROPERTIES = 'properties';

    public function __construct(
        private KeyLookupInterface $keyLookup,
        private int $maxPaths,
    ) {
    }

    public function resolve(
        string $className,
        string $storeField,
        string $keyName,
        ?string $locale,
        array $indexMappings
    ): ?KeyPathSet {
        $segments = $this->keyLookup->findSegmentsWithLocales($className, $storeField, $keyName);
        if ($segments === []) {
            return null;
        }

        return $this->scan($storeField, $segments, $locale, $indexMappings, $keyName);
    }

    public function resolveBySegment(
        string $storeField,
        string $keySegment,
        ?string $locale,
        array $indexMappings
    ): ?KeyPathSet {
        // a null locale list means "whatever language nodes the mapping declares it under": a caller
        // holding a segment holds no key id either, so there is no configuration to narrow it with
        return $this->scan($storeField, [$keySegment => null], $locale, $indexMappings, $keySegment);
    }

    /**
     * @param array<string, string[]|null> $segments segment => the language nodes it is indexed
     *                                               under, null for every node the mapping declares
     */
    private function scan(
        string $storeField,
        array $segments,
        ?string $locale,
        array $indexMappings,
        string $addressed
    ): ?KeyPathSet {
        $nestedPath = FieldCategory::STANDARD_FIELDS->value . '.' . $storeField;

        $leafByAddress = $this->leafByAddress($nestedPath, $segments, $locale, $indexMappings);
        if ($leafByAddress === []) {
            return null;
        }

        if (count($leafByAddress) > $this->maxPaths) {
            throw new InvalidArgumentException(sprintf(
                'Classification store key `%s` of field `%s` is assigned to too many groups to be '
                . 'filtered across all of them at once: it occupies %d addresses, the limit is %d. '
                . 'Name a single group instead, or raise the limit.',
                $addressed,
                $storeField,
                count($leafByAddress),
                $this->maxPaths
            ));
        }

        $paths = [];
        foreach ($leafByAddress as $address => $hasValueLeaf) {
            $paths[$nestedPath . '.' . $address] = $hasValueLeaf ? '.' . self::VALUE_LEAF : '';
        }

        return new KeyPathSet($nestedPath, $paths);
    }

    /**
     * Every address the key occupies across the searched indices, each with the suffix below it
     * that holds the comparable value.
     *
     * The addresses are collected into a map rather than a list because the indices behind one
     * alias declare the same group under the same name: an address two of them declare is one
     * address a query is built against, and counting it twice would refuse a search that emits a
     * single field address. An index declaring the value leaf settles it for that address alone -
     * a name can stand for several key configurations, and one of them being object-valued says
     * nothing about the others.
     *
     * @param array<string, string[]|null> $segments
     *
     * @return array<string, bool> address => whether it carries a `value` leaf
     */
    private function leafByAddress(
        string $nestedPath,
        array $segments,
        ?string $locale,
        array $indexMappings
    ): array {
        $leafByAddress = [];
        foreach ($indexMappings as $indexMapping) {
            $storeNode = $this->node($nestedPath, $indexMapping['mappings'] ?? []);
            foreach ($this->matchesInStore($storeNode, $segments, $locale) as $match) {
                $address = $match['address'];
                $leafByAddress[$address] = ($leafByAddress[$address] ?? false) || $match['hasValueLeaf'];
            }
        }

        return $leafByAddress;
    }

    /**
     * Every address the key occupies in one index, asked of each group the store node declares.
     *
     * @param array<string, string[]|null> $segments
     *
     * @return list<array{address: string, hasValueLeaf: bool}>
     */
    private function matchesInStore(?array $storeNode, array $segments, ?string $locale): array
    {
        $matches = [];
        foreach ($storeNode[self::PROPERTIES] ?? [] as $groupSegment => $groupNode) {
            $matches = [...$matches, ...$this->matchesInGroup((string) $groupSegment, $groupNode, $segments, $locale)];
        }

        return $matches;
    }

    /**
     * The addresses one group holds, which is one per segment the name stands for and language
     * node that segment is indexed under.
     *
     * @param array<string, string[]|null> $segments
     *
     * @return list<array{address: string, hasValueLeaf: bool}>
     */
    private function matchesInGroup(
        string $groupSegment,
        array $groupNode,
        array $segments,
        ?string $locale
    ): array {
        $matches = [];
        foreach ($segments as $keySegment => $keyLocales) {
            // a segment with no declared language nodes is looked for under every node of the group
            $candidates = $keyLocales ?? array_keys($groupNode[self::PROPERTIES] ?? []);

            foreach ($this->languageNodesToSearch($candidates, $locale) as $keyLocale) {
                $keyNode = $groupNode[self::PROPERTIES][$keyLocale][self::PROPERTIES][$keySegment] ?? null;
                if ($keyNode === null) {
                    continue;
                }

                $matches[] = [
                    'address' => $groupSegment . '.' . $keyLocale . '.' . $keySegment,
                    'hasValueLeaf' => isset($keyNode[self::PROPERTIES][self::VALUE_LEAF]),
                ];
            }
        }

        return $matches;
    }

    /**
     * @param string[] $keyLocales
     *
     * @return string[]
     */
    private function languageNodesToSearch(array $keyLocales, ?string $locale): array
    {
        if ($locale === null) {
            return $keyLocales;
        }

        return in_array($locale, $keyLocales, true) ? [$locale] : [];
    }

    private function node(string $path, array $mapping): ?array
    {
        foreach (explode('.', $path) as $segment) {
            $mapping = $mapping[self::PROPERTIES][$segment] ?? null;
            if (!is_array($mapping)) {
                return null;
            }
        }

        return $mapping;
    }
}
