<?php

namespace App\Http\Controllers\Api\V1\ManifestChecker\Field;

use App\Contracts\NpisCloudStorage;
use App\Http\Controllers\Api\V1\ManifestChecker\EmfApiController;
use App\Http\Requests\Emf\Field\EvidenceUploadRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;

class MediaController extends EmfApiController
{
    public function __construct(private readonly NpisCloudStorage $cloud) {}

    public function upload(EvidenceUploadRequest $request): JsonResponse
    {
        /** @var UploadedFile $file */
        $file = $request->file('file');
        $type = (string) ($request->input('type') ?: $this->detectType($file));

        $upload = $this->cloud->uploadFile($file, 'emf/field/'.$type);

        return $this->success([
            'mediaId' => $upload['public_id'] ?? null,
            'type' => $type,
            'fileUrl' => $upload['url'],
            'fileSize' => $file->getSize(),
            'mimeType' => $file->getMimeType(),
            'fileName' => $file->getClientOriginalName(),
            'durationSeconds' => $request->filled('durationSeconds') ? (int) $request->input('durationSeconds') : null,
            'uploadedAt' => now()->toIso8601String(),
            'evidence' => [
                'type' => $type,
                'fileUrl' => $upload['url'],
                'fileSize' => $file->getSize(),
            ],
        ], 'Evidence uploaded.', 201);
    }

    private function detectType(UploadedFile $file): string
    {
        $mime = (string) $file->getMimeType();

        if (str_starts_with($mime, 'audio/') || str_starts_with($mime, 'video/')) {
            return 'audio';
        }

        if (in_array($mime, ['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'], true)) {
            return 'document';
        }

        return 'photo';
    }
}
