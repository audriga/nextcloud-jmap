<?php

namespace OCA\JMAP\Controller;

use OCA\JMAP\NextcloudBlobAccess;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

class BlobController extends ApiController
{
    /** @var NextcloudBlobAccess */
    private $blobAccess;

    /** @var string */
    private $userId;

    public function __construct(
        $appName,
        IRequest $request,
        NextcloudBlobAccess $blobAccess,
        $userId
    ) {
        parent::__construct($appName, $request);
        $this->blobAccess = $blobAccess;
        $this->userId = $userId;
    }

    /**
     * @NoCSRFRequired
     */
    public function upload(string $accountId): JSONResponse
    {
        $data = file_get_contents('php://input');
        if ($data === false || $data === '') {
            return new JSONResponse([
                'type' => 'about:blank',
                'title' => 'Could not read blob from request',
                'status' => Http::STATUS_BAD_REQUEST,
            ], Http::STATUS_BAD_REQUEST);
        }

        $contentType = $this->request->getHeader('Content-Type') ?: null;
        $blob = $this->blobAccess->uploadBlob($this->userId, $data, $contentType);

        return new JSONResponse([
            'accountId' => $accountId,
            'blobId' => $blob['id'],
            'type' => $blob['type'],
            'size' => $blob['size'],
        ]);
    }

    /**
     * @NoCSRFRequired
     */
    public function download(string $accountId, string $blobId, string $type, string $name)
    {
        $content = $this->blobAccess->downloadBlob($this->userId, $blobId);
        if ($content === null) {
            return new JSONResponse([
                'type' => 'about:blank',
                'title' => 'Blob not found',
                'status' => Http::STATUS_NOT_FOUND,
            ], Http::STATUS_NOT_FOUND);
        }

        return new DataDownloadResponse($content, $name, $type);
    }
}
