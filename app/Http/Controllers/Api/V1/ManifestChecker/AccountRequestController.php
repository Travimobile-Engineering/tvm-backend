<?php

namespace App\Http\Controllers\Api\V1\ManifestChecker;

use App\Contracts\NpisCloudStorage;
use App\Models\Emf\OfficerRequest;
use App\Services\Emf\Field\EmfFieldAccountService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccountRequestController extends EmfApiController
{
    public function __construct(
        private readonly EmfFieldAccountService $account,
        private readonly NpisCloudStorage $cloud,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'type' => ['sometimes', 'in:deactivation,id_photo'],
            'status' => ['sometimes', 'in:pending,approved,rejected'],
            'search' => ['sometimes', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'pageSize' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $page = (int) ($filters['page'] ?? 1);
        $pageSize = (int) ($filters['pageSize'] ?? 25);
        $query = OfficerRequest::query()
            ->with('officer')
            ->when($filters['type'] ?? null, fn (Builder $builder, string $type) => $builder->where('request_type', $type))
            ->when($filters['status'] ?? null, fn (Builder $builder, string $status) => $builder->where('status', $status))
            ->when($filters['search'] ?? null, function (Builder $builder, string $search): void {
                $like = '%'.$search.'%';
                $builder->where(fn (Builder $inner) => $inner->where('subject', 'like', $like)
                    ->orWhere('message', 'like', $like));
            });

        $total = (clone $query)->count();
        $items = $query->orderByDesc('created_at')->offset(($page - 1) * $pageSize)->limit($pageSize)->get();

        return $this->success([
            'data' => $items->map(fn (OfficerRequest $model): array => [
                'requestId' => $model->id,
                'type' => $model->request_type,
                'status' => $model->status,
                'subject' => $model->subject,
                'message' => $model->message,
                'createdAt' => $model->created_at?->toIso8601String(),
                'reviewedAt' => $model->reviewed_at?->toIso8601String(),
                'officer' => $model->officer ? [
                    'officerId' => $model->officer->id,
                    'serviceNumber' => $model->officer->service_number,
                    'fullName' => $model->officer->full_name,
                    'email' => $model->officer->email,
                    'photoUrl' => $model->officer->photo_url,
                    'status' => $model->officer->status,
                ] : null,
            ])->all(),
            'counts' => [
                'pending' => OfficerRequest::query()->where('status', 'pending')->count(),
                'approved' => OfficerRequest::query()->where('status', 'approved')->count(),
                'rejected' => OfficerRequest::query()->where('status', 'rejected')->count(),
            ],
            'pagination' => $this->pagination($page, $pageSize, $total),
        ], 'Officer account requests.');
    }

    public function show(OfficerRequest $officerRequest): JsonResponse
    {
        $officerRequest->loadMissing(['officer', 'reviewer']);

        return $this->success([
            'requestId' => $officerRequest->id,
            'type' => $officerRequest->request_type,
            'status' => $officerRequest->status,
            'subject' => $officerRequest->subject,
            'message' => $officerRequest->message,
            'payload' => $officerRequest->payload ?? [],
            'decisionNote' => $officerRequest->decision_note,
            'createdAt' => $officerRequest->created_at?->toIso8601String(),
            'reviewedAt' => $officerRequest->reviewed_at?->toIso8601String(),
            'reviewer' => $officerRequest->reviewer ? [
                'officerId' => $officerRequest->reviewer->id,
                'fullName' => $officerRequest->reviewer->full_name,
            ] : null,
            'officer' => $officerRequest->officer ? [
                'officerId' => $officerRequest->officer->id,
                'serviceNumber' => $officerRequest->officer->service_number,
                'fullName' => $officerRequest->officer->full_name,
                'email' => $officerRequest->officer->email,
                'phone' => $officerRequest->officer->phone,
                'photoUrl' => $officerRequest->officer->photo_url,
                'status' => $officerRequest->officer->status,
            ] : null,
        ], 'Officer account request detail.');
    }

    public function approve(Request $request, OfficerRequest $officerRequest): JsonResponse
    {
        $payload = $request->validate([
            'note' => ['nullable', 'string', 'max:2000'],
            'photoUrl' => ['nullable', 'url', 'max:2048'],
            'file' => ['nullable', 'file', 'max:10240', 'mimes:jpg,jpeg,png,webp'],
        ]);

        if ($officerRequest->request_type === 'id_photo' && $request->hasFile('file')) {
            $upload = $this->cloud->uploadFile($request->file('file'), 'emf/officers/id-photos');
            $payload['photoUrl'] = $upload['url'];
        }

        return $this->success($this->account->approveRequest($officerRequest, $this->officer($request), $payload, $request), 'Request approved.');
    }

    public function reject(Request $request, OfficerRequest $officerRequest): JsonResponse
    {
        $payload = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);

        return $this->success($this->account->rejectRequest($officerRequest, $this->officer($request), $payload, $request), 'Request rejected.');
    }
}
