<?php

declare(strict_types=1);

namespace Ligas\Controller;

use Auth\Service\AuthService;
use Laminas\Db\Adapter\Adapter;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;
use Ramsey\Uuid\Uuid;

class SedesController extends AbstractActionController
{
    private Adapter $db;

    private AuthService $auth;

    public function __construct(AuthService $auth, Adapter $db)
    {
        $this->auth = $auth;
        $this->db = $db;
    }

    public function indexAction(): ViewModel
    {
        $deporte = $this->params()->fromRoute('deporte', 'padel');
        $uuid = $this->params()->fromRoute('uuid') ?: $this->params()->fromRoute('id');
        $identity = $this->auth->getIdentity();
        $sedes = [];
        $sedesLista = [];
        $evento = null;
        $total_bloques = 0;
        $total_requerido = 0;

        if ($uuid) {
            $eventoResult = $this->dbQuery(
                'SELECT e.* FROM mod_eventos e WHERE e.uuid = ? LIMIT 1',
                [$uuid]
            );
            $evento = $eventoResult[0] ?? null;

            if ($evento) {
                $sedesRows = $this->dbQuery(
                    'SELECT * FROM mod_gestion_sedes
                      WHERE mod_evento_id = ? AND activo = 1
                      ORDER BY fecha_inicio ASC',
                    [(int) $evento['id']]
                );
                foreach ($sedesRows as &$sedeRow) {
                    $sedeId = (int) $sedeRow['id'];
                    $sedeRow['canchas'] = $this->dbQuery(
                        'SELECT sc.*, sl.nombre AS sede_nombre, sl.direccion AS sede_direccion
                           FROM mod_gestion_sedes_canchas sc
                           LEFT JOIN mod_gestion_sedes_listas sl ON sl.uuid = sc.sede_lista_uuid
                          WHERE sc.mod_gestion_sede_id = ? AND sc.activo = 1
                          ORDER BY sc.id ASC',
                        [$sedeId]
                    );
                    $sedeRow['restricciones'] = $this->dbQuery(
                        'SELECT * FROM mod_gestion_sedes_restricciones
                          WHERE mod_gestion_sede_id = ? AND activo = 1
                          ORDER BY hora_inicio ASC',
                        [$sedeId]
                    );
                }
                unset($sedeRow);
                $sedes = $sedesRows;

                $ajRow = $this->dbQuery('SELECT bloques_grupo FROM mod_gestion_ajustes WHERE evento_id = ? ORDER BY id DESC LIMIT 1', [(int) $evento['id']]);
                $bloquesGrupo = $ajRow[0]['bloques_grupo'] ?? '01:00';
                foreach ($sedesRows as $sRow) {
                    $canchasTot = array_sum(array_map(fn ($c) => (int) ($c['cantidad'] ?? 0), $sRow['canchas'] ?? []));
                    $bloquesList = function_exists('calcular_bloques') ? calcular_bloques($sRow['fecha_inicio'] ?? '', $sRow['fecha_cierre'] ?? '', $bloquesGrupo ?: '01:00') : [];
                    $total_bloques += count($bloquesList) * $canchasTot;
                }
                $catsRows = $this->dbQuery('SELECT partidos FROM mod_gestion_categorias WHERE mod_evento_id = ? AND activo = 1', [(int) $evento['id']]);
                foreach ($catsRows as $cRow) {
                    $pArr = json_decode((string) ($cRow['partidos'] ?? '[]'), true);
                    if (is_array($pArr)) {
                        $total_requerido += count($pArr);
                    }
                }

                $sedesLista = $this->dbQuery(
                    'SELECT * FROM mod_gestion_sedes_listas
                      WHERE deporte = ?
                      ORDER BY nombre ASC',
                    [$deporte]
                );
            }
        }

        $menuEV = (object) [
            'uuid' => $evento['uuid'] ?? ($uuid ?? ''),
            'sedes' => (bool) $evento, 'categorias' => (bool) $evento, 'nominas' => (bool) $evento,
            'fixture' => (bool) $evento, 'ranking' => (bool) $evento, 'notificaciones' => (bool) $evento, 'logs' => (bool) $evento,
        ];

        return new ViewModel([
            'deporte' => $deporte,
            'uuid' => $uuid,
            'evento' => $evento,
            'eventos' => $this->getEventos($deporte, $identity['id'] ?? 0),
            'sedes' => $sedes,
            'sedesLista' => $sedesLista,
            'ultimoAjuste' => null,
            'paises' => [],
            'menuEV' => $menuEV,
            'total_bloques' => $total_bloques,
            'total_requerido' => $total_requerido,
        ]);
    }

    public function agregarDiaAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'error' => 'Método no permitido']);
        }
        $deporte = $this->params()->fromRoute('deporte', 'padel');
        $uuid = $this->params()->fromRoute('uuid') ?: $this->params()->fromRoute('id');
        $post = $this->getRequest()->getPost()->toArray();
        $fechaInicio = $post['fecha_inicio'] ?? null;
        $fechaCierre = $post['fecha_cierre'] ?? null;
        if (! $fechaInicio || ! $fechaCierre) {
            return new JsonModel(['ok' => false, 'error' => 'Fechas requeridas']);
        }
        if (strtotime((string) $fechaCierre) <= strtotime((string) $fechaInicio)) {
            return new JsonModel(['ok' => false, 'error' => 'La fecha de cierre debe ser posterior a la de inicio']);
        }
        $newUuid = Uuid::uuid4()->toString();
        $eventoRow = $this->dbQuery(
            'SELECT id FROM mod_eventos WHERE uuid = ?',
            [$uuid]
        );
        $eventoId = (int) ($eventoRow[0]['id'] ?? 0);
        if (! $eventoId) {
            return new JsonModel(['ok' => false, 'error' => 'Evento no encontrado']);
        }
        $ok = $this->dbWrite(
            'INSERT INTO mod_gestion_sedes (uuid, mod_evento_id, fecha_inicio, fecha_cierre, referencia_utc, activo, created_at, updated_at)
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), 1, NOW(), NOW())',
            [$newUuid, $eventoId, $fechaInicio, $fechaCierre]
        );

        return new JsonModel([
            'ok' => (bool) $ok,
            'uuid' => $newUuid,
            'message' => $ok ? 'Día creado correctamente' : 'Error al crear',
        ]);
    }

    public function agregarCanchaAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'error' => 'Método no permitido']);
        }
        $post = $this->getRequest()->getPost()->toArray();
        $sedeId = (int) ($post['mod_gestion_sede_id'] ?? 0);
        $sedeListaUuid = trim((string) ($post['sede_lista_uuid'] ?? ''));
        $cantidad = max(1, (int) ($post['cantidad'] ?? 1));
        if (! $sedeId || $sedeListaUuid === '') {
            return new JsonModel(['ok' => false, 'error' => 'Datos requeridos']);
        }
        $canchaUuid = Uuid::uuid4()->toString();
        $ok = $this->dbWrite(
            'INSERT INTO mod_gestion_sedes_canchas (uuid, sede_lista_uuid, mod_gestion_sede_id, cantidad, activo, created_at, updated_at)
             VALUES (?, ?, ?, ?, 1, NOW(), NOW())',
            [$canchaUuid, $sedeListaUuid, $sedeId, $cantidad]
        );

        return new JsonModel([
            'ok' => (bool) $ok,
            'uuid' => $canchaUuid,
            'message' => $ok ? 'Cancha agregada' : 'Error al agregar',
        ]);
    }

    public function agregarRestriccionesAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'error' => 'Método no permitido']);
        }
        $post = $this->getRequest()->getPost()->toArray();
        $sedeId = (int) ($post['mod_gestion_sede_id'] ?? 0);
        $horas = (array) ($post['hora_inicio'] ?? []);
        if (! $sedeId) {
            return new JsonModel(['ok' => false, 'error' => 'Sede requerida']);
        }
        // Soft-delete de restricciones previas para preservar integridad referencial con nóminas
        $this->dbWrite('UPDATE mod_gestion_sedes_restricciones SET activo = 0, updated_at = NOW() WHERE mod_gestion_sede_id = ?', [$sedeId]);
        $ok = true;
        foreach ($horas as $h) {
            $h = trim((string) $h);
            if ($h === '') {
                continue;
            }
            $r = $this->dbWrite(
                'INSERT INTO mod_gestion_sedes_restricciones (uuid, mod_gestion_sede_id, hora_inicio, activo, created_at, updated_at)
                 VALUES (?, ?, ?, 1, NOW(), NOW())',
                [Uuid::uuid4()->toString(), $sedeId, $h]
            );
            $ok = $ok && $r;
        }

        return new JsonModel([
            'ok' => (bool) $ok,
            'message' => $ok ? 'Restricciones actualizadas' : 'Error parcial',
        ]);
    }

    public function desactivarAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'error' => 'Método no permitido']);
        }
        $id = $this->params()->fromRoute('uuid') ?: $this->params()->fromRoute('id');
        $ok = $this->dbWrite('UPDATE mod_gestion_sedes SET activo = 0, updated_at = NOW() WHERE uuid = ?', [$id]);

        return new JsonModel([
            'ok' => (bool) $ok,
            'message' => $ok ? 'Sede desactivada' : 'Error',
        ]);
    }

    public function desactivarCanchaAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'error' => 'Método no permitido']);
        }
        $id = $this->params()->fromRoute('uuid') ?: $this->params()->fromRoute('id');
        $ok = $this->dbWrite('UPDATE mod_gestion_sedes_canchas SET activo = 0, updated_at = NOW() WHERE uuid = ?', [$id]);

        return new JsonModel([
            'ok' => (bool) $ok,
            'message' => $ok ? 'Cancha desactivada' : 'Error',
        ]);
    }

    public function getSedeListaAction(): JsonModel
    {
        $id = $this->params()->fromRoute('uuid') ?: $this->params()->fromRoute('id');
        $rows = $this->dbQuery(
            'SELECT uuid, nombre, direccion FROM mod_gestion_sedes_listas WHERE uuid = ?',
            [$id]
        );
        if (empty($rows)) {
            return new JsonModel(['error' => 'Sede no encontrada']);
        }

        return new JsonModel($rows[0]);
    }

    public function storeSedeListaAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'error' => 'Método no permitido']);
        }
        $deporte = $this->params()->fromRoute('deporte', 'padel');
        $post = $this->getRequest()->getPost()->toArray();
        $eventoUuid = $this->params()->fromRoute('uuid');
        $nombre = trim((string) ($post['nombre'] ?? ''));
        $direccion = trim((string) ($post['direccion'] ?? ''));
        if ($nombre === '') {
            return new JsonModel(['ok' => false, 'error' => 'Nombre requerido']);
        }

        $identity = $this->auth->getIdentity() ?? [];
        $userId = (int) ($identity['id'] ?? 0);
        if ($eventoUuid) {
            $ev = $this->dbQuery('SELECT user_id FROM mod_eventos WHERE uuid = ? LIMIT 1', [$eventoUuid]);
            if (! empty($ev[0]['user_id'])) {
                $userId = (int) $ev[0]['user_id'];
            }
        }

        $newUuid = Uuid::uuid4()->toString();
        $ok = $this->dbWrite(
            'INSERT INTO mod_gestion_sedes_listas (uuid, user_id, deporte, nombre, direccion, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, NOW(), NOW())',
            [$newUuid, $userId, $deporte, $nombre, $direccion]
        );

        return new JsonModel([
            'ok' => (bool) $ok,
            'uuid' => $newUuid,
            'message' => $ok ? 'Sede guardada' : 'Error al guardar',
        ]);
    }

    public function updateSedeListaAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'error' => 'Método no permitido']);
        }
        $post = $this->getRequest()->getPost()->toArray();
        $sedeListaUuid = $this->params()->fromRoute('id') ?: ($post['sede_lista_uuid'] ?? null);
        $nombre = trim((string) ($post['nombre'] ?? ''));
        $direccion = trim((string) ($post['direccion'] ?? ''));
        if (! $sedeListaUuid || $nombre === '') {
            return new JsonModel(['ok' => false, 'error' => 'Datos requeridos']);
        }
        $ok = $this->dbWrite(
            'UPDATE mod_gestion_sedes_listas SET nombre = ?, direccion = ?, updated_at = NOW() WHERE uuid = ?',
            [$nombre, $direccion, $sedeListaUuid]
        );

        return new JsonModel([
            'ok' => (bool) $ok,
            'uuid' => $sedeListaUuid,
            'message' => $ok ? 'Sede actualizada' : 'Error al actualizar',
        ]);
    }

    // =================== HELPERS ===================

    private function getEventos(string $deporte, int $userId): array
    {
        if (! $this->tableExists('mod_eventos')) {
            return [];
        }
        try {
            $rows = $this->dbQuery(
                'SELECT e.id, e.uuid, e.titulo, e.inscripcion, e.referencia_utc
                 FROM mod_eventos e
                 WHERE e.deporte = ?
                 ORDER BY e.referencia_utc DESC LIMIT 30',
                [$deporte]
            );

            return $rows;
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function tableExists(string $t): bool
    {
        try {
            $stmt = $this->getPdo()->prepare('SHOW TABLES LIKE ?');
            $stmt->execute([$t]);

            return (bool) $stmt->fetch(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function dbQuery(string $sql, array $params = []): array
    {
        try {
            $pdo = $this->getPdo();
            $stmt = $pdo->prepare($sql);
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

    private function dbWrite(string $sql, array $params = []): bool
    {
        try {
            $pdo = $this->getPdo();
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Cache de conexión PDO singleton para visibilidad entre statements.
     */
    private ?\PDO $pdoSingleton = null;

    private function getPdo(): \PDO
    {
        if (! $this->pdoSingleton) {
            $this->pdoSingleton = $this->db->getDriver()->getConnection()->getResource();
        }

        return $this->pdoSingleton;
    }
}
