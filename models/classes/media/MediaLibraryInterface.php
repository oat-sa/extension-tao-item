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
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */

declare(strict_types=1);

namespace oat\taoItems\model\media;

interface MediaLibraryInterface
{
    public const SERVICE_ID = 'taoItems/mediaLibrary';

    /**
     * Return the media-browser URI of an asset with the given file name and MIME type whose stored
     * content is byte-identical to the given content.
     *
     * @param string $fileName Bare file name without a path.
     * @param string $mimeType MIME type of the asset.
     * @param string $content Exact stored content to match.
     *
     * @return string|null The media-browser URI, or null when there is no such asset.
     */
    public function findAssetUriByContent(string $fileName, string $mimeType, string $content): ?string;

    /**
     * Rewrite the MIME type stored on the asset when it differs from the given MIME type.
     *
     * The asset may be addressed by either a raw resource URI or a media-browser URI.
     *
     * @param string $assetUri Raw resource URI or media-browser URI of the asset.
     * @param string $mimeType MIME type to store on the asset.
     */
    public function ensureMimeType(string $assetUri, string $mimeType): void;
}
