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
use oat\tao\model\media\MediaAsset;
use oat\tao\model\media\MediaBrowser;
use oat\taoItems\model\media\LocalItemSource;
use ReflectionMethod;
use tao_helpers_Uri;

class ItemContentMediaAssetUriTest extends TestCase
{
    public function testResourceUriIsDecodedFromTheAssetIdentifier(): void
    {
        $resourceUri = 'https://backoffice.ngs.test/ontologies/tao.rdf#i6b05a8fe';
        $asset = new MediaAsset($this->createMock(MediaBrowser::class), tao_helpers_Uri::encode($resourceUri));

        $this->assertSame($resourceUri, $this->invokeGetMediaAssetUri($asset));
    }

    public function testRelativePathIsKeptUnchanged(): void
    {
        $asset = new MediaAsset($this->createMock(MediaBrowser::class), 'images/picture.png');

        $this->assertSame('images/picture.png', $this->invokeGetMediaAssetUri($asset));
    }

    public function testLocalItemSourceAssetIsNotShared(): void
    {
        $asset = new MediaAsset($this->createMock(LocalItemSource::class), 'images/picture.png');

        $this->assertFalse($this->invokeIsSharedMediaAsset($asset));
    }

    public function testMediaLibraryAssetIsShared(): void
    {
        $asset = new MediaAsset($this->createMock(MediaBrowser::class), 'https://example.test#asset');

        $this->assertTrue($this->invokeIsSharedMediaAsset($asset));
    }

    private function invokeIsSharedMediaAsset(MediaAsset $asset): bool
    {
        $controller = new \taoItems_actions_ItemContent();
        $method = new ReflectionMethod($controller, 'isSharedMediaAsset');
        $method->setAccessible(true);

        return $method->invoke($controller, $asset);
    }

    private function invokeGetMediaAssetUri(MediaAsset $asset): string
    {
        $controller = new \taoItems_actions_ItemContent();
        $method = new ReflectionMethod($controller, 'getMediaAssetUri');
        $method->setAccessible(true);

        return $method->invoke($controller, $asset);
    }
}
