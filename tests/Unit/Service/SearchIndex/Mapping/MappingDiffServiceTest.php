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

namespace Pimcore\Bundle\GenericDataIndexBundle\Tests\Unit\Service\SearchIndex\Mapping;

use Codeception\Test\Unit;
use JsonException;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\DefaultSearch\AttributeType;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\MappingFieldChangeAction;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\Mapping\MappingDiffService;

/**
 * @internal
 */
final class MappingDiffServiceTest extends Unit
{
    private const TEXT_KEYWORD = [
        'type' => 'text',
        'fields' => [
            'keyword' => ['type' => 'keyword', 'ignore_above' => 1024],
            'sort' => ['type' => 'keyword', 'ignore_above' => 8191],
        ],
    ];

    private MappingDiffService $service;

    protected function _before(): void
    {
        $this->service = new MappingDiffService();
    }

    public function testUnchangedMappingHasNoChanges(): void
    {
        $mapping = $this->standardFields(['title' => self::TEXT_KEYWORD, 'price' => ['type' => 'float']]);

        $diff = $this->service->diff($mapping, $mapping);

        $this->assertTrue($diff->isEmpty());
    }

    /**
     * Some field adapters put the enum case itself into the mapping (e.g. video, advanced
     * many-to-many relations); the engine receives its JSON value, so the diff must compare that.
     */
    public function testEnumTypesInTheNewMappingAreComparedByTheirValue(): void
    {
        $live = $this->standardFields(['video' => ['properties' => [
            'id' => ['type' => 'text'],
            'details' => ['type' => 'nested', 'properties' => ['title' => ['type' => 'keyword']]],
        ]]]);
        $new = $this->standardFields(['video' => ['properties' => [
            'id' => ['type' => AttributeType::TEXT],
            'details' => [
                'type' => AttributeType::NESTED,
                'properties' => ['title' => ['type' => AttributeType::KEYWORD]],
            ],
        ]]]);

        $diff = $this->service->diff($live, $new);

        $this->assertTrue($diff->isEmpty(), 'An unchanged mapping built with enum cases has no changes');
    }

    public function testEnumTypeChangeIsDetected(): void
    {
        $live = $this->standardFields(['asset' => ['type' => 'text']]);
        $new = $this->standardFields(['asset' => ['type' => AttributeType::LONG]]);

        $diff = $this->service->diff($live, $new);

        $this->assertSame(['standard_fields.asset'], $diff->getStripPaths());
        $this->assertSame('long', $diff->getChanges()[0]->getNewShape());
    }

    /**
     * Date, datetime and time fields all map to the engine type date and differ only in the format.
     * Old values that the new format cannot parse fail the copy, so such a change is stripped.
     *
     * @dataProvider dateFormatProvider
     */
    public function testDateFormatChanges(?string $oldFormat, ?string $newFormat, ?string $expectedAction): void
    {
        $live = $this->standardFields(['when' => array_filter(['type' => 'date', 'format' => $oldFormat])]);
        $new = $this->standardFields(['when' => array_filter(['type' => 'date', 'format' => $newFormat])]);

        $diff = $this->service->diff($live, $new);

        if ($expectedAction === null) {
            $this->assertTrue($diff->isEmpty(), 'Every old format is accepted by the new one');

            return;
        }
        $this->assertSame(['standard_fields.when'], $diff->getStripPaths());
        $change = $diff->getChanges()[0];
        $this->assertSame(MappingFieldChangeAction::from($expectedAction), $change->getAction());
        $this->assertStringContainsString((string) $oldFormat, $change->getOldShape());
    }

    public static function dateFormatProvider(): array
    {
        return [
            'date to datetime' => ['strict_date', 'strict_date_hour_minute_second', 'strip'],
            'datetime to date' => ['strict_date_hour_minute_second', 'strict_date', 'strip'],
            'date to time' => ['strict_date', 'strict_hour_minute', 'strip'],
            'respect timezone switched on' => ['strict_date', 'strict_date_time_no_millis', 'strip'],
            'respect timezone switched off' => [
                'strict_date_time_no_millis',
                'strict_date_hour_minute_second',
                'strip',
            ],
            'engine default to a strict format' => [null, 'strict_date', 'strip'],
            'same format' => ['strict_date', 'strict_date', null],
            'format added as alternative' => ['strict_date', 'strict_date||epoch_millis', null],
            'alternatives with spaces' => ['strict_date||epoch_millis', 'epoch_millis || strict_date', null],
        ];
    }

    public function testSeveralDateFieldsWithChangedFormatsAreAllStripped(): void
    {
        $fields = static fn (string $format): array => [
            'd1' => ['type' => 'date', 'format' => $format],
            'd2' => ['type' => 'date', 'format' => $format],
            'd3' => ['type' => 'date', 'format' => $format],
            'd4' => ['type' => 'date', 'format' => $format],
        ];

        $diff = $this->service->diff(
            $this->standardFields($fields('strict_date')),
            $this->standardFields($fields('strict_date_hour_minute_second'))
        );

        $this->assertSame(
            ['standard_fields.d1', 'standard_fields.d2', 'standard_fields.d3', 'standard_fields.d4'],
            $diff->getStripPaths(),
            'All of them in the first attempt: the engine reports only one failing field per document'
        );
    }

    /**
     * Classification store keys and groups may contain dots ("spec.width"). The engine expands such
     * property names into objects, so the live mapping holds spec -> width.
     */
    public function testDottedPropertyNamesAreComparedLikeTheEngineExpandsThem(): void
    {
        $live = $this->standardFields(['cs' => ['properties' => ['default' => ['properties' => [
            'spec' => ['properties' => ['width' => self::TEXT_KEYWORD, 'height' => ['type' => 'float']]],
        ]]]]]);
        $new = $this->standardFields(['cs' => ['properties' => ['default' => ['properties' => [
            'spec.width' => ['type' => 'float'],
            'spec.height' => ['type' => 'float'],
        ]]]]]);

        $diff = $this->service->diff($live, $new);

        $this->assertSame(['standard_fields.cs.default.spec.width'], $diff->getStripPaths());
        $this->assertSame(
            [['standard_fields', 'cs', 'default', 'spec', 'width']],
            $diff->getStripPathSegments()
        );
    }

    public function testUnchangedDottedPropertyNamesHaveNoChanges(): void
    {
        $live = $this->standardFields([
            'a' => ['properties' => ['b' => ['properties' => ['c' => ['type' => 'long']]]]],
        ]);
        $new = $this->standardFields(['a.b.c' => ['type' => 'long']]);

        $this->assertTrue($this->service->diff($live, $new)->isEmpty());
    }

    public function testRemovedFieldsAreReportedSeparatelyFromChanges(): void
    {
        $live = $this->standardFields([
            'kept' => ['type' => 'long'],
            'gone' => self::TEXT_KEYWORD,
            'brick' => ['properties' => ['a' => ['type' => 'long'], 'b' => ['type' => 'long']]],
            'cs' => ['properties' => ['spec' => ['properties' => ['width' => ['type' => 'long']]]]],
        ]);
        $new = $this->standardFields([
            'kept' => ['type' => 'long'],
            'brick' => ['properties' => ['a' => ['type' => 'long']]],
            'cs' => ['properties' => ['spec.depth' => ['type' => 'long']]],
        ]);

        $diff = $this->service->diff($live, $new);

        $this->assertSame([], $diff->getChanges());
        $this->assertSame(
            [
                ['standard_fields', 'gone'],
                ['standard_fields', 'brick', 'b'],
                ['standard_fields', 'cs', 'spec', 'width'],
            ],
            $diff->getRemovedPathSegments()
        );
    }

    /**
     * @dataProvider failingFieldProvider
     */
    public function testFailingPathsAreResolvedToTheirSourceField(array $failing, array $expected): void
    {
        $new = $this->standardFields([
            'title' => ['type' => 'text', 'fields' => ['num' => ['type' => 'long']]],
            'brick' => ['properties' => ['B' => ['properties' => ['price' => ['type' => 'float']]]]],
            'cs' => ['properties' => ['spec.width' => ['type' => 'keyword', 'fields' => ['n' => ['type' => 'long']]]]],
        ]);

        $this->assertSame([$expected], $this->service->resolveSourceFields($new, [$failing]));
    }

    public function testSeveralFailingPathsAreResolvedAndDeduplicated(): void
    {
        $new = $this->standardFields(['title' => ['type' => 'text', 'fields' => ['num' => ['type' => 'long']]]]);

        $resolved = $this->service->resolveSourceFields($new, [
            ['standard_fields', 'title', 'num'],
            ['standard_fields', 'title'],
            ['standard_fields', 'other'],
        ]);

        $this->assertSame([['standard_fields', 'title'], ['standard_fields', 'other']], $resolved);
    }

    public static function failingFieldProvider(): array
    {
        return [
            'sub-field of a text field' => [['standard_fields', 'title', 'num'], ['standard_fields', 'title']],
            'object child' => [
                ['standard_fields', 'brick', 'B', 'price'],
                ['standard_fields', 'brick', 'B', 'price'],
            ],
            'sub-field below a dotted name' => [
                ['standard_fields', 'cs', 'spec', 'width', 'n'],
                ['standard_fields', 'cs', 'spec', 'width'],
            ],
            'field unknown to the new mapping' => [['standard_fields', 'gone'], ['standard_fields', 'gone']],
        ];
    }

    public function testParameterOnlyChangesAreIgnored(): void
    {
        $live = $this->standardFields([
            'title' => ['type' => 'text', 'analyzer' => 'standard', 'fields' => ['keyword' => ['type' => 'keyword']]],
            'created' => ['type' => 'date', 'format' => 'strict_date_optional_time'],
        ]);
        $new = $this->standardFields([
            'title' => self::TEXT_KEYWORD,
            'created' => ['type' => 'date'],
        ]);

        $this->assertTrue($this->service->diff($live, $new)->isEmpty());
    }

    public function testAddedAndRemovedFieldsAreNotChanges(): void
    {
        $live = $this->standardFields(['removed' => self::TEXT_KEYWORD, 'kept' => ['type' => 'long']]);
        $new = $this->standardFields(['kept' => ['type' => 'long'], 'added' => ['type' => 'boolean']]);

        $this->assertTrue($this->service->diff($live, $new)->isEmpty());
    }

    /**
     * @dataProvider scalarTransitionProvider
     */
    public function testScalarTransitions(array $old, array $new, MappingFieldChangeAction $expected): void
    {
        $diff = $this->service->diff(
            $this->standardFields(['field' => $old]),
            $this->standardFields(['field' => $new])
        );

        $changes = $diff->getChanges();
        $this->assertCount(1, $changes);
        $this->assertSame('standard_fields.field', $changes[0]->getPath());
        $this->assertSame($expected, $changes[0]->getAction());
    }

    public static function scalarTransitionProvider(): array
    {
        $keep = MappingFieldChangeAction::KEEP;
        $strip = MappingFieldChangeAction::STRIP;

        return [
            // Anything scalar fits into text + keyword (safe list).
            'float -> text' => [['type' => 'float'], self::TEXT_KEYWORD, $keep],
            'long -> keyword' => [['type' => 'long'], ['type' => 'keyword'], $keep],
            'date -> text' => [['type' => 'date'], self::TEXT_KEYWORD, $keep],
            'boolean -> text' => [['type' => 'boolean'], self::TEXT_KEYWORD, $keep],
            'keyword -> text' => [['type' => 'keyword'], self::TEXT_KEYWORD, $keep],
            // Numeric widening (safe list).
            'integer -> long' => [['type' => 'integer'], ['type' => 'long'], $keep],
            'long -> double' => [['type' => 'long'], ['type' => 'double'], $keep],
            'float -> double' => [['type' => 'float'], ['type' => 'double'], $keep],
            'float -> long (integer field indexed before 2026.2.8)' => [['type' => 'float'], ['type' => 'long'], $keep],
            // Everything else is stripped.
            'text -> float' => [self::TEXT_KEYWORD, ['type' => 'float'], $strip],
            'text -> date' => [self::TEXT_KEYWORD, ['type' => 'date'], $strip],
            'text -> boolean' => [self::TEXT_KEYWORD, ['type' => 'boolean'], $strip],
            'text -> geo_point' => [self::TEXT_KEYWORD, ['type' => 'geo_point'], $strip],
            'double -> long (narrowing truncates)' => [['type' => 'double'], ['type' => 'long'], $strip],
            'long -> date (fits but read as epoch millis)' => [['type' => 'long'], ['type' => 'date'], $strip],
            'boolean -> long' => [['type' => 'boolean'], ['type' => 'long'], $strip],
            'date -> long' => [['type' => 'date'], ['type' => 'long'], $strip],
            'geo_point -> text (object in source)' => [['type' => 'geo_point'], self::TEXT_KEYWORD, $strip],
            'unknown type -> text' => [['type' => 'flattened'], self::TEXT_KEYWORD, $strip],
        ];
    }

    public function testScalarToObjectAndBackIsStripped(): void
    {
        $relation = ['properties' => ['id' => ['type' => 'long'], 'type' => ['type' => 'keyword']]];

        $toObject = $this->service->diff(
            $this->standardFields(['field' => self::TEXT_KEYWORD]),
            $this->standardFields(['field' => $relation])
        );
        $toScalar = $this->service->diff(
            $this->standardFields(['field' => $relation]),
            $this->standardFields(['field' => self::TEXT_KEYWORD])
        );

        $this->assertSame(['standard_fields.field'], $toObject->getStripPaths());
        $this->assertSame(['standard_fields.field'], $toScalar->getStripPaths());
    }

    public function testObjectToNestedIsKeptAndLeavesAreCompared(): void
    {
        $object = ['properties' => ['id' => ['type' => 'long'], 'name' => self::TEXT_KEYWORD]];
        $nested = [
            'type' => 'nested',
            'properties' => ['id' => ['type' => 'long'], 'name' => ['type' => 'float']],
        ];

        $diff = $this->service->diff(
            $this->standardFields(['field' => $object]),
            $this->standardFields(['field' => $nested])
        );

        $this->assertSame(['standard_fields.field'], $diff->getKeptPaths());
        $this->assertSame(['standard_fields.field.name'], $diff->getStripPaths());
    }

    public function testLocalizedFieldIsComparedPerLanguage(): void
    {
        $live = $this->standardFields([
            'l_text' => ['properties' => ['en' => self::TEXT_KEYWORD, 'de' => self::TEXT_KEYWORD]],
        ]);
        $new = $this->standardFields([
            'l_text' => ['properties' => ['en' => ['type' => 'float'], 'de' => ['type' => 'float']]],
        ]);

        $this->assertSame(
            ['standard_fields.l_text.de', 'standard_fields.l_text.en'],
            $this->service->diff($live, $new)->getStripPaths()
        );
    }

    public function testLeafInsideNestedCollectionIsStrippedAtTheLeaf(): void
    {
        $collection = static fn (array $leaf): array => [
            'type' => 'nested',
            'properties' => ['GdiE2eItem' => ['properties' => ['i_text' => $leaf, 'other' => ['type' => 'long']]]],
        ];

        $diff = $this->service->diff(
            $this->standardFields(['items' => $collection(self::TEXT_KEYWORD)]),
            $this->standardFields(['items' => $collection(['type' => 'float'])])
        );

        $this->assertSame(['standard_fields.items.GdiE2eItem.i_text'], $diff->getStripPaths());
        $this->assertSame([], $diff->getKeptPaths());
    }

    public function testSeveralChangesAreReportedInPathOrder(): void
    {
        $live = $this->standardFields([
            'b' => self::TEXT_KEYWORD,
            'a' => ['type' => 'date'],
            'c' => ['type' => 'long'],
        ]);
        $new = $this->standardFields([
            'b' => ['type' => 'float'],
            'a' => self::TEXT_KEYWORD,
            'c' => ['type' => 'long'],
        ]);

        $diff = $this->service->diff($live, $new);

        $this->assertSame(['standard_fields.b'], $diff->getStripPaths());
        $this->assertSame(['standard_fields.a'], $diff->getKeptPaths());
        $this->assertNotSame([], $diff->getStripPaths());
    }

    public function testSystemFieldsAndCustomFieldsAreComparedToo(): void
    {
        $live = ['system_fields' => ['properties' => ['id' => ['type' => 'long']]],
            'custom_fields' => ['properties' => ['score' => self::TEXT_KEYWORD]]];
        $new = ['system_fields' => ['properties' => ['id' => ['type' => 'long']]],
            'custom_fields' => ['properties' => ['score' => ['type' => 'double']]]];

        $this->assertSame(['custom_fields.score'], $this->service->diff($live, $new)->getStripPaths());
    }

    /**
     * The mapping a field adapter builds carries enum cases, so the comparison has to put it into
     * the form the engine receives. Doing that by encoding the whole mapping to JSON, decoding it
     * back and then rebuilding the tree held it three times over; one pass holds it once.
     *
     * The guard is on memory, not on the output, which was already correct. The fixture carries an
     * enum deliberately: a mapping of nothing but scalars does not exercise the path that costs.
     */
    public function testAWideMappingIsNormalisedInOnePassRatherThanCopiedRepeatedly(): void
    {
        $mapping = $this->wideMappingWithAnEnum();

        // Built a second time rather than assigned: copy-on-write would separate only the outer
        // array, which measures about a kilobyte and calibrates nothing.
        $beforeBuild = memory_get_usage();
        $independent = $this->wideMappingWithAnEnum();
        $oneCopy = memory_get_usage() - $beforeBuild;
        unset($independent);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $diff = $this->service->diff($mapping, $mapping);
        $transient = memory_get_peak_usage() - $before;

        $this->assertGreaterThan(1_000_000, $oneCopy, 'precondition: the fixture is big enough to measure');
        $this->assertFalse($diff->isEmpty(), 'precondition: the enum side differs from the plain live mapping');
        // Measured on this fixture: encoding, decoding and then rebuilding the tree costs about
        // 5.8 copies of it, one pass about 4.1. The bound sits between the two, so a return to
        // the round-trip shape fails here.
        $this->assertLessThan(
            $oneCopy * 5,
            $transient,
            sprintf(
                'normalising a wide mapping took %d bytes, more than five copies of it (%d)',
                $transient,
                $oneCopy
            )
        );
    }

    private function wideMappingWithAnEnum(): array
    {
        $groups = [];
        for ($group = 0; $group < 400; $group++) {
            $keys = [];
            for ($key = 0; $key < 40; $key++) {
                $keys['key' . $key] = ['type' => 'keyword'];
            }
            $groups['group' . $group] = ['type' => 'object', 'properties' => $keys];
        }
        $mapping = $this->standardFields(['attributes' => ['type' => 'object', 'properties' => $groups]]);
        // what a field adapter actually puts there, and what forces the normalisation
        $mapping['system_fields']['properties']['id']['type'] = AttributeType::LONG;

        return $mapping;
    }

    /** A self-referential array raised JsonException through the encoder; the walk must still. */
    public function testASelfReferentialMappingStillRaisesRatherThanRecursingForever(): void
    {
        $node = ['type' => 'object'];
        $node['properties']['loop'] = &$node;
        $mapping = $this->standardFields(['cycle' => $node]);

        $this->expectException(JsonException::class);

        $this->service->diff($this->standardFields([]), $mapping);
    }

    /** json_encode() rejects a string that is not valid UTF-8, and that must keep raising. */
    public function testAStringTheEncoderWouldRejectStillRaises(): void
    {
        $mapping = $this->standardFields(['broken' => ['type' => 'keyword', 'null_value' => "\xB1\x31"]]);

        $this->expectException(JsonException::class);

        $this->service->diff($this->standardFields([]), $mapping);
    }

    /** A mapping the round trip would reject still reaches it, and still raises. */
    public function testANonFiniteFloatStillRaises(): void
    {
        $mapping = $this->standardFields(['broken' => ['type' => 'float', 'null_value' => NAN]]);

        $this->expectException(JsonException::class);

        $this->service->diff($this->standardFields([]), $mapping);
    }

    private function standardFields(array $fields): array
    {
        return [
            'system_fields' => ['properties' => ['id' => ['type' => 'long']]],
            'standard_fields' => ['properties' => $fields],
        ];
    }
}
