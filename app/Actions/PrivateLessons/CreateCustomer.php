<?php

namespace App\Actions\PrivateLessons;

use App\Enums\Role;
use App\Models\Player;
use App\Models\User;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Een klant zonder account: de ouder om aan te schrijven, en de speler.
 *
 * De ouder krijgt wel een rij in `users` (daar hangen berichten, rekeningen en
 * kinderen aan), maar met een wachtwoord dat niemand kent en `is_guest`. Wil
 * hij later toch inloggen, dan kiest hij een wachtwoord via de mail; vanaf dan
 * is het een gewoon account, met alles wat er al stond.
 */
class CreateCustomer
{
    /** @param  array{first_name: string, last_name: string, date_of_birth: string, position: string, is_regular?: bool}  $kind */
    public function handle(string $naam, string $email, array $kind): Player
    {
        return DB::transaction(function () use ($naam, $email, $kind) {
            $ouder = $this->guest($naam, $email);

            $speler = Player::create([...$kind, 'is_active' => true]);
            $speler->guardians()->attach($ouder->id);

            return $speler;
        });
    }

    public function guest(string $naam, string $email): User
    {
        $ouder = new User([
            'school_id' => app(Tenancy::class)->id(),
            'name' => $naam,
            'email' => $email,
            'password' => Str::password(40),
        ]);
        $ouder->forceFill(['is_guest' => true])->save();
        $ouder->assignRole(Role::Ouder->value);

        return $ouder;
    }
}
