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

use common_exception_ResourceNotFound;
use common_exception_Unauthorized;
use common_ext_Extension;
use common_session_Session;
use core_kernel_classes_Class;
use core_kernel_classes_Property;
use core_kernel_classes_Resource;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use oat\generis\model\data\permission\PermissionInterface;
use oat\generis\model\Middleware\MiddlewareExtensionsMapper;
use oat\generis\model\Middleware\MiddlewareRequestHandler;
use oat\generis\test\ServiceManagerMockTrait;
use oat\oatbox\extension\Manifest;
use oat\oatbox\user\User;
use oat\tao\model\accessControl\PermissionChecker;
use oat\tao\model\featureFlag\FeatureFlagChecker;
use oat\tao\model\http\formatter\ResponseFormatter;
use oat\tao\model\Lists\Business\Domain\Value;
use oat\tao\model\Lists\Business\Domain\ValueCollection;
use oat\tao\model\Lists\Business\Service\ValueCollectionService;
use oat\tao\model\menu\Action;
use oat\tao\model\menu\MenuService;
use oat\tao\model\menu\Perspective;
use oat\tao\model\menu\Section;
use oat\tao\model\settings\SettingsStorageInterface;
use oat\tao\model\TaoOntology;
use oat\taoItems\model\report\MetadataReportActual;
use oat\taoItems\model\report\MetadataReportCountProvider;
use oat\taoItems\model\report\MetadataReportMenuMiddleware;
use oat\taoItems\model\report\MetadataReportServiceProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Relay\RelayBuilder;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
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

    /** @dataProvider disabledRequests */
    public function testDisabledReportRejectsDirectRequests(string $method, ?string $operation): void
    {
        $action = $this->getMockBuilder(taoItems_actions_Items::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getClass', 'getServiceLocator', 'setView'])
            ->getMock();
        $featureFlags = $this->createMock(FeatureFlagChecker::class);
        $featureFlags->expects(self::once())->method('isEnabled')
            ->with('FEATURE_FLAG_METADATA_REPORT_ENABLED')->willReturn(false);
        $action->method('getServiceLocator')->willReturn($this->getServiceManagerMock([
            FeatureFlagChecker::class => $featureFlags,
        ]));
        $action->expects(self::never())->method('getClass');
        $action->expects(self::never())->method('setView');

        $folder = ['classUri' => tao_helpers_Uri::encode(self::FOLDER)];
        $request = new ServerRequest($method, self::REPORT_URL);
        $action->setRequest($operation === null
            ? $request->withQueryParams($folder)
            : $request->withParsedBody($folder + [$operation => '1']));

        $this->expectException(common_exception_ResourceNotFound::class);
        $action->metadataReport();
    }

    public static function disabledRequests(): array
    {
        return [
            'open' => ['GET', null],
            'save layout' => ['POST', 'saveLayout'],
            'save targets' => ['POST', 'saveTargets'],
            'generate' => ['POST', 'generateReport'],
        ];
    }

    /**
     * @dataProvider featureFlagStates
     * @backupGlobals enabled
     */
    public function testReportMenuVisibilityFollowsEnvironment(?string $value, bool $enabled): void
    {
        $flag = 'FEATURE_FLAG_METADATA_REPORT_ENABLED';
        if ($value === null) {
            unset($_ENV[$flag]);
        } else {
            $_ENV[$flag] = $value;
        }
        $featureFlags = new FeatureFlagChecker();
        $featureFlags->setServiceManager($this->getServiceManagerMock());

        $reportAction = $this->createStub(Action::class);
        $reportAction->method('getId')->willReturn('item-class-metadata-report');
        $otherAction = $this->createStub(Action::class);
        $otherAction->method('getId')->willReturn('item-class-schema');
        $section = new Section(['id' => 'manage_items'], [], [$otherAction, $reportAction]);
        $menu = $this->createStub(MenuService::class);
        $menu->method('retrieveAllPerspectives')->willReturn([new Perspective(['id' => 'items'], [$section])]);

        $extension = $this->createStub(common_ext_Extension::class);
        $extension->method('getManifest')->willReturn(new Manifest(dirname(__DIR__, 3) . '/manifest.php'));
        $container = $this->getServiceManagerMock([
            MetadataReportMenuMiddleware::class => new MetadataReportMenuMiddleware($featureFlags, $menu),
        ])->getContainer();
        $map = (new MiddlewareExtensionsMapper())->map([$extension]);
        $handler = new MiddlewareRequestHandler($container, new RelayBuilder(), $map);

        $request = (new ServerRequest('GET', '/backoffice/tao/Main/index'))->withQueryParams(['structure' => 'items']);
        $response = new Response();

        self::assertSame($response, $handler->withOriginalResponse($response)->handle($request));
        self::assertSame($enabled ? [$otherAction, $reportAction] : [$otherAction], $section->getActions());
    }

    public static function featureFlagStates(): array
    {
        return ['unset' => [null, false], 'off' => ['false', false], 'on' => ['true', true]];
    }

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

    public function testEveryReaderRunUsesTheCountProviderWithoutWritingSettings(): void
    {
        $folder = $this->folder();
        $folder->method('getProperties')->with(true)->willReturn([$this->listProperty(self::ROWS)]);
        $storage = $this->createMock(SettingsStorageInterface::class);
        $storage->expects(self::never())->method('set');
        $storage->method('get')->willReturn(json_encode([self::VALUE => 0], JSON_THROW_ON_ERROR));
        $provider = $this->createMock(MetadataReportCountProvider::class);
        $provider->method('isAvailable')->willReturn(true);
        $provider->expects(self::exactly(2))->method('count')->with($folder, [], [self::ROWS => [self::VALUE]])
            ->willReturn(['total' => 0, 'rows' => [0, 0], 'columns' => [], 'cells' => [[], []]]);
        $data = [];
        $reader = $this->reportAction($folder, $storage, false, $data, [
            MetadataReportActual::class => $this->reportService($provider),
        ]);
        $reader->expects(self::exactly(2))->method('validateCsrf');
        $reader->expects(self::never())->method('hasWriteAccess');
        $reader->setRequest($this->generateRequest());

        for ($run = 0; $run < 2; $run++) {
            $reader->setResponse(new Response());
            $reader->metadataReport();

            $response = json_decode((string) $reader->getPsrResponse()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($response['success']);
            self::assertSame(0, $response['data']['total']);
            self::assertSame([
                ['label' => 'Mathematics', 'actual' => 0, 'target' => 0],
                ['label' => null, 'actual' => 0, 'target' => null],
            ], $response['data']['rows']['values']);
            self::assertNull($response['data']['columns']);
            self::assertSame(200, $reader->getPsrResponse()->getStatusCode());
        }
    }

    /** @dataProvider unavailableProviders */
    public function testGenerationWithoutAnAvailableProviderDoesNotFetchItems(bool $registered): void
    {
        $folder = $this->folder();
        $folder->method('getProperties')->with(true)->willReturn([$this->listProperty(self::ROWS)]);
        $folder->expects(self::never())->method('getInstances');
        $provider = null;
        if ($registered) {
            $provider = $this->createMock(MetadataReportCountProvider::class);
            $provider->method('isAvailable')->willReturn(false);
            $provider->expects(self::never())->method('count');
        }
        $data = [];
        $action = $this->reportAction($folder, $this->createMock(SettingsStorageInterface::class), false, $data, [
            MetadataReportActual::class => $this->reportService($provider),
        ]);
        $action->expects(self::once())->method('validateCsrf');
        $action->setRequest($this->generateRequest());
        $action->setResponse(new Response());
        $action->metadataReport();

        self::assertSame(503, $action->getPsrResponse()->getStatusCode());
        $response = json_decode((string) $action->getPsrResponse()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Advanced Search must be enabled to generate this report.', $response['message']);
    }

    public static function unavailableProviders(): array
    {
        return ['not installed' => [false], 'disabled' => [true]];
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
        $featureFlags = $this->createMock(FeatureFlagChecker::class);
        $featureFlags->expects(self::once())->method('isEnabled')
            ->with('FEATURE_FLAG_METADATA_REPORT_ENABLED')->willReturn(true);
        $action->setServiceLocator($this->getServiceManagerMock([FeatureFlagChecker::class => $featureFlags]));
        $action->expects(self::never())->method('getClass');
        $action->setRequest(
            (new ServerRequest('GET', self::REPORT_URL))->withQueryParams(['classUri' => ['bad']])
        );

        $this->expectException(tao_models_classes_MissingRequestParameterException::class);
        $action->metadataReport();
    }

    private function folder(): core_kernel_classes_Class&MockObject
    {
        $folder = $this->createMock(core_kernel_classes_Class::class);
        $folder->method('getUri')->willReturn(self::FOLDER);
        $folder->method('getLabel')->willReturn('Folder');
        $folder->method('getInstances')->willReturn([]);
        $folder->method('getSubClasses')->willReturn([]);

        return $folder;
    }

    private function listProperty(string $uri): core_kernel_classes_Property&MockObject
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
        array &$data,
        array $services = []
    ): taoItems_actions_Items&MockObject {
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
        $featureFlags = $this->createStub(FeatureFlagChecker::class);
        $featureFlags->method('isEnabled')->willReturnCallback(
            static fn (string $flag): bool => $flag === 'FEATURE_FLAG_METADATA_REPORT_ENABLED'
        );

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
        $action->method('getServiceLocator')->willReturn($this->getServiceManagerMock($services + [
            PermissionInterface::SERVICE_ID => $permissions,
            PermissionChecker::class => $checker,
            SettingsStorageInterface::SERVICE_ID => $storage,
            FeatureFlagChecker::class => $featureFlags,
            ValueCollectionService::SERVICE_ID => $lists,
            ResponseFormatter::class => new ResponseFormatter(),
        ]));
        $action->method('setData')->willReturnCallback(static function (string $key, mixed $value) use (&$data): void {
            $data[$key] = $value;
        });

        return $action;
    }

    private function generateRequest(): ServerRequest
    {
        return (new ServerRequest('POST', self::REPORT_URL))->withParsedBody([
            'classUri' => tao_helpers_Uri::encode(self::FOLDER),
            'generateReport' => '1',
            'rows' => self::ROWS,
        ]);
    }

    private function reportService(?MetadataReportCountProvider $provider): MetadataReportActual
    {
        $container = new ContainerBuilder();
        $container->register(FeatureFlagChecker::class)->setSynthetic(true);
        $container->register(MenuService::class)->setSynthetic(true);
        $instanceof = [];
        (new MetadataReportServiceProvider())(new ContainerConfigurator(
            $container,
            new PhpFileLoader($container, new FileLocator()),
            $instanceof,
            __FILE__,
            __FILE__
        ));

        if ($provider !== null) {
            $container->register(MetadataReportCountProvider::class)->setSynthetic(true)->setPublic(true);
        }
        $container->compile();
        if ($provider !== null) {
            $container->set(MetadataReportCountProvider::class, $provider);
        }

        return $container->get(MetadataReportActual::class);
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
