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

namespace oat\taoItems\test\unit\models\classes\Form;

use core_kernel_classes_Class as ResourceClass;
use core_kernel_classes_Property as Property;
use core_kernel_classes_Resource as Resource;
use oat\generis\model\OntologyRdfs;
use oat\generis\test\TestCase;
use oat\tao\model\Lists\Business\Domain\Value;
use oat\tao\model\Lists\Business\Domain\ValueCollection;
use oat\tao\model\Lists\Business\Input\ValueCollectionSearchInput;
use oat\tao\model\Lists\Business\Service\ValueCollectionService;
use oat\taoItems\model\Form\BulkMetadataChanges;
use oat\taoItems\model\Form\ItemPropertiesFormFactory;
use tao_helpers_form_elements_xhtml_Combobox as Combobox;
use tao_helpers_form_elements_xhtml_Textbox as Textbox;
use tao_helpers_form_Form as Form;
use tao_helpers_form_FormElement as FormElement;
use tao_helpers_form_validators_NotEmpty as NotEmpty;
use tao_helpers_Uri as Uri;

class BulkMetadataChangesTest extends TestCase
{
    private const PROPERTY_URI = 'http://example.test/items#Metadata';
    private const LIST_VALUE_URI = 'http://example.test/lists#Biology';

    public function testUsesTheExistingTextWidgetAndRestoresTheRequestInput(): void
    {
        $name = Uri::encode(self::PROPERTY_URI);
        $field = new Textbox($name);
        $field->setValue('previous value');
        $previousInput = $_POST;

        $result = $this->validate($field, [
            'propertyUri' => self::PROPERTY_URI,
            'action' => 'set',
            'input' => [['name' => $name, 'value' => '0']],
        ]);

        $this->assertSame(
            ['changes' => [self::PROPERTY_URI => ['action' => 'set', 'value' => '0']], 'errors' => []],
            $result
        );
        $this->assertSame($previousInput, $_POST);
    }

    public function testRejectsBlankSetAndMandatoryClear(): void
    {
        $name = Uri::encode(self::PROPERTY_URI);
        $field = new Textbox($name);
        $field->setValue('previous value');
        $field->addValidator(new NotEmpty());

        $setResult = $this->validate($field, [
            'propertyUri' => self::PROPERTY_URI,
            'action' => 'set',
            'input' => [['name' => $name, 'value' => ' ']],
        ]);
        $clearResult = $this->validate($field, ['propertyUri' => self::PROPERTY_URI, 'action' => 'clear']);

        $this->assertSame([], $setResult['changes']);
        $this->assertArrayHasKey(self::PROPERTY_URI, $setResult['errors']);
        $this->assertSame([], $clearResult['changes']);
        $this->assertArrayHasKey(self::PROPERTY_URI, $clearResult['errors']);
    }

    public function testOnlyConfiguredListValuesAreAccepted(): void
    {
        $name = Uri::encode(self::PROPERTY_URI);
        $field = new Combobox($name);
        $field->setOptions([Uri::encode(self::LIST_VALUE_URI) => 'Biology']);
        $request = ['propertyUri' => self::PROPERTY_URI, 'action' => 'set'];

        $valid = $this->validate($field, $request + [
            'input' => [['name' => $name, 'value' => Uri::encode(self::LIST_VALUE_URI)]],
        ]);
        $invalid = $this->validate($field, $request + [
            'input' => [['name' => $name, 'value' => Uri::encode('http://example.test/lists#Unknown')]],
        ]);

        $this->assertSame(self::LIST_VALUE_URI, $valid['changes'][self::PROPERTY_URI]['value']);
        $this->assertSame([], $invalid['changes']);
        $this->assertArrayHasKey(self::PROPERTY_URI, $invalid['errors']);
    }

    public function testCannotSetLabelOrSubmitInputFromAnUnrelatedField(): void
    {
        $label = Uri::encode(OntologyRdfs::RDFS_LABEL);
        $result = $this->validate(new Textbox($label), [
            'propertyUri' => OntologyRdfs::RDFS_LABEL,
            'action' => 'set',
            'input' => [['name' => $label, 'value' => 'new label']],
        ]);
        $unrelated = $this->validate(new Textbox(Uri::encode(self::PROPERTY_URI)), [
            'propertyUri' => self::PROPERTY_URI,
            'action' => 'set',
            'input' => [['name' => $label, 'value' => 'new label']],
        ]);

        $this->assertSame([], $result['changes']);
        $this->assertArrayHasKey(OntologyRdfs::RDFS_LABEL, $result['errors']);
        $this->assertSame([], $unrelated['changes']);
        $this->assertArrayHasKey(self::PROPERTY_URI, $unrelated['errors']);
    }

    public function testValidatesDependentChoiceAgainstTheProposedParent(): void
    {
        $parentUri = 'http://example.test/items#Parent';
        $rangeUri = 'http://example.test/lists#Subjects';
        $parentName = Uri::encode($parentUri);
        $childName = Uri::encode(self::PROPERTY_URI);
        $parent = new Combobox($parentName);
        $parent->setOptions([Uri::encode(self::LIST_VALUE_URI) => 'Biology']);
        $child = new Combobox($childName);
        $child->addAttribute('data-depends-on-property', $parentName);
        $childUri = 'http://example.test/lists#Botany';
        $child->setOptions([Uri::encode('http://example.test/lists#Algebra') => 'Algebra']);

        $form = $this->createMock(Form::class);
        $form->method('getElements')->willReturn([$parent, $child]);
        $form->expects($this->once())->method('getValue')->with($parentName)
            ->willReturnCallback(static fn(): string => $parent->getEvaluatedValue());
        $factory = $this->createMock(ItemPropertiesFormFactory::class);
        $factory->method('getOptions')->willReturn([]);
        $item = $this->createMock(Resource::class);
        $property = $this->createMock(Property::class);
        $property->method('isMultiple')->willReturn(false);
        $property->method('getUri')->willReturn(self::PROPERTY_URI);
        $range = $this->createMock(ResourceClass::class);
        $range->method('getUri')->willReturn($rangeUri);
        $property->method('getRange')->willReturn($range);
        $item->method('getProperty')->willReturn($property);

        $collection = new ValueCollection($rangeUri, new Value(1, $childUri, 'Botany'));
        $valueCollections = $this->createMock(ValueCollectionService::class);
        $valueCollections->expects($this->once())->method('findAll')->with($this->callback(
            static fn(ValueCollectionSearchInput $input): bool =>
            $input->getSearchRequest()->getPropertyUri() === self::PROPERTY_URI
                && $input->getSearchRequest()->getParentListValues() === [self::LIST_VALUE_URI]
        ))->willReturn($collection);

        $result = (new BulkMetadataChanges($factory, $valueCollections, static fn(): Form => $form))->validateItem(
            $range,
            $item,
            [
                [
                    'propertyUri' => self::PROPERTY_URI,
                    'action' => 'set',
                    'input' => [['name' => $childName, 'value' => Uri::encode($childUri)]],
                ],
                [
                    'propertyUri' => $parentUri,
                    'action' => 'set',
                    'input' => [['name' => $parentName, 'value' => Uri::encode(self::LIST_VALUE_URI)]],
                ],
            ]
        );

        $this->assertSame([], $result['errors']);
        $this->assertSame($childUri, $result['changes'][self::PROPERTY_URI]['value']);
    }

    private function validate(FormElement $field, array $change): array
    {
        $form = $this->createMock(Form::class);
        $form->method('getElements')->willReturn([$field]);
        $factory = $this->createMock(ItemPropertiesFormFactory::class);
        $factory->method('getOptions')->willReturn([]);
        $item = $this->createMock(Resource::class);
        $property = $this->createMock(Property::class);
        $property->method('isMultiple')->willReturn(false);
        $item->method('getProperty')->willReturn($property);

        $bulkMetadataChanges = new BulkMetadataChanges(
            $factory,
            new ValueCollectionService(),
            static fn(): Form => $form
        );

        return $bulkMetadataChanges->validateItem(
            $this->createMock(ResourceClass::class),
            $item,
            [$change]
        );
    }
}
