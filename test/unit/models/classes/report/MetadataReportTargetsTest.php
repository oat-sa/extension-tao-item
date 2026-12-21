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
use oat\tao\model\Lists\Business\Domain\Value;
use oat\tao\model\Lists\Business\Domain\ValueCollection;
use oat\tao\model\Lists\Business\Input\ValueCollectionSearchInput;
use oat\tao\model\Lists\Business\Service\ValueCollectionService;
use oat\tao\model\settings\SettingsStorageInterface;
use oat\taoItems\model\report\MetadataReportTargets;
use PHPUnit\Framework\TestCase;

final class MetadataReportTargetsTest extends TestCase
{
    private const PROPERTIES = [
        'subject' => ['label' => 'Subject', 'listUri' => 'list'],
        'secondary-subject' => ['label' => 'Secondary subject', 'listUri' => 'list'],
    ];

    public function testTargetsAreIndependentByFolderPropertyAndValue(): void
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
        $lists = $this->lists();
        $writer = new MetadataReportTargets($storage, $lists);
        $reader = new MetadataReportTargets($storage, $lists);
        $writer->save('parent', self::PROPERTIES, 'subject', '{"mathematics":"0","reading":"10"}');
        $writer->save('parent', self::PROPERTIES, 'secondary-subject', '{"mathematics":"20","reading":""}');
        $writer->save('child', self::PROPERTIES, 'subject', '{"mathematics":"30"}');
        $writer->save('parent', self::PROPERTIES, 'subject', '{"mathematics":"","reading":"05"}');

        self::assertSame([
            'subject' => [
                ['uri' => 'mathematics', 'label' => 'Mathematics', 'target' => null],
                ['uri' => 'reading', 'label' => 'Reading', 'target' => 5],
            ],
            'secondary-subject' => [
                ['uri' => 'mathematics', 'label' => 'Mathematics', 'target' => 20],
                ['uri' => 'reading', 'label' => 'Reading', 'target' => null],
            ],
        ], $reader->load('parent', self::PROPERTIES));
        self::assertSame([30, null], array_column($reader->load('child', self::PROPERTIES)['subject'], 'target'));
        self::assertSame([null, null], array_column($reader->load('sibling', self::PROPERTIES)['subject'], 'target'));

        $writer->save('parent', self::PROPERTIES, 'secondary-subject', '{}');
        $plans = $reader->load('parent', self::PROPERTIES);
        self::assertSame([null, null], array_column($plans['secondary-subject'], 'target'));
        self::assertSame([null, 5], array_column($plans['subject'], 'target'));
    }

    /** @dataProvider invalidTargets */
    public function testRejectsInvalidTargetsWithoutWriting(mixed $property, mixed $targets): void
    {
        $storage = $this->createMock(SettingsStorageInterface::class);
        $storage->expects(self::never())->method('set');

        $this->expectException(common_exception_BadRequest::class);
        (new MetadataReportTargets($storage, $this->lists()))->save('folder', self::PROPERTIES, $property, $targets);
    }

    public static function invalidTargets(): array
    {
        return [
            'ineligible property' => ['not-in-schema', '{}'],
            'malformed property' => [['subject'], '{}'],
            'missing targets' => ['subject', null],
            'malformed JSON' => ['subject', '{'],
            'array instead of object' => ['subject', '[]'],
            'does not partially save a valid entry' => ['subject', '{"reading":"2","unknown":"0"}'],
            'negative' => ['subject', '{"reading":"-1"}'],
            'decimal' => ['subject', '{"reading":"1.5"}'],
            'non-number' => ['subject', '{"reading":"many"}'],
            'overflow' => ['subject', '{"reading":"9007199254740992"}'],
        ];
    }

    public function testReportsAFailedWrite(): void
    {
        $storage = $this->createMock(SettingsStorageInterface::class);
        $storage->method('set')->willReturn(false);
        $storage->method('get')->willReturn('{"reading":3}');

        $this->expectException(common_exception_Error::class);
        (new MetadataReportTargets($storage, $this->lists()))->save('folder', self::PROPERTIES, 'subject', '{}');
    }

    private function lists(): ValueCollectionService
    {
        $lists = $this->createMock(ValueCollectionService::class);
        $lists->method('findAll')->willReturnCallback(static function (ValueCollectionSearchInput $input) {
            self::assertSame('list', $input->getSearchRequest()->getValueCollectionUri());

            return new ValueCollection('list', new Value(null, 'mathematics', 'Mathematics'), new Value(
                null,
                'reading',
                'Reading'
            ));
        });

        return $lists;
    }
}
