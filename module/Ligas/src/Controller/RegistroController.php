<?php

declare(strict_types=1);

namespace Ligas\Controller;

use Laminas\Db\Adapter\Adapter;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;
use Ligas\Service\InscripcionService;
use Ligas\Service\MailerService;
use Ramsey\Uuid\Uuid;

/**
 * RegistroController
 *
 * Sirve el formulario público de inscripción en línea (/registro/{token}) y
 * procesa el registro de parejas o jugadores individuales directamente en la
 * base de datos de Mavoo Gestión (sin necesidad de iniciar sesión ni buckets externos).
 */
class RegistroController extends AbstractActionController
{
    private Adapter $db;

    private MailerService $mailer;

    private ?\PDO $pdoSingleton = null;

    public function __construct(Adapter $db, array $config = [], ?MailerService $mailer = null)
    {
        $this->db = $db;
        if (empty($config)) {
            $globalFile = dirname(__DIR__, 4) . '/config/autoload/global.php';
            if (is_file($globalFile)) {
                $loaded = require $globalFile;
                if (is_array($loaded)) {
                    $config = $loaded;
                }
            }
        }
        $this->mailer = $mailer ?? new MailerService($config);
    }

    public function indexAction(): ViewModel
    {
        $token = trim((string) $this->params()->fromRoute('token', ''));

        return $this->renderFormulario($token);
    }

    /**
     * Sirve de forma pública el flyer almacenado en `mod_gestion_afiches` por UUID.
     */
    public function aficheAction()
    {
        $uuid = trim((string) $this->params()->fromRoute('uuid', ''));
        $response = $this->getResponse();
        if ($uuid === '') {
            $response->setStatusCode(404);
            $response->getHeaders()->addHeaderLine('Content-Type', 'text/plain; charset=utf-8');
            $response->setContent('Afiche no encontrado');

            return $response;
        }

        $pdo = $this->getPdo();
        InscripcionService::ensureAfichesSchema($pdo);
        $stmt = $pdo->prepare('SELECT mime_type, filename, size_bytes, data FROM mod_gestion_afiches WHERE uuid = ? LIMIT 1');
        $stmt->execute([$uuid]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (! $row || empty($row['data'])) {
            $response->setStatusCode(404);
            $response->getHeaders()->addHeaderLine('Content-Type', 'text/plain; charset=utf-8');
            $response->setContent('Afiche no encontrado');

            return $response;
        }

        $mime = trim((string) ($row['mime_type'] ?? 'application/octet-stream'));
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
            $mime = 'application/octet-stream';
        }
        $binary = (string) $row['data'];
        $safeFilename = str_replace('"', '', basename((string) ($row['filename'] ?? 'flyer.jpg')));

        $response->setStatusCode(200);
        $headers = $response->getHeaders();
        $headers->addHeaderLine('Content-Type', $mime);
        $headers->addHeaderLine('Content-Length', (string) strlen($binary));
        $headers->addHeaderLine('Content-Disposition', 'inline; filename="' . $safeFilename . '"');
        $headers->addHeaderLine('Cache-Control', 'public, max-age=86400');
        $headers->addHeaderLine('X-Content-Type-Options', 'nosniff');
        $response->setContent($binary);

        return $response;
    }

    public function estadoAction(): JsonModel
    {
        $token = trim((string) $this->params()->fromRoute('token', ''));
        $evento = $this->findEventoByToken($token);
        if (! $evento) {
            $this->getResponse()->setStatusCode(404);

            return new JsonModel(['ok' => false, 'estado' => 'no_encontrado']);
        }

        $ajuste = $this->getUltimoAjuste((int) $evento['id']);
        $ventana = InscripcionService::estadoVentanaInscripcion($ajuste);
        $categorias = $this->getCategoriasActivas((int) $evento['id']);

        $cupos = [];
        foreach ($categorias as $cat) {
            $limite = (int) ($cat['limite'] ?? 0);
            $inscritos = (int) ($cat['inscritos'] ?? 0);
            $cupos[$cat['uuid']] = $limite > 0 ? max(0, $limite - $inscritos) : null;
        }

        return new JsonModel([
            'ok' => true,
            'estado' => $ventana['estado'],
            'inicio' => $ventana['inicio_iso'],
            'cierre' => $ventana['cierre_iso'],
            'mensaje' => $ventana['mensaje'],
            'cupos' => $cupos,
        ]);
    }

    public function inscribirAction()
    {
        $token = trim((string) $this->params()->fromRoute('token', ''));
        if (! $this->getRequest()->isPost()) {
            return $this->redirect()->toRoute('ligas.registro', ['token' => $token]);
        }

        InscripcionService::ensureAjustesPagoSchema($this->getPdo());
        $evento = $this->findEventoByToken($token);
        if (! $evento) {
            return $this->renderFormulario($token, ['El enlace de inscripción no existe o fue deshabilitado.'], [], 404);
        }

        $post = $this->getRequest()->getPost()->toArray();
        $ajuste = $this->getUltimoAjuste((int) $evento['id']);
        $ventana = InscripcionService::estadoVentanaInscripcion($ajuste);
        if ($ventana['estado'] !== 'abierto') {
            return $this->renderFormulario($token, [$ventana['mensaje']], $post, 422);
        }

        $linkPago = InscripcionService::resolverLinkPago($ajuste);
        $pagoObligatorio = InscripcionService::esPagoObligatorio($ajuste);
        $confirmaPago = ($post['confirma_pago'] ?? '') === '1';
        $comprobantePago = mb_substr(trim((string) ($post['comprobante_pago'] ?? '')), 0, 120, 'UTF-8');

        $modalidadEvento = strtolower(trim((string) ($ajuste['modalidad'] ?? 'dobles')));
        $esSingles = in_array($modalidadEvento, ['singles', 'individual'], true);
        $numJugadores = $esSingles ? 1 : 2;

        $categoriaUuid = trim((string) ($post['categoria'] ?? ''));
        if ($categoriaUuid === '') {
            return $this->renderFormulario($token, ['Debes seleccionar una categoría para inscribirte.'], $post, 422);
        }

        $paisesMap = $this->getPaisesMap();
        $jugadoresInput = [];
        $errores = [];

        if ($linkPago !== null && $pagoObligatorio && ! $confirmaPago) {
            $errores[] = 'Para inscribirte primero debes realizar el pago en el enlace oficial (' . $linkPago . ') y marcar la casilla de confirmación de pago.';
        }

        for ($idx = 1; $idx <= $numJugadores; $idx++) {
            $nombre = trim((string) ($post['nombre' . $idx] ?? ''));
            $modalidad = strtolower(trim((string) ($post['modalidad' . $idx] ?? '')));
            $paisUuid = trim((string) ($post['pais' . $idx] ?? ''));
            $docRaw = trim((string) ($post['documento' . $idx] ?? ''));
            $correo = strtolower(trim((string) ($post['correo' . $idx] ?? '')));
            $telefonoRaw = trim((string) ($post['telefono' . $idx] ?? ''));
            $telefonoLimpio = preg_replace('/\D+/', '', $telefonoRaw) ?? '';

            if (mb_strlen($nombre, 'UTF-8') < 2) {
                $errores[] = "Jugador {$idx}: ingresa el nombre completo.";
            }
            if (! in_array($modalidad, ['hombre', 'mujer'], true)) {
                $errores[] = "Jugador {$idx}: selecciona modalidad (Varones o Damas).";
            }
            $paisInfo = $paisesMap[$paisUuid] ?? null;
            if (! $paisInfo) {
                $errores[] = "Jugador {$idx}: selecciona un país válido.";
            }
            $docVal = InscripcionService::validarDocumento($paisInfo['sigla'] ?? null, $docRaw);
            if (! $docVal['valido']) {
                $errores[] = "Jugador {$idx}: " . $docVal['error'];
            }
            if (! filter_var($correo, FILTER_VALIDATE_EMAIL)) {
                $errores[] = "Jugador {$idx}: ingresa un correo electrónico válido.";
            }
            if ($telefonoLimpio !== '' && strlen($telefonoLimpio) < 8) {
                $errores[] = "Jugador {$idx}: el teléfono debe tener al menos 8 dígitos.";
            }

            $jugadoresInput[] = [
                'indice' => $idx,
                'nombre' => $nombre,
                'modalidad' => $modalidad,
                'pais_uuid' => $paisUuid,
                'documento' => $docVal['documento'],
                'sin_guion' => $docVal['sin_guion'],
                'correo' => $correo,
                'telefono' => $telefonoLimpio,
                'marcas' => is_array($post['marcas' . $idx] ?? null) ? $post['marcas' . $idx] : [],
            ];
        }

        if ($numJugadores === 2 && empty($errores)) {
            $mismoDoc = $jugadoresInput[0]['pais_uuid'] === $jugadoresInput[1]['pais_uuid']
                && $jugadoresInput[0]['sin_guion'] !== ''
                && $jugadoresInput[0]['sin_guion'] === $jugadoresInput[1]['sin_guion'];
            if ($mismoDoc) {
                $errores[] = 'Los documentos de identidad de ambos jugadores no pueden ser iguales.';
            }
            if ($jugadoresInput[0]['correo'] === $jugadoresInput[1]['correo']) {
                $errores[] = 'Los correos de ambos jugadores deben ser distintos para identificar a cada deportista.';
            }
        }

        // Validar restricciones horarias
        $restrMaxTotal = (int) ($ajuste['restriccion_total'] ?? 0);
        $restrMaxDiaria = (int) ($ajuste['restriccion_diaria'] ?? 0);
        $restrSeleccionadas = array_values(array_unique(array_filter(array_map(
            static fn ($v) => (int) $v,
            (array) ($post['restricciones'] ?? [])
        ), static fn ($v) => $v > 0)));

        if ($restrMaxTotal > 0 && count($restrSeleccionadas) > $restrMaxTotal) {
            $errores[] = "Solo puedes seleccionar hasta {$restrMaxTotal} restricciones horarias en total.";
        }
        $restrValidasEvento = $this->getRestriccionesActivas((int) $evento['id']);
        $restrById = [];
        foreach ($restrValidasEvento as $r) {
            $restrById[(int) $r['id']] = $r;
        }
        $restrIdsFinales = [];
        $porDia = [];
        foreach ($restrSeleccionadas as $rid) {
            if (! isset($restrById[$rid])) {
                continue;
            }
            $restrIdsFinales[] = $rid;
            $dia = substr((string) $restrById[$rid]['hora_inicio'], 0, 10);
            $porDia[$dia] = ($porDia[$dia] ?? 0) + 1;
        }
        if ($restrMaxDiaria > 0) {
            foreach ($porDia as $cntDia) {
                if ($cntDia > $restrMaxDiaria) {
                    $errores[] = "Solo puedes seleccionar hasta {$restrMaxDiaria} restricciones horarias por día.";
                    break;
                }
            }
        }

        // Validar marcas obligatorias
        $marcasEvento = $this->getMarcasFormulario((int) $evento['id']);
        foreach ($marcasEvento as $marcaRow) {
            $mData = $marcaRow['marca_data'];
            $esOblig = ! empty($marcaRow['obligatorio']) || ! empty($mData['obligatorio']);
            if ($esOblig) {
                foreach ($jugadoresInput as $j) {
                    $eleg = $j['marcas'][$marcaRow['uuid']] ?? null;
                    if ($eleg === null || $eleg === '') {
                        $tituloMarca = (string) ($mData['Titulo'] ?? 'Marca');
                        $errores[] = "Jugador {$j['indice']}: debes elegir una opción en \"{$tituloMarca}\".";
                    }
                }
            }
        }

        if (! empty($errores)) {
            return $this->renderFormulario($token, $errores, $post, 422);
        }

        $pdo = $this->getPdo();
        try {
            $pdo->beginTransaction();

            $stmtCat = $pdo->prepare(
                'SELECT c.*, cl.titulo, cl.subtitulo
                   FROM mod_gestion_categorias c
                   LEFT JOIN mod_gestion_categorias_listas cl ON cl.uuid = c.categoria
                  WHERE c.uuid = ? AND c.mod_evento_id = ? AND c.activo = 1
                  LIMIT 1 FOR UPDATE'
            );
            $stmtCat->execute([$categoriaUuid, (int) $evento['id']]);
            $categoria = $stmtCat->fetch(\PDO::FETCH_ASSOC);
            if (! $categoria) {
                $pdo->rollBack();

                return $this->renderFormulario($token, ['La categoría seleccionada no es válida o ya no está activa.'], $post, 422);
            }

            $limite = (int) ($categoria['limite'] ?? 0);
            $inscritosActuales = (int) ($categoria['inscritos'] ?? 0);
            if ($limite > 0 && $inscritosActuales >= $limite) {
                $pdo->rollBack();

                return $this->renderFormulario($token, ['Lo sentimos, la categoría seleccionada ya alcanzó su límite de cupos.'], $post, 422);
            }

            // Resolver o crear jugadores
            $jugadoresResueltos = [];
            foreach ($jugadoresInput as $j) {
                $userRow = $this->resolverOCrearJugador($pdo, $j);
                $jugadoresResueltos[] = [
                    'user' => $userRow,
                    'input' => $j,
                ];
            }

            // Verificar que ningún jugador esté ya inscrito en la categoría
            $stmtYa = $pdo->prepare(
                'SELECT nd.user_uuid, nd.name
                   FROM mod_gestion_nominas_detalles nd
                   INNER JOIN mod_gestion_nominas n ON n.uuid = nd.mod_gestion_nomina_uuid
                  WHERE n.mod_gestion_categoria_uuid = ? AND nd.activo = 1'
            );
            $stmtYa->execute([$categoriaUuid]);
            $uuidsEnCategoria = [];
            while ($rowYa = $stmtYa->fetch(\PDO::FETCH_ASSOC)) {
                $uuidsEnCategoria[$rowYa['user_uuid']] = true;
            }
            foreach ($jugadoresResueltos as $jr) {
                $uUuid = (string) $jr['user']['uuid'];
                if (isset($uuidsEnCategoria[$uUuid])) {
                    $pdo->rollBack();
                    $nombreDup = (string) ($jr['input']['nombre'] ?: $jr['user']['name']);

                    return $this->renderFormulario($token, ["{$nombreDup} ya se encuentra inscrito(a) en esta categoría."], $post, 422);
                }
            }

            // Siguiente orden
            $stmtOrd = $pdo->prepare('SELECT COALESCE(MAX(orden), 0) FROM mod_gestion_nominas WHERE mod_gestion_categoria_uuid = ?');
            $stmtOrd->execute([$categoriaUuid]);
            $nextOrden = ((int) $stmtOrd->fetchColumn()) + 1;

            $nominaUuid = Uuid::uuid4()->toString();
            $restrJson = json_encode($restrIdsFinales);

            $stmtNom = $pdo->prepare(
                'INSERT INTO mod_gestion_nominas
                    (uuid, rankingt_auto, rankingt_manual, orden, mod_gestion_categoria_uuid, restricciones, referencia_utc, created_at, updated_at)
                 VALUES (?, 0, NULL, ?, ?, ?, UTC_TIMESTAMP(), NOW(), NOW())'
            );
            $stmtNom->execute([$nominaUuid, $nextOrden, $categoriaUuid, $restrJson]);

            // Preparar marcas activas del evento
            $marcasActivas = $this->getMarcasActivasParaDetalle((int) $evento['id'], (string) ($evento['marcas_activas'] ?? ''));
            $hasFepachi = $this->tableExists('jugador_membresias_fepachi');

            $rankingTotal = 0;
            $nombresRegistrados = [];
            $uuidsRegistrados = [];

            foreach ($jugadoresResueltos as $jr) {
                $u = $jr['user'];
                $in = $jr['input'];

                $pts = 0;
                if ($hasFepachi) {
                    $stmtPts = $pdo->prepare('SELECT COALESCE(SUM(puntos), 0) FROM jugador_membresias_fepachi WHERE user_id = ?');
                    $stmtPts->execute([(int) $u['id']]);
                    $pts = (int) $stmtPts->fetchColumn();
                }
                $rankingTotal += $pts;

                $marcasJugador = $marcasActivas;
                foreach ($in['marcas'] as $mUuid => $indiceSel) {
                    if ($indiceSel === '' || $indiceSel === null) {
                        continue;
                    }
                    foreach ($marcasJugador as &$mj) {
                        if ($mj['uuid'] === (string) $mUuid) {
                            $mj['elegido'] = (int) $indiceSel;
                        }
                    }
                    unset($mj);
                }

                $stmtDet = $pdo->prepare(
                    'INSERT INTO mod_gestion_nominas_detalles
                        (uuid, name, ranking, pais_uuid, documento, numero, email, restricciones, marcas, activo, mod_gestion_nomina_uuid, user_uuid, referencia_utc, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, UTC_TIMESTAMP(), NOW(), NOW())'
                );
                $stmtDet->execute([
                    Uuid::uuid4()->toString(),
                    $in['nombre'],
                    $pts,
                    $in['pais_uuid'] ?: null,
                    $in['documento'] ?: null,
                    $in['telefono'] !== '' ? $in['telefono'] : ($u['numero'] ?? null),
                    $in['correo'],
                    $restrJson,
                    json_encode($marcasJugador, JSON_UNESCAPED_UNICODE),
                    $nominaUuid,
                    (string) $u['uuid'],
                ]);

                $nombresRegistrados[] = $in['nombre'];
                $uuidsRegistrados[] = (string) $u['uuid'];
            }

            $pdo->prepare('UPDATE mod_gestion_nominas SET rankingt_auto = ?, updated_at = NOW() WHERE uuid = ?')
                ->execute([$rankingTotal, $nominaUuid]);
            $pdo->prepare('UPDATE mod_gestion_categorias SET inscritos = inscritos + 1, updated_at = NOW() WHERE uuid = ?')
                ->execute([$categoriaUuid]);

            $pdo->prepare(
                "INSERT INTO mod_logs (uuid, id_evento, accion, detalle, privado, ip, seccion, user_id, user_agent, created_at, updated_at)
                 VALUES (?, ?, 'registro_registrar', ?, ?, ?, 'seccion_nominas', NULL, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            )->execute([
                Uuid::uuid4()->toString(),
                (int) $evento['id'],
                json_encode([
                    'nombres' => $nombresRegistrados,
                    'origen' => 'formulario_publico',
                    'pago_confirmado' => $linkPago !== null ? $confirmaPago : null,
                    'comprobante_pago' => $comprobantePago !== '' ? $comprobantePago : null,
                    'link_pago' => $linkPago,
                ], JSON_UNESCAPED_UNICODE),
                json_encode(['usuarios_uuids' => $uuidsRegistrados, 'categoria_uuid' => $categoriaUuid, 'nomina_uuid' => $nominaUuid]),
                $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0',
                substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'Web'), 0, 250),
            ]);

            $pdo->commit();

            $categoriaNombre = trim(((string) ($categoria['titulo'] ?? '')) . ' ' . ((string) ($categoria['subtitulo'] ?? ''))) ?: 'Categoría';
            $totalInscritosPost = $inscritosActuales + 1;
            $cuposDisponiblesPost = $limite > 0 ? max(0, $limite - $totalInscritosPost) : 'Sin Límite';

            $nominaRowsMail = $this->dbQuery(
                'SELECT n.id AS nomina_id, n.orden, nd.name, nd.documento
                   FROM mod_gestion_nominas n
                   INNER JOIN mod_gestion_nominas_detalles nd ON nd.mod_gestion_nomina_uuid = n.uuid AND nd.activo = 1
                  WHERE n.mod_gestion_categoria_uuid = ?
                  ORDER BY n.orden ASC, nd.id ASC',
                [$categoriaUuid]
            );
            $nominaAgrupada = [];
            foreach ($nominaRowsMail as $nr) {
                $nid = (int) $nr['nomina_id'];
                if (! isset($nominaAgrupada[$nid])) {
                    $nominaAgrupada[$nid] = ['orden' => (int) $nr['orden'], 'detalles' => []];
                }
                $nominaAgrupada[$nid]['detalles'][] = ['name' => $nr['name'], 'documento' => $nr['documento']];
            }

            $aficheRawMail = trim((string) ($ajuste['afiche_promocional'] ?? ''));
            $aficheUrlMail = '';
            if ($aficheRawMail !== '') {
                $aficheUrlMail = preg_match('#^https?://#i', $aficheRawMail)
                    ? $aficheRawMail
                    : InscripcionService::buildPublicUrl($aficheRawMail);
                if (! preg_match('#^https?://#i', $aficheUrlMail)) {
                    $baseEnv = rtrim((string) getenv('APP_BASE_URL'), '/');
                    if ($baseEnv !== '') {
                        $aficheUrlMail = $baseEnv . '/' . ltrim($aficheUrlMail, '/');
                    }
                }
            }

            $mailRes = $this->mailer->enviarConfirmacionesInscripcion([
                'evento_titulo' => trim((string) ($ajuste['nombre_evento'] ?? ($evento['titulo'] ?? 'Torneo Mavoo'))),
                'categoria_nombre' => $categoriaNombre,
                'orden' => $nextOrden,
                'total_inscritos' => $totalInscritosPost,
                'cupos_disponibles' => $cuposDisponiblesPost,
                'jugadores' => $jugadoresInput,
                'correo_admin' => (string) ($ajuste['correo_notificaciones'] ?? ''),
                'valor_inscripcion' => $ajuste['valor_inscripcion'] ?? null,
                'link_pago' => $linkPago ?? '',
                'pago_confirmado' => $confirmaPago,
                'comprobante_pago' => $comprobantePago,
                'afiche_url' => $aficheUrlMail,
                'descripcion_evento' => (string) ($ajuste['descripcion_evento'] ?? ''),
                'nomina_actual' => array_values($nominaAgrupada),
            ]);

            $viewModel = new ViewModel([
                'evento' => $evento,
                'ajuste' => $ajuste,
                'categoriaNombre' => $categoriaNombre,
                'jugadores' => $jugadoresInput,
                'orden' => $nextOrden,
                'token' => $token,
                'linkPago' => $linkPago,
                'comprobantePago' => $comprobantePago,
                'emailsEnviados' => $mailRes['enviados'],
            ]);
            $viewModel->setTerminal(true);
            $viewModel->setTemplate('ligas/registro/exito');

            return $viewModel;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[RegistroController::inscribirAction] ' . $e->getMessage());

            return $this->renderFormulario(
                $token,
                ['Ocurrió un inconveniente al guardar la inscripción. Intenta nuevamente en unos segundos.'],
                $post,
                500
            );
        }
    }

    private function renderFormulario(string $token, array $errores = [], array $old = [], int $statusCode = 200): ViewModel
    {
        InscripcionService::ensureAjustesPagoSchema($this->getPdo());
        $evento = $token !== '' ? $this->findEventoByToken($token) : null;
        if (! $evento) {
            $this->getResponse()->setStatusCode(404);
            $vm = new ViewModel([
                'evento' => null,
                'token' => $token,
                'errores' => $errores,
            ]);
            $vm->setTerminal(true);
            $vm->setTemplate('ligas/registro/index');

            return $vm;
        }

        if ($statusCode !== 200) {
            $this->getResponse()->setStatusCode($statusCode);
        }

        $ajuste = $this->getUltimoAjuste((int) $evento['id']);
        $ventana = InscripcionService::estadoVentanaInscripcion($ajuste);
        $categorias = $this->getCategoriasActivas((int) $evento['id']);
        $restricciones = $this->getRestriccionesActivas((int) $evento['id']);
        $marcas = $this->getMarcasFormulario((int) $evento['id']);
        $paises = $this->dbQuery('SELECT uuid, pais, sigla FROM paises ORDER BY pais ASC');

        $vm = new ViewModel([
            'token' => $token,
            'evento' => $evento,
            'ajuste' => $ajuste,
            'ventana' => $ventana,
            'categorias' => $categorias,
            'restricciones' => $restricciones,
            'marcas' => $marcas,
            'paises' => $paises,
            'errores' => $errores,
            'old' => $old,
        ]);
        $vm->setTerminal(true);
        $vm->setTemplate('ligas/registro/index');

        return $vm;
    }

    private function resolverOCrearJugador(\PDO $pdo, array $j): array
    {
        // 1. Buscar primero por documento normalizado (con o sin guión/DV)
        $stmtDoc = $pdo->prepare(
            "SELECT u.id, u.uuid, u.name, u.email, u.pais_uuid
               FROM users u
               INNER JOIN users_detalle ud ON ud.user_id = u.id
              WHERE REPLACE(REPLACE(UPPER(COALESCE(ud.documento, '')), '.', ''), '-', '') IN (?, ?)
              LIMIT 1"
        );
        $docCompacto = str_replace('-', '', $j['documento']);
        $stmtDoc->execute([$docCompacto, $j['sin_guion']]);
        $userRow = $stmtDoc->fetch(\PDO::FETCH_ASSOC);

        // 2. Fallback por correo electrónico exacto
        if (! $userRow) {
            $stmtMail = $pdo->prepare('SELECT id, uuid, name, email, pais_uuid FROM users WHERE LOWER(email) = ? LIMIT 1');
            $stmtMail->execute([$j['correo']]);
            $userRow = $stmtMail->fetch(\PDO::FETCH_ASSOC);
        }

        if ($userRow) {
            $userId = (int) $userRow['id'];
            $detStmt = $pdo->prepare('SELECT id, documento FROM users_detalle WHERE user_id = ? LIMIT 1');
            $detStmt->execute([$userId]);
            $detRow = $detStmt->fetch(\PDO::FETCH_ASSOC);
            if (! $detRow) {
                $pdo->prepare(
                    "INSERT INTO users_detalle (uuid, user_id, genero, idioma, documento, created_at, updated_at)
                     VALUES (?, ?, ?, 'es-CL', ?, NOW(), NOW())"
                )->execute([Uuid::uuid4()->toString(), $userId, $j['modalidad'], $j['documento']]);
            } elseif (trim((string) ($detRow['documento'] ?? '')) === '' && $j['documento'] !== '') {
                $pdo->prepare('UPDATE users_detalle SET documento = ?, updated_at = NOW() WHERE id = ?')
                    ->execute([$j['documento'], (int) $detRow['id']]);
            }

            if ($j['telefono'] !== '') {
                $this->upsertWhatsapp($pdo, $userId, $j['telefono']);
            }
            $userRow['numero'] = $j['telefono'] ?: $this->getWhatsappNumero($pdo, $userId);

            return $userRow;
        }

        // Crear usuario nuevo con rol jugador
        $emailFinal = $j['correo'];
        $suffix = 1;
        while (true) {
            $chk = $pdo->prepare('SELECT 1 FROM users WHERE email = ? LIMIT 1');
            $chk->execute([$emailFinal]);
            if (! $chk->fetchColumn()) {
                break;
            }
            $emailFinal = $j['correo'] . '#' . $suffix;
            $suffix++;
        }

        $userUuid = Uuid::uuid4()->toString();
        $passHash = password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT);
        $pdo->prepare(
            'INSERT INTO users (uuid, pais_uuid, name, email, email_verified_at, password, created_at, updated_at)
             VALUES (?, ?, ?, ?, NOW(), ?, NOW(), NOW())'
        )->execute([$userUuid, $j['pais_uuid'] ?: null, $j['nombre'], $emailFinal, $passHash]);
        $userId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            "INSERT INTO users_detalle (uuid, user_id, genero, idioma, documento, created_at, updated_at)
             VALUES (?, ?, ?, 'es-CL', ?, NOW(), NOW())"
        )->execute([Uuid::uuid4()->toString(), $userId, $j['modalidad'], $j['documento']]);

        $roleStmt = $pdo->query("SELECT id FROM roles WHERE name = 'jugador' LIMIT 1");
        $roleId = $roleStmt ? $roleStmt->fetchColumn() : false;
        if ($roleId) {
            $pdo->prepare(
                "INSERT IGNORE INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)"
            )->execute([(int) $roleId, $userId]);
        }

        if ($j['telefono'] !== '') {
            $this->upsertWhatsapp($pdo, $userId, $j['telefono']);
        }

        return [
            'id' => $userId,
            'uuid' => $userUuid,
            'name' => $j['nombre'],
            'email' => $emailFinal,
            'pais_uuid' => $j['pais_uuid'],
            'numero' => $j['telefono'] ?: null,
        ];
    }

    private function upsertWhatsapp(\PDO $pdo, int $userId, string $numero): void
    {
        $stmt = $pdo->prepare('SELECT id FROM whatsapp WHERE numero = ? LIMIT 1');
        $stmt->execute([$numero]);
        $waId = $stmt->fetchColumn();
        if (! $waId) {
            $pdo->prepare('INSERT INTO whatsapp (uuid, numero, defecto, created_at, updated_at) VALUES (?, ?, 0, NOW(), NOW())')
                ->execute([Uuid::uuid4()->toString(), $numero]);
            $waId = $pdo->lastInsertId();
        }
        if ($waId) {
            $chk = $pdo->prepare('SELECT 1 FROM user_whatsapp WHERE user_id = ? AND whatsapp_id = ? LIMIT 1');
            $chk->execute([$userId, (int) $waId]);
            if (! $chk->fetchColumn()) {
                $pdo->prepare('INSERT INTO user_whatsapp (user_id, whatsapp_id, defecto, created_at, updated_at) VALUES (?, ?, 1, NOW(), NOW())')
                    ->execute([$userId, (int) $waId]);
            }
        }
    }

    private function getWhatsappNumero(\PDO $pdo, int $userId): ?string
    {
        $stmt = $pdo->prepare(
            'SELECT w.numero
               FROM user_whatsapp uw
               INNER JOIN whatsapp w ON w.id = uw.whatsapp_id
              WHERE uw.user_id = ?
              ORDER BY uw.defecto DESC, uw.id DESC
              LIMIT 1'
        );
        $stmt->execute([$userId]);
        $num = $stmt->fetchColumn();

        return is_string($num) && $num !== '' ? $num : null;
    }

    private function findEventoByToken(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        $rows = $this->dbQuery('SELECT * FROM mod_eventos WHERE inscripcion = ? LIMIT 1', [$token]);

        return $rows[0] ?? null;
    }

    private function getUltimoAjuste(int $eventoId): ?array
    {
        $rows = $this->dbQuery(
            'SELECT * FROM mod_gestion_ajustes WHERE evento_id = ? ORDER BY id DESC, created_at DESC LIMIT 1',
            [$eventoId]
        );

        return $rows[0] ?? null;
    }

    private function getCategoriasActivas(int $eventoId): array
    {
        return $this->dbQuery(
            'SELECT c.*, cl.titulo, cl.subtitulo, cl.orden AS lista_orden
               FROM mod_gestion_categorias c
               LEFT JOIN mod_gestion_categorias_listas cl ON cl.uuid = c.categoria
              WHERE c.mod_evento_id = ? AND c.activo = 1
              ORDER BY COALESCE(cl.orden, 999) ASC, c.id ASC',
            [$eventoId]
        );
    }

    private function getRestriccionesActivas(int $eventoId): array
    {
        return $this->dbQuery(
            'SELECT r.id, r.uuid, r.hora_inicio
               FROM mod_gestion_sedes_restricciones r
               INNER JOIN mod_gestion_sedes s ON s.id = r.mod_gestion_sede_id AND s.activo = 1
              WHERE s.mod_evento_id = ? AND r.activo = 1
              ORDER BY r.hora_inicio ASC',
            [$eventoId]
        );
    }

    private function getMarcasFormulario(int $eventoId): array
    {
        $rows = $this->dbQuery(
            'SELECT * FROM mod_gestion_marcas WHERE evento_id = ? AND activo = 1 AND formulario = 1 ORDER BY id ASC',
            [$eventoId]
        );
        foreach ($rows as &$r) {
            $decoded = is_string($r['marca'] ?? null) ? json_decode($r['marca'], true) : ($r['marca'] ?? []);
            $r['marca_data'] = is_array($decoded) ? $decoded : [];
        }
        unset($r);

        return $rows;
    }

    private function getMarcasActivasParaDetalle(int $eventoId, string $marcasActivasRaw): array
    {
        $activasUuids = json_decode($marcasActivasRaw, true);
        if (! is_array($activasUuids)) {
            $activasUuids = [];
        }
        $rows = $this->dbQuery('SELECT * FROM mod_gestion_marcas WHERE evento_id = ? AND activo = 1 ORDER BY id ASC', [$eventoId]);
        $out = [];
        foreach ($rows as $r) {
            if (! empty($activasUuids) && ! in_array($r['uuid'], $activasUuids, true)) {
                continue;
            }
            $mData = is_string($r['marca'] ?? null) ? json_decode($r['marca'], true) : ($r['marca'] ?? []);
            if (! is_array($mData)) {
                continue;
            }
            $out[] = [
                'uuid' => $r['uuid'],
                'opciones' => $mData['opciones'] ?? [],
                'estilo' => $mData['estilo'] ?? [],
                'elegido' => $mData['elegido'] ?? null,
                'Titulo' => $mData['Titulo'] ?? 'Marca',
                'obligatorio' => (bool) ($r['obligatorio'] ?? ($mData['obligatorio'] ?? false)),
            ];
        }

        return $out;
    }

    private function getPaisesMap(): array
    {
        $rows = $this->dbQuery('SELECT uuid, pais, sigla FROM paises');
        $map = [];
        foreach ($rows as $r) {
            $map[$r['uuid']] = $r;
        }

        return $map;
    }

    private function tableExists(string $t): bool
    {
        try {
            $stmt = $this->getPdo()->prepare('SHOW TABLES LIKE ?');
            $stmt->execute([$t]);

            return (bool) $stmt->fetch(\PDO::FETCH_NUM);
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
            error_log('[RegistroController::dbQuery] ' . $e->getMessage());

            return [];
        }
    }
}
