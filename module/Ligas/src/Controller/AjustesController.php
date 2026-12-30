<?php

declare(strict_types=1);

namespace Ligas\Controller;

use Auth\Service\AuthService;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;
use Ligas\Service\InscripcionService;
use Ramsey\Uuid\Uuid;

/**
 * AjustesController – Módulo Ligas/Laminas
 *
 * Equivalente a: App\Http\Controllers\mod\padel\gestion\AjustesController (Laravel)
 * Gestiona la configuración de eventos deportivos (torneos) por deporte.
 *
 * Ruta principal: /ligas/{deporte}/ajustes[/{accion}][/{uuid}]
 */
class AjustesController extends AbstractActionController
{
    private AuthService $auth;

    private Adapter $db;

    private Sql $sql;

    public function __construct(AuthService $auth, Adapter $db)
    {
        $this->auth = $auth;
        $this->db = $db;
        $this->sql = new Sql($db);
    }

    // =====================================================================
    //  INDEX – Lista de eventos del moderador
    // =====================================================================
    public function indexAction(): ViewModel
    {
        $deporte = $this->params()->fromRoute('deporte', 'padel');
        $uuid = $this->params()->fromRoute('uuid');
        $identity = $this->auth->getIdentity() ?? [];
        $userId = (int) ($identity['id'] ?? 0);
        $esSuperAdmin = $this->esSuperAdmin($userId);
        InscripcionService::ensureAjustesPagoSchema($this->getPdo());

        $evento = null;
        $ultimoAjuste = null;
        $propietario = null;
        $miembros = [];
        $ventanaInscripcion = null;
        $linkInscripcionPublico = '';
        $errorAcceso = null;

        if ($uuid) {
            $eventoCandidato = $this->getEvento((string) $uuid, $userId);
            if ($eventoCandidato && $this->puedeGestionarEvento($eventoCandidato, $userId)) {
                $evento = $eventoCandidato;
                $ultimoAjuste = $this->getUltimoAjuste((int) $evento['id']);
                $propietario = $this->getPropietarioEvento((int) ($evento['user_id'] ?? 0));
                $miembros = $this->getMiembrosEvento((int) $evento['id']);
                $ventanaInscripcion = InscripcionService::estadoVentanaInscripcion($ultimoAjuste);
                if (! empty($evento['inscripcion'])) {
                    $pathReg = $this->url()->fromRoute('ligas.registro', ['token' => (string) $evento['inscripcion']]);
                    $linkInscripcionPublico = InscripcionService::buildPublicUrl($pathReg);
                }
            } elseif ($eventoCandidato) {
                $errorAcceso = 'No tienes permisos para administrar este evento.';
            }
        }

        $eventos = $this->getEventosPorUsuario($userId, $deporte, $esSuperAdmin);
        $paises = $this->getPaises();

        $menuEV = (object) [
            'uuid' => $evento['uuid'] ?? '',
            'sedes' => (bool) $evento,
            'categorias' => (bool) $evento,
            'nominas' => (bool) $evento,
            'fixture' => (bool) $evento,
            'ranking' => (bool) $evento,
            'notificaciones' => (bool) $evento,
            'logs' => (bool) $evento,
        ];

        $puedeTraspasar = $evento !== null && ($esSuperAdmin || (int) ($evento['user_id'] ?? 0) === $userId);

        return new ViewModel([
            'deporte' => $deporte,
            'evento' => $evento,
            'ultimoAjuste' => $ultimoAjuste,
            'eventos' => $eventos,
            'paises' => $paises,
            'menuEV' => $menuEV,
            'propietario' => $propietario,
            'miembros' => $miembros,
            'esSuperAdmin' => $esSuperAdmin,
            'puedeTraspasar' => $puedeTraspasar,
            'ventanaInscripcion' => $ventanaInscripcion,
            'linkInscripcionPublico' => $linkInscripcionPublico,
            'errorAcceso' => $errorAcceso,
            'aficheError' => trim((string) $this->params()->fromQuery('afiche_error', '')) ?: null,
            'guardadoOk' => (string) $this->params()->fromQuery('ok', '') === '1',
        ]);
    }

    /**
     * El selector de evento del index (ajustes/index.phtml) enlaza a
     * '.../ajustes/edit/:uuid' (ruta child 'edit' del module.config.php),
     * pero nunca existió un editAction() -> 404 en dispatch al elegir
     * cualquier evento. indexAction() ya soporta 'uuid' vía route param,
     * así que solo hace falta alias + apuntar la plantilla (por defecto
     * Laminas buscaría 'ligas/ajustes/edit', que no existe).
     */
    public function editAction(): ViewModel
    {
        $viewModel = $this->indexAction();
        $viewModel->setTemplate('ligas/ajustes/index');

        return $viewModel;
    }

    // =====================================================================
    //  GUARDAR – Crea o actualiza ajuste de evento
    // =====================================================================
    public function guardarAction()
    {
        if (! $this->getRequest()->isPost()) {
            return $this->redirect()->toRoute('ligas.ajustes', [
                'deporte' => $this->params()->fromRoute('deporte', 'padel'),
            ]);
        }

        $post = $this->getRequest()->getPost()->toArray();
        $identity = $this->auth->getIdentity() ?? [];
        $userId = (int) ($identity['id'] ?? 0);
        $deporte = $this->params()->fromRoute('deporte', 'padel');
        $uuidPost = trim((string) ($post['uuid'] ?? ''));
        InscripcionService::ensureAjustesPagoSchema($this->getPdo());

        // Obtener o crear el evento
        if ($uuidPost !== '') {
            $eventoRows = $this->dbQuery(
                'SELECT * FROM mod_eventos WHERE uuid = ? LIMIT 1',
                [$uuidPost]
            );
            $evento = $eventoRows[0] ?? null;
            if (! $evento || ! $this->puedeGestionarEvento($evento, $userId)) {
                $this->getResponse()->setStatusCode(403);

                return new JsonModel(['error' => 'Acceso denegado']);
            }
            if (empty(trim((string) ($evento['inscripcion'] ?? '')))) {
                $nuevoToken = InscripcionService::generarTokenUnico($this->getPdo(), 'registro');
                $this->dbWrite(
                    'UPDATE mod_eventos SET inscripcion = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?',
                    [$nuevoToken, (int) $evento['id']]
                );
                $evento['inscripcion'] = $nuevoToken;
            }
        } else {
            $newUuid = Uuid::uuid4()->toString();
            $nuevoToken = InscripcionService::generarTokenUnico($this->getPdo(), 'registro');
            $tituloInicial = trim((string) ($post['nombre_evento'] ?? '')) ?: 'Nuevo evento sin título';
            $this->dbWrite(
                'INSERT INTO mod_eventos (uuid, inscripcion, titulo, user_id, deporte, referencia_utc, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                [$newUuid, $nuevoToken, $tituloInicial, $userId, $deporte]
            );
            $eventoRows = $this->dbQuery(
                'SELECT * FROM mod_eventos WHERE uuid = ? LIMIT 1',
                [$newUuid]
            );
            $evento = $eventoRows[0] ?? null;
            if (! $evento) {
                $this->getResponse()->setStatusCode(500);

                return new JsonModel(['error' => 'No se pudo crear el evento']);
            }
            $uuidPost = $newUuid;

            // Agregar al usuario como moderador del evento
            $this->agregarMiembroEvento((int) $evento['id'], $userId);
        }

        // Actualizar título del evento
        if (! empty($post['nombre_evento'])) {
            $this->dbWrite(
                'UPDATE mod_eventos SET titulo = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?',
                [trim((string) $post['nombre_evento']), (int) $evento['id']]
            );
        }

        // Obtener ajuste anterior (para detectar cambios)
        $ultimoAjuste = $this->getUltimoAjuste((int) $evento['id']);
        $camposBloqueados = ! empty($ultimoAjuste['campos_bloqueados'])
            ? (json_decode((string) $ultimoAjuste['campos_bloqueados'], true) ?: [])
            : [];

        $aficheUrl = $ultimoAjuste['afiche_promocional'] ?? null;
        $aficheMinUrl = $ultimoAjuste['afiche_promocional_min'] ?? null;
        $aficheError = null;
        $aficheSubido = null;

        if (! in_array('filepond', $camposBloqueados, true)) {
            try {
                $filesData = method_exists($this->getRequest(), 'getFiles')
                    ? $this->getRequest()->getFiles()->toArray()
                    : $_FILES;
                $aficheSubido = InscripcionService::guardarAficheDesdeRequest($this->getPdo(), (int) $evento['id'], $filesData, $post);
                if ($aficheSubido !== null) {
                    $aficheUrl = $aficheSubido['url'];
                    $aficheMinUrl = $aficheSubido['url'];
                }
            } catch (\Throwable $e) {
                $aficheError = $e->getMessage();
            }
        }

        $camposFormulario = [
            'nombre_evento', 'fecha_inicio', 'pais_uuid', 'direccion',
            'correo_notificaciones', 'telefono', 'bloques_grupo', 'modalidad',
            'pagina_web', 'inscripciones_inicio', 'inscripciones_cierre',
            'restriccion_total', 'restriccion_diaria', 'descripcion_evento', 'valor_inscripcion',
            'link_pago', 'pago_obligatorio',
        ];

        $datosAjuste = [
            'evento_id' => $evento['id'],
            'deporte' => $deporte,
            'afiche_promocional' => $aficheUrl,
            'afiche_promocional_min' => $aficheMinUrl,
            'campos_bloqueados' => json_encode($camposBloqueados),
            'referencia_utc' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
        ];

        $cambios = [];
        $camposNullSiVacio = [
            'fecha_inicio', 'inscripciones_inicio', 'inscripciones_cierre',
            'valor_inscripcion', 'bloques_grupo', 'restriccion_total', 'restriccion_diaria', 'pais_uuid', 'link_pago',
        ];
        $camposNumericos = ['valor_inscripcion', 'restriccion_total', 'restriccion_diaria'];
        $camposFecha = ['fecha_inicio', 'inscripciones_inicio', 'inscripciones_cierre'];
        foreach ($camposFormulario as $campo) {
            $nuevoValor = match ($campo) {
                'descripcion_evento' => ($post['editor'] ?? ($post['descripcion_evento'] ?? null)),
                'pago_obligatorio' => ! empty($post['pago_obligatorio']) ? '1' : '0',
                default => ($post[$campo] ?? null),
            };

            if ($campo === 'link_pago' && is_string($nuevoValor)) {
                $nuevoValor = trim($nuevoValor);
                if ($nuevoValor !== '' && ! preg_match('#^https?://#i', $nuevoValor)) {
                    $nuevoValor = 'https://' . $nuevoValor;
                }
            }

            if (is_string($nuevoValor) && trim($nuevoValor) === '' && in_array($campo, $camposNullSiVacio, true)) {
                $nuevoValor = null;
            }
            if ($nuevoValor !== null && in_array($campo, $camposNumericos, true)) {
                $nuevoValor = is_numeric($nuevoValor) ? $nuevoValor : null;
            }
            if ($nuevoValor !== null && in_array($campo, $camposFecha, true)) {
                $ts = strtotime((string) $nuevoValor);
                $nuevoValor = $ts !== false
                    ? date($campo === 'fecha_inicio' ? 'Y-m-d' : 'Y-m-d H:i:s', $ts)
                    : null;
            }

            if (in_array($campo, $camposBloqueados, true)) {
                $datosAjuste[$campo] = $ultimoAjuste[$campo] ?? null;
            } else {
                $datosAjuste[$campo] = $nuevoValor;
                if ($ultimoAjuste) {
                    $valorAnterior = $ultimoAjuste[$campo] ?? null;
                    if ($valorAnterior !== $nuevoValor) {
                        $cambios[$campo] = ['anterior' => $valorAnterior, 'nuevo' => $nuevoValor];
                    }
                } else {
                    $cambios[$campo] = ['anterior' => null, 'nuevo' => $nuevoValor];
                }
            }
        }

        // Insertar nuevo ajuste (versionado)
        $cols = implode(', ', array_keys($datosAjuste));
        $placeholders = implode(', ', array_fill(0, count($datosAjuste), '?'));
        $this->dbWrite(
            "INSERT INTO mod_gestion_ajustes ({$cols}) VALUES ({$placeholders})",
            array_values($datosAjuste)
        );

        if ($aficheSubido !== null) {
            $cambios['afiche_promocional'] = [
                'anterior' => $ultimoAjuste['afiche_promocional'] ?? null,
                'nuevo' => $aficheSubido['url'],
            ];
            $this->registrarLogAcceso((int) $evento['id'], $userId, 'ajustes_pub_imagen', [
                'url' => $aficheSubido['url'],
                'filename' => $aficheSubido['filename'],
                'size_bytes' => $aficheSubido['size_bytes'],
            ]);
        }

        // Registrar cambios en log
        if (! empty($cambios)) {
            $this->dbWrite(
                "INSERT INTO mod_logs (uuid, id_evento, accion, detalle, ip, seccion, user_id, user_agent, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, 'seccion_ajustes', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                [
                    Uuid::uuid4()->toString(),
                    (int) $evento['id'],
                    $ultimoAjuste ? 'ajustes_actualizacion' : 'ajustes_nuevo',
                    json_encode($cambios, JSON_UNESCAPED_UNICODE),
                    $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0',
                    $userId,
                    $_SERVER['HTTP_USER_AGENT'] ?? 'CLI',
                ]
            );
        }

        $queryRedirect = ['ok' => '1'];
        if ($aficheError !== null) {
            $queryRedirect = ['afiche_error' => $aficheError];
        }

        return $this->redirect()->toRoute('ligas.ajustes.edit', [
            'deporte' => $deporte,
            'uuid' => $uuidPost,
        ], ['query' => $queryRedirect]);
    }

    // =====================================================================
    //  REGENERAR LINK DE INSCRIPCIÓN & TRASPASO / COMPARTIR TORNEO
    // =====================================================================

    public function regenerarLinkAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            $this->getResponse()->setStatusCode(405);

            return new JsonModel(['ok' => false, 'error' => 'Método no permitido']);
        }
        $data = $this->extractPayload();
        $eventoUuid = trim((string) ($data['evento_uuid'] ?? ''));
        $identity = $this->auth->getIdentity() ?? [];
        $userId = (int) ($identity['id'] ?? 0);

        $evento = $eventoUuid !== '' ? $this->getEvento($eventoUuid, $userId) : null;
        if (! $evento || ! $this->puedeGestionarEvento($evento, $userId)) {
            $this->getResponse()->setStatusCode(403);

            return new JsonModel(['ok' => false, 'error' => 'Acceso denegado']);
        }

        $token = InscripcionService::generarTokenUnico($this->getPdo(), 'registro');
        $this->dbWrite(
            'UPDATE mod_eventos SET inscripcion = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?',
            [$token, (int) $evento['id']]
        );
        $pathReg = $this->url()->fromRoute('ligas.registro', ['token' => $token]);

        return new JsonModel([
            'ok' => true,
            'token' => $token,
            'url' => InscripcionService::buildPublicUrl($pathReg),
        ]);
    }

    public function buscarUsuarioAction(): JsonModel
    {
        $q = trim((string) $this->params()->fromQuery('q', ''));
        $page = max(1, (int) $this->params()->fromQuery('page', 1));
        $perPage = 25;
        $offset = ($page - 1) * $perPage;

        $tokens = preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $whereParts = [];
        $params = [];

        foreach ($tokens as $tok) {
            $like = '%' . mb_strtolower($tok, 'UTF-8') . '%';
            $docClean = preg_replace('/[^0-9kK]/', '', $tok) ?? '';
            if ($docClean !== '' && strlen($docClean) >= 4) {
                $whereParts[] = "(LOWER(u.name) LIKE ? OR LOWER(u.email) LIKE ? OR REPLACE(REPLACE(LOWER(COALESCE(ud.documento, '')), '.', ''), '-', '') LIKE ?)";
                $params[] = $like;
                $params[] = $like;
                $params[] = '%' . strtolower($docClean) . '%';
            } else {
                $whereParts[] = "(LOWER(u.name) LIKE ? OR LOWER(u.email) LIKE ? OR LOWER(COALESCE(ud.documento, '')) LIKE ?)";
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
            }
        }

        $whereSql = ! empty($whereParts) ? ('WHERE ' . implode(' AND ', $whereParts)) : '';
        $rows = $this->dbQuery(
            "SELECT u.id, u.uuid, u.name, u.email, ud.documento
               FROM users u
               LEFT JOIN users_detalle ud ON ud.user_id = u.id
               {$whereSql}
              ORDER BY u.name ASC
              LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        $results = array_map(static function ($r) {
            $doc = trim((string) ($r['documento'] ?? ''));
            $extra = (string) $r['email'];
            if ($doc !== '') {
                $extra .= ' · ' . $doc;
            }

            return [
                'id' => (int) $r['id'],
                'text' => $r['name'] . ' (' . $extra . ')',
                'uuid' => $r['uuid'],
                'name' => $r['name'],
                'email' => $r['email'],
                'documento' => $doc,
            ];
        }, $rows);

        return new JsonModel([
            'results' => $results,
            'pagination' => ['more' => count($rows) === $perPage],
        ]);
    }

    public function compartirAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            $this->getResponse()->setStatusCode(405);

            return new JsonModel(['ok' => false, 'error' => 'Método no permitido']);
        }
        $data = $this->extractPayload();
        $eventoUuid = trim((string) ($data['evento_uuid'] ?? ''));
        $targetUserId = (int) ($data['user_id'] ?? 0);
        $identity = $this->auth->getIdentity() ?? [];
        $actorId = (int) ($identity['id'] ?? 0);

        $evento = $eventoUuid !== '' ? $this->getEvento($eventoUuid, $actorId) : null;
        if (! $evento || ! $this->puedeGestionarEvento($evento, $actorId)) {
            $this->getResponse()->setStatusCode(403);

            return new JsonModel(['ok' => false, 'error' => 'Acceso denegado al torneo']);
        }
        $target = $this->getUserByIdOrUuid($targetUserId, trim((string) ($data['user_uuid'] ?? '')));
        if (! $target) {
            $this->getResponse()->setStatusCode(422);

            return new JsonModel(['ok' => false, 'error' => 'Debes seleccionar un usuario válido']);
        }

        $targetId = (int) $target['id'];
        $this->agregarMiembroEvento((int) $evento['id'], $targetId);
        $this->registrarLogAcceso((int) $evento['id'], $actorId, 'ajustes_compartir_evento', [
            'usuario_agregado_id' => $targetId,
            'usuario_agregado_email' => $target['email'],
        ]);

        return new JsonModel([
            'ok' => true,
            'message' => 'Se otorgó acceso como co-administrador a ' . $target['name'],
            'propietario' => $this->getPropietarioEvento((int) $evento['user_id']),
            'miembros' => $this->getMiembrosEvento((int) $evento['id']),
        ]);
    }

    public function quitarAccesoAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            $this->getResponse()->setStatusCode(405);

            return new JsonModel(['ok' => false, 'error' => 'Método no permitido']);
        }
        $data = $this->extractPayload();
        $eventoUuid = trim((string) ($data['evento_uuid'] ?? ''));
        $targetUserId = (int) ($data['user_id'] ?? 0);
        $identity = $this->auth->getIdentity() ?? [];
        $actorId = (int) ($identity['id'] ?? 0);

        $evento = $eventoUuid !== '' ? $this->getEvento($eventoUuid, $actorId) : null;
        if (! $evento || ! ($this->esSuperAdmin($actorId) || (int) $evento['user_id'] === $actorId)) {
            $this->getResponse()->setStatusCode(403);

            return new JsonModel(['ok' => false, 'error' => 'Solo el propietario o SuperAdmin puede revocar accesos']);
        }
        if ($targetUserId <= 0) {
            $this->getResponse()->setStatusCode(422);

            return new JsonModel(['ok' => false, 'error' => 'Usuario requerido']);
        }
        if ((int) $evento['user_id'] === $targetUserId) {
            $this->getResponse()->setStatusCode(422);

            return new JsonModel(['ok' => false, 'error' => 'No puedes quitar al propietario principal; traspasa el torneo primero.']);
        }

        $this->dbWrite(
            'DELETE FROM evento_user WHERE mod_evento_id = ? AND user_id = ?',
            [(int) $evento['id'], $targetUserId]
        );
        $this->registrarLogAcceso((int) $evento['id'], $actorId, 'ajustes_quitar_acceso', [
            'usuario_removido_id' => $targetUserId,
        ]);

        return new JsonModel([
            'ok' => true,
            'message' => 'Acceso revocado correctamente',
            'propietario' => $this->getPropietarioEvento((int) $evento['user_id']),
            'miembros' => $this->getMiembrosEvento((int) $evento['id']),
        ]);
    }

    public function traspasarAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            $this->getResponse()->setStatusCode(405);

            return new JsonModel(['ok' => false, 'error' => 'Método no permitido']);
        }
        $data = $this->extractPayload();
        $eventoUuid = trim((string) ($data['evento_uuid'] ?? ''));
        $targetUserId = (int) ($data['user_id'] ?? 0);
        $mantenerAcceso = filter_var($data['mantener_acceso'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $identity = $this->auth->getIdentity() ?? [];
        $actorId = (int) ($identity['id'] ?? 0);

        $evento = $eventoUuid !== '' ? $this->getEvento($eventoUuid, $actorId) : null;
        if (! $evento || ! ($this->esSuperAdmin($actorId) || (int) $evento['user_id'] === $actorId)) {
            $this->getResponse()->setStatusCode(403);

            return new JsonModel(['ok' => false, 'error' => 'Solo el propietario del torneo o SuperAdmin puede traspasarlo']);
        }

        $target = $this->getUserByIdOrUuid($targetUserId, trim((string) ($data['user_uuid'] ?? '')));
        if (! $target) {
            $this->getResponse()->setStatusCode(422);

            return new JsonModel(['ok' => false, 'error' => 'Debes seleccionar un usuario destino válido']);
        }

        $nuevoOwnerId = (int) $target['id'];
        $anteriorOwnerId = (int) $evento['user_id'];

        $this->dbWrite(
            'UPDATE mod_eventos SET user_id = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?',
            [$nuevoOwnerId, (int) $evento['id']]
        );
        $this->agregarMiembroEvento((int) $evento['id'], $nuevoOwnerId);

        if ($anteriorOwnerId !== $nuevoOwnerId) {
            if ($mantenerAcceso) {
                $this->agregarMiembroEvento((int) $evento['id'], $anteriorOwnerId);
            } else {
                $this->dbWrite(
                    'DELETE FROM evento_user WHERE mod_evento_id = ? AND user_id = ?',
                    [(int) $evento['id'], $anteriorOwnerId]
                );
            }
        }

        $this->registrarLogAcceso((int) $evento['id'], $actorId, 'ajustes_traspaso_evento', [
            'anterior_owner_id' => $anteriorOwnerId,
            'nuevo_owner_id' => $nuevoOwnerId,
            'nuevo_owner_email' => $target['email'],
            'mantener_acceso_anterior' => $mantenerAcceso,
        ]);

        $perdioAcceso = (! $this->esSuperAdmin($actorId)) && ($actorId === $anteriorOwnerId) && ($nuevoOwnerId !== $actorId) && ! $mantenerAcceso;

        return new JsonModel([
            'ok' => true,
            'message' => 'Torneo traspasado correctamente a ' . $target['name'] . ' (' . $target['email'] . ')',
            'propietario' => $this->getPropietarioEvento($nuevoOwnerId),
            'miembros' => $this->getMiembrosEvento((int) $evento['id']),
            'perdio_acceso' => $perdioAcceso,
        ]);
    }

    // =====================================================================
    //  HELPERS PRIVADOS
    // =====================================================================

    private function extractPayload(): array
    {
        $post = $this->getRequest()->getPost()->toArray();
        if (! empty($post)) {
            return $post;
        }
        $json = json_decode((string) $this->getRequest()->getContent(), true);

        return is_array($json) ? $json : [];
    }

    private function esSuperAdmin(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $roles = $this->auth->getUserRoles($userId);

        return ! empty(array_intersect(['dios', 'ceo'], $roles));
    }

    private function puedeGestionarEvento(array $evento, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        if ($this->esSuperAdmin($userId) || (int) ($evento['user_id'] ?? 0) === $userId) {
            return true;
        }
        $row = $this->dbQuery(
            'SELECT 1 FROM evento_user WHERE mod_evento_id = ? AND user_id = ? LIMIT 1',
            [(int) $evento['id'], $userId]
        );

        return ! empty($row);
    }

    private function getUserByIdOrUuid(int $userId, string $userUuid = ''): ?array
    {
        if ($userId > 0) {
            return $this->dbCurrent('SELECT id, uuid, name, email FROM users WHERE id = ? LIMIT 1', [$userId]);
        }
        if ($userUuid !== '') {
            return $this->dbCurrent('SELECT id, uuid, name, email FROM users WHERE uuid = ? LIMIT 1', [$userUuid]);
        }

        return null;
    }

    private function getPropietarioEvento(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        return $this->dbCurrent('SELECT id, uuid, name, email FROM users WHERE id = ? LIMIT 1', [$userId]);
    }

    private function agregarMiembroEvento(int $eventoId, int $userId): void
    {
        if ($eventoId <= 0 || $userId <= 0) {
            return;
        }
        $exists = $this->dbQuery(
            'SELECT 1 FROM evento_user WHERE mod_evento_id = ? AND user_id = ? LIMIT 1',
            [$eventoId, $userId]
        );
        if (empty($exists)) {
            $this->dbWrite(
                'INSERT INTO evento_user (mod_evento_id, user_id, created_at, updated_at) VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                [$eventoId, $userId]
            );
        }
    }

    private function getMiembrosEvento(int $eventoId): array
    {
        return $this->dbQuery(
            'SELECT DISTINCT u.id, u.uuid, u.name, u.email
               FROM evento_user eu
               INNER JOIN users u ON u.id = eu.user_id
              WHERE eu.mod_evento_id = ?
              ORDER BY u.name ASC',
            [$eventoId]
        );
    }

    private function registrarLogAcceso(int $eventoId, int $actorId, string $accion, array $detalle): void
    {
        $this->dbWrite(
            "INSERT INTO mod_logs (uuid, id_evento, accion, detalle, ip, seccion, user_id, user_agent, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 'seccion_ajustes', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            [
                Uuid::uuid4()->toString(),
                $eventoId,
                $accion,
                json_encode($detalle, JSON_UNESCAPED_UNICODE),
                $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0',
                $actorId ?: null,
                substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'CLI'), 0, 250),
            ]
        );
    }

    private function getPdo(): \PDO
    {
        if (! $this->pdoSingleton) {
            $this->pdoSingleton = $this->db->getDriver()->getConnection()->getResource();
        }

        return $this->pdoSingleton;
    }

    private function getEvento(string $uuid, int $userId): ?array
    {
        $result = $this->dbQuery(
            'SELECT e.* FROM mod_eventos e WHERE e.uuid = ? LIMIT 1',
            [$uuid]
        );
        $row = $result[0] ?? null;

        return $row ? (array) $row : null;
    }

    private function getUltimoAjuste(int $eventoId): ?array
    {
        $result = $this->dbQuery(
            'SELECT * FROM mod_gestion_ajustes WHERE evento_id = ? ORDER BY id DESC, created_at DESC LIMIT 1',
            [$eventoId]
        );
        $row = $result[0] ?? null;

        return $row ? (array) $row : null;
    }

    private function getEventosPorUsuario(int $userId, string $deporte, bool $esSuperAdmin = false): array
    {
        if ($esSuperAdmin) {
            $result = $this->dbQuery(
                'SELECT DISTINCT e.*, u.name AS owner_name, u.email AS owner_email
                   FROM mod_eventos e
                   LEFT JOIN users u ON u.id = e.user_id
                   LEFT JOIN evento_user eu ON eu.mod_evento_id = e.id AND eu.user_id = ?
                  WHERE e.deporte = ?
                  ORDER BY (CASE WHEN e.user_id = ? OR eu.user_id IS NOT NULL THEN 0 ELSE 1 END) ASC,
                           e.created_at DESC,
                           e.id DESC',
                [$userId, $deporte, $userId]
            );
        } else {
            $result = $this->dbQuery(
                'SELECT DISTINCT e.*, u.name AS owner_name, u.email AS owner_email
                   FROM mod_eventos e
                   LEFT JOIN users u ON u.id = e.user_id
                   LEFT JOIN evento_user eu ON eu.mod_evento_id = e.id AND eu.user_id = ?
                  WHERE e.deporte = ? AND (e.user_id = ? OR eu.user_id IS NOT NULL)
                  ORDER BY e.created_at DESC, e.id DESC',
                [$userId, $deporte, $userId]
            );
        }

        $eventos = [];
        foreach ($result as $row) {
            $eventos[] = (array) $row;
        }

        return $eventos;
    }

    private function getPaises(): array
    {
        $result = $this->dbQuery('SELECT uuid, pais, sigla, icono FROM paises ORDER BY pais ASC');
        $paises = [];
        foreach ($result as $row) {
            $paises[] = (array) $row;
        }

        return $paises;
    }

    /**
     * Helper: ejecuta query y devuelve array de filas.
     */
    private function dbQuery(string $sql, array $params = []): array
    {
        try {
            if (! $this->pdoSingleton) {
                $this->pdoSingleton = $this->db->getDriver()->getConnection()->getResource();
            }
            $stmt = $this->pdoSingleton->prepare($sql);
            $stmt->execute($params);
            $out = [];
            while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                $out[] = $row;
            }

            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Helper: ejecuta query y devuelve la primera fila.
     */
    private function dbCurrent(string $sql, array $params = []): ?array
    {
        $rows = $this->dbQuery($sql, $params);

        return $rows[0] ?? null;
    }

    /**
     * Cache de conexión PDO para evitar problemas de visibilidad entre prepare() calls.
     */
    private ?\PDO $pdoSingleton = null;

    /**
     * Helper: ejecuta INSERT/UPDATE/DELETE.
     */
    private function dbWrite(string $sql, array $params = []): int|false
    {
        try {
            if (! $this->pdoSingleton) {
                $this->pdoSingleton = $this->db->getDriver()->getConnection()->getResource();
            }
            $stmt = $this->pdoSingleton->prepare($sql);
            $stmt->execute($params);
            $lastId = (int) $this->pdoSingleton->lastInsertId();

            return $lastId > 0 ? $lastId : 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Helper: ejecuta INSERT/UPDATE/DELETE, devuelve true/false.
     */
    private function dbExecute(string $sql, array $params = []): bool
    {
        try {
            $stmt = $this->db->getDriver()->getConnection()->getResource()->prepare($sql);
            $stmt->execute($params);

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
