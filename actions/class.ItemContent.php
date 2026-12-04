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
 * Copyright (c) 2014-2026 (original work) Open Assessment Technologies SA;
 *
 */

use oat\generis\model\OntologyAwareTrait;
use oat\tao\helpers\FileUploadException;
use oat\tao\model\accessControl\Context;
use oat\tao\model\accessControl\data\PermissionException;
use oat\tao\model\accessControl\PermissionChecker;
use oat\tao\model\accessControl\PermissionCheckerInterface;
use oat\tao\model\http\HttpJsonResponseTrait;
use oat\tao\model\media\MediaAsset;
use oat\tao\model\media\MediaBrowser;
use oat\tao\model\media\ProcessedFileStreamAware;
use oat\tao\model\media\TaoMediaException;
use oat\tao\model\resources\ResourceAccessDeniedException;
use oat\tao\model\resources\relation\FindAllQuery;
use oat\tao\model\resources\relation\service\ResourceRelationServiceProxy;
use oat\taoItems\model\media\AssetFilesService;
use oat\taoItems\model\media\AssetSearchUnavailableException;
use oat\taoItems\model\media\ItemMediaResolver;
use oat\taoItems\model\media\LocalItemSource;
use Psr\Http\Message\StreamInterface;
use common_exception_BadRequest as BadRequestException;
use common_exception_MissingParameter as MissingParameterException;
use tao_models_classes_FileNotFoundException as FileNotFoundException;

/**
 * Items Content Controller provide access to the files of an item
 *
 * @author Joel Bout, <joel@taotesting.com>
 */
class taoItems_actions_ItemContent extends tao_actions_CommonModule
{
    use HttpJsonResponseTrait;
    use OntologyAwareTrait;

    private const RELATION_TYPE_MEDIA = 'media';

    /**
     * Browse a media folder, or search within its subtree when `query` and/or
     * `metadata` filters are present.
     *
     * Browse without `part`: legacy combined tree + file rows in `children`.
     * Browse `part=tree`: folder stubs only. Browse `part=list`: `{ items, total, page, pageSize }`.
     * Search response: `{ items, total, page, pageSize }`.
     *
     * Metadata filters: `metadata[{propertyUri}]={value}` (AND across properties).
     * Optional `currentAsset` resolves replacement context to `parentPath` +
     * selectable `currentAsset` row (or null when inaccessible / MIME-incompatible).
     *
     * @throws MissingParameterException|TaoMediaException
     */
    public function files(): void
    {
        $params = $this->getRequiredQueryParams('uri', 'lang', 'path');
        ['uri' => $uri, 'lang' => $lang, 'path' => $path] = $params;

        $this->assertOptionalScalarQueryParams(
            $params,
            'childrenOffset',
            'sortBy',
            'sortDir',
            'query',
            'page',
            'pageSize',
            'currentAsset',
            'part',
            'depth'
        );
        if (array_key_exists('metadata', $params) && $params['metadata'] !== null && !is_array($params['metadata'])) {
            throw new BadRequestException('Invalid query parameter "metadata"');
        }

        $filters = $this->buildFilters($params);

        try {
            $response = $this->getAssetFilesService()->listFiles(
                $this->resolveAsset($uri, $path, $lang),
                $uri,
                $lang,
                $params,
                $filters
            );
        } catch (\InvalidArgumentException $exception) {
            throw new BadRequestException($exception->getMessage());
        } catch (AssetSearchUnavailableException $exception) {
            $this->logWarning('Asset search unavailable: ' . $exception->getMessage());
            $this->setErrorJsonResponse(
                __('Asset search is temporarily unavailable. Please try again.'),
                0,
                [],
                503
            );
            return;
        }

        $this->setSuccessJsonResponse($response);
    }

    /**
     * Returns whenever or not a file exists at the indicated path
     * @throws MissingParameterException|TaoMediaException
     */
    public function fileExists(): void
    {
        try {
            $params = $this->getRequiredQueryParams('uri', 'lang', 'path');
            $asset = $this->resolveAsset($params['uri'], $params['path'], $params['lang']);

            $asset->getMediaSource()->getFileInfo($asset->getMediaIdentifier());
            $found = true;
        } catch (FileNotFoundException $exception) {
            $found = false;
        }

        $formatter = $this->getResponseFormatter()
            ->withJsonHeader()
            ->withBody(['exists' => $found]);
        $this->setResponse($formatter->format($this->getPsrResponse()));
    }

    /**
     * Upload a file to the item directory
     */
    public function upload(): void
    {
        $formatter = $this->getResponseFormatter()
            ->withJsonHeader();

        //as upload may be called multiple times, we remove the session lock as soon as possible
        try {
            session_write_close();

            $params = $this->getRequiredQueryParams('uri', 'lang', 'relPath', 'filters');
            ['filters' => $filters] = $params;
            $asset = $this->getMediaAsset('uploadAsset');

            $file = tao_helpers_Http::getUploadedFile('content');
            $fileTmpName = $file['tmp_name'] . '_' . $file['name'];

            if (!tao_helpers_File::copy($file['tmp_name'], $fileTmpName)) {
                throw new common_exception_Error('impossible to copy ' . $file['tmp_name'] . ' to ' . $fileTmpName);
            }

            $mime = tao_helpers_File::getMimeType($fileTmpName);
            if (is_string($filters)) {
                // the mime type is part of the $filters
                $filters = explode(',', $filters);
                if ((in_array($mime, $filters))) {
                    $fileData = $asset->getMediaSource()->add(
                        $fileTmpName,
                        $file['name'],
                        $asset->getMediaIdentifier()
                    );
                } else {
                    throw new FileUploadException(__('The file you tried to upload is not valid'));
                }
            } else {
                $valid = false;
                // OR the extension is part of the filter and it correspond to the mime type
                $fileExtension = tao_helpers_File::getFileExtention($fileTmpName);
                foreach ($filters as $filter) {
                    if (
                        $filter['mime'] === $mime &&
                        (!isset($filter['extension']) || $filter['extension'] === $fileExtension)
                    ) {
                        $valid = true;
                    }
                }
                if ($valid) {
                    $fileData = $asset->getMediaSource()->add(
                        $fileTmpName,
                        $file['name'],
                        $asset->getMediaIdentifier()
                    );
                } else {
                    throw new FileUploadException(__('The file you tried to upload is not valid'));
                }
            }

            $formatter->withBody($fileData);
        } catch (PermissionException | FileUploadException $e) {
            $formatter->withBody(['error' => $e->getMessage()]);
        } catch (common_Exception $e) {
            $this->logWarning($e->getMessage());
            $formatter->withBody(['error' => __('Unable to upload file')]);
        }

        $this->setResponse($formatter->format($this->getPsrResponse()));
    }

    /**
     * @throws MissingParameterException|FileNotFoundException|TaoMediaException
     */
    public function download(): void
    {
        $asset = $this->getMediaAsset('previewAsset');

        $mediaSource = $asset->getMediaSource();
        $stream = $this->getMediaSourceFileStream($mediaSource, $asset);

        $info = $mediaSource->getFileInfo($asset->getMediaIdentifier());
        $mime = $info['mime'] !== 'application/qti+xml' ? $info['mime'] : null;

        tao_helpers_Http::returnStream($stream, $mime, $this->getPsrRequest());
    }

    /**
     * Delete a file from the item directory
     *
     * @throws MissingParameterException|TaoMediaException
     */
    public function delete(): void
    {
        $asset = $this->getMediaAsset('deleteAsset');

        if ($this->isSharedMediaAsset($asset)) {
            $relations = [];
            $assetUri = $this->getMediaAssetUri($asset);

            try {
                $proxy = $this->getResourceRelationServiceProxy();
                if (!$this->hasMediaRelationProvider($proxy)) {
                    $this->logWarning(
                        'Unable to check relations of media asset "' . $assetUri
                        . '": no media relation provider is registered'
                    );
                    $this->rejectUnverifiableMediaUsage();

                    return;
                }

                $relations = $proxy
                    ->findRelations(new FindAllQuery($assetUri, null, self::RELATION_TYPE_MEDIA))
                    ->jsonSerialize();
            } catch (\Throwable $e) {
                $this->logWarning(
                    'Unable to check relations of media asset "' . $assetUri . '": ' . $e->getMessage()
                );
                $this->rejectUnverifiableMediaUsage();

                return;
            }

            if (count($relations) > 0) {
                $this->logWarning(
                    sprintf(
                        'Media asset "%s" is still used by %d item(s), deletion refused.',
                        $assetUri,
                        count($relations)
                    )
                );

                $formatter = $this->getResponseFormatter()
                    ->withJsonHeader()
                    ->withBody([
                        'deleted' => false,
                        'message' => __(
                            'This file is used in %d item(s) and cannot be deleted. Remove it from those items first.',
                            count($relations)
                        ),
                    ]);
                $this->setResponse($formatter->format($this->getPsrResponse()));

                return;
            }
        }

        $deleted = $asset->getMediaSource()->delete($asset->getMediaIdentifier());

        $formatter = $this->getResponseFormatter()
            ->withJsonHeader()
            ->withBody(['deleted' => $deleted]);
        $this->setResponse($formatter->format($this->getPsrResponse()));
    }

    private function getResourceRelationServiceProxy(): ResourceRelationServiceProxy
    {
        return $this->getServiceLocator()->get(ResourceRelationServiceProxy::SERVICE_ID);
    }

    private function hasMediaRelationProvider(ResourceRelationServiceProxy $proxy): bool
    {
        $services = (array)$proxy->getOption(ResourceRelationServiceProxy::OPTION_SERVICES, []);
        $mediaServices = $services[self::RELATION_TYPE_MEDIA] ?? null;

        return is_array($mediaServices) && $mediaServices !== [];
    }

    private function rejectUnverifiableMediaUsage(): void
    {
        $formatter = $this->getResponseFormatter()
            ->withJsonHeader()
            ->withBody([
                'deleted' => false,
                'message' => __(
                    'The file usage cannot be verified right now. Nothing was deleted, please try again.'
                ),
            ]);
        $this->setResponse($formatter->format($this->getPsrResponse()));
    }

    private function getMediaAssetUri(MediaAsset $asset): string
    {
        return tao_helpers_Uri::decode($asset->getMediaIdentifier());
    }

    private function isSharedMediaAsset(MediaAsset $asset): bool
    {
        return !$asset->getMediaSource() instanceof LocalItemSource;
    }

    private function getMediaAsset(string $action): ?MediaAsset
    {
        $isWrite = in_array($action, ['deleteAsset', 'uploadAsset'], true);
        $params = $this->getRequiredQueryParams('uri', 'lang');
        $queryParams = $this->getPsrRequest()->getQueryParams();
        $path = $queryParams['relPath'] ?? $queryParams['path'] ?? null;
        $asset = $this->resolveAsset($params['uri'], $path, $params['lang']);
        $resourceUri = $params['uri'];
        $hasAccess = true;

        // We do not want to validate access for item gallery
        if (!$asset->getMediaSource() instanceof LocalItemSource) {
            $resourceUri = tao_helpers_Uri::decode($asset->getMediaIdentifier());
            $context = new Context(
                [
                    Context::PARAM_CONTROLLER => taoItems_actions_ItemContent::class,
                    Context::PARAM_ACTION => $action,
                ]
            );
            $hasAccess = $isWrite ? $this->hasWriteAccessByContext($context) : $this->hasReadAccessByContext($context);
        }

        if (!$isWrite) {
            $hasAccess = $hasAccess && $this->getPermissionChecker()->hasReadAccess($resourceUri);
        }

        if ($isWrite) {
            $hasAccess = $hasAccess && $this->getPermissionChecker()->hasWriteAccess($resourceUri);
        }

        if (!$hasAccess) {
            throw new ResourceAccessDeniedException($resourceUri);
        }

        return $asset;
    }

    /**
     * @throws TaoMediaException
     */
    private function resolveAsset(string $url, string $path, string $lang): MediaAsset
    {
        $item = $this->getResource($url);
        $resolver = new ItemMediaResolver($item, $lang);

        return $resolver->resolve($path);
    }

    /**
     * Returns Query params if mandatory params not empty
     *
     * @throws MissingParameterException
     */
    private function getRequiredQueryParams(string ...$requiredKeys): array
    {
        $params = $this->getPsrRequest()->getQueryParams();
        foreach ($requiredKeys as $key) {
            if ($this->isMissingOrBlankQueryParam($params, $key, $key === 'filters')) {
                throw new MissingParameterException($key, __METHOD__);
            }
        }

        return $params;
    }

    private function isMissingOrBlankQueryParam(array $params, string $key, bool $allowStructuredFilters = false): bool
    {
        if (!array_key_exists($key, $params)) {
            return true;
        }

        $value = $params[$key];
        if ($value === null || $value === '') {
            return true;
        }

        if (!is_scalar($value)) {
            // upload() accepts structured MIME filter arrays; other params stay scalar-only.
            if ($allowStructuredFilters && is_array($value)) {
                return $value === [];
            }

            return true;
        }

        return is_string($value) && trim($value) === '';
    }

    /**
     * @throws BadRequestException
     */
    private function assertOptionalScalarQueryParams(array $params, string ...$keys): void
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $params)) {
                continue;
            }
            if ($params[$key] !== null && !is_scalar($params[$key])) {
                throw new BadRequestException(sprintf('Invalid query parameter "%s"', $key));
            }
        }
    }

    private function buildFilters(array $params): array
    {
        $filters = [];
        if (!isset($params['filters'])) {
            return $filters;
        }

        $filterParameter = $params['filters'];
        if (is_array($filterParameter)) {
            foreach ($filterParameter as $filter) {
                if (!is_array($filter) || !isset($filter['mime'])) {
                    continue;
                }
                $mime = trim((string)$filter['mime']);
                if ($mime === '') {
                    continue;
                }
                if (preg_match('/\/\*/', $mime)) {
                    $this->logWarning(
                        'Stars mime type are not yet supported, filter "' . $mime . '" will fail'
                    );
                }
                $filters[] = $mime;
            }

            return $filters;
        }

        if (!is_string($filterParameter)) {
            return $filters;
        }

        foreach (array_map('trim', explode(',', $filterParameter)) as $mime) {
            if ($mime === '') {
                continue;
            }
            if (preg_match('/\/\*/', $mime)) {
                $this->logWarning(
                    'Stars mime type are not yet supported, filter "' . $mime . '" will fail'
                );
            }
            $filters[] = $mime;
        }

        return $filters;
    }

    private function getAssetFilesService(): AssetFilesService
    {
        return $this->getPsrContainer()->get(AssetFilesService::class);
    }

    /**
     * @throws FileNotFoundException
     */
    private function getMediaSourceFileStream(MediaBrowser $mediaSource, MediaAsset $asset): StreamInterface
    {
        if ($mediaSource instanceof ProcessedFileStreamAware) {
            return $mediaSource->getProcessedFileStream($asset->getMediaIdentifier());
        }

        return $mediaSource->getFileStream($asset->getMediaIdentifier());
    }

    private function getPermissionChecker(): PermissionCheckerInterface
    {
        return $this->getServiceLocator()->get(PermissionChecker::class);
    }
}
