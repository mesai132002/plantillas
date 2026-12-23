<?php

namespace App\Http\Controllers\Web;

use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Seguridad\Models\Rol;
use App\Domains\Seguridad\Services\Cuentas;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Cuentas, roles y áreas de cada jefe (2026-12-09, A2). Todo con el permiso «usuarios.gestionar» (routes/web.php).
 *
 *   GET  /administracion/cuentas                    lista (busca por nombre o correo)    cuentas.index
 *   GET  /administracion/cuentas/nueva              formulario de alta                   cuentas.create
 *   POST /administracion/cuentas                    alta                                 cuentas.store
 *   GET  /administracion/cuentas/{usuario}/editar   formulario de cambios                cuentas.edit
 *   PUT  /administracion/cuentas/{usuario}          guardar cambios                      cuentas.update
 *   PUT  /administracion/cuentas/{usuario}/contrasena   contraseña nueva para esa cuenta  cuentas.contrasena
 *   POST /administracion/cuentas/{usuario}/temporal     contraseña temporal (se ve una vez)  cuentas.temporal   (2026-12-18, A7b)
 *   PUT  /administracion/cuentas/{usuario}/area         cambiar un área por otra      cuentas.area   (2026-12-22: si se registró mal)
 * 2026-12-18 (A7b): una cuenta puede tener matrícula (entra con ella) y entonces el correo es opcional.
 *
 * Las reglas (candados del superadmin, tokens, bitácora) están en App\Domains\Seguridad\Services\Cuentas.
 */
class CuentasController
{
    public const POR_PAGINA = 25;

    public function index(Request $request): View
    {
        $buscar = trim((string) $request->query('buscar', ''));
        $cuentas = User::with(['roles:id,clave,nombre', 'departamentos:id,clave,nombre'])
            ->when($buscar !== '', function ($q) use ($buscar) {
                $patron = '%'.mb_strtolower($buscar).'%';
                $q->where(fn ($w) => $w->whereRaw('lower(nombre) like ?', [$patron])->orWhereRaw('lower(email) like ?', [$patron])
                    ->orWhereRaw('lower(matricula) like ?', [$patron]));
            })
            ->orderByDesc('activo')->orderBy('nombre')
            ->simplePaginate(self::POR_PAGINA)->withQueryString();

        return view('cuentas.index', ['cuentas' => $cuentas, 'buscar' => $buscar]);
    }

    public function create(): View
    {
        return view('cuentas.formulario', $this->opciones() + ['cuenta' => new User(['activo' => true]), 'rolesCuenta' => [], 'areasCuenta' => []]);
    }

    public function store(Request $request, Cuentas $cuentas): RedirectResponse
    {
        $d = $this->validar($request, null);
        $u = $cuentas->crear($d, $d['roles'] ?? [], $this->areas($d));

        return redirect()->route('cuentas.edit', $u)->with('estado', 'Cuenta creada: '.($u->email ?? $u->matricula).'.');
    }

    public function edit(User $usuario): View
    {
        $areas = $usuario->departamentos()->get()->mapWithKeys(fn ($d) => [$d->id => (bool) $d->pivot->puede_capturar])->all();

        return view('cuentas.formulario', $this->opciones(array_keys($areas)) + [
            'cuenta' => $usuario,
            'rolesCuenta' => $usuario->roles()->pluck('roles.id')->all(),
            'areasCuenta' => $areas,
            'atiende' => $usuario->departamentos()->with('direccion:id,nombre')->orderBy('nombre')->get(),
        ]);
    }

    /** «Área a cargo»: cambia el área mal registrada por la correcta (area_de vacía = asignarle una). */
    public function area(Request $request, User $usuario, Cuentas $cuentas): RedirectResponse
    {
        $d = $request->validate([
            'area_de' => 'nullable|integer',
            'area_a' => ['required', 'integer', Rule::exists('departamentos', 'id')->where('nivel', Departamento::AREA)->where('activo', true)],
        ], ['area_a.required' => 'Elige el área correcta.', 'area_a.exists' => 'Esa área no existe o ya no está activa.']);
        $cuentas->cambiarArea($usuario, isset($d['area_de']) ? (int) $d['area_de'] : null, (int) $d['area_a']);

        return redirect()->route('cuentas.edit', $usuario)
            ->with('estado', $usuario->nombre.' ahora atiende '.Departamento::whereKey($d['area_a'])->value('nombre').'.');
    }

    public function update(Request $request, User $usuario, Cuentas $cuentas): RedirectResponse
    {
        $d = $this->validar($request, $usuario);
        $cuentas->actualizar($usuario, $d, $d['roles'] ?? [], $this->areas($d), $request->user());

        return redirect()->route('cuentas.edit', $usuario)->with('estado', 'Cambios guardados.');
    }

    public function contrasena(Request $request, User $usuario, Cuentas $cuentas): RedirectResponse
    {
        $d = $request->validate(['password' => ['required', 'confirmed', Password::min(12)]]);
        $cuentas->restablecerContrasena($usuario, $d['password']);

        return redirect()->route('cuentas.edit', $usuario)
            ->with('estado', 'Contraseña nueva guardada. Dásela a la persona por un medio seguro; sus tokens de la API se borraron.');
    }

    /** Contraseña temporal: se enseña UNA vez en esta respuesta (no se guarda en la sesión ni en la bitácora). */
    public function temporal(Request $request, User $usuario, Cuentas $cuentas): View
    {
        $clave = $cuentas->contrasenaTemporal($usuario, $request->user());

        return view('cuentas.temporal', ['cuenta' => $usuario, 'clave' => $clave, 'volver' => route('cuentas.edit', $usuario)]);
    }

    private function validar(Request $request, ?User $usuario): array
    {
        $reglas = [
            'nombre' => 'required|string|max:255',
            'email' => ['nullable', 'required_without:matricula', 'email', 'max:255', Rule::unique('usuarios', 'email')->ignore($usuario?->id)],
            'matricula' => ['nullable', 'string', 'max:30', Rule::unique('usuarios', 'matricula')->ignore($usuario?->id)],
            'activo' => 'required|boolean',
            'roles' => 'array',
            'roles.*' => 'integer|exists:roles,id',
            'areas' => 'array',
            'areas.*' => 'integer|exists:departamentos,id',
            'captura' => 'array',
            'captura.*' => 'integer',
        ];
        if (! $usuario) {
            $reglas['password'] = ['required', 'confirmed', Password::min(12)];
        }
        $request->merge(['email' => filled($request->input('email')) ? mb_strtolower(trim((string) $request->input('email'))) : null,
            'matricula' => filled($request->input('matricula')) ? trim((string) $request->input('matricula')) : null]);

        return $request->validate($reglas, ['email.required_without' => 'Pon el correo o la matrícula: con uno de los dos se entra.']);
    }

    /** areas[] = ids marcados; captura[] = de esos, los que además pueden capturar → [id => bool]. */
    private function areas(array $d): array
    {
        $captura = array_map('intval', $d['captura'] ?? []);
        $areas = [];
        foreach ($d['areas'] ?? [] as $id) {
            $areas[(int) $id] = in_array((int) $id, $captura, true);
        }
        ksort($areas);

        return $areas;
    }

    /** Roles y áreas para el formulario: las áreas activas y, aunque ya no estén activas, las que la cuenta ya tiene. */
    private function opciones(array $yaAsignadas = []): array
    {
        $departamentos = Departamento::areas()->with('direccion:id,nombre')
            ->where(fn ($q) => $q->where('activo', true)->orWhereIn('id', $yaAsignadas))
            ->orderBy('nombre')->get(['id', 'direccion_id', 'clave', 'nombre', 'activo']);

        return [
            'roles' => Rol::orderBy('nombre')->get(['id', 'clave', 'nombre', 'descripcion']),
            // Primero las que ya atiende: con ~80 áreas, si no, hay que buscarlas en la lista.
            'departamentos' => $departamentos->sortByDesc(fn ($d) => in_array($d->id, $yaAsignadas, true))->values(),
            'areasAgrupadas' => $departamentos->where('activo', true)->reject(fn ($d) => in_array($d->id, $yaAsignadas, true))
                ->groupBy(fn ($d) => $d->direccion?->nombre ?? 'Sin dirección')->sortKeys()->map(fn ($g) => $g->pluck('nombre', 'id')->all())->all(),
        ];
    }
}
