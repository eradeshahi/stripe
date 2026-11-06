<?php

namespace App\Models;

use App\Billing\Enums\UserRole;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'password', 'account_id', 'role', 'current_account_id', 'dashboard_livemode'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'dashboard_livemode' => 'boolean',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'datetime',
            'locked_at' => 'datetime',
            'sessions_invalidated_at' => 'datetime',
            'last_login_at' => 'datetime',
            'is_platform_admin' => 'boolean',
        ];
    }

    /** Stored lowercase so sign-in, reset and invitations match on every database driver. */
    protected function email(): Attribute
    {
        return Attribute::set(fn (?string $value) => $value === null ? null : Str::lower(trim($value)));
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

    public function devices(): HasMany
    {
        return $this->hasMany(UserDevice::class);
    }

    public function securityEvents(): HasMany
    {
        return $this->hasMany(SecurityEvent::class);
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    public function hasMultiFactor(): bool
    {
        return filled($this->app_authentication_secret);
    }

    /**
     * MFA is mandatory for platform admins, when the user holds a configured role (owner/admin) in any account, or
     * when an account demands it of all members.
     */
    public function requiresMultiFactor(): bool
    {
        if ($this->is_platform_admin) {
            return true;
        }

        $roles = config('security.mfa.required_roles', []);

        return $this->accessibleAccounts()->contains(
            fn (Account $account) => in_array($this->roleIn($account->id)?->value, $roles, true)
                || (bool) ($account->settings['require_mfa'] ?? false),
        );
    }
}
