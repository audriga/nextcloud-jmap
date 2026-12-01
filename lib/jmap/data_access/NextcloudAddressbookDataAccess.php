<?php

namespace OpenXPort\DataAccess;

use OCA\DAV\CardDAV\CardDavBackend;
use OCA\DAV\CardDAV\Sharing\Service as AddressBookSharingService;
use OCA\DAV\DAV\Sharing\Backend as SharingBackend;
use OCP\IUserSession;

class NextcloudAddressbookDataAccess extends AbstractDataAccess
{
    private $backend;
    private $sharingService;
    private $logger;
    private $principalUri;

    public function __construct(CardDavBackend $backend, IUserSession $userSession, AddressBookSharingService $sharingService = null)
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
            ->from('addressbooks')
            ->where($qb->expr()->eq('principaluri', $qb->createNamedParameter($this->principalUri)));

        $addressbooksResult = $qb->executeQuery();
        $addressbooks = $addressbooksResult->fetchAll();
        $addressbooksResult->closeCursor();

        // getName() expects the '{DAV:}displayname' key, matching get().
        foreach ($addressbooks as &$addressbook) {
            $addressbook['{DAV:}displayname'] = $addressbook['displayname'];
            $addressbook['shareWith'] = $this->buildShareWithMap((int)$addressbook['id']);
        }

        return $addressbooks;
    }

    // Returns null if the address book is not shared with anyone.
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
                'mayRead' => true,
                'mayWrite' => $access === SharingBackend::ACCESS_READ_WRITE,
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
                $this->logger->warning("Cannot share address book $resourceId with unknown user: $uid");
                continue;
            }

            $rights = (array)$rights;
            $access = !empty($rights['mayWrite']) ? SharingBackend::ACCESS_READ_WRITE : SharingBackend::ACCESS_READ;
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

        $this->logger->info("Getting " . count($ids) . " address books for user " . $this->principalUri);
        
        $result = [];
        
        foreach ($ids as $id) {
            $addressbook = $this->backend->getAddressBookById($id);

            if ($addressbook && $addressbook['principaluri'] === $this->principalUri) {
                $addressbook['shareWith'] = $this->buildShareWithMap((int)$addressbook['id']);
                $result[$id] = $addressbook;
            } else {
                $this->logger->warning("Address book not found or access denied: " . $id);
            }
        }

        return $result;
    }

    /**
     * Create address books
     *
     * @param array booksToCreate Array of Id[bookToCreate]
     *   Id is the creation ID that we send within a JMAP /set request
     *     for more info, see the "create" argument for JMAP /set requests here: https://jmap.io/spec-core.html#set
     *   bookToCreate MUST have a 'uri' key (name of address book) and can have two other keys:
     *   * {DAV:}displayname
     *   * {urn:ietf:params:xml:ns:carddav}addressbook-description
     */
    public function create($booksToCreate, $accountId = null)
    {
        $bookMap = [];

        if (is_null($booksToCreate)) {
            $this->logger->warning(
                "AddressBook/set did not contain any data for creating for user " . $this->principalUri
            );
            return $bookMap;
        }
        $this->logger->info("Creating " . count($booksToCreate) . " address books for user " . $this->principalUri);


        foreach ($booksToCreate as $c) {
            // $bookToCreate is an array of address book properties
            $bookToCreate = reset($c);
            $creationId = key($c);

            // In case $bookToCreate is null or does not contain a name, we shouldn't perform writing, but instead we
            // should write false as the value for the corresponding $creationId key in $bookMap
            if (
                is_null($bookToCreate) ||
                !array_key_exists('uri', $bookToCreate) ||
                strlen($bookToCreate['uri'] == 0)
            ) {
                $bookMap[$creationId] = false;
            } else {
                $name = $bookToCreate['uri'];
                unset($bookToCreate['uri']);

                $shareWith = $bookToCreate['shareWith'] ?? null;
                unset($bookToCreate['shareWith']);

                $newId = $this->backend->createAddressBook($this->principalUri, $name, $bookToCreate);
                $bookMap[$creationId] = $newId;

                if ($shareWith !== null) {
                    $this->applyShareWith((int)$newId, $shareWith);
                }
            }
        }

        return $bookMap;
    }

    public function destroy($ids, $accountId = null)
    {
        $bookMap = [];
        if (is_null($ids)) {
            $this->logger->warning(
                "AddressBook/set did not contain any data for destroying for user " . $this->principalUri
            );
            return $bookMap;
        }
        $this->logger->info("Destroying " . sizeof($ids) . " address books for user " . $this->principalUri);

        foreach ($ids as $id) {
            if (is_null($this->backend->getAddressBookById($id))) {
                $bookMap[$id] = 0;
                $this->logger->error("Address Book with the following ID does not exist: " . $id);
            } else {
                $this->backend->deleteAddressBook($id);
                $bookMap[$id] = 1;
            }
        }

        return $bookMap;
    }

    public function query($accountId, $filter = null)
    {
        $db = \OC::$server->get(\OCP\IDBConnection::class);

        $sql = 'SELECT id FROM `oc_addressbooks` WHERE `principaluri` = ?';
        $queryParams = array($this->principalUri);
        
        if (!is_null($filter)) {
            if (is_object($filter)) {
                $filter = json_decode(json_encode($filter), true);
            }
            
            if (is_array($filter)) {
                // Filter by name (displayname in database)
                if (isset($filter['name'])) {
                    $sql .= ' AND `displayname` = ?';
                    array_push($queryParams, $filter['name']);
                }
                
                // Filter by URI
                if (isset($filter['uri'])) {
                    $sql .= ' AND `uri` = ?';
                    array_push($queryParams, $filter['uri']);
                }
            }
        }
        
        $result = $db->executeQuery($sql, $queryParams);
        $addressbooks = $result->fetchAll();

        $ids = array_column($addressbooks, 'id');
        
        return $ids;
    }

    public function update($addressbooksToUpdate, $accountId = null)
    {
        if (is_null($addressbooksToUpdate)) {
            return [];
        }

        $this->logger->info("Updating " . count($addressbooksToUpdate) . " address books");
        $addressbookMap = [];
        // Map JMAP property names to WebDAV/CardDAV property names with XML namespaces
        // as defined in RFC 6352 (CardDAV)
        $propertyMap = [
            'name' => '{DAV:}displayname',
            'description' => '{urn:ietf:params:xml:ns:carddav}addressbook-description'
        ];

        foreach ($addressbooksToUpdate as $id => $data) {
            try {
                $addressbook = $this->backend->getAddressBookById($id);
                
                if (!$addressbook || $addressbook['principaluri'] !== $this->principalUri) {
                    $this->logger->error("Address book not found or access denied: $id");
                    $addressbookMap[$id] = false;
                    continue;
                }
                if (is_object($data)) {
                    $data = json_decode(json_encode($data), true);
                }

                $mutations = [];
                
                foreach ($propertyMap as $jmapKey => $caldavKey) {
                    if (isset($data[$jmapKey])) {
                        $mutations[$caldavKey] = $data[$jmapKey];
                    }
                }

                $sharesUpdated = false;
                if (array_key_exists('shareWith', $data)) {
                    $this->applyShareWith((int)$id, $data['shareWith']);
                    $sharesUpdated = true;
                }

                if (!empty($mutations)) {
                    $propPatch = new \Sabre\DAV\PropPatch($mutations);
                    $this->backend->updateAddressBook($id, $propPatch);
                    $propPatch->commit();

                    $propPatchResult = $propPatch->getResult();
                    $allSucceeded = true;
                    foreach ($propPatchResult as $prop => $code) {
                        if ($code !== 200 && $code !== 204) {
                            $allSucceeded = false;
                        }
                    }

                    $addressbookMap[$id] = $allSucceeded;
                } else {
                    $addressbookMap[$id] = $sharesUpdated;
                }
            } catch (\Exception $e) {
                $this->logger->error("Failed to update address book $id: " . $e->getMessage());
                $addressbookMap[$id] = false;
            }
        }

        return $addressbookMap;
    }

    /**
     * Get changes for address books
     * 
     * Note: Nextcloud does not track address book metadata changes in a separate table.
     * This only detects if the state changed, not which address books were affected.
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
     * Get current state for address books
     * Returns the maximum synctoken from user's address books
     */
    public function getCurrentState($accountId = null)
    {
        try {
            $db = \OC::$server->get(\OCP\IDBConnection::class);
            
            $query = "SELECT MAX(synctoken) as current_state 
                    FROM oc_addressbooks 
                    WHERE principaluri = ?";
            
            $stmt = $db->prepare($query);
            $stmt->execute([$this->principalUri]);
            $result = $stmt->fetch();
            
            return $result && $result['current_state'] ? (string)$result['current_state'] : "0";
            
        } catch (\Exception $e) {
            $this->logger->error("Failed to get current state: " . $e->getMessage());
            return "0";
        }
    }
}
