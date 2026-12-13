<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'role', 'is_active', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    public const SUPERADMIN_ROLE = 'Superadmin';

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'is_active' => 'boolean',
            'password' => 'hashed',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'Admin Sekretariat' || $this->isSuperadmin();
    }

    public function isSuperadmin(): bool
    {
        return $this->role === self::SUPERADMIN_ROLE;
    }

    public function canReviewAs(string $role): bool
    {
        return $this->is_active && ($this->isSuperadmin() || $this->role === $role);
    }

    public function isLeader(): bool
    {
        return $this->role === 'Pimpinan MRP';
    }

    public function isPersonalSecretary(): bool
    {
        return $this->role === 'Sekretaris Pribadi';
    }

    public function isStaff(): bool
    {
        return $this->role === 'Staf Sekretariat';
    }

    public function isDepartmentHead(): bool
    {
        return $this->role === 'Kepala Bagian';
    }
}
