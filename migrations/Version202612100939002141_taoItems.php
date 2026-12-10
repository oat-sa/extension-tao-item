<?php
declare(strict_types=1);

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

namespace oat\taoItems\migrations;

use Doctrine\DBAL\Schema\Schema;
use oat\oatbox\reporting\Report;
use oat\tao\scripts\tools\accessControl\SetRolesAccess;
use oat\tao\scripts\tools\migrations\AbstractMigration;
use oat\taoItems\model\user\TaoItemsRoles;
use Throwable;

final class Version202612100939002141_taoItems extends AbstractMigration
{
    private const CONFIG = [
        SetRolesAccess::CONFIG_RULES => [
            TaoItemsRoles::ITEM_PROPERTIES_EDITOR => [
                ['ext' => 'taoItems', 'mod' => 'Items', 'act' => 'bulkMetadataForm'],
                ['ext' => 'taoItems', 'mod' => 'Items', 'act' => 'validateBulkMetadata'],
                ['ext' => 'taoItems', 'mod' => 'Items', 'act' => 'applyBulkMetadata'],
            ],
        ],
    ];

    public function getDescription(): string
    {
        return 'Grant item properties editors access to bulk metadata actions';
    }

    public function up(Schema $schema): void
    {
        $message = 'Grant item properties editors access to bulk metadata actions';
        $this->addReport(Report::createInfo($message . '...'));

        try {
            $report = $this->propagate(new SetRolesAccess())([
                '--' . SetRolesAccess::OPTION_CONFIG,
                self::CONFIG,
            ]);
            if ($report->containsError()) {
                throw new \RuntimeException($report->getMessage());
            }
            $this->addReport($report);
            $this->addReport(Report::createSuccess($message));
        } catch (Throwable $exception) {
            $this->addReport(Report::createError($message . ' failed: ' . $exception->getMessage()));
            throw $exception;
        }
    }

    public function down(Schema $schema): void
    {
        $message = 'Revoke item properties editors access to bulk metadata actions';
        $this->addReport(Report::createInfo($message . '...'));

        try {
            $report = $this->propagate(new SetRolesAccess())([
                '--' . SetRolesAccess::OPTION_REVOKE,
                '--' . SetRolesAccess::OPTION_CONFIG,
                self::CONFIG,
            ]);
            if ($report->containsError()) {
                throw new \RuntimeException($report->getMessage());
            }
            $this->addReport($report);
            $this->addReport(Report::createSuccess($message));
        } catch (Throwable $exception) {
            $this->addReport(Report::createError($message . ' failed: ' . $exception->getMessage()));
            throw $exception;
        }
    }
}
