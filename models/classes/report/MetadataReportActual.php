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

use core_kernel_classes_Class;
use LogicException;

final class MetadataReportActual
{
    public function __construct(private readonly ?MetadataReportCountProvider $provider)
    {
    }

    public function isAvailable(): bool
    {
        return $this->provider?->isAvailable() ?? false;
    }

    /** @param array<string, true> $itemUris Authorized, distinct item URIs. */
    public function count(core_kernel_classes_Class $folder, array $itemUris, array $axes, array $plans): array
    {
        if ($this->provider === null) {
            throw new LogicException('No metadata report count provider is configured.');
        }

        $axisValues = [];
        foreach (array_keys($axes) as $uri) {
            $axisValues[$uri] = array_column($plans[$uri], 'uri');
        }
        $counts = $this->provider->count($folder, $itemUris, $axisValues);
        $rowUri = array_key_first($axes);
        $columnUri = count($axes) === 2 ? array_key_last($axes) : null;

        return [
            'total' => $counts['total'],
            'rows' => $this->axisResult($axes[$rowUri]['label'], $plans[$rowUri], $counts['rows']),
            'columns' => $columnUri === null ? null : $this->axisResult(
                $axes[$columnUri]['label'],
                $plans[$columnUri],
                $counts['columns']
            ),
            'cells' => $counts['cells'],
            'generatedAt' => gmdate(DATE_ATOM),
        ];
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
