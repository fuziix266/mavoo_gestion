<?php

declare(strict_types=1);

namespace Jugador\Controller;

use Jugador\Service\AuthService;
use Laminas\Db\Adapter\AdapterInterface;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;

class IndexController extends AbstractActionController
{
    private AdapterInterface $db;

    private AuthService $auth;

    private ?\PDO $pdo = null;

    public function __construct(AdapterInterface $db, AuthService $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    public function indexAction(): ViewModel
    {
        $identity = $this->auth->getIdentity() ?? [];
        $userId = (int) ($identity['id'] ?? 0);

        $statEventos = 0;
        $statDisciplinas = 0;
        $statRanking = 0;

        if ($userId && $this->tableExists('evento_user') && $this->tableExists('mod_eventos')) {
            $row = $this->dbOne(
                'SELECT COUNT(DISTINCT e.id) AS total_eventos, COUNT(DISTINCT e.deporte) AS total_disciplinas
                   FROM mod_eventos e
                   INNER JOIN evento_user eu ON eu.mod_evento_id = e.id
                  WHERE eu.user_id = ?',
                [$userId]
            );
            $statEventos = (int) ($row['total_eventos'] ?? 0);
            $statDisciplinas = (int) ($row['total_disciplinas'] ?? 0);
        }

        if ($userId && $this->tableExists('jugador_membresias_fepachi')) {
            $row = $this->dbOne(
                'SELECT COALESCE(SUM(puntos), 0) AS pts FROM jugador_membresias_fepachi WHERE user_id = ?',
                [$userId]
            );
            $statRanking = (int) ($row['pts'] ?? 0);
        }

        return new ViewModel([
            'user' => $identity,
            'stat_eventos' => $statEventos,
            'stat_partidos' => 0,
            'stat_ranking' => $statRanking,
            'stat_disciplinas' => $statDisciplinas,
        ]);
    }

    public function carreraAction(): ViewModel
    {
        $userId = $this->auth->getUserId();
        $eventos = [];

        if ($userId && $this->tableExists('mod_eventos')) {
            $eventos = $this->dbAll(
                'SELECT e.uuid, e.titulo, e.deporte, e.referencia_utc,
                        a.nombre_evento, a.fecha_inicio, a.afiche_promocional_min
                   FROM mod_eventos e
                   LEFT JOIN (
                       SELECT a1.evento_id, a1.nombre_evento, a1.fecha_inicio, a1.afiche_promocional_min
                         FROM mod_gestion_ajustes a1
                         INNER JOIN (
                             SELECT evento_id, MAX(id) AS max_id FROM mod_gestion_ajustes GROUP BY evento_id
                         ) a2 ON a2.max_id = a1.id
                   ) a ON a.evento_id = e.id
                  WHERE e.user_id = ?
                     OR EXISTS (SELECT 1 FROM evento_user eu WHERE eu.mod_evento_id = e.id AND eu.user_id = ?)
                  ORDER BY e.referencia_utc DESC
                  LIMIT 20',
                [$userId, $userId]
            );
        }

        return new ViewModel([
            'user' => $this->auth->getIdentity() ?? [],
            'eventos' => $eventos,
        ]);
    }

    public function disciplinasAction(): ViewModel
    {
        $deportes = $this->tableExists('deportes')
            ? $this->dbAll('SELECT uuid, deporte, alias, activo FROM deportes WHERE activo = 1 ORDER BY deporte')
            : [];

        return new ViewModel([
            'user' => $this->auth->getIdentity() ?? [],
            'deportes' => $deportes,
        ]);
    }

    public function eventosAction(): ViewModel
    {
        $eventos = $this->tableExists('mod_eventos')
            ? $this->dbAll('SELECT uuid, titulo, deporte, inscripcion, referencia_utc FROM mod_eventos ORDER BY referencia_utc DESC LIMIT 30')
            : [];

        return new ViewModel([
            'user' => $this->auth->getIdentity() ?? [],
            'eventos' => $eventos,
        ]);
    }

    public function carreraAjustesAction(): ViewModel
    {
        $user = $this->auth->getIdentity() ?? [];

        return new ViewModel([
            'user' => $user,
            'profile' => $user,
        ]);
    }

    public function deporteAction(): ViewModel
    {
        $deporte = (string) $this->params()->fromRoute('id', 'padel');
        $userId = (int) ($this->auth->getUserId() ?? 0);

        $eventos = $this->tableExists('mod_eventos')
            ? $this->dbAll(
                'SELECT uuid, titulo, inscripcion, referencia_utc
                   FROM mod_eventos
                  WHERE deporte = ?
                  ORDER BY referencia_utc DESC
                  LIMIT 10',
                [$deporte]
            )
            : [];

        $rankings = [];
        if ($userId && $deporte === 'padel' && $this->tableExists('jugador_membresias_fepachi')) {
            $rankings = $this->dbAll(
                'SELECT categoria, federacion, puntos, estado, membership_id
                   FROM jugador_membresias_fepachi
                  WHERE user_id = ?
                  ORDER BY puntos DESC',
                [$userId]
            );
        }

        return new ViewModel([
            'user' => $this->auth->getIdentity() ?? [],
            'deporte' => $deporte,
            'eventos' => $eventos,
            'rankings' => $rankings,
        ]);
    }

    public function reservasAction(): ViewModel
    {
        $reservas = $this->tableExists('reservas')
            ? $this->dbAll('SELECT id, fecha, hora_inicio, hora_fin, total_pago, estado FROM reservas ORDER BY fecha DESC LIMIT 30')
            : [];

        return new ViewModel([
            'user' => $this->auth->getIdentity() ?? [],
            'reservas' => $reservas,
        ]);
    }

    public function cursosAction(): ViewModel
    {
        $cursos = $this->tableExists('mod_gestion_ajustes')
            ? $this->dbAll(
                'SELECT id, nombre_evento, deporte, fecha_inicio, valor_inscripcion
                   FROM mod_gestion_ajustes
                  WHERE fecha_inicio >= CURDATE()
                  ORDER BY fecha_inicio ASC
                  LIMIT 30'
            )
            : [];

        return new ViewModel([
            'user' => $this->auth->getIdentity() ?? [],
            'cursos' => $cursos,
        ]);
    }

    public function clasesAction(): ViewModel
    {
        $sedes = $this->tableExists('mod_gestion_sedes')
            ? $this->dbAll(
                'SELECT uuid, fecha_inicio, fecha_cierre, activo
                   FROM mod_gestion_sedes
                  WHERE activo = 1
                  ORDER BY fecha_inicio ASC
                  LIMIT 30'
            )
            : [];

        return new ViewModel([
            'user' => $this->auth->getIdentity() ?? [],
            'sedes' => $sedes,
        ]);
    }

    public function nominasAction(): ViewModel
    {
        $nominas = $this->tableExists('mod_gestion_nominas')
            ? $this->dbAll('SELECT id, uuid, rankingt_auto, rankingt_manual, orden FROM mod_gestion_nominas ORDER BY orden LIMIT 30')
            : [];

        return new ViewModel([
            'user' => $this->auth->getIdentity() ?? [],
            'nominas' => $nominas,
        ]);
    }

    public function estadisticasAction(): ViewModel
    {
        $stats = ['eventos' => 0, 'usuarios' => 0, 'sedes' => 0, 'reservas' => 0];
        if ($this->tableExists('mod_eventos')) {
            $stats['eventos'] = (int) (($this->dbOne('SELECT COUNT(*) AS c FROM mod_eventos')['c'] ?? 0));
        }
        if ($this->tableExists('users')) {
            $stats['usuarios'] = (int) (($this->dbOne('SELECT COUNT(*) AS c FROM users')['c'] ?? 0));
        }
        if ($this->tableExists('mod_gestion_sedes')) {
            $stats['sedes'] = (int) (($this->dbOne('SELECT COUNT(*) AS c FROM mod_gestion_sedes')['c'] ?? 0));
        }
        if ($this->tableExists('reservas')) {
            $stats['reservas'] = (int) (($this->dbOne('SELECT COUNT(*) AS c FROM reservas')['c'] ?? 0));
        }

        return new ViewModel([
            'user' => $this->auth->getIdentity() ?? [],
            'stats' => $stats,
        ]);
    }

    // =================== HELPERS PDO ===================

    private function getPdo(): \PDO
    {
        if (! $this->pdo) {
            $this->pdo = $this->db->getDriver()->getConnection()->getResource();
        }

        return $this->pdo;
    }

    private function dbAll(string $sql, array $params = []): array
    {
        try {
            $stmt = $this->getPdo()->prepare($sql);
            $stmt->execute($params);

            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('[Jugador::dbAll] ' . $e->getMessage());

            return [];
        }
    }

    private function dbOne(string $sql, array $params = []): ?array
    {
        $rows = $this->dbAll($sql, $params);

        return $rows[0] ?? null;
    }

    private function tableExists(string $table): bool
    {
        try {
            $stmt = $this->getPdo()->prepare('SHOW TABLES LIKE ?');
            $stmt->execute([$table]);

            return (bool) $stmt->fetch(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
