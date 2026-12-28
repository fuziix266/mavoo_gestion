<?php

declare(strict_types=1);

namespace Admin\Controller;

use Auth\Service\AuthService;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Adapter\Driver\StatementInterface;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Http\Client;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\Mvc\MvcEvent;
use Laminas\Session\Container;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;
use Ramsey\Uuid\Uuid;

/**
 * IndexController - Módulo Admin
 *
 * Reescrito para usar Laminas DB directamente (sin Laravel Eloquent).
 * Mantiene la API pública (nombres de métodos y firmas) intacta para
 * no romper las rutas existentes en Admin/module.config.php.
 */
class IndexController extends AbstractActionController
{
    private Adapter $db;

    private ?AuthService $auth;

    public function __construct(Adapter $db, ?AuthService $auth = null)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    /**
     * Guard de autorización por rol para todo el módulo Admin:
     * solo usuarios con rol 'dios', 'ceo' o 'admin' pueden acceder.
     */
    public function onDispatch(MvcEvent $e)
    {
        $roles = [];
        if ($this->auth !== null) {
            $identity = $this->auth->getIdentity();
            $roles = $identity ? $this->auth->getUserRoles((int) ($identity['id'] ?? 0)) : [];
        }
        if (empty($roles)) {
            $session = new Container('auth');
            $roles = is_array($session->roles ?? null) ? $session->roles : [];
        }

        if (empty(array_intersect(['dios', 'ceo', 'admin'], $roles))) {
            $request = $this->getRequest();
            $accept = $request->getHeader('Accept') ? $request->getHeader('Accept')->getFieldValue() : '';
            if ((method_exists($request, 'isXmlHttpRequest') && $request->isXmlHttpRequest()) || str_contains($accept, 'application/json')) {
                $this->getResponse()->setStatusCode(403);
                $result = new JsonModel(['ok' => false, 'error' => 'Acceso denegado: rol insuficiente']);
                $e->setResult($result);

                return $result;
            }
            $this->getResponse()->setStatusCode(403);
            $targetRoute = in_array('jugador', $roles, true) ? 'jugador' : 'dashboard';
            $resp = $this->redirect()->toRoute($targetRoute);
            $e->setResult($resp);

            return $resp;
        }

        return parent::onDispatch($e);
    }

    public function indexAction()
    {
        return $this->redirect()->toRoute('admin.ceo.estadisticas');
    }

    public function moderadoresAction()
    {
        return $this->renderRolesList();
    }

    public function ceoAdminsAction()
    {
        return $this->renderRolesList();
    }

    public function diosCeoAction()
    {
        return $this->renderRolesList();
    }

    public function diosDiosAction()
    {
        return $this->renderRolesList();
    }

    /**
     * Pantalla de gestión de roles (moderador/ceo/dios/...).
     * Equivalente a renderRolesList() pero con SQL nativo.
     */
    private function renderRolesList(): ViewModel
    {
        $prefixes = $this->getPrefixes();
        $accessCL = $prefixes['accessCL'];

        // Usuarios que SÍ tienen el rol
        $usuarios = $this->fetchUsersWithRole($accessCL);

        // Usuarios que NO tienen ese rol
        $usuariosSinRol = $this->fetchUsersWithoutRole($accessCL);

        $viewModel = new ViewModel([
            'usuarios' => $usuarios,
            'usuariosSinRol' => $usuariosSinRol,
            'accessCL' => $accessCL,
            'baseCL' => $prefixes['baseCL'],
            'tituloCL' => $prefixes['tituloCL'],
            'TITtituloCL' => $prefixes['TITtituloCL'],
        ]);
        $viewModel->setTemplate('admin/index/dios');

        return $viewModel;
    }

    /**
     * Devuelve usuarios que tienen el rol indicado, con sus relaciones:
     * detalle, whatsapps, foto_perfil y pais (como objetos simples).
     *
     * @return array<int, object>
     */
    private function fetchUsersWithRole(string $roleName): array
    {
        $sql = <<<'SQL'
        SELECT u.id, u.uuid, u.name, u.email, u.pais_uuid, u.created_at,
               ud.nacimiento, ud.genero, ud.documento,
               p.sigla AS pais_sigla,
               fp.url AS foto_url, fp.mini_url AS foto_mini_url
          FROM users u
          INNER JOIN model_has_roles mhr
                 ON mhr.model_id = u.id AND mhr.model_type = ?
          INNER JOIN roles r ON r.id = mhr.role_id AND r.name = ?
          LEFT JOIN users_detalle ud ON ud.user_id = u.id
          LEFT JOIN paises p ON p.uuid = u.pais_uuid
          LEFT JOIN foto_perfil fp ON fp.user_id = u.id
         ORDER BY u.created_at DESC
SQL;

        $rows = $this->fetchAll($sql, ['App\\Models\\User', $roleName]);

        // Adjuntar whatsapps por usuario
        $userIds = array_map(fn ($r) => (int) $r['id'], $rows);
        $whatsapps = $this->fetchWhatsappsByUserIds($userIds);

        foreach ($rows as &$r) {
            $r['whatsapps'] = $whatsapps[(int) $r['id']] ?? [];
            $r['created_at'] = $r['created_at'] ?? null;
            $r['foto'] = new \stdClass;
            $r['foto']->url = $r['foto_url'] ?? null;
            $r['foto']->mini_url = $r['foto_mini_url'] ?? null;
            $r['detalle'] = new \stdClass;
            $r['detalle']->genero = $r['genero'] ?? null;
            $r['detalle']->documento = $r['documento'] ?? null;
            $r['detalle']->nacimiento = $r['nacimiento'] ?? null;
            $r['pais'] = new \stdClass;
            $r['pais']->sigla = $r['pais_sigla'] ?? null;
            unset($r['foto_url'], $r['foto_mini_url'], $r['pais_sigla']);
        }

        return $this->arrayRowsToObjects($rows);
    }

    /**
     * Devuelve usuarios que NO tienen el rol indicado.
     *
     * @return array<int, object>
     */
    private function fetchUsersWithoutRole(string $roleName): array
    {
        $sql = <<<'SQL'
        SELECT u.id, u.uuid, u.name, u.email
          FROM users u
         WHERE NOT EXISTS (
             SELECT 1 FROM model_has_roles mhr
             INNER JOIN roles r ON r.id = mhr.role_id
             WHERE mhr.model_id = u.id
               AND mhr.model_type = ?
               AND r.name = ?
         )
         ORDER BY u.name
         LIMIT 100
SQL;
        $rows = $this->fetchAll($sql, ['App\\Models\\User', $roleName]);

        return $this->arrayRowsToObjects($rows);
    }

    /**
     * Devuelve un array [user_id => [ {id, numero, defecto}, ... ]]
     */
    private function fetchWhatsappsByUserIds(array $userIds): array
    {
        if (empty($userIds)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        $sql = "SELECT w.id, w.numero, uw.defecto, uw.user_id
                  FROM whatsapp w
                  INNER JOIN user_whatsapp uw ON uw.whatsapp_id = w.id
                 WHERE uw.user_id IN ($placeholders)";
        $rows = $this->fetchAll($sql, $userIds);
        $grouped = [];
        foreach ($rows as $r) {
            $uid = (int) $r['user_id'];
            if (! isset($grouped[$uid])) {
                $grouped[$uid] = [];
            }
            $obj = new \stdClass;
            $obj->id = (int) $r['id'];
            $obj->numero = $r['numero'];
            $obj->pivot = new \stdClass;
            $obj->pivot->defecto = (bool) $r['defecto'];
            $grouped[$uid][] = $obj;
        }

        return $grouped;
    }

    private function arrayRowsToObjects(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            if (is_array($r)) {
                $obj = new \stdClass;
                foreach ($r as $k => $v) {
                    $obj->{$k} = $v;
                }
                $out[] = $obj;
            } else {
                $out[] = $r;
            }
        }

        return $out;
    }

    public function tutorialesAction()
    {
        $slug = trim((string) ($this->params()->fromRoute('slug', '') ?: $this->params()->fromQuery('ver', '')));
        $validSlugs = [
            'crear-cuenta',
            'editar-usuario',
            'crear-torneo',
            'categorias',
            'nominas',
            'fixture-ranking',
        ];
        if ($slug !== '' && ! in_array($slug, $validSlugs, true)) {
            $slug = '';
        }

        $viewModel = new ViewModel([
            'tituloCL' => 'Centro de Tutoriales para Administradores',
            'TITtituloCL' => 'Administrador',
            'activeSlug' => $slug,
        ]);
        $viewModel->setTemplate('admin/index/tutoriales');

        return $viewModel;
    }

    public function usuariosAction()
    {
        $paises = $this->fetchAll('SELECT uuid, pais FROM paises ORDER BY pais ASC');
        $allRoles = $this->fetchAll('SELECT id, name FROM roles ORDER BY id ASC');
        $esDios = $this->auth && $this->auth->hasRole('dios');
        $rolesDisponibles = array_values(array_filter(
            $allRoles,
            static fn ($r) => $esDios || ($r['name'] ?? '') !== 'dios'
        ));

        $flash = $_SESSION['mavoo_flash'] ?? [];
        unset($_SESSION['mavoo_flash']);

        $viewModel = new ViewModel([
            'accessCL' => 'ceo',
            'baseCL' => 'admin.ceo.usuarios',
            'tituloCL' => 'Gestión de Usuarios',
            'TITtituloCL' => 'CEO',
            'paises' => $paises,
            'rolesDisponibles' => $rolesDisponibles,
            'flash' => $flash,
        ]);
        $viewModel->setTemplate('admin/index/usuarios');

        return $viewModel;
    }

    /**
     * POST /admin/ceo/usuarios/crear
     * Crea una cuenta de usuario completa (users + users_detalle + model_has_roles + whatsapp opcional).
     */
    public function crearUsuarioAction()
    {
        $request = $this->getRequest();
        $isAjax = strtolower((string) $request->getHeader('X-Requested-With')?->getFieldValue()) === 'xmlhttprequest'
            || str_contains((string) $request->getHeader('Accept')?->getFieldValue(), 'application/json');

        if (! $request->isPost()) {
            return $isAjax
                ? new JsonModel(['ok' => false, 'error' => 'Método no permitido'])
                : $this->redirect()->toRoute('admin.ceo.usuarios');
        }

        $body = $request->getPost()->toArray();
        if (empty($body)) {
            $decoded = json_decode((string) $request->getContent(), true);
            if (is_array($decoded)) {
                $body = $decoded;
            }
        }

        $name = trim((string) ($body['name'] ?? ''));
        $email = mb_strtolower(trim((string) ($body['email'] ?? '')), 'UTF-8');
        $password = (string) ($body['password'] ?? '');
        if ($password === '') {
            $password = 'temporal1234';
        }
        $paisUuid = trim((string) ($body['pais_uuid'] ?? '')) ?: null;
        $documento = trim((string) ($body['documento'] ?? '')) ?: null;
        $nacimiento = trim((string) ($body['nacimiento'] ?? '')) ?: null;
        $genero = in_array($body['genero'] ?? '', ['hombre', 'mujer'], true) ? (string) $body['genero'] : null;
        $telefono = preg_replace('/\D+/', '', (string) ($body['telefono'] ?? ''));
        $rolesInput = $body['roles'] ?? [];
        if (! is_array($rolesInput)) {
            $rolesInput = [$rolesInput];
        }
        $rolesInput = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $rolesInput)))));

        $fail = function (string $msg) use ($isAjax) {
            if ($isAjax) {
                $this->getResponse()->setStatusCode(422);

                return new JsonModel(['ok' => false, 'error' => $msg]);
            }
            $_SESSION['mavoo_flash'][] = ['type' => 'danger', 'message' => $msg];

            return $this->redirect()->toRoute('admin.ceo.usuarios');
        };

        if ($name === '') {
            return $fail('El nombre completo es obligatorio.');
        }
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $fail('Debes ingresar un correo electrónico válido.');
        }
        if (strlen($password) < 6) {
            return $fail('La contraseña debe tener al menos 6 caracteres.');
        }

        $exists = $this->fetchOne('SELECT id FROM users WHERE LOWER(email) = ? LIMIT 1', [$email]);
        if (! empty($exists)) {
            return $fail("Ya existe una cuenta registrada con el correo {$email}.");
        }

        // Si no se especificó país, usar Chile por defecto si existe
        if ($paisUuid === null) {
            $cl = $this->fetchOne("SELECT uuid FROM paises WHERE pais LIKE '%Chile%' LIMIT 1");
            $paisUuid = $cl['uuid'] ?? null;
        }

        $userUuid = Uuid::uuid4()->toString();
        $passHash = password_hash($password, PASSWORD_BCRYPT);
        $userId = $this->dbWrite(
            'INSERT INTO users (uuid, pais_uuid, name, email, email_verified_at, password, created_at, updated_at)
             VALUES (?, ?, ?, ?, NOW(), ?, NOW(), NOW())',
            [$userUuid, $paisUuid, $name, $email, $passHash]
        );
        if (! $userId) {
            return $fail('No se pudo crear el usuario en la base de datos.');
        }

        // Crear users_detalle
        $this->dbWrite(
            "INSERT INTO users_detalle (uuid, user_id, nacimiento, genero, idioma, documento, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'es-CL', ?, NOW(), NOW())",
            [Uuid::uuid4()->toString(), (int) $userId, $nacimiento, $genero, $documento]
        );

        // Asignar roles (default: jugador; solo 'dios' puede asignar rol 'dios')
        if (empty($rolesInput)) {
            $rolesInput = ['jugador'];
        }
        $esDios = $this->auth && $this->auth->hasRole('dios');
        $assignedRoles = [];
        foreach ($rolesInput as $roleName) {
            if ($roleName === 'dios' && ! $esDios) {
                continue;
            }
            $rRow = $this->fetchOne('SELECT id, name FROM roles WHERE name = ? LIMIT 1', [$roleName]);
            if (! empty($rRow['id'])) {
                $this->dbWrite(
                    "INSERT IGNORE INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)",
                    [(int) $rRow['id'], (int) $userId]
                );
                $assignedRoles[] = (string) $rRow['name'];
            }
        }

        // Registrar WhatsApp opcional
        if ($telefono !== '') {
            $wa = $this->fetchOne('SELECT id FROM whatsapp WHERE numero = ? LIMIT 1', [$telefono]);
            if (empty($wa)) {
                $this->dbWrite(
                    'INSERT INTO whatsapp (uuid, numero, defecto, created_at, updated_at) VALUES (?, ?, 0, NOW(), NOW())',
                    [Uuid::uuid4()->toString(), $telefono]
                );
                $wa = $this->fetchOne('SELECT id FROM whatsapp WHERE numero = ? LIMIT 1', [$telefono]);
            }
            if (! empty($wa['id'])) {
                $this->dbWrite(
                    'INSERT IGNORE INTO user_whatsapp (user_id, whatsapp_id, defecto, created_at, updated_at) VALUES (?, ?, 1, NOW(), NOW())',
                    [(int) $userId, (int) $wa['id']]
                );
            }
        }

        $msg = "Usuario '{$name}' ({$email}) creado correctamente con roles: " . implode(', ', $assignedRoles) . '.';
        if ($isAjax) {
            return new JsonModel([
                'ok' => true,
                'message' => $msg,
                'user' => [
                    'id' => (int) $userId,
                    'uuid' => $userUuid,
                    'name' => $name,
                    'email' => $email,
                    'roles' => $assignedRoles,
                ],
            ]);
        }

        $_SESSION['mavoo_flash'][] = ['type' => 'success', 'message' => $msg];

        return $this->redirect()->toRoute('admin.ceo.usuarios');
    }

    public function estadisticasAction()
    {
        // Total de usuarios
        $totalUsuarios = (int) ($this->fetchOne('SELECT COUNT(*) AS c FROM users')['c'] ?? 0);

        // Usuarios con foto
        $conFoto = (int) ($this->fetchOne('SELECT COUNT(DISTINCT user_id) AS c FROM foto_perfil WHERE url IS NOT NULL')['c'] ?? 0);
        $porcConFoto = $totalUsuarios > 0 ? round(($conFoto / $totalUsuarios) * 100, 2) : 0;

        // Usuarios con al menos un WhatsApp
        $usuariosConWhatsapp = (int) ($this->fetchOne('SELECT COUNT(DISTINCT uw.user_id) AS c FROM user_whatsapp uw')['c'] ?? 0);
        $porcConWhatsapp = $totalUsuarios > 0 ? round(($usuariosConWhatsapp / $totalUsuarios) * 100, 2) : 0;

        // Promedio de WhatsApps por usuario (ratio global)
        $totalWhatsapps = (int) ($this->fetchOne('SELECT COUNT(*) AS c FROM user_whatsapp')['c'] ?? 0);
        $promWhatsapp = $totalUsuarios > 0 ? round($totalWhatsapps / $totalUsuarios, 2) : 0;

        // Nuevos usuarios por mes (últimos 12) - formato MySQL portable
        $nuevosPorMesRaw = $this->fetchAll("SELECT DATE_FORMAT(created_at, '%Y-%m') AS mes_key,
                    DATE_FORMAT(created_at, '%b')     AS mes_label,
                    COUNT(*)                         AS total
               FROM users
              WHERE created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
              GROUP BY DATE_FORMAT(created_at, '%Y-%m'), DATE_FORMAT(created_at, '%b')
              ORDER BY MIN(created_at)"
        );
        $nuevosUsuariosPorMes = [];
        foreach ($nuevosPorMesRaw as $row) {
            $nuevosUsuariosPorMes[$row['mes_label']] = (int) $row['total'];
        }

        // Top 10 países (LEFT JOIN directo, sin Eloquent)
        $paisesRaw = $this->fetchAll("SELECT COALESCE(p.sigla, 'N/D') AS pais, COUNT(*) AS total
               FROM users u
               LEFT JOIN paises p ON p.uuid = u.pais_uuid
              WHERE u.pais_uuid IS NOT NULL
              GROUP BY p.sigla
              ORDER BY total DESC
              LIMIT 10");

        // Distribución por género
        $generoRaw = $this->fetchAll("SELECT COALESCE(genero, 'N/D') AS genero, COUNT(*) AS total
               FROM users_detalle
              WHERE genero IS NOT NULL
              GROUP BY genero");
        $genero = [];
        foreach ($generoRaw as $g) {
            $genero[$g['genero']] = (int) $g['total'];
        }

        // Sin WhatsApp
        $sinWhatsapp = $totalUsuarios - $usuariosConWhatsapp;

        // Cantidad de WhatsApps por usuario
        $cantidades = $this->fetchAll(
            'SELECT t.cantidad AS cuantos, COUNT(*) AS usuarios
               FROM (
                   SELECT COUNT(uw.whatsapp_id) AS cantidad
                     FROM users u
                     LEFT JOIN user_whatsapp uw ON uw.user_id = u.id
                    GROUP BY u.id
               ) t
              GROUP BY t.cantidad'
        );
        $usuarios1 = $usuarios2 = $usuarios3mas = 0;
        foreach ($cantidades as $c) {
            $cuantos = (int) $c['cuantos'];
            $uCount = (int) $c['usuarios'];
            if ($cuantos === 1) {
                $usuarios1 = $uCount;
            } elseif ($cuantos === 2) {
                $usuarios2 = $uCount;
            } elseif ($cuantos >= 3) {
                $usuarios3mas += $uCount;
            }
        }

        // Rangos etarios
        $rangos = [
            '<18' => [0, 17],
            '18-24' => [18, 24],
            '25-34' => [25, 34],
            '35-44' => [35, 44],
            '45-54' => [45, 54],
            '55-64' => [55, 64],
            '65+' => [65, 200],
        ];
        $usuariosPorEdad = [];
        $nacimientos = $this->fetchAll('SELECT nacimiento FROM users_detalle WHERE nacimiento IS NOT NULL');
        $now = new \DateTimeImmutable;
        foreach ($nacimientos as $n) {
            try {
                $fnac = new \DateTimeImmutable($n['nacimiento']);
                $edad = (int) $now->diff($fnac)->y;
            } catch (\Throwable $e) {
                continue;
            }
            foreach ($rangos as $rango => [$min, $max]) {
                if ($edad >= $min && $edad <= $max) {
                    $usuariosPorEdad[$rango] = ($usuariosPorEdad[$rango] ?? 0) + 1;
                    break;
                }
            }
        }
        // Asegurar todas las claves
        foreach ($rangos as $rango => $_) {
            $usuariosPorEdad[$rango] = $usuariosPorEdad[$rango] ?? 0;
        }

        $tituloCL = 'Estadísticas del sistema';

        $viewModel = new ViewModel(compact(
            'tituloCL', 'totalUsuarios', 'porcConFoto', 'porcConWhatsapp',
            'promWhatsapp', 'nuevosUsuariosPorMes', 'paisesRaw',
            'genero', 'sinWhatsapp', 'usuariosConWhatsapp',
            'usuarios1', 'usuarios2', 'usuarios3mas', 'usuariosPorEdad'
        ));
        $viewModel->setTemplate('admin/index/estadisticas');

        return $viewModel;
    }

    public function buscarUsuarioAction()
    {
        $term = trim((string) $this->params()->fromQuery('q', ''));
        $page = max(1, (int) $this->params()->fromQuery('page', 1));
        $perPage = 30;
        $offset = ($page - 1) * $perPage;

        $tokens = preg_split('/\s+/u', $term, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $tokenClauses = [];
        $params = [];
        foreach ($tokens as $tok) {
            $like = '%' . mb_strtolower($tok, 'UTF-8') . '%';
            $docClean = preg_replace('/[^0-9kK]/', '', $tok) ?? '';
            if ($docClean !== '' && strlen($docClean) >= 4) {
                $tokenClauses[] = "(LOWER(u.name) LIKE ? OR LOWER(u.email) LIKE ? OR REPLACE(REPLACE(LOWER(COALESCE(ud.documento, '')), '.', ''), '-', '') LIKE ?)";
                $params[] = $like;
                $params[] = $like;
                $params[] = '%' . strtolower($docClean) . '%';
            } else {
                $tokenClauses[] = "(LOWER(u.name) LIKE ? OR LOWER(u.email) LIKE ? OR LOWER(COALESCE(ud.documento, '')) LIKE ?)";
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
            }
        }
        $extraWhere = ! empty($tokenClauses) ? (' AND ' . implode(' AND ', $tokenClauses)) : '';

        $rows = $this->fetchAll(
            "SELECT u.id, u.name, u.email, ud.documento
               FROM users u
               LEFT JOIN users_detalle ud ON ud.user_id = u.id
              WHERE u.name NOT IN ('ceo','dios')
                AND u.id NOT IN (
                    SELECT u2.id FROM users u2
                    INNER JOIN model_has_roles mhr ON mhr.model_id = u2.id
                    INNER JOIN roles r ON r.id = mhr.role_id
                    WHERE mhr.model_type = 'App\\\\Models\\\\User'
                      AND r.name IN ('ceo','dios')
                )
                {$extraWhere}
              ORDER BY u.name
              LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        $results = array_map(
            static function ($u) {
                $doc = trim((string) ($u['documento'] ?? ''));
                $extra = $u['email'] . ($doc !== '' ? ' · ' . $doc : '');
                return ['id' => (int) $u['id'], 'text' => $u['name'] . ' (' . $extra . ')'];
            },
            $rows
        );

        return new JsonModel(['results' => $results, 'more' => count($rows) === $perPage]);
    }

    public function modalUsuarioAction()
    {
        $userId = (int) $this->params()->fromRoute('user');
        $row = $this->fetchOne('SELECT * FROM users WHERE id = ?', [$userId]);
        if (! $row) {
            return $this->redirect()->toRoute('admin.ceo.usuarios');
        }
        $user = (object) $row;

        $detalle = $this->fetchOne('SELECT * FROM users_detalle WHERE user_id = ?', [$userId]) ?: [];
        $user->detalle = (object) $detalle;

        // editar-modal.phtml lee $user->foto->mini_url/->url (igual que dios.phtml);
        // sin esto la propiedad no existe y cada render emite un warning de
        // "Undefined property" antes de caer al avatar por defecto.
        $foto = $this->fetchOne('SELECT url, mini_url FROM foto_perfil WHERE user_id = ?', [$userId]) ?: [];
        $user->foto = (object) ['url' => $foto['url'] ?? null, 'mini_url' => $foto['mini_url'] ?? null];

        $whatsapps = $this->fetchWhatsappsByUserIds([$userId]);
        $user->whatsapps = $whatsapps[$userId] ?? [];

        $userRolesRows = $this->fetchAll(
            'SELECT r.name FROM roles r INNER JOIN model_has_roles mhr ON mhr.role_id = r.id WHERE mhr.model_id = ? AND mhr.model_type = ?',
            [$userId, 'App\\Models\\User']
        );
        $userRoles = array_map(static fn ($r) => (string) ($r['name'] ?? ''), $userRolesRows);

        $allRoles = $this->fetchAll('SELECT id, name FROM roles ORDER BY id ASC');
        $esDios = $this->auth && $this->auth->hasRole('dios');
        $rolesDisponibles = array_values(array_filter(
            $allRoles,
            static fn ($r) => $esDios || ($r['name'] ?? '') !== 'dios'
        ));

        $paises = $this->fetchAll('SELECT uuid, pais FROM paises ORDER BY pais');

        $viewModel = new ViewModel([
            'user' => $user,
            'baseCL' => 'admin.ceo.usuarios',
            'tituloCL' => 'Gestión de Usuarios',
            'TITtituloCL' => 'CEO',
            'paises' => $paises,
            'userRoles' => $userRoles,
            'rolesDisponibles' => $rolesDisponibles,
        ]);
        $viewModel->setTerminal(true);
        $viewModel->setTemplate('admin/index/editar-modal');

        return $viewModel;
    }

    public function updateUsuarioAction()
    {
        $userId = (int) $this->params()->fromRoute('user');
        if ($userId && $this->getRequest()->isPost()) {
            $body = $this->getRequest()->getPost()->toArray();
            $name = isset($body['name']) && trim((string) $body['name']) !== '' ? trim((string) $body['name']) : null;
            $email = isset($body['email']) && trim((string) $body['email']) !== '' ? trim((string) $body['email']) : null;
            $paisUuid = isset($body['pais_uuid']) && trim((string) $body['pais_uuid']) !== '' ? trim((string) $body['pais_uuid']) : null;

            $this->dbWrite(
                'UPDATE users SET
                    name = COALESCE(?, name),
                    email = COALESCE(?, email),
                    pais_uuid = COALESCE(?, pais_uuid),
                    updated_at = NOW()
                  WHERE id = ?',
                [$name, $email, $paisUuid, $userId]
            );

            $newPassword = (string) ($body['new_password'] ?? '');
            if (strlen($newPassword) >= 6) {
                $this->dbWrite(
                    'UPDATE users SET password = ?, updated_at = NOW() WHERE id = ?',
                    [password_hash($newPassword, PASSWORD_BCRYPT), $userId]
                );
            }

            $documento = trim((string) ($body['documento'] ?? ''));
            $nacimiento = isset($body['nacimiento']) && trim((string) $body['nacimiento']) !== '' ? trim((string) $body['nacimiento']) : null;
            $genero = isset($body['genero']) && in_array($body['genero'], ['hombre', 'mujer'], true) ? $body['genero'] : null;

            $detalleExists = $this->fetchOne('SELECT id FROM users_detalle WHERE user_id = ?', [$userId]);
            if (! empty($detalleExists)) {
                $this->dbWrite(
                    'UPDATE users_detalle SET documento = ?, nacimiento = ?, genero = ?, updated_at = NOW() WHERE user_id = ?',
                    [$documento, $nacimiento, $genero, $userId]
                );
            } else {
                $this->dbWrite(
                    "INSERT INTO users_detalle (uuid, user_id, documento, nacimiento, genero, idioma, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, 'es-CL', NOW(), NOW())",
                    [Uuid::uuid4()->toString(), $userId, $documento, $nacimiento, $genero]
                );
            }

            // WhatsApp
            $numeroRaw = $body['nuevo_whatsapp'] ?? '';
            $numeroLimpio = preg_replace('/\D+/', '', (string) $numeroRaw);
            if ($numeroLimpio !== '') {
                $wa = $this->fetchOne('SELECT id FROM whatsapp WHERE numero = ? LIMIT 1', [$numeroLimpio]);
                if (! $wa) {
                    $this->dbWrite(
                        'INSERT INTO whatsapp (uuid, numero, defecto, created_at, updated_at) VALUES (?, ?, 0, NOW(), NOW())',
                        [Uuid::uuid4()->toString(), $numeroLimpio]
                    );
                    $wa = $this->fetchOne('SELECT id FROM whatsapp WHERE numero = ? LIMIT 1', [$numeroLimpio]);
                }
                if (! empty($wa['id'])) {
                    $existsWa = $this->fetchOne(
                        'SELECT 1 FROM user_whatsapp WHERE user_id = ? AND whatsapp_id = ?',
                        [$userId, (int) $wa['id']]
                    );
                    if (! $existsWa) {
                        $this->dbWrite(
                            'INSERT INTO user_whatsapp (user_id, whatsapp_id, defecto, created_at, updated_at) VALUES (?, ?, 0, NOW(), NOW())',
                            [$userId, (int) $wa['id']]
                        );
                    }
                    if (! empty($body['nuevo_defecto'])) {
                        $this->dbWrite(
                            'UPDATE user_whatsapp SET defecto = (CASE WHEN whatsapp_id = ? THEN 1 ELSE 0 END) WHERE user_id = ?',
                            [(int) $wa['id'], $userId]
                        );
                    }
                }
            } elseif (! empty($body['whatsapp_defecto'])) {
                $this->dbWrite(
                    'UPDATE user_whatsapp SET defecto = (CASE WHEN whatsapp_id = ? THEN 1 ELSE 0 END) WHERE user_id = ?',
                    [(int) $body['whatsapp_defecto'], $userId]
                );
            }

            // Roles (si vienen del modal de edición)
            if (! empty($body['roles_present'])) {
                $rolesInput = $body['roles'] ?? [];
                if (! is_array($rolesInput)) {
                    $rolesInput = [$rolesInput];
                }
                $rolesInput = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $rolesInput)))));
                $esDios = $this->auth && $this->auth->hasRole('dios');

                if ($esDios) {
                    $this->dbWrite(
                        "DELETE FROM model_has_roles WHERE model_id = ? AND model_type = 'App\\\\Models\\\\User'",
                        [$userId]
                    );
                } else {
                    $this->dbWrite(
                        "DELETE mhr FROM model_has_roles mhr
                         INNER JOIN roles r ON r.id = mhr.role_id
                         WHERE mhr.model_id = ? AND mhr.model_type = 'App\\\\Models\\\\User' AND r.name <> 'dios'",
                        [$userId]
                    );
                }

                foreach ($rolesInput as $roleName) {
                    if ($roleName === 'dios' && ! $esDios) {
                        continue;
                    }
                    $rRow = $this->fetchOne('SELECT id FROM roles WHERE name = ? LIMIT 1', [$roleName]);
                    if (! empty($rRow['id'])) {
                        $this->dbWrite(
                            "INSERT IGNORE INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)",
                            [(int) $rRow['id'], $userId]
                        );
                    }
                }
            }
        }

        $_SESSION['mavoo_flash'][] = ['type' => 'success', 'message' => 'Usuario actualizado con éxito'];

        return $this->redirect()->toRoute('admin.ceo.usuarios');
    }

    // =========================================================
    // CEO / Accesos
    // =========================================================

    public function accesosAction()
    {
        $deportes = $this->fetchAll('SELECT uuid, deporte FROM deportes ORDER BY deporte');

        $viewModel = new ViewModel([
            'deportes' => $this->arrayRowsToObjects($deportes),
            'tituloCL' => 'Gestión de Accesos',
            'TITtituloCL' => 'CEO',
            'baseCL' => 'admin.ceo.accesos',
        ]);
        $viewModel->setTemplate('admin/index/accesos');

        return $viewModel;
    }

    /** Select2 AJAX: accesos de un deporte */
    public function buscarAccesosPorDeporteAction()
    {
        $uuid = $this->params()->fromRoute('deporte_uuid');
        $term = strtolower((string) $this->params()->fromQuery('q', ''));
        $page = max(1, (int) $this->params()->fromQuery('page', 1));
        $perPage = 20;

        $offset = ($page - 1) * $perPage;
        $rows = $this->fetchAll("SELECT uuid, nombre
               FROM deporte_accesos
              WHERE deporte_uuid = ?
                AND LOWER(nombre) LIKE ?
              ORDER BY nombre
              LIMIT {$perPage} OFFSET {$offset}",
            [$uuid, '%'.$term.'%']);

        $results = array_map(fn ($a) => ['id' => $a['uuid'], 'text' => $a['nombre']], $rows);

        return new JsonModel([
            'results' => $results,
            'more' => count($rows) === $perPage,
        ]);
    }

    /** POST AJAX: devuelve HTML de filas para la tabla de usuarios con ese acceso */
    public function listarAccesosAction()
    {
        $body = $this->getRequest()->getPost()->toArray();
        if (empty($body)) {
            $body = json_decode((string) $this->getRequest()->getContent(), true) ?: [];
        }
        $deporteUuid = $body['deporte_uuid'] ?? null;
        $accesoUuid = $body['acceso_uuid'] ?? null;

        $acceso = $this->fetchOne(
            'SELECT roles, permisos FROM deporte_accesos WHERE uuid = ?',
            [$accesoUuid]
        );

        if (! $acceso) {
            return new JsonModel(['html' => '', 'error' => 'Acceso no encontrado']);
        }

        $roles = json_decode($acceso['roles'] ?? '[]', true) ?: [];
        $permisos = json_decode($acceso['permisos'] ?? '[]', true) ?: [];

        // Candidatos con algún rol o permiso
        $usuarios = $this->fetchAll(
            'SELECT DISTINCT u.id, u.name, u.email
               FROM users u
              WHERE u.id IN (
                    SELECT model_id FROM model_has_roles
                     WHERE model_type = ? AND role_id IN (SELECT r.id FROM roles r WHERE r.name IN ('.$this->placeholders($roles).'))
              ) OR u.id IN (
                    SELECT model_id FROM model_has_permissions
                     WHERE model_type = ? AND permission_id IN (SELECT p.id FROM permissions p WHERE p.name IN ('.$this->placeholders($permisos).'))
              )',
            array_merge(['App\\Models\\User'], $roles, ['App\\Models\\User'], $permisos)
        );

        $html = '';
        foreach ($usuarios as $u) {
            $userRoles = $this->fetchAll('SELECT r.name FROM roles r
                 INNER JOIN model_has_roles mhr ON mhr.role_id = r.id
                 WHERE mhr.model_id = ? AND mhr.model_type = ?',
                [$u['id'], 'App\\Models\\User']);
            $userPerms = $this->fetchAll('SELECT p.name FROM permissions p
                 INNER JOIN model_has_permissions mhp ON mhp.permission_id = p.id
                 WHERE mhp.model_id = ? AND mhp.model_type = ?',
                [$u['id'], 'App\\Models\\User']);

            $userRoles = array_filter(
                array_map(fn ($r) => $r['name'], $userRoles),
                fn ($r) => ! in_array(strtolower($r), ['ceo', 'dios', 'admin'], true)
            );
            $userPerms = array_map(fn ($p) => $p['name'], $userPerms);

            $rolesHtml = empty($userRoles)
                ? '<span class="text-muted">—</span>'
                : implode('', array_map(
                    fn ($r) => '<span class="badge bg-light text-dark me-1">'.htmlspecialchars($r).'</span>',
                    $userRoles
                ));
            $permsHtml = empty($userPerms)
                ? '<span class="text-muted">—</span>'
                : implode('', array_map(
                    fn ($p) => '<span class="badge bg-light text-dark me-1">'.htmlspecialchars($p).'</span>',
                    $userPerms
                ));

            $reqRoles = $roles ? implode(', ', $roles) : '—';
            $reqPerms = $permisos ? implode(', ', $permisos) : '—';

            $html .= "<tr>
                <td>
                    <p class='fs-6'>".htmlspecialchars($u['name'])."</p>
                    <p class='f-w-500 text-muted small'>".htmlspecialchars($u['email'])."</p>
                </td>
                <td>{$rolesHtml}</td>
                <td>{$permsHtml}</td>
                <td>
                    <details><summary class='small text-muted'>Requisitos del acceso</summary>
                    <div class='mt-1 small'>
                        <strong>Roles:</strong> {$reqRoles}<br>
                        <strong>Permisos:</strong> {$reqPerms}
                    </div></details>
                </td>
            </tr>";
        }

        return new JsonModel(['html' => $html]);
    }

    /** POST: otorga roles y permisos de un acceso a un usuario */
    public function otorgarAccesoAction()
    {
        $userId = (int) $this->params()->fromPost('user_id');
        $accesoUuid = (string) $this->params()->fromPost('acceso_uuid');

        $acceso = $this->fetchOne(
            'SELECT roles, permisos FROM deporte_accesos WHERE uuid = ?',
            [$accesoUuid]
        );

        if (! $acceso || ! $userId) {
            $_SESSION['mavoo_flash'][] = ['type' => 'error', 'message' => 'Datos inválidos'];

            return $this->redirect()->toRoute('admin.ceo.accesos');
        }

        $roles = json_decode($acceso['roles'] ?? '[]', true) ?: [];
        $permisos = json_decode($acceso['permisos'] ?? '[]', true) ?: [];

        foreach ($roles as $r) {
            $rol = $this->fetchOne('SELECT id FROM roles WHERE name = ?', [$r]);
            if (! $rol) {
                $this->dbQuery(
                    "INSERT INTO roles (name, guard_name, created_at, updated_at) VALUES (?, 'web', NOW(), NOW())",
                    [$r]
                );
                $rol = $this->fetchOne('SELECT id FROM roles WHERE name = ?', [$r]);
            }
            $exists = $this->fetchOne(
                'SELECT 1 FROM model_has_roles WHERE role_id = ? AND model_id = ? AND model_type = ?',
                [$rol['id'], $userId, 'App\\Models\\User']
            );
            if (! $exists) {
                $this->dbWrite(
                    'INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, ?, ?)',
                    [$rol['id'], 'App\\Models\\User', $userId]
                );
            }
        }
        foreach ($permisos as $p) {
            $perm = $this->fetchOne('SELECT id FROM permissions WHERE name = ?', [$p]);
            if (! $perm) {
                $this->dbWrite(
                    "INSERT INTO permissions (name, guard_name, created_at, updated_at) VALUES (?, 'web', NOW(), NOW())",
                    [$p]
                );
                $perm = $this->fetchOne('SELECT id FROM permissions WHERE name = ?', [$p]);
            }
            $exists = $this->fetchOne(
                'SELECT 1 FROM model_has_permissions WHERE permission_id = ? AND model_id = ? AND model_type = ?',
                [$perm['id'], $userId, 'App\\Models\\User']
            );
            if (! $exists) {
                $this->dbWrite(
                    'INSERT INTO model_has_permissions (permission_id, model_type, model_id) VALUES (?, ?, ?)',
                    [$perm['id'], 'App\\Models\\User', $userId]
                );
            }
        }

        $_SESSION['mavoo_flash'][] = ['type' => 'success', 'message' => 'Acceso otorgado correctamente'];

        return $this->redirect()->toRoute('admin.ceo.accesos');
    }

    // =========================================================
    // CEO / Categorías
    // =========================================================

    public function categoriasAction()
    {
        $deportes = $this->fetchAll('SELECT id, uuid, deporte, alias FROM deportes ORDER BY deporte');
        $viewModel = new ViewModel([
            'deportes' => $this->arrayRowsToObjects($deportes),
            'tituloCL' => 'Gestión de Categorías',
            'TITtituloCL' => 'CEO',
            'baseCL' => 'admin.ceo.categorias',
        ]);
        $viewModel->setTemplate('admin/index/categorias');

        return $viewModel;
    }

    public function listarCategoriasAction()
    {
        $alias = $this->params()->fromRoute('alias');
        $rows = $this->fetchAll('SELECT id, uuid, icono, titulo, subtitulo, deporte, orden
               FROM mod_gestion_categorias_listas
              WHERE deporte = ?
              ORDER BY orden',
            [$alias]);

        return new JsonModel(['categorias' => $rows]);
    }

    public function storeCategoriaAction()
    {
        $body = json_decode($this->getRequest()->getContent(), true) ?? [];

        $errors = [];
        if (empty($body['titulo'])) {
            $errors['titulo'] = ['El título es requerido'];
        }
        if (empty($body['subtitulo'])) {
            $errors['subtitulo'] = ['El subtítulo es requerido'];
        }
        if (empty($body['icono'])) {
            $errors['icono'] = ['El icono es requerido'];
        }
        if (empty($body['deporte'])) {
            $errors['deporte'] = ['El deporte es requerido'];
        }

        if (! empty($errors)) {
            $this->getResponse()->setStatusCode(422);

            return new JsonModel(['errors' => $errors]);
        }

        $maxOrden = (int) ($this->fetchOne(
            'SELECT COALESCE(MAX(orden), 0) AS m FROM mod_gestion_categorias_listas WHERE deporte = ?',
            [$body['deporte']]
        )['m'] ?? 0);

        $uuid = Uuid::uuid4()->toString();
        $this->dbWrite(
            'INSERT INTO mod_gestion_categorias_listas (uuid, icono, titulo, subtitulo, deporte, orden, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [
                $uuid,
                '<i class="'.htmlspecialchars($body['icono']).' text-primary" style="font-size: 2rem;"></i>',
                $body['titulo'],
                $body['subtitulo'],
                $body['deporte'],
                $maxOrden + 1,
            ]
        );

        return new JsonModel([
            'message' => 'Categoría Creada',
            'categoria' => [
                'uuid' => $uuid, 'icono' => $body['icono'],
                'titulo' => $body['titulo'], 'subtitulo' => $body['subtitulo'],
                'deporte' => $body['deporte'], 'orden' => $maxOrden + 1,
            ],
        ]);
    }

    public function updateCategoriaAction()
    {
        $uuid = $this->params()->fromRoute('uuid');
        $body = json_decode($this->getRequest()->getContent(), true) ?? [];

        $errors = [];
        if (empty($body['titulo'])) {
            $errors['titulo'] = ['El título es requerido'];
        }
        if (empty($body['subtitulo'])) {
            $errors['subtitulo'] = ['El subtítulo es requerido'];
        }
        if (empty($body['icono'])) {
            $errors['icono'] = ['El icono es requerido'];
        }

        if (! empty($errors)) {
            $this->getResponse()->setStatusCode(422);

            return new JsonModel(['errors' => $errors]);
        }

        $this->dbQuery(
            'UPDATE mod_gestion_categorias_listas
                SET icono = ?, titulo = ?, subtitulo = ?, updated_at = NOW()
              WHERE uuid = ?',
            [
                '<i class="'.htmlspecialchars($body['icono']).' text-primary" style="font-size: 2rem;"></i>',
                $body['titulo'],
                $body['subtitulo'],
                $uuid,
            ]
        );

        return new JsonModel([
            'message' => 'Categoría Actualizada',
            'categoria' => [
                'uuid' => $uuid, 'icono' => $body['icono'],
                'titulo' => $body['titulo'], 'subtitulo' => $body['subtitulo'],
            ],
        ]);
    }

    public function guardarOrdenCategoriaAction()
    {
        $body = json_decode($this->getRequest()->getContent(), true) ?? [];
        $orden = $body['orden'] ?? [];

        foreach ($orden as $item) {
            if (isset($item['uuid'], $item['posicion'])) {
                $this->dbQuery(
                    'UPDATE mod_gestion_categorias_listas SET orden = ?, updated_at = NOW() WHERE uuid = ?',
                    [(int) $item['posicion'], $item['uuid']]
                );
            }
        }

        return new JsonModel(['message' => 'Orden actualizado']);
    }

    // =========================================================
    // Helpers
    // =========================================================

    private function placeholders(array $values): string
    {
        if (empty($values)) {
            return "''";
        }

        return implode(',', array_fill(0, count($values), '?'));
    }

    /**
     * Helper: ejecuta una query y devuelve la primera fila como array, o [] si vacía.
     */
    private function fetchOne(string $sql, array $params = []): array
    {
        $rows = $this->dbQuery($sql, $params);
        $row = $rows[0] ?? [];

        return is_array($row) ? $row : [];
    }

    /**
     * Helper: ejecuta una query y devuelve todas las filas como array de arrays.
     */
    private function fetchAll(string $sql, array $params = []): array
    {
        return $this->dbQuery($sql, $params);
    }

    /**
     * Helper: ejecuta INSERT/UPDATE/DELETE. Devuelve last_insert_id o true/false.
     */
    private function dbWrite(string $sql, array $params = []): int|false
    {
        try {
            $pdo = $this->db->getDriver()->getConnection()->getResource();
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $lastId = (int) $pdo->lastInsertId();

            return $lastId > 0 ? $lastId : 1;
        } catch (\Throwable $e) {
            error_log('dbWrite ERROR: '.$e->getMessage().' SQL: '.$sql);

            return false;
        }
    }

    private function getPrefixes(): array
    {
        $routeMatch = $this->getEvent()->getRouteMatch();
        $routeName = $routeMatch ? $routeMatch->getMatchedRouteName() : '';
        $action = $routeMatch ? $routeMatch->getParam('action') : '';

        if (strpos($routeName, 'admin.dios.ceo') !== false || $action === 'diosCeo') {
            return ['accessCL' => 'ceo', 'baseCL' => 'admin.dios.ceo', 'tituloCL' => 'Moderación de perfil CEO', 'TITtituloCL' => 'DIOS'];
        }
        if (strpos($routeName, 'admin.dios.dios') !== false || $action === 'diosDios') {
            return ['accessCL' => 'dios', 'baseCL' => 'admin.dios.dios', 'tituloCL' => 'Moderación de perfil DIOS', 'TITtituloCL' => 'DIOS'];
        }
        if (strpos($routeName, 'admin.ceo.admins') !== false || $action === 'ceoAdmins') {
            return ['accessCL' => 'admin', 'baseCL' => 'admin.ceo.admins', 'tituloCL' => 'Moderación de perfil Administrador', 'TITtituloCL' => 'CEO'];
        }
        if (strpos($routeName, 'admin.moderadores') !== false || $action === 'moderadores') {
            return ['accessCL' => 'moderador', 'baseCL' => 'admin.moderadores', 'tituloCL' => 'Moderación de perfil Moderadores', 'TITtituloCL' => 'Administrador'];
        }

        return ['accessCL' => '', 'baseCL' => '', 'tituloCL' => '', 'TITtituloCL' => ''];
    }

    // =========================================================
    // Acciones de gestión de roles (Dios/CEO/Admin)
    // =========================================================

    public function diosAsignarRolAction()
    {
        $prefixes = $this->getPrefixes();
        $userId = (int) $this->params()->fromPost('user_id');

        if ($userId && $prefixes['accessCL']) {
            $rol = $this->fetchOne('SELECT id FROM roles WHERE name = ?', [$prefixes['accessCL']]);
            if ($rol) {
                $exists = $this->fetchOne(
                    'SELECT 1 FROM model_has_roles WHERE role_id = ? AND model_id = ? AND model_type = ?',
                    [$rol['id'], $userId, 'App\\Models\\User']
                );
                if (! $exists) {
                    $this->dbQuery(
                        'INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, ?, ?)',
                        [$rol['id'], 'App\\Models\\User', $userId]
                    );
                }
            }
        }

        return $this->redirect()->toRoute($prefixes['baseCL']);
    }

    public function diosDestroyAction()
    {
        $prefixes = $this->getPrefixes();
        $userId = (int) $this->params()->fromRoute('user');

        if ($userId && $prefixes['accessCL']) {
            $this->dbQuery(
                'DELETE mhr FROM model_has_roles mhr
                 INNER JOIN roles r ON r.id = mhr.role_id
                 WHERE mhr.model_id = ? AND mhr.model_type = ? AND r.name = ?',
                [$userId, 'App\\Models\\User', $prefixes['accessCL']]
            );
        }

        return $this->redirect()->toRoute($prefixes['baseCL']);
    }

    public function diosWhatsappDestroyAction()
    {
        $prefixes = $this->getPrefixes();
        $whatsappId = (int) $this->params()->fromRoute('id');
        $userId = (int) $this->params()->fromPost('user_id');

        if ($whatsappId && $userId) {
            $this->dbQuery(
                'DELETE FROM user_whatsapp WHERE user_id = ? AND whatsapp_id = ?',
                [$userId, $whatsappId]
            );

            // Si quedan otros, marcar el más reciente como defecto.
            // dbWrite() es para INSERT/UPDATE/DELETE (devuelve el last_insert_id
            // o 1); usado aquí con un SELECT devolvía siempre el entero 1, así
            // que $restantes['whatsapp_id'] jamás existía y este número nunca
            // quedaba marcado como el nuevo WhatsApp por defecto. Debe usarse
            // dbQuery(), que sí devuelve las filas.
            $restantesRows = $this->dbQuery(
                'SELECT uw.whatsapp_id, uw.created_at FROM user_whatsapp uw
                 WHERE uw.user_id = ?
                 ORDER BY uw.created_at DESC LIMIT 1',
                [$userId]
            );
            $restantes = $restantesRows[0] ?? null;

            $this->dbWrite('UPDATE user_whatsapp SET defecto = 0 WHERE user_id = ?', [$userId]);
            if ($restantes) {
                $this->dbWrite(
                    'UPDATE user_whatsapp SET defecto = 1 WHERE user_id = ? AND whatsapp_id = ?',
                    [$userId, $restantes['whatsapp_id']]
                );
            }
        }

        return $this->redirect()->toRoute($prefixes['baseCL']);
    }

    public function diosUpdateAction()
    {
        $prefixes = $this->getPrefixes();
        $userId = (int) $this->params()->fromRoute('user');

        if (! $userId) {
            return $this->redirect()->toRoute($prefixes['baseCL']);
        }

        $body = $this->getRequest()->getPost()->toArray();

        // Actualizar datos principales
        $this->dbQuery(
            'UPDATE users SET
                name = COALESCE(?, name),
                email = COALESCE(?, email),
                pais_uuid = COALESCE(?, pais_uuid),
                updated_at = NOW()
              WHERE id = ?',
            [$body['name'] ?? null, $body['email'] ?? null, $body['pais_uuid'] ?? null, $userId]
        );

        // Detalle: upsert
        $nacimiento = isset($body['nacimiento']) && trim((string) $body['nacimiento']) !== '' ? trim((string) $body['nacimiento']) : null;
        $genero = isset($body['genero']) && in_array($body['genero'], ['hombre', 'mujer'], true) ? $body['genero'] : null;
        $detalleExists = $this->fetchOne('SELECT id FROM users_detalle WHERE user_id = ?', [$userId]);
        if (! empty($detalleExists)) {
            $this->dbWrite(
                'UPDATE users_detalle SET documento = ?, nacimiento = ?, genero = ?, updated_at = NOW() WHERE user_id = ?',
                [$body['documento'] ?? '', $nacimiento, $genero, $userId]
            );
        } else {
            $this->dbWrite(
                "INSERT INTO users_detalle (uuid, user_id, documento, nacimiento, genero, idioma, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, 'es-CL', NOW(), NOW())",
                [
                    Uuid::uuid4()->toString(),
                    $userId,
                    $body['documento'] ?? '',
                    $nacimiento,
                    $genero,
                ]
            );
        }

        // WhatsApp
        $numeroRaw = $body['nuevo_whatsapp'] ?? '';
        $numeroLimpio = preg_replace('/\D+/', '', $numeroRaw);

        if ($numeroLimpio !== '') {
            $wa = $this->fetchOne('SELECT id FROM whatsapp WHERE numero = ?', [$numeroLimpio]);
            if (! $wa) {
                $waUuid = Uuid::uuid4()->toString();
                $this->dbQuery(
                    'INSERT INTO whatsapp (uuid, numero, defecto, created_at, updated_at) VALUES (?, ?, 0, NOW(), NOW())',
                    [$waUuid, $numeroLimpio]
                );
                $wa = $this->fetchOne('SELECT id FROM whatsapp WHERE numero = ?', [$numeroLimpio]);
            }

            $exists = $this->fetchOne(
                'SELECT 1 FROM user_whatsapp WHERE user_id = ? AND whatsapp_id = ?',
                [$userId, $wa['id']]
            );
            if (! $exists) {
                $this->dbWrite(
                    'INSERT INTO user_whatsapp (user_id, whatsapp_id, defecto, created_at, updated_at) VALUES (?, ?, 0, NOW(), NOW())',
                    [$userId, $wa['id']]
                );
            }

            if (! empty($body['nuevo_defecto'])) {
                $this->dbWrite(
                    'UPDATE user_whatsapp SET defecto = (CASE WHEN whatsapp_id = ? THEN 1 ELSE 0 END) WHERE user_id = ?',
                    [$wa['id'], $userId]
                );
            }
        } elseif (! empty($body['whatsapp_defecto'])) {
            $this->dbWrite(
                'UPDATE user_whatsapp SET defecto = (CASE WHEN whatsapp_id = ? THEN 1 ELSE 0 END) WHERE user_id = ?',
                [(int) $body['whatsapp_defecto'], $userId]
            );
        }

        return $this->redirect()->toRoute($prefixes['baseCL']);
    }

    public function diosBuscarUsuarioAction()
    {
        $prefixes = $this->getPrefixes();
        $accessCL = $prefixes['accessCL'];
        $term = (string) $this->getRequest()->getQuery('q', '');
        $page = max(1, (int) $this->getRequest()->getQuery('page', 1));
        $perPage = 20;

        $rows = $this->fetchAll(
            'SELECT u.id, u.name, u.email
               FROM users u
              WHERE u.id NOT IN (
                  SELECT mhr.model_id FROM model_has_roles mhr
                  INNER JOIN roles r ON r.id = mhr.role_id
                  WHERE mhr.model_type = ? AND r.name = ?
              )
                AND (LOWER(u.name) LIKE ? OR LOWER(u.email) LIKE ?)
              ORDER BY u.name
              LIMIT ? OFFSET ?',
            ['App\\Models\\User', $accessCL, '%'.strtolower($term).'%', '%'.strtolower($term).'%', $perPage, ($page - 1) * $perPage]
        );

        $countRow = $this->fetchOne(
            'SELECT COUNT(*) AS c
               FROM users u
              WHERE u.id NOT IN (
                  SELECT mhr.model_id FROM model_has_roles mhr
                  INNER JOIN roles r ON r.id = mhr.role_id
                  WHERE mhr.model_type = ? AND r.name = ?
              )
                AND (LOWER(u.name) LIKE ? OR LOWER(u.email) LIKE ?)',
            ['App\\Models\\User', $accessCL, '%'.strtolower($term).'%', '%'.strtolower($term).'%']
        );
        $countTotal = (int) ($countRow['c'] ?? 0);

        $results = array_map(
            fn ($u) => ['id' => (int) $u['id'], 'text' => $u['name'].' ('.$u['email'].')'],
            $rows
        );

        return new JsonModel([
            'results' => $results,
            'pagination' => ['more' => ($page * $perPage) < $countTotal],
        ]);
    }

    public function wapiBotAction()
    {
        $config = $this->getEvent()->getApplication()->getServiceManager()->get('config');
        $wapiUrl = $config['whatsapp']['wapi']['api_url'] ?? 'http://localhost:3001';

        $status = 'unknown';
        $qr = null;
        $error = null;

        try {
            $client = new Client($wapiUrl.'/api/status');
            $client->setOptions(['timeout' => 5]);
            $response = $client->send();

            if ($response->isSuccess()) {
                $data = json_decode($response->getBody(), true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $status = $data['status'] ?? 'unknown';
                    $qr = $data['qr'] ?? null;
                } else {
                    $error = 'Respuesta malformada del WAPI (No JSON)';
                }
            } else {
                $error = 'Error del servidor WAPI: '.$response->getStatusCode().' - Puede que el contenedor esté reiniciándose.';
            }
        } catch (\Exception $e) {
            $error = 'Error conectando internamente al WAPI: '.$e->getMessage();
        }

        $viewModel = new ViewModel([
            'tituloCL' => 'Gestión Bot WhatsApp',
            'TITtituloCL' => 'CEO',
            'baseCL' => 'admin.ceo.wapi',
            'status' => $status,
            'qr' => $qr,
            'error' => $error,
            'config' => $config,
        ]);
        $viewModel->setTemplate('admin/index/wapi-bot');

        return $viewModel;
    }

    /**
     * Helper: ejecuta query y devuelve todas las filas como array.
     * Tolerante a errores (devuelve [] en caso de fallo).
     */
    private function dbQuery(string $sql, array $params = []): array
    {
        try {
            $pdo = $this->db->getDriver()->getConnection()->getResource();
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            if ($stmt->columnCount() === 0) {
                return [];
            }

            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('Admin::dbQuery ERROR: '.$e->getMessage().' SQL: '.$sql);

            return [];
        }
    }

    private function dbCurrent(string $sql, array $params = []): ?array
    {
        $rows = $this->dbQuery($sql, $params);

        return $rows[0] ?? null;
    }

    private function dbExecute(string $sql, array $params = []): bool
    {
        try {
            $pdo = $this->db->getDriver()->getConnection()->getResource();
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            return true;
        } catch (\Throwable $e) {
            error_log('Admin::dbExecute ERROR: '.$e->getMessage().' SQL: '.$sql);

            return false;
        }
    }
}
