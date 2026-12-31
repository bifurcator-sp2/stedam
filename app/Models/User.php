<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\FilePurpose;
use App\Http\Controllers\Api\RoleController;
use App\Notifications\ResetPasswordNotification;
use Bifurcator\FileSets\Concerns\HasFileSets;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    use HasApiTokens, HasFileSets, HasRoles;

    /**
     * Назначения файлов, доступные пользователю.
     *
     * @var array<int, FilePurpose>
     */
    protected static array $filePurposes = [
        FilePurpose::Avatar,
    ];

    public function canAccessPanel(Panel $panel): bool
    {
        // В режиме «просмотра от лица» в Filament не пускаем: даже если
        // target окажется админом, мы не хотим, чтобы имперсонация давала
        // доступ в админку под чужим именем. Флаг ставит middleware
        // ImpersonateFromHeader.
        if (request()->attributes->get('impersonating') === true) {
            return false;
        }

        return $this->hasRole(['admin']);
    }

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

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

    public function learns(): HasMany
    {
        return $this->hasMany(Learn::class);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }
    public function sendEmailVerificationNotification(): void
    {
        //$this->notify(new \App\Notifications\VerifyEmailForSpa());
        $this->notify(
            (new \App\Notifications\VerifyEmailForSpa())
                ->locale($this->locale ?? config('app.locale'))
        );
    }
    public function toAuthArray() : array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'email_verified_at' => $this->email_verified_at,
            'roles' => $this->getRoleNames(),
            'allRoles'=>$this->rolesTranslated(),
            'permissions' => $this->getAllPermissions()->pluck('name'),
            'rolesCount' => env('PUBLIC_ROLES_COUNT', 1),
            'direction' => $this->userData?->direction ?? 'ltr',
        ];
    }

    public function rolesTranslated(){
        $condensed = [];
        $roles = $this->roles()->whereIn('name', RoleController::getPublicRolesNames())->with('translations')->get()->toArray();
        foreach ($roles as $k=>$v){
            $condensed[$k]['name'] = $v['name'];
            $condensed[$k]['label'] = $v['translations'][0]['label']
                ?? $v['translations'][0]['name']
                ?? $v['name'];
        }
        return $condensed;
    }


    public function userData(): HasOne
    {
        return $this->hasOne(UserData::class);
    }

    /**
     * Аватар пользователя: полное изображение (до 1024px) и квадратная
     * иконка 256×256 (thumbnail).
     *
     * @return array{url: string, thumbnail: string|null}|null
     */
    public function avatar(): ?array
    {
        $fileSet = $this->findFileSet(FilePurpose::Avatar);

        if (! $fileSet) {
            return null;
        }

        $image = $fileSet->storedImages()[0] ?? null;

        if (! $image) {
            return null;
        }

        return [
            'url' => $image['url'],
            'thumbnail' => $image['thumbnail'] ?? null,
        ];
    }

    /**
     * ФИО из профиля (`user_data`); для пользователя без профиля —
     * короткое `name`.
     */
    public function getFullName(): string
    {
        return $this->userData?->full_name ?: (string) $this->name;
    }

    /**
     * Браузерные push-подписки (WebPush).
     *
     * @return HasMany<PushSubscription, $this>
     */
    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }

    public function token(): array
    {
        return [
            'id'=>$this->id,
            'name'=>$this->getFullName(),
            'email'=>$this->email
        ];
    }

}
