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
 * along with this program; if not, write to the Free Software Foundation,
 * Inc., 31 Milk St # 960789 Boston, MA 02196 USA.
 *
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */

namespace oat\taoItems\model\Task;

use common_persistence_SqlPersistence as SqlPersistence;
use common_Utils as Utils;
use core_kernel_classes_Class as ResourceClass;
use core_kernel_classes_Property as Property;
use core_kernel_classes_Resource as Resource;
use core_kernel_persistence_smoothsql_Resource as SmoothResource;
use core_kernel_persistence_smoothsql_SmoothModel as SmoothModel;
use DomainException;
use oat\generis\model\data\event\ResourceUpdated;
use oat\generis\model\data\Ontology;
use oat\generis\model\OntologyRdf;
use oat\oatbox\event\EventManager;
use oat\oatbox\extension\AbstractAction;
use oat\oatbox\reporting\Report;
use oat\oatbox\session\SessionService;
use oat\oatbox\user\User;
use oat\tao\model\accessControl\ActionAccessControl;
use oat\tao\model\accessControl\Context;
use oat\tao\model\accessControl\PermissionChecker;
use oat\tao\model\Lists\Business\Service\ValueCollectionService;
use oat\tao\model\Lists\Business\Validation\DependsOnPropertyValidator;
use oat\tao\model\lock\LockManager;
use oat\tao\model\TaoOntology;
use oat\taoItems\model\event\ItemUpdatedEvent;
use oat\taoItems\model\Form\BulkMetadataChanges;
use oat\taoItems\model\Form\ItemPropertiesFormFactory;
use Psr\Container\ContainerInterface;
use taoItems_actions_Items;
use Throwable;

class BulkMetadataUpdateTask extends AbstractAction
{
    public function __invoke($params): Report
    {
        if (!$this->hasValidSelection($params)) {
            return Report::createError(__('Invalid selection for updating item metadata.'));
        }

        $ontology = $this->getOntology();
        $root = $ontology->getClass(TaoOntology::ITEM_CLASS_URI);
        $session = $this->getSessionService()->getCurrentSession();
        $user = $session->getUser();
        $itemIds = array_values(array_unique($params['itemIds']));
        $failures = [];
        $notificationWarnings = [];
        $succeeded = 0;

        foreach ($itemIds as $itemId) {
            try {
                if (
                    !$this->getActionAccessControl()->contextHasWriteAccess(new Context([
                        Context::PARAM_CONTROLLER => taoItems_actions_Items::class,
                        Context::PARAM_ACTION => 'editItem',
                        Context::PARAM_USER => $user,
                    ]))
                ) {
                    throw new DomainException(__('You no longer have permission to edit item properties.'));
                }
                if ($params['dataLanguage'] !== $session->getDataLanguage()) {
                    throw new DomainException(__('Your data language changed after the task was submitted.'));
                }
                $class = $ontology->getClass($params['itemClasses'][$itemId] ?? $params['classUri']);
                if (!$class->equals($root) && !$class->isSubClassOf($root)) {
                    throw new DomainException(__('The selected item class is unavailable.'));
                }

                $item = $ontology->getResource($itemId);
                $result = $this->updateItem($item, $class, $user, $params['dataLanguage'], $params['changes']);
            } catch (DomainException $exception) {
                $failures[] = ['id' => $itemId, 'message' => $exception->getMessage()];
                continue;
            } catch (Throwable $exception) {
                $this->logError('Bulk item metadata update failed.', ['itemId' => $itemId, 'exception' => $exception]);
                $failures[] = ['id' => $itemId, 'message' => __('The item could not be updated.')];
                continue;
            }

            ++$succeeded;
            if ($result['didChange']) {
                try {
                    $this->getEventManager()->trigger(new ItemUpdatedEvent($item->getUri(), $result['changes']));
                } catch (Throwable $exception) {
                    $this->logWarning(
                        'Bulk item metadata was saved but notification failed.',
                        ['itemId' => $itemId, 'exception' => $exception]
                    );
                    $notificationWarnings[] = __(
                        'Metadata was saved for %s but the update notification failed.',
                        $itemId
                    );
                }
                try {
                    $this->getEventManager()->trigger(new ResourceUpdated($item));
                } catch (Throwable $exception) {
                    $this->logWarning(
                        'Bulk item metadata was saved but notification failed.',
                        ['itemId' => $itemId, 'exception' => $exception]
                    );
                    $notificationWarnings[] = __(
                        'Metadata was saved for %s but the update notification failed.',
                        $itemId
                    );
                }
            }
        }

        return $this->createResult(count($itemIds), $succeeded, $failures, $notificationWarnings);
    }

    protected function getMetadataValidator(): BulkMetadataChanges
    {
        return new BulkMetadataChanges(
            new ItemPropertiesFormFactory($this->getDependsOnPropertyValidator()),
            $this->getValueCollectionService()
        );
    }

    protected function getItemLock(Resource $item)
    {
        return LockManager::getImplementation()->getLockData($item);
    }

    private function hasValidSelection($params): bool
    {
        if (
            !is_array($params)
            || !is_string($params['dataLanguage'] ?? null)
            || (isset($params['itemClasses']) && !is_array($params['itemClasses']))
            || !is_array($params['itemIds'] ?? null)
            || $params['itemIds'] === []
            || !is_array($params['changes'] ?? null)
            || $params['changes'] === []
        ) {
            return false;
        }

        foreach ($params['itemIds'] as $itemId) {
            if (!is_string($itemId) || !Utils::isUri($itemId)) {
                return false;
            }
            $classUri = $params['itemClasses'][$itemId] ?? $params['classUri'] ?? null;
            if (!is_string($classUri) || !Utils::isUri($classUri)) {
                return false;
            }
        }

        return true;
    }

    private function updateItem(
        Resource $item,
        ResourceClass $class,
        User $user,
        string $language,
        array $requestedChanges
    ): array {
        $permissionChecker = $this->getPermissionChecker();
        if (!$permissionChecker->hasWriteAccess($item->getUri(), $user)) {
            throw new DomainException(__('You no longer have permission to edit this item.'));
        }

        $model = $item->getModel();
        $persistence = $model instanceof SmoothModel ? $model->getPersistence() : null;
        if (!$persistence instanceof SqlPersistence) {
            throw new DomainException(__('The item is not stored in a supported transactional ontology.'));
        }

        if ($persistence->getPlatform()->isTransactionActive() || !$this->supportsMetadataTransactions($persistence)) {
            throw new DomainException(__('The item is not stored in a supported transactional ontology.'));
        }

        return $persistence->transactional(
            function () use ($item, $class, $user, $language, $requestedChanges, $model, $persistence): array {
                // Hold the type rows so moving or deleting an item cannot race with its update.
                $persistence->query(
                    'SELECT id FROM statements WHERE subject = ? AND predicate = ? FOR UPDATE',
                    [$item->getUri(), OntologyRdf::RDF_TYPE]
                )->fetchFirstColumn();

                $types = $item->getTypes();
                if (count($types) !== 1 || !isset($types[$class->getUri()]) || $item->isClass()) {
                    throw new DomainException(__('The item no longer belongs to the selected class.'));
                }

                $lock = $this->getItemLock($item);
                if ($lock !== null && $lock->getOwnerId() !== $user->getIdentifier()) {
                    throw new DomainException(__('The item is locked by another user.'));
                }

                $result = $this->getMetadataValidator()->validateItem($class, $item, $requestedChanges);
                if ($result['errors'] !== []) {
                    throw new DomainException(implode(' ', array_unique(array_values($result['errors']))));
                }

                $didChange = $this->persistChanges(
                    $model->getRdfsInterface()->getResourceImplementation(),
                    $persistence,
                    $item,
                    $language,
                    $result['changes']
                );

                return ['didChange' => $didChange, 'changes' => $result['changes']];
            }
        );
    }

    private function supportsMetadataTransactions(SqlPersistence $persistence): bool
    {
        if ($persistence->getPlatform()->getName() !== 'postgresql') {
            throw new DomainException(__('Only PostgreSQL persistence is supported for updating item metadata.'));
        }

        return true;
    }

    private function persistChanges(
        SmoothResource $storage,
        SqlPersistence $persistence,
        Resource $item,
        string $language,
        array $changes
    ): bool {
        $didChange = false;
        foreach ($changes as $uri => $change) {
            $property = $item->getProperty($uri);
            $options = ['lg' => $property->isLgDependent() ? $language : ''];
            $oldValues = $storage->getPropertyValues($item, $property, $options);
            if ($property->isLgDependent() && $language !== '') {
                $oldValues = $this->getValuesForLanguage($storage, $persistence, $item, $property, $language);
            }
            $newValues = $change['action'] === 'set' ? (array) $change['value'] : [];
            if ($oldValues === $newValues) {
                continue;
            }

            if ($oldValues !== []) {
                if ($property->isLgDependent()) {
                    // Clearing or setting a language-specific value only changes that language.
                    // The untagged row remains as the fallback when the submitted language is non-empty.
                    $storage->removePropertyValueByLg($item, $property, $language);
                } else {
                    $storage->removePropertyValues($item, $property);
                }

                $remainingValues = $property->isLgDependent() && $language !== ''
                    ? $this->getValuesForLanguage($storage, $persistence, $item, $property, $language)
                    : $storage->getPropertyValues($item, $property, $options);
                if ($remainingValues !== []) {
                    throw new DomainException(
                        __('The existing value of %s could not be removed.', $property->getLabel())
                    );
                }
            }

            foreach ($newValues as $value) {
                if (!$storage->setPropertyValueByLg($item, $property, $value, $language)) {
                    throw new DomainException(__('The value of %s could not be saved.', $property->getLabel()));
                }
            }
            $didChange = true;
        }

        return $didChange;
    }

    private function getValuesForLanguage(
        SmoothResource $storage,
        SqlPersistence $persistence,
        Resource $item,
        Property $property,
        string $language
    ): array {
        $values = [];
        foreach ($storage->getRdfTriples($item)->sequence as $triple) {
            if ($triple->predicate === $property->getUri() && $triple->lg === $language) {
                $values[] = $persistence->getPlatform()->getPhpTextValue($triple->object);
            }
        }

        return $values;
    }

    private function createResult(int $processed, int $succeeded, array $failures, array $notificationWarnings): Report
    {
        $message = __('Metadata updated for %d out of %d items.', $succeeded, $processed);
        $data = [
            'processed' => $processed,
            'succeeded' => $succeeded,
            'failed' => count($failures),
            'failures' => $failures,
        ];

        if ($succeeded === 0) {
            $report = Report::createError($message, $data);
        } elseif ($failures !== [] || $notificationWarnings !== []) {
            $report = Report::createWarning($message, $data);
        } else {
            $report = Report::createSuccess($message, $data);
        }

        foreach ($failures as $failure) {
            $report->add(Report::createWarning(__('%s: %s', $failure['id'], $failure['message'])));
        }
        foreach ($notificationWarnings as $warning) {
            $report->add(Report::createWarning($warning));
        }

        return $report;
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

    private function getEventManager(): EventManager
    {
        return $this->getContainer()->get(EventManager::SERVICE_ID);
    }

    private function getPermissionChecker(): PermissionChecker
    {
        return $this->getContainer()->get(PermissionChecker::class);
    }

    private function getDependsOnPropertyValidator(): DependsOnPropertyValidator
    {
        return $this->getContainer()->get(DependsOnPropertyValidator::class);
    }

    private function getValueCollectionService(): ValueCollectionService
    {
        return $this->getContainer()->get(ValueCollectionService::class);
    }

    private function getContainer(): ContainerInterface
    {
        return $this->getServiceManager()->getContainer();
    }
}
