<?php

namespace App\Services\Emf;

use App\Exceptions\NpisApiException;
use App\Models\Emf\EmfRole;
use App\Models\Emf\Officer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class EmfRoleService
{
    public const ACTIONS = ['view', 'create', 'edit', 'delete', 'approve', 'export'];

    public function __construct(private readonly EmfAuditService $audit) {}

    /**
     * @var array<string, array{label: string, permissions: array<string, list<string>>}>
     */
    private const MODULES = [
        'home_duty_post' => [
            'label' => 'Home & duty post',
            'permissions' => ['view' => ['dashboard:read']],
        ],
        'manifest_checker' => [
            'label' => 'Manifest checker',
            'permissions' => [
                'view' => ['manifests:read'],
                'create' => ['manifests:check'],
                'edit' => ['manifests:check'],
                'delete' => ['manifests:check'],
                'approve' => ['manifests:check'],
                'export' => ['exports:create'],
            ],
        ],
        'person_verification' => [
            'label' => 'Person verification (NIN)',
            'permissions' => [
                'view' => ['manifests:read'],
                'create' => ['manifests:check'],
                'edit' => ['manifests:check'],
                'delete' => ['manifests:check'],
                'approve' => ['manifests:check'],
                'export' => ['exports:create'],
            ],
        ],
        'alerts' => [
            'label' => 'Alerts',
            'permissions' => [
                'view' => ['alerts:read'],
                'create' => ['alerts:respond'],
                'edit' => ['alerts:respond'],
                'delete' => ['alerts:respond'],
                'approve' => ['alerts:respond'],
            ],
        ],
        'reports' => [
            'label' => 'Reports',
            'permissions' => [
                'view' => ['incidents:read'],
                'create' => ['incidents:manage'],
                'edit' => ['incidents:manage'],
                'delete' => ['incidents:manage'],
                'approve' => ['incidents:manage'],
                'export' => ['exports:create'],
            ],
        ],
        'hotel_guest_manifests' => [
            'label' => 'Hotel guest manifests',
            'permissions' => [
                'view' => ['manifests:read'],
                'create' => ['manifests:check'],
                'edit' => ['manifests:check'],
                'delete' => ['manifests:check'],
                'approve' => ['manifests:check'],
                'export' => ['exports:create'],
            ],
        ],
        'profile' => [
            'label' => 'Profile',
            'permissions' => [],
        ],
        'watchlist' => [
            'label' => 'Watchlist',
            'permissions' => [
                'view' => ['watchlist:read'],
                'create' => ['watchlist:manage'],
                'edit' => ['watchlist:manage'],
                'delete' => ['watchlist:manage'],
                'approve' => ['watchlist:manage'],
                'export' => ['exports:create'],
            ],
        ],
        'cases' => [
            'label' => 'Cases',
            'permissions' => [
                'view' => ['cases:read'],
                'create' => ['cases:manage'],
                'edit' => ['cases:manage'],
                'delete' => ['cases:manage'],
                'approve' => ['cases:manage'],
                'export' => ['exports:create'],
            ],
        ],
        'officers' => [
            'label' => 'Officers & access',
            'permissions' => [
                'view' => ['officers:read'],
                'create' => ['officers:manage'],
                'edit' => ['officers:manage'],
                'delete' => ['officers:manage'],
                'approve' => ['officers:manage'],
                'export' => ['exports:create'],
            ],
        ],
        'duty_points' => [
            'label' => 'Duty points',
            'permissions' => [
                'view' => ['duty:read'],
                'create' => ['duty:manage'],
                'edit' => ['duty:manage'],
                'delete' => ['duty:manage'],
                'approve' => ['duty:manage'],
            ],
        ],
        'analytics' => [
            'label' => 'Analytics',
            'permissions' => [
                'view' => ['analytics:read'],
                'export' => ['exports:create'],
            ],
        ],
        'audit' => [
            'label' => 'Audit log',
            'permissions' => [
                'view' => ['audit:read'],
                'export' => ['exports:create'],
            ],
        ],
    ];

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function roles(array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($filters['pageSize'] ?? 25)));

        $query = EmfRole::query()
            ->with('creator')
            ->when($filters['category'] ?? null, fn (Builder $q, string $category) => $q->where('category', $category))
            ->when($filters['search'] ?? null, function (Builder $q, string $search): void {
                $like = '%'.$search.'%';
                $q->where(fn (Builder $inner) => $inner->where('name', 'like', $like)->orWhere('role_key', 'like', $like));
            });

        $total = (clone $query)->count();
        $items = $query->orderBy('name')->offset(($page - 1) * $pageSize)->limit($pageSize)->get()
            ->map(fn (EmfRole $role): array => $this->contract($role))->all();

        return [
            'data' => $items,
            'counts' => [
                'total' => EmfRole::query()->count(),
                'system' => EmfRole::query()->where('is_system', true)->count(),
                'custom' => EmfRole::query()->where('is_system', false)->count(),
            ],
            'filters' => [
                'categories' => EmfRole::query()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category')->all(),
                'modules' => $this->moduleCatalog(),
                'actions' => self::ACTIONS,
            ],
            'pagination' => [
                'page' => $page,
                'pageSize' => $pageSize,
                'totalItems' => $total,
                'totalPages' => max(1, (int) ceil($total / $pageSize)),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(EmfRole $role): array
    {
        $role->loadMissing('creator');
        $users = Officer::query()->where('role', $role->role_key)->with(['dutyPoint', 'lga'])->orderBy('full_name')->limit(100)->get()
            ->map(fn (Officer $officer): array => [
                'officerId' => $officer->id,
                'fullName' => $officer->full_name,
                'serviceNumber' => $officer->service_number,
                'rank' => $officer->rank,
                'unit' => $officer->unit,
                'status' => $officer->status,
                'statusLabel' => $this->statusLabel($officer->status),
                'dutyPoint' => $officer->dutyPoint?->name,
                'lgaName' => $officer->lga?->name,
            ])->all();

        return [
            ...$this->contract($role),
            'users' => $users,
            'catalog' => [
                'modules' => $this->moduleCatalog(),
                'actions' => self::ACTIONS,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function create(array $payload, Officer $actor, Request $request): array
    {
        $key = $this->uniqueKey((string) ($payload['roleKey'] ?? $payload['name']));
        $permissions = $this->normalisePermissions($payload, []);

        $role = EmfRole::create([
            'id' => 'role_'.Str::lower((string) Str::ulid()),
            'role_key' => $key,
            'name' => (string) $payload['name'],
            'description' => $payload['description'] ?? null,
            'category' => $payload['category'] ?? 'Custom',
            'permissions' => $permissions,
            'is_system' => false,
            'created_by' => $actor->id,
        ]);

        $this->audit->record($actor, 'role.created', 'role', $role->id, 'Created role '.$role->name, 'done', [], $request);

        return $this->contract($role->fresh('creator'));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function update(EmfRole $role, array $payload, Officer $actor, Request $request): array
    {
        $role->forceFill([
            'name' => $payload['name'] ?? $role->name,
            'description' => array_key_exists('description', $payload) ? $payload['description'] : $role->description,
            'category' => $payload['category'] ?? $role->category,
            'permissions' => $this->normalisePermissions($payload, $role->permissions ?? []),
        ])->save();

        $this->audit->record($actor, 'role.updated', 'role', $role->id, 'Updated role '.$role->name, 'done', [], $request);

        return $this->contract($role->fresh('creator'));
    }

    public function delete(EmfRole $role, Officer $actor, Request $request): void
    {
        if ($role->is_system) {
            throw NpisApiException::make(409, 'SYSTEM_ROLE', 'System roles cannot be deleted.');
        }

        $assigned = Officer::query()->where('role', $role->role_key)->count();

        if ($assigned > 0) {
            throw NpisApiException::make(409, 'ROLE_IN_USE', 'Reassign the officers using this role before deleting it.', [
                'officersAssigned' => $assigned,
            ]);
        }

        $name = $role->name;
        $role->delete();
        $this->audit->record($actor, 'role.deleted', 'role', null, 'Deleted role '.$name, 'warning', [], $request);
    }

    /**
     * @return array<string, mixed>
     */
    public function contract(EmfRole $role): array
    {
        $assigned = Officer::query()->where('role', $role->role_key)->count();

        return [
            'roleId' => $role->id,
            'roleKey' => $role->role_key,
            'name' => $role->name,
            'description' => $role->description,
            'category' => $role->category,
            'isSystem' => $role->is_system,
            'permissions' => array_values($role->permissions ?? []),
            'matrix' => $this->matrix($role->permissions ?? []),
            'officersAssigned' => $assigned,
            'createdBy' => data_get($role, 'creator.full_name') ?? 'System',
            'createdAt' => $role->created_at?->toIso8601String(),
            'updatedAt' => $role->updated_at?->toIso8601String(),
            'actions' => [
                'edit',
                ...($role->is_system || $assigned > 0 ? [] : ['delete']),
            ],
        ];
    }

    /**
     * @param  array<int, string>  $permissions
     * @return array<string, array<string, bool>>
     */
    public function matrix(array $permissions): array
    {
        $matrix = [];

        foreach (self::MODULES as $module => $definition) {
            foreach (self::ACTIONS as $action) {
                $required = $definition['permissions'][$action] ?? [];
                $matrix[$module][$action] = $module === 'profile' && $action === 'view'
                    ? true
                    : ($required !== [] && array_diff($required, $permissions) === []);
            }
        }

        return $matrix;
    }

    /**
     * @return list<array{key: string, label: string, actions: array<string, bool>}>
     */
    public function moduleCatalog(): array
    {
        return collect(self::MODULES)->map(fn (array $definition, string $key): array => [
            'key' => $key,
            'label' => $definition['label'],
            'actions' => collect(self::ACTIONS)->mapWithKeys(fn (string $action): array => [
                $action => $key === 'profile' && $action === 'view' ? true : isset($definition['permissions'][$action]),
            ])->all(),
        ])->values()->all();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>  $existing
     * @return list<string>
     */
    private function normalisePermissions(array $payload, array $existing): array
    {
        if (isset($payload['permissions']) && is_array($payload['permissions'])) {
            return array_values(array_unique(array_filter($payload['permissions'], 'is_string')));
        }

        if (! isset($payload['matrix']) || ! is_array($payload['matrix'])) {
            return array_values($existing);
        }

        $managed = [];
        foreach (self::MODULES as $definition) {
            foreach ($definition['permissions'] as $permissions) {
                $managed = array_merge($managed, $permissions);
            }
        }

        $result = array_values(array_diff($existing, $managed));

        foreach ($payload['matrix'] as $module => $actions) {
            if (! is_array($actions) || ! isset(self::MODULES[$module])) {
                continue;
            }

            foreach ($actions as $action => $enabled) {
                if (! $enabled) {
                    continue;
                }

                $result = array_merge($result, self::MODULES[$module]['permissions'][$action] ?? []);
            }
        }

        return array_values(array_unique($result));
    }

    private function uniqueKey(string $source): string
    {
        $base = Str::slug($source, '_') ?: 'custom_role';
        $key = $base;
        $suffix = 2;

        while (EmfRole::query()->where('role_key', $key)->exists()) {
            $key = $base.'_'.$suffix++;
        }

        return $key;
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'on_duty', 'off_duty' => 'Active',
            'pending_activation' => 'Invited',
            'deactivated' => 'Deactivated',
            'suspended' => 'Suspended',
            default => Str::headline($status),
        };
    }
}
