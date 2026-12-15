<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\NpisApiException;
use App\Http\Controllers\Api\V1\NpisApiController;
use App\Http\Requests\Npis\IssueCertificatesRequest;
use App\Models\Npis\Certificate;
use App\Models\Npis\Registration;
use App\Services\Npis\CertificateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CertificateController extends NpisApiController
{
    public function __construct(private readonly CertificateService $certificates) {}

    public function store(IssueCertificatesRequest $request): JsonResponse
    {
        return $this->success(
            $this->certificates->issue($this->admin($request), $request->validated('registrationIds')),
            'Certificates processed successfully',
            201
        );
    }

    public function issueForRegistration(Request $request, string $registrationId): JsonResponse
    {
        $registration = Registration::query()->find($registrationId);

        if (! $registration) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Registration not found.');
        }

        $result = $this->certificates->issueForRegistration($this->admin($request), $registration);
        $alreadyIssued = $result['outcome'] === 'already_issued';

        return $this->success(
            $result,
            $alreadyIssued ? 'Certificate already issued' : 'Certificate issued successfully',
            $alreadyIssued ? 200 : 201
        );
    }

    public function index(Request $request): JsonResponse
    {
        return $this->success(
            $this->certificates->list($request->query('deliveryStatus')),
            'Certificates retrieved successfully'
        );
    }

    public function retry(Request $request, string $certificateId): JsonResponse
    {
        $certificate = Certificate::query()->find($certificateId);

        if (! $certificate) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Certificate not found.');
        }

        return $this->success(
            $this->certificates->retryDelivery($this->admin($request), $certificate),
            'Certificate delivery retried successfully',
            202
        );
    }
}
