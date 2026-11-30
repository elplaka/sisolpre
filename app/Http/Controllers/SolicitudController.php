<?php

namespace App\Http\Controllers;

use App\Models\CatalogoTramite;
use Illuminate\Http\Request;
use App\Models\Solicitud;
use App\Models\EstatusSolicitud;
use App\Models\Localidad;
use App\Models\Periodo;
use App\Models\Area;
use App\Models\Solicitante;
use App\Models\ConfiguracionUsuario;
use Inertia\Inertia;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Facades\Log;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use App\Mail\SolicitudMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use App\Helpers\SettingsHelper;
use App\Models\DomicilioNotificacion;
use Illuminate\Database\QueryException;
use Throwable;

class SolicitudController extends Controller
{

    public function rangoFechasUsuario()
    {
        $idUser = auth()->id();

        $configuracionUsuario = ConfiguracionUsuario::where(
            'id_user',
            $idUser
        )->first();

        $idRangoFechasIngreso = $configuracionUsuario?->id_rango_fecha_busqueda ?? 2;

        [$fechaInicio, $fechaFin] = $this->regresaRangoFecha(
            (int) $idRangoFechasIngreso
        );

        return response()->json([
            'success' => true,
            'idRangoFecha' => (int) $idRangoFechasIngreso,
            'fechaIngresoInicio' => $fechaInicio,
            'fechaIngresoFin' => $fechaFin,
        ]);
    }

    public function nueva()
    {
        $userAuth = Auth::user();

        return Inertia::render('Solicitudes/FormularioLink', [
            'nuevaSolicitud' => true,
            'solicitudSeleccionada' => null,
            'userAuth' => $userAuth,
            'estatusList' => EstatusSolicitud::orderBy('id', 'asc')->get(),
            'areasList' => Area::orderBy('nombre', 'asc')->get(),
            'localidadesList' => Localidad::orderBy('nombre', 'asc')->get()
        ]);
    }

    public function editar(Request $request)
    {
        $userAuth = Auth::user();

        $idSolicitud = $request->input('id_solicitud');

        $solicitud = Solicitud::with('solicitante', 'area', 'estatus', 'user', 'solicitante.localidad')->findOrFail($idSolicitud);

        return Inertia::render('Solicitudes/FormularioLink', [
            'nuevaSolicitud' => false,
            'solicitudSeleccionada' => $solicitud,
            'userAuth' => $userAuth,
            'estatusList' => EstatusSolicitud::orderBy('id', 'asc')->get(),
            'areasList' => Area::orderBy('nombre', 'asc')->get(),
            'localidadesList' => Localidad::orderBy('nombre', 'asc')->get()
        ]);
    }

    public function buscarSolicitante(Request $request)
    {
        $nombre = $request->input('nombre');
        $apellidos = $request->input('apellidos');
        $curp = $request->input('curp');
        $telefono = $request->input('numero_telefonico');
        $id_localidad = $request->input('id_localidad');

        $query = Solicitante::with('localidad');

        $noVacios = 0;

        // Solo se filtra si el campo trae texto real
        if (!empty(trim($nombre))) {
            $query->where('nombre', 'LIKE', "%{$nombre}%");
            $noVacios++;
        }

        if (!empty(trim($apellidos))) {
            $query->where('apellidos', 'LIKE', "%{$apellidos}%");
            $noVacios++;
        }

        if (!empty(trim($curp))) {
            $query->where('curp', 'LIKE', "%{$curp}%");
            $noVacios++;
        }

        if (!empty(trim($telefono))) {
            $query->where('numero_telefonico', 'LIKE', "%{$telefono}%");
            $noVacios++;
        }

        // dd($request->all(), $noVacios);

        if (!empty(trim($id_localidad)) && $noVacios >= 3) {
            // dd('entro');
            $query->where('id_localidad', "{$id_localidad}");
        }

        // Si absolutamente todos los campos están vacíos, devolvemos vacío
        if (empty(trim($nombre)) && empty(trim($apellidos)) && empty(trim($curp)) && empty(trim($telefono)) && empty(trim($id_localidad))) {
            return response()->json([]);
        }

        return response()->json($query->limit(10)->get());
    }


    public function regresaRangoFecha(int $idRangoFecha)
    {
        // --- Definir los rangos de fechas predefinidos ---
        // Estas funciones anónimas encapsulan la lógica de cálculo para cada rango.
        // Los IDs y su lógica DEBEN coincidir con tus shortcuts del frontend y los datos del seeder.

        $periodoId = SettingsHelper::get('periodo_actual');

        // Usar el ID para buscar el objeto completo
        $periodoActual = Periodo::find($periodoId);

        // dd($idRangoFecha);

        $predefinedRanges = [
            1 => function () { // Hoy
                return [Carbon::today(), Carbon::today()];
            },
            2 => function () { // Año Calendario Actual (1 de enero a 31 de diciembre)
                return [Carbon::today()->startOfYear(), Carbon::today()->endOfYear()];
            },
            3 => function () { // Año Calendario Anterior (Todo el año pasado)
                return [Carbon::today()->subYear()->startOfYear(), Carbon::today()->subYear()->endOfYear()];
            },
            4 => function () use ($periodoActual) { // Año de Gobierno Actual (Dinámico basado en el periodo)
                $today = Carbon::today();
                list($baseYear, $baseMonth, $baseDay) = explode('-', $periodoActual->inicio);

                $currentYear = $today->year;
                // Si el día de hoy aún no alcanza el mes/día de inicio de gobierno en este año, restamos uno
                if ($today->month < (int)$baseMonth || ($today->month === (int)$baseMonth && $today->day < (int)$baseDay)) {
                    $currentYear--;
                }

                $start = Carbon::createFromDate($currentYear, (int)$baseMonth, (int)$baseDay);
                $end = (clone $start)->addYear()->subDay(); // Termina el 31 de octubre

                return [$start, $end];
            },
            5 => function () use ($periodoActual) { // Año de Gobierno Anterior
                $today = Carbon::today();
                list($baseYear, $baseMonth, $baseDay) = explode('-', $periodoActual->inicio);

                $currentYear = $today->year;
                if ($today->month < (int)$baseMonth || ($today->month === (int)$baseMonth && $today->day < (int)$baseDay)) {
                    $currentYear--;
                }

                // Retrocedemos un año adicional respecto al año de gobierno actual
                $prevYear = $currentYear - 1;

                $start = Carbon::createFromDate($prevYear, (int)$baseMonth, (int)$baseDay);
                $end = (clone $start)->addYear()->subDay();

                return [$start, $end];
            },
            6 => function () { // Semana Actual
                return [Carbon::today()->startOfWeek(), Carbon::today()->endOfWeek()];
            },
            7 => function () { // Semana Anterior
                return [Carbon::today()->subWeek()->startOfWeek(), Carbon::today()->subWeek()->endOfWeek()];
            },
            8 => function () { // Mes Actual
                return [Carbon::today()->startOfMonth(), Carbon::today()->endOfMonth()];
            },
            9 => function () { // Mes Anterior
                return [Carbon::today()->subMonth()->startOfMonth(), Carbon::today()->subMonth()->endOfMonth()];
            },
            99 => function () { // Custom
                return [Carbon::today()->startOfMonth(), Carbon::today()];
            },
        ];

        // Asegúrate de que el ID exista en tus rangos predefinidos, si no, usa el ID por defecto.
        if (!isset($predefinedRanges[$idRangoFecha])) {
            $idRangoFecha = 99; // Fallback al ID por defecto (Mes Actual)
        }

        // Ejecuta la función asociada al ID para obtener los objetos Carbon
        list($fechaInicioCarbon, $fechaFinCarbon) = $predefinedRanges[$idRangoFecha]();

        // Regresa las fechas formateadas como strings 'YYYY-MM-DD'
        return [$fechaInicioCarbon->toDateString(), $fechaFinCarbon->toDateString()];
    }


    public function obtenerEstatus($solicitudesFiltradasIds)
    {
        return EstatusSolicitud::where('activo', true)
            ->get()
            ->map(function ($estatus) use ($solicitudesFiltradasIds) {
                $conteo = DB::table('solicitudes')
                    ->where('id_estatus', $estatus->id)
                    ->whereIn('id', $solicitudesFiltradasIds)
                    ->count();

                return [
                    'id' => $estatus->id,
                    'nombre' => $estatus->nombre,
                    'color' => $estatus->color,
                    'count' => $conteo,
                ];
            });
    }

    private function obtenerDatosRangoFechasUsuario()
    {
        $idUser = auth()->id();

        $configuracionUsuario = ConfiguracionUsuario::where('id_user', $idUser)->first();

        $idRangoFechasIngreso = $configuracionUsuario?->id_rango_fecha_busqueda ?? 3;

        [$fechaInicio, $fechaFin] = $this->regresaRangoFecha((int) $idRangoFechasIngreso);

        return [
            'success' => true,
            'idRangoFecha' => (int) $idRangoFechasIngreso,
            'fechaIngresoInicio' => $fechaInicio,
            'fechaIngresoFin' => $fechaFin,
        ];
    }


    public function index(Request $request)
    {
        // Log::info($request->all());

        $localidades = Localidad::orderBy('nombre', 'asc')->get();
        $userAuth = Auth::user();

        $idUsuario = Auth::id();
        $config = ConfiguracionUsuario::where('id_user', $idUsuario)->first();

        $paramsEmpty = false;

        if (empty($request->all())) {
            $paramsEmpty = true;
            $idRangoFechasIngresoQuery = $config->id_rango_fecha_busqueda;
            $rangoFechaIngreso = $this->regresaRangoFecha($idRangoFechasIngresoQuery);
            $fechaIngresoInicioQuery = $rangoFechaIngreso[0];
            $fechaIngresoFinQuery = $rangoFechaIngreso[1];

            $request->merge([
                'fechaIngresoInicioQuery' => $request->input('fechaIngresoInicioQuery') ?: $rangoFechaIngreso[0],
                'fechaIngresoFinQuery' => $request->input('fechaIngresoFinQuery') ?: $rangoFechaIngreso[1],
            ]);
        } else {
            $fechaIngresoInicioQuery =  $request->input('fechaIngresoInicioQuery');
            $fechaIngresoFinQuery =  $request->input('fechaIngresoFinQuery');
            $fechaAceptacionInicioQuery = $request->input('fechaAceptacionInicioQuery');
            $fechaAceptacionFinQuery =  $request->input('fechaAceptacionFinQuery');
        }

        $estatusQuery = $request->input('estatusQuery') ? $request->input('estatusQuery') : "todas";
        $tipoApoyoQuery = $request->input('tipoApoyoQuery') ? $request->input('tipoApoyoQuery') : null;
        $desdeSideBar = filter_var($request->input('desdeSideBar'), FILTER_VALIDATE_BOOLEAN);
        $sortCriteriaQuery = $request->input('sortCriteriaQuery') ? $request->input('sortCriteriaQuery') : 'fecha_asc';
        $page = (int) $request->input('page', 1);

        if (!$paramsEmpty) {
            if ($config) {
                if ($request->boolean('desdeSideBar')) {

                    // Llamamos directamente a tu método interno
                    $datosRango = $this->obtenerDatosRangoFechasUsuario();

                    $fechaIngresoInicioQuery = $datosRango['fechaIngresoInicio'];
                    $fechaIngresoFinQuery = $datosRango['fechaIngresoFin'];
                    $idRangoFechasIngresoQuery = $datosRango['idRangoFecha'];
                } else {
                    $rangoFechasIngresoManual = filter_var($request->input('rangoFechasIngresoManual'), FILTER_VALIDATE_BOOLEAN);

                    if ($rangoFechasIngresoManual) {
                        if (empty($fechaAceptacionInicioQuery) || is_null($fechaAceptacionInicioQuery) || !$fechaAceptacionInicioQuery) {
                            $idRangoFechasIngresoQuery = 99;

                            $config->id_rango_fecha_busqueda = $idRangoFechasIngresoQuery;
                            $config->save();
                        } else {
                            $fechaIngresoInicioQuery =  null;
                            $fechaIngresoFinQuery =  null;
                        }
                    } else {
                        if (empty($fechaAceptacionInicioQuery) || is_null($fechaAceptacionInicioQuery || !$fechaAceptacionInicioQuery)) {
                            $idRangoFechasIngresoQuery = $request->input('idRangoFechasIngresoQuery') ?
                                $request->input('idRangoFechasIngresoQuery') :
                                $config->id_rango_fecha_busqueda;

                            $rangoFechaIngreso = $this->regresaRangoFecha($idRangoFechasIngresoQuery);

                            $fechaIngresoInicioQuery = $rangoFechaIngreso[0];
                            $fechaIngresoFinQuery = $rangoFechaIngreso[1];

                            $config->id_rango_fecha_busqueda = $idRangoFechasIngresoQuery;
                            $config->save();
                        } else {
                            $fechaIngresoInicioQuery =  null;
                            $fechaIngresoFinQuery =  null;
                        }
                    }

                    if (empty($fechaIngresoInicioQuery) || is_null($fechaIngresoInicioQuery)) {
                        $rangoFechasAceptacionManual = filter_var($request->input('rangoFechasAceptacionManual'), FILTER_VALIDATE_BOOLEAN);

                        if ($rangoFechasAceptacionManual) {
                            $fechaAceptacionInicioQuery =  $request->input('fechaAceptacionInicioQuery');
                            $fechaAceptacionFinQuery =  $request->input('fechaAceptacionFinQuery');
                            $idRangoFechasAceptacionQuery = 99;
                            $config->id_rango_fecha_busqueda = $idRangoFechasAceptacionQuery;
                            $config->save();
                        } else {
                            $idRangoFechasAceptacionQuery = $request->input('idRangoFechasAceptacionQuery') ?
                                $request->input('idRangoFechasAceptacionQuery') :
                                $config->id_rango_fecha_busqueda;
                            $rangoFechaAceptacion = $this->regresaRangoFecha($idRangoFechasAceptacionQuery);
                            $fechaAceptacionInicioQuery = $rangoFechaAceptacion[0];
                            $fechaAceptacionFinQuery = $rangoFechaAceptacion[1];
                            $config->id_rango_fecha_busqueda = $idRangoFechasAceptacionQuery;
                            $config->save();
                        }
                    }
                }
            } else {
                $fechaIngresoInicioQuery = Carbon::today()->toDateString();
                $fechaIngresoFinQuery = Carbon::today()->toDateString();

                $idRangoFechasIngresoQuery = 1;

                $fechaAceptacionInicioQuery = Carbon::today()->toDateString();
                $fechaAceptacionFinQuery = Carbon::today()->toDateString();

                $idRangoFechasAceptacionQuery = 1;

                ConfiguracionUsuario::create([
                    'id_user' => $idUsuario,
                    'id_rango_fecha_busqueda' => 1,
                ]);
            }
        }

        // dd($fechaIngresoInicioQuery, $fechaIngresoFinQuery);

        // Obtener el ID del periodo actual
        $periodoId = SettingsHelper::get('periodo_actual');

        // Usar el ID para buscar el objeto completo
        $periodoActual = Periodo::find($periodoId);

        $query = Solicitud::with('solicitante', 'localidad_beneficiada', 'area', 'estatus', 'user', 'solicitante.localidad');

        // Si viene del sidebar o si los campos de fecha están llenos, aplicamos el filtro de rango
        if ($desdeSideBar || ($request->filled('fechaIngresoInicioQuery') && $request->filled('fechaIngresoFinQuery'))) {
            $query->whereBetween('fecha', [
                $fechaIngresoInicioQuery,
                $fechaIngresoFinQuery
            ]);
        }

        if ($request->filled('searchQuery')) {
            $texto = trim($request->input('searchQuery'));

            $query->where(function ($q) use ($texto) {

                $q->where('id', 'like', "%{$texto}%")
                    ->orWhere('peticion', 'like', "%{$texto}%")

                    ->orWhereHas('solicitante', function ($subQuery) use ($texto) {
                        $subQuery->where('nombre', 'like', "%{$texto}%")
                            ->orWhere('apellidos', 'like', "%{$texto}%");
                    });
            });

            if (ctype_digit($texto)) {

                // ==========================================
                // BÚSQUEDA POR ID
                // ==========================================

                $query->orderByRaw(
                    'CASE
                WHEN id = ? THEN 0
                WHEN id LIKE ? THEN 1
                ELSE 2
                END ASC',
                    [
                        (int) $texto,
                        "{$texto}%",
                    ]
                );

                $query->orderBy('id', 'asc');
            } else {

                // ==========================================
                // BÚSQUEDA POR NOMBRE / APELLIDOS
                // ==========================================

                $query->orderByRaw("
            CASE

                -- 1. El nombre comienza con el texto
                --    JOSE LUIS
                --    JOSE ANTONIO
                WHEN EXISTS (
                    SELECT 1
                    FROM solicitantes AS s1
                    WHERE s1.id = solicitudes.id_solicitante
                      AND s1.nombre LIKE ?
                ) THEN 1

                -- 2. El apellido comienza con el texto
                --    HERNANDEZ PEREZ
                --    HERNANDEZ GARCIA
                WHEN EXISTS (
                    SELECT 1
                    FROM solicitantes AS s2
                    WHERE s2.id = solicitudes.id_solicitante
                      AND s2.apellidos LIKE ?
                ) THEN 2

                -- 3. El texto aparece después en el nombre
                --    MIGUEL JOSE
                --    HECTOR JOSE
                WHEN EXISTS (
                    SELECT 1
                    FROM solicitantes AS s3
                    WHERE s3.id = solicitudes.id_solicitante
                      AND s3.nombre LIKE ?
                ) THEN 3

                -- 4. El texto aparece después en los apellidos
                --    GARCIA HERNANDEZ
                --    PEREZ HERNANDEZ
                WHEN EXISTS (
                    SELECT 1
                    FROM solicitantes AS s4
                    WHERE s4.id = solicitudes.id_solicitante
                      AND s4.apellidos LIKE ?
                ) THEN 4

                ELSE 5
            END ASC
        ", [
                    "{$texto}%",
                    "{$texto}%",
                    "% {$texto}%",
                    "% {$texto}%",
                ]);

                // Orden alfabético general del nombre
                $query->orderByRaw("
            (
                SELECT s5.nombre
                FROM solicitantes AS s5
                WHERE s5.id = solicitudes.id_solicitante
                LIMIT 1
            ) ASC
        ");

                // Después apellidos
                $query->orderByRaw("
            (
                SELECT s6.apellidos
                FROM solicitantes AS s6
                WHERE s6.id = solicitudes.id_solicitante
                LIMIT 1
            ) ASC
        ");
            }
        }

        if (!empty($request->input('areasQuery'))) {
            $query->whereIn('id_area', $request->input('areasQuery'));
        }

        $localidadesQ = array_map('intval', array_filter((array) $request->input('localidadesQuery', [])));

        if (!empty($localidadesQ)) {
            $tipoLocalidad = in_array(
                $request->input('tipoLocalidadQuery', $request->input('tipo_localidad')),
                ['beneficiada', 'solicitante', 'ambas']
            )
                ? $request->input('tipoLocalidadQuery', $request->input('tipo_localidad'))
                : 'beneficiada';

            $query->where(function ($subQuery) use ($localidadesQ, $tipoLocalidad) {
                if ($tipoLocalidad === 'beneficiada') {
                    // Ajusta 'id_localidad_beneficiada' si tu FK en `solicitudes` tiene otro nombre
                    $subQuery->whereIn('id_localidad_beneficiada', $localidadesQ);
                } elseif ($tipoLocalidad === 'solicitante') {
                    $subQuery->whereHas('solicitante', function ($q) use ($localidadesQ) {
                        // Ajusta 'id_localidad' si tu FK en `solicitantes` tiene otro nombre
                        $q->whereIn('id_localidad', $localidadesQ);
                    });
                } else {
                    // 'ambas'
                    $subQuery->whereIn('id_localidad_beneficiada', $localidadesQ)
                        ->orWhereHas('solicitante', function ($q) use ($localidadesQ) {
                            $q->whereIn('id_localidad', $localidadesQ);
                        });
                }
            });
        }

        // 1. Contadores de ESTATUS (respeta filtros base, no el estatus seleccionado)
        $estatusFiltro = $request->input('estatusQuery');
        $tieneEstatus = $request->filled('estatusQuery') && $estatusFiltro !== 'todas';

        $idStatus = $tieneEstatus
            ? match ($estatusFiltro) {
                'enTramite'      => 1,
                'aprobadas'      => 2,
                'apoyoEntregado' => 3,
                'canceladas'     => 4,
                default          => null,
            }
            : null;

        $tieneTipoApoyo = $request->filled('tipoApoyoQuery')
            && $request->input('tipoApoyoQuery') !== null
            && $tipoApoyoQuery !== null;

        // 1. Contadores de ESTATUS: respeta tipoApoyoQuery si está activo
        $queryEstatus = clone $query;
        if ($tieneTipoApoyo) {
            $queryEstatus->where('id_tipo_apoyo', $tipoApoyoQuery);
        }

        // Base con fechas + localidad (y estatus si aplica) para comprobar disponibilidad del tipo de apoyo
        $queryBaseTipoApoyo = clone $query;
        if ($idStatus !== null) {
            $queryBaseTipoApoyo->where('id_estatus', $idStatus);
        }

        $conteoTipoSeleccionado = match ((int) $tipoApoyoQuery) {
            1 => (clone $queryBaseTipoApoyo)->where('id_tipo_apoyo', 1)->count(),
            2 => (clone $queryBaseTipoApoyo)->where('id_tipo_apoyo', 2)->count(),
            default => null,
        };

        // Si el tipo de apoyo seleccionado tiene 0 registros en este cruce, se limpia antes de calcular totales
        if ($conteoTipoSeleccionado === 0) {
            $tipoApoyoQuery = null;
        }

        $tieneTipoApoyo = $tipoApoyoQuery !== null && $tipoApoyoQuery !== '';

        // 1. Contadores de ESTATUS: ya usa $tipoApoyoQuery actualizado (null si se limpió)
        $queryEstatus = clone $query;
        if ($tieneTipoApoyo) {
            $queryEstatus->where('id_tipo_apoyo', $tipoApoyoQuery);
        }

        $totalesEstatusQuery = [
            'todas'          => (clone $queryEstatus)->count(),
            'enTramite'      => (clone $queryEstatus)->where('id_estatus', 1)->count(),
            'aprobadas'      => (clone $queryEstatus)->where('id_estatus', 2)->count(),
            'apoyoEntregado' => (clone $queryEstatus)->where('id_estatus', 3)->count(),
            'canceladas'     => (clone $queryEstatus)->where('id_estatus', 4)->count(),
        ];



        $clavePorIdStatus = [
            1 => 'enTramite',
            2 => 'aprobadas',
            3 => 'apoyoEntregado',
            4 => 'canceladas',
        ];

        $claveActual = $clavePorIdStatus[(int) $idStatus] ?? null;

        if ($claveActual !== null && ($totalesEstatusQuery[$claveActual] ?? 0) === 0) {
            $idStatus = null;
            $estatusFiltro = 'todas';
            $estatusQuery = 'todas';
            $tieneEstatus = false;
        }

        // 2. Contadores de TIPO DE APOYO: respeta estatusQuery si está activo
        $queryTipoApoyo = clone $query;
        if ($idStatus !== null) {
            $queryTipoApoyo->where('id_estatus', $idStatus);
        }

        // 1. Revisa qué trae $query justo antes de clonar para $queryTipoApoyo

        $totalesTipoApoyoQuery = [
            'todas'    => (clone $queryTipoApoyo)->count(),
            'efectivo' => (clone $queryTipoApoyo)->where('id_tipo_apoyo', 1)->count(),
            'especie'  => (clone $queryTipoApoyo)->where('id_tipo_apoyo', 2)->count(),
        ];

        $clavePorTipoApoyo = [
            1 => 'efectivo',
            2 => 'especie',
        ];

        $claveTipoApoyo = $clavePorTipoApoyo[(int) $tipoApoyoQuery] ?? null;

        if ($claveTipoApoyo !== null && ($totalesTipoApoyoQuery[$claveTipoApoyo] ?? 0) === 0) {
            $tipoApoyoQuery = null;
            $tieneTipoApoyo = false;
        }

        // 3. Consulta principal ($query): aplica ambos filtros
        if ($idStatus !== null) {
            $query->where('id_estatus', $idStatus);
        }

        if ($tieneTipoApoyo) {
            $query->where('id_tipo_apoyo', $tipoApoyoQuery);
        }

        switch ($sortCriteriaQuery) {
            case 'fecha_desc':
                $query->orderBy('solicitudes.fecha', 'desc');
                break;
            case 'fecha_asc':
                $query->orderBy('solicitudes.fecha', 'asc');
                break;

            case 'solicitante_asc':
                $query->select('solicitudes.*')
                    ->join('solicitantes as s_sort', 's_sort.id', '=', 'solicitudes.id_solicitante')
                    ->orderBy('s_sort.nombre', 'asc')
                    ->orderBy('s_sort.apellidos', 'asc');
                break;
            case 'solicitante_desc':
                $query->select('solicitudes.*')
                    ->join('solicitantes as s_sort', 's_sort.id', '=', 'solicitudes.id_solicitante')
                    ->orderBy('s_sort.nombre', 'desc')
                    ->orderBy('s_sort.apellidos', 'desc');
                break;

            case 'area_asc':
                $query->select('solicitudes.*')
                    ->join('areas as a_sort', 'a_sort.id', '=', 'solicitudes.id_area')
                    ->orderBy('a_sort.nombre', 'asc');
                break;
            case 'area_desc':
                $query->select('solicitudes.*')
                    ->join('areas as a_sort', 'a_sort.id', '=', 'solicitudes.id_area')
                    ->orderBy('a_sort.nombre', 'desc');
                break;

            default:
                $query->orderBy('solicitudes.created_at', 'desc');
                break;
        }


        // Paginación
        $solicitudes = $query->paginate(8);

        $totalSolicitudes = Solicitud::count();


        // dd($fechaIngresoInicioQuery, $fechaIngresoFinQuery, $idRangoFechasIngresoQuery);

        // Log::info($totalesEstatusQuery);
        // Log::info($fechaIngresoFinQuery);
        // Log::info((int) $idRangoFechasIngresoQuery);

        // $datosVista = [
        //     'userAuth' => $userAuth,
        //     'periodoActual' => $periodoActual,
        //     'solicitudes' => $solicitudes,
        //     'totalesEstatusQuery' => $totalesEstatusQuery,
        //     'totalesTipoApoyoQuery' => $totalesTipoApoyoQuery,
        //     'localidadesList' => $localidades,
        //     'areasList' => Area::orderBy('nombre', 'asc')->get(),
        //     'estatusList' => EstatusSolicitud::orderBy('id', 'asc')->get(),
        //     'searchQuery' => $request->input('searchQuery'),
        //     'fechaIngresoInicioQuery' => $fechaIngresoInicioQuery,
        //     'fechaIngresoFinQuery' => $fechaIngresoFinQuery,
        //     'rangoFechasIngresoManual' => $request->boolean('rangoFechasIngresoManual'),
        //     'idRangoFechasIngresoQuery' => (int) $idRangoFechasIngresoQuery,
        //     'estatusQuery' => $estatusQuery,
        //     'tipoApoyoQuery' => $tipoApoyoQuery,
        //     'areasQuery' => $request->input('areasQuery'),
        //     'sortCriteriaQuery' => $request->input('sortCriteriaQuery'),
        //     'totalSolicitudes' => $totalSolicitudes,
        //     'desdeSideBar' => $desdeSideBar,
        //     'page' => $page,
        // ];

        // dd($tipoApoyoQuery);

        return Inertia::render('Solicitudes/Index', [
            'userAuth' => $userAuth,
            'periodoActual' => $periodoActual,
            'solicitudes' => $solicitudes,
            'totalesEstatusQuery' => $totalesEstatusQuery,
            'totalesTipoApoyoQuery' => $totalesTipoApoyoQuery,
            'localidadesList' => $localidades,
            'areasList' => Area::orderBy('nombre', 'asc')->get(),
            'estatusList' => EstatusSolicitud::orderBy('id', 'asc')->get(),
            'searchQuery' => $request->input('searchQuery'),
            'fechaIngresoInicioQuery' => $fechaIngresoInicioQuery,
            'fechaIngresoFinQuery' => $fechaIngresoFinQuery,
            'rangoFechasIngresoManual' => $request->boolean('rangoFechasIngresoManual'),
            'idRangoFechasIngresoQuery' => (int) $idRangoFechasIngresoQuery,
            'estatusQuery' => $estatusQuery,
            'tipoApoyoQuery' => $tipoApoyoQuery,
            'areasQuery' => $request->input('areasQuery'),
            'sortCriteriaQuery' => $request->input('sortCriteriaQuery'),
            'totalSolicitudes' => $totalSolicitudes,
            'desdeSideBar' => $desdeSideBar,
            'page' => $page
        ]);
    }


    public function store(Request $request)
    {
        // 1. Validación de los campos entrantes
        $validatedData = $request->validate([
            'solicitante_curp' => [
                'nullable',
                'string',
                'size:18',
                'regex:/^([A-Z][AEIOUX][A-Z]{2}\d{2}(?:0[1-9]|1[0-2])(?:0[1-9]|[12]\d|3[01])[HM](?:AS|B[CS]|C[CLMSH]|D[FG]|G[TR]|HG|JC|M[CNS]|N[ETL]|OC|PL|Q[TR]|S[PLR]|T[CSL]|VZ|YN|ZS)[B-DF-HJ-NP-TV-Z]{3}[A-Z\d])(\d)$/'
            ],
            'solicitante_nombre' => 'required|string|max:35',
            'solicitante_apellidos' => 'required|string|max:60',
            'solicitante_numero_telefonico' => 'nullable|string|digits:10',
            'solicitante_id_localidad' => 'required|exists:localidades,id',
            'peticion' => 'required|string|max:255',
            'cantidad_aprobada' => 'nullable|numeric|decimal:0,2|min:0.01|max:99999999.99',
            'observaciones' => 'nullable|string|max:255',

        ], [
            // Mensajes personalizados para el CURP
            'solicitante_curp.size' => 'El CURP debe contener exactamente 18 caracteres.',
            'solicitante_curp.regex' => 'La estructura o formato del CURP no es válida.',

            // Mensajes para el nombre
            'solicitante_nombre.required' => 'El nombre del solicitante es obligatorio.',
            'solicitante_nombre.max' => 'El nombre no puede tener más de 35 caracteres.',

            // Mensajes para los apellidos
            'solicitante_apellidos.required' => 'Los apellidos del solicitante son obligatorios.',
            'solicitante_apellidos.max' => 'Los apellidos no pueden tener más de 60 caracteres.',

            // Mensajes para el teléfono
            'solicitante_numero_telefonico.digits' => 'El número telefónico debe contener exactamente 10 dígitos.',

            // Mensajes para la localidad
            'solicitante_id_localidad.required' => 'Debe seleccionar una localidad.',
            'solicitante_id_localidad.exists' => 'La localidad seleccionada no es válida.',

            'peticion.required' => 'Debes escribir una petición.',
            'peticion.max' => 'La petición no puede tener más de 255 caracteres.',

            'cantidad_aprobada.numeric' => 'La cantidad aprobada debe ser un número.',
            'cantidad_aprobada.decimal' => 'La cantidad aprobada puede tener máximo 2 decimales.',
            'cantidad_aprobada.min' => 'La cantidad aprobada debe ser mayor a 0.',
            'cantidad_aprobada.max' => 'La cantidad aprobada no puede exceder $99,999.99.',

            'observaciones.max' => 'Las observaciones no pueden tener más de 255 caracteres.',
        ]);

        // 2. Extracción de los datos del solicitante
        try {
            $solicitud = DB::transaction(function () use ($request) {

                // 1. Preparamos y buscamos/creamos al solicitante
                $datosSolicitante = [
                    'curp' => $request->input('solicitante_curp') ?: null,
                    'nombre' => mb_strtoupper(trim($request->input('solicitante_nombre'))),
                    'apellidos' => mb_strtoupper(trim($request->input('solicitante_apellidos'))),
                    'numero_telefonico' => $request->input('solicitante_numero_telefonico') ?: null,
                    'id_localidad' => $request->input('solicitante_id_localidad'),
                ];

                $solicitante = Solicitante::firstOrCreate($datosSolicitante);

                // dd($request->all());

                // 2. Creamos la solicitud
                $nuevaSolicitud = Solicitud::create([
                    'fecha' => $request->input('fecha'),
                    'id_solicitante' => $solicitante->id,
                    'id_area' => $request->input('id_area'),
                    'id_estatus' => $request->input('id_estatus'),
                    'id_localidad_beneficiada' => $request->input('solicitante_id_localidad_beneficiada'),
                    'peticion' => $request->input('peticion'),
                    'id_tipo_apoyo' => $request->input('id_tipo_apoyo'),
                    'cantidad_aprobada' => $request->input('cantidad_aprobada'),
                    'observaciones' => $request->input('observaciones'),
                    'id_user' => Auth::id(),
                ]);

                // 3. Cargamos las relaciones que necesites mostrar en tu tabla o frontend
                $nuevaSolicitud->load(['solicitante', 'solicitante.localidad', 'localidad_beneficiada', 'area', 'estatus', 'user']); // Reemplaza por los nombres reales de tus relaciones en el Modelo Solicitud

                return $nuevaSolicitud;
            });

            // Respuesta si todo salió bien
            // return redirect()->back()->with([
            //     'success' => 'Solicitud creada con éxito.',
            //     'solicitud' => $solicitud
            // ]);

            return redirect()->route('solicitudes', [
                'page' => $request->input('paginaActual'),
                'searchQuery' => $request->input('searchQuery'),
                'estatusQuery' => $request->input('estatusQuery'),
                'areasQuery' => $request->input('areasQuery'),
                'sortCriteriaQuery' => $request->input('sortCriteriaQuery'),
                'fechaIngresoInicioQuery' => $request->input('fechaIngresoInicioQuery'),
                'fechaIngresoFinQuery' => $request->input('fechaIngresoFinQuery'),
            ])->with([
                'success' => 'Solicitud creada con éxito.',
                'solicitud' => $solicitud
            ]);
        } catch (\Exception $e) {
            // Opcional: Registra el error en storage/logs/laravel.log para que puedas depurarlo
            Log::error('Error al crear la solicitud: ' . $e->getMessage());

            // Respuesta si ocurrió un error
            return redirect()->back()
                ->withInput() // Mantiene los datos que el usuario escribió en el formulario
                ->withErrors(['error' => 'Ocurrió un error al guardar la solicitud. Por favor, inténtalo de nuevo.']);
            // O si es API: return response()->json(['message' => 'Error al procesar la solicitud', 'error' => $e->getMessage()], 500);
        }
    }

    public function update(Request $request, int $id)
    {
        // 1. Validación de los campos entrantes
        $validatedData = $request->validate([
            'solicitante_curp' => [
                'nullable',
                'string',
                'size:18',
                'regex:/^([A-Z][AEIOUX][A-Z]{2}\d{2}(?:0[1-9]|1[0-2])(?:0[1-9]|[12]\d|3[01])[HM](?:AS|B[CS]|C[CLMSH]|D[FG]|G[TR]|HG|JC|M[CNS]|N[ETL]|OC|PL|Q[TR]|S[PLR]|T[CSL]|VZ|YN|ZS)[B-DF-HJ-NP-TV-Z]{3}[A-Z\d])(\d)$/'
            ],
            'solicitante_nombre' => 'required|string|max:35',
            'solicitante_apellidos' => 'required|string|max:60',
            'solicitante_numero_telefonico' => 'nullable|string|digits:10',
            'solicitante_id_localidad' => 'required|exists:localidades,id',
            'peticion' => 'required|string|max:255',
            'cantidad_aprobada' => 'nullable|numeric|decimal:0,2|min:0.01|max:99999999.99',
            'observaciones' => 'nullable|string|max:255',

        ], [
            // Mensajes personalizados para el CURP
            'solicitante_curp.size' => 'El CURP debe contener exactamente 18 caracteres.',
            'solicitante_curp.regex' => 'La estructura o formato del CURP no es válida.',

            // Mensajes para el nombre
            'solicitante_nombre.required' => 'El nombre del solicitante es obligatorio.',
            'solicitante_nombre.max' => 'El nombre no puede tener más de 35 caracteres.',

            // Mensajes para los apellidos
            'solicitante_apellidos.required' => 'Los apellidos del solicitante son obligatorios.',
            'solicitante_apellidos.max' => 'Los apellidos no pueden tener más de 60 caracteres.',

            // Mensajes para el teléfono
            'solicitante_numero_telefonico.digits' => 'El número telefónico debe contener exactamente 10 dígitos.',

            // Mensajes para la localidad
            'solicitante_id_localidad.required' => 'Debe seleccionar una localidad.',
            'solicitante_id_localidad.exists' => 'La localidad seleccionada no es válida.',

            'peticion.required' => 'Debes escribir una petición.',
            'peticion.max' => 'La petición no puede tener más de 255 caracteres.',

            'cantidad_aprobada.numeric' => 'La cantidad aprobada debe ser un número.',
            'cantidad_aprobada.decimal' => 'La cantidad aprobada puede tener máximo 2 decimales.',
            'cantidad_aprobada.min' => 'La cantidad aprobada debe ser mayor a 0.',
            'cantidad_aprobada.max' => 'La cantidad aprobada no puede exceder $99,999.99.',

            'observaciones.max' => 'Las observaciones no pueden tener más de 255 caracteres.',
        ]);

        // 2. Extracción de los datos del solicitante
        try {
            $solicitud = DB::transaction(function () use ($request, $id) {

                // 1. Preparamos y buscamos/creamos al solicitante
                $datosSolicitante = [
                    'curp' => $request->input('solicitante_curp') ?: null,
                    'nombre' => mb_strtoupper(trim($request->input('solicitante_nombre'))),
                    'apellidos' => mb_strtoupper(trim($request->input('solicitante_apellidos'))),
                    'numero_telefonico' => $request->input('solicitante_numero_telefonico') ?: null,
                    'id_localidad' => $request->input('solicitante_id_localidad'),
                ];

                $solicitante = Solicitante::firstOrCreate($datosSolicitante);

                $solicitud = Solicitud::findOrFail($id);

                $estatusActual = $solicitud->estatus?->nombre;

                // Verificar si la solicitud ya está concluida
                $solicitudCerrada = in_array(
                    mb_strtoupper(trim($estatusActual ?? '')),
                    ['APOYO ENTREGADO', 'CANCELADA']
                );

                // Si ya está cerrada, no permitir modificación
                if ($solicitudCerrada) {
                    abort(403, 'La solicitud ya está concluida y no puede modificarse.');
                }

                // Nuevo estatus
                $nuevoEstatusId = $request->input('id_estatus');

                $estatusNuevo = EstatusSolicitud::findOrFail($nuevoEstatusId);

                $nombreEstatusNuevo = mb_strtoupper(
                    trim($estatusNuevo->nombre)
                );

                // Determinar fecha de resolución
                $fechaResolucion = null;

                if (in_array($nombreEstatusNuevo, ['APOYO ENTREGADO', 'CANCELADA'])) {

                    $request->validate([
                        'fecha_resolucion' => [
                            'required',
                            'date',
                            'after_or_equal:fecha',
                            'before_or_equal:today',
                        ],
                    ]);

                    $fechaResolucion = $request->input('fecha_resolucion');
                }

                // dd($request->all());

                $solicitud->fecha = $request->input('fecha');
                $solicitud->id_solicitante = $solicitante->id;
                $solicitud->id_area = $request->input('id_area');
                $solicitud->id_estatus = $request->input('id_estatus');
                $solicitud->id_localidad_beneficiada = $request->input('solicitante_id_localidad_beneficiada');
                $solicitud->peticion = mb_strtoupper(trim($request->input('peticion')));
                $solicitud->id_tipo_apoyo = $request->input('id_tipo_apoyo');
                $solicitud->cantidad_aprobada = $request->input('cantidad_aprobada');
                $solicitud->observaciones = $request->input('observaciones') !== null
                    ? mb_strtoupper(trim($request->input('observaciones')))
                    : null;
                $solicitud->fecha_resolucion = $fechaResolucion
                    ? $fechaResolucion . ' ' . now()->format('H:i:s')
                    : null;
                $solicitud->id_user = Auth::id();
                $solicitud->save();

                // 3. Cargamos las relaciones que necesites mostrar en tu tabla o frontend
                $solicitud->load(['solicitante', 'solicitante.localidad', 'area', 'estatus', 'user']); // Reemplaza por los nombres reales de tus relaciones en el Modelo Solicitud

                return $solicitud;
            });

            // $periodoId = SettingsHelper::get('periodo_actual');

            // Respuesta si todo salió bien
            // return redirect()->back()->with([
            //     'success' => 'Solicitud actualizada con éxito.',
            //     'solicitud' => $solicitud,
            // ]);


            return redirect()->route('solicitudes', [
                'page' => $request->input('paginaActual'),
                'searchQuery' => $request->input('searchQuery'),
                'estatusQuery' => $request->input('estatusQuery'),
                'areasQuery' => $request->input('areasQuery'),
                'sortCriteriaQuery' => $request->input('sortCriteriaQuery'),
                'fechaIngresoInicioQuery' => $request->input('fechaIngresoInicioQuery'),
                'fechaIngresoFinQuery' => $request->input('fechaIngresoFinQuery'),
                'totalesEstatusQuery' => $request->input('totalesEstatusQuery')
            ])->with([
                'success' => 'Solicitud actualizada con éxito.',
                'solicitud' => $solicitud
            ]);
        } catch (\Exception $e) {
            // Opcional: Registra el error en storage/logs/laravel.log para que puedas depurarlo
            Log::error('Error al crear la solicitud: ' . $e->getMessage());

            // Respuesta si ocurrió un error
            return redirect()->back()
                ->withInput() // Mantiene los datos que el usuario escribió en el formulario
                ->withErrors(['error' => 'Ocurrió un error al guardar la solicitud. Por favor, inténtalo de nuevo.']);
            // O si es API: return response()->json(['message' => 'Error al procesar la solicitud', 'error' => $e->getMessage()], 500);
        }
    }
}
