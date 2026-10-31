<?php

namespace App\Models;

use App\Billing\Enums\UserRole;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'account_id', 'role', 'current_account_id', 'dashboard_livemode'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'dashboard_livemode' => 'boolean',
            'is_platform_admin' => 'boolean',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function memberships(): BelongsToMany
    {
        return $this->belongsToMany(Account::class)->withPivot('role')->withTimestamps();
    }

    /** @return Collection<int, Account> home account first, then extra memberships */
    public function accessibleAccounts(): Collection
    {
        return $this->account()->get()->merge($this->memberships()->get())->unique('id')->values();
    }

    public function roleIn(?string $accountId): ?UserRole
    {
        if ($accountId === null) {
            return null;
        }

        if ($accountId === $this->account_id) {
            return $this->role;
        }

        $role = $this->memberships()->whereKey($accountId)->first()?->pivot->role;

        return $role ? UserRole::tryFrom($role) : null;
    }

    /** Only owners of self-service signups must confirm their email; operator-created users are trusted. */
    public function hasVerifiedEmail(): bool
    {
        return $this->email_verified_at !== null || ! $this->account?->self_service;
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if ($panel->getId() === 'platform') {
            return (bool) $this->is_platform_admin;
        }

        return $this->account_id !== null || $this->memberships()->exists();
    }
}
