<?php

declare(strict_types=1);

namespace Ligas\Controller;

use Auth\Service\AuthService;
use Laminas\Db\Adapter\Adapter;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;
use Ramsey\Uuid\Uuid;

class NotificacionesController extends AbstractActionController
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
        $evento = null;
        $notificaciones = [];

        if ($uuid) {
            $eventoRow = $this->dbQuery('SELECT * FROM mod_eventos WHERE uuid = ? LIMIT 1', [$uuid]);
            $evento = $eventoRow[0] ?? null;
            if ($evento) {
                $notificaciones = $this->dbQuery(
                    'SELECT n.*, u.name AS usuario_nombre, u.email
                       FROM mod_gestion_notificaciones n
                       LEFT JOIN users u ON u.id = n.user_id
                      WHERE n.mod_evento_id = ?
                      ORDER BY n.created_at DESC
                      LIMIT 100',
                    [(int) $evento['id']]
                );
            }
        }

        $pendientes = array_values(array_filter($notificaciones, fn ($n) => ($n['estado'] ?? '') === 'pendiente'));
        $enviados = array_values(array_filter($notificaciones, fn ($n) => ($n['estado'] ?? '') === 'notificado'));

        $menuEV = (object) [
            'uuid' => $evento['uuid'] ?? ($uuid ?? ''),
            'sedes' => (bool) $evento, 'categorias' => (bool) $evento, 'nominas' => (bool) $evento,
            'fixture' => (bool) $evento, 'ranking' => (bool) $evento, 'notificaciones' => (bool) $evento, 'logs' => (bool) $evento,
        ];

        return new ViewModel([
            'deporte' => $deporte,
            'uuid' => $uuid,
            'evento' => $evento,
            'eventos' => $this->getEventos($deporte, (int) ($identity['id'] ?? 0)),
            'ultimoAjuste' => null,
            'paises' => [],
            'menuEV' => $menuEV,
            'notificaciones' => $notificaciones,
            'notificacionesPendientes' => $pendientes,
            'notificacionesEnviadas' => $enviados,
        ]);
    }

    public function obtenerAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'error' => 'Método no permitido']);
        }
        $uuid = $this->params()->fromRoute('uuid') ?: $this->params()->fromRoute('id');
        $eventoRow = $this->dbQuery('SELECT id FROM mod_eventos WHERE uuid = ? LIMIT 1', [$uuid]);
        $eventoId = (int) ($eventoRow[0]['id'] ?? 0);
        if (! $eventoId) {
            return new JsonModel(['ok' => false, 'error' => 'Evento no encontrado']);
        }

        // Obtener usuarios inscritos en nóminas activas del evento
        $inscritos = $this->dbQuery(
            'SELECT DISTINCT u.id AS user_id
               FROM mod_gestion_categorias c
               INNER JOIN mod_gestion_nominas n ON n.mod_gestion_categoria_uuid = c.uuid
               INNER JOIN mod_gestion_nominas_detalles nd ON nd.mod_gestion_nomina_uuid = n.uuid AND nd.activo = 1
               INNER JOIN users u ON u.uuid = nd.user_uuid
              WHERE c.mod_evento_id = ? AND c.activo = 1',
            [$eventoId]
        );

        // Si no hay inscritos aún, fallback a evento_user
        if (empty($inscritos)) {
            $inscritos = $this->dbQuery('SELECT user_id FROM evento_user WHERE mod_evento_id = ?', [$eventoId]);
        }

        $count = 0;
        foreach ($inscritos as $row) {
            $uid = (int) $row['user_id'];
            $prev = $this->dbQuery(
                "SELECT id FROM mod_gestion_notificaciones WHERE mod_evento_id = ? AND user_id = ? AND estado = 'pendiente' LIMIT 1",
                [$eventoId, $uid]
            );
            if (! empty($prev)) {
                continue;
            }
            $yaNotificado = $this->dbQuery(
                "SELECT id FROM mod_gestion_notificaciones WHERE mod_evento_id = ? AND user_id = ? AND estado = 'notificado' LIMIT 1",
                [$eventoId, $uid]
            );
            $plantilla = ! empty($yaNotificado) ? 'cambio' : 'nuevo';

            $ok = $this->dbWrite(
                "INSERT INTO mod_gestion_notificaciones
                    (uuid, mod_evento_id, user_id, tipo, estado, plantilla, partidos, created_at, updated_at)
                 VALUES (?, ?, ?, 'manual', 'pendiente', ?, '[]', NOW(), NOW())",
                [Uuid::uuid4()->toString(), $eventoId, $uid, $plantilla]
            );
            if ($ok) {
                $count++;
            }
        }

        return new JsonModel(['ok' => true, 'created' => $count, 'message' => "{$count} notificaciones creadas"]);
    }

    public function enviarAction(): JsonModel
    {
        return $this->notificarTodosAction();
    }

    public function enviarIndividualAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false]);
        }
        $post = $this->getRequest()->getPost()->toArray();
        $ident = $this->params()->fromRoute('uuid') ?: ($this->params()->fromRoute('id') ?: ($post['notificacion_uuid'] ?? null));
        if (! $ident) {
            return new JsonModel(['ok' => false, 'error' => 'Notificación requerida']);
        }

        if (ctype_digit((string) $ident)) {
            $ok = $this->dbWrite(
                "UPDATE mod_gestion_notificaciones SET estado = 'notificado', fecha_envio = NOW(), updated_at = NOW() WHERE id = ?",
                [(int) $ident]
            );
        } else {
            $ok = $this->dbWrite(
                "UPDATE mod_gestion_notificaciones SET estado = 'notificado', fecha_envio = NOW(), updated_at = NOW() WHERE uuid = ?",
                [$ident]
            );
        }

        return new JsonModel(['ok' => (bool) $ok]);
    }

    public function notificarTodosAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false]);
        }
        $uuid = $this->params()->fromRoute('uuid') ?: $this->params()->fromRoute('id');
        $ok = $this->dbWrite(
            "UPDATE mod_gestion_notificaciones
                SET estado = 'notificado', fecha_envio = NOW(), updated_at = NOW()
              WHERE mod_evento_id = (SELECT id FROM mod_eventos WHERE uuid = ? LIMIT 1)
                AND estado = 'pendiente'",
            [$uuid]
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
            error_log('[NotificacionesController::dbQuery] ' . $e->getMessage());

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
            error_log('[NotificacionesController::dbWrite] ' . $e->getMessage());

            return false;
        }
    }
}
