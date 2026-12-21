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
        $paths = [];
        $valueSuffix = '';

        foreach ($indexMappings as $indexMapping) {
            $storeNode = $this->node($nestedPath, $indexMapping['mappings'] ?? []);

            foreach ($storeNode['properties'] ?? [] as $groupSegment => $groupNode) {
                foreach ($segments as $keySegment => $keyLocales) {
                    $candidates = $keyLocales ?? array_keys($groupNode['properties'] ?? []);

                    foreach ($this->languageNodesToSearch($candidates, $locale) as $keyLocale) {
                        $keyNode = $groupNode['properties'][$keyLocale]['properties'][$keySegment] ?? null;
                        if ($keyNode === null) {
                            continue;
                        }

                        if (isset($keyNode['properties'][self::VALUE_LEAF])) {
                            $valueSuffix = '.' . self::VALUE_LEAF;
                        }

                        $paths[] = $nestedPath . '.' . $groupSegment . '.' . $keyLocale . '.' . $keySegment;
                    }
                }
            }
        }

        if ($paths === []) {
            return null;
        }

        if (count($paths) > $this->maxPaths) {
            throw new InvalidArgumentException(sprintf(
                'Classification store key `%s` of field `%s` is assigned to too many groups to be '
                . 'filtered across all of them at once: it occupies %d addresses, the limit is %d. '
                . 'Name a single group instead, or raise the limit.',
                $addressed,
                $storeField,
                count($paths),
                $this->maxPaths
            ));
        }

        return new KeyPathSet($nestedPath, $paths, $valueSuffix);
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
            $mapping = $mapping['properties'][$segment] ?? null;
            if (!is_array($mapping)) {
                return null;
            }
        }

        return $mapping;
    }
}
