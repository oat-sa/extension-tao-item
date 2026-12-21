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

namespace oat\taoItems\migrations;

use common_cache_Cache;
use Doctrine\DBAL\Schema\Schema;
use oat\funcAcl\helpers\CacheHelper;
use oat\oatbox\reporting\Report;
use oat\tao\helpers\ControllerHelper;
use oat\tao\model\accessControl\func\AccessRule;
use oat\tao\model\accessControl\func\AclProxy;
use oat\tao\model\menu\MenuService;
use oat\tao\scripts\tools\migrations\AbstractMigration;
use oat\taoItems\model\user\TaoItemsRoles;
use taoItems_actions_Items;

// phpcs:ignore Squiz.Classes.ValidClassName.NotCamelCaps -- Doctrine expects the TAO migration naming convention.
final class Version202612211200002141_taoItems extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow item class navigators to open the Metadata Report';
    }

    public function up(Schema $schema): void
    {
        /** @var common_cache_Cache $cache */
        $cache = $this->getServiceLocator()->get(common_cache_Cache::SERVICE_ID);
        $cache->remove(ControllerHelper::CONTROLLER_PREFIX . taoItems_actions_Items::class);
        AclProxy::applyRule($this->getRule());
        // FuncACL does not invalidate its cache when the grant is already stored.
        if (class_exists(CacheHelper::class)) {
            CacheHelper::flushControllerAccess(taoItems_actions_Items::class);
        }
        MenuService::flushCache();
        $this->addReport(Report::createSuccess('Granted the Metadata Report action to item class navigators.'));
    }

    public function down(Schema $schema): void
    {
        AclProxy::revokeRule($this->getRule());
        MenuService::flushCache();
        $this->addReport(Report::createSuccess('Revoked the Metadata Report action from item class navigators.'));
    }

    private function getRule(): AccessRule
    {
        return new AccessRule(
            AccessRule::GRANT,
            TaoItemsRoles::ITEM_CLASS_NAVIGATOR,
            ['ext' => 'taoItems', 'mod' => 'Items', 'act' => 'metadataReport']
        );
    }
}
