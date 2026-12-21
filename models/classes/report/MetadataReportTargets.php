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

use common_exception_BadRequest;
use common_exception_Error;
use oat\tao\model\Lists\Business\Domain\ValueCollectionSearchRequest;
use oat\tao\model\Lists\Business\Input\ValueCollectionSearchInput;
use oat\tao\model\Lists\Business\Service\ValueCollectionService;
use oat\tao\model\settings\SettingsStorageInterface;
use stdClass;

final class MetadataReportTargets
{
    // Keep quantities exact when they round-trip through the report's JavaScript.
    public const MAX_QUANTITY = 9_007_199_254_740_991;

    public function __construct(
        private readonly SettingsStorageInterface $storage,
        private readonly ValueCollectionService $lists
    ) {
    }

    /** @return array<string, list<array{uri: string, label: string, target: ?int}>> */
    public function load(string $folderUri, array $axisProperties): array
    {
        $plans = [];
        $listValues = [];

        foreach ($axisProperties as $propertyUri => $property) {
            $listUri = $property['listUri'];
            $values = $listValues[$listUri] ??= $this->getListValues($listUri);
            $stored = $this->storage->get($this->key($folderUri, $propertyUri));
            $targets = is_string($stored) ? (array) json_decode($stored, true) : [];
            $plans[$propertyUri] = [];
            foreach ($values as $uri => $label) {
                $target = $targets[$uri] ?? null;
                $plans[$propertyUri][] = [
                    'uri' => $uri,
                    'label' => $label,
                    'target' => is_int($target) ? $target : null,
                ];
            }
        }

        return $plans;
    }

    public function save(string $folderUri, array $axisProperties, mixed $propertyUri, mixed $submitted): void
    {
        if (!is_string($propertyUri) || !isset($axisProperties[$propertyUri])) {
            throw new common_exception_BadRequest('Select an eligible metadata report property.');
        }

        $quantities = is_string($submitted) ? json_decode($submitted) : null;
        if (!$quantities instanceof stdClass) {
            throw new common_exception_BadRequest('Invalid metadata report targets.');
        }

        $values = (array) $quantities === [] ? [] : $this->getListValues($axisProperties[$propertyUri]['listUri']);
        $targets = [];
        foreach ($quantities as $uri => $quantity) {
            if (!isset($values[$uri])) {
                throw new common_exception_BadRequest('Select a predefined value for this property.');
            }
            if ($quantity === '') {
                continue;
            }
            if (!is_string($quantity) || !ctype_digit($quantity)) {
                throw new common_exception_BadRequest('Enter a non-negative whole number.');
            }
            $target = filter_var(
                ltrim($quantity, '0') ?: '0',
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 0, 'max_range' => self::MAX_QUANTITY]]
            );
            if ($target === false) {
                throw new common_exception_BadRequest('The target quantity is too large.');
            }
            $targets[$uri] = $target;
        }

        // Save the whole property plan atomically, without touching other properties or the saved layout.
        $key = $this->key($folderUri, $propertyUri);
        $plan = json_encode((object) $targets, JSON_THROW_ON_ERROR);
        if (!$this->storage->set($key, $plan) && $this->storage->get($key) !== $plan) {
            throw new common_exception_Error('Unable to save metadata report targets.');
        }
    }

    /** @return array<string, string> */
    private function getListValues(string $listUri): array
    {
        $request = (new ValueCollectionSearchRequest())->setValueCollectionUri($listUri);
        $values = [];
        foreach ($this->lists->findAll(new ValueCollectionSearchInput($request)) as $value) {
            $values[$value->getUri()] = $value->getLabel();
        }

        return $values;
    }

    private function key(string $folderUri, string $propertyUri): string
    {
        return 'taoItems:metadataReportTargets:' . hash('sha256', $folderUri . "\n" . $propertyUri);
    }
}
