<?php

namespace OpenXPort\DataAccess;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Sharing\Service as CalendarSharingService;
use OCA\DAV\DAV\Sharing\Backend as SharingBackend;
use OCP\IUserSession;

class NextcloudCalendarDataAccess extends AbstractDataAccess
{
    private $backend;
    private $sharingService;
    private $logger;
    private $principalUri;

    public function __construct(CalDavBackend $backend, IUserSession $userSession, CalendarSharingService $sharingService = null)
    {
        $this->backend = $backend;
        $this->sharingService = $sharingService;
        $this->logger = \OpenXPort\Util\Logger::getInstance();

        $user = $userSession->getUser();
        if ($user !== null) {
            $this->principalUri = 'principals/users/' . $user->getUID();
        } else {
            $this->logger->warning(
                "Was unable to find user via session. Falling back to PHP Auth User instead."
            );
            $this->principalUri = 'principals/users/' . $_SERVER['PHP_AUTH_USER'];
        }
    }

    public function getAll($accountId = null)
    {
        $db = \OC::$server->get(\OCP\IDBConnection::class);

        $qb = $db->getQueryBuilder();
        $qb->select('*')
            ->from('calendars')
            ->where($qb->expr()->eq('principaluri', $qb->createNamedParameter($this->principalUri)));

        $calendarsResult = $qb->executeQuery();
        $calendars = $calendarsResult->fetchAll();
        $calendarsResult->closeCursor();

        // getName()/getColor()/getSortOrder() expect these DAV-namespaced keys, matching get().
        foreach ($calendars as &$calendar) {
            $calendar['{DAV:}displayname'] = $calendar['displayname'];
            $calendar['{http://apple.com/ns/ical/}calendar-color'] = $calendar['calendarcolor'];
            $calendar['{http://apple.com/ns/ical/}calendar-order'] = $calendar['calendarorder'];
            $calendar['shareWith'] = $this->buildShareWithMap((int)$calendar['id']);
        }

        return $calendars;
    }

    // Returns null if the calendar is not shared with anyone.
    private function buildShareWithMap(int $resourceId)
    {
        if ($this->sharingService === null) {
            return null;
        }

        $shares = $this->sharingService->getShares($resourceId);
        if (empty($shares)) {
            return null;
        }

        $shareWith = [];
        foreach ($shares as $share) {
            if (!$this->isUserPrincipal($share['principaluri'])) {
                // Group/circle shares don't map to a single user id, skip them.
                continue;
            }

            $uid = $this->uidFromPrincipalUri($share['principaluri']);
            $access = (int)$share['access'];

            $shareWith[$uid] = [
                'mayReadFreeBusy' => true,
                'mayReadItems' => true,
                'mayWriteAll' => $access === SharingBackend::ACCESS_READ_WRITE,
                'mayWriteOwn' => $access === SharingBackend::ACCESS_READ_WRITE,
                'mayUpdatePrivate' => $access === SharingBackend::ACCESS_READ_WRITE,
                'mayRSVP' => true,
                'mayShare' => false,
                'mayDelete' => false,
            ];
        }

        return empty($shareWith) ? null : $shareWith;
    }

    private function applyShareWith(int $resourceId, $shareWith)
    {
        if ($this->sharingService === null) {
            return;
        }

        $userManager = \OC::$server->get(\OCP\IUserManager::class);

        $existingShares = $this->sharingService->getShares($resourceId);
        $existingUids = [];
        foreach ($existingShares as $share) {
            if ($this->isUserPrincipal($share['principaluri'])) {
                $existingUids[$this->uidFromPrincipalUri($share['principaluri'])] = true;
            }
        }

        $shareWith = (array)($shareWith ?? []);

        foreach ($shareWith as $uid => $rights) {
            if (!$userManager->userExists($uid)) {
                $this->logger->warning("Cannot share calendar $resourceId with unknown user: $uid");
                continue;
            }

            $rights = (array)$rights;
            $mayWrite = !empty($rights['mayWriteAll']) || !empty($rights['mayWriteOwn']);
            $access = $mayWrite ? SharingBackend::ACCESS_READ_WRITE : SharingBackend::ACCESS_READ;
            $this->sharingService->shareWith($resourceId, 'principals/users/' . $uid, $access);
            unset($existingUids[$uid]);
        }

        foreach (array_keys($existingUids) as $uid) {
            $this->sharingService->deleteShare($resourceId, 'principals/users/' . $uid);
        }
    }

    private function isUserPrincipal(string $principalUri)
    {
        return strpos($principalUri, 'principals/users/') === 0;
    }

    private function uidFromPrincipalUri(string $principalUri)
    {
        $parts = explode('/', $principalUri);
        return end($parts);
    }

    public function get($ids, $accountId = null)
    {
        if (is_null($ids) || empty($ids)) {
            $this->logger->warning("No IDs provided for get operation");
            return [];
        }

        $this->logger->info("Getting " . count($ids) . " calendars for user " . $this->principalUri);
        
        $result = [];
        
        foreach ($ids as $id) {
            $calendar = $this->backend->getCalendarById($id);

            if ($calendar && $calendar['principaluri'] === $this->principalUri) {
                $calendar['shareWith'] = $this->buildShareWithMap((int)$calendar['id']);
                $result[$id] = $calendar;
            } else {
                $this->logger->warning("Calendar not found or access denied: " . $id);
            }
        }

        return $result;
    }

    /**
     * Create calendars
     *
     * @param array calendarsToCreate Array of Id[calendarToCreate]
     *   Id is the creation ID that we send within a JMAP /set request
     *     for more info, see the "create" argument for JMAP /set requests here: https://jmap.io/spec-core.html#set
     *   calendarToCreate MUST have a 'uri' key (name of calendar) and can have two other keys:
     *   * {DAV:}displayname
     *   * {urn:ietf:params:xml:ns:caldav}calendar-description
     */
    public function create($calendarsToCreate, $accountId = null)
    {
        $calendarMap = [];

        if (is_null($calendarsToCreate)) {
            $this->logger->warning(
                "Calendar/set did not contain any data for creating for user " . $this->principalUri
            );
            return $calendarMap;
        }
        $this->logger->info("Creating " . count($calendarsToCreate) . " calendars for user " . $this->principalUri);


        foreach ($calendarsToCreate as $c) {
            // $calendarToCreate is an array of calendar properties
            $calendarToCreate = reset($c);
            $creationId = key($c);

            // In case $calendarToCreate is null or does not contain a name, we shouldn't perform writing, but instead
            // we should write false as the value for the corresponding $creationId key in $calendarMap
            if (
                is_null($calendarToCreate) ||
                !array_key_exists('uri', $calendarToCreate) ||
                strlen($calendarToCreate['uri']) == 0
            ) {
                $calendarMap[$creationId] = false;
                continue;
            }

            // Use whatever string is stored under 'uri' as the displayname of the calendar. The URI is then created
            // by removing any invalid characters from the string.
            $name = $calendarToCreate['uri'];
            unset($calendarToCreate['uri']);

            if (!isset($calendarToCreate["{DAV:}displayname"])) {
                $calendarToCreate["{DAV:}displayname"] = $name;
            }

            $shareWith = $calendarToCreate['shareWith'] ?? null;
            unset($calendarToCreate['shareWith']);

            $uri = $this->stripInvalidCharactersFromUri($name);

            $newId = $this->backend->createCalendar($this->principalUri, $uri, $calendarToCreate);
            $calendarMap[$creationId] = (string)$newId;

            if ($shareWith !== null) {
                $this->applyShareWith((int)$newId, $shareWith);
            }
        }

        return $calendarMap;
    }

    /**
     * Remove any characters from the URI that may lead to issues when creating a calendar.
     *
     * The list of allowed characters follows the main reccomendtaions found in the JMAP
     * // core id data type section: https://jmap.io/spec-core.html#the-id-data-type+
     *
     * @param string $uri The unfiltered name of the calendar as a string.
     *
     * @return string The stripped uri.
     */
    private function stripInvalidCharactersFromUri(string $uri)
    {
        // Remove leading and trailing whitespaces.
        $trimmedUri = trim($uri);

        // Remove leading and trailing slashes.
        $trimmedUri = preg_replace(array("/^\/+/", "/\/+$/"), "", $trimmedUri);

        // First, replace any slash with a hyphen. Two or more slash directly next to one another are replaced with a
        // single hyphen.
        // Afterwards, any character that is neither ASCII alpha-numerical (a-zA-Z0-9), a hyphen nor a underscore is
        // removed.
        $strippedUri = preg_replace(array("/\/+/", "/[^a-zA-z0-9-_]/"), array("-", ""), $trimmedUri);

        // Should the resulting uri be empty (""), we just return a hyphen. This can happen if the original uri only
        // contains whitespaces, slashes, non-ASCII characters, etc.
        return !empty($strippedUri) ? $strippedUri : "-";
    }

    public function destroy($ids, $accountId = null)
    {
        $calendarMap = [];
        if (is_null($ids)) {
            $this->logger->warning(
                "Calendar/set did not contain any data for destroying for user " . $this->principalUri
            );
            return $calendarMap;
        }
        $this->logger->info("Destroying " . sizeof($ids) . " calendars for user " . $this->principalUri);

        foreach ($ids as $id) {
            if (is_null($this->backend->getCalendarById($id))) {
                $calendarMap[$id] = 0;
                $this->logger->error("Calendar with the following ID does not exist: " . $id);
            } else {
                $this->backend->deleteCalendar($id, true);
                $calendarMap[$id] = 1;
            }
        }

        return $calendarMap;
    }

    public function query($accountId, $filter = null)
    {
        $db = \OC::$server->get(\OCP\IDBConnection::class);

        $calendarsSql = 'SELECT id FROM `oc_calendars` WHERE `principaluri` = ?';
        $calendarsQueryParams = array($this->principalUri);
        
        if (!is_null($filter)) {
            if (is_object($filter)) {
                $filter = json_decode(json_encode($filter), true);
            }
            
            if (is_array($filter)) {
                // Filter by name
                if (isset($filter['name'])) {
                    $calendarsSql .= ' AND `displayname` = ?';
                    array_push($calendarsQueryParams, $filter['name']);
                }
                
                // Filter by URI
                if (isset($filter['uri'])) {
                    $calendarsSql .= ' AND `uri` = ?';
                    array_push($calendarsQueryParams, $filter['uri']);
                }
                
                // Filter by color
                if (isset($filter['color'])) {
                    $calendarsSql .= ' AND `calendarcolor` = ?';
                    array_push($calendarsQueryParams, $filter['color']);
                }
            }
        }
        
        $calendarsResult = $db->executeQuery($calendarsSql, $calendarsQueryParams);
        $calendars = $calendarsResult->fetchAll();

        $ids = array_column($calendars, 'id');
        
        return $ids;
    }

    public function update($calendarsToUpdate, $accountId = null)
    {
        if (is_null($calendarsToUpdate)) {
            return [];
        }

        $this->logger->info("Updating " . count($calendarsToUpdate) . " calendars");
        $calendarMap = [];

        // Uses Sabre\DAV\PropPatch to update WebDAV properties following CalDAV standard.
        // Property names must include XML namespaces as required by RFC 4791 (CalDAV).
        $propertyMap = [
            'name' => '{DAV:}displayname',
            'color' => '{http://apple.com/ns/ical/}calendar-color',
            'description' => '{urn:ietf:params:xml:ns:caldav}calendar-description',
            'sortOrder' => '{http://apple.com/ns/ical/}calendar-order',
            'isVisible' => '{http://owncloud.org/ns}calendar-enabled',
            'timeZone' => '{urn:ietf:params:xml:ns:caldav}calendar-timezone'
        ];

        foreach ($calendarsToUpdate as $id => $data) {
            try {
                $calendar = $this->backend->getCalendarById($id);
                
                if (!$calendar || $calendar['principaluri'] !== $this->principalUri) {
                    $this->logger->error("Calendar not found or access denied: $id");
                    $calendarMap[$id] = false;
                    continue;
                }
                if (is_object($data)) {
                    $data = json_decode(json_encode($data), true);
                }

                $mutations = [];
                
                foreach ($propertyMap as $jmapKey => $caldavKey) {
                    if (isset($data[$jmapKey])) {
                        $value = $data[$jmapKey];
                        if ($jmapKey === 'isVisible') {
                            $value = $value ? '1' : '0';
                        }
                        $mutations[$caldavKey] = $value;
                    }
                }

                $sharesUpdated = false;
                if (array_key_exists('shareWith', $data)) {
                    $this->applyShareWith((int)$id, $data['shareWith']);
                    $sharesUpdated = true;
                }

                if (!empty($mutations)) {
                    $propPatch = new \Sabre\DAV\PropPatch($mutations);
                    $this->backend->updateCalendar($id, $propPatch);
                    $propPatch->commit();

                    $propPatchResult = $propPatch->getResult();
                    $allSucceeded = true;
                    foreach ($propPatchResult as $prop => $code) {
                        if ($code !== 200 && $code !== 204) {
                            $allSucceeded = false;
                        }
                    }

                    $calendarMap[$id] = $allSucceeded;
                } else {
                    $calendarMap[$id] = $sharesUpdated;
                }
            } catch (\Exception $e) {
                $this->logger->error("Failed to update calendar $id: " . $e->getMessage());
                $calendarMap[$id] = false;
            }
        }

        return $calendarMap;
    }

    /**
     * Get changes for calendars
     * 
     * Note: Nextcloud does not track calendar metadata changes in a separate table.
     * This only detects if the state changed, not which calendars were affected.
     * Returns empty arrays for created/updated/destroyed.
     */
    public function getChanges($sinceState, $maxChanges = 500, $accountId = null)
    {
        $currentState = $this->getCurrentState($accountId);
        
        return [
            'newState' => $currentState,
            'hasMoreChanges' => false,
            'created' => [],
            'updated' => [],
            'destroyed' => []
        ];
    }

    /**
     * Get current state for calendars
     * Returns the maximum synctoken from user's calendars
     */
    public function getCurrentState($accountId = null)
    {
        try {
            $db = \OC::$server->get(\OCP\IDBConnection::class);
            
            $query = "SELECT MAX(synctoken) as current_state 
                    FROM oc_calendars 
                    WHERE principaluri = ? 
                    AND uri != ?";
            
            $stmt = $db->prepare($query);
            $stmt->execute([$this->principalUri, \OCA\DAV\CalDAV\BirthdayService::BIRTHDAY_CALENDAR_URI]);
            $result = $stmt->fetch();
            
            return $result && $result['current_state'] ? (string)$result['current_state'] : "0";
            
        } catch (\Exception $e) {
            $this->logger->error("Failed to get current state: " . $e->getMessage());
            return "0";
        }
    }
}
