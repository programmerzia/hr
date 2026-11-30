<?php

namespace App\Models;

use Database\Factories\UserFactory;
use App\Support\Access;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, HasUuids, Notifiable;

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'must_change_password' => 'boolean',
            'password' => 'hashed',
        ];
    }

    /** users.role mirrors the single Spatie role: keep them in step whenever the column changes. */
    protected static function booted(): void
    {
        static::saved(function (User $user) {
            if (($user->wasRecentlyCreated || $user->wasChanged('role')) && $user->role
                && Role::where('name', $user->role)->where('guard_name', 'web')->exists()) {
                $user->syncRoles([$user->role]);
            }
        });
    }

    /** The System Admin login: all permissions, no employee record, not staff. */
    public function isSystem(): bool
    {
        return $this->role === Access::SYSTEM_ADMIN;
    }

    /** Real people only: drops the System Admin from recipient and approver lists. */
    public function scopeStaff(Builder $query): void
    {
        $query->where('users.role', '!=', Access::SYSTEM_ADMIN);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
