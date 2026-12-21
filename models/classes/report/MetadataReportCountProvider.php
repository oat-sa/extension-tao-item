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

interface MetadataReportCountProvider
{
    public function isAvailable(): bool;

    /**
     * Count distinct items independently for each cell and margin. Each axis ends
     * with a bucket for items without a recognized value. With no Columns axis,
     * the column counts and each row's cell counts are empty.
     *
     * @param array<string, true> $itemUris Authorized, distinct item URIs.
     * @param array<string, list<string>> $axisValues Rows, then optional Columns, keyed by property URI.
     * @return array{total: int, rows: list<int>, columns: list<int>, cells: list<list<int>>}
     */
    public function count(core_kernel_classes_Class $folder, array $itemUris, array $axisValues): array;
}
