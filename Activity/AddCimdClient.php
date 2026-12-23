<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\OAuth2\Activity;

use Piwik\Piwik;

class AddCimdClient extends BaseActivity
{
    protected $eventName = 'OAuth2.addCimdClient.end';

    public function extractParams($eventData)
    {
        if (empty($eventData[0]) || !is_array($eventData[0])) {
            return false;
        }

        $client = $eventData[0]['client'] ?? [];

        if (empty($client['client_id'])) {
            return false;
        }

        return [
            'version' => 'v1',
            'client' => $this->formatClientData($client),
        ];
    }

    public function getTranslatedDescription($activityData, $performingUser)
    {
        return Piwik::translate('OAuth2_AddCimdClientActivity', [$this->getClientLabel($activityData['client'] ?? [])]);
    }
}
