<?php

declare(strict_types=1);

// phpcs:ignore PSR12.Files.FileHeader.IncorrectOrder -- strict_types must precede the license header.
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
 *
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */

namespace oat\taoItems\test\unit\models\classes\Task;

use Closure;
use common_persistence_sql_Platform as SqlPlatform;
use common_persistence_SqlPersistence as SqlPersistence;
use common_session_Session as Session;
use core_kernel_classes_Class as ResourceClass;
use core_kernel_classes_Property as Property;
use core_kernel_classes_Resource as Resource;
use core_kernel_persistence_smoothsql_Resource as SmoothResource;
use core_kernel_persistence_smoothsql_SmoothModel as SmoothModel;
use core_kernel_persistence_smoothsql_SmoothRdfs as SmoothRdfs;
use Doctrine\DBAL\Result;
use oat\generis\model\data\event\ResourceUpdated;
use oat\taoItems\model\event\ItemUpdatedEvent;
use oat\generis\model\data\Ontology;
use oat\generis\model\OntologyRdf;
use oat\generis\test\ServiceManagerMockTrait;
use oat\generis\test\TestCase;
use oat\oatbox\event\EventManager;
use oat\oatbox\reporting\Report;
use oat\oatbox\session\SessionService;
use oat\oatbox\user\User;
use oat\tao\model\accessControl\ActionAccessControl;
use oat\tao\model\accessControl\PermissionChecker;
use oat\tao\model\TaoOntology;
use oat\taoItems\model\Form\BulkMetadataChanges;
use oat\taoItems\model\Task\BulkMetadataUpdateTask;
use PHPUnit\Framework\MockObject\MockObject;
use Throwable;

class BulkMetadataUpdateTaskTest extends TestCase
{
    use ServiceManagerMockTrait;

    private const ITEM_A = 'http://example.test/items#a';
    private const ITEM_B = 'http://example.test/items#b';
    private const SUBJECT = 'http://example.test/metadata#subject';
    private const STATUS = 'http://example.test/metadata#status';
    private const UNCHANGED = 'http://example.test/metadata#unchanged';
    private const LANGUAGE = 'en-US';

    private ResourceClass $class;
    private SmoothModel|MockObject $model;
    private SqlPersistence|MockObject $persistence;
    private SqlPlatform|MockObject $platform;
    private EventManager|MockObject $events;
    private BulkMetadataChanges|MockObject $validator;
    private BulkMetadataUpdateTask $task;

    public function setUp(): void
    {
        $this->class = $this->createMock(ResourceClass::class);
        $this->class->method('getUri')->willReturn(TaoOntology::ITEM_CLASS_URI);
        $this->class->method('equals')->willReturn(true);
        $this->model = $this->createMock(SmoothModel::class);
        $this->persistence = $this->createMock(SqlPersistence::class);
        $this->platform = $this->createMock(SqlPlatform::class);
        $this->events = $this->createMock(EventManager::class);
        $this->validator = $this->createMock(BulkMetadataChanges::class);
        $this->model->method('getPersistence')->willReturn($this->persistence);
        $this->persistence->method('getPlatform')->willReturn($this->platform);

        $this->task = $this->getMockBuilder(BulkMetadataUpdateTask::class)
            ->onlyMethods(['getItemLock', 'getMetadataValidator'])
            ->getMock();
        $this->task->method('getItemLock')->willReturn(null);
        $this->task->method('getMetadataValidator')->willReturn($this->validator);
    }

    public function testRollsBackOneItemAndValidatesTheNextItemAgainstItsOwnClass(): void
    {
        $otherClass = $this->createMock(ResourceClass::class);
        $otherClass->method('getUri')->willReturn('http://example.test/items#OtherClass');
        $otherClass->method('isSubClassOf')->with($this->class)->willReturn(true);
        $items = [$this->createItem(self::ITEM_A), $this->createItem(self::ITEM_B, $otherClass)];
        $this->configureServices(...$items);

        $original = [
            self::SUBJECT => ['old subject'],
            self::STATUS => ['old status'],
            self::UNCHANGED => ['old unchanged'],
        ];
        $values = [self::ITEM_A => $original, self::ITEM_B => $original];
        $inTransaction = false;
        $notificationEvents = [];
        $this->platform->method('getName')->willReturn('postgresql');
        $this->persistence->expects($this->exactly(2))->method('transactional')->willReturnCallback(
            static function (Closure $update) use (&$values, &$inTransaction): array {
                $snapshot = $values;
                $inTransaction = true;
                try {
                    return $update();
                } catch (Throwable $exception) {
                    $values = $snapshot;
                    throw $exception;
                } finally {
                    $inTransaction = false;
                }
            }
        );
        $this->persistence->expects($this->exactly(2))->method('query')
            ->with(
                'SELECT id FROM statements WHERE subject = ? AND predicate = ? FOR UPDATE',
                $this->callback(static fn (array $params): bool => $params[1] === OntologyRdf::RDF_TYPE)
            )
            ->willReturn($this->createMock(Result::class));

        $storage = $this->createMock(SmoothResource::class);
        $rdfs = $this->createMock(SmoothRdfs::class);
        $rdfs->method('getResourceImplementation')->willReturn($storage);
        $this->model->method('getRdfsInterface')->willReturn($rdfs);
        $storage->method('getPropertyValues')->willReturnCallback(
            static function (Resource $item, Property $property) use (&$values): array {
                return $values[$item->getUri()][$property->getUri()] ?? [];
            }
        );
        $storage->method('getRdfTriples')->willReturnCallback(
            function (Resource $item) use (&$values): \common_Collection {
                $triples = new \common_Collection(new \common_Object(__METHOD__));
                foreach ($values[$item->getUri()] ?? [] as $propertyUri => $propertyValues) {
                    foreach ($propertyValues as $value) {
                        $triple = new \core_kernel_classes_Triple();
                        $triple->predicate = $propertyUri;
                        $triple->object = $value;
                        $triple->lg = self::LANGUAGE;
                        $triples->add($triple);
                    }
                }

                return $triples;
            }
        );
        $storage->method('removePropertyValueByLg')->willReturnCallback(
            static function (Resource $item, Property $property, string $language) use (&$values): bool {
                unset($values[$item->getUri()][$property->getUri()]);
                return true;
            }
        );
        $storage->method('removePropertyValues')->willReturnCallback(
            static function (Resource $item, Property $property) use (&$values): bool {
                unset($values[$item->getUri()][$property->getUri()]);
                return true;
            }
        );
        $storage->method('setPropertyValueByLg')->willReturnCallback(
            static function (Resource $item, Property $property, string $value, string $language) use (&$values): bool {
                if ($item->getUri() === self::ITEM_A && $property->getUri() === self::STATUS) {
                    return false;
                }
                $values[$item->getUri()][$property->getUri()] = [$value];
                return true;
            }
        );
        $this->validator->expects($this->exactly(2))->method('validateItem')
            ->withConsecutive([$this->class, $items[0]], [$otherClass, $items[1]])
            ->willReturn([
                'errors' => [],
                'changes' => [
                    self::SUBJECT => ['action' => 'set', 'value' => 'new subject'],
                    self::STATUS => ['action' => 'set', 'value' => 'new status'],
                ],
            ]);
        $this->events->expects($this->exactly(2))->method('trigger')->willReturnCallback(
            function ($event) use (&$inTransaction, &$notificationEvents): void {
                if ($event instanceof ResourceUpdated) {
                    $notificationEvents[] = [
                        'uri' => $event->getResource()->getUri(),
                        'inTransaction' => $inTransaction,
                    ];
                    return;
                }
                $notificationEvents[] = [
                    'uri' => $event->getItemUri(),
                    'inTransaction' => $inTransaction,
                ];
            }
        );

        $payload = $this->createPayload(self::ITEM_A, self::ITEM_B);
        unset($payload['classUri']);
        $payload['itemClasses'] = [self::ITEM_A => $this->class->getUri(), self::ITEM_B => $otherClass->getUri()];
        $result = ($this->task)($payload);

        $this->assertSame([
            ['uri' => self::ITEM_B, 'inTransaction' => false],
            ['uri' => self::ITEM_B, 'inTransaction' => false],
        ], $notificationEvents);
        $this->assertSame($original, $values[self::ITEM_A]);
        $this->assertSame(['new subject'], $values[self::ITEM_B][self::SUBJECT]);
        $this->assertSame(['new status'], $values[self::ITEM_B][self::STATUS]);
        $this->assertSame($original[self::UNCHANGED], $values[self::ITEM_B][self::UNCHANGED]);
        $this->assertSame(Report::TYPE_WARNING, $result->getType());
        $this->assertSame(1, $result->getData()['succeeded']);
        $this->assertSame(self::ITEM_A, $result->getData()['failures'][0]['id']);
    }

    public function testRejectsMysqlBeforeWriting(): void
    {
        $this->configureServices($this->createItem(self::ITEM_A));
        $this->platform->method('getName')->willReturn('mysql');
        $this->persistence->expects($this->never())->method('query');
        $this->persistence->expects($this->never())->method('transactional');
        $this->validator->expects($this->never())->method('validateItem');
        $this->events->expects($this->never())->method('trigger');

        $result = ($this->task)($this->createPayload(self::ITEM_A));

        $this->assertSame(Report::TYPE_ERROR, $result->getType());
        $this->assertSame(1, $result->getData()['failed']);
    }

    private function createItem(string $uri, ?ResourceClass $class = null): Resource
    {
        $class ??= $this->class;
        $item = $this->createMock(Resource::class);
        $item->method('getUri')->willReturn($uri);
        $item->method('getTypes')->willReturn([$class->getUri() => $class]);
        $item->method('isClass')->willReturn(false);
        $item->method('getModel')->willReturn($this->model);
        $item->method('getProperty')->willReturnCallback(function (string $uri): Property {
            $property = $this->createMock(Property::class);
            $property->method('getUri')->willReturn($uri);
            $property->method('getLabel')->willReturn($uri);
            $property->method('isLgDependent')->willReturn(true);
            return $property;
        });

        return $item;
    }

    private function configureServices(Resource ...$items): void
    {
        $itemMap = [];
        $classes = [TaoOntology::ITEM_CLASS_URI => $this->class];
        foreach ($items as $item) {
            $itemMap[] = [$item->getUri(), $item];
            $classes += $item->getTypes();
        }
        $classMap = [];
        foreach ($classes as $uri => $class) {
            $classMap[] = [$uri, $class];
        }
        $ontology = $this->createMock(Ontology::class);
        $ontology->method('getClass')->willReturnMap($classMap);
        $ontology->method('getResource')->willReturnMap($itemMap);
        $user = $this->createMock(User::class);
        $user->method('getIdentifier')->willReturn('http://example.test/users#author');
        $session = $this->createMock(Session::class);
        $session->method('getUser')->willReturn($user);
        $session->method('getDataLanguage')->willReturn(self::LANGUAGE);
        $sessionService = $this->createMock(SessionService::class);
        $sessionService->method('getCurrentSession')->willReturn($session);
        $actionAccess = $this->createMock(ActionAccessControl::class);
        $actionAccess->method('contextHasWriteAccess')->willReturn(true);
        $permissionChecker = $this->createMock(PermissionChecker::class);
        $permissionChecker->method('hasWriteAccess')->willReturn(true);
        $this->task->setServiceLocator($this->getServiceManagerMock([
            Ontology::SERVICE_ID => $ontology,
            SessionService::SERVICE_ID => $sessionService,
            ActionAccessControl::SERVICE_ID => $actionAccess,
            PermissionChecker::class => $permissionChecker,
            EventManager::SERVICE_ID => $this->events,
        ]));
    }

    private function createPayload(string ...$ids): array
    {
        return [
            'classUri' => TaoOntology::ITEM_CLASS_URI,
            'itemIds' => $ids,
            'dataLanguage' => self::LANGUAGE,
            'changes' => [['propertyUri' => self::SUBJECT, 'action' => 'set', 'input' => []]],
        ];
    }
}
