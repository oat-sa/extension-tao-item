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

use common_exception_Unauthorized;
use core_kernel_classes_Class;
use core_kernel_classes_Resource;
use oat\generis\model\data\permission\PermissionInterface;
use oat\oatbox\user\User;
use oat\tao\model\featureFlag\FeatureFlagCheckerInterface;
use oat\tao\model\Lists\Business\Specification\ListClassSpecification;
use oat\tao\model\TaoOntology;

final class MetadataReportScope
{
    public function __construct(
        private readonly PermissionInterface $permissions,
        private readonly FeatureFlagCheckerInterface $featureFlags
    ) {
    }

    public function countItems(core_kernel_classes_Class $folder, User $user): int
    {
        return count($this->getItemUriSet($folder, $user));
    }

    /** @return array<string, true> */
    public function getItemUriSet(core_kernel_classes_Class $folder, User $user): array
    {
        $folders = $this->getReadableResources([$folder], $user);
        if ($folders === []) {
            throw new common_exception_Unauthorized();
        }

        // Use the same translation visibility rule as the Items tree.
        $originalsOnly = $this->featureFlags->isEnabled('FEATURE_FLAG_TRANSLATION_ENABLED')
            && !$this->featureFlags->isEnabled('FEATURE_FLAG_TRANSLATION_DEVELOPER_MODE');

        $visitedFolders = [];
        $itemUris = [];
        while ($folders !== []) {
            $current = array_pop($folders);
            $folderUri = $current->getUri();
            if (isset($visitedFolders[$folderUri])) {
                continue;
            }
            $visitedFolders[$folderUri] = true;

            $items = $originalsOnly
                ? $current->searchInstances(
                    [TaoOntology::PROPERTY_TRANSLATION_TYPE => TaoOntology::PROPERTY_VALUE_TRANSLATION_TYPE_ORIGINAL],
                    ['like' => false]
                )
                : $current->getInstances(false);

            foreach ($this->getReadableResources($items, $user) as $item) {
                $itemUris[$item->getUri()] = true;
            }
            foreach ($this->getReadableResources($current->getSubClasses(false), $user) as $child) {
                $folders[] = $child;
            }
        }

        return $itemUris;
    }

    /** @return array<string, array{label: string, listUri: string}> Eligible properties keyed by URI. */
    public function getAxisProperties(core_kernel_classes_Class $folder): array
    {
        $list = new ListClassSpecification();
        $options = [];

        foreach ($folder->getProperties(true) as $property) {
            $range = $property->getRange();
            if ($range instanceof core_kernel_classes_Class && $list->isSatisfiedBy($range)) {
                $uri = $property->getUri();
                $options[$uri] = ['label' => $property->getLabel() ?: $uri, 'listUri' => $range->getUri()];
            }
        }

        uasort($options, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));

        return $options;
    }

    /**
     * @template T of core_kernel_classes_Resource
     * @param T[] $resources
     * @return T[]
     */
    private function getReadableResources(array $resources, User $user): array
    {
        if ($resources === []) {
            return [];
        }

        // Match DataAccessControl: unsupported READ still requires a per-resource grant.
        $requiredRight = in_array(PermissionInterface::RIGHT_READ, $this->permissions->getSupportedRights(), true)
            ? PermissionInterface::RIGHT_READ
            : PermissionInterface::RIGHT_UNSUPPORTED;
        $readable = [];
        foreach (array_chunk($resources, 500) as $chunk) {
            $uris = array_map(static fn (core_kernel_classes_Resource $resource) => $resource->getUri(), $chunk);
            $rights = $this->permissions->getPermissions($user, $uris);
            foreach ($chunk as $resource) {
                if (in_array($requiredRight, $rights[$resource->getUri()] ?? [], true)) {
                    $readable[] = $resource;
                }
            }
        }

        return $readable;
    }
}
