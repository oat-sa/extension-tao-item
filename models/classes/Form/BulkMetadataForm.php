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
 * along with this program; if not, write to the Free Software Foundation,
 * Inc., 31 Milk St # 960789 Boston, MA 02196 USA.
 *
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */

declare(strict_types=1);

namespace oat\taoItems\model\Form;

use core_kernel_classes_Class as ResourceClass;
use core_kernel_classes_Resource as Resource;
use InvalidArgumentException;
use oat\generis\model\OntologyRdf;
use oat\generis\model\OntologyRdfs;
use oat\tao\helpers\form\ElementMapFactory;
use oat\tao\helpers\form\elements\TreeAware;
use oat\tao\model\TaoOntology;
use oat\taoItems\model\TaoItemOntology;
use tao_helpers_form_elements_Hidden as Hidden;
use tao_helpers_form_elements_Label as Label;
use tao_helpers_form_elements_MultipleElement as MultipleElement;
use tao_helpers_form_elements_Readonly as ReadonlyElement;
use tao_helpers_form_elements_ReadonlyLiteral as ReadonlyLiteral;
use tao_helpers_form_Form as Form;
use tao_helpers_form_FormElement as FormElement;
use tao_helpers_Uri as Uri;
use tao_actions_form_Instance as InstanceForm;
use Closure;

final class BulkMetadataForm
{
    private Closure $instanceFormBuilder;

    private const SYSTEM_PROPERTIES = [
        OntologyRdf::RDF_TYPE,
        OntologyRdfs::RDFS_LABEL,
        TaoItemOntology::PROPERTY_ITEM_MODEL,
        TaoItemOntology::PROPERTY_ITEM_CONTENT,
        TaoItemOntology::PROPERTY_ITEM_CONTENT_SOURCE_NAME,
        TaoItemOntology::PROPERTY_DATA_FILE_NAME,
        TaoOntology::PROPERTY_UNIQUE_IDENTIFIER,
        TaoOntology::PROPERTY_UPDATED_AT,
        TaoOntology::PROPERTY_UPDATED_BY,
        TaoOntology::PROPERTY_LOCK,
        TaoOntology::PROPERTY_TRANSLATION_TYPE,
        TaoOntology::PROPERTY_TRANSLATION_ORIGINAL_RESOURCE_URI,
        TaoOntology::PROPERTY_TRANSLATED_INTO_LANGUAGES,
    ];

    public function __construct(
        private ItemPropertiesFormFactory $itemProperties,
        private ElementMapFactory $elementFactory,
        ?Closure $instanceFormBuilder = null
    ) {
        $this->instanceFormBuilder = $instanceFormBuilder ?? fn (ResourceClass $class, Resource $item): Form =>
            (new InstanceForm($class, $item, $this->itemProperties->getOptions()))->getForm();
    }

    /**
     * @param non-empty-array<array{item: Resource, class: ResourceClass}> $items Authorized items and their classes.
     * @return array<string, array{control: FormElement, canClear: bool, canSet: bool}>
     */
    public function getFields(array $items, string $language): array
    {
        if ($items === []) {
            throw new InvalidArgumentException('Select at least one item.');
        }

        $fieldsByItem = [];
        foreach ($items as ['class' => $class, 'item' => $item]) {
            $fieldsByItem[] = self::getEditableFields(($this->instanceFormBuilder)($class, $item));
        }

        $commonFields = array_intersect_key(...$fieldsByItem);
        $firstItem = reset($items)['item'];
        $elementFactory = $this->elementFactory->withInstance($firstItem);
        $fields = [];

        foreach ($commonFields as $uri => $source) {
            $control = $elementFactory->create($firstItem->getProperty($uri), $language);
            if ($control === null) {
                continue;
            }

            // Keep the new control empty. The item forms are used only to establish
            // which controls and options are editable across the whole selection.
            $control->addAttribute('resourceType', TaoOntology::ITEM_CLASS_URI);
            $canClear = true;
            $options = $source instanceof MultipleElement && !$source instanceof TreeAware
                ? $source->getOptions()
                : null;

            foreach ($fieldsByItem as $itemFields) {
                $field = $itemFields[$uri];
                $canClear = $canClear && BulkMetadataChanges::canClear($field);

                if ($options !== null && $field instanceof MultipleElement) {
                    $options = array_diff_key($options, array_fill_keys($field->getDisabledValues(), true));
                    $options = array_intersect_key($options, $field->getOptions());
                }
            }

            if ($options !== null && $control instanceof MultipleElement) {
                $control->setOptions($options);
            }

            $canSet = BulkMetadataChanges::canSet($control);
            if (!$canSet && !$canClear) {
                continue;
            }
            $fields[$uri] = [
                'control' => $control,
                'canClear' => $canClear,
                'canSet' => $canSet,
            ];
        }

        return $fields;
    }

    /** @return array<string, FormElement> */
    public static function getEditableFields(Form $form): array
    {
        $fields = [];
        foreach ($form->getElements() as $element) {
            $uri = Uri::decode($element->getName());
            if (
                !$element->isDisabled()
                && !isset($element->getAttributes()['readonly'])
                && !($element instanceof Hidden || $element instanceof Label
                    || $element instanceof ReadonlyElement || $element instanceof ReadonlyLiteral)
                && \common_Utils::isUri($uri)
                && !in_array($uri, self::SYSTEM_PROPERTIES, true)
            ) {
                $fields[$uri] = $element;
            }
        }

        return $fields;
    }
}
