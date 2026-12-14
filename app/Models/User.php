<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'role',
        'region_code',
        'entity_code_principal',
        'branch_id',
        'salesman_code',
        'pin_branch',
        'is_active',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'pin_branch',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Per-request cache for role_permissions lookup.
     *
     * @var array<string, bool>|null
     */
    protected ?array $cachedRolePermissions = null;

    /**
     * Check whether the user's role has a given permission in role_permissions.
     */
    public function hasPermission(string $permissionKey, bool $fallback = false): bool
    {
        $role = $this->role ?? 'EDP_REGION';
        if ($role === 'SUPERADMIN') {
            return true;
        }

        if ($this->cachedRolePermissions === null) {
            $this->cachedRolePermissions = [];
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('role_permissions')) {
                    $rows = \Illuminate\Support\Facades\DB::table('role_permissions')
                        ->where('role', $role)
                        ->pluck('is_allowed', 'permission_key');
                    foreach ($rows as $key => $allowed) {
                        $this->cachedRolePermissions[(string) $key] = (bool) $allowed;
                    }
                }
            } catch (\Throwable $e) {
                $this->cachedRolePermissions = [];
            }
        }

        if (array_key_exists($permissionKey, $this->cachedRolePermissions)) {
            return $this->cachedRolePermissions[$permissionKey];
        }

        return $fallback;
    }
}
