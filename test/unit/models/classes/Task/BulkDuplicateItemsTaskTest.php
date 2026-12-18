<?php

/**
 * This program is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License as published by the Free Software
 * Foundation; version 2 of the License.
 */

declare(strict_types=1);

namespace oat\taoItems\test\unit\models\classes\Task;

use core_kernel_classes_Class;
use core_kernel_classes_Property;
use core_kernel_classes_Resource;
use common_session_Session;
use DomainException;
use oat\generis\model\data\Ontology;
use oat\generis\test\ServiceManagerMockTrait;
use oat\oatbox\reporting\Report;
use oat\oatbox\session\SessionService;
use oat\oatbox\user\User;
use oat\tao\model\accessControl\ActionAccessControl;
use oat\tao\model\accessControl\PermissionChecker;
use oat\tao\model\resources\Command\ResourceTransferCommand;
use oat\tao\model\resources\ResourceTransferResult;
use oat\tao\model\resources\Service\ResourceTransferProxy;
use oat\tao\model\TaoOntology;
use oat\tao\model\Translation\Entity\ResourceCollection;
use oat\tao\model\Translation\Entity\ResourceTranslation;
use oat\tao\model\Translation\Query\ResourceTranslationQuery;
use oat\tao\model\Translation\Repository\ResourceTranslationRepository;
use oat\taoItems\model\Task\BulkDuplicateItemsTask;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use RuntimeException;

class BulkDuplicateItemsTaskTest extends TestCase
{
    use ServiceManagerMockTrait;

    private const ITEM_URI = 'http://example.com/items#item';
    private const NEXT_ITEM_URI = 'http://example.com/items#next-item';
    private const TRANSLATION_URIS = ['http://example.com/items#fr', 'http://example.com/items#de'];

    /** @dataProvider copyScenarioProvider */
    public function testCompletedCopiesSurviveFailuresAndTheBatchContinues(
        ?int $failedTransfer,
        ?string $relinkExceptionClass,
        array $completedSourceUris
    ): void {
        $ontology = $this->createMock(Ontology::class);
        $class = $this->createMock(core_kernel_classes_Class::class);
        $class->method('getUri')->willReturn(TaoOntology::CLASS_URI_ITEM);
        $class->method('equals')->willReturn(true);
        $ontology->method('getClass')->willReturn($class);
        $originProperty = $this->createMock(core_kernel_classes_Property::class);
        $ontology->method('getProperty')->with(TaoOntology::PROPERTY_TRANSLATION_ORIGINAL_RESOURCE_URI)
            ->willReturn($originProperty);

        $resources = [];
        foreach (array_merge([self::ITEM_URI, self::NEXT_ITEM_URI], self::TRANSLATION_URIS) as $uri) {
            $resource = $this->createMock(core_kernel_classes_Resource::class);
            $resource->method('getUri')->willReturn($uri);
            $resource->method('hasType')->with($class)->willReturn(true);
            $resource->method('getTypes')->willReturn([$class]);
            $resources[$uri] = $resource;
        }
        foreach (self::TRANSLATION_URIS as $index => $uri) {
            $copy = $this->createMock(core_kernel_classes_Resource::class);
            $mustRelink = ($failedTransfer === null || $failedTransfer > $index + 2)
                && ($relinkExceptionClass === null || $index === 0);
            $invocation = $copy->expects($mustRelink ? $this->once() : $this->never())
                ->method('editPropertyValues')->with($originProperty, self::ITEM_URI . '-copy');
            if ($relinkExceptionClass !== null && $index === 0) {
                $invocation->willThrowException(new $relinkExceptionClass('Relinking failed'));
            }
            $resources[$uri . '-copy'] = $copy;
        }
        $ontology->method('getResource')->willReturnCallback(
            static fn(string $uri): core_kernel_classes_Resource => $resources[$uri]
        );

        $repository = $this->createMock(ResourceTranslationRepository::class);
        $repository->method('find')->willReturnCallback(
            static fn(ResourceTranslationQuery $query): ResourceCollection => new ResourceCollection(
                ...($query->getResourceUris() === [self::ITEM_URI]
                    ? array_map(
                        static fn(string $uri): ResourceTranslation => new ResourceTranslation($uri, $uri),
                        self::TRANSLATION_URIS
                    )
                    : [])
            )
        );
        $transfer = $this->createMock(ResourceTransferProxy::class);
        $transferCount = 0;
        $expectedTransferCount = $failedTransfer ?? ($relinkExceptionClass === null ? 3 : 2);
        $transfer->expects($this->exactly($expectedTransferCount + 1))->method('transfer')->willReturnCallback(
            function (ResourceTransferCommand $command) use (&$transferCount, $failedTransfer): ResourceTransferResult {
                ++$transferCount;
                $this->assertSame(TaoOntology::CLASS_URI_ITEM, $command->getTo());
                $this->assertTrue($command->keepOriginalAcl());
                $this->assertTrue($command->isCopyTo());
                $this->assertSame([ResourceTransferCommand::OPTION_INCREMENT_LABEL => true], $command->getOptions());
                if ($transferCount === $failedTransfer) {
                    throw new RuntimeException('Transfer failed');
                }

                return new ResourceTransferResult($command->getFrom() . '-copy');
            }
        );

        $session = $this->createMock(common_session_Session::class);
        $session->method('getUser')->willReturn($this->createMock(User::class));
        $sessionService = $this->createMock(SessionService::class);
        $sessionService->method('getCurrentSession')->willReturn($session);
        $accessControl = $this->createMock(ActionAccessControl::class);
        $accessControl->method('contextHasWriteAccess')->willReturn(true);
        $permissionChecker = $this->createMock(PermissionChecker::class);
        $permissionChecker->method('hasReadAccess')->willReturn(true);
        $permissionChecker->method('hasWriteAccess')->willReturn(true);

        $task = new BulkDuplicateItemsTask();
        $task->setLogger(new NullLogger());
        $task->setServiceLocator($this->getServiceManagerMock([
            Ontology::SERVICE_ID => $ontology,
            SessionService::SERVICE_ID => $sessionService,
            ActionAccessControl::SERVICE_ID => $accessControl,
            PermissionChecker::class => $permissionChecker,
            ResourceTransferProxy::class => $transfer,
            ResourceTranslationRepository::class => $repository,
        ]));

        $report = $task([
            'itemIds' => [self::ITEM_URI, self::NEXT_ITEM_URI],
            'itemClasses' => array_fill_keys([self::ITEM_URI, self::NEXT_ITEM_URI], TaoOntology::CLASS_URI_ITEM),
            'selectedClassIds' => [],
            'selectedClasses' => [],
        ]);
        $failed = $failedTransfer !== null || $relinkExceptionClass !== null;
        $data = $report->getData();
        $this->assertSame(2, $data['processed']);
        $this->assertSame($failed ? 1 : 2, $data['succeeded']);
        $this->assertSame($failed ? 1 : 0, $data['failed']);
        $this->assertSame($failed ? Report::TYPE_WARNING : Report::TYPE_SUCCESS, $report->getType());
        if (!$failed) {
            $this->assertSame([], $data['failures']);
            $this->assertSame([], $report->getChildren());
            return;
        }

        $failure = $data['failures'][0];
        $this->assertSame(self::ITEM_URI, $failure['id']);
        if ($completedSourceUris === []) {
            $this->assertArrayNotHasKey('completedCopies', $failure);
        } else {
            $this->assertSame(
                array_combine(
                    $completedSourceUris,
                    array_map(static fn(string $uri): string => $uri . '-copy', $completedSourceUris)
                ),
                $failure['completedCopies']
            );
            $this->assertStringContainsString('Some copies were created before the failure.', $failure['message']);
        }
        $this->assertSame($failure, $report->getChildren()[0]->getData());
        $restored = Report::jsonUnserialize(json_decode(json_encode($report), true));
        $this->assertSame($data, $restored->getData());
    }

    public function testItemOnlyTaskAcceptsLegacyPayloadWithoutClassSelectionFields(): void
    {
        $task = new BulkDuplicateItemsTask();
        $method = new ReflectionMethod($task, 'hasValidSelection');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke($task, [
            'itemIds' => [self::ITEM_URI],
            'itemClasses' => [self::ITEM_URI => TaoOntology::CLASS_URI_ITEM],
        ]));
    }

    public function copyScenarioProvider(): array
    {
        return [
            'success' => [null, null, []],
            'original transfer fails' => [1, null, []],
            'first translation fails' => [2, null, [self::ITEM_URI]],
            'later translation fails' => [3, null, [self::ITEM_URI, self::TRANSLATION_URIS[0]]],
            'translation relink fails' => [null, RuntimeException::class, [self::ITEM_URI, self::TRANSLATION_URIS[0]]],
            'translation relink domain error' => [
                null,
                DomainException::class,
                [self::ITEM_URI, self::TRANSLATION_URIS[0]],
            ],
        ];
    }
}
