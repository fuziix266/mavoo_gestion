<?php

declare(strict_types=1);

namespace Ligas;

use Laminas\Router\Http\Segment;
use Laminas\ServiceManager\Factory\InvokableFactory;
use Ligas\Controller\AjustesController;
use Ligas\Controller\AjustesControllerFactory;
use Ligas\Controller\CategoriasController;
use Ligas\Controller\CategoriasControllerFactory;
use Ligas\Controller\FixtureController;
use Ligas\Controller\FixtureControllerFactory;
use Ligas\Controller\IndexController;
use Ligas\Controller\LogsController;
use Ligas\Controller\LogsControllerFactory;
use Ligas\Controller\NominasController;
use Ligas\Controller\NominasControllerFactory;
use Ligas\Controller\NotificacionesController;
use Ligas\Controller\NotificacionesControllerFactory;
use Ligas\Controller\RankingController;
use Ligas\Controller\RankingControllerFactory;
use Ligas\Controller\RegistroController;
use Ligas\Controller\RegistroControllerFactory;
use Ligas\Controller\SedesController;
use Ligas\Controller\SedesControllerFactory;

$config = [
    'router' => [
        'routes' => [
            // ... (se completa abajo)
        ],
    ],
];

// Definir las secciones y sus acciones
$secciones = [
    'ajustes' => [
        'AjustesController',
        [
            'guardar' => ['guardar'],
            'edit' => ['edit', ['uuid' => '[a-f0-9\-]+']],
            'buscar-usuario' => ['buscarUsuario'],
            'compartir' => ['compartir'],
            'quitar-acceso' => ['quitarAcceso'],
            'traspasar' => ['traspasar'],
            'regenerar-link' => ['regenerarLink'],
        ],
    ],
    'sedes' => [
        'SedesController',
        [
            'agregar-dia' => ['agregarDia', ['uuid' => '[a-f0-9\-]+']],
            'agregar-cancha' => ['agregarCancha'],
            'agregar-restricciones' => ['agregarRestricciones'],
            'desactivar' => ['desactivar', ['uuid' => '[a-f0-9\-]+']],
            'desactivar-cancha' => ['desactivarCancha', ['uuid' => '[a-f0-9\-]+']],
            'store-sede-lista' => ['storeSedeLista', ['uuid' => '[a-f0-9\-]+']],
            'update-sede-lista' => ['updateSedeLista', ['uuid' => '[a-f0-9\-]+', 'id' => '[a-zA-Z0-9_-]+']],
            'get-sede-lista' => ['getSedeLista', ['uuid' => '[a-f0-9\-]+']],
        ],
    ],
    'categorias' => [
        'CategoriasController',
        [
            'nuevacat' => ['nuevacat', ['uuid' => '[a-f0-9\-]+']],
            'actcat' => ['actcat', ['uuid' => '[a-zA-Z0-9\-]+']],
            'guardarestructura' => ['guardarestructura', ['uuid' => '[a-zA-Z0-9\-]+']],
            'eliminar-categoria' => ['eliminarCategoria', ['uuid' => '[a-f0-9\-]+']],
            'disponibles' => ['disponibles', ['uuid' => '[a-f0-9\-]+']],
            'agregar-acceso' => ['agregarAcceso', ['uuid' => '[a-f0-9\-]+']],
            'eliminar-acceso' => ['eliminarAcceso', ['uuid' => '[a-f0-9\-]+', 'id' => '[a-zA-Z0-9_-]+']],
            'updateColor' => ['updateColor', ['uuid' => '[a-zA-Z0-9\-]+']],
            'reglas' => ['reglas', ['uuid' => '[a-zA-Z0-9\-]+']],
            'calcularestructuras' => ['calcularestructuras', ['a_considerar' => '[0-9]+']],
        ],
    ],
    'nominas' => [
        'NominasController',
        [
            'verificar-jugador' => ['verificarJugador', ['uuid' => '[a-f0-9\-]+']],
            'agregar-jugador' => ['agregarJugador', ['uuid' => '[a-f0-9\-]+']],
            'inscribir' => ['inscribir', ['uuid' => '[a-f0-9\-]+']],
            'editar' => ['editar', ['uuid' => '[a-f0-9\-]+']],
            'borrar' => ['borrar', ['uuid' => '[a-f0-9\-]+']],
            'ordenar' => ['ordenar', ['uuid' => '[a-f0-9\-]+']],
            'mover' => ['mover', ['uuid' => '[a-f0-9\-]+']],
            'obt_rstr' => ['obtRstr', ['uuid' => '[a-f0-9\-]+']],
            'g_rstr' => ['gRstr', ['uuid' => '[a-f0-9\-]+']],
            'act_marca' => ['actMarca', ['uuid' => '[a-f0-9\-]+']],
            'act_tel' => ['actTel', ['uuid' => '[a-f0-9\-]+']],
            'act_mail' => ['actMail', ['uuid' => '[a-f0-9\-]+']],
            'act_nombre' => ['actNombre', ['uuid' => '[a-f0-9\-]+']],
            'act_ident' => ['actIdent', ['uuid' => '[a-f0-9\-]+']],
            'act_rnk' => ['actRnk', ['uuid' => '[a-f0-9\-]+']],
            'buscar_usuario' => ['buscarUsuario', ['uuid' => '[a-f0-9\-]+']],
            'exportar-excel' => ['exportarExcel', ['categoria_uuid' => '[a-f0-9\-]+']],
            'marcas-listar' => ['marcasListar', ['uuid' => '[a-f0-9\-]+']],
            'marcas-guardar' => ['marcasGuardar', ['uuid' => '[a-f0-9\-]+']],
            'marcas-toggle' => ['marcasToggle', ['uuid' => '[a-f0-9\-]+']],
            'marcas-reset' => ['marcasReset', ['uuid' => '[a-f0-9\-]+']],
            'marcas-aplicar' => ['marcasAplicar', ['uuid' => '[a-f0-9\-]+']],
            'marcas-eliminar' => ['marcasEliminar', ['uuid' => '[a-f0-9\-]+']],
            'marcas-reset-general' => ['marcasResetGeneral', ['uuid' => '[a-f0-9\-]+']],
            'marcas-editar' => ['marcasUpdate', ['uuid' => '[a-f0-9\-]+']],
        ],
    ],
    'ranking' => [
        'RankingController',
        [
            'aplicar' => ['aplicar', ['uuid' => '[a-f0-9\-]+']],
            'desasociar' => ['desasociar', ['uuid' => '[a-f0-9\-]+']],
            'destroy' => ['destroy', ['uuid' => '[a-f0-9\-]+', 'id' => '[a-zA-Z0-9_-]+']],
            'store' => ['store', ['uuid' => '[a-f0-9\-]+']],
            'edit' => ['edit', ['ranking_uuid' => '[a-f0-9\-]+']],
            'asociar' => ['asociar', ['uuid' => '[a-f0-9\-]+']],
            'manual' => ['manual', ['uuid' => '[a-f0-9\-]+', 'ranking_uuid' => '[a-f0-9\-]+']],
        ],
    ],
    'fixture' => [
        'FixtureController',
        [
            'reiniciar-avanzado' => ['reiniciarAvanzado', ['uuid' => '[a-f0-9\-]+']],
            'links' => ['links'],
            'toggle' => ['toggle'],
            'programar-grupos' => ['programarGrupos'],
            'programar-eliminatorias' => ['programarEliminatorias'],
            'reset' => ['reset'],
            'reset-total' => ['resetTotal'],
            'ranking-grupos' => ['rankingGrupos'],
            'categorias' => ['categorias'],
            'agregar' => ['agregar'],
            'partidos' => ['partidos'],
            'validar-movimiento' => ['validarMovimiento'],
            'mover' => ['mover'],
            'iniciar' => ['iniciar'],
            'duelo' => ['duelo'],
            'resultado' => ['resultado'],
        ],
    ],
    'notificaciones' => [
        'NotificacionesController',
        [
            'obtener' => ['obtener', ['uuid' => '[a-f0-9\-]+']],
            'enviar' => ['enviar', ['uuid' => '[a-f0-9\-]+']],
            'enviar-individual' => ['enviarIndividual', ['uuid' => '[a-f0-9\-]+']],
            'notificar-todos' => ['notificarTodos', ['uuid' => '[a-f0-9\-]+']],
        ],
    ],
    'logs' => [
        'LogsController',
        [],
    ],
];

$routes = [];
$routes['ligas'] = [
    'type' => Segment::class,
    'options' => [
        'route' => '/ligas[/:deporte]',
        'constraints' => [
            'deporte' => '[a-zA-Z]+',
        ],
        'defaults' => [
            'controller' => IndexController::class,
            'action' => 'index',
            'deporte' => 'padel',
        ],
    ],
];

foreach ($secciones as $seccion => $info) {
    $controllerClass = $info[0];
    $actions = $info[1];

    // Mapear a FQCN absoluto (con backslash inicial) para evitar resolucion
    // contra el namespace actual 'Ligas' del archivo de configuracion.
    $controllerFqcn = match ($controllerClass) {
        'IndexController' => IndexController::class,
        'AjustesController' => AjustesController::class,
        'SedesController' => SedesController::class,
        'CategoriasController' => CategoriasController::class,
        'NominasController' => NominasController::class,
        'RankingController' => RankingController::class,
        'FixtureController' => FixtureController::class,
        'NotificacionesController' => NotificacionesController::class,
        'LogsController' => LogsController::class,
        default => null,
    };

    // Ruta principal (acepta /:uuid opcional para mantener el evento seleccionado entre pestañas)
    $routes['ligas.'.$seccion] = [
        'type' => Segment::class,
        'options' => [
            'route' => '/ligas/:deporte/'.$seccion.'[/:uuid]',
            'defaults' => [
                'controller' => $controllerFqcn,
                'action' => 'index',
            ],
            'constraints' => [
                'deporte' => '[a-zA-Z]+',
                'uuid' => '[a-f0-9\-]+',
            ],
        ],
    ];

    foreach ($actions as $actionName => $actionInfo) {
        $actionMethod = $actionInfo[0];
        $extraParams = isset($actionInfo[1]) ? $actionInfo[1] : [];
        $extraPath = '';
        $extraConstraints = ['deporte' => '[a-zA-Z]+'];
        foreach ($extraParams as $name => $pattern) {
            // BUG CRÍTICO (pre-existente): faltaba el ':' -> generaba un segmento
            // literal "/uuid" en vez del placeholder "/:uuid", por lo que NINGUNA
            // acción con parámetro (guardar, editar, borrar, toggle...) en todo
            // el módulo Ligas podía matchear con un valor real. Afectaba a
            // decenas de rutas en ajustes/sedes/categorias/nominas/ranking/
            // fixture/notificaciones.
            $extraPath .= '/:'.$name;
            $extraConstraints[$name] = $pattern;
        }

        $routes['ligas.'.$seccion.'.'.$actionName] = [
            'type' => Segment::class,
            'options' => [
                'route' => '/ligas/:deporte/'.$seccion.'/'.$actionName.$extraPath,
                'defaults' => [
                    'controller' => $controllerFqcn,
                    'action' => $actionMethod,
                ],
                'constraints' => $extraConstraints,
                'may_terminate' => true,
            ],
        ];
    }
}

$routes['ligas.registro'] = [
    'type' => Segment::class,
    'options' => [
        'route' => '/registro/:token',
        'constraints' => [
            'token' => '[a-zA-Z0-9_-]+',
        ],
        'defaults' => [
            'controller' => RegistroController::class,
            'action' => 'index',
        ],
    ],
];
$routes['ligas.registro.inscribir'] = [
    'type' => Segment::class,
    'options' => [
        'route' => '/registro/:token/inscribir',
        'constraints' => [
            'token' => '[a-zA-Z0-9_-]+',
        ],
        'defaults' => [
            'controller' => RegistroController::class,
            'action' => 'inscribir',
        ],
    ],
];
$routes['ligas.registro.estado'] = [
    'type' => Segment::class,
    'options' => [
        'route' => '/registro/:token/estado',
        'constraints' => [
            'token' => '[a-zA-Z0-9_-]+',
        ],
        'defaults' => [
            'controller' => RegistroController::class,
            'action' => 'estado',
        ],
    ],
];
$routes['ligas.afiche'] = [
    'type' => Segment::class,
    'options' => [
        'route' => '/afiche/:uuid',
        'constraints' => [
            'uuid' => '[a-f0-9\-]+',
        ],
        'defaults' => [
            'controller' => RegistroController::class,
            'action' => 'afiche',
        ],
    ],
];

$config['router']['routes'] = $routes;

$config['controllers'] = [
    'factories' => [
        'Ligas\\Controller\\IndexController' => InvokableFactory::class,
        'Ligas\\Controller\\AjustesController' => AjustesControllerFactory::class,
        'Ligas\\Controller\\SedesController' => SedesControllerFactory::class,
        'Ligas\\Controller\\CategoriasController' => CategoriasControllerFactory::class,
        'Ligas\\Controller\\NominasController' => NominasControllerFactory::class,
        'Ligas\\Controller\\RankingController' => RankingControllerFactory::class,
        'Ligas\\Controller\\FixtureController' => FixtureControllerFactory::class,
        'Ligas\\Controller\\NotificacionesController' => NotificacionesControllerFactory::class,
        'Ligas\\Controller\\LogsController' => LogsControllerFactory::class,
        RegistroController::class => RegistroControllerFactory::class,
    ],
];

$config['view_manager'] = [
    'template_path_stack' => [
        __DIR__.'/../view',
    ],
];

return $config;
