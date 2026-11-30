<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Client extends Model
{
    use HasFactory; // 2. Activar el chip dentro de la clase

    /** Tipos de cliente validados en aplicación (no enum de BD). Null = histórico sin determinar. */
    public const TYPE_PHYSICAL = 'physical';
    public const TYPE_BUSINESS = 'business';
    public const TYPES = [self::TYPE_PHYSICAL, self::TYPE_BUSINESS];

    protected $fillable = [
        'client_type', 'business_name',
        'first_name', 'last_name', 'email', 'phone', 'address', 'rfc', 'country', 'client_status_id',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /** Clientes que aparecen en procesos operativos nuevos (recepción, selectores). */
    public function scopeActivos($query)
    {
        return $query->where('is_active', true);
    }

    /** Clientes desactivados: conservan todo su expediente; solo se ocultan de procesos nuevos. */
    public function scopeInactivos($query)
    {
        return $query->where('is_active', false);
    }

    protected static function booted(): void
    {
        // Asigna el número CLI-0001 justo después de crear el cliente (usa su id)
        static::created(function (Client $client) {
            if (! $client->client_number) {
                $client->forceFill([
                    'client_number' => 'CLI-' . str_pad((string) $client->id, 4, '0', STR_PAD_LEFT),
                ])->saveQuietly();
            }
        });
    }

    /** Persona moral: su nombre legal vive en business_name y no tiene apellido. */
    public function isBusiness(): bool
    {
        return $this->client_type === self::TYPE_BUSINESS;
    }

    /**
     * Nombre para mostrar: la razón social si es persona moral con business_name;
     * en otro caso, nombre y apellido (omitiendo el apellido si es null).
     */
    public function displayName(): string
    {
        if ($this->isBusiness() && filled($this->business_name)) {
            return trim((string) $this->business_name);
        }

        return trim(implode(' ', array_filter([$this->first_name, $this->last_name])));
    }

    public function fiscalProfiles()
    {
        return $this->hasMany(ClientFiscalProfile::class);
    }

    public function vehicles()
    {
        return $this->hasMany(Vehicle::class);
    }

    public function repairOrders()
    {
        return $this->hasMany(RepairOrder::class);
    }

    /** Recepciones del cliente (FK recepcions.client_id). */
    public function recepciones()
    {
        return $this->hasMany(Recepcion::class);
    }

    /** Fotos del cliente (FK client_photos.client_id). Usada por ClientPhotoController. */
    public function photos()
    {
        return $this->hasMany(ClientPhoto::class);
    }

    /** Órdenes legacy importadas del histórico (FK legacy_service_orders.client_id, nullOnDelete). */
    public function legacyServiceOrders()
    {
        return $this->hasMany(LegacyServiceOrder::class);
    }

    /** Solicitudes de cita (FK appointment_requests.client_id, nullOnDelete). */
    public function appointmentRequests()
    {
        return $this->hasMany(AppointmentRequest::class);
    }

    /** Recordatorios de servicio (FK service_reminders.client_id, nullOnDelete). */
    public function serviceReminders()
    {
        return $this->hasMany(ServiceReminder::class);
    }

    /**
     * Conteo de registros relacionados que bloquean la eliminación directa del cliente.
     * La protección vive aquí (aplicación), no en cascadas de BD: algunas FK borran en cascada
     * y otras dejan referencias en NULL o huérfanas (legacy_import_references no tiene FK).
     *
     * @return array<string, int> solo las categorías con registros, por etiqueta técnica
     */
    public function historialRelacionado(): array
    {
        $conteos = [
            'vehicles'                 => $this->vehicles()->count(),
            'recepcions'               => $this->recepciones()->count(),
            'repair_orders'            => $this->repairOrders()->count(),
            'client_fiscal_profiles'   => $this->fiscalProfiles()->count(),
            'client_photos'            => $this->photos()->count(),
            'legacy_service_orders'    => $this->legacyServiceOrders()->count(),
            'appointment_requests'     => $this->appointmentRequests()->count(),
            'service_reminders'        => $this->serviceReminders()->count(),
            'legacy_import_references' => LegacyImportReference::query()
                ->where('target_type', 'client')
                ->where('target_id', (string) $this->id)
                ->count(),
        ];

        return array_filter($conteos, fn (int $n) => $n > 0);
    }

    /** true si el cliente tiene cualquier historial relacionado; en ese caso no se elimina directamente. */
    public function tieneHistorial(): bool
    {
        return $this->historialRelacionado() !== [];
    }
}
