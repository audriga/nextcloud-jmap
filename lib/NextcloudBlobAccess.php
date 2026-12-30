<?php

namespace OCA\JMAP;

use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;

/**
 * Stores JMAP blobs via Nextcloud's app storage (IAppData), one folder per user.
 */
class NextcloudBlobAccess
{
    /** @var IAppData */
    private $appData;

    public function __construct(IAppData $appData)
    {
        $this->appData = $appData;
    }

    private function getUserFolder(string $userId): ISimpleFolder
    {
        try {
            return $this->appData->getFolder($userId);
        } catch (NotFoundException $e) {
            return $this->appData->newFolder($userId);
        }
    }

    public function uploadBlob(string $userId, string $data, ?string $contentType): array
    {
        $blobId = 'blob-' . bin2hex(random_bytes(16));
        $folder = $this->getUserFolder($userId);
        $file = $folder->newFile($blobId);
        $file->putContent($data);

        return [
            'id' => $blobId,
            'type' => $contentType ?? 'application/octet-stream',
            'size' => strlen($data),
        ];
    }

    // Returns null if the blob doesn't exist.
    public function downloadBlob(string $userId, string $blobId): ?string
    {
        try {
            $folder = $this->appData->getFolder($userId);
            $file = $folder->getFile($blobId);
            return $file->getContent();
        } catch (NotFoundException $e) {
            return null;
        }
    }
}
