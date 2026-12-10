<?php
declare(strict_types=1);

namespace oat\taoItems\migrations;

use Doctrine\DBAL\Schema\Schema;
use oat\tao\scripts\tools\accessControl\SetRolesAccess;
use oat\tao\scripts\tools\migrations\AbstractMigration;
use oat\taoItems\model\user\TaoItemsRoles;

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
        $this->runAction(new SetRolesAccess(), ['--' . SetRolesAccess::OPTION_CONFIG, self::CONFIG]);
    }

    public function down(Schema $schema): void
    {
        $this->runAction(new SetRolesAccess(), [
            '--' . SetRolesAccess::OPTION_REVOKE,
            '--' . SetRolesAccess::OPTION_CONFIG,
            self::CONFIG,
        ]);
    }
}
