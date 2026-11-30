<?php

namespace App\Http\Controllers;

use App\Actions\Usuarios\CambiarEstadoCuentaAction;
use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Administración de cuentas. Las reglas viven en UserPolicy; aquí solo se orquesta.
 * Las contraseñas se reciben, se hashean y nunca se devuelven ni se registran.
 */
class UserController extends Controller
{
    private const ESTADOS = ['todos', 'activos', 'inactivos'];
    private const ROLES_FILTRO = ['todos', 'owner', 'admin', 'mechanic'];

    public function index(Request $request)
    {
        $this->authorize('viewAny', User::class);
        $actor = $request->user();

        $estado = in_array($request->query('estado'), self::ESTADOS, true) ? $request->query('estado') : 'todos';
        $rol = in_array($request->query('rol'), self::ROLES_FILTRO, true) ? $request->query('rol') : 'todos';

        $query = User::query()->orderBy('name')->orderBy('id');

        // Un admin solo ve cuentas de mecánico (la policy lo garantiza también en cada acción).
        if (! $actor->isOwner()) {
            $query->where('role', User::ROLE_MECHANIC);
        }
        if ($estado === 'activos') {
            $query->where('is_active', true);
        } elseif ($estado === 'inactivos') {
            $query->where('is_active', false);
        }
        if ($rol !== 'todos') {
            $query->where('role', $rol);
        }

        $usuarios = $query->paginate(25)->withQueryString()->through(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'role' => $u->role,
            'is_active' => (bool) $u->is_active,
            'created_at' => $u->created_at?->format('d/m/Y'),
            'puede' => [
                'editar' => $actor->can('update', $u),
                'activar' => $actor->can('toggleActive', $u),
                'resetear' => $actor->can('resetPassword', $u),
                'eliminar' => $actor->can('delete', $u),
            ],
        ]);

        return Inertia::render('Usuarios/Index', [
            'usuarios' => $usuarios,
            'filtros' => ['estado' => $estado, 'rol' => $rol],
            'puedeCrearAdmin' => $actor->isOwner(),
        ]);
    }

    public function create()
    {
        $this->authorize('create', [User::class, User::ROLE_ADMIN]);

        return Inertia::render('Usuarios/Create');
    }

    public function store(Request $request)
    {
        $this->authorize('create', [User::class, User::ROLE_ADMIN]);

        $datos = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        User::create([
            'name' => $datos['name'],
            'email' => $datos['email'],
            'password' => Hash::make($datos['password']),
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        return redirect()->route('users.index')->with('success', 'Administrador creado.');
    }

    public function edit(User $usuario)
    {
        $this->authorize('update', $usuario);
        $actor = request()->user();

        $rolOtro = match ($usuario->role) {
            User::ROLE_ADMIN => User::ROLE_MECHANIC,
            User::ROLE_MECHANIC => User::ROLE_ADMIN,
            default => null,
        };

        return Inertia::render('Usuarios/Edit', [
            'usuario' => [
                'id' => $usuario->id,
                'name' => $usuario->name,
                'email' => $usuario->email,
                'role' => $usuario->role,
                'is_active' => (bool) $usuario->is_active,
            ],
            'cambioRol' => [
                'rol' => $rolOtro,
                'permitido' => $rolOtro !== null && $actor->can('changeRole', [$usuario, $rolOtro]),
            ],
            'tieneHistorial' => $usuario->tieneHistorial(),
            'puede' => [
                'resetear' => $actor->can('resetPassword', $usuario),
                'activar' => $actor->can('toggleActive', $usuario),
                'eliminar' => $actor->can('delete', $usuario),
            ],
            'generos' => Gender::orderBy('name')->get(['id', 'name']),
            'tiposMecanico' => MechanicType::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function update(Request $request, User $usuario)
    {
        $this->authorize('update', $usuario);

        $datos = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,' . $usuario->id],
        ]);

        $usuario->update($datos);

        return redirect()->route('users.edit', $usuario)->with('success', 'Datos actualizados.');
    }

    /**
     * Cambio de rol entre admin y mechanic (solo owner). Mecánico nuevo requiere perfil de mecánico.
     * Mecánico → admin: el perfil de mecánico se desactiva y conserva su historial.
     */
    public function changeRole(Request $request, User $usuario)
    {
        $datos = $request->validate([
            'rol' => ['required', 'in:admin,mechanic'],
            'gender_id' => ['nullable', 'integer', 'exists:genders,id'],
            'mechanic_type_id' => ['nullable', 'integer', 'exists:mechanic_types,id'],
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $this->authorize('changeRole', [$usuario, $datos['rol']]);

        if ($datos['rol'] === User::ROLE_MECHANIC) {
            if (empty($datos['gender_id']) || empty($datos['mechanic_type_id'])) {
                throw ValidationException::withMessages([
                    'gender_id' => 'Para convertir en mecánico indica género y tipo de mecánico.',
                ]);
            }
            if (Mechanic::where('email', $usuario->email)
                ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $usuario->id))
                ->exists()) {
                throw ValidationException::withMessages([
                    'rol' => 'Ya existe un registro de mecánico con este correo. Revísalo antes de cambiar el rol.',
                ]);
            }
        }

        try {
            DB::transaction(function () use ($usuario, $datos) {
                // Bloquea la fila y re-evalúa la autorización con el rol vigente, no con el leído antes
                // de la transacción. Así dos cambios simultáneos no producen una transición inconsistente.
                $vigente = User::query()->whereKey($usuario->id)->lockForUpdate()->firstOrFail();
                $this->authorize('changeRole', [$vigente, $datos['rol']]);

                if ($datos['rol'] === User::ROLE_MECHANIC) {
                    Mechanic::updateOrCreate(
                        ['user_id' => $vigente->id],
                        [
                            'name' => $vigente->name,
                            'email' => $vigente->email,
                            'gender_id' => $datos['gender_id'],
                            'mechanic_type_id' => $datos['mechanic_type_id'],
                            'commission_rate' => $datos['commission_rate'] ?? 0,
                            'is_active' => true,
                        ],
                    );
                } else {
                    Mechanic::where('user_id', $vigente->id)->update(['is_active' => false]);
                }

                $vigente->update(['role' => $datos['rol']]);
            });
        } catch (UniqueConstraintViolationException) {
            // Solo la colisión esperada de mechanics.user_id (perfil duplicado concurrente).
            // Cualquier otro error SQL sigue su curso normal y no se oculta.
            throw ValidationException::withMessages([
                'rol' => 'Otra operación modificó el perfil de mecánico de esta cuenta. Recarga la página e inténtalo de nuevo.',
            ]);
        }

        CambiarEstadoCuentaAction::cerrarSesiones($usuario);

        return redirect()->route('users.edit', $usuario)->with('success', 'Rol actualizado. La cuenta deberá iniciar sesión de nuevo.');
    }

    public function toggleActive(User $usuario)
    {
        $this->authorize('toggleActive', $usuario);

        $activar = ! $usuario->is_active;
        CambiarEstadoCuentaAction::cambiar($usuario, $activar);

        return back()->with('success', $activar ? 'Cuenta activada.' : 'Cuenta desactivada. Sus sesiones se cerraron.');
    }

    /**
     * Asigna una contraseña nueva que el owner comunica por un medio seguro. Cierra las sesiones de la cuenta.
     * La contraseña nunca se devuelve en la respuesta ni se registra.
     */
    public function resetPassword(Request $request, User $usuario)
    {
        $this->authorize('resetPassword', $usuario);

        $datos = $request->validate([
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $usuario->update(['password' => Hash::make($datos['password'])]);
        CambiarEstadoCuentaAction::cerrarSesiones($usuario);

        return back()->with('success', 'Contraseña restablecida. Compártela por un medio seguro; no volverá a mostrarse.');
    }

    public function destroy(User $usuario)
    {
        $this->authorize('delete', $usuario);

        // Baja lógica: la cuenta con historial conserva órdenes, comisiones y atribuciones.
        if ($usuario->tieneHistorial()) {
            if ($usuario->is_active) {
                CambiarEstadoCuentaAction::cambiar($usuario, false);
            }

            return back()->with('success', 'La cuenta tiene historial: se dio de baja (desactivada) y no se eliminó.');
        }

        DB::transaction(function () use ($usuario) {
            Mechanic::where('user_id', $usuario->id)->delete();
            $usuario->delete();
        });

        CambiarEstadoCuentaAction::cerrarSesiones($usuario);

        return redirect()->route('users.index')->with('success', 'Cuenta eliminada.');
    }

}
