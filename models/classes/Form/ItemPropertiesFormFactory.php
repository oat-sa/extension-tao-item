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

namespace oat\taoItems\model\Form;

use core_kernel_classes_Class as ResourceClass;
use core_kernel_classes_Resource as Resource;
use oat\oatbox\validator\ValidatorInterface;
use oat\tao\model\controller\SignedFormInstance;
use oat\tao\model\TaoOntology;
use oat\taoItems\model\Form\Modifier\FormModifierProxy;
use oat\taoItems\model\Translation\Form\Modifier\TranslationFormModifierProxy;
use tao_actions_form_Instance as InstanceForm;
use tao_helpers_form_Form as Form;
use tao_helpers_form_FormContainer as FormContainer;

class ItemPropertiesFormFactory
{
    public function __construct(private ValidatorInterface $dependsOnPropertyValidator)
    {
    }

    public function createForEditing(ResourceClass $class, Resource $item, bool $hasWriteAccess): Form
    {
        $container = new SignedFormInstance($class, $item, $this->getOptions() + [
            FormContainer::CSRF_PROTECTION_OPTION => true,
            FormContainer::IS_DISABLED => !$hasWriteAccess,
        ]);
        $form = $container->getForm();
        $form->setOptions(['resourceType' => TaoOntology::ITEM_CLASS_URI]);

        return $form;
    }

    public function createForBulkSelection(ResourceClass $class, Resource $item): Form
    {
        // The legacy container reads POST during construction. These source
        // forms must instead represent the currently stored property values.
        $input = $_POST;
        try {
            $_POST = [];
            $container = new InstanceForm($class, $item, $this->getOptions());
            return $container->getForm();
        } finally {
            $_POST = $input;
        }
    }

    private function getOptions(): array
    {
        return [
            FormContainer::ATTRIBUTE_VALIDATORS => [
                'data-depends-on-property' => [$this->dependsOnPropertyValidator],
            ],
            FormContainer::FORM_MODIFIERS => [
                FormModifierProxy::class,
                TranslationFormModifierProxy::class,
            ],
        ];
    }
}
