<?php

namespace App\Http\Controllers;

use App\Actions\Usuarios\CambiarEstadoCuentaAction;
use App\Models\Mechanic;
use App\Models\Gender;
use App\Models\MechanicType;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

/**
 * Personal. Las reglas de cuentas viven en UserPolicy y el estado en CambiarEstadoCuentaAction,
 * compartidos con UserController. Este controlador no decide permisos por su cuenta.
 */
class MechanicController extends Controller
{
    public function index()
    {
        $mechanics = Mechanic::with(['gender', 'mechanicType', 'user'])
            ->orderBy('name')
            ->get();

        return Inertia::render('Mechanics/Index', [
            'mechanics' => $mechanics,
        ]);
    }

    public function create()
    {
        return Inertia::render('Mechanics/Create', [
            'genders'       => Gender::all(['id', 'name']),
            'mechanicTypes' => MechanicType::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('createMechanic', User::class);

        $request->validate([
            'name'             => 'required|string|max:100',
            'email'            => 'required|email|unique:users,email|unique:mechanics,email',
            'gender_id'        => 'required|exists:genders,id',
            'mechanic_type_id' => 'required|exists:mechanic_types,id',
            'phone'            => 'nullable|string|max:20',
            'commission_rate'  => 'nullable|numeric|min:0|max:100',
            'role'             => 'nullable|in:mechanic',
            'password'         => ['required', 'confirmed', Password::defaults()],
        ]);

        DB::transaction(function () use ($request) {
            $user = User::create([
                'name'              => $request->name,
                'email'             => $request->email,
                'password'          => Hash::make($request->password),
                'role'              => User::ROLE_MECHANIC,
                'is_active'         => true,
                'email_verified_at' => now(), // Auto-verificado: mecánicos no tienen acceso a email
            ]);

            Mechanic::create([
                'name'             => $request->name,
                'email'            => $request->email,
                'user_id'          => $user->id,
                'gender_id'        => $request->gender_id,
                'mechanic_type_id' => $request->mechanic_type_id,
                'phone'            => $request->phone,
                'commission_rate'  => $request->commission_rate ?? 0,
                'is_active'        => true,
            ]);
        });

        return redirect()->route('mechanics.index')
            ->with('success', 'Personal registrado. Comparte la contraseña inicial por un medio seguro; no volverá a mostrarse.');
    }

    public function edit(Mechanic $mechanic)
    {
        return Inertia::render('Mechanics/Edit', [
            'mechanic'      => $mechanic->load('user'),
            'genders'       => Gender::all(['id', 'name']),
            'mechanicTypes' => MechanicType::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function update(Request $request, Mechanic $mechanic)
    {
        // Editar un perfil enlazado a una cuenta exige la misma política que el módulo de usuarios.
        // Así un admin no puede tocar nombre, correo ni rol de un owner o un admin a través del personal.
        if ($mechanic->user !== null) {
            $this->authorize('update', $mechanic->user);
        }

        $request->validate([
            'name'             => 'required|string|max:100',
            'email'            => 'required|email|unique:mechanics,email,' . $mechanic->id . '|unique:users,email,' . $mechanic->user_id,
            'gender_id'        => 'required|exists:genders,id',
            'mechanic_type_id' => 'required|exists:mechanic_types,id',
            'phone'            => 'nullable|string|max:20',
            'commission_rate'  => 'nullable|numeric|min:0|max:100',
            'role'             => 'nullable|in:mechanic',
            // Contraseña inicial: solo para crear la cuenta de un mecánico que aún no la tiene. Nunca se cambia desde aquí.
            'password'         => $mechanic->user_id ? 'prohibited' : ['nullable', 'confirmed', Password::defaults()],
        ]);

        $cuentaNueva = false;

        DB::transaction(function () use ($request, $mechanic, &$cuentaNueva) {
            // commission_rate es histórico (legacy): solo se toca si llega explícitamente en la petición.
            $datosPerfil = [
                'name'             => $request->name,
                'email'            => $request->email,
                'gender_id'        => $request->gender_id,
                'mechanic_type_id' => $request->mechanic_type_id,
                'phone'            => $request->phone,
            ];
            if ($request->has('commission_rate')) {
                $datosPerfil['commission_rate'] = $request->commission_rate ?? $mechanic->commission_rate;
            }
            $mechanic->update($datosPerfil);

            if ($mechanic->user_id) {
                // Solo nombre y correo. El rol NO se toca aquí: lo gestiona UserController (owner).
                $mechanic->user()->update([
                    'name'  => $request->name,
                    'email' => $request->email,
                ]);
            } elseif (filled($request->password)) {
                // Mecánico legacy sin cuenta: se crea solo si se indica contraseña inicial.
                $user = User::create([
                    'name'              => $request->name,
                    'email'             => $request->email,
                    'password'          => Hash::make($request->password),
                    'role'              => User::ROLE_MECHANIC,
                    'is_active'         => (bool) $mechanic->is_active,
                    'email_verified_at' => now(),
                ]);
                $mechanic->update(['user_id' => $user->id]);
                $cuentaNueva = true;
            }
        });

        return redirect()->route('mechanics.index')
            ->with('success', match (true) {
                $cuentaNueva         => 'Mecánico actualizado. Se creó su cuenta de acceso con la contraseña inicial indicada.',
                ! $mechanic->user_id => 'Mecánico actualizado. Aún no tiene cuenta de acceso: indica una contraseña inicial para crearla.',
                default              => 'Mecánico actualizado.',
            });
    }

    /**
     * Elimina solo si no tiene historial. Con historial se desactiva: se conserva atribución y trazabilidad.
     */
    public function destroy(Mechanic $mechanic)
    {
        $this->authorize('createMechanic', User::class);

        $usuario = $mechanic->user;

        // Dar de baja (con historial) lo puede hacer admin; eliminar la cuenta de acceso, solo el owner.
        if ($this->historialMecanico($mechanic) === [] && $usuario !== null) {
            $this->authorize('delete', $usuario);
        }

        if ($this->historialMecanico($mechanic) !== []) {
            DB::transaction(function () use ($mechanic, $usuario) {
                if ($usuario !== null) {
                    CambiarEstadoCuentaAction::cambiar($usuario, false);
                }
                $mechanic->update(['is_active' => false]);
            });

            return redirect()->route('mechanics.index')
                ->with('success', 'El mecánico tiene historial asociado: se desactivó su acceso y su estado. No se eliminó.');
        }

        DB::transaction(function () use ($mechanic, $usuario) {
            $mechanic->delete();
            if ($usuario !== null && $usuario->role === User::ROLE_MECHANIC) {
                $usuario->delete();
            }
        });

        return redirect()->route('mechanics.index')
            ->with('success', 'Mecánico eliminado correctamente.');
    }

    /** Activa o desactiva al mecánico y su cuenta, sincronizados por la acción compartida. */
    public function toggleActive(Mechanic $mechanic)
    {
        $this->authorize('createMechanic', User::class);

        $usuario = $mechanic->user;
        $activar = ! $mechanic->is_active;

        if ($usuario !== null) {
            $this->authorize('toggleActive', $usuario);
            CambiarEstadoCuentaAction::cambiar($usuario, $activar);
        } else {
            $mechanic->update(['is_active' => $activar]);
        }

        return back()->with('success', $activar ? 'Mecánico activado.' : 'Mecánico desactivado.');
    }

    /**
     * Historial único: el de la cuenta (incluye el del perfil de mecánico enlazado).
     * Sin cuenta, el del perfil. Misma fuente que UserController::destroy.
     */
    private function historialMecanico(Mechanic $mechanic): array
    {
        return $mechanic->user?->historialRelacionado() ?? $mechanic->historialRelacionado();
    }
}
