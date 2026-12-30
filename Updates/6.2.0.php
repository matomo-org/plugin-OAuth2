<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2;

use Piwik\Updater;
use Piwik\Updater\Migration\Custom as CustomMigration;
use Piwik\Updater\Migration\Factory as MigrationFactory;
use Piwik\Updates as PiwikUpdates;

/**
 * Adds the columns that record when the metadata document of a client that identifies itself by
 * URL was fetched and until when it may be used. Fresh installs get them from OAuth2::install().
 * Also writes the discovery file again, as the authorization server metadata has new fields.
 */
class Updates_6_2_0 extends PiwikUpdates
{
    /**
     * @var MigrationFactory
     */
    private $migration;

    public function __construct(MigrationFactory $factory)
    {
        $this->migration = $factory;
    }

    public function getMigrations(Updater $updater): array
    {
        return [
            $this->migration->db->addColumns('oauth2_client', [
                'metadata_fetched_at' => 'DATETIME NULL',
                'metadata_expires_at' => 'DATETIME NULL',
            ], 'last_used_at'),
            new CustomMigration([self::class, 'writeDiscoveryFile'], './console oauth2:write-discovery-file'),
        ];
    }

    public function doUpdate(Updater $updater): void
    {
        $updater->executeMigrations(__FILE__, $this->getMigrations($updater));
    }

    public static function writeDiscoveryFile(): void
    {
        (new OAuth2())->writeDiscoveryFile();
    }
}
