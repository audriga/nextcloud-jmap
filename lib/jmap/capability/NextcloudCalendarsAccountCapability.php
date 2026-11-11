<?php

namespace OCA\JMAP\JMAP\Capability;

use OpenXPort\Jmap\Calendar\CalendarsAccountCapability;

// Upstream stores options under getProperties() instead of getCapabilities(), so they never reach the session response.
class NextcloudCalendarsAccountCapability extends CalendarsAccountCapability
{
    public function __construct()
    {
        parent::__construct();

        $options = $this->getProperties();
        $options['minDateTime'] = "1970-01-01T00:00:00Z";
        $options['maxDateTime'] = "2100-12-31T23:59:59Z";

        $this->capabilities = $options;
    }
}
