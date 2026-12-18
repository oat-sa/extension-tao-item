<?php

/**
 * This program is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License as published by the Free Software
 * Foundation; version 2 of the License.
 */

declare(strict_types=1);

namespace oat\taoItems\model\Task;

use core_kernel_classes_Class;
use common_Utils as Utils;
use DomainException;
use oat\generis\model\data\Ontology;
use oat\oatbox\extension\AbstractAction;
use oat\oatbox\reporting\Report;
use oat\oatbox\session\SessionService;
use oat\tao\model\accessControl\ActionAccessControl;
use oat\tao\model\accessControl\Context;
use oat\tao\model\resources\Command\ResourceTransferCommand;
use oat\tao\model\resources\Service\ResourceTransferProxy;
use oat\tao\model\TaoOntology;
use oat\tao\model\Translation\Query\ResourceTranslationQuery;
use oat\tao\model\Translation\Repository\ResourceTranslationRepository;
use oat\tao\model\accessControl\PermissionChecker;
use Psr\Container\ContainerInterface;
use Throwable;

class BulkDuplicateItemsTask extends AbstractAction
{
    public function __invoke($params): Report
    {
        if (!$this->hasValidSelection($params)) {
            return Report::createError(__('Invalid selection for duplicating items.'));
        }

        $session = $this->getSessionService()->getCurrentSession();
        $user = $session->getUser();
        $ids = array_values(array_unique($params['itemIds']));
        $failures = [];
        $succeeded = 0;

        foreach ($params['selectedClassIds'] ?? [] as $classId) {
            try {
                $this->duplicateClass($classId, $params['selectedClasses'][$classId]['parent']);
                ++$succeeded;
            } catch (Throwable $exception) {
                $this->logError(
                    'Bulk item class duplication failed.',
                    ['classId' => $classId, 'exception' => $exception]
                );
                $failures[] = [
                    'id' => $classId,
                    'message' => $exception instanceof DomainException
                        ? $exception->getMessage()
                        : __('The class could not be duplicated.'),
                ];
            }
        }

        foreach ($ids as $id) {
            $completedCopies = [];
            try {
                if (
                    !$this->getActionAccessControl()->contextHasWriteAccess(
                        new Context([
                            Context::PARAM_CONTROLLER => \taoItems_actions_Items::class,
                            Context::PARAM_ACTION => 'cloneInstance',
                            Context::PARAM_USER => $user,
                        ])
                    )
                ) {
                    throw new DomainException(__('You no longer have permission to duplicate items.'));
                }

                $ontology = $this->getOntology();
                $root = $ontology->getClass(TaoOntology::CLASS_URI_ITEM);
                $classUri = $params['itemClasses'][$id];
                $class = $ontology->getClass($classUri);
                if (!$class->equals($root) && !$class->isSubClassOf($root)) {
                    throw new DomainException(__('The selected item class is unavailable.'));
                }

                $item = $ontology->getResource($id);
                $itemTypes = $item->getTypes();
                $itemTypeUris = array_map(
                    static fn(core_kernel_classes_Class $type): string => $type->getUri(),
                    $itemTypes
                );
                if (
                    $item->isClass()
                    || count($itemTypeUris) !== 1
                    || reset($itemTypeUris) !== $classUri
                ) {
                    throw new DomainException(__('The selected item has changed. Select the items again.'));
                }
                $permissionChecker = $this->getPermissionChecker();
                if (
                    !$permissionChecker->hasReadAccess($id, $user)
                    || !$permissionChecker->hasWriteAccess($classUri, $user)
                ) {
                    throw new DomainException(__('You no longer have permission to duplicate this item.'));
                }

                $this->duplicateItemAndTranslations($id, $classUri, $completedCopies);
                ++$succeeded;
            } catch (Throwable $exception) {
                if (!$exception instanceof DomainException) {
                    $this->logError('Bulk item duplication failed.', ['itemId' => $id, 'exception' => $exception]);
                }
                $failure = [
                    'id' => $id,
                    'message' => $exception instanceof DomainException
                        ? $exception->getMessage()
                        : __('The item could not be duplicated.'),
                ];
                if ($completedCopies !== []) {
                    $failure['completedCopies'] = $completedCopies;
                    $failure['message'] .= ' ' . __('Some copies were created before the failure.');
                }
                $failures[] = $failure;
            }
        }

        $processed = count($ids) + count($params['selectedClassIds'] ?? []);
        $data = [
            'processed' => $processed,
            'succeeded' => $succeeded,
            'failed' => count($failures),
            'failures' => $failures,
        ];
        $message = __('Duplicated %d out of %d items.', $succeeded, $processed);
        $report = $succeeded === 0
            ? Report::createError($message, $data)
            : ($failures === [] ? Report::createSuccess($message, $data) : Report::createWarning($message, $data));

        foreach ($failures as $failure) {
            $report->add(Report::createWarning(__('%s: %s', $failure['id'], $failure['message']), $failure));
        }

        return $report;
    }

    private function duplicateClass(string $classUri, string $parentUri): void
    {
        $ontology = $this->getOntology();
        $class = $ontology->getClass($classUri);
        $parent = $ontology->getClass($parentUri);
        $currentParent = current($class->getParentClasses());
        $user = $this->getSessionService()->getCurrentSession()->getUser();
        $permissions = $this->getPermissionChecker();

        if (!$currentParent || $currentParent->getUri() !== $parentUri) {
            throw new DomainException(__('The selected class has changed parent. Select the classes again.'));
        }
        if (!$permissions->hasReadAccess($classUri, $user) || !$permissions->hasWriteAccess($parentUri, $user)) {
            throw new DomainException(__('You no longer have permission to duplicate this class.'));
        }

        $this->getResourceTransfer()->transfer(new ResourceTransferCommand(
            $classUri,
            $parentUri,
            ResourceTransferCommand::ACL_KEEP_ORIGINAL,
            ResourceTransferCommand::TRANSFER_MODE_COPY,
            [ResourceTransferCommand::OPTION_INCREMENT_LABEL => true]
        ));
    }

    private function duplicateItemAndTranslations(
        string $itemUri,
        string $classUri,
        array &$completedCopies
    ): void {
        $translations = $this->getTranslationRepository()->find(new ResourceTranslationQuery([$itemUri]));
        $permissionChecker = $this->getPermissionChecker();
        $user = $this->getSessionService()->getCurrentSession()->getUser();
        $translationResources = [];
        foreach ($translations as $translation) {
            $translationResource = $this->getOntology()->getResource($translation->getResourceUri());
            $types = $translationResource->getTypes();
            if (count($types) !== 1) {
                throw new DomainException(__('A related language version has no unambiguous class.'));
            }
            $translationClassUri = reset($types)->getUri();
            if (
                !$permissionChecker->hasReadAccess($translationResource->getUri(), $user)
                || !$permissionChecker->hasWriteAccess($translationClassUri, $user)
            ) {
                throw new DomainException(__('You no longer have permission to duplicate a related language version.'));
            }
            $translationResources[] = [$translationResource, $translationClassUri];
        }

        $itemCopyUri = $this->copyResource($itemUri, $classUri, $completedCopies);
        $originProperty = $this->getOntology()->getProperty(TaoOntology::PROPERTY_TRANSLATION_ORIGINAL_RESOURCE_URI);

        foreach ($translationResources as [$translationResource, $translationClassUri]) {
            $translationCopyUri = $this->copyResource(
                $translationResource->getUri(),
                $translationClassUri,
                $completedCopies
            );
            $translationCopy = $this->getOntology()->getResource($translationCopyUri);
            $translationCopy->editPropertyValues($originProperty, $itemCopyUri);
        }
    }

    private function copyResource(string $resourceUri, string $classUri, array &$completedCopies): string
    {
        $result = $this->getResourceTransfer()->transfer(new ResourceTransferCommand(
            $resourceUri,
            $classUri,
            ResourceTransferCommand::ACL_KEEP_ORIGINAL,
            ResourceTransferCommand::TRANSFER_MODE_COPY,
            [ResourceTransferCommand::OPTION_INCREMENT_LABEL => true]
        ));

        $destinationUri = $result->getDestination();
        $completedCopies[$resourceUri] = $destinationUri;

        return $destinationUri;
    }

    private function hasValidSelection($params): bool
    {
        if (!is_array($params)) {
            return false;
        }

        // Class selection was added after the initial task payload format.
        // Treat omitted fields as empty to keep item-only queued tasks valid.
        $selectedClassIds = $params['selectedClassIds'] ?? [];
        $selectedClasses = $params['selectedClasses'] ?? [];

        if (
            !is_array($params['itemIds'] ?? null)
            || !is_array($params['itemClasses'] ?? null)
            || !is_array($selectedClassIds)
            || !is_array($selectedClasses)
            || ($params['itemIds'] === [] && $selectedClassIds === [])
        ) {
            return false;
        }

        foreach ($selectedClassIds as $classId) {
            if (
                !is_string($classId)
                || !Utils::isUri($classId)
                || !is_string($selectedClasses[$classId]['parent'] ?? null)
                || !Utils::isUri($selectedClasses[$classId]['parent'])
            ) {
                return false;
            }
        }

        foreach ($params['itemIds'] as $id) {
            if (
                !is_string($id)
                || !Utils::isUri($id)
                || !is_string($params['itemClasses'][$id] ?? null)
                || !Utils::isUri($params['itemClasses'][$id])
            ) {
                return false;
            }
        }

        return true;
    }

    private function getOntology(): Ontology
    {
        return $this->getContainer()->get(Ontology::SERVICE_ID);
    }

    private function getSessionService(): SessionService
    {
        return $this->getContainer()->get(SessionService::SERVICE_ID);
    }

    private function getActionAccessControl(): ActionAccessControl
    {
        return $this->getContainer()->get(ActionAccessControl::SERVICE_ID);
    }

    private function getPermissionChecker(): PermissionChecker
    {
        return $this->getContainer()->get(PermissionChecker::class);
    }

    private function getResourceTransfer(): ResourceTransferProxy
    {
        return $this->getContainer()->get(ResourceTransferProxy::class);
    }

    private function getTranslationRepository(): ResourceTranslationRepository
    {
        return $this->getContainer()->get(ResourceTranslationRepository::class);
    }

    private function getContainer(): ContainerInterface
    {
        return $this->getServiceManager()->getContainer();
    }
}
