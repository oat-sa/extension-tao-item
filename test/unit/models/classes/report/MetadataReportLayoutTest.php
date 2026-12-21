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

use common_exception_BadRequest;
use common_exception_Error;
use oat\tao\model\settings\SettingsStorageInterface;
use oat\taoItems\model\report\MetadataReportLayout;
use PHPUnit\Framework\TestCase;

final class MetadataReportLayoutTest extends TestCase
{
    private const PROPERTIES = ['status' => 'Status', 'subject' => 'Subject'];

    public function testRowsOnlyLayoutCanReplaceBothAxesWithoutAffectingOtherFolders(): void
    {
        $storage = $this->createMock(SettingsStorageInterface::class);
        $saved = [];
        $storage->method('set')->willReturnCallback(static function (string $key, string $value) use (&$saved): bool {
            $saved[$key] = $value;

            return true;
        });
        $storage->method('get')->willReturnCallback(static function (string $key) use (&$saved): ?string {
            return $saved[$key] ?? null;
        });
        $layout = new MetadataReportLayout($storage);
        $layout->save('folder', self::PROPERTIES, 'status', 'subject');
        $layout->save('child', self::PROPERTIES, 'subject', 'status');
        $layout->save('folder', self::PROPERTIES, 'subject', '');

        self::assertSame(['rows' => 'subject', 'columns' => ''], $layout->load('folder', self::PROPERTIES));
        self::assertSame(['rows' => 'subject', 'columns' => 'status'], $layout->load('child', self::PROPERTIES));
        self::assertSame(['rows' => '', 'columns' => ''], $layout->load('sibling', self::PROPERTIES));
    }

    public function testOnlyStillEligibleAxesAreRestored(): void
    {
        $storage = $this->createMock(SettingsStorageInterface::class);
        $storage->method('get')->willReturn('{"rows":"status","columns":"subject"}');
        $storage->expects(self::never())->method('set');
        $layout = new MetadataReportLayout($storage);

        self::assertSame(['rows' => 'status', 'columns' => ''], $layout->load('folder', ['status' => 'Status']));
        self::assertSame(['rows' => '', 'columns' => 'subject'], $layout->load('folder', ['subject' => 'Subject']));
    }

    /** @dataProvider invalidAxes */
    public function testRejectsInvalidAxesWithoutWriting(mixed $rows, mixed $columns): void
    {
        $storage = $this->createMock(SettingsStorageInterface::class);
        $storage->expects(self::never())->method('set');

        $this->expectException(common_exception_BadRequest::class);
        (new MetadataReportLayout($storage))->save('folder', self::PROPERTIES, $rows, $columns);
    }

    public static function invalidAxes(): array
    {
        return [
            'Rows is required' => ['', 'subject'],
            'descendant-only Rows' => ['child-property', ''],
            'descendant-only Columns' => ['status', 'child-property'],
            'same property on both axes' => ['status', 'status'],
            'malformed Columns' => ['status', ['subject']],
        ];
    }

    public function testReportsAFailedWrite(): void
    {
        $storage = $this->createMock(SettingsStorageInterface::class);
        $storage->method('set')->willReturn(false);
        $storage->method('get')->willReturn('{"rows":"status","columns":"subject"}');

        $this->expectException(common_exception_Error::class);
        (new MetadataReportLayout($storage))->save('folder', self::PROPERTIES, 'subject', 'status');
    }
}
