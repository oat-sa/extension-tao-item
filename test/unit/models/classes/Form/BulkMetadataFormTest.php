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
use oat\tao\helpers\form\ElementMapFactory;
use Closure;
use oat\taoItems\model\Form\BulkMetadataForm;
use oat\taoItems\model\Form\ItemPropertiesFormFactory;
use oat\taoItems\model\TaoItemOntology;
use tao_helpers_form_elements_xhtml_Combobox as Combobox;
use tao_helpers_form_elements_xhtml_Hidden as Hidden;
use tao_helpers_form_elements_xhtml_Textbox as Textbox;
use tao_helpers_form_Form as Form;
use tao_helpers_form_validators_NotEmpty as NotEmpty;
use tao_helpers_Uri as Uri;

class BulkMetadataFormTest extends TestCase
{
    private const CLASS_URI = 'http://example.test/items#Biology';
    private const PROPERTY_URI = 'http://example.test/items#Subject';
    private const OTHER_PROPERTY_URI = 'http://example.test/items#Status';

    public function testReusesWidgetsForPropertiesEditableInBothClasses(): void
    {
        $name = Uri::encode(self::PROPERTY_URI);
        $firstProperty = new Textbox($name);
        $firstProperty->setValue('0');
        $secondProperty = new Textbox($name);
        $secondProperty->addValidator(new NotEmpty());
        $disabled = new Textbox(Uri::encode(self::OTHER_PROPERTY_URI));
        $disabled->disable();

        $first = $this->createForm(
            $firstProperty,
            new Textbox(Uri::encode(self::OTHER_PROPERTY_URI)),
            new Textbox(Uri::encode(OntologyRdfs::RDFS_LABEL)),
            new Textbox(Uri::encode(TaoItemOntology::PROPERTY_ITEM_MODEL)),
            new Hidden('id')
        );
        $second = $this->createForm(
            $secondProperty,
            $disabled,
            new Textbox(Uri::encode(OntologyRdfs::RDFS_LABEL)),
            new Textbox(Uri::encode(TaoItemOntology::PROPERTY_ITEM_MODEL)),
            new Hidden('id')
        );

        $class = $this->createClass(self::CLASS_URI);
        $otherClass = $this->createClass('http://example.test/items#Mathematics');
        $firstItem = $this->createItem();
        $secondItem = $this->createItem();
        $items = [
            ['class' => $class, 'item' => $firstItem],
            ['class' => $otherClass, 'item' => $secondItem],
        ];
        $widget = new Textbox($name);
        $widget->addValidator(new NotEmpty());
        $factory = $this->createFormFactory();
        $formBuilder = $this->createFormBuilder($first, $second);
        $elements = $this->createMock(ElementMapFactory::class);
        $elements->method('withInstance')->willReturnSelf();
        $elements->expects($this->once())->method('create')->willReturn($widget);

        $fields = (new BulkMetadataForm($factory, $elements, $formBuilder))->getFields($items, 'en-US');

        $this->assertSame(
            [self::PROPERTY_URI => ['control' => $widget, 'canClear' => false, 'canSet' => true]],
            $fields
        );
        $this->assertNull($widget->getRawValue());
        $this->assertSame('0', $firstProperty->getRawValue());
    }

    public function testKeepsOnlyListChoicesAvailableOnEverySelectedItem(): void
    {
        $name = Uri::encode(self::PROPERTY_URI);
        $firstProperty = new Combobox($name);
        $firstProperty->setOptions(['b' => 'Biology', 'm' => 'Mathematics', 'c' => 'Chemistry']);
        $secondProperty = new Combobox($name);
        $secondProperty->setOptions(['b' => 'Biology', 'c' => 'Chemistry', 'p' => 'Physics']);
        $secondProperty->setDisabledValues(['c']);

        $class = $this->createClass(self::CLASS_URI);
        $items = [
            ['class' => $class, 'item' => $this->createItem()],
            ['class' => $this->createClass('http://example.test/items#Mathematics'), 'item' => $this->createItem()],
        ];
        $widget = new Combobox($name);
        $factory = $this->createFormFactory();
        $formBuilder = $this->createFormBuilder($this->createForm($firstProperty), $this->createForm($secondProperty));
        $elements = $this->createMock(ElementMapFactory::class);
        $elements->method('withInstance')->willReturnSelf();
        $elements->method('create')->willReturn($widget);

        $fields = (new BulkMetadataForm($factory, $elements, $formBuilder))->getFields($items, 'en-US');

        $this->assertSame(['b' => 'Biology'], $fields[self::PROPERTY_URI]['control']->getOptions());
        $this->assertTrue($fields[self::PROPERTY_URI]['canClear']);
    }

    public function testShowsNoPropertiesWhenClassesHaveNoEditablePropertiesInCommon(): void
    {
        $class = $this->createClass(self::CLASS_URI);
        $otherClass = $this->createClass('http://example.test/items#Mathematics');
        $factory = $this->createFormFactory();
        $formBuilder = $this->createFormBuilder(
            $this->createForm(new Textbox(Uri::encode(self::PROPERTY_URI))),
            $this->createForm(new Textbox(Uri::encode(self::OTHER_PROPERTY_URI)))
        );
        $elements = $this->createMock(ElementMapFactory::class);
        $elements->method('withInstance')->willReturnSelf();
        $elements->expects($this->never())->method('create');

        $this->assertSame([], (new BulkMetadataForm($factory, $elements, $formBuilder))->getFields(
            [
                ['class' => $class, 'item' => $this->createItem()],
                ['class' => $otherClass, 'item' => $this->createItem()],
            ],
            'en-US'
        ));
    }

    private function createClass(string $uri): ResourceClass
    {
        $class = $this->createMock(ResourceClass::class);
        $class->method('getUri')->willReturn($uri);

        return $class;
    }

    private function createItem(): Resource
    {
        $item = $this->createMock(Resource::class);
        $item->method('getProperty')->willReturn($this->createMock(Property::class));

        return $item;
    }

    private function createForm(\tao_helpers_form_FormElement ...$fields): Form
    {
        $form = $this->createMock(Form::class);
        $form->method('getElements')->willReturn($fields);

        return $form;
    }

    private function createFormFactory(): ItemPropertiesFormFactory
    {
        $factory = $this->createMock(ItemPropertiesFormFactory::class);
        $factory->method('getOptions')->willReturn([]);

        return $factory;
    }

    private function createFormBuilder(Form ...$forms): Closure
    {
        return static function () use (&$forms): Form {
            return array_shift($forms);
        };
    }
}
