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
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA  02110-1301, USA.
 *
 * Copyright (c) 2002-2008 (original work) Public Research Centre Henri Tudor & University of Luxembourg
 *                         (under the project TAO & TAO2);
 *               2008-2010 (update and modification) Deutsche Institut für Internationale Pädagogische Forschung
 *                         (under the project TAO-TRANSFER);
 *               2009-2012 (update and modification) Public Research Centre Henri Tudor
 *                         (under the project TAO-SUSTAIN & TAO-DEV);
 *               2012-2018 (update and modification) Open Assessment Technologies SA (under the project TAO-PRODUCT);
 */

declare(strict_types=1);

use oat\oatbox\event\EventManager;
use oat\generis\model\OntologyRdfs;
use oat\tao\model\lock\LockManager;
use oat\tao\model\TaoOntology;
use oat\tao\model\accessControl\PermissionChecker;
use oat\tao\model\taskQueue\QueueDispatcherInterface;
use oat\tao\model\taskQueue\BatchTaskScheduler;
use oat\tao\model\taskQueue\Task\TaskInterface;
use oat\taoItems\model\Task\BulkDuplicateItemsTask;
use oat\taoItems\model\Form\Modifier\FormModifierProxy;
use oat\taoItems\model\ItemModelStatus;
use oat\tao\model\accessControl\Context;
use oat\generis\model\OntologyAwareTrait;
use oat\tao\model\resources\ResourceWatcher;
use oat\oatbox\validator\ValidatorInterface;
use oat\taoItems\model\event\ItemUpdatedEvent;
use oat\taoItems\model\event\ItemContentViewEvent;
use oat\tao\model\controller\SignedFormInstance;
use oat\taoItems\model\event\ItemRdfUpdatedEvent;
use oat\taoItems\model\Translation\Form\Modifier\TranslationFormModifierProxy;
use tao_helpers_form_FormContainer as FormContainer;
use oat\tao\model\Lists\Business\Validation\DependsOnPropertyValidator;

/**
 * Items Controller provide actions performed from url resolution
 *
 * @author Bertrand Chevrier, <taosupport@tudor.lu>
 * @package taoItems
 * @license GPLv2  http://www.opensource.org/licenses/gpl-2.0.php
 */
// phpcs:ignore
class taoItems_actions_Items extends tao_actions_SaSModule
{
    use OntologyAwareTrait;

    /**
     * @return EventManager
     */
    protected function getEventManager()
    {
        return $this->getServiceLocator()->get(EventManager::SERVICE_ID);
    }

    /**
     * overwrite the parent defaultData, adding the item label to be sent to the view
     */
    protected function defaultData()
    {
        parent::defaultData();
        if ($this->hasRequestParameter('uri')) {
            $uri = $this->getRequestParameter('uri');
            $classUri = $this->getRequestParameter('classUri');
            if (!empty($uri)) {
                $item = $this->getResource(tao_helpers_Uri::decode($uri));
                $this->setData('label', $item->getLabel());

                $this->setData(
                    'authoringUrl',
                    _url(
                        'authoring',
                        'Items',
                        'taoItems',
                        ['uri' => $uri, 'classUri' => $classUri]
                    )
                );

                $this->setData('previewUrl', $this->getClassService()->getPreviewUrl($item));
            }
        }
    }

    /**
     * (non-PHPdoc)
     * @see tao_actions_RdfController::getClassService()
     * @return taoItems_models_classes_ItemsService
     */
    protected function getClassService()
    {
        if (is_null($this->service)) {
            $this->service = taoItems_models_classes_ItemsService::singleton();
        }
        return $this->service;
    }

    /**
     * overwrite the parent cloneInstance to add the requiresRight only in Items
     * @see tao_actions_TaoModule::cloneInstance()
     * @requiresRight uri READ
     * @requiresRight classUri WRITE
     */
    public function cloneInstance()
    {
        return parent::cloneInstance();
    }

    /**
     * Copy multiple items to a destination.
     *
     * @see tao_actions_RdfController::copyAll()
     * @requiresRight ids WRITE
     */
    public function copyAll()
    {
        return parent::copyAll();
    }

    /**
     * Queue duplication for a multi-selection of items.
     *
     * @requiresRight ids WRITE
     */
    public function bulkDuplicate(): void
    {
        $items = $this->getBulkDuplicateItems();
        if ($items['items'] === [] && $items['classes'] === []) {
            $this->returnJson(['success' => false, 'errorMessage' => __('Select at least one item.')], 400);
            return;
        }

        try {
            if ($items['classes'] === []) {
                $scheduler = new BatchTaskScheduler(
                    $this->getPsrContainer()->get(QueueDispatcherInterface::SERVICE_ID)
                );
                $itemClasses = array_map(
                    static fn (array $entry): string => $entry['class']->getUri(),
                    $items['items']
                );
                $task = $scheduler->schedule(
                    array_keys($items['items']),
                    50,
                    new BulkDuplicateItemsTask(),
                    static fn (array $ids): array => [
                        'itemClasses' => array_intersect_key($itemClasses, array_flip($ids)),
                        'itemIds' => $ids,
                        'selectedClasses' => [],
                        'selectedClassIds' => [],
                    ],
                    __('Duplicate %d items', count($items['items'])),
                    static function (TaskInterface $task): void {
                        if (!$task->isEnqueued()) {
                            throw new RuntimeException('Unable to queue item duplication.');
                        }
                    }
                );
                $this->returnTaskJson($task);
                return;
            }

            $task = $this->getPsrContainer()->get(QueueDispatcherInterface::SERVICE_ID)->createTask(
                new BulkDuplicateItemsTask(),
                [
                    'itemClasses' => array_map(
                        static fn (array $entry): string => $entry['class']->getUri(),
                        $items['items']
                    ),
                    'itemIds' => array_keys($items['items']),
                    'selectedClasses' => array_map(static fn (array $entry): array => [
                        'parent' => $entry['parent']->getUri(),
                    ], $items['classes']),
                    'selectedClassIds' => array_keys($items['classes']),
                ],
                __('Duplicate %d items', count($items['items']) + count($items['classes']))
            );
            if (!$task->isEnqueued()) {
                $this->returnJson(['success' => false, 'errorMessage' => __('Unable to queue item duplication.')]);
                return;
            }
            $this->returnTaskJson($task);
        } catch (Throwable $exception) {
            $this->logError('Unable to queue bulk item duplication.', ['exception' => $exception]);
            $this->returnJson(['success' => false, 'errorMessage' => __('Unable to queue item duplication.')]);
        }
    }

    private function getBulkDuplicateItems(): array
    {
        if (!$this->isRequestPost()) {
            throw new common_exception_MethodNotAllowed();
        }
        $this->validateCsrf();
        $context = new Context([
            Context::PARAM_CONTROLLER => self::class,
            Context::PARAM_ACTION => 'cloneInstance',
        ]);
        if (!$this->hasWriteAccessByContext($context)) {
            throw new common_exception_Unauthorized();
        }

        $body = $this->getPsrRequest()->getParsedBody();
        $selection = is_array($body) ? ($body['ids'] ?? null) : null;
        if (!is_array($selection) || $selection === []) {
            throw new common_exception_BadRequest(__('Select at least one item.'));
        }

        $items = [];
        $classes = [];
        foreach ($selection as $entry) {
            if (!is_array($entry)) {
                throw new common_exception_BadRequest(__('Invalid item selection.'));
            }
            $id = $entry['id'] ?? null;
            $signature = $entry['signature'] ?? null;
            $expectedClass = $entry['classUri'] ?? $body['classUri'] ?? null;
            if (!is_string($id) || !common_Utils::isUri($id) || !is_string($signature)) {
                throw new common_exception_BadRequest(__('Invalid item selection.'));
            }
            $this->signatureValidator->checkSignature($signature, $id);
            if (
                !$this->getPsrContainer()->get(PermissionChecker::class)->hasReadAccess(
                    $id,
                    $this->getSession()->getUser()
                )
            ) {
                throw new common_exception_Unauthorized();
            }
            $this->validateInstanceRoot($id);
            $item = $this->getResource($id);
            if ($item->isClass()) {
                $class = $this->getClass($id);
                $parent = current($class->getParentClasses());
                $parentUri = $parent ? $parent->getUri() : null;
                if (!is_string($expectedClass) || $expectedClass !== $parentUri) {
                    throw new common_exception_BadRequest(
                        __('A selected class has changed parent. Select the classes again.')
                    );
                }
                if (
                    !$this->getPsrContainer()->get(PermissionChecker::class)->hasWriteAccess(
                        $parentUri,
                        $this->getSession()->getUser()
                    )
                ) {
                    throw new common_exception_Unauthorized();
                }
                $classes[$id] = ['class' => $class, 'parent' => $parent];
                continue;
            }
            $types = $item->getTypes();
            if (count($types) !== 1) {
                throw new common_exception_BadRequest(__('The selected item has no unambiguous class.'));
            }
            $class = reset($types);
            if (!$this->hasWriteAccess($class->getUri())) {
                throw new common_exception_Unauthorized();
            }
            if ($expectedClass !== null && $expectedClass !== $class->getUri()) {
                throw new common_exception_BadRequest(__('A selected item has changed class. Select the items again.'));
            }
            $items[$id] = ['class' => $class];
        }

        foreach ($items as $itemId => $entry) {
            foreach ($classes as $classId => $classEntry) {
                if (
                    $entry['class']->equals($classEntry['class'])
                    || $entry['class']->isSubClassOf($classEntry['class'])
                ) {
                    unset($items[$itemId]);
                    break;
                }
            }
        }

        return ['items' => $items, 'classes' => $classes];
    }

    /**
     * overwrite the parent moveInstance to add the requiresRight only in Items
     * @see tao_actions_TaoModule::moveInstance()
     * @requiresRight uri WRITE
     * @requiresRight destinationClassUri WRITE
     */
    public function moveInstance()
    {
        return parent::moveInstance();
    }

    /**
     * overwrite the parent moveAllInstances to add the requiresRight only in Items
     * @see tao_actions_TaoModule::moveAll()
     * @requiresRight ids WRITE
     */
    public function moveAll()
    {
        return parent::moveAll();
    }

    /**
     * overwrite the parent getOntologyData to add the requiresRight only in Items
     * @see tao_actions_TaoModule::getOntologyData()
     * @requiresRight classUri READ
     */
    public function getOntologyData()
    {
        return parent::getOntologyData();
    }

    /**
     * Edit an item instance
     *
     * @requiresRight id READ
     */
    public function editItem(): void
    {
        $this->defaultData();

        $itemClass = $this->getCurrentClass();
        $item = $this->getCurrentInstance();

        if (!$this->isLocked($item, 'item_locked.tpl')) {
            $lock = LockManager::getImplementation()->getLockData($item);

            if ($lock !== null && $lock->getOwnerId() == $this->getSession()->getUser()->getIdentifier()) {
                $this->setData('lockDate', $lock->getCreationTime());
                $this->setData('id', $item->getUri());
            }

            $itemUri = $item->getUri();
            $context = new Context(
                [
                    Context::PARAM_CONTROLLER => self::class,
                    Context::PARAM_ACTION => __FUNCTION__,
                ]
            );

            $hasWriteAccess = $this->hasWriteAccess($itemUri) && $this->hasWriteAccessByContext($context);

            $formContainer = new SignedFormInstance(
                $itemClass,
                $item,
                [
                    FormContainer::CSRF_PROTECTION_OPTION => true,
                    FormContainer::IS_DISABLED => !$hasWriteAccess,
                    FormContainer::ATTRIBUTE_VALIDATORS => [
                        'data-depends-on-property' => [
                            $this->getDependsOnPropertyValidator(),
                        ],
                    ],
                    FormContainer::FORM_MODIFIERS => [
                        FormModifierProxy::class,
                        TranslationFormModifierProxy::class,
                    ],
                ]
            );
            $myForm = $formContainer->getForm();

            $myForm->setOptions([
                'resourceType' => TaoOntology::ITEM_CLASS_URI
            ]);

            if ($hasWriteAccess) {
                if ($myForm->isSubmited() && $myForm->isValid()) {
                    $this->validateInstanceRoot($itemUri);

                    $properties = $myForm->getValues();

                    if (array_key_exists('warning', $properties)) {
                        $this->logWarning('Warning property is still in use', ['backend']);
                        unset($properties['warning']);
                    }

                    // Bind item properties and set default content:
                    $binder = new tao_models_classes_dataBinding_GenerisFormDataBinder($item);
                    $item = $binder->bind($properties);

                    $this->getEventManager()->trigger(new ItemUpdatedEvent($item->getUri(), $properties));
                    $this->getEventManager()->trigger(new ItemRdfUpdatedEvent($item->getUri(), $properties));

                    // If item label has been changed, do not use getLabel() to prevent cached value from lazy loading
                    $label = $item->getOnePropertyValue(new core_kernel_classes_Property(OntologyRdfs::RDFS_LABEL));
                    $this->setData('selectNode', tao_helpers_Uri::encode($item->getUri()));
                    $this->setData('label', ($label !== null) ? $label->literal : '');
                    $this->setData('message', __('Item saved'));
                    $this->setData('reload', true);
                }
            } else {
                $myForm->setActions([]);
            }

            $currentModel = $this->getClassService()->getItemModel($item);
            $hasPreview = false;
            $hasModel = false;

            if (!empty($currentModel)) {
                $hasModel = true;
                $isDeprecated = $this->getClassService()->hasModelStatus($item, [ItemModelStatus::INSTANCE_DEPRECATED]);
                $hasPreview = !$isDeprecated && $this->getClassService()->hasItemContent($item);
            }

            $this->setData('isPreviewEnabled', $hasPreview);
            $this->setData('updatedAt', $this->getResourceWatcher()->getUpdatedAt($item));
            $this->setData('isAuthoringEnabled', $hasModel);

            $this->setData('formTitle', __('Edit Item'));
            $this->setData('myForm', $myForm->render());
            $this->setData('itemUri', $item->getUri());

            $this->setView('Items/editItem.tpl');
        }
    }

    /**
     * Edit a class
     * @requiresRight id READ
     */
    public function editItemClass()
    {
        $this->defaultData();

        $clazz = $this->getClass($this->getRequestParameter('id'));

        if ($this->hasRequestParameter('property_mode')) {
            $this->setSessionAttribute('property_mode', $this->getRequestParameter('property_mode'));
        }

        $myForm = $this->getClassForm($clazz, $this->getClassService()->getRootClass());

        if ($this->hasWriteAccess($clazz->getUri())) {
            if ($myForm->isSubmited()) {
                if ($myForm->isValid()) {
                    if ($clazz instanceof core_kernel_classes_Resource) {
                        $this->setData("selectNode", tao_helpers_Uri::encode($clazz->getUri()));
                    }
                    $this->setData('message', __('Class schema saved'));
                    $this->setData('reload', false);
                }
            }
        } else {
            $myForm->setActions([]);
        }
        $this->setData('formTitle', __('Manage item class schema'));
        $this->setData('myForm', $myForm->render());
        $this->setView('form.tpl', 'tao');
    }

    /**
     * delete an item
     * called via ajax
     * @requiresRight id WRITE
     * @return void
     * @throws Exception
     */
    public function deleteItem()
    {
        return parent::deleteResource();
    }

    /**
     * delete a class
     * @requiresRight id WRITE
     * @throws Exception
     */
    public function deleteClass()
    {
        return parent::deleteClass();
    }

    /**
     * Delete all given resources
     *
     * @requiresRight ids WRITE
     *
     * @throws Exception
     */
    public function deleteAll()
    {
        return parent::deleteAll();
    }

    /**
     * Move class to another location
     * @requiresRight classUri WRITE
     */
    public function moveClass()
    {
        return parent::moveResource();
    }

    /**
     * @see TaoModule::translateInstance
     * @requiresRight uri WRITE
     * @return void
     */
    public function translateInstance()
    {
        $this->defaultData();
        parent::translateInstance();
        $this->setView('form.tpl', 'tao');
    }

    /**
     * Item Authoring tool loader action
     * @requiresRight id WRITE
     */
    public function authoring()
    {
        $this->defaultData();

        $item = $this->getResource($this->getRequestParameter('id'));

        if (!$this->isLocked($item, 'item_locked.tpl')) {
            $this->setData('error', false);
            try {
                $itemModel = $this->getClassService()->getItemModel($item);
                if ($itemModel !== null) {
                    $itemModelImpl = $this->getClassService()->getItemModelImplementation($itemModel);
                    $authoringUrl = $itemModelImpl->getAuthoringUrl($item);
                    if (!empty($authoringUrl)) {
                        LockManager::getImplementation()
                            ->setLock($item, $this->getSession()->getUser()->getIdentifier());
                        $this->getEventManager()->trigger(new ItemContentViewEvent($item));

                        // Add support for the translation and the side-by-side authoring tool
                        if ($this->getRequestParameter('translation') !== null) {
                            $authoringUrl = sprintf(
                                '%s&translation=%s',
                                $authoringUrl,
                                $this->getRequestParameter('translation')
                            );
                        }
                        if ($this->getRequestParameter('originResourceUri') !== null) {
                            $authoringUrl = sprintf(
                                '%s&originResourceUri=%s',
                                $authoringUrl,
                                $this->getRequestParameter('originResourceUri')
                            );
                        }

                        return $this->forwardUrl($authoringUrl);
                    }
                }
                throw new common_exception_NoImplementation();
            } catch (Exception $e) {
                if ($e instanceof InterruptedActionException) {
                    throw $e;
                }
                $this->setData('error', true);
                //build clear error or warning message:
                if (!empty($itemModel) && $itemModel instanceof core_kernel_classes_Resource) {
                    $errorMsg = __(
                        'No item authoring tool available for the selected type of item: %s'
                            . $itemModel->getLabel()
                    );
                } else {
                    $errorMsg = __('No item type selected for the current item.')
                        . " {$item->getLabel()} "
                        . __('Please select first the item type!');
                }
                $this->setData('errorMsg', $errorMsg);
            }
        }
    }

    private function getDependsOnPropertyValidator(): ValidatorInterface
    {
        return $this->getPsrContainer()->get(DependsOnPropertyValidator::class);
    }

    private function getResourceWatcher(): ResourceWatcher
    {
        return $this->getPsrContainer()->get(ResourceWatcher::SERVICE_ID);
    }
}
