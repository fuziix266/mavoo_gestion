<?php

declare(strict_types=1);

namespace Ligas\Controller;

use Auth\Service\AuthService;
use Laminas\Db\Adapter\Adapter;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;
use Ramsey\Uuid\Uuid;

/**
 * RankingController - Módulo Ligas
 *
 * Opera sobre las 3 tablas reales del esquema de rankings:
 *  - mod_gestion_rankings        (definición de rankings y escalas de puntajes del organizador)
 *  - mod_ranking_evento_asociado (asociación de un ranking + categorías + porcentajes a un evento)
 *  - mod_rankings                (puntos otorgados por jugador, categoría y evento)
 */
class RankingController extends AbstractActionController
{
    private AuthService $auth;

    private Adapter $db;

    private ?\PDO $pdoSingleton = null;

    public function __construct(AuthService $auth, Adapter $db)
    {
        $this->auth = $auth;
        $this->db = $db;
    }

    public function indexAction(): ViewModel
    {
        $deporte = $this->params()->fromRoute('deporte', 'padel');
        $uuid = $this->params()->fromRoute('uuid') ?: $this->params()->fromRoute('id');
        $identity = $this->auth->getIdentity() ?? [];
        $userId = (int) ($identity['id'] ?? 0);

        $evento = null;
        $rankings = [];
        $asociacion = null;
        $categorias = [];

        if ($uuid) {
            $eventoRow = $this->dbQuery('SELECT * FROM mod_eventos WHERE uuid = ? LIMIT 1', [$uuid]);
            $evento = $eventoRow[0] ?? null;
            if ($evento) {
                $rankings = $this->dbQuery(
                    'SELECT * FROM mod_gestion_rankings WHERE user_id = ? AND activo = 1 ORDER BY id ASC',
                    [(int) $evento['user_id']]
                );
                $asocRows = $this->dbQuery(
                    'SELECT * FROM mod_ranking_evento_asociado WHERE evento_id = ? LIMIT 1',
                    [(int) $evento['id']]
                );
                $asociacion = $asocRows[0] ?? null;
                $categorias = $this->dbQuery(
                    'SELECT c.*, cl.id AS cat_lista_id, cl.titulo, cl.subtitulo
                       FROM mod_gestion_categorias c
                       LEFT JOIN mod_gestion_categorias_listas cl ON cl.uuid = c.categoria
                      WHERE c.mod_evento_id = ? AND c.activo = 1
                      ORDER BY COALESCE(cl.orden, 999) ASC',
                    [(int) $evento['id']]
                );
                $evento['categorias'] = $categorias;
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
            'eventos' => $this->getEventos($deporte, $userId),
            'ultimoAjuste' => null,
            'paises' => [],
            'menuEV' => $menuEV,
            'rankings' => $rankings,
            'asociacion' => $asociacion,
            'categorias' => $categorias,
        ]);
    }

    public function storeAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'error' => 'Método no permitido']);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $uuid = $this->params()->fromRoute('uuid') ?: $this->params()->fromRoute('id');
        $eventoRow = $this->dbQuery('SELECT id, user_id FROM mod_eventos WHERE uuid = ? LIMIT 1', [$uuid]);
        $evento = $eventoRow[0] ?? null;
        if (! $evento) {
            return new JsonModel(['ok' => false, 'error' => 'Evento no encontrado']);
        }

        $newUuid = Uuid::uuid4()->toString();
        $ok = $this->dbWrite(
            'INSERT INTO mod_gestion_rankings
                (uuid, user_id, nombre_ranking, puntos_inscribirse, puntos_jugar_partido, puntos_fase_grupos,
                 puntos_32avos, puntos_16avos, puntos_8vos, puntos_cuartos, puntos_semis,
                 puntos_subcampeon, puntos_ganador, activo, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW(), NOW())',
            [
                $newUuid,
                (int) $evento['user_id'],
                trim((string) ($data['nombre_ranking'] ?? 'Ranking ' . date('Y'))),
                (int) ($data['puntos_inscribirse'] ?? 0),
                (int) ($data['puntos_jugar_partido'] ?? 10),
                (int) ($data['puntos_fase_grupos'] ?? 10),
                (int) ($data['puntos_32avos'] ?? 30),
                (int) ($data['puntos_16avos'] ?? 60),
                (int) ($data['puntos_8vos'] ?? 125),
                (int) ($data['puntos_cuartos'] ?? 250),
                (int) ($data['puntos_semis'] ?? 500),
                (int) ($data['puntos_subcampeon'] ?? 750),
                (int) ($data['puntos_ganador'] ?? 1000),
            ]
        );

        return new JsonModel(['ok' => (bool) $ok, 'uuid' => $newUuid]);
    }

    public function editAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'error' => 'Método no permitido']);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $rankingUuid = $this->params()->fromRoute('ranking_uuid')
            ?: ($this->params()->fromRoute('uuid') ?: ($data['ranking_uuid'] ?? null));
        if (! $rankingUuid) {
            return new JsonModel(['ok' => false, 'error' => 'ranking_uuid requerido']);
        }

        $ok = $this->dbWrite(
            'UPDATE mod_gestion_rankings
                SET nombre_ranking = ?,
                    puntos_inscribirse = ?,
                    puntos_jugar_partido = ?,
                    puntos_fase_grupos = ?,
                    puntos_32avos = ?,
                    puntos_16avos = ?,
                    puntos_8vos = ?,
                    puntos_cuartos = ?,
                    puntos_semis = ?,
                    puntos_subcampeon = ?,
                    puntos_ganador = ?,
                    updated_at = NOW()
              WHERE uuid = ?',
            [
                trim((string) ($data['nombre_ranking'] ?? 'Ranking')),
                (int) ($data['puntos_inscribirse'] ?? 0),
                (int) ($data['puntos_jugar_partido'] ?? 10),
                (int) ($data['puntos_fase_grupos'] ?? 10),
                (int) ($data['puntos_32avos'] ?? 30),
                (int) ($data['puntos_16avos'] ?? 60),
                (int) ($data['puntos_8vos'] ?? 125),
                (int) ($data['puntos_cuartos'] ?? 250),
                (int) ($data['puntos_semis'] ?? 500),
                (int) ($data['puntos_subcampeon'] ?? 750),
                (int) ($data['puntos_ganador'] ?? 1000),
                $rankingUuid,
            ]
        );

        return new JsonModel(['ok' => (bool) $ok]);
    }

    public function destroyAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $ident = $this->params()->fromRoute('id') ?: ($data['ranking_uuid'] ?? ($data['id'] ?? null));
        if (! $ident) {
            return new JsonModel(['ok' => false, 'error' => 'Identificador de ranking requerido']);
        }
        if (ctype_digit((string) $ident)) {
            $ok = $this->dbWrite('UPDATE mod_gestion_rankings SET activo = 0, updated_at = NOW() WHERE id = ?', [(int) $ident]);
        } else {
            $ok = $this->dbWrite('UPDATE mod_gestion_rankings SET activo = 0, updated_at = NOW() WHERE uuid = ?', [$ident]);
        }

        return new JsonModel(['ok' => (bool) $ok]);
    }

    public function asociarAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $eventoUuid = $this->params()->fromRoute('uuid') ?: $this->params()->fromRoute('id');
        $rankingUuid = $data['ranking_uuid'] ?? null;
        $categorias = $data['categorias'] ?? [];
        $porcentajes = $data['porcentajes'] ?? [];

        if (! $eventoUuid || ! $rankingUuid) {
            return new JsonModel(['ok' => false, 'error' => 'evento y ranking_uuid requeridos']);
        }
        $eventoRow = $this->dbQuery('SELECT id FROM mod_eventos WHERE uuid = ? LIMIT 1', [$eventoUuid]);
        $eventoId = (int) ($eventoRow[0]['id'] ?? 0);
        if (! $eventoId) {
            return new JsonModel(['ok' => false, 'error' => 'Evento no encontrado']);
        }

        $this->dbWrite('DELETE FROM mod_ranking_evento_asociado WHERE evento_id = ?', [$eventoId]);
        $ok = $this->dbWrite(
            'INSERT INTO mod_ranking_evento_asociado (evento_id, ranking_uuid, categorias, porcentajes, created_at, updated_at)
             VALUES (?, ?, ?, ?, NOW(), NOW())',
            [$eventoId, $rankingUuid, json_encode($categorias), json_encode($porcentajes)]
        );

        return new JsonModel(['ok' => (bool) $ok]);
    }

    public function desasociarAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false]);
        }
        $eventoUuid = $this->params()->fromRoute('uuid') ?: $this->params()->fromRoute('id');
        $eventoRow = $this->dbQuery('SELECT id FROM mod_eventos WHERE uuid = ? LIMIT 1', [$eventoUuid]);
        $eventoId = (int) ($eventoRow[0]['id'] ?? 0);
        if (! $eventoId) {
            return new JsonModel(['ok' => false, 'error' => 'Evento no encontrado']);
        }
        $ok = $this->dbWrite('DELETE FROM mod_ranking_evento_asociado WHERE evento_id = ?', [$eventoId]);

        return new JsonModel(['ok' => (bool) $ok]);
    }

    public function aplicarAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false]);
        }
        $eventoUuid = $this->params()->fromRoute('uuid') ?: $this->params()->fromRoute('id');
        $eventoRow = $this->dbQuery('SELECT id FROM mod_eventos WHERE uuid = ? LIMIT 1', [$eventoUuid]);
        $eventoId = (int) ($eventoRow[0]['id'] ?? 0);
        if (! $eventoId) {
            return new JsonModel(['ok' => false, 'error' => 'Evento no encontrado']);
        }

        $asocRows = $this->dbQuery('SELECT * FROM mod_ranking_evento_asociado WHERE evento_id = ? LIMIT 1', [$eventoId]);
        $asoc = $asocRows[0] ?? null;
        if (! $asoc) {
            return new JsonModel(['ok' => false, 'error' => 'No hay ranking asociado a este evento']);
        }

        $rankingRows = $this->dbQuery('SELECT * FROM mod_gestion_rankings WHERE uuid = ? LIMIT 1', [$asoc['ranking_uuid']]);
        $ranking = $rankingRows[0] ?? null;
        if (! $ranking) {
            return new JsonModel(['ok' => false, 'error' => 'Ranking no encontrado']);
        }

        $progRows = $this->dbQuery('SELECT duelos FROM mod_gestion_fixture_prog WHERE mod_evento_id = ? LIMIT 1', [$eventoId]);
        $duelos = json_decode((string) ($progRows[0]['duelos'] ?? '[]'), true) ?: [];

        $fases = [
            'GRUPOS' => 1, 'FASE PREVIA' => 2, '32AVOS DE FINAL' => 3,
            '16AVOS DE FINAL' => 4, 'OCTAVOS DE FINAL' => 5, 'CUARTOS DE FINAL' => 6,
            'SEMIFINAL' => 7, 'FINAL' => 8,
        ];
        $puntosMap = [
            'GRUPOS' => ['ganador' => 'puntos_fase_grupos', 'perdedor' => 'puntos_fase_grupos'],
            '32AVOS DE FINAL' => ['ganador' => 'puntos_16avos', 'perdedor' => 'puntos_32avos'],
            '16AVOS DE FINAL' => ['ganador' => 'puntos_8vos', 'perdedor' => 'puntos_16avos'],
            'OCTAVOS DE FINAL' => ['ganador' => 'puntos_cuartos', 'perdedor' => 'puntos_8vos'],
            'CUARTOS DE FINAL' => ['ganador' => 'puntos_semis', 'perdedor' => 'puntos_cuartos'],
            'SEMIFINAL' => ['ganador' => 'puntos_subcampeon', 'perdedor' => 'puntos_semis'],
            'FINAL' => ['ganador' => 'puntos_ganador', 'perdedor' => 'puntos_subcampeon'],
        ];

        $asocCats = array_map('intval', json_decode((string) $asoc['categorias'], true) ?: []);
        $asocPorcs = json_decode((string) $asoc['porcentajes'], true) ?: [];

        // Mapear categorías activas del evento
        $catRows = $this->dbQuery(
            'SELECT c.id, c.uuid, c.partidos, cl.id AS cat_lista_id
               FROM mod_gestion_categorias c
               LEFT JOIN mod_gestion_categorias_listas cl ON cl.uuid = c.categoria
              WHERE c.mod_evento_id = ? AND c.activo = 1',
            [$eventoId]
        );
        $catsById = [];
        $nominasByCatOrden = [];
        foreach ($catRows as $cr) {
            $cid = (int) $cr['id'];
            $catsById[$cid] = $cr;
            $noms = $this->dbQuery(
                'SELECT n.orden, n.uuid, nd.user_uuid, u.id AS user_id
                   FROM mod_gestion_nominas n
                   INNER JOIN mod_gestion_nominas_detalles nd ON nd.mod_gestion_nomina_uuid = n.uuid AND nd.activo = 1
                   INNER JOIN users u ON u.uuid = nd.user_uuid
                  WHERE n.mod_gestion_categoria_uuid = ?',
                [$cr['uuid']]
            );
            foreach ($noms as $nm) {
                $nominasByCatOrden[$cid][(int) $nm['orden']][] = (int) $nm['user_id'];
            }
        }

        $usuarios = [];
        foreach ($duelos as $duelo) {
            if (empty($duelo['ganador'])) {
                continue;
            }
            $cid = (int) ($duelo['categoria_id'] ?? 0);
            $pIdx = (int) ($duelo['partido_idx'] ?? 0);
            if (! isset($catsById[$cid])) {
                continue;
            }
            $partidos = json_decode((string) ($catsById[$cid]['partidos'] ?? '[]'), true) ?: [];
            $partido = $partidos[$pIdx - 1] ?? null;
            if (! $partido || empty($partido['fase'])) {
                continue;
            }
            $fase = (string) $partido['fase'];
            $usersA = is_numeric($partido['parejaA'] ?? null) ? ($nominasByCatOrden[$cid][(int) $partido['parejaA']] ?? []) : [];
            $usersB = is_numeric($partido['parejaB'] ?? null) ? ($nominasByCatOrden[$cid][(int) $partido['parejaB']] ?? []) : [];
            $ganadores = ($duelo['ganador'] === 'parejaA') ? $usersA : $usersB;

            foreach (array_merge($usersA, $usersB) as $uid) {
                $res = in_array($uid, $ganadores, true) ? 'ganador' : 'perdedor';
                $clave = "{$uid}-{$cid}";
                $val = $fases[$fase] ?? 1;
                if (! isset($usuarios[$clave]) || $val > $usuarios[$clave]['fase_valor']) {
                    $usuarios[$clave] = [
                        'user_id' => $uid,
                        'categoria_id' => $cid,
                        'categoria_id_r' => $catsById[$cid]['cat_lista_id'] ? (int) $catsById[$cid]['cat_lista_id'] : null,
                        'fase' => $fase,
                        'fase_valor' => $val,
                        'resultado' => $res,
                    ];
                }
            }
        }

        $this->dbWrite('DELETE FROM mod_rankings WHERE evento_id = ?', [$eventoId]);
        $insertados = 0;
        foreach ($usuarios as $u) {
            if (! empty($asocCats) && ! in_array($u['categoria_id'], $asocCats, true)) {
                continue;
            }
            $porc = 1.0;
            foreach ($asocPorcs as $item) {
                if (str_starts_with((string) $item, $u['categoria_id'] . '_')) {
                    $parts = explode('_', (string) $item);
                    $porc = isset($parts[1]) ? (float) $parts[1] : 1.0;
                    break;
                }
            }
            $campo = $puntosMap[$u['fase']][$u['resultado']] ?? 'puntos_fase_grupos';
            $pts = (int) round(((int) ($ranking[$campo] ?? 0)) * $porc);

            $ok = $this->dbWrite(
                'INSERT INTO mod_rankings
                    (uuid, ranking_uuid, user_id, categoria_id, categoria_id_r, puntos, porc, evento_id, fase, resultado, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
                [
                    Uuid::uuid4()->toString(),
                    $asoc['ranking_uuid'],
                    $u['user_id'],
                    $u['categoria_id'],
                    $u['categoria_id_r'],
                    $pts,
                    $porc,
                    $eventoId,
                    $u['fase'],
                    $u['resultado'],
                ]
            );
            if ($ok) {
                $insertados++;
            }
        }

        return new JsonModel(['ok' => true, 'aplicados' => $insertados]);
    }

    public function manualAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $rankingRowUuid = $this->params()->fromRoute('ranking_uuid') ?: ($data['ranking_uuid'] ?? null);
        if (! $rankingRowUuid) {
            return new JsonModel(['ok' => false, 'error' => 'ranking_uuid requerido']);
        }
        $catManual = isset($data['categoria_manual']) && $data['categoria_manual'] !== '' ? (int) $data['categoria_manual'] : null;
        $ptsManual = isset($data['puntos_manual']) && $data['puntos_manual'] !== '' ? (int) $data['puntos_manual'] : null;

        $ok = $this->dbWrite(
            'UPDATE mod_rankings SET categoria_manual = ?, puntos_manual = ?, updated_at = NOW() WHERE uuid = ?',
            [$catManual, $ptsManual, $rankingRowUuid]
        );

        return new JsonModel(['ok' => (bool) $ok]);
    }

    // =================== HELPERS ===================

    private function getEventos(string $deporte, int $userId): array
    {
        if (! $this->tableExists('mod_eventos')) {
            return [];
        }

        return $this->dbQuery(
            'SELECT id, uuid, titulo, inscripcion, referencia_utc FROM mod_eventos WHERE deporte = ? ORDER BY referencia_utc DESC LIMIT 30',
            [$deporte]
        );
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

    private function getPdo(): \PDO
    {
        if (! $this->pdoSingleton) {
            $this->pdoSingleton = $this->db->getDriver()->getConnection()->getResource();
        }

        return $this->pdoSingleton;
    }

    private function dbQuery(string $sql, array $params = []): array
    {
        try {
            $stmt = $this->getPdo()->prepare($sql);
            $stmt->execute($params);

            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('[RankingController::dbQuery] ' . $e->getMessage());

            return [];
        }
    }

    private function dbWrite(string $sql, array $params = []): bool
    {
        try {
            $stmt = $this->getPdo()->prepare($sql);
            $stmt->execute($params);

            return true;
        } catch (\Throwable $e) {
            error_log('[RankingController::dbWrite] ' . $e->getMessage());

            return false;
        }
    }
}
