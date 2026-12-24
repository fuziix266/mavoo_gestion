<?php

declare(strict_types=1);

namespace Ligas\Controller;

use Auth\Service\AuthService;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;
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

        $evento = null;
        $ultimoAjuste = null;

        if ($uuid) {
            $evento = $this->getEvento((string) $uuid, $userId);
            $ultimoAjuste = $evento ? $this->getUltimoAjuste((int) $evento['id']) : null;
        }

        $eventos = $this->getEventosPorUsuario($userId, $deporte);
        $paises = $this->getPaises();

        $menuEV = (object) [
            'uuid' => $evento['uuid'] ?? ($uuid ?? ''),
            'sedes' => (bool) $evento,
            'categorias' => (bool) $evento,
            'nominas' => (bool) $evento,
            'fixture' => (bool) $evento,
            'ranking' => (bool) $evento,
            'notificaciones' => (bool) $evento,
            'logs' => (bool) $evento,
        ];

        return new ViewModel([
            'deporte' => $deporte,
            'evento' => $evento,
            'ultimoAjuste' => $ultimoAjuste,
            'eventos' => $eventos,
            'paises' => $paises,
            'menuEV' => $menuEV,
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

        // Obtener o crear el evento
        if ($uuidPost !== '') {
            $eventoRows = $this->dbQuery(
                'SELECT * FROM mod_eventos WHERE uuid = ? LIMIT 1',
                [$uuidPost]
            );
            $evento = $eventoRows[0] ?? null;
            if (! $evento) {
                $this->getResponse()->setStatusCode(403);

                return new JsonModel(['error' => 'Acceso denegado']);
            }
        } else {
            $newUuid = Uuid::uuid4()->toString();
            $tituloInicial = trim((string) ($post['nombre_evento'] ?? '')) ?: 'Nuevo evento sin título';
            $this->dbWrite(
                'INSERT INTO mod_eventos (uuid, titulo, user_id, deporte, referencia_utc, created_at, updated_at)
                 VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                [$newUuid, $tituloInicial, $userId, $deporte]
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
            $this->dbWrite(
                'INSERT IGNORE INTO evento_user (mod_evento_id, user_id) VALUES (?, ?)',
                [(int) $evento['id'], $userId]
            );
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

        $camposFormulario = [
            'nombre_evento', 'fecha_inicio', 'pais_uuid', 'direccion',
            'correo_notificaciones', 'telefono', 'bloques_grupo', 'modalidad',
            'pagina_web', 'inscripciones_inicio', 'inscripciones_cierre',
            'restriccion_total', 'restriccion_diaria', 'descripcion_evento', 'valor_inscripcion',
        ];

        $datosAjuste = [
            'evento_id' => $evento['id'],
            'deporte' => $deporte,
            'afiche_promocional' => $ultimoAjuste['afiche_promocional'] ?? null,
            'afiche_promocional_min' => $ultimoAjuste['afiche_promocional_min'] ?? null,
            'campos_bloqueados' => json_encode($camposBloqueados),
            'referencia_utc' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
        ];

        $cambios = [];
        $camposNullSiVacio = [
            'fecha_inicio', 'inscripciones_inicio', 'inscripciones_cierre',
            'valor_inscripcion', 'bloques_grupo', 'restriccion_total', 'restriccion_diaria', 'pais_uuid',
        ];
        $camposNumericos = ['valor_inscripcion', 'restriccion_total', 'restriccion_diaria'];
        $camposFecha = ['fecha_inicio', 'inscripciones_inicio', 'inscripciones_cierre'];
        foreach ($camposFormulario as $campo) {
            $nuevoValor = $campo === 'descripcion_evento'
                ? ($post['editor'] ?? ($post['descripcion_evento'] ?? null))
                : ($post[$campo] ?? null);

            if (is_string($nuevoValor) && trim($nuevoValor) === '' && in_array($campo, $camposNullSiVacio, true)) {
                $nuevoValor = null;
            }
            if ($nuevoValor !== null && in_array($campo, $camposNumericos, true)) {
                $nuevoValor = is_numeric($nuevoValor) ? $nuevoValor : null;
            }
            if ($nuevoValor !== null && in_array($campo, $camposFecha, true)) {
                $nuevoValor = strtotime((string) $nuevoValor) !== false ? $nuevoValor : null;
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

        return $this->redirect()->toRoute('ligas.ajustes.edit', [
            'deporte' => $deporte,
            'uuid' => $uuidPost,
        ]);
    }

    // =====================================================================
    //  HELPERS PRIVADOS
    // =====================================================================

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
            'SELECT * FROM mod_gestion_ajustes WHERE evento_id = ? ORDER BY created_at DESC LIMIT 1',
            [$eventoId]
        );
        $row = $result[0] ?? null;

        return $row ? (array) $row : null;
    }

    private function getEventosPorUsuario(int $userId, string $deporte): array
    {
        $result = $this->dbQuery(
            'SELECT e.* FROM mod_eventos e
             INNER JOIN evento_user eu ON eu.mod_evento_id = e.id
             WHERE eu.user_id = ? AND e.deporte = ?
             ORDER BY e.created_at DESC',
            [$userId, $deporte]
        );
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
