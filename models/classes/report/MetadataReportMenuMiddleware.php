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
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA.
 */

declare(strict_types=1);

namespace oat\taoItems\model\report;

use oat\tao\model\featureFlag\FeatureFlagCheckerInterface;
use oat\tao\model\menu\MenuService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use taoItems_actions_Items;

final class MetadataReportMenuMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly FeatureFlagCheckerInterface $featureFlags,
        private readonly MenuService $menu
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $parameters = (array) $request->getParsedBody() + $request->getQueryParams();
        if (
            ($parameters['structure'] ?? null) === 'items'
            && !$this->featureFlags->isEnabled(taoItems_actions_Items::FEATURE_FLAG_METADATA_REPORT_ENABLED)
        ) {
            $this->hideReportAction();
        }

        return $handler->handle($request);
    }

    private function hideReportAction(): void
    {
        // Filter the loaded menu for this request, not the shared structures cache.
        foreach ($this->menu->retrieveAllPerspectives() as $perspective) {
            if ($perspective->getId() !== 'items') {
                continue;
            }

            foreach ($perspective->getChildren() as $section) {
                foreach ($section->getActions() as $action) {
                    if ($action->getId() === 'item-class-metadata-report') {
                        $section->removeAction($action);

                        return;
                    }
                }
            }
        }
    }
}
