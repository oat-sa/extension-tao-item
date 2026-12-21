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
use core_kernel_classes_Resource;
use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\ClientBuilder;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use oat\generis\model\data\permission\PermissionInterface;
use oat\generis\test\ServiceManagerMockTrait;
use oat\oatbox\user\User;
use oat\tao\model\accessControl\PermissionChecker;
use oat\tao\model\AdvancedSearch\AdvancedSearchChecker;
use oat\tao\model\featureFlag\FeatureFlagChecker;
use oat\tao\model\http\formatter\ResponseFormatter;
use oat\tao\model\Lists\Business\Domain\Value;
use oat\tao\model\Lists\Business\Domain\ValueCollection;
use oat\tao\model\Lists\Business\Service\ValueCollectionService;
use oat\tao\model\settings\SettingsStorageInterface;
use oat\tao\model\TaoOntology;
use oat\taoAdvancedSearch\model\SearchEngine\Service\IndexPrefixer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use tao_helpers_form_elements_Combobox;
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

    public function testEveryReaderRunQueriesTheIndexWithoutWritingSettings(): void
    {
        if (!class_exists(ClientBuilder::class) || !class_exists(IndexPrefixer::class)) {
            self::markTestSkipped('This transport test requires the optional Advanced Search extension.');
        }
        $folder = $this->folder();
        $property = $this->listProperty(self::ROWS);
        $property->method('getProperty')->willReturn($property);
        $property->method('getOnePropertyValue')->willReturn(
            new core_kernel_classes_Resource(tao_helpers_form_elements_Combobox::WIDGET_ID)
        );
        $folder->method('getProperties')->with(true)->willReturn([$property]);
        $folder->method('getProperty')->with(self::ROWS)->willReturn($property);
        $storage = $this->createMock(SettingsStorageInterface::class);
        $storage->expects(self::never())->method('set');
        $checker = $this->createMock(AdvancedSearchChecker::class);
        $checker->method('isEnabled')->willReturn(true);
        $prefixer = $this->createMock(IndexPrefixer::class);
        $prefixer->method('prefix')->with('items')->willReturn('test-items');
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects(self::exactly(2))->method('sendRequest')->willReturnCallback(
            static function (RequestInterface $request): Response {
                self::assertSame('/test-items/_search', $request->getUri()->getPath());
                parse_str($request->getUri()->getQuery(), $params);
                self::assertSame('false', $params['request_cache']);
                self::assertSame('false', $params['allow_partial_search_results']);
                $body = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
                self::assertArrayHasKey('match_none', $body['query']);

                return new Response(200, [
                    'Content-Type' => 'application/json',
                    'X-Elastic-Product' => 'Elasticsearch',
                ], json_encode([
                    'timed_out' => false,
                    '_shards' => ['failed' => 0],
                    'hits' => ['total' => ['value' => 0, 'relation' => 'eq']],
                    'aggregations' => ['rows' => ['buckets' => [['doc_count' => 0], ['doc_count' => 0]]]],
                ], JSON_THROW_ON_ERROR));
            }
        );
        $data = [];
        $reader = $this->reportAction($folder, $storage, false, $data, [
            Client::class => ClientBuilder::create()
                ->setHosts(['http://es.test:9200'])
                ->setHttpClient($transport)
                ->build(),
            IndexPrefixer::class => $prefixer,
            AdvancedSearchChecker::class => $checker,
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
            self::assertSame(200, $reader->getPsrResponse()->getStatusCode());
        }
    }

    public function testGenerationWithoutAdvancedSearchReturnsAnErrorWithoutFetchingItems(): void
    {
        $folder = $this->folder();
        $folder->method('getProperties')->with(true)->willReturn([$this->listProperty(self::ROWS)]);
        $folder->expects(self::never())->method('getInstances');
        $data = [];
        $action = $this->reportAction($folder, $this->createMock(SettingsStorageInterface::class), false, $data);
        $action->expects(self::once())->method('validateCsrf');
        $action->setRequest($this->generateRequest());
        $action->setResponse(new Response());
        $action->metadataReport();

        self::assertSame(503, $action->getPsrResponse()->getStatusCode());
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
            FeatureFlagChecker::class => $this->createMock(FeatureFlagChecker::class),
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
