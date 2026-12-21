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

namespace oat\taoItems\model\report;

use Closure;
use core_kernel_classes_Class;
use oat\tao\model\search\index\DocumentBuilder\PropertyIndexReferenceFactory;
use RuntimeException;
use tao_helpers_Uri;

final class MetadataReportActual
{
    private const BATCH_SIZE = 2000;

    /** @param Closure(array): array $search Execute a fresh search on the single configured Items index. */
    public function __construct(private readonly Closure $search)
    {
    }

    /**
     * The URI set is authoritative, distinct, and already checked for folder and item READ access in TAO.
     *
     * @param array<string, true> $itemUris
     */
    public function count(core_kernel_classes_Class $folder, array $itemUris, array $axes, array $plans): array
    {
        $rowUri = array_key_first($axes);
        $columnUri = count($axes) === 2 ? array_key_last($axes) : null;
        $rowFilters = $this->buildFilters($folder, $rowUri, $plans[$rowUri]);
        $columnFilters = $columnUri === null ? [] : $this->buildFilters($folder, $columnUri, $plans[$columnUri]);
        $aggregations = ['rows' => ['filters' => ['filters' => $rowFilters]]];
        if ($columnUri !== null) {
            $aggregations['columns'] = ['filters' => ['filters' => $columnFilters]];
            $aggregations['rows']['aggs'] = ['columns' => $aggregations['columns']];
        }

        $total = 0;
        $rowCounts = array_fill(0, count($rowFilters), 0);
        $columnCounts = array_fill(0, count($columnFilters), 0);
        $cells = array_fill(0, count($rowFilters), $columnCounts);
        foreach ($this->itemBatches($itemUris) as $uris) {
            $result = ($this->search)([
                'size' => 0,
                'track_total_hits' => true,
                'query' => $uris === [] ? ['match_none' => (object) []] : ['bool' => ['filter' => [
                    ['term' => ['type' => $folder->getUri()]],
                    ['ids' => ['values' => $uris]],
                ]]],
                'aggs' => $aggregations,
            ]);
            $rowBuckets = $result['aggregations']['rows']['buckets'] ?? [];
            $columnBuckets = $result['aggregations']['columns']['buckets'] ?? [];
            if (
                ($result['timed_out'] ?? true) || ($result['_shards']['failed'] ?? 1) !== 0
                || ($result['hits']['total']['relation'] ?? '') !== 'eq'
                || ($result['hits']['total']['value'] ?? null) !== count($uris)
                || count($rowBuckets) !== count($rowFilters) || count($columnBuckets) !== count($columnFilters)
            ) {
                throw new RuntimeException('The Items index did not return every authorized item.');
            }

            $total += $result['hits']['total']['value'];
            foreach ($rowBuckets as $row => $bucket) {
                $rowCounts[$row] += $bucket['doc_count'];
                $intersections = $bucket['columns']['buckets'] ?? [];
                if (count($intersections) !== count($columnFilters)) {
                    throw new RuntimeException('The Items index did not return every report cell.');
                }
                foreach ($intersections as $column => $cell) {
                    $cells[$row][$column] += $cell['doc_count'];
                }
            }
            foreach ($columnBuckets as $column => $bucket) {
                $columnCounts[$column] += $bucket['doc_count'];
            }
        }

        return [
            'total' => $total,
            'rows' => $this->axisResult($axes[$rowUri]['label'], $plans[$rowUri], $rowCounts),
            'columns' => $columnUri === null ? null : $this->axisResult(
                $axes[$columnUri]['label'],
                $plans[$columnUri],
                $columnCounts
            ),
            'cells' => $cells,
            'generatedAt' => gmdate(DATE_ATOM),
        ];
    }

    private function itemBatches(array $itemUris): iterable
    {
        $batch = [];
        foreach ($itemUris as $uri => $present) {
            $batch[] = $uri;
            if (count($batch) === self::BATCH_SIZE) {
                yield $batch;
                $batch = [];
            }
        }
        if ($batch !== [] || $itemUris === []) {
            yield $batch;
        }
    }

    private function buildFilters(core_kernel_classes_Class $folder, string $propertyUri, array $plan): array
    {
        $key = tao_helpers_Uri::encode($propertyUri);
        $flatField = (new PropertyIndexReferenceFactory())->create($folder->getProperty($propertyUri));
        if ($flatField === null) {
            throw new RuntimeException('The selected List property is not supported by the Items index.');
        }

        $filters = [];
        foreach ($plan as $value) {
            $id = tao_helpers_Uri::encode($value['uri']);
            $filters[] = ['bool' => ['should' => [
                ['nested' => ['path' => 'attributes', 'ignore_unmapped' => true, 'query' => ['bool' => ['filter' => [
                    ['term' => ['attributes.key' => $key]],
                    ['term' => ['attributes.value.raw' => $id]],
                ]]]]],
                ['term' => [$flatField . '.raw' => $id]],
                ['term' => [$flatField . '.keyword' => $id]],
            ], 'minimum_should_match' => 1]];
        }

        // A missing or retired value must not make an item disappear from the report.
        $filters[] = $filters === [] ? ['match_all' => (object) []] : ['bool' => ['must_not' => $filters]];

        return $filters;
    }

    private function axisResult(string $label, array $plan, array $counts): array
    {
        $plan[] = ['label' => null, 'target' => null];
        $values = [];
        foreach ($plan as $index => $value) {
            $values[] = ['label' => $value['label'], 'actual' => $counts[$index], 'target' => $value['target']];
        }

        return ['label' => $label, 'values' => $values];
    }
}
