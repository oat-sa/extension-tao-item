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

namespace oat\taoItems\test\unit\actions;

use common_exception_Unauthorized;
use common_session_Session;
use core_kernel_classes_Class;
use core_kernel_classes_Property;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use oat\generis\model\data\permission\PermissionInterface;
use oat\generis\test\ServiceManagerMockTrait;
use oat\oatbox\user\User;
use oat\tao\model\accessControl\PermissionChecker;
use oat\tao\model\featureFlag\FeatureFlagChecker;
use oat\tao\model\Lists\Business\Domain\Value;
use oat\tao\model\Lists\Business\Domain\ValueCollection;
use oat\tao\model\Lists\Business\Service\ValueCollectionService;
use oat\tao\model\settings\SettingsStorageInterface;
use oat\tao\model\TaoOntology;
use PHPUnit\Framework\TestCase;
use tao_helpers_Uri;
use tao_models_classes_MissingRequestParameterException;
use taoItems_actions_Items;
use taoItems_models_classes_ItemsService;

final class MetadataReportTest extends TestCase
{
    use ServiceManagerMockTrait;

    private const FOLDER = 'http://example.test/items#folder';
    private const ROWS = 'http://example.test/items#status';
    private const COLUMNS = 'http://example.test/items#subject';
    private const VALUE = 'http://example.test/items#mathematics';
    private const REPORT_URL = '/taoItems/Items/metadataReport';

    public function testOpensReportForAnEmptyReadableFolder(): void
    {
        $folder = $this->folder();
        $folder->expects(self::once())->method('getProperties')->with(true)->willReturn([]);
        $data = [];
        $action = $this->reportAction($folder, $this->createMock(SettingsStorageInterface::class), false, $data);
        $action->expects(self::once())->method('setView')->with('Items/metadataReport.tpl');
        $action->setRequest(
            (new ServerRequest('POST', self::REPORT_URL))
                ->withParsedBody(['classUri' => tao_helpers_Uri::encode(self::FOLDER)])
        );

        $action->metadataReport();

        self::assertSame('Folder', $data['folderLabel']);
        self::assertSame(0, $data['itemCount']);
        self::assertSame([], $data['axisProperties']);
        self::assertSame([], $data['targetPlans']);
        self::assertSame(['rows' => '', 'columns' => ''], $data['layout']);
        self::assertFalse($data['canSaveLayout']);
    }

    public function testWriterSavesLayoutAndAnotherUserRestoresIt(): void
    {
        $folder = $this->folder();
        $folder->expects(self::exactly(2))->method('getProperties')->with(true)->willReturn([
            $this->listProperty(self::ROWS),
            $this->listProperty(self::COLUMNS),
        ]);
        $saved = [];
        $storage = $this->createMock(SettingsStorageInterface::class);
        $storage->expects(self::once())->method('set')->willReturnCallback(
            static function (string $key, string $value) use (&$saved): bool {
                $saved[$key] = $value;

                return true;
            }
        );
        $storage->method('get')->willReturnCallback(static function (string $key) use (&$saved): ?string {
            return $saved[$key] ?? null;
        });

        $writeData = [];
        $writer = $this->reportAction($folder, $storage, true, $writeData);
        $writer->expects(self::once())->method('validateCsrf');
        $writer->expects(self::never())->method('setView');
        $writer->setRequest($this->saveRequest());
        $writer->setResponse(new Response());
        $writer->metadataReport();
        self::assertSame(204, $writer->getPsrResponse()->getStatusCode());

        $readData = [];
        $reader = $this->reportAction($folder, $storage, false, $readData);
        $reader->expects(self::never())->method('validateCsrf');
        $reader->expects(self::once())->method('setView')->with('Items/metadataReport.tpl');
        $reader->setRequest(
            (new ServerRequest('GET', self::REPORT_URL))->withQueryParams([
                'classUri' => tao_helpers_Uri::encode(self::FOLDER),
                'saveLayout' => '1',
            ])
        );
        $reader->metadataReport();

        self::assertSame(['rows' => self::ROWS, 'columns' => self::COLUMNS], $readData['layout']);
        self::assertFalse($readData['canSaveLayout']);
    }

    public function testWriterSavesTargetsAndReaderSeesThemWithoutSavingALayout(): void
    {
        $folder = $this->folder();
        $folder->method('getProperties')->with(true)->willReturn([$this->listProperty(self::COLUMNS)]);
        $saved = [];
        $storage = $this->createMock(SettingsStorageInterface::class);
        $storage->expects(self::once())->method('set')->willReturnCallback(
            static function (string $key, string $value) use (&$saved): bool {
                $saved[$key] = $value;

                return true;
            }
        );
        $storage->method('get')->willReturnCallback(static function (string $key) use (&$saved): ?string {
            return $saved[$key] ?? null;
        });

        $writeData = [];
        $writer = $this->reportAction($folder, $storage, true, $writeData);
        $writer->expects(self::once())->method('validateCsrf');
        $writer->expects(self::never())->method('setView');
        $writer->setRequest($this->targetRequest());
        $writer->setResponse(new Response());
        $writer->metadataReport();
        self::assertSame(204, $writer->getPsrResponse()->getStatusCode());

        $readData = [];
        $reader = $this->reportAction($folder, $storage, false, $readData);
        $reader->expects(self::never())->method('validateCsrf');
        $reader->setRequest((new ServerRequest('GET', self::REPORT_URL))->withQueryParams([
            'classUri' => tao_helpers_Uri::encode(self::FOLDER),
            'saveTargets' => '1',
            'property' => self::COLUMNS,
            'targets' => '{}',
        ]));
        $reader->metadataReport();

        self::assertSame(['rows' => '', 'columns' => ''], $readData['layout']);
        self::assertSame([
            self::COLUMNS => [['uri' => self::VALUE, 'label' => 'Mathematics', 'target' => 0]],
        ], $readData['targetPlans']);
        self::assertFalse($readData['canSaveLayout']);
    }

    /** @dataProvider deniedSaveRequests */
    public function testReadOnlyUserCannotSaveSharedSettings(bool $saveTargets): void
    {
        $folder = $this->folder();
        $folder->expects(self::never())->method('getProperties');
        $storage = $this->createMock(SettingsStorageInterface::class);
        $storage->expects(self::never())->method('set');

        $data = [];
        $action = $this->reportAction($folder, $storage, false, $data);
        $action->expects(self::never())->method('validateCsrf');
        $action->setRequest($saveTargets ? $this->targetRequest() : $this->saveRequest());

        $this->expectException(common_exception_Unauthorized::class);
        $action->metadataReport();
    }

    public static function deniedSaveRequests(): array
    {
        return [
            'layout' => [false],
            'targets' => [true],
        ];
    }

    public function testDirectRequestRequiresAValidFolderUri(): void
    {
        $action = $this->getMockBuilder(taoItems_actions_Items::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getClass'])
            ->getMock();
        $action->expects(self::never())->method('getClass');
        $action->setRequest(
            (new ServerRequest('GET', self::REPORT_URL))->withQueryParams(['classUri' => ['bad']])
        );

        $this->expectException(tao_models_classes_MissingRequestParameterException::class);
        $action->metadataReport();
    }

    private function folder(): core_kernel_classes_Class
    {
        $folder = $this->createMock(core_kernel_classes_Class::class);
        $folder->method('getUri')->willReturn(self::FOLDER);
        $folder->method('getLabel')->willReturn('Folder');
        $folder->method('getInstances')->willReturn([]);
        $folder->method('getSubClasses')->willReturn([]);

        return $folder;
    }

    private function listProperty(string $uri): core_kernel_classes_Property
    {
        $root = new core_kernel_classes_Class(TaoOntology::CLASS_URI_LIST);
        $list = $this->createMock(core_kernel_classes_Class::class);
        $list->method('getUri')->willReturn('http://example.test/items#list');
        $list->method('getClass')->with(TaoOntology::CLASS_URI_LIST)->willReturn($root);
        $list->method('isSubClassOf')->with($root)->willReturn(true);
        $property = $this->createMock(core_kernel_classes_Property::class);
        $property->method('getUri')->willReturn($uri);
        $property->method('getRange')->willReturn($list);

        return $property;
    }

    private function reportAction(
        core_kernel_classes_Class $folder,
        SettingsStorageInterface $storage,
        bool $canWrite,
        array &$data
    ): taoItems_actions_Items {
        $items = $this->createMock(taoItems_models_classes_ItemsService::class);
        $items->method('isItemClass')->with($folder)->willReturn(true);
        $user = $this->createMock(User::class);
        $session = $this->createMock(common_session_Session::class);
        $session->method('getUser')->willReturn($user);
        $permissions = $this->createMock(PermissionInterface::class);
        $permissions->method('getSupportedRights')->willReturn([PermissionInterface::RIGHT_READ]);
        $permissions->method('getPermissions')->with($user, [self::FOLDER])->willReturn([
            self::FOLDER => [PermissionInterface::RIGHT_READ],
        ]);
        $checker = $this->createMock(PermissionChecker::class);
        $checker->method('hasReadAccess')->with(self::FOLDER, $user)->willReturn(true);
        $lists = $this->createMock(ValueCollectionService::class);
        $lists->method('findAll')->willReturn(new ValueCollection(null, new Value(null, self::VALUE, 'Mathematics')));

        $action = $this->getMockBuilder(taoItems_actions_Items::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getClass',
                'getClassService',
                'getSession',
                'getServiceLocator',
                'hasWriteAccess',
                'validateCsrf',
                'setData',
                'setView',
            ])
            ->getMock();
        $action->method('getClass')->with(self::FOLDER)->willReturn($folder);
        $action->method('getClassService')->willReturn($items);
        $action->method('getSession')->willReturn($session);
        $action->method('hasWriteAccess')->with(self::FOLDER)->willReturn($canWrite);
        $action->method('getServiceLocator')->willReturn($this->getServiceManagerMock([
            PermissionInterface::SERVICE_ID => $permissions,
            PermissionChecker::class => $checker,
            SettingsStorageInterface::SERVICE_ID => $storage,
            FeatureFlagChecker::class => $this->createMock(FeatureFlagChecker::class),
            ValueCollectionService::SERVICE_ID => $lists,
        ]));
        $action->method('setData')->willReturnCallback(static function (string $key, mixed $value) use (&$data): void {
            $data[$key] = $value;
        });

        return $action;
    }

    private function saveRequest(): ServerRequest
    {
        return (new ServerRequest('POST', self::REPORT_URL))->withParsedBody([
            'classUri' => tao_helpers_Uri::encode(self::FOLDER),
            'saveLayout' => '1',
            'rows' => self::ROWS,
            'columns' => self::COLUMNS,
        ]);
    }

    private function targetRequest(): ServerRequest
    {
        return (new ServerRequest('POST', self::REPORT_URL))->withParsedBody([
            'classUri' => tao_helpers_Uri::encode(self::FOLDER),
            'saveTargets' => '1',
            'property' => self::COLUMNS,
            'targets' => json_encode([self::VALUE => '0'], JSON_THROW_ON_ERROR),
        ]);
    }
}
