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

use common_exception_Unauthorized;
use core_kernel_classes_Class;
use core_kernel_classes_Property;
use core_kernel_classes_Resource;
use oat\generis\model\data\permission\PermissionInterface;
use oat\oatbox\user\User;
use oat\tao\model\featureFlag\FeatureFlagCheckerInterface;
use oat\tao\model\TaoOntology;
use oat\taoItems\model\report\MetadataReportScope;
use PHPUnit\Framework\TestCase;

final class MetadataReportScopeTest extends TestCase
{
    /** @dataProvider readRules */
    public function testCountsDistinctReadableItemsAcrossAllReadableLevels(array $supportedRights, string $right): void
    {
        $duplicate = new core_kernel_classes_Resource('shared-item');
        $grandchild = $this->folder('grandchild', [$duplicate, new core_kernel_classes_Resource('deep-item')]);
        $child = $this->folder('child', [], [$grandchild]);
        $deniedChild = $this->createMock(core_kernel_classes_Class::class);
        $deniedChild->method('getUri')->willReturn('denied-child');
        $deniedChild->expects(self::never())->method('getInstances');
        $deniedChild->expects(self::never())->method('getSubClasses');

        $folder = $this->folder(
            'folder',
            [
                $duplicate,
                new core_kernel_classes_Resource('root-item'),
                new core_kernel_classes_Resource('denied-item'),
            ],
            [$child, $deniedChild]
        );
        $permissions = $this->createMock(PermissionInterface::class);
        $permissions->method('getSupportedRights')->willReturn($supportedRights);
        $permissions->method('getPermissions')->willReturnCallback(
            static function (User $user, array $uris) use ($right): array {
                $readable = array_diff($uris, ['denied-child', 'denied-item']);

                return array_fill_keys($readable, [$right]);
            }
        );

        $scope = new MetadataReportScope($permissions, $this->createMock(FeatureFlagCheckerInterface::class));

        self::assertSame(3, $scope->countItems($folder, $this->createMock(User::class)));
    }

    public static function readRules(): array
    {
        return [
            'READ supported' => [[PermissionInterface::RIGHT_READ], PermissionInterface::RIGHT_READ],
            'no rights supported' => [[], PermissionInterface::RIGHT_UNSUPPORTED],
            'only WRITE supported' => [[PermissionInterface::RIGHT_WRITE], PermissionInterface::RIGHT_UNSUPPORTED],
        ];
    }

    /** @dataProvider deniedFolderPermissions */
    public function testDeniesUnreadableFolderBeforeReadingInventory(array $supportedRights, array $rights): void
    {
        $folder = $this->createMock(core_kernel_classes_Class::class);
        $folder->method('getUri')->willReturn('folder');
        $folder->expects(self::never())->method('getSubClasses');
        $folder->expects(self::never())->method('getInstances');
        $permissions = $this->createMock(PermissionInterface::class);
        $permissions->method('getSupportedRights')->willReturn($supportedRights);
        $permissions->method('getPermissions')->willReturn(['folder' => $rights]);
        $scope = new MetadataReportScope($permissions, $this->createMock(FeatureFlagCheckerInterface::class));

        $this->expectException(common_exception_Unauthorized::class);
        $scope->countItems($folder, $this->createMock(User::class));
    }

    public static function deniedFolderPermissions(): array
    {
        return [
            'write-only access' => [[PermissionInterface::RIGHT_READ], [PermissionInterface::RIGHT_WRITE]],
            'no rights and no unsupported marker' => [[], []],
        ];
    }

    public function testReturnsZeroWithoutRequiringAnyMetadataProperties(): void
    {
        $folder = $this->folder('empty');
        $permissions = $this->createMock(PermissionInterface::class);
        $permissions->method('getSupportedRights')->willReturn([]);
        $permissions->expects(self::once())->method('getPermissions')->with(self::anything(), ['empty'])
            ->willReturn(['empty' => [PermissionInterface::RIGHT_UNSUPPORTED]]);
        $scope = new MetadataReportScope($permissions, $this->createMock(FeatureFlagCheckerInterface::class));

        self::assertSame(0, $scope->countItems($folder, $this->createMock(User::class)));
    }

    public function testCountsOnlyOriginalItemsInTranslationMode(): void
    {
        $folder = $this->createMock(core_kernel_classes_Class::class);
        $folder->method('getUri')->willReturn('folder');
        $folder->expects(self::never())->method('getInstances');
        $folder->expects(self::once())->method('searchInstances')->with(
            [TaoOntology::PROPERTY_TRANSLATION_TYPE => TaoOntology::PROPERTY_VALUE_TRANSLATION_TYPE_ORIGINAL],
            ['like' => false]
        )->willReturn([new core_kernel_classes_Resource('original')]);
        $folder->method('getSubClasses')->willReturn([]);

        $permissions = $this->createMock(PermissionInterface::class);
        $permissions->method('getSupportedRights')->willReturn([]);
        $permissions->method('getPermissions')->willReturnCallback(
            static fn (User $user, array $uris): array => array_fill_keys(
                $uris,
                [PermissionInterface::RIGHT_UNSUPPORTED]
            )
        );
        $flags = $this->createMock(FeatureFlagCheckerInterface::class);
        $flags->method('isEnabled')->willReturnMap([
            ['FEATURE_FLAG_TRANSLATION_ENABLED', true],
            ['FEATURE_FLAG_TRANSLATION_DEVELOPER_MODE', false],
        ]);
        $scope = new MetadataReportScope($permissions, $flags);

        self::assertSame(1, $scope->countItems($folder, $this->createMock(User::class)));
    }

    public function testAxesUseOnlyListPropertiesFromTheEffectiveFolderSchema(): void
    {
        $listRoot = new core_kernel_classes_Class(TaoOntology::CLASS_URI_LIST);
        $listRange = $this->createMock(core_kernel_classes_Class::class);
        $listRange->method('getUri')->willReturn('list');
        $listRange->method('getClass')->with(TaoOntology::CLASS_URI_LIST)->willReturn($listRoot);
        $listRange->method('isSubClassOf')->with($listRoot)->willReturn(true);
        $textRange = $this->createMock(core_kernel_classes_Class::class);
        $textRange->method('getClass')->with(TaoOntology::CLASS_URI_LIST)->willReturn($listRoot);
        $textRange->method('isSubClassOf')->with($listRoot)->willReturn(false);

        $status = $this->createMock(core_kernel_classes_Property::class);
        $status->method('getUri')->willReturn('status');
        $status->method('getLabel')->willReturn('Status');
        $status->method('getRange')->willReturn($listRange);
        $subject = $this->createMock(core_kernel_classes_Property::class);
        $subject->method('getUri')->willReturn('subject');
        $subject->method('getLabel')->willReturn('Subject');
        $subject->method('getRange')->willReturn($listRange);
        $notes = $this->createMock(core_kernel_classes_Property::class);
        $notes->method('getRange')->willReturn($textRange);

        $folder = $this->createMock(core_kernel_classes_Class::class);
        $folder->expects(self::once())->method('getProperties')->with(true)->willReturn([$subject, $notes, $status]);
        $folder->expects(self::never())->method('getSubClasses');
        $scope = new MetadataReportScope(
            $this->createMock(PermissionInterface::class),
            $this->createMock(FeatureFlagCheckerInterface::class)
        );

        self::assertSame(
            [
                'status' => ['label' => 'Status', 'listUri' => 'list'],
                'subject' => ['label' => 'Subject', 'listUri' => 'list'],
            ],
            $scope->getAxisProperties($folder)
        );
    }

    private function folder(string $uri, array $items = [], array $children = []): core_kernel_classes_Class
    {
        $folder = $this->createMock(core_kernel_classes_Class::class);
        $folder->method('getUri')->willReturn($uri);
        $folder->method('getInstances')->with(false)->willReturn($items);
        $folder->method('getSubClasses')->with(false)->willReturn($children);
        $folder->expects(self::never())->method('getProperties');

        return $folder;
    }
}
