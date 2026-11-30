<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    public const ROLE_ADMIN = 'admin';
    public const ROLE_MECHANIC = 'mechanic';
    public const ROLE_OWNER = 'owner';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'is_active',
        'email_verified_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    /** Defaults de instancia: una cuenta nueva nace activa aunque no se haya leído de la BD. */
    protected $attributes = [
        'is_active' => true,
    ];

    protected $hidden = [
        'password',
        'remember_token',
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
            'is_active' => 'boolean',
        ];
    }

    /** Admin o dueño: pueden administrar el taller. */
    public function isAdmin(): bool
    {
        return in_array($this->role, [self::ROLE_ADMIN, self::ROLE_OWNER], true);
    }

    /** Dueño de la instalación: único que puede activar o desactivar módulos. */
    public function isOwner(): bool
    {
        return $this->role === self::ROLE_OWNER;
    }

    /**
     * Acceso al sistema. Dos niveles, ambos obligatorios para un mecánico:
     * - users.is_active: acceso de la cuenta;
     * - mechanics.is_active: estado operativo del mecánico (sin registro de mecánico = sin acceso).
     */
    public function puedeIniciarSesion(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->role === self::ROLE_MECHANIC) {
            $mecanico = $this->mechanic;

            return $mecanico !== null && (bool) $mecanico->is_active;
        }

        return true;
    }

    /** Número de dueños activos en el sistema. Base de la protección del último owner. */
    public static function ownersActivos(): int
    {
        return static::query()
            ->where('role', self::ROLE_OWNER)
            ->where('is_active', true)
            ->count();
    }

    /** true si esta cuenta es el último owner activo: no puede desactivarse, degradarse ni eliminarse. */
    public function esUltimoOwnerActivo(): bool
    {
        return $this->isOwner() && $this->is_active && self::ownersActivos() <= 1;
    }

    /**
     * Referencias históricas que impiden borrar la cuenta físicamente. Un usuario con historial
     * se desactiva; nunca se borra (las FK nullOnDelete perderían la atribución).
     *
     * @return array<string,int>
     */
    public function historialRelacionado(): array
    {
        $conteos = [
            'stock_movements' => DB::table('stock_movements')->where('user_id', $this->id)->count(),
            'tool_media' => DB::table('tool_media')->where('uploaded_by', $this->id)->count(),
        ];

        if ($mecanico = $this->mechanic()->first()) {
            $conteos = array_merge($conteos, $mecanico->historialRelacionado());
        }

        return array_filter($conteos, fn (int $n) => $n > 0);
    }

    public function tieneHistorial(): bool
    {
        return $this->historialRelacionado() !== [];
    }

    public function mechanic(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(\App\Models\Mechanic::class);
    }
}
