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
use core_kernel_classes_Property as Property;
use core_kernel_classes_Resource as Resource;
use oat\tao\helpers\form\elements\AbstractSearchElement;
use oat\tao\helpers\form\elements\FormElementAware;
use oat\tao\helpers\form\elements\TreeAware;
use oat\tao\helpers\form\validators\CrossElementEvaluationAware;
use oat\tao\model\Lists\Business\Domain\ValueCollectionSearchRequest;
use oat\tao\model\Lists\Business\Input\ValueCollectionSearchInput;
use oat\tao\model\Lists\Business\Service\ValueCollectionService;
use oat\tao\model\Lists\Business\Validation\DependsOnPropertyValidator;
use tao_helpers_form_elements_AsyncFile as AsyncFile;
use tao_helpers_form_elements_Checkbox as Checkbox;
use tao_helpers_form_elements_File as File;
use tao_helpers_form_elements_GenerisAsyncFile as GenerisAsyncFile;
use tao_helpers_form_elements_Hiddenbox as Hiddenbox;
use tao_helpers_form_elements_MultipleElement as MultipleElement;
use tao_helpers_form_elements_Password as Password;
use tao_helpers_form_Form as Form;
use tao_helpers_form_FormElement as FormElement;
use tao_helpers_Uri as Uri;
use tao_actions_form_Instance as InstanceForm;
use Closure;
use Throwable;

class BulkMetadataChanges
{
    private Closure $instanceFormBuilder;

    public function __construct(
        private ItemPropertiesFormFactory $itemProperties,
        private ValueCollectionService $valueCollections,
        ?Closure $instanceFormBuilder = null
    ) {
        $this->instanceFormBuilder = $instanceFormBuilder ?? fn (ResourceClass $class, Resource $item): Form =>
            (new InstanceForm($class, $item, $this->itemProperties->getOptions()))->getForm();
    }

    public static function canSet(FormElement $field): bool
    {
        return !(self::isFile($field) || $field instanceof Hiddenbox || $field instanceof Password);
    }

    public static function canClear(FormElement $field): bool
    {
        return !self::isFile($field) && empty($field->getAttributes()['required']);
    }

    public function validateItem(ResourceClass $class, Resource $item, array $rawChanges): array
    {
        if ($rawChanges === [] || !array_is_list($rawChanges)) {
            return ['changes' => [], 'errors' => ['_form' => __('Select at least one change.')]];
        }

        $form = ($this->instanceFormBuilder)($class, $item);
        $fields = BulkMetadataForm::getEditableFields($form);
        $changes = [];
        $errors = [];
        $input = [];

        foreach ($rawChanges as $change) {
            if (!is_array($change) || !is_string($change['propertyUri'] ?? null)) {
                return ['changes' => [], 'errors' => ['_form' => __('Invalid metadata changes.')]];
            }

            $uri = $change['propertyUri'];
            $action = $change['action'] ?? null;
            $field = $fields[$uri] ?? null;
            if ($field === null || isset($changes[$uri])) {
                $errors[$uri] = __('This property cannot be edited.');
                continue;
            }

            if ($action === 'clear' && self::canClear($field)) {
                $changes[$uri] = ['action' => 'clear'];
                continue;
            }

            if ($action !== 'set' || !self::canSet($field)) {
                $errors[$uri] = __('This action is unavailable for the property.');
                continue;
            }

            $fieldInput = $this->getFieldInput($field, $change['input'] ?? null);
            if ($fieldInput === []) {
                $errors[$uri] = __('Enter or select a value.');
                continue;
            }

            $input += $fieldInput;
            $changes[$uri] = ['action' => 'set'];
        }

        if ($errors !== []) {
            return ['changes' => [], 'errors' => $errors];
        }

        // The Edit Item widgets read their inputs from POST. Feed them from only the
        // submitted fields, while retaining the other values in the source form
        // for cross-property validation.
        $previousInput = $_POST;
        try {
            $_POST = $input;
            foreach ($changes as $uri => $change) {
                $field = $fields[$uri];
                try {
                    $field->feedInputValue();
                    if ($change['action'] === 'clear' && !$field instanceof AbstractSearchElement) {
                        if ($field instanceof Checkbox || $field instanceof TreeAware) {
                            $field->setValues([]);
                        } else {
                            $field->setValue('');
                        }
                    } else {
                        $field->feed();
                    }
                } catch (Throwable $exception) {
                    $errors[$uri] = __('Invalid value.');
                }
            }

            foreach ($changes as $uri => &$change) {
                if ($change['action'] === 'clear' || isset($errors[$uri])) {
                    continue;
                }

                $field = $fields[$uri];
                try {
                    $error = $this->validateField($form, $field);
                    $property = $item->getProperty($uri);
                    $values = array_values((array) $field->getEvaluatedValue());
                    if ($error !== null || !$this->validValues($form, $property, $field, $values)) {
                        $errors[$uri] = $error ?? __('Enter or select a valid value.');
                        continue;
                    }
                    $change['value'] = $property->isMultiple() ? array_values(array_unique($values)) : $values[0];
                } catch (Throwable $exception) {
                    $errors[$uri] = __('Invalid value.');
                }
            }
            unset($change);

            foreach ($form->getElements() as $field) {
                $uri = Uri::decode($field->getName());
                $parent = Uri::decode($field->getAttributes()['data-depends-on-property'] ?? '');
                if (!isset($changes[$uri]) && isset($changes[$parent])) {
                    $error = $this->validateField($form, $field, DependsOnPropertyValidator::class);
                    if ($error !== null) {
                        $errors[$parent] = $error;
                    }
                }
            }
        } finally {
            $_POST = $previousInput;
        }

        return ['changes' => $errors === [] ? $changes : [], 'errors' => $errors];
    }

    private function getFieldInput(FormElement $field, mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input)) {
            return [];
        }

        $name = $field->getName();
        $usesIndexedNames = $field instanceof Checkbox || $field instanceof TreeAware;
        $values = [];
        foreach ($input as $entry) {
            $key = is_array($entry) ? ($entry['name'] ?? null) : null;
            if (!is_string($key) || !is_string($entry['value'] ?? null) || isset($values[$key])) {
                return [];
            }

            $matches = $usesIndexedNames
                ? (str_starts_with($key, $name . '_') && ctype_digit(substr($key, strlen($name) + 1)))
                : $key === $name;

            if (!$matches) {
                return [];
            }
            $values[$key] = $entry['value'];
        }

        return $values;
    }

    private function validateField(Form $form, FormElement $field, ?string $validatorClass = null): ?string
    {
        foreach ($field->getValidators() as $validator) {
            if ($validatorClass !== null && !$validator instanceof $validatorClass) {
                continue;
            }
            if ($validator instanceof FormElementAware || $validator instanceof CrossElementEvaluationAware) {
                $validator = clone $validator;
            }
            if ($validator instanceof FormElementAware) {
                $validator->setElement($field);
            }
            if ($validator instanceof CrossElementEvaluationAware) {
                $validator->acknowledge($form);
            }
            if (!$validator->evaluate($field->getRawValue())) {
                return $validator->getMessage() ?: __('Invalid value.');
            }
        }

        return null;
    }

    private function validValues(Form $form, Property $property, FormElement $field, array $values): bool
    {
        if ($values === [] || (!$property->isMultiple() && count($values) !== 1)) {
            return false;
        }

        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                return false;
            }
        }

        $parentName = $field->getAttributes()['data-depends-on-property'] ?? '';
        if ($field instanceof AbstractSearchElement || $parentName !== '') {
            $range = $property->getRange();
            if ($range === null) {
                return false;
            }
            $request = (new ValueCollectionSearchRequest())
                ->setValueCollectionUri($range->getUri())
                ->setUris(...$values);
            if ($parentName !== '') {
                $parentValues = array_values((array) $form->getValue($parentName));
                $request->setPropertyUri($property->getUri())->setParentListValues(...$parentValues);
            }
            $configured = $this->valueCollections->findAll(new ValueCollectionSearchInput($request));
            return array_diff($values, $configured->getUris()) === [];
        }
        if ($field instanceof MultipleElement) {
            $selected = array_map([Uri::class, 'encode'], $values);
            return array_diff($selected, array_keys($field->getOptions())) === []
                && array_intersect($selected, $field->getDisabledValues()) === [];
        }

        return true;
    }

    private static function isFile(FormElement $field): bool
    {
        return $field instanceof File || $field instanceof AsyncFile || $field instanceof GenerisAsyncFile;
    }
}
