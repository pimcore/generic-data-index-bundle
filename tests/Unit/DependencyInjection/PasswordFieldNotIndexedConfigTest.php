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

namespace Pimcore\Bundle\GenericDataIndexBundle\Tests\Unit\DependencyInjection;

use Codeception\Test\Unit;
use Symfony\Component\Yaml\Yaml;

final class PasswordFieldNotIndexedConfigTest extends Unit
{
    private const TAG = 'pimcore.generic_data_index.data-object.search_index_field_definition';

    /**
     * @return string[]
     */
    private function getRegisteredTypes(): array
    {
        $file = __DIR__ . '/../../../config/services/search/data-object/field-definition-adapters.yml';
        $config = Yaml::parseFile($file);
        $types = [];
        foreach ($config['services'] as $definition) {
            foreach ($definition['tags'] ?? [] as $tag) {
                if (($tag['name'] ?? null) === self::TAG) {
                    $types[] = $tag['type'];
                }
            }
        }

        return $types;
    }

    public function testPasswordTypeHasNoSearchIndexAdapter(): void
    {
        $this->assertNotContains('password', $this->getRegisteredTypes());
    }

    public function testOtherTextTypesAreStillIndexed(): void
    {
        $types = $this->getRegisteredTypes();
        foreach (['input', 'email', 'firstname', 'lastname', 'textarea'] as $type) {
            $this->assertContains($type, $types);
        }
    }
}
