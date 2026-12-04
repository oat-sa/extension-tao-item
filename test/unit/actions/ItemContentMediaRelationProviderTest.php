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
 * Foundation, Inc., 31 Milk St # 960789 Boston, MA 02196 USA.
 *
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA.
 */

declare(strict_types=1);

namespace oat\taoItems\test\unit\actions;

use oat\generis\test\TestCase;
use oat\tao\model\resources\relation\service\ResourceRelationServiceProxy;
use ReflectionMethod;

class ItemContentMediaRelationProviderTest extends TestCase
{
    public function testNoRegisteredServices(): void
    {
        $this->assertFalse($this->invokeHasMediaRelationProvider($this->createProxy([])));
    }

    public function testOnlyNonMediaServiceIsRegistered(): void
    {
        $this->assertFalse(
            $this->invokeHasMediaRelationProvider($this->createProxy(['items' => ['some/service']]))
        );
    }

    public function testEmptyMediaServiceListIsNotAProvider(): void
    {
        $this->assertFalse(
            $this->invokeHasMediaRelationProvider($this->createProxy(['media' => []]))
        );
    }

    public function testMediaServiceListWithProviderIsRegistered(): void
    {
        $this->assertTrue(
            $this->invokeHasMediaRelationProvider(
                $this->createProxy(['media' => ['some/service'], 'items' => ['other/service']])
            )
        );
    }

    private function createProxy(array $services): ResourceRelationServiceProxy
    {
        $proxy = $this->createMock(ResourceRelationServiceProxy::class);
        $proxy->method('getOption')
            ->with(ResourceRelationServiceProxy::OPTION_SERVICES, [])
            ->willReturn($services);

        return $proxy;
    }

    private function invokeHasMediaRelationProvider(ResourceRelationServiceProxy $proxy): bool
    {
        $controller = new \taoItems_actions_ItemContent();
        $method = new ReflectionMethod($controller, 'hasMediaRelationProvider');
        $method->setAccessible(true);

        return $method->invoke($controller, $proxy);
    }
}
