<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 31 Milk St # 960789 Boston, MA 02196 USA.
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA.
 */

declare(strict_types=1);

namespace oat\taoItems\test\unit\models\classes\report;

use core_kernel_classes_Class;
use core_kernel_classes_Property;
use core_kernel_classes_Resource;
use oat\taoItems\model\report\MetadataReportActual;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use tao_helpers_form_elements_Combobox;
use tao_helpers_Uri;

final class MetadataReportActualTest extends TestCase
{
    private const FOLDER = 'http://example.test/items#folder';
    private const ROW = 'http://example.test/items#row';
    private const COLUMN = 'http://example.test/items#column';
    private const VALUE = 'http://example.test/list#value';

    public function testCountsAuthorizedItemsUsingIndependentMarginsAndPreservesTargets(): void
    {
        $plan = ['uri' => self::VALUE, 'label' => 'Known value', 'target' => 0];
        $secondPlan = ['uri' => 'http://example.test/list#another', 'label' => 'Another value', 'target' => null];
        $search = static function (array $body): array {
            self::assertSame([
                ['term' => ['type' => self::FOLDER]],
                ['ids' => ['values' => ['allowed-one', 'allowed-two']]],
            ], $body['query']['bool']['filter']);
            self::assertSame(0, $body['size']);
            self::assertTrue($body['track_total_hits']);
            $row = $body['aggs']['rows']['filters']['filters'][0]['bool']['should'];
            self::assertSame([
                ['term' => ['attributes.key' => tao_helpers_Uri::encode(self::ROW)]],
                ['term' => ['attributes.value.raw' => tao_helpers_Uri::encode(self::VALUE)]],
            ], $row[0]['nested']['query']['bool']['filter']);
            self::assertSame(
                ['term' => [
                    'ComboBox_' . tao_helpers_Uri::encode(self::ROW) . '.raw' => tao_helpers_Uri::encode(self::VALUE),
                ]],
                $row[1]
            );

            return self::response(2, [
                'rows' => ['buckets' => [
                    ['doc_count' => 2, 'columns' => ['buckets' => self::buckets(2, 1, 0)]],
                    ['doc_count' => 0, 'columns' => ['buckets' => self::buckets(0, 0, 0)]],
                ]],
                'columns' => ['buckets' => self::buckets(2, 1, 0)],
            ]);
        };

        $result = (new MetadataReportActual($search))->count(
            $this->folder(),
            ['allowed-one' => true, 'allowed-two' => true],
            [self::ROW => ['label' => 'Rows'], self::COLUMN => ['label' => 'Columns']],
            [self::ROW => [$plan], self::COLUMN => [$plan, $secondPlan]]
        );

        self::assertSame(2, $result['total']);
        self::assertSame([['label' => 'Known value', 'actual' => 2, 'target' => 0], [
            'label' => null, 'actual' => 0, 'target' => null,
        ]], $result['rows']['values']);
        self::assertSame([2, 1, 0], array_column($result['columns']['values'], 'actual'));
        self::assertSame([[2, 1, 0], [0, 0, 0]], $result['cells']);
    }

    public function testSplitsLargeScopesWithoutCountingAnyUriTwice(): void
    {
        $items = array_fill_keys(array_map(static fn (int $id): string => 'item-' . $id, range(1, 2001)), true);
        $received = [];
        $search = static function (array $body) use (&$received): array {
            $batch = $body['query']['bool']['filter'][1]['ids']['values'];
            $received[] = $batch;

            return self::response(count($batch), ['rows' => ['buckets' => self::buckets(count($batch))]]);
        };

        $result = (new MetadataReportActual($search))->count(
            $this->folder(),
            $items,
            [self::ROW => ['label' => 'Rows']],
            [self::ROW => []]
        );

        self::assertCount(2, $received);
        self::assertSame(array_keys($items), array_merge(...$received));
        self::assertSame(2001, $result['rows']['values'][0]['actual']);
        self::assertNull($result['columns']);
    }

    public function testRejectsAnIncompleteIndexRatherThanReturningPartialCounts(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The Items index did not return every authorized item.');
        $report = new MetadataReportActual(static fn (array $body): array => self::response(0, []));
        $report->count($this->folder(), ['allowed' => true], [self::ROW => ['label' => 'Rows']], [self::ROW => []]);
    }

    private function folder(): core_kernel_classes_Class
    {
        $folder = $this->createMock(core_kernel_classes_Class::class);
        $folder->method('getUri')->willReturn(self::FOLDER);
        $widget = new core_kernel_classes_Resource(tao_helpers_form_elements_Combobox::WIDGET_ID);
        $folder->method('getProperty')->willReturnCallback(function (string $uri) use ($widget) {
            $property = $this->createMock(core_kernel_classes_Property::class);
            $property->method('getUri')->willReturn($uri);
            $property->method('getProperty')->willReturn($property);
            $property->method('getOnePropertyValue')->willReturn($widget);

            return $property;
        });

        return $folder;
    }

    private static function buckets(int ...$counts): array
    {
        return array_map(static fn (int $count): array => ['doc_count' => $count], $counts);
    }

    private static function response(int $total, array $aggregations): array
    {
        return [
            'timed_out' => false,
            '_shards' => ['failed' => 0],
            'hits' => ['total' => ['value' => $total, 'relation' => 'eq']],
            'aggregations' => $aggregations,
        ];
    }
}
