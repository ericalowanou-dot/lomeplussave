<?php

namespace App\Services;

use App\Events\UserRegistered;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Création de compte, commune au site et à l'appli mobile.
 */
class AccountService
{
    /** Longueur minimale d'un nouveau mot de passe sur le site. */
    public const PASSWORD_MIN = 8;

    /** Règles d'inscription. L'API v1 garde 6 : son comportement publié ne change pas. */
    public static function registrationRules(int $passwordMin = self::PASSWORD_MIN): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:' . User::class],
            'password' => ['required', 'string', 'min:' . $passwordMin],
        ];
    }

    public static function registrationMessages(): array
    {
        return [
            'name.required' => 'Le nom est obligatoire.',
            'name.max' => 'Le nom ne peut pas dépasser 255 caractères.',
            'email.required' => 'L\'email est obligatoire.',
            'email.email' => 'L\'email doit être une adresse email valide.',
            'email.unique' => 'Cet email est déjà utilisé. Connectez-vous ou utilisez un autre email.',
            'password.required' => 'Le mot de passe est obligatoire.',
            'password.min' => 'Le mot de passe doit contenir au moins :min caractères.',
        ];
    }

    /**
     * Après un changement de mot de passe : coupe les connexions ouvertes ailleurs
     * (navigateurs et appli mobile), sauf la session $keepSessionId.
     */
    public function revokeOtherAccess(User $user, ?string $keepSessionId = null): void
    {
        $user->tokens()->delete();

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->when($keepSessionId, fn ($query) => $query->where('id', '!=', $keepSessionId))
                ->delete();
        }
    }

    /**
     * Crée le compte et prévient l'admin (événements identiques au site).
     */
    public function register(string $name, string $email, string $password, string $telephone, string $whatsapp): User
    {
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'telephone' => $telephone,
            'whatsapp' => $whatsapp,
            'password' => Hash::make($password),
        ]);

        event(new Registered($user));
        event(new UserRegistered($user));

        return $user;
    }
}
