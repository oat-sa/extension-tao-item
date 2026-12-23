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
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 31 Milk St # 960789 Boston, MA 02196 USA.
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA.
 */

declare(strict_types=1);

namespace oat\taoItems\model\report;

use common_exception_BadRequest;
use common_exception_Error;
use oat\tao\model\settings\SettingsStorageInterface;

final class MetadataReportLayout
{
    public function __construct(private readonly SettingsStorageInterface $storage)
    {
    }

    /** @return array{rows: string, columns: string} */
    public function load(string $folderUri, array $axisProperties): array
    {
        $stored = $this->storage->get($this->key($folderUri));
        $layout = is_string($stored) ? json_decode($stored, true) : null;
        $rows = $layout['rows'] ?? '';
        $columns = $layout['columns'] ?? '';

        return [
            'rows' => $this->isEligible($rows, $axisProperties) ? $rows : '',
            'columns' => $rows !== $columns && $this->isEligible($columns, $axisProperties) ? $columns : '',
        ];
    }

    public function save(string $folderUri, array $axisProperties, mixed $rows, mixed $columns): void
    {
        $this->validateSelection($axisProperties, $rows, $columns);

        $key = $this->key($folderUri);
        $layout = json_encode(['rows' => $rows, 'columns' => $columns], JSON_THROW_ON_ERROR);
        if (!$this->storage->set($key, $layout) && $this->storage->get($key) !== $layout) {
            throw new common_exception_Error('Unable to save the metadata report layout.');
        }
    }

    public function validateSelection(array $axisProperties, mixed $rows, mixed $columns): void
    {
        if (
            !$this->isEligible($rows, $axisProperties)
            || ($columns !== '' && !$this->isEligible($columns, $axisProperties))
            || $rows === $columns
        ) {
            throw new common_exception_BadRequest(
                'Select an eligible Rows property and a distinct optional Columns property.'
            );
        }
    }

    private function isEligible(mixed $uri, array $axisProperties): bool
    {
        return is_string($uri) && $uri !== '' && isset($axisProperties[$uri]);
    }

    private function key(string $folderUri): string
    {
        return 'taoItems:metadataReportLayout:' . hash('sha256', $folderUri);
    }
}
