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

namespace oat\taoItems\test\unit\models\classes\media;

use oat\generis\test\TestCase;
use oat\tao\model\media\mediaSource\DirectorySearchQuery;
use PHPUnit\Framework\Assert;
use oat\tao\model\accessControl\AccessControlEnablerInterface;
use oat\tao\model\accessControl\ActionAccessControl;
use oat\tao\model\accessControl\PermissionCheckerInterface;
use oat\tao\model\media\MediaAsset;
use oat\tao\model\media\MediaBrowser;
use oat\taoItems\model\media\AssetIndexedSearchGatewayInterface;
use oat\taoItems\model\media\AssetListingReadAccessChecker;
use oat\taoItems\model\media\AssetSearchBuilder;
use oat\taoItems\model\media\AssetSearchQuery;
use oat\taoItems\model\media\AssetSearchUnavailableException;
use oat\taoItems\model\media\AssetUpdatedAtNormalizer;
use oat\taoItems\model\media\AssetUpdatedAtResolverInterface;
use oat\tao\model\search\ResultSet;
use oat\tao\model\search\Search;
use oat\taoItems\model\media\SharedMediaSearchSourceInterface;
use oat\tao\model\media\MediaManagement;

abstract class AccessControlMediaSource implements MediaBrowser, AccessControlEnablerInterface
{
}

/**
 * Test double for shared-media Generis fallback (no taoMediaManager types in taoItems tests).
 */
class SharedMediaSearchSourceDouble implements SharedMediaSearchSourceInterface, MediaManagement
{
    /** @var callable|null */
    public $resolveScopeClassUriHandler;

    /** @var array{rows: array<int, array{id: string, label: string}>, total: int} */
    public $searchScopedMediaInstancesResult = ['rows' => [], 'total' => 0];

    /** @var array<string, mixed> */
    public $getFileInfoResult = [];

    /** @var callable|null */
    public $getFileInfoHandler;

    public function resolveScopeClassUri(string $parentLink): string
    {
        if ($this->resolveScopeClassUriHandler !== null) {
            return ($this->resolveScopeClassUriHandler)($parentLink);
        }

        return 'http://www.tao.lu/Ontologies/TAOMedia.rdf#Media';
    }

    /** @var list<array{offset: int, limit: int, includeTotal: bool}> */
    public $searchScopedMediaInstancesCalls = [];

    /** @var callable|null */
    public $searchScopedMediaInstancesHandler;

    public function searchScopedMediaInstances(
        string $scopeClassUri,
        array $mimeFilters,
        int $offset,
        int $limit,
        string $sortBy,
        string $sortDir,
        bool $includeTotal = true
    ): array {
        $this->searchScopedMediaInstancesCalls[] = [
            'offset' => $offset,
            'limit' => $limit,
            'includeTotal' => $includeTotal,
            'mimeFilters' => $mimeFilters,
            'sortBy' => $sortBy,
            'sortDir' => $sortDir,
        ];

        if ($this->searchScopedMediaInstancesHandler !== null) {
            return ($this->searchScopedMediaInstancesHandler)(
                $scopeClassUri,
                $mimeFilters,
                $offset,
                $limit,
                $sortBy,
                $sortDir,
                $includeTotal
            );
        }

        return $this->searchScopedMediaInstancesResult;
    }

    public function getDirectories(DirectorySearchQuery $params): array
    {
        return [];
    }

    public function getDirectory($parentLink = '/', $acceptableMime = [], $depth = 1)
    {
        return [];
    }

    public function getFileInfo($link): array
    {
        if ($this->getFileInfoHandler !== null) {
            return ($this->getFileInfoHandler)($link);
        }

        return $this->getFileInfoResult;
    }

    public function download($link)
    {
        return '';
    }

    public function getFileStream($link)
    {
        throw new \RuntimeException('not implemented in test double');
    }

    public function getBaseName($link)
    {
        return '';
    }

    public function add($source, $fileName, $parent)
    {
        return [];
    }

    public function delete($link)
    {
        return true;
    }
}

class AssetSearchBuilderTest extends TestCase
{
    /** @var AssetSearchBuilder */
    private $subject;

    /** @var MediaBrowser */
    private $mediaSource;

    protected function setUp(): void
    {
        $this->subject = new AssetSearchBuilder(null, null, $this->createUpdatedAtResolverStub());
        $this->mediaSource = $this->createMock(MediaBrowser::class);
    }

    public function testIsIndexedGatewayAvailableReflectsGatewayPing(): void
    {
        $availableGateway = $this->createMock(AssetIndexedSearchGatewayInterface::class);
        $availableGateway->method('isAvailable')->willReturn(true);
        $subject = new AssetSearchBuilder($availableGateway, null, $this->createUpdatedAtResolverStub());
        $this->assertTrue($subject->isIndexedGatewayAvailable());

        $unavailableGateway = $this->createMock(AssetIndexedSearchGatewayInterface::class);
        $unavailableGateway->method('isAvailable')->willReturn(false);
        $subject = new AssetSearchBuilder($unavailableGateway, null, $this->createUpdatedAtResolverStub());
        $this->assertFalse($subject->isIndexedGatewayAvailable());

        $subject = new AssetSearchBuilder(null, null, $this->createUpdatedAtResolverStub());
        $this->assertFalse($subject->isIndexedGatewayAvailable());
    }

    public function testTextSearchWithoutGenerisWhenIndexedUnavailableThrows(): void
    {
        $mediaSource = new SharedMediaSearchSourceDouble();
        $mediaAsset = $this->createMock(MediaAsset::class);
        $mediaAsset->method('getMediaSource')->willReturn($mediaSource);
        $mediaAsset->method('getMediaIdentifier')->willReturn('/');

        $this->subject = new AssetSearchBuilder(null, null, $this->createUpdatedAtResolverStub(), null);

        $this->expectException(AssetSearchUnavailableException::class);
        $this->expectExceptionMessage('GenerisSearch');

        $this->subject->search(
            (new AssetSearchQuery($mediaAsset, 'item-uri', 'en-US'))
                ->setQuery('clip')
                ->setPage(1)
                ->setPageSize(10)
        );
    }

    public function testSharedMediaBrowseListingUsesScopedInstanceQueryWhenTextQueryEmpty(): void
    {
        $mediaSource = new SharedMediaSearchSourceDouble();
        $mediaSource->searchScopedMediaInstancesResult = ['rows' => [], 'total' => 42];

        $generisSearch = $this->createMock(Search::class);
        $generisSearch->expects($this->never())->method('query');

        $mediaAsset = $this->createMock(MediaAsset::class);
        $mediaAsset->method('getMediaSource')->willReturn($mediaSource);
        $mediaAsset->method('getMediaIdentifier')->willReturn('/');

        $this->subject = new AssetSearchBuilder(
            null,
            null,
            $this->createUpdatedAtResolverStub(),
            $generisSearch
        );

        $result = $this->subject->search(
            (new AssetSearchQuery($mediaAsset, 'item-uri', 'en-US'))
                ->setQuery('')
                ->setPage(1)
                ->setPageSize(15)
        );

        $this->assertSame(42, $result['total']);
        $this->assertSame([], $result['items']);
        $this->assertTrue($result['includesSubfolders']);
        $this->assertCount(2, $mediaSource->searchScopedMediaInstancesCalls);
        $this->assertSame(0, $mediaSource->searchScopedMediaInstancesCalls[0]['offset']);
        $this->assertSame(1, $mediaSource->searchScopedMediaInstancesCalls[0]['limit']);
        $this->assertTrue($mediaSource->searchScopedMediaInstancesCalls[0]['includeTotal']);
        $this->assertSame(0, $mediaSource->searchScopedMediaInstancesCalls[1]['offset']);
        $this->assertSame(15, $mediaSource->searchScopedMediaInstancesCalls[1]['limit']);
    }

    public function testSharedMediaBrowseClampsPageBeforeFetch(): void
    {
        $allRows = [];
        for ($i = 0; $i < 12; $i++) {
            $allRows[] = ['id' => 'http://example/media/item-' . $i, 'label' => 'item-' . $i];
        }

        $mediaSource = new SharedMediaSearchSourceDouble();
        $mediaSource->searchScopedMediaInstancesHandler = static function (
            string $scopeClassUri,
            array $mimeFilters,
            int $offset,
            int $limit,
            string $sortBy,
            string $sortDir,
            bool $includeTotal
        ) use ($allRows): array {
            return [
                'rows' => array_slice($allRows, $offset, $limit),
                'total' => $includeTotal ? count($allRows) : 0,
            ];
        };
        $mediaSource->getFileInfoHandler = static function (string $link): array {
            return [
                'name' => basename($link),
                'label' => basename($link),
                'uri' => $link,
                'mime' => 'application/qti+xml',
            ];
        };

        $mediaAsset = $this->createMock(MediaAsset::class);
        $mediaAsset->method('getMediaSource')->willReturn($mediaSource);
        $mediaAsset->method('getMediaIdentifier')->willReturn('/');

        $this->subject = new AssetSearchBuilder(null, null, $this->createUpdatedAtResolverStub());

        $result = $this->subject->search(
            (new AssetSearchQuery($mediaAsset, 'item-uri', 'en-US', ['application/qti+xml']))
                ->setQuery('')
                ->setSortBy(AssetSearchQuery::SORT_LABEL)
                ->setPage(99)
                ->setPageSize(5)
        );

        $this->assertSame(12, $result['total']);
        $this->assertSame(3, $result['page']);
        $this->assertCount(2, $result['items']);
        $this->assertSame('item-10', $result['items'][0]['name']);
    }

    public function testSharedMediaBrowseListingUsesSqlPaginationForLaterPages(): void
    {
        $mediaSource = new SharedMediaSearchSourceDouble();
        $mediaSource->searchScopedMediaInstancesHandler = static function (
            string $scopeClassUri,
            array $mimeFilters,
            int $offset,
            int $limit,
            string $sortBy,
            string $sortDir,
            bool $includeTotal
        ): array {
            if ($offset === 15) {
                $rows = [
                    ['id' => 'http://example/media/item-16', 'label' => 'stimulus-16'],
                ];
            } else {
                $rows = [];
            }

            return [
                'rows' => array_slice($rows, 0, $limit),
                'total' => $includeTotal ? 30 : 0,
            ];
        };
        $mediaSource->getFileInfoHandler = static function (string $link): array {
            return [
                'name' => basename($link),
                'label' => basename($link),
                'uri' => $link,
                'mime' => 'application/qti+xml',
            ];
        };

        $mediaAsset = $this->createMock(MediaAsset::class);
        $mediaAsset->method('getMediaSource')->willReturn($mediaSource);
        $mediaAsset->method('getMediaIdentifier')->willReturn('/');

        $this->subject = new AssetSearchBuilder(null, null, $this->createUpdatedAtResolverStub());

        $result = $this->subject->search(
            (new AssetSearchQuery($mediaAsset, 'item-uri', 'en-US', ['application/qti+xml']))
                ->setQuery('')
                ->setSortBy(AssetSearchQuery::SORT_LABEL)
                ->setPage(2)
                ->setPageSize(15)
        );

        $this->assertSame(30, $result['total']);
        $this->assertCount(1, $result['items']);
        $this->assertSame('item-16', $result['items'][0]['name']);
        $this->assertCount(2, $mediaSource->searchScopedMediaInstancesCalls);
        $this->assertSame(15, $mediaSource->searchScopedMediaInstancesCalls[1]['offset']);
        $this->assertSame(15, $mediaSource->searchScopedMediaInstancesCalls[1]['limit']);
    }

    public function testSharedMediaBrowseWithListingAclUsesSqlPageNotFullScan(): void
    {
        $permissionChecker = $this->createMock(PermissionCheckerInterface::class);
        $permissionChecker->method('hasReadAccess')->willReturn(true);
        $actionAccessControl = $this->createMock(ActionAccessControl::class);
        $actionAccessControl->method('contextHasReadAccess')->willReturn(true);

        $allRows = [];
        for ($i = 0; $i < 25; $i++) {
            $allRows[] = ['id' => 'http://example/media/item-' . $i, 'label' => 'item-' . $i];
        }

        $mediaSource = new SharedMediaSearchSourceDouble();
        $mediaSource->searchScopedMediaInstancesHandler = static function (
            string $scopeClassUri,
            array $mimeFilters,
            int $offset,
            int $limit,
            string $sortBy,
            string $sortDir,
            bool $includeTotal
        ) use ($allRows): array {
            return [
                'rows' => array_slice($allRows, $offset, $limit),
                'total' => $includeTotal ? count($allRows) : 0,
            ];
        };
        $mediaSource->getFileInfoHandler = static function (string $link): array {
            return [
                'name' => basename($link),
                'label' => basename($link),
                'uri' => $link,
                'mime' => 'application/qti+xml',
            ];
        };

        $mediaAsset = $this->createMock(MediaAsset::class);
        $mediaAsset->method('getMediaSource')->willReturn($mediaSource);
        $mediaAsset->method('getMediaIdentifier')->willReturn('/');

        $this->subject = new AssetSearchBuilder(
            null,
            new AssetListingReadAccessChecker($permissionChecker, $actionAccessControl),
            $this->createUpdatedAtResolverStub()
        );

        $result = $this->subject->search(
            (new AssetSearchQuery($mediaAsset, 'item-uri', 'en-US', ['application/qti+xml']))
                ->setQuery('')
                ->setPage(2)
                ->setPageSize(11)
        );

        $this->assertSame(25, $result['total']);
        $this->assertCount(11, $result['items']);
        $this->assertSame('item-11', $result['items'][0]['name']);
        $this->assertGreaterThanOrEqual(1, count($mediaSource->searchScopedMediaInstancesCalls));
        $this->assertSame(0, $mediaSource->searchScopedMediaInstancesCalls[0]['offset']);
        $this->assertLessThanOrEqual(2, count($mediaSource->searchScopedMediaInstancesCalls));
    }

    public function testSharedMediaBrowseAclSkipTraversalIsNotCappedByPageFillRounds(): void
    {
        $aclChecks = [];
        $permissionChecker = $this->createMock(PermissionCheckerInterface::class);
        $permissionChecker->method('hasReadAccess')->willReturnCallback(
            static function (string $uri) use (&$aclChecks): bool {
                $aclChecks[$uri] = ($aclChecks[$uri] ?? 0) + 1;

                return true;
            }
        );
        $actionAccessControl = $this->createMock(ActionAccessControl::class);
        $actionAccessControl->method('contextHasReadAccess')->willReturn(true);

        $allRows = [];
        for ($i = 0; $i < 200; $i++) {
            $allRows[] = ['id' => 'http://example/media/item-' . $i, 'label' => 'item-' . $i];
        }

        $mediaSource = new SharedMediaSearchSourceDouble();
        $mediaSource->searchScopedMediaInstancesHandler = static function (
            string $scopeClassUri,
            array $mimeFilters,
            int $offset,
            int $limit,
            string $sortBy,
            string $sortDir,
            bool $includeTotal
        ) use ($allRows): array {
            $batchLimit = min($limit, 5);

            return [
                'rows' => array_slice($allRows, $offset, $batchLimit),
                'total' => $includeTotal ? count($allRows) : 0,
            ];
        };
        $mediaSource->getFileInfoHandler = static function (string $link): array {
            return [
                'name' => basename($link),
                'label' => basename($link),
                'uri' => $link,
                'mime' => 'application/qti+xml',
            ];
        };

        $mediaAsset = $this->createMock(MediaAsset::class);
        $mediaAsset->method('getMediaSource')->willReturn($mediaSource);
        $mediaAsset->method('getMediaIdentifier')->willReturn('/');

        $builder = new AssetSearchBuilder(
            null,
            new AssetListingReadAccessChecker($permissionChecker, $actionAccessControl),
            $this->createUpdatedAtResolverStub()
        );

        $result = $builder->search(
            (new AssetSearchQuery($mediaAsset, 'item-uri', 'en-US', ['application/qti+xml']))
                ->setQuery('')
                ->setPage(15)
                ->setPageSize(5)
        );

        $this->assertCount(5, $result['items']);
        $this->assertSame('item-70', $result['items'][0]['name']);
        $this->assertSame(200, $result['total']);
        $this->assertCount(200, $aclChecks);
        $this->assertSame([1], array_values(array_unique($aclChecks)));
        $this->assertGreaterThan(10, count($mediaSource->searchScopedMediaInstancesCalls));
        $this->assertFalse($result['truncated']);
    }

    public function testSharedMediaBrowseAclCanReachPageBeyondPageFillScanCap(): void
    {
        $permissionChecker = $this->createMock(PermissionCheckerInterface::class);
        $permissionChecker->method('hasReadAccess')->willReturn(true);
        $actionAccessControl = $this->createMock(ActionAccessControl::class);
        $actionAccessControl->method('contextHasReadAccess')->willReturn(true);

        $allRows = [];
        for ($i = 0; $i < 2100; $i++) {
            $allRows[] = ['id' => 'http://example/media/item-' . $i, 'label' => 'item-' . $i];
        }

        $mediaSource = new SharedMediaSearchSourceDouble();
        $mediaSource->searchScopedMediaInstancesHandler = static function (
            string $scopeClassUri,
            array $mimeFilters,
            int $offset,
            int $limit,
            string $sortBy,
            string $sortDir,
            bool $includeTotal
        ) use ($allRows): array {
            return [
                'rows' => array_slice($allRows, $offset, $limit),
                'total' => $includeTotal ? count($allRows) : 0,
            ];
        };
        $mediaSource->getFileInfoHandler = static function (string $link): array {
            return [
                'name' => basename($link),
                'label' => basename($link),
                'uri' => $link,
                'mime' => 'application/qti+xml',
            ];
        };

        $mediaAsset = $this->createMock(MediaAsset::class);
        $mediaAsset->method('getMediaSource')->willReturn($mediaSource);
        $mediaAsset->method('getMediaIdentifier')->willReturn('/');

        $builder = new AssetSearchBuilder(
            null,
            new AssetListingReadAccessChecker($permissionChecker, $actionAccessControl),
            $this->createUpdatedAtResolverStub()
        );

        $result = $builder->search(
            (new AssetSearchQuery($mediaAsset, 'item-uri', 'en-US', ['application/qti+xml']))
                ->setQuery('')
                ->setPage(201)
                ->setPageSize(10)
        );

        $this->assertCount(10, $result['items']);
        $this->assertSame('item-2000', $result['items'][0]['name']);
        $this->assertSame('item-2009', $result['items'][9]['name']);
        $this->assertSame(2100, $result['total']);
        $this->assertFalse($result['truncated']);
    }

    public function testSharedMediaBrowseAclPagesDoNotOverlapReadableRows(): void
    {
        $hydratedRows = 0;
        $permissionChecker = $this->createMock(PermissionCheckerInterface::class);
        $permissionChecker->method('hasReadAccess')->willReturnCallback(
            static function (string $uri): bool {
                return str_ends_with($uri, '-denied') === false;
            }
        );
        $actionAccessControl = $this->createMock(ActionAccessControl::class);
        $actionAccessControl->method('contextHasReadAccess')->willReturn(true);

        $allRows = [];
        for ($i = 0; $i < 30; $i++) {
            $denied = $i === 5 || $i === 16;
            $allRows[] = [
                'id' => 'http://example/media/item-' . $i . ($denied ? '-denied' : ''),
                'label' => 'item-' . $i,
            ];
        }

        $mediaSource = new SharedMediaSearchSourceDouble();
        $mediaSource->searchScopedMediaInstancesHandler = static function (
            string $scopeClassUri,
            array $mimeFilters,
            int $offset,
            int $limit,
            string $sortBy,
            string $sortDir,
            bool $includeTotal
        ) use ($allRows): array {
            return [
                'rows' => array_slice($allRows, $offset, $limit),
                'total' => $includeTotal ? count($allRows) : 0,
            ];
        };
        $mediaSource->getFileInfoHandler = static function (string $link) use (&$hydratedRows): array {
            $hydratedRows++;

            return [
                'name' => basename($link),
                'label' => basename($link),
                'uri' => $link,
                'mime' => 'application/qti+xml',
            ];
        };

        $mediaAsset = $this->createMock(MediaAsset::class);
        $mediaAsset->method('getMediaSource')->willReturn($mediaSource);
        $mediaAsset->method('getMediaIdentifier')->willReturn('/');

        $builder = new AssetSearchBuilder(
            null,
            new AssetListingReadAccessChecker($permissionChecker, $actionAccessControl),
            $this->createUpdatedAtResolverStub()
        );

        $baseQuery = (new AssetSearchQuery($mediaAsset, 'item-uri', 'en-US', ['application/qti+xml']))
            ->setQuery('')
            ->setPageSize(5);

        $pageOne = $builder->search((clone $baseQuery)->setPage(1));
        $pageTwo = $builder->search((clone $baseQuery)->setPage(2));

        $pageOneUris = array_column($pageOne['items'], 'uri');
        $pageTwoUris = array_column($pageTwo['items'], 'uri');

        $this->assertCount(5, $pageOneUris);
        $this->assertCount(5, $pageTwoUris);
        $this->assertSame([], array_values(array_intersect($pageOneUris, $pageTwoUris)));
        $this->assertSame('http://example/media/item-6', $pageTwoUris[0]);
        $this->assertSame(28, $pageOne['total']);
        $this->assertSame(28, $pageTwo['total']);
        $this->assertSame(56, $hydratedRows);
    }

    public function testSharedMediaBrowseListingPassesParentLinkToScopeResolver(): void
    {
        $parentLink = 'taomedia://mediamanager/http%3A%2F%2Fexample.test%23Folder';

        $mediaSource = new SharedMediaSearchSourceDouble();
        $mediaSource->resolveScopeClassUriHandler = static function (string $link) use ($parentLink): string {
            Assert::assertSame($parentLink, $link);

            return 'http://example.test#Folder';
        };

        $mediaAsset = $this->createMock(MediaAsset::class);
        $mediaAsset->method('getMediaSource')->willReturn($mediaSource);
        $mediaAsset->method('getMediaIdentifier')->willReturn($parentLink);

        $this->subject = new AssetSearchBuilder(null, null, $this->createUpdatedAtResolverStub());

        $this->subject->search(
            (new AssetSearchQuery($mediaAsset, 'item-uri', 'en-US'))
                ->setQuery('')
                ->setPage(1)
                ->setPageSize(11)
        );
    }

    public function testSharedMediaFallbackUsesGenerisLabelSearch(): void
    {
        $generisSearch = $this->createMock(Search::class);
        $generisSearch
            ->expects($this->once())
            ->method('query')
            ->with('color', 'http://www.tao.lu/Ontologies/TAOMedia.rdf#Media', 0, 200)
            ->willReturn(new ResultSet(
                [
                    ['id' => 'http://example/media/instance-1', 'label' => 'colorbars.mp4'],
                ],
                1
            ));

        $mediaSource = new SharedMediaSearchSourceDouble();
        $mediaSource->resolveScopeClassUriHandler = static function (string $link): string {
            Assert::assertSame(
                'taomedia://mediamanager/http%3A%2F%2Fwww.tao.lu%2FOntologies%2FTAOMedia.rdf%23Media',
                $link
            );

            return 'http://www.tao.lu/Ontologies/TAOMedia.rdf#Media';
        };
        $mediaSource->getFileInfoResult = [
            'name' => 'colorbars.mp4',
            'label' => 'colorbars.mp4',
            'uri' => 'taomedia://mediamanager/instance-1',
            'mime' => 'video/mp4',
        ];

        $mediaAsset = $this->createMock(MediaAsset::class);
        $mediaAsset->method('getMediaSource')->willReturn($mediaSource);
        $mediaAsset->method('getMediaIdentifier')->willReturn(
            'taomedia://mediamanager/http%3A%2F%2Fwww.tao.lu%2FOntologies%2FTAOMedia.rdf%23Media'
        );

        $this->subject = new AssetSearchBuilder(
            null,
            null,
            $this->createUpdatedAtResolverStub(),
            $generisSearch
        );

        $query = (new AssetSearchQuery($mediaAsset, 'item-uri', 'en-US'))
            ->setQuery('color')
            ->setPage(1)
            ->setPageSize(10);

        $result = $this->subject->search($query);

        $this->assertSame(1, $result['total']);
        $this->assertTrue($result['includesSubfolders']);
        $this->assertSame('colorbars.mp4', $result['items'][0]['name']);
    }

    public function testSharedMediaGenerisFallbackOmitsRowsWhenHydrationFails(): void
    {
        $generisSearch = $this->createMock(Search::class);
        $generisSearch
            ->expects($this->once())
            ->method('query')
            ->willReturn(new ResultSet(
                [
                    ['label' => 'missing-id'],
                    ['id' => 'http://example/media/wrong-mime', 'label' => 'wrong.mp4'],
                    ['id' => 'http://example/media/not-found', 'label' => 'ghost.mp4'],
                    ['id' => 'http://example/media/ok', 'label' => 'ok.mp4'],
                ],
                3
            ));

        $mediaSource = new SharedMediaSearchSourceDouble();
        $mediaSource->getFileInfoHandler = static function (string $link): array {
            if ($link === 'http://example/media/not-found') {
                throw new \tao_models_classes_FileNotFoundException('missing');
            }
            if ($link === 'http://example/media/wrong-mime') {
                return [
                    'name' => 'wrong.mp4',
                    'label' => 'wrong.mp4',
                    'uri' => $link,
                    'mime' => 'image/png',
                ];
            }

            return [
                'name' => 'ok.mp4',
                'label' => 'ok.mp4',
                'uri' => $link,
                'mime' => 'video/mp4',
            ];
        };

        $mediaAsset = $this->createMock(MediaAsset::class);
        $mediaAsset->method('getMediaSource')->willReturn($mediaSource);
        $mediaAsset->method('getMediaIdentifier')->willReturn('/');

        $this->subject = new AssetSearchBuilder(
            null,
            null,
            $this->createUpdatedAtResolverStub(),
            $generisSearch
        );

        $result = $this->subject->search(
            (new AssetSearchQuery($mediaAsset, 'item-uri', 'en-US', ['video/mp4']))
                ->setQuery('clip')
                ->setPage(1)
                ->setPageSize(10)
        );

        $this->assertSame(1, $result['total']);
        $this->assertCount(1, $result['items']);
        $this->assertSame('ok.mp4', $result['items'][0]['name']);
    }

    public function testSearchFiltersSortsAndPaginatesResults(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => 'taomedia://mediamanager/Media',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'video-example.mp4',
                    'uri' => 'taomedia://mediamanager/video-example',
                    'mime' => 'video/mp4',
                ],
                [
                    'name' => 'colorbars.mp4',
                    'uri' => 'taomedia://mediamanager/colorbars',
                    'mime' => 'video/mp4',
                ],
                [
                    'path' => 'taomedia://mediamanager/Folder',
                    'label' => 'Folder',
                    'children' => [
                        [
                            'name' => 'color-grade.png',
                            'uri' => 'taomedia://mediamanager/color-grade',
                            'mime' => 'image/png',
                        ],
                    ],
                ],
                [
                    'name' => 'beep.mp3',
                    'uri' => 'taomedia://mediamanager/beep',
                    'mime' => 'audio/mpeg',
                ],
            ],
        ]);

        $result = $this->subject->search($this->createSearchQuery('color', 1, 10));

        $this->assertSame(2, $result['total']);
        $this->assertSame(1, $result['page']);
        $this->assertSame(10, $result['pageSize']);
        $this->assertCount(2, $result['items']);
        $this->assertSame('color-grade.png', $result['items'][0]['name']);
        $this->assertSame('Assets/Folder', $result['items'][0]['location']);
        $this->assertSame('colorbars.mp4', $result['items'][1]['name']);
    }

    public function testSearchUsesTrailingTokenPrefixMatching(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'mycolor.mp4',
                    'uri' => 'asset://mycolor',
                    'mime' => 'video/mp4',
                ],
                [
                    'name' => 'colorbars.mp4',
                    'uri' => 'asset://colorbars',
                    'mime' => 'video/mp4',
                ],
            ],
        ]);

        $result = $this->subject->search($this->createSearchQuery('color', 1, 10));

        $this->assertSame(1, $result['total']);
        $this->assertSame('colorbars.mp4', $result['items'][0]['name']);
    }

    public function testSearchPaginatesStableSortedResults(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'color-b.mp4',
                    'uri' => 'asset://b',
                    'mime' => 'video/mp4',
                ],
                [
                    'name' => 'color-a.mp4',
                    'uri' => 'asset://a',
                    'mime' => 'video/mp4',
                ],
                [
                    'name' => 'color-c.mp4',
                    'uri' => 'asset://c',
                    'mime' => 'video/mp4',
                ],
            ],
        ]);

        $result = $this->subject->search($this->createSearchQuery('color', 2, 1));

        $this->assertSame(3, $result['total']);
        $this->assertSame(2, $result['page']);
        $this->assertSame(1, $result['pageSize']);
        $this->assertCount(1, $result['items']);
        $this->assertSame('color-b.mp4', $result['items'][0]['name']);
    }

    public function testSearchMatchesNonAsciiAssetNames(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'colorbars.mp4',
                    'uri' => 'asset://colorbars',
                    'mime' => 'video/mp4',
                ],
                [
                    'name' => 'цвет-bars.mp4',
                    'uri' => 'asset://cyrillic',
                    'mime' => 'video/mp4',
                ],
            ],
        ]);

        $result = $this->subject->search($this->createSearchQuery('цвет', 1, 10));

        $this->assertSame(1, $result['total']);
        $this->assertSame('цвет-bars.mp4', $result['items'][0]['name']);
    }

    public function testSearchTraversesAssetsNestedDeeperThanThirtyTwoLevels(): void
    {
        $this->mediaSource
            ->expects($this->once())
            ->method('getDirectories')
            ->willReturnCallback(function (AssetSearchQuery $query): array {
                $this->assertGreaterThan(32, $query->getDepth());

                return $this->createDeepTree(40);
            });

        $result = $this->subject->search($this->createSearchQuery('deep-asset', 1, 10));

        $this->assertSame(1, $result['total']);
        $this->assertSame('deep-asset.png', $result['items'][0]['name']);
        $this->assertStringContainsString('Level 40', $result['items'][0]['location']);
    }

    public function testSearchUsesStableTieBreakersForNonLabelSorts(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'beta.png',
                    'label' => 'Beta',
                    'uri' => 'asset://2',
                    'mime' => 'image/png',
                    'location' => 'Shared',
                    'updatedAt' => '2026-08-01T10:00:00Z',
                ],
                [
                    'name' => 'alpha.png',
                    'label' => 'Alpha',
                    'uri' => 'asset://1',
                    'mime' => 'image/png',
                    'location' => 'Shared',
                    'updatedAt' => '2026-08-01T10:00:00Z',
                ],
                [
                    'name' => 'alpha-copy.png',
                    'label' => 'Alpha',
                    'uri' => 'asset://3',
                    'mime' => 'image/png',
                    'location' => 'Shared',
                    'updatedAt' => '2026-08-01T10:00:00Z',
                ],
            ],
        ]);

        $result = $this->subject->search(
            $this->createSearchQuery('', 1, 10)
                ->setSortBy(AssetSearchQuery::SORT_LOCATION)
        );

        $this->assertSame(
            ['asset://1', 'asset://3', 'asset://2'],
            array_column($result['items'], 'uri')
        );
    }

    public function testSearchReturnsEmptyForDelimiterOnlyQuery(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'colorbars.mp4',
                    'uri' => 'asset://colorbars',
                    'mime' => 'video/mp4',
                ],
            ],
        ]);

        foreach (['---', '!!!', '...', '- - -'] as $delimiterOnlyQuery) {
            $result = $this->subject->search($this->createSearchQuery($delimiterOnlyQuery, 1, 10));

            $this->assertSame(0, $result['total'], 'Expected empty total for query: ' . $delimiterOnlyQuery);
            $this->assertSame([], $result['items'], 'Expected empty items for query: ' . $delimiterOnlyQuery);
            $this->assertSame(1, $result['page']);
            $this->assertSame(10, $result['pageSize']);
        }
    }

    public function testSearchWithoutTextQueryReturnsAllFlattenedAssets(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'root.png',
                    'uri' => 'asset://root',
                    'mime' => 'image/png',
                ],
                [
                    'name' => 'other.mp4',
                    'uri' => 'asset://other',
                    'mime' => 'video/mp4',
                ],
            ],
        ]);

        foreach (['', '   ', "\t\n"] as $emptyQuery) {
            $result = $this->subject->search($this->createSearchQuery($emptyQuery, 1, 10));

            $this->assertSame(
                2,
                $result['total'],
                'Expected no text filter for query: ' . var_export($emptyQuery, true)
            );
            $this->assertCount(2, $result['items']);
        }
    }

    public function testSearchRequiresAllQueryTokensToMatch(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'color-grade.png',
                    'uri' => 'asset://color-grade',
                    'mime' => 'image/png',
                ],
                [
                    'name' => 'colorbars.mp4',
                    'uri' => 'asset://colorbars',
                    'mime' => 'video/mp4',
                ],
                [
                    'name' => 'grade-only.png',
                    'uri' => 'asset://grade-only',
                    'mime' => 'image/png',
                ],
            ],
        ]);

        $result = $this->subject->search($this->createSearchQuery('color grade', 1, 10));

        $this->assertSame(1, $result['total']);
        $this->assertSame('color-grade.png', $result['items'][0]['name']);
    }

    public function testSearchSortsUnicodeLabelsCaseInsensitively(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'zeta.png',
                    'label' => 'Zeta',
                    'uri' => 'asset://zeta',
                    'mime' => 'image/png',
                ],
                [
                    'name' => 'eclair-upper.png',
                    'label' => 'Éclair',
                    'uri' => 'asset://eclair-upper',
                    'mime' => 'image/png',
                ],
                [
                    'name' => 'alpha.png',
                    'label' => 'Alpha',
                    'uri' => 'asset://alpha',
                    'mime' => 'image/png',
                ],
                [
                    'name' => 'eclair-lower.png',
                    'label' => 'éclair',
                    'uri' => 'asset://eclair-lower',
                    'mime' => 'image/png',
                ],
            ],
        ]);

        $result = $this->subject->search($this->createSearchQuery('', 1, 10));

        $this->assertSame(4, $result['total']);
        // mb_strtolower folds É/é to the same key; equal keys then tie-break on uri.
        // Byte-order string compare places ASCII labels before accented ones.
        $this->assertSame(
            ['asset://alpha', 'asset://zeta', 'asset://eclair-lower', 'asset://eclair-upper'],
            array_column($result['items'], 'uri')
        );
    }

    public function testSearchMatchesUnicodeQueryCaseInsensitively(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'eclair.png',
                    'label' => 'Éclair',
                    'uri' => 'asset://eclair',
                    'mime' => 'image/png',
                ],
                [
                    'name' => 'other.png',
                    'label' => 'Other',
                    'uri' => 'asset://other',
                    'mime' => 'image/png',
                ],
            ],
        ]);

        $result = $this->subject->search($this->createSearchQuery('ÉCLAIR', 1, 10));

        $this->assertSame(1, $result['total']);
        $this->assertSame('asset://eclair', $result['items'][0]['uri']);
    }

    public function testSearchReturnsEmptyForNonMatchingQuery(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'colorbars.mp4',
                    'uri' => 'asset://colorbars',
                    'mime' => 'video/mp4',
                ],
            ],
        ]);

        $result = $this->subject->search($this->createSearchQuery('zzzznonexistent', 1, 10));

        $this->assertSame(0, $result['total']);
        $this->assertSame([], $result['items']);
    }

    public function testSearchPaginatesWithoutDuplicatesOrSkips(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'asset-a.png',
                    'uri' => 'asset://a',
                    'mime' => 'image/png',
                ],
                [
                    'name' => 'asset-b.png',
                    'uri' => 'asset://b',
                    'mime' => 'image/png',
                ],
                [
                    'name' => 'asset-c.png',
                    'uri' => 'asset://c',
                    'mime' => 'image/png',
                ],
            ],
        ]);

        $pageOne = $this->subject->search($this->createSearchQuery('asset', 1, 2));
        $pageTwo = $this->subject->search($this->createSearchQuery('asset', 2, 2));

        $this->assertSame(3, $pageOne['total']);
        $this->assertSame(3, $pageTwo['total']);
        $this->assertCount(2, $pageOne['items']);
        $this->assertCount(1, $pageTwo['items']);

        $uris = array_merge(
            array_column($pageOne['items'], 'uri'),
            array_column($pageTwo['items'], 'uri')
        );
        $this->assertSame(['asset://a', 'asset://b', 'asset://c'], $uris);
    }

    public function testSearchClampsPageSizeToMax(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [],
        ]);

        $result = $this->subject->search($this->createSearchQuery('anything', 1, 99999));

        $this->assertSame(100, $result['pageSize']);
    }

    public function testSearchSortsNullLocationsLast(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'with-location.png',
                    'label' => 'With location',
                    'uri' => 'asset://with-location',
                    'mime' => 'image/png',
                    'location' => 'Folder/A',
                ],
                [
                    'name' => 'no-location.png',
                    'label' => 'No location',
                    'uri' => 'asset://no-location',
                    'mime' => 'image/png',
                    'location' => '',
                ],
            ],
        ]);

        $result = $this->subject->search(
            $this->createSearchQuery('', 1, 10)
                ->setSortBy(AssetSearchQuery::SORT_LOCATION)
        );

        $this->assertSame('asset://with-location', $result['items'][0]['uri']);
        $this->assertSame('asset://no-location', $result['items'][1]['uri']);
    }

    public function testSearchSortsFallbackUpdatedAtAsOldestWhenAscending(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'dated.png',
                    'label' => 'Dated',
                    'uri' => 'asset://dated',
                    'mime' => 'image/png',
                    'updatedAt' => '2026-08-02T10:00:00Z',
                ],
                [
                    'name' => 'undated.png',
                    'label' => 'Undated',
                    'uri' => 'asset://undated',
                    'mime' => 'image/png',
                ],
            ],
        ]);

        $result = $this->subject->search(
            $this->createSearchQuery('', 1, 10)
                ->setSortBy(AssetSearchQuery::SORT_UPDATED_AT)
                ->setSortDir('asc')
        );

        $this->assertSame('1970-01-01T00:00:00Z', $result['items'][0]['updatedAt']);
        $this->assertSame('asset://undated', $result['items'][0]['uri']);
        $this->assertSame('asset://dated', $result['items'][1]['uri']);
    }

    public function testSearchSortsNullLocationLastWhenDescending(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'with-location.png',
                    'label' => 'With location',
                    'uri' => 'asset://with-location',
                    'mime' => 'image/png',
                    'location' => 'Folder/B',
                ],
                [
                    'name' => 'no-location.png',
                    'label' => 'No location',
                    'uri' => 'asset://no-location',
                    'mime' => 'image/png',
                    'location' => '',
                ],
                [
                    'name' => 'other-location.png',
                    'label' => 'Other location',
                    'uri' => 'asset://other-location',
                    'mime' => 'image/png',
                    'location' => 'Folder/A',
                ],
            ],
        ]);

        $result = $this->subject->search(
            $this->createSearchQuery('', 1, 10)
                ->setSortBy(AssetSearchQuery::SORT_LOCATION)
                ->setSortDir('desc')
        );

        $this->assertSame('asset://with-location', $result['items'][0]['uri']);
        $this->assertSame('asset://other-location', $result['items'][1]['uri']);
        $this->assertSame('asset://no-location', $result['items'][2]['uri']);
    }

    public function testSearchSortsNullUpdatedAtLastWhenDescending(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'latest.png',
                    'label' => 'Latest',
                    'uri' => 'asset://latest',
                    'mime' => 'image/png',
                    'updatedAt' => '2026-08-03T10:00:00Z',
                ],
                [
                    'name' => 'undated.png',
                    'label' => 'Undated',
                    'uri' => 'asset://undated',
                    'mime' => 'image/png',
                ],
                [
                    'name' => 'older.png',
                    'label' => 'Older',
                    'uri' => 'asset://older',
                    'mime' => 'image/png',
                    'updatedAt' => '2026-08-01T10:00:00Z',
                ],
            ],
        ]);

        $result = $this->subject->search(
            $this->createSearchQuery('', 1, 10)
                ->setSortBy(AssetSearchQuery::SORT_UPDATED_AT)
                ->setSortDir('desc')
        );

        $this->assertSame('asset://latest', $result['items'][0]['uri']);
        $this->assertSame('asset://older', $result['items'][1]['uri']);
        $this->assertSame('asset://undated', $result['items'][2]['uri']);
    }

    public function testSearchPassesMimeFiltersToMediaSource(): void
    {
        $this->mediaSource
            ->expects($this->once())
            ->method('getDirectories')
            ->with($this->callback(function (AssetSearchQuery $query): bool {
                return $query->getFilter() === ['image/png', 'image/jpeg'];
            }))
            ->willReturn([
                'path' => '/',
                'label' => 'Assets',
                'children' => [
                    [
                        'name' => 'test.png',
                        'uri' => 'asset://test-png',
                        'mime' => 'image/png',
                    ],
                ],
            ]);

        $mediaAsset = $this->createMock(MediaAsset::class);
        $mediaAsset->method('getMediaSource')->willReturn($this->mediaSource);
        $mediaAsset->method('getMediaIdentifier')->willReturn('/');

        $query = (new AssetSearchQuery($mediaAsset, 'item-uri', 'en-US', ['image/png', 'image/jpeg']))
            ->setQuery('test')
            ->setPage(1)
            ->setPageSize(10);

        $result = $this->subject->search($query);

        $this->assertSame(1, $result['total']);
        $this->assertSame('test.png', $result['items'][0]['name']);
    }

    public function testSearchFallbackRequestsFullSubtreeLoadOnFirstPage(): void
    {
        $captured = null;
        $this->mediaSource
            ->expects($this->once())
            ->method('getDirectories')
            ->with($this->callback(function (AssetSearchQuery $query) use (&$captured): bool {
                $captured = $query;

                return true;
            }))
            ->willReturn([
                'path' => '/',
                'label' => 'Assets',
                'children' => [],
            ]);

        $result = $this->subject->search($this->createSearchQuery('any', 1, 10));

        $this->assertInstanceOf(AssetSearchQuery::class, $captured);
        $this->assertSame(0, $captured->getChildrenLimit());
        $this->assertSame(PHP_INT_MAX, $captured->getDepth());
        $this->assertSame(0, $captured->getChildrenOffset());
        $this->assertFalse($result['truncated']);
    }

    public function testSearchFallbackMarksTruncatedWhenSourceTotalExceedsLoaded(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'total' => 900,
            'children' => [
                [
                    'name' => 'match.png',
                    'uri' => 'asset://match',
                    'mime' => 'image/png',
                ],
            ],
        ]);

        $result = $this->subject->search($this->createSearchQuery('match', 1, 10));

        $this->assertTrue($result['truncated']);
        $this->assertSame(1, $result['total']);
    }

    public function testSearchOnlyIncludesAssetsReturnedByScopedTree(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => 'taomedia://mediamanager/Allowed',
            'label' => 'Allowed',
            'children' => [
                [
                    'path' => 'taomedia://mediamanager/Allowed/Subfolder',
                    'label' => 'Subfolder',
                    'children' => [
                        [
                            'name' => 'scoped-asset.png',
                            'uri' => 'asset://scoped',
                            'mime' => 'image/png',
                        ],
                    ],
                ],
            ],
        ]);

        $result = $this->subject->search($this->createSearchQuery('scoped', 1, 10));

        $this->assertSame(1, $result['total']);
        $this->assertSame('Allowed/Subfolder', $result['items'][0]['location']);
    }

    public function testSearchParentScopeIncludesNestedFileAssets(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => 'taomedia://mediamanager/Parent',
            'label' => 'Parent',
            'children' => [
                [
                    'name' => 'root-level.png',
                    'uri' => 'asset://root-level',
                    'mime' => 'image/png',
                ],
                [
                    'path' => 'taomedia://mediamanager/Parent/Child',
                    'label' => 'Child',
                    'children' => [
                        [
                            'name' => 'nested.png',
                            'uri' => 'asset://nested',
                            'mime' => 'image/png',
                        ],
                        [
                            'path' => 'taomedia://mediamanager/Parent/Child/Grandchild',
                            'label' => 'Grandchild',
                            'children' => [
                                [
                                    'name' => 'deep-nested.png',
                                    'uri' => 'asset://deep-nested',
                                    'mime' => 'image/png',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $allInScope = $this->subject->search($this->createSearchQuery('', 1, 10));
        $this->assertSame(3, $allInScope['total']);
        $this->assertSame(
            ['asset://deep-nested', 'asset://nested', 'asset://root-level'],
            array_column($allInScope['items'], 'uri')
        );
        $this->assertSame('Parent/Child', $allInScope['items'][1]['location']);
        $this->assertSame('Parent/Child/Grandchild', $allInScope['items'][0]['location']);

        $nestedMatch = $this->subject->search($this->createSearchQuery('deep', 1, 10));
        $this->assertSame(1, $nestedMatch['total']);
        $this->assertSame('asset://deep-nested', $nestedMatch['items'][0]['uri']);
        $this->assertSame('Parent/Child/Grandchild', $nestedMatch['items'][0]['location']);
    }

    public function testSearchExcludesAssetsDeniedByListingReadAccessChecker(): void
    {
        $accessControlledSource = $this->createMock(AccessControlMediaSource::class);
        $accessControlledSource->expects($this->once())->method('enableAccessControl');
        $accessControlledSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'secret.png',
                    'uri' => 'http://example.com/media/secret',
                    'mime' => 'image/png',
                ],
                [
                    'name' => 'public.png',
                    'uri' => 'http://example.com/media/public',
                    'mime' => 'image/png',
                ],
            ],
        ]);

        $permissionChecker = $this->createMock(PermissionCheckerInterface::class);
        $permissionChecker->method('hasReadAccess')->willReturnCallback(
            static function (string $uri): bool {
                return $uri === 'http://example.com/media/public';
            }
        );
        $actionAccessControl = $this->createMock(ActionAccessControl::class);
        $actionAccessControl->method('contextHasReadAccess')->willReturn(true);

        $subject = new AssetSearchBuilder(
            null,
            new AssetListingReadAccessChecker($permissionChecker, $actionAccessControl),
            $this->createUpdatedAtResolverStub()
        );

        $mediaAsset = $this->createMock(MediaAsset::class);
        $mediaAsset->method('getMediaSource')->willReturn($accessControlledSource);
        $mediaAsset->method('getMediaIdentifier')->willReturn('/');

        $result = $subject->search(
            (new AssetSearchQuery($mediaAsset, 'item-uri', 'en-US'))
                ->setQuery('')
                ->setPage(1)
                ->setPageSize(10)
        );

        $this->assertSame(1, $result['total']);
        $this->assertSame('http://example.com/media/public', $result['items'][0]['uri']);
    }

    public function testSearchPreservesPermissionsFromMediaSourcePayload(): void
    {
        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'readable.png',
                    'uri' => 'asset://readable',
                    'mime' => 'image/png',
                    'permissions' => ['READ' => true],
                ],
            ],
        ]);

        $result = $this->subject->search($this->createSearchQuery('readable', 1, 10));

        $this->assertSame(['READ' => true], $result['items'][0]['permissions']);
    }

    public function testSearchThrowsWhenMetadataPresentWithoutIndexedGateway(): void
    {
        $this->mediaSource->expects($this->never())->method('getDirectories');

        $query = $this->createSearchQuery('', 1, 10)
            ->setMetadataCriteria([
                'http://www.tao.lu/Ontologies/TAOMedia.rdf#Language' =>
                    'http://www.tao.lu/Ontologies/TAO.rdf#Langja-JP',
            ]);

        $this->expectException(AssetSearchUnavailableException::class);
        $this->expectExceptionMessage('indexed search gateway');

        $this->subject->search($query);
    }

    public function testBrowseListingDelegatesToIndexedGatewayWhenAvailable(): void
    {
        $expected = [
            'items' => [['uri' => 'asset://indexed', 'label' => 'indexed']],
            'total' => 50,
            'page' => 1,
            'pageSize' => 15,
        ];

        $gateway = $this->createMock(AssetIndexedSearchGatewayInterface::class);
        $gateway->expects($this->once())->method('isAvailable')->willReturn(true);
        $gateway->expects($this->once())->method('search')->willReturn($expected);

        $mediaSource = new SharedMediaSearchSourceDouble();

        $mediaAsset = $this->createMock(MediaAsset::class);
        $mediaAsset->method('getMediaSource')->willReturn($mediaSource);
        $mediaAsset->method('getMediaIdentifier')->willReturn('/');

        $generisSearch = $this->createMock(Search::class);
        $generisSearch->expects($this->never())->method('query');

        $this->subject = new AssetSearchBuilder(
            $gateway,
            null,
            $this->createUpdatedAtResolverStub(),
            $generisSearch
        );

        $result = $this->subject->search(
            (new AssetSearchQuery($mediaAsset, 'item-uri', 'en-US'))
                ->setQuery('')
                ->setPage(1)
                ->setPageSize(15)
        );

        $this->assertSame($expected, $result);
    }

    public function testSearchDelegatesToIndexedGatewayWhenAvailable(): void
    {
        $expected = [
            'items' => [['uri' => 'asset://indexed', 'label' => 'indexed']],
            'total' => 1,
            'page' => 1,
            'pageSize' => 10,
        ];

        $gateway = $this->createMock(AssetIndexedSearchGatewayInterface::class);
        $gateway->expects($this->once())->method('isAvailable')->willReturn(true);
        $gateway->expects($this->once())->method('search')->willReturn($expected);

        $this->subject = new AssetSearchBuilder($gateway, null, $this->createUpdatedAtResolverStub());
        $this->mediaSource->expects($this->never())->method('getDirectories');

        $result = $this->subject->search($this->createSearchQuery('color', 1, 10));

        $this->assertSame($expected, $result);
    }

    public function testSearchPropagatesIndexedGatewayUnavailableException(): void
    {
        $gateway = $this->createMock(AssetIndexedSearchGatewayInterface::class);
        $gateway->expects($this->once())->method('isAvailable')->willReturn(true);
        $gateway->expects($this->once())->method('search')->willThrowException(
            new AssetSearchUnavailableException('es down')
        );

        $this->subject = new AssetSearchBuilder($gateway, null, $this->createUpdatedAtResolverStub());

        $this->expectException(AssetSearchUnavailableException::class);
        $this->expectExceptionMessage('es down');

        $this->subject->search($this->createSearchQuery('color', 1, 10));
    }

    public function testSearchWrapsIndexedGatewayRuntimeFailures(): void
    {
        $gateway = $this->createMock(AssetIndexedSearchGatewayInterface::class);
        $gateway->expects($this->once())->method('isAvailable')->willReturn(true);
        $gateway->expects($this->once())->method('search')->willThrowException(
            new \RuntimeException('connection reset')
        );

        $this->subject = new AssetSearchBuilder($gateway, null, $this->createUpdatedAtResolverStub());

        $this->expectException(AssetSearchUnavailableException::class);
        $this->expectExceptionMessage('connection reset');

        $this->subject->search($this->createSearchQuery('color', 1, 10));
    }

    public function testSearchFallsBackWhenIsAvailableThrows(): void
    {
        $gateway = $this->createMock(AssetIndexedSearchGatewayInterface::class);
        $gateway->expects($this->once())->method('isAvailable')->willThrowException(
            new \RuntimeException('ping failed')
        );
        $gateway->expects($this->never())->method('search');

        $this->mediaSource->method('getDirectories')->willReturn([
            'path' => '/',
            'label' => 'Assets',
            'children' => [
                [
                    'name' => 'colorbars.mp4',
                    'uri' => 'asset://colorbars',
                    'mime' => 'video/mp4',
                ],
            ],
        ]);

        $this->subject = new AssetSearchBuilder($gateway, null, $this->createUpdatedAtResolverStub());
        $result = $this->subject->search($this->createSearchQuery('color', 1, 10));

        $this->assertSame(1, $result['total']);
        $this->assertSame('colorbars.mp4', $result['items'][0]['name']);
    }

    public function testMetadataCriteriaNormalizedOnQuery(): void
    {
        $query = $this->createSearchQuery('x', 1, 10)->setMetadataCriteria([
            'http://example/prop' => 'value',
            'http://example/empty' => '',
            'http://example/list' => ['first', 'second'],
            12 => 'ignored',
        ]);

        $this->assertTrue($query->hasMetadataCriteria());
        $this->assertSame(
            [
                'http://example/prop' => 'value',
                'http://example/list' => 'first',
            ],
            $query->getMetadataCriteria()
        );
    }

    private function createSearchQuery(string $query, int $page, int $pageSize): AssetSearchQuery
    {
        $mediaAsset = $this->createMock(MediaAsset::class);
        $mediaAsset->method('getMediaSource')->willReturn($this->mediaSource);
        $mediaAsset->method('getMediaIdentifier')->willReturn('/');

        return (new AssetSearchQuery($mediaAsset, 'item-uri', 'en-US'))
            ->setQuery($query)
            ->setPage($page)
            ->setPageSize($pageSize)
            ->setSortBy(AssetSearchQuery::SORT_LABEL)
            ->setSortDir('asc');
    }

    private function createDeepTree(int $depth): array
    {
        $node = [
            'name' => 'deep-asset.png',
            'uri' => 'asset://deep',
            'mime' => 'image/png',
        ];

        for ($level = $depth; $level >= 1; $level--) {
            $node = [
                'path' => '/level-' . $level,
                'label' => 'Level ' . $level,
                'children' => [$node],
            ];
        }

        return [
            'path' => '/',
            'label' => 'Assets',
            'children' => [$node],
        ];
    }

    private function createUpdatedAtResolverStub(): AssetUpdatedAtResolverInterface
    {
        $resolver = $this->createMock(AssetUpdatedAtResolverInterface::class);
        $resolver->method('resolveForAsset')->willReturnCallback(static function (array $asset): string {
            return AssetUpdatedAtNormalizer::normalize(
                $asset['updatedAt'] ?? $asset['updated_at'] ?? null
            ) ?? '1970-01-01T00:00:00Z';
        });

        return $resolver;
    }
}
