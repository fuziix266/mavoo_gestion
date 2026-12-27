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
 * NominasController - Módulo Ligas
 *
 * Alineado al esquema real de BD:
 *  - mod_gestion_nominas          (uuid, mod_gestion_categoria_uuid, rankingt_auto, rankingt_manual, orden, restricciones)
 *  - mod_gestion_nominas_detalles (uuid, mod_gestion_nomina_uuid, user_uuid, name, email, pais_uuid, documento, numero, ranking, restricciones, marcas, activo)
 *  - mod_gestion_marcas           (uuid, deporte, evento_id, user_id, marca, activo, formulario, obligatorio)
 */
class NominasController extends AbstractActionController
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
        $categorias = [];
        $nominas = [];
        $ultimoAjuste = null;

        if ($uuid) {
            $eventoRow = $this->dbQuery('SELECT * FROM mod_eventos WHERE uuid = ? LIMIT 1', [$uuid]);
            $evento = $eventoRow[0] ?? null;
            if ($evento) {
                $ajRows = $this->dbQuery(
                    'SELECT * FROM mod_gestion_ajustes WHERE evento_id = ? ORDER BY id DESC LIMIT 1',
                    [(int) $evento['id']]
                );
                $ultimoAjuste = $ajRows[0] ?? null;

                $categorias = $this->dbQuery(
                    'SELECT c.*, cl.titulo, cl.subtitulo, cl.icono
                       FROM mod_gestion_categorias c
                       LEFT JOIN mod_gestion_categorias_listas cl ON cl.uuid = c.categoria
                      WHERE c.mod_evento_id = ? AND c.activo = 1
                      ORDER BY COALESCE(cl.orden, 999) ASC, c.created_at ASC',
                    [(int) $evento['id']]
                );

                foreach ($categorias as &$cat) {
                    $catNominas = $this->dbQuery(
                        'SELECT * FROM mod_gestion_nominas
                          WHERE mod_gestion_categoria_uuid = ?
                          ORDER BY orden ASC, id ASC',
                        [$cat['uuid']]
                    );
                    foreach ($catNominas as &$nom) {
                        $nom['detalles'] = $this->dbQuery(
                            'SELECT nd.*, p.sigla AS pais_sigla
                               FROM mod_gestion_nominas_detalles nd
                               LEFT JOIN paises p ON p.uuid = nd.pais_uuid
                              WHERE nd.mod_gestion_nomina_uuid = ? AND nd.activo = 1
                              ORDER BY nd.id ASC',
                            [$nom['uuid']]
                        );
                        $nominas[] = $nom;
                    }
                    unset($nom);
                    $cat['nominas'] = $catNominas;
                }
                unset($cat);

                $sedesRows = $this->dbQuery(
                    'SELECT * FROM mod_gestion_sedes WHERE mod_evento_id = ? AND activo = 1 ORDER BY fecha_inicio ASC',
                    [(int) $evento['id']]
                );
                foreach ($sedesRows as &$sRow) {
                    $sRow['restricciones'] = $this->dbQuery(
                        'SELECT * FROM mod_gestion_sedes_restricciones WHERE mod_gestion_sede_id = ? AND activo = 1 ORDER BY hora_inicio ASC',
                        [(int) $sRow['id']]
                    );
                }
                unset($sRow);
                $evento['sedes'] = $sedesRows;
            }
        }

        $paises = $this->dbQuery('SELECT uuid, pais, sigla, icono FROM paises ORDER BY pais ASC');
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
            'ultimoAjuste' => $ultimoAjuste,
            'paises' => $paises,
            'menuEV' => $menuEV,
            'categorias' => $categorias,
            'nominas' => $nominas,
        ]);
    }

    public function verificarJugadorAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'success' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $email = trim((string) ($data['email'] ?? ''));
        $doc = trim((string) ($data['documento'] ?? ''));

        if ($email !== '') {
            $rows = $this->dbQuery('SELECT id, uuid, name, email FROM users WHERE email = ? LIMIT 1', [$email]);
            if (! empty($rows)) {
                return new JsonModel([
                    'ok' => true,
                    'success' => false,
                    'exists' => true,
                    'tipo' => 'email',
                    'mensaje' => 'Ya existe un usuario registrado con ese correo electrónico.',
                    'user' => $rows[0],
                    'detalles' => [
                        'nombre' => $rows[0]['name'],
                        'email' => $rows[0]['email'],
                    ],
                ]);
            }
        }

        if ($doc !== '') {
            $rows = $this->dbQuery(
                'SELECT u.id, u.uuid, u.name, u.email, ud.documento
                   FROM users_detalle ud
                   INNER JOIN users u ON u.id = ud.user_id
                  WHERE ud.documento = ? LIMIT 1',
                [$doc]
            );
            if (! empty($rows)) {
                return new JsonModel([
                    'ok' => true,
                    'success' => false,
                    'exists' => true,
                    'tipo' => 'identificacion',
                    'mensaje' => 'Ya existe un usuario registrado con ese documento.',
                    'user' => $rows[0],
                    'detalles' => [
                        'nombre' => $rows[0]['name'],
                        'email' => $rows[0]['email'],
                    ],
                ]);
            }
        }

        return new JsonModel(['ok' => true, 'success' => true, 'exists' => false, 'user' => null]);
    }

    public function agregarJugadorAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'success' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $userId = (int) ($data['user_id'] ?? 0);
        $userUuid = null;

        if (! $userId) {
            $nombre = trim((string) ($data['nombre'] ?? ($data['name'] ?? 'Sin nombre')));
            $email = trim((string) ($data['email'] ?? ''));
            if ($email === '') {
                return new JsonModel(['ok' => false, 'success' => false, 'error' => 'Email requerido']);
            }
            $paisUuid = trim((string) ($data['pais_uuid'] ?? ($data['paisUuid'] ?? ''))) ?: null;
            $userUuid = Uuid::uuid4()->toString();
            $passHash = password_hash('temporal1234', PASSWORD_BCRYPT);

            $ok = $this->dbWrite(
                'INSERT INTO users (uuid, pais_uuid, name, email, email_verified_at, password, created_at, updated_at)
                 VALUES (?, ?, ?, ?, NOW(), ?, NOW(), NOW())',
                [$userUuid, $paisUuid, $nombre, $email, $passHash]
            );
            if (! $ok) {
                return new JsonModel(['ok' => false, 'success' => false, 'error' => 'No se pudo crear el usuario (email duplicado o inválido)']);
            }
            $userId = (int) $this->getPdo()->lastInsertId();

            // Asignar rol jugador
            $roleRow = $this->dbQuery("SELECT id FROM roles WHERE name = 'jugador' LIMIT 1");
            if (! empty($roleRow[0]['id'])) {
                $this->dbWrite(
                    "INSERT IGNORE INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)",
                    [(int) $roleRow[0]['id'], $userId]
                );
            }
        } else {
            $uRow = $this->dbQuery('SELECT uuid FROM users WHERE id = ? LIMIT 1', [$userId]);
            $userUuid = $uRow[0]['uuid'] ?? null;
        }

        if (! $userId) {
            return new JsonModel(['ok' => false, 'success' => false, 'error' => 'No se pudo crear el usuario']);
        }

        $nacimiento = trim((string) ($data['nacimiento'] ?? '')) ?: null;
        $genero = trim((string) ($data['genero'] ?? '')) ?: null;
        if (! in_array($genero, ['hombre', 'mujer'], true)) {
            $genero = null;
        }
        $documento = trim((string) ($data['documento'] ?? '')) ?: null;

        $detExists = $this->dbQuery('SELECT id FROM users_detalle WHERE user_id = ? LIMIT 1', [$userId]);
        if (empty($detExists)) {
            $okDetalle = $this->dbWrite(
                "INSERT INTO users_detalle (uuid, user_id, nacimiento, genero, idioma, documento, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 'es-CL', ?, NOW(), NOW())",
                [Uuid::uuid4()->toString(), $userId, $nacimiento, $genero, $documento]
            );
        } else {
            $okDetalle = $this->dbWrite(
                'UPDATE users_detalle SET nacimiento = COALESCE(?, nacimiento), genero = COALESCE(?, genero), documento = COALESCE(?, documento), updated_at = NOW() WHERE user_id = ?',
                [$nacimiento, $genero, $documento, $userId]
            );
        }

        // Guardar teléfono/WhatsApp si viene
        $telefono = preg_replace('/\D+/', '', (string) ($data['telefono'] ?? ($data['numero'] ?? '')));
        if ($telefono !== '') {
            $this->upsertWhatsapp($userId, $telefono);
        }

        return new JsonModel([
            'ok' => (bool) $okDetalle,
            'success' => (bool) $okDetalle,
            'user_id' => $userId,
            'user_uuid' => $userUuid,
        ]);
    }

    public function inscribirAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'success' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $categoriaUuid = trim((string) ($data['mod_gestion_categoria_uuid'] ?? ''));
        $usuarios = $data['usuarios_uuids'] ?? [];
        if ($categoriaUuid === '') {
            return new JsonModel(['ok' => false, 'success' => false, 'error' => 'Categoría requerida']);
        }

        $catRow = $this->dbQuery('SELECT id, uuid FROM mod_gestion_categorias WHERE uuid = ? LIMIT 1', [$categoriaUuid]);
        if (empty($catRow)) {
            return new JsonModel(['ok' => false, 'success' => false, 'error' => 'Categoría no encontrada']);
        }

        $usuariosArr = is_array($usuarios) ? array_values(array_filter($usuarios)) : array_filter([$usuarios]);
        if (empty($usuariosArr)) {
            return new JsonModel(['ok' => false, 'success' => false, 'error' => 'Debe indicar al menos un jugador']);
        }

        $maxOrdenRow = $this->dbQuery(
            'SELECT COALESCE(MAX(orden), 0) AS max_orden FROM mod_gestion_nominas WHERE mod_gestion_categoria_uuid = ?',
            [$categoriaUuid]
        );
        $nextOrden = ((int) ($maxOrdenRow[0]['max_orden'] ?? 0)) + 1;
        $nominaUuid = Uuid::uuid4()->toString();

        $ok = $this->dbWrite(
            'INSERT INTO mod_gestion_nominas
                (uuid, rankingt_auto, rankingt_manual, orden, mod_gestion_categoria_uuid, referencia_utc, created_at, updated_at)
             VALUES (?, 0, NULL, ?, ?, UTC_TIMESTAMP(), NOW(), NOW())',
            [$nominaUuid, $nextOrden, $categoriaUuid]
        );

        if (! $ok) {
            return new JsonModel(['ok' => false, 'success' => false, 'error' => 'Error al crear la nómina']);
        }

        $rankingTotal = $this->insertNominaDetalles($nominaUuid, $usuariosArr);
        $this->dbWrite('UPDATE mod_gestion_nominas SET rankingt_auto = ?, updated_at = NOW() WHERE uuid = ?', [$rankingTotal, $nominaUuid]);
        $this->dbWrite('UPDATE mod_gestion_categorias SET inscritos = inscritos + 1, updated_at = NOW() WHERE uuid = ?', [$categoriaUuid]);

        return new JsonModel([
            'ok' => true,
            'success' => true,
            'nomina_uuid' => $nominaUuid,
            'rankingt_auto' => $rankingTotal,
            'message' => 'Inscripción realizada',
        ]);
    }

    public function editarAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'success' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $nominaUuid = trim((string) ($data['nomina_uuid'] ?? ''));
        if ($nominaUuid === '') {
            return $this->inscribirAction();
        }
        $usuarios = $data['usuarios_uuids'] ?? [];
        $usuariosArr = is_array($usuarios) ? array_values(array_filter($usuarios)) : array_filter([$usuarios]);
        if (empty($usuariosArr)) {
            return new JsonModel(['ok' => false, 'success' => false, 'error' => 'Debe indicar al menos un jugador']);
        }

        $this->dbWrite('DELETE FROM mod_gestion_nominas_detalles WHERE mod_gestion_nomina_uuid = ?', [$nominaUuid]);
        $rankingTotal = $this->insertNominaDetalles($nominaUuid, $usuariosArr);
        $this->dbWrite('UPDATE mod_gestion_nominas SET rankingt_auto = ?, updated_at = NOW() WHERE uuid = ?', [$rankingTotal, $nominaUuid]);

        return new JsonModel(['ok' => true, 'success' => true, 'nomina_uuid' => $nominaUuid, 'rankingt_auto' => $rankingTotal]);
    }

    public function borrarAction(): JsonModel
    {
        $data = $this->getRequest()->isPost() ? $this->getRequest()->getPost()->toArray() : [];
        $nominaUuid = trim((string) ($data['nomina_uuid'] ?? ''));
        if ($nominaUuid === '') {
            return new JsonModel(['ok' => false, 'success' => false, 'error' => 'Nómina requerida']);
        }
        $nomRow = $this->dbQuery('SELECT mod_gestion_categoria_uuid FROM mod_gestion_nominas WHERE uuid = ? LIMIT 1', [$nominaUuid]);
        $catUuid = $nomRow[0]['mod_gestion_categoria_uuid'] ?? null;

        $this->dbWrite('DELETE FROM mod_gestion_nominas_detalles WHERE mod_gestion_nomina_uuid = ?', [$nominaUuid]);
        $ok = $this->dbWrite('DELETE FROM mod_gestion_nominas WHERE uuid = ?', [$nominaUuid]);

        if ($ok && $catUuid) {
            $this->dbWrite('UPDATE mod_gestion_categorias SET inscritos = GREATEST(0, inscritos - 1), updated_at = NOW() WHERE uuid = ?', [$catUuid]);
            $this->renumerarOrdenCategoria($catUuid);
        }

        return new JsonModel(['ok' => (bool) $ok, 'success' => (bool) $ok]);
    }

    public function ordenarAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'success' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $catUuid = trim((string) ($data['categoria_uuid'] ?? ($data['mod_gestion_categoria_uuid'] ?? '')));
        $tipo = (string) ($data['tipo'] ?? 'ranking');
        if ($catUuid === '') {
            return new JsonModel(['ok' => false, 'success' => false, 'error' => 'Categoría requerida']);
        }

        $rows = $this->dbQuery(
            'SELECT id, uuid, rankingt_auto, rankingt_manual
               FROM mod_gestion_nominas
              WHERE mod_gestion_categoria_uuid = ?
              ORDER BY COALESCE(rankingt_manual, rankingt_auto) DESC, id ASC',
            [$catUuid]
        );

        if ($tipo !== 'ranking') {
            shuffle($rows);
        }

        $pos = 1;
        foreach ($rows as $r) {
            $this->dbWrite('UPDATE mod_gestion_nominas SET orden = ?, updated_at = NOW() WHERE id = ?', [$pos, (int) $r['id']]);
            $pos++;
        }

        return new JsonModel(['ok' => true, 'success' => true, 'ordered' => count($rows)]);
    }

    public function moverAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'success' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $origenId = (int) ($data['origen_id'] ?? 0);
        $destinoId = (int) ($data['destino_id'] ?? 0);
        if (! $origenId || ! $destinoId || $origenId === $destinoId) {
            return new JsonModel(['ok' => false, 'success' => false]);
        }

        $orig = $this->dbQuery('SELECT id, orden FROM mod_gestion_nominas WHERE id = ? LIMIT 1', [$origenId]);
        $dest = $this->dbQuery('SELECT id, orden FROM mod_gestion_nominas WHERE id = ? LIMIT 1', [$destinoId]);
        if (empty($orig) || empty($dest)) {
            return new JsonModel(['ok' => false, 'success' => false, 'error' => 'Nómina no encontrada']);
        }

        $ordenOrig = (int) $orig[0]['orden'];
        $ordenDest = (int) $dest[0]['orden'];
        $this->dbWrite('UPDATE mod_gestion_nominas SET orden = ?, updated_at = NOW() WHERE id = ?', [$ordenDest, $origenId]);
        $this->dbWrite('UPDATE mod_gestion_nominas SET orden = ?, updated_at = NOW() WHERE id = ?', [$ordenOrig, $destinoId]);

        return new JsonModel(['ok' => true, 'success' => true]);
    }

    public function obtRstrAction(): JsonModel
    {
        $eventoUuid = $this->params()->fromRoute('uuid');
        $nominaUuid = trim((string) $this->params()->fromQuery('nomina_uuid', ''));
        $userUuid = trim((string) $this->params()->fromQuery('user_uuid', ''));

        $restricciones = [];
        if ($eventoUuid) {
            $restricciones = $this->dbQuery(
                'SELECT r.id, r.hora_inicio
                   FROM mod_gestion_sedes_restricciones r
                   INNER JOIN mod_gestion_sedes s ON s.id = r.mod_gestion_sede_id AND s.activo = 1
                   INNER JOIN mod_eventos e ON e.id = s.mod_evento_id
                  WHERE e.uuid = ? AND r.activo = 1
                  ORDER BY r.hora_inicio ASC',
                [$eventoUuid]
            );
        }

        $seleccionadas = [];
        if ($nominaUuid !== '') {
            $sql = $userUuid !== ''
                ? 'SELECT restricciones FROM mod_gestion_nominas_detalles WHERE mod_gestion_nomina_uuid = ? AND user_uuid = ? LIMIT 1'
                : 'SELECT restricciones FROM mod_gestion_nominas WHERE uuid = ? LIMIT 1';
            $params = $userUuid !== '' ? [$nominaUuid, $userUuid] : [$nominaUuid];
            $rows = $this->dbQuery($sql, $params);
            if (! empty($rows[0]['restricciones'])) {
                $seleccionadas = json_decode((string) $rows[0]['restricciones'], true) ?: [];
            }
        }

        return new JsonModel([
            'ok' => true,
            'restricciones' => $restricciones,
            'seleccionadas' => $seleccionadas,
        ]);
    }

    public function gRstrAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'success' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $nominaUuid = trim((string) ($data['nomina_uuid'] ?? ''));
        $userUuid = trim((string) ($data['user_uuid'] ?? ''));
        $restr = $data['restricciones'] ?? [];
        if ($nominaUuid === '') {
            return new JsonModel(['ok' => false, 'success' => false, 'error' => 'nomina_uuid requerido']);
        }
        $restrJson = json_encode(array_values(array_map('intval', (array) $restr)));

        if ($userUuid !== '') {
            $ok = $this->dbWrite(
                'UPDATE mod_gestion_nominas_detalles SET restricciones = ?, updated_at = NOW() WHERE mod_gestion_nomina_uuid = ? AND user_uuid = ?',
                [$restrJson, $nominaUuid, $userUuid]
            );
            // Sincronizar unión de restricciones en mod_gestion_nominas
            $allDet = $this->dbQuery('SELECT restricciones FROM mod_gestion_nominas_detalles WHERE mod_gestion_nomina_uuid = ? AND activo = 1', [$nominaUuid]);
            $union = [];
            foreach ($allDet as $d) {
                foreach (json_decode((string) ($d['restricciones'] ?? '[]'), true) ?: [] as $rid) {
                    $union[(int) $rid] = (int) $rid;
                }
            }
            $this->dbWrite('UPDATE mod_gestion_nominas SET restricciones = ?, updated_at = NOW() WHERE uuid = ?', [json_encode(array_values($union)), $nominaUuid]);
        } else {
            $ok = $this->dbWrite(
                'UPDATE mod_gestion_nominas SET restricciones = ?, updated_at = NOW() WHERE uuid = ?',
                [$restrJson, $nominaUuid]
            );
        }

        return new JsonModel(['ok' => (bool) $ok, 'success' => (bool) $ok]);
    }

    public function actMarcaAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $nominaUuid = trim((string) ($data['nomina_uuid'] ?? ''));
        $userUuid = trim((string) ($data['user_uuid'] ?? ''));
        $marcaUuid = trim((string) ($data['marca_uuid'] ?? ''));
        $valor = $data['valor'] ?? ($data['index'] ?? null);
        if ($nominaUuid === '' || $userUuid === '' || $marcaUuid === '') {
            return new JsonModel(['ok' => false, 'error' => 'Datos incompletos']);
        }

        $detRow = $this->dbQuery(
            'SELECT id, marcas FROM mod_gestion_nominas_detalles WHERE mod_gestion_nomina_uuid = ? AND user_uuid = ? LIMIT 1',
            [$nominaUuid, $userUuid]
        );
        if (empty($detRow)) {
            return new JsonModel(['ok' => false, 'error' => 'Detalle de nómina no encontrado']);
        }
        $marcas = json_decode((string) ($detRow[0]['marcas'] ?? '{}'), true) ?: [];
        $marcas[$marcaUuid] = $valor;
        $ok = $this->dbWrite(
            'UPDATE mod_gestion_nominas_detalles SET marcas = ?, updated_at = NOW() WHERE id = ?',
            [json_encode($marcas, JSON_UNESCAPED_UNICODE), (int) $detRow[0]['id']]
        );

        return new JsonModel(['ok' => (bool) $ok, 'texto' => (string) $valor, 'estilo' => '']);
    }

    public function actTelAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $userUuid = trim((string) ($data['user_uuid'] ?? ''));
        $numero = preg_replace('/\D+/', '', (string) ($data['numero'] ?? ($data['telefono'] ?? '')));
        if ($userUuid === '') {
            return new JsonModel(['ok' => false, 'error' => 'user_uuid requerido']);
        }

        $this->dbWrite('UPDATE mod_gestion_nominas_detalles SET numero = ?, updated_at = NOW() WHERE user_uuid = ?', [$numero, $userUuid]);
        $uRow = $this->dbQuery('SELECT id FROM users WHERE uuid = ? LIMIT 1', [$userUuid]);
        if (! empty($uRow[0]['id']) && $numero !== '') {
            $this->upsertWhatsapp((int) $uRow[0]['id'], $numero);
        }

        return new JsonModel(['ok' => true, 'user_uuid' => $userUuid, 'numero' => $numero]);
    }

    public function actMailAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $userUuid = trim((string) ($data['user_uuid'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        if ($userUuid === '' || $email === '') {
            return new JsonModel(['ok' => false, 'error' => 'Datos incompletos']);
        }
        $ok = $this->dbWrite('UPDATE users SET email = ?, updated_at = NOW() WHERE uuid = ?', [$email, $userUuid]);
        if ($ok) {
            $this->dbWrite('UPDATE mod_gestion_nominas_detalles SET email = ?, updated_at = NOW() WHERE user_uuid = ?', [$email, $userUuid]);
        }

        return new JsonModel(['ok' => (bool) $ok, 'user_uuid' => $userUuid, 'email' => $email]);
    }

    public function actNombreAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $userUuid = trim((string) ($data['user_uuid'] ?? ''));
        $nombre = trim((string) ($data['nombre'] ?? ($data['name'] ?? '')));
        if ($userUuid === '' || $nombre === '') {
            return new JsonModel(['ok' => false, 'error' => 'Datos incompletos']);
        }
        $ok = $this->dbWrite('UPDATE users SET name = ?, updated_at = NOW() WHERE uuid = ?', [$nombre, $userUuid]);
        if ($ok) {
            $this->dbWrite('UPDATE mod_gestion_nominas_detalles SET name = ?, updated_at = NOW() WHERE user_uuid = ?', [$nombre, $userUuid]);
        }

        return new JsonModel(['ok' => (bool) $ok, 'user_uuid' => $userUuid, 'name' => $nombre]);
    }

    public function actIdentAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $userUuid = trim((string) ($data['user_uuid'] ?? ''));
        $paisUuid = trim((string) ($data['pais_uuid'] ?? '')) ?: null;
        $documento = trim((string) ($data['documento'] ?? ''));
        if ($userUuid === '') {
            return new JsonModel(['ok' => false, 'error' => 'user_uuid requerido']);
        }

        if ($paisUuid !== null) {
            $this->dbWrite('UPDATE users SET pais_uuid = ?, updated_at = NOW() WHERE uuid = ?', [$paisUuid, $userUuid]);
        }
        $uRow = $this->dbQuery('SELECT id FROM users WHERE uuid = ? LIMIT 1', [$userUuid]);
        if (! empty($uRow[0]['id'])) {
            $this->dbWrite('UPDATE users_detalle SET documento = ?, updated_at = NOW() WHERE user_id = ?', [$documento, (int) $uRow[0]['id']]);
        }
        $this->dbWrite(
            'UPDATE mod_gestion_nominas_detalles SET pais_uuid = COALESCE(?, pais_uuid), documento = ?, updated_at = NOW() WHERE user_uuid = ?',
            [$paisUuid, $documento, $userUuid]
        );

        $paisSigla = null;
        if ($paisUuid !== null) {
            $pRow = $this->dbQuery('SELECT sigla FROM paises WHERE uuid = ? LIMIT 1', [$paisUuid]);
            $paisSigla = $pRow[0]['sigla'] ?? null;
        }

        return new JsonModel([
            'ok' => true,
            'user_uuid' => $userUuid,
            'documento' => $documento,
            'pais_sigla' => $paisSigla,
        ]);
    }

    public function actRnkAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $nominaUuid = trim((string) ($data['nomina_uuid'] ?? ''));
        if ($nominaUuid === '') {
            return new JsonModel(['ok' => false, 'error' => 'nomina_uuid requerido']);
        }

        $rawRanking = $data['rankingt_manual'] ?? ($data['ranking'] ?? null);
        $rawTrim = $rawRanking === null ? '' : trim((string) $rawRanking);
        if ($rawTrim !== '' && ! preg_match('/^-?\d+$/', $rawTrim)) {
            $this->getResponse()->setStatusCode(422);

            return new JsonModel(['ok' => false, 'error' => 'El ranking manual debe ser un número entero']);
        }
        $ranking = $rawTrim !== '' ? max(0, (int) $rawTrim) : null;

        $ok = $this->dbWrite(
            'UPDATE mod_gestion_nominas SET rankingt_manual = ?, updated_at = NOW() WHERE uuid = ?',
            [$ranking, $nominaUuid]
        );

        $nomRow = $this->dbQuery('SELECT rankingt_auto FROM mod_gestion_nominas WHERE uuid = ? LIMIT 1', [$nominaUuid]);
        $autoRank = (int) ($nomRow[0]['rankingt_auto'] ?? 0);
        $autoHtml = '<i class="ti ti-star" style="font-size: 20px; color: gold;"></i> ' . $autoRank;

        return new JsonModel([
            'ok' => (bool) $ok,
            'nomina_uuid' => $nominaUuid,
            'rankingt_manual' => $ranking,
            'rankingt_auto' => $autoRank,
            'rankingt_auto_html' => $autoHtml,
        ]);
    }

    public function buscarUsuarioAction(): JsonModel
    {
        $q = trim((string) $this->params()->fromQuery('q', ''));
        $page = max(1, (int) $this->params()->fromQuery('page', 1));
        $perPage = 30;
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
            "SELECT u.uuid, u.name, u.email, ud.documento
               FROM users u
               LEFT JOIN users_detalle ud ON ud.user_id = u.id
               {$whereSql}
              ORDER BY u.name ASC
              LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        $results = array_map(static function ($r) {
            $doc = trim((string) ($r['documento'] ?? ''));
            $extra = $r['email'];
            if ($doc !== '') {
                $extra .= ' · ' . $doc;
            }
            return [
                'id' => $r['uuid'],
                'text' => $r['name'] . ' (' . $extra . ')',
                'uuid' => $r['uuid'],
                'name' => $r['name'],
                'email' => $r['email'],
                'documento' => $doc,
            ];
        }, $rows);

        $more = count($rows) === $perPage;

        return new JsonModel([
            'results' => $results,
            'more' => $more,
            'pagination' => ['more' => $more],
        ]);
    }

    public function exportarExcelAction()
    {
        $catUuid = $this->params()->fromRoute('categoria_uuid') ?: ($this->params()->fromRoute('uuid') ?: $this->params()->fromRoute('id'));
        $rows = $this->dbQuery(
            'SELECT n.orden, nd.name, nd.email, nd.documento, nd.numero, n.rankingt_auto, n.rankingt_manual
               FROM mod_gestion_nominas n
               INNER JOIN mod_gestion_nominas_detalles nd ON nd.mod_gestion_nomina_uuid = n.uuid AND nd.activo = 1
              WHERE n.mod_gestion_categoria_uuid = ?
              ORDER BY n.orden ASC, nd.id ASC',
            [$catUuid]
        );

        $csv = "Orden,Nombre,Email,Documento,Telefono,Ranking Auto,Ranking Manual\n";
        foreach ($rows as $r) {
            $csv .= sprintf(
                "%d,\"%s\",\"%s\",\"%s\",\"%s\",%d,%s\n",
                (int) $r['orden'],
                str_replace('"', '""', (string) ($r['name'] ?? '')),
                str_replace('"', '""', (string) ($r['email'] ?? '')),
                str_replace('"', '""', (string) ($r['documento'] ?? '')),
                str_replace('"', '""', (string) ($r['numero'] ?? '')),
                (int) ($r['rankingt_auto'] ?? 0),
                $r['rankingt_manual'] !== null ? (string) $r['rankingt_manual'] : ''
            );
        }

        $response = $this->getResponse();
        $response->getHeaders()->addHeaders([
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="nominas_' . preg_replace('/[^a-zA-Z0-9\-]/', '', (string) $catUuid) . '.csv"',
        ]);
        $response->setContent($csv);

        return $response;
    }

    // =================== MARCAS (tabla real: mod_gestion_marcas) ===================

    public function marcasListarAction(): JsonModel
    {
        $eventoUuid = $this->params()->fromRoute('uuid') ?: $this->params()->fromRoute('id');
        $evRow = $this->dbQuery('SELECT id, marcas_activas FROM mod_eventos WHERE uuid = ? LIMIT 1', [$eventoUuid]);
        $eventoId = (int) ($evRow[0]['id'] ?? 0);
        if (! $eventoId) {
            return new JsonModel(['ok' => false, 'marcas' => [], 'marcas_activas' => []]);
        }
        $rows = $this->dbQuery('SELECT * FROM mod_gestion_marcas WHERE evento_id = ? ORDER BY id ASC', [$eventoId]);
        $marcasActivas = json_decode((string) ($evRow[0]['marcas_activas'] ?? '[]'), true);
        if (! is_array($marcasActivas)) {
            $marcasActivas = [];
        }
        foreach ($rows as &$r) {
            $decoded = is_string($r['marca'] ?? null) ? json_decode($r['marca'], true) : ($r['marca'] ?? []);
            $r['marca'] = is_array($decoded) ? $decoded : [];
            if (! empty($r['activo']) && ! in_array($r['uuid'], $marcasActivas, true)) {
                $marcasActivas[] = $r['uuid'];
            }
        }
        unset($r);

        return new JsonModel(['ok' => true, 'marcas' => $rows, 'marcas_activas' => $marcasActivas]);
    }

    public function marcasGuardarAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'success' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        if (empty($data)) {
            $data = json_decode((string) $this->getRequest()->getContent(), true) ?: [];
        }
        $deporte = $this->params()->fromRoute('deporte', 'padel');
        $eventoUuid = $this->params()->fromRoute('uuid') ?: ($data['evento_uuid'] ?? $this->params()->fromRoute('id'));
        $evRow = $this->dbQuery('SELECT id, user_id FROM mod_eventos WHERE uuid = ? LIMIT 1', [$eventoUuid]);
        $evento = $evRow[0] ?? null;
        if (! $evento) {
            return new JsonModel(['ok' => false, 'success' => false, 'error' => 'Evento no encontrado']);
        }
        if (is_string($data['marca'] ?? null)) {
            $marcaJson = $data['marca'];
        } elseif (is_array($data['marca'] ?? null)) {
            $marcaJson = json_encode($data['marca'], JSON_UNESCAPED_UNICODE);
        } else {
            $titulo = $data['titulo'] ?? ($data['Titulo'] ?? ($data['nombre'] ?? 'Marca'));
            $opciones = $data['opciones'] ?? ($data['valores'] ?? []);
            $estilo = $data['estilo'] ?? array_fill(0, count((array) $opciones), 'success');
            $marcaJson = json_encode([
                'Titulo' => $titulo,
                'nombre' => $titulo,
                'opciones' => array_values((array) $opciones),
                'valores' => array_values((array) $opciones),
                'estilo' => array_values((array) $estilo),
                'elegido' => $data['elegido'] ?? null,
            ], JSON_UNESCAPED_UNICODE);
        }

        $newUuid = Uuid::uuid4()->toString();
        $ok = $this->dbWrite(
            'INSERT INTO mod_gestion_marcas (uuid, deporte, evento_id, user_id, marca, activo, formulario, obligatorio, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 1, ?, ?, NOW(), NOW())',
            [
                $newUuid,
                $deporte,
                (int) $evento['id'],
                (int) $evento['user_id'],
                $marcaJson,
                ! empty($data['formulario']) ? 1 : 0,
                ! empty($data['obligatorio']) ? 1 : 0,
            ]
        );

        return new JsonModel([
            'ok' => (bool) $ok,
            'success' => $ok ? 'Marca creada correctamente' : false,
            'uuid' => $newUuid,
        ]);
    }

    public function marcasToggleAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'success' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        if (empty($data)) {
            $data = json_decode((string) $this->getRequest()->getContent(), true) ?: [];
        }
        $ident = $data['uuid'] ?? ($data['id'] ?? $this->params()->fromRoute('uuid'));
        if (! $ident) {
            return new JsonModel(['ok' => false, 'success' => false]);
        }
        $ok = ctype_digit((string) $ident)
            ? $this->dbWrite('UPDATE mod_gestion_marcas SET activo = NOT activo, updated_at = NOW() WHERE id = ?', [(int) $ident])
            : $this->dbWrite('UPDATE mod_gestion_marcas SET activo = NOT activo, updated_at = NOW() WHERE uuid = ?', [$ident]);

        return new JsonModel(['ok' => (bool) $ok, 'success' => (bool) $ok]);
    }

    public function marcasResetAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        $nominaUuid = trim((string) ($data['nomina_uuid'] ?? ''));
        $ok = $nominaUuid !== ''
            ? $this->dbWrite('UPDATE mod_gestion_nominas_detalles SET marcas = NULL, updated_at = NOW() WHERE mod_gestion_nomina_uuid = ?', [$nominaUuid])
            : false;

        return new JsonModel(['ok' => (bool) $ok]);
    }

    public function marcasAplicarAction(): JsonModel
    {
        return new JsonModel(['ok' => true]);
    }

    public function marcasEliminarAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'success' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        if (empty($data)) {
            $data = json_decode((string) $this->getRequest()->getContent(), true) ?: [];
        }
        $ident = $data['uuid'] ?? ($data['id'] ?? $this->params()->fromRoute('uuid'));
        if (! $ident) {
            return new JsonModel(['ok' => false, 'success' => false]);
        }
        $ok = ctype_digit((string) $ident)
            ? $this->dbWrite('DELETE FROM mod_gestion_marcas WHERE id = ?', [(int) $ident])
            : $this->dbWrite('DELETE FROM mod_gestion_marcas WHERE uuid = ?', [$ident]);

        return new JsonModel(['ok' => (bool) $ok, 'success' => (bool) $ok]);
    }

    public function marcasResetGeneralAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false]);
        }
        $eventoUuid = $this->params()->fromRoute('uuid') ?: $this->params()->fromRoute('id');
        $ok = $this->dbWrite(
            'UPDATE mod_gestion_nominas_detalles nd
               INNER JOIN mod_gestion_nominas n ON n.uuid = nd.mod_gestion_nomina_uuid
               INNER JOIN mod_gestion_categorias c ON c.uuid = n.mod_gestion_categoria_uuid
               INNER JOIN mod_eventos e ON e.id = c.mod_evento_id
               SET nd.marcas = NULL, nd.updated_at = NOW()
              WHERE e.uuid = ?',
            [$eventoUuid]
        );

        return new JsonModel(['ok' => (bool) $ok]);
    }

    public function marcasUpdateAction(): JsonModel
    {
        if (! $this->getRequest()->isPost()) {
            return new JsonModel(['ok' => false, 'success' => false]);
        }
        $data = $this->getRequest()->getPost()->toArray();
        if (empty($data)) {
            $data = json_decode((string) $this->getRequest()->getContent(), true) ?: [];
        }
        $ident = $data['uuid'] ?? ($data['id'] ?? $this->params()->fromRoute('uuid'));
        if (! $ident) {
            return new JsonModel(['ok' => false, 'success' => false]);
        }
        if (is_string($data['marca'] ?? null)) {
            $marcaJson = $data['marca'];
        } elseif (is_array($data['marca'] ?? null)) {
            $marcaJson = json_encode($data['marca'], JSON_UNESCAPED_UNICODE);
        } else {
            $titulo = $data['titulo'] ?? ($data['Titulo'] ?? ($data['nombre'] ?? 'Marca'));
            $opciones = $data['opciones'] ?? ($data['valores'] ?? []);
            $estilo = $data['estilo'] ?? array_fill(0, count((array) $opciones), 'success');
            $marcaJson = json_encode([
                'Titulo' => $titulo,
                'nombre' => $titulo,
                'opciones' => array_values((array) $opciones),
                'valores' => array_values((array) $opciones),
                'estilo' => array_values((array) $estilo),
                'elegido' => $data['elegido'] ?? null,
            ], JSON_UNESCAPED_UNICODE);
        }
        $formulario = ! empty($data['formulario']) ? 1 : 0;
        $obligatorio = ! empty($data['obligatorio']) ? 1 : 0;

        $ok = ctype_digit((string) $ident)
            ? $this->dbWrite('UPDATE mod_gestion_marcas SET marca = ?, formulario = ?, obligatorio = ?, updated_at = NOW() WHERE id = ?', [$marcaJson, $formulario, $obligatorio, (int) $ident])
            : $this->dbWrite('UPDATE mod_gestion_marcas SET marca = ?, formulario = ?, obligatorio = ?, updated_at = NOW() WHERE uuid = ?', [$marcaJson, $formulario, $obligatorio, $ident]);

        return new JsonModel(['ok' => (bool) $ok, 'success' => (bool) $ok]);
    }

    // =================== HELPERS ===================

    private function insertNominaDetalles(string $nominaUuid, array $usuariosUuids): int
    {
        $rankingTotal = 0;
        foreach ($usuariosUuids as $userUuid) {
            $uRow = $this->dbQuery(
                'SELECT u.id, u.uuid, u.name, u.email, u.pais_uuid, ud.documento,
                        (SELECT w.numero FROM whatsapp w INNER JOIN user_whatsapp uw ON uw.whatsapp_id = w.id WHERE uw.user_id = u.id ORDER BY uw.defecto DESC, w.id ASC LIMIT 1) AS numero
                   FROM users u
                   LEFT JOIN users_detalle ud ON ud.user_id = u.id
                  WHERE u.uuid = ? LIMIT 1',
                [$userUuid]
            );
            $u = $uRow[0] ?? null;
            if (! $u) {
                continue;
            }
            $pts = 0;
            if ($this->tableExists('jugador_membresias_fepachi')) {
                $pRow = $this->dbQuery('SELECT COALESCE(SUM(puntos), 0) AS pts FROM jugador_membresias_fepachi WHERE user_id = ?', [(int) $u['id']]);
                $pts = (int) ($pRow[0]['pts'] ?? 0);
            }
            $rankingTotal += $pts;

            $this->dbWrite(
                'INSERT INTO mod_gestion_nominas_detalles
                    (uuid, name, ranking, pais_uuid, documento, numero, email, activo, mod_gestion_nomina_uuid, user_uuid, referencia_utc, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, UTC_TIMESTAMP(), NOW(), NOW())',
                [
                    Uuid::uuid4()->toString(),
                    (string) $u['name'],
                    $pts,
                    $u['pais_uuid'] ?: null,
                    $u['documento'] ?: null,
                    $u['numero'] ?: null,
                    (string) $u['email'],
                    $nominaUuid,
                    (string) $u['uuid'],
                ]
            );
        }

        return $rankingTotal;
    }

    private function renumerarOrdenCategoria(string $catUuid): void
    {
        $rows = $this->dbQuery('SELECT id FROM mod_gestion_nominas WHERE mod_gestion_categoria_uuid = ? ORDER BY orden ASC, id ASC', [$catUuid]);
        $pos = 1;
        foreach ($rows as $r) {
            $this->dbWrite('UPDATE mod_gestion_nominas SET orden = ? WHERE id = ?', [$pos, (int) $r['id']]);
            $pos++;
        }
    }

    private function upsertWhatsapp(int $userId, string $numero): void
    {
        $wa = $this->dbQuery('SELECT id FROM whatsapp WHERE numero = ? LIMIT 1', [$numero]);
        if (empty($wa)) {
            $this->dbWrite('INSERT INTO whatsapp (uuid, numero, defecto, created_at, updated_at) VALUES (?, ?, 0, NOW(), NOW())', [Uuid::uuid4()->toString(), $numero]);
            $wa = $this->dbQuery('SELECT id FROM whatsapp WHERE numero = ? LIMIT 1', [$numero]);
        }
        if (! empty($wa[0]['id'])) {
            $exists = $this->dbQuery('SELECT 1 FROM user_whatsapp WHERE user_id = ? AND whatsapp_id = ? LIMIT 1', [$userId, (int) $wa[0]['id']]);
            if (empty($exists)) {
                $this->dbWrite('INSERT INTO user_whatsapp (user_id, whatsapp_id, defecto, created_at, updated_at) VALUES (?, ?, 1, NOW(), NOW())', [$userId, (int) $wa[0]['id']]);
            }
        }
    }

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
            error_log('[NominasController::dbQuery] ' . $e->getMessage());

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
            error_log('[NominasController::dbWrite] ' . $e->getMessage());

            return false;
        }
    }
}
