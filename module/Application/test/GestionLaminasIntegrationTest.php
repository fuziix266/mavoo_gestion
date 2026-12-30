<?php

declare(strict_types=1);

namespace ApplicationTest;

use Admin\Controller\IndexController as AdminController;
use Auth\Service\AuthService;
use Dashboard\Controller\DashboardController;
use Jugador\Controller\IndexController as JugadorController;
use Jugador\Service\AuthService as JugadorAuthService;
use Laminas\Db\Adapter\Adapter;
use Laminas\Http\Request;
use Laminas\Http\Response;
use Laminas\Mvc\MvcEvent;
use Laminas\Router\Http\TreeRouteStack;
use Laminas\Router\RouteMatch;
use Laminas\Session\Container;
use Laminas\Stdlib\Parameters;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;
use Ligas\Controller\AjustesController;
use Ligas\Controller\CategoriasController;
use Ligas\Controller\FixtureController;
use Ligas\Controller\LogsController;
use Ligas\Controller\NominasController;
use Ligas\Controller\NotificacionesController;
use Ligas\Controller\RankingController;
use Ligas\Controller\RegistroController;
use Ligas\Controller\SedesController;
use PHPUnit\Framework\TestCase;
use Reservas\Controller\IndexController as ReservasController;
use Reservas\Service\AuthService as ReservasAuthService;
use Whatsapp\Controller\MetaWebhookController;
use Whatsapp\Model\ApiWhatsappTable;

class GestionLaminasIntegrationTest extends TestCase
{
    private static Adapter $db;
    private static \PDO $pdo;
    private static array $cleanupEventIds = [];
    private static array $cleanupSedeListaUuids = [];
    private static array $cleanupRankingUuids = [];
    private static array $cleanupUserIds = [];

    public static function setUpBeforeClass(): void
    {
        $cfg = require __DIR__ . '/../../../config/autoload/database.global.php';
        self::$db = new Adapter($cfg['db']);
        self::$pdo = self::$db->getDriver()->getConnection()->getResource();
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$cleanupEventIds as $eid) {
            self::$pdo->prepare('DELETE FROM mod_rankings WHERE evento_id = ?')->execute([$eid]);
            self::$pdo->prepare('DELETE FROM mod_ranking_evento_asociado WHERE evento_id = ?')->execute([$eid]);
            self::$pdo->prepare('DELETE FROM mod_gestion_notificaciones WHERE mod_evento_id = ?')->execute([$eid]);
            self::$pdo->prepare('DELETE FROM mod_gestion_fixture WHERE mod_evento_id = ?')->execute([$eid]);
            self::$pdo->prepare('DELETE FROM mod_gestion_fixture_prog WHERE mod_evento_id = ?')->execute([$eid]);
            self::$pdo->prepare('DELETE FROM mod_gestion_marcas WHERE evento_id = ?')->execute([$eid]);
            self::$pdo->prepare('DELETE nd FROM mod_gestion_nominas_detalles nd INNER JOIN mod_gestion_nominas n ON n.uuid = nd.mod_gestion_nomina_uuid INNER JOIN mod_gestion_categorias c ON c.uuid = n.mod_gestion_categoria_uuid WHERE c.mod_evento_id = ?')->execute([$eid]);
            self::$pdo->prepare('DELETE n FROM mod_gestion_nominas n INNER JOIN mod_gestion_categorias c ON c.uuid = n.mod_gestion_categoria_uuid WHERE c.mod_evento_id = ?')->execute([$eid]);
            self::$pdo->prepare('DELETE FROM mod_gestion_categorias WHERE mod_evento_id = ?')->execute([$eid]);
            self::$pdo->prepare('DELETE r FROM mod_gestion_sedes_restricciones r INNER JOIN mod_gestion_sedes s ON s.id = r.mod_gestion_sede_id WHERE s.mod_evento_id = ?')->execute([$eid]);
            self::$pdo->prepare('DELETE sc FROM mod_gestion_sedes_canchas sc INNER JOIN mod_gestion_sedes s ON s.id = sc.mod_gestion_sede_id WHERE s.mod_evento_id = ?')->execute([$eid]);
            self::$pdo->prepare('DELETE FROM mod_gestion_sedes WHERE mod_evento_id = ?')->execute([$eid]);
            self::$pdo->prepare('DELETE FROM mod_gestion_ajustes WHERE evento_id = ?')->execute([$eid]);
            self::$pdo->prepare('DELETE FROM mod_logs WHERE id_evento = ?')->execute([$eid]);
            self::$pdo->prepare('DELETE FROM evento_user WHERE mod_evento_id = ?')->execute([$eid]);
            self::$pdo->prepare('DELETE FROM mod_eventos WHERE id = ?')->execute([$eid]);
        }
        foreach (self::$cleanupSedeListaUuids as $su) {
            self::$pdo->prepare('DELETE FROM mod_gestion_sedes_listas WHERE uuid = ?')->execute([$su]);
        }
        foreach (self::$cleanupRankingUuids as $ru) {
            self::$pdo->prepare('DELETE FROM mod_gestion_rankings WHERE uuid = ?')->execute([$ru]);
        }
        foreach (self::$cleanupUserIds as $uid) {
            self::$pdo->prepare('DELETE FROM user_whatsapp WHERE user_id = ?')->execute([$uid]);
            self::$pdo->prepare('DELETE FROM model_has_roles WHERE model_id = ?')->execute([$uid]);
            self::$pdo->prepare('DELETE FROM users_detalle WHERE user_id = ?')->execute([$uid]);
            self::$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
        }
    }

    private function mockSessionUser(int $id, string $uuid, string $name, string $email, array $roles = ['dios']): void
    {
        $session = new Container('auth');
        $session->identity = ['id' => $id, 'uuid' => $uuid, 'name' => $name, 'email' => $email];
        $session->roles = $roles;
        $session->permissions = [
            'moderador padel gestion',
            'moderador tenis gestion',
            'moderador pickleball gestion',
            'moderador futbol gestion',
        ];
    }

    private function attachEvent(object $controller, array $routeParams = [], string $method = 'GET', array $post = [], array $query = [], ?string $rawBody = null): void
    {
        $request = new Request();
        $request->setMethod($method);
        if (! empty($post)) {
            $request->setPost(new Parameters($post));
        }
        if (! empty($query)) {
            $request->setQuery(new Parameters($query));
        }
        if ($rawBody !== null) {
            $request->setContent($rawBody);
        }

        $ligasConfig = require __DIR__ . '/../../Ligas/config/module.config.php';
        $adminConfig = require __DIR__ . '/../../Admin/config/module.config.php';
        $router = TreeRouteStack::factory([
            'routes' => array_merge($ligasConfig['router']['routes'], $adminConfig['router']['routes']),
        ]);

        $event = new MvcEvent();
        $event->setRequest($request);
        $event->setResponse(new Response());
        $event->setRouter($router);
        $event->setRouteMatch(new RouteMatch($routeParams));

        $controller->setEvent($event);
        // Set request directly on controller via reflection if needed
        $ref = new \ReflectionObject($controller);
        if ($ref->hasProperty('request')) {
            $prop = $ref->getProperty('request');
            $prop->setAccessible(true);
            $prop->setValue($controller, $request);
        }
        if ($ref->hasProperty('response')) {
            $prop = $ref->getProperty('response');
            $prop->setAccessible(true);
            $prop->setValue($controller, $event->getResponse());
        }
    }

    public function testLigasRoutesAcceptOptionalUuidAndFixedParams(): void
    {
        $cfg = require __DIR__ . '/../../Ligas/config/module.config.php';
        $router = TreeRouteStack::factory(['routes' => $cfg['router']['routes']]);

        $uuid = '11111111-2222-3333-4444-555555555555';
        foreach (['sedes', 'categorias', 'nominas', 'fixture', 'ranking', 'notificaciones', 'logs'] as $sec) {
            $req = new Request();
            $req->setUri("/ligas/padel/{$sec}/{$uuid}");
            $match = $router->match($req);
            $this->assertNotNull($match, "La ruta /ligas/padel/{$sec}/:uuid debe hacer match");
            $this->assertSame($uuid, $match->getParam('uuid'));
        }

        $reqAct = new Request();
        $reqAct->setUri("/ligas/padel/categorias/actcat/{$uuid}");
        $this->assertNotNull($router->match($reqAct));

        $reqReg = new Request();
        $reqReg->setUri("/ligas/padel/categorias/reglas/{$uuid}");
        $this->assertNotNull($router->match($reqReg));
    }

    public function testAuthAndImportedFepachiPlayers(): void
    {
        $auth = new AuthService(new \Laminas\Authentication\AuthenticationService(), self::$db);
        $ok = $auth->login('tomas.valdez@mavoo.fit', 'temporal1234');
        $this->assertTrue($ok, 'Un jugador importado desde jugadores.xlsx debe poder hacer login con temporal1234');

        $identity = $auth->getIdentity();
        $this->assertIsInt($identity['id']);
        $this->assertContains('jugador', $auth->getUserRoles($identity['id']));
    }

    public function testDashboardControllerAndSportDeduplication(): void
    {
        $dios = self::$pdo->query("SELECT id, uuid, name, email FROM users WHERE id = 14 LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotEmpty($dios);
        $this->mockSessionUser((int) $dios['id'], (string) $dios['uuid'], (string) $dios['name'], (string) $dios['email'], ['dios']);

        $auth = new AuthService(new \Laminas\Authentication\AuthenticationService(), self::$db);
        $ctrl = new DashboardController($auth, self::$db);
        $this->attachEvent($ctrl);

        $vm = $ctrl->indexAction();
        $this->assertInstanceOf(ViewModel::class, $vm);
        $this->assertGreaterThan(1800, (int) $vm->getVariable('totalUsers'));
        $this->assertIsArray($vm->getVariable('futbol'));
        $this->assertIsArray($vm->getVariable('padel'));
    }

    public function testFullTournamentLifecycleInLigas(): void
    {
        $dios = self::$pdo->query("SELECT id, uuid, name, email FROM users WHERE id = 14 LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        $this->mockSessionUser((int) $dios['id'], (string) $dios['uuid'], (string) $dios['name'], (string) $dios['email'], ['dios']);
        $auth = new AuthService(new \Laminas\Authentication\AuthenticationService(), self::$db);

        // 1. AJUSTES: Verificar países y crear evento nuevo
        $ajustesCtrl = new AjustesController($auth, self::$db);
        $this->attachEvent($ajustesCtrl, ['deporte' => 'padel']);
        $vmAjustes = $ajustesCtrl->indexAction();
        $paises = $vmAjustes->getVariable('paises');
        $this->assertNotEmpty($paises, 'getPaises() debe retornar los países usando sigla');

        $this->attachEvent($ajustesCtrl, ['deporte' => 'padel'], 'POST', [
            'nombre_evento' => 'Torneo PHPUnit Integral 2026',
            'fecha_inicio' => '2026-12-28',
            'pais_uuid' => $paises[0]['uuid'],
            'direccion' => 'Club Pádel Test',
            'bloques_grupo' => '60',
            'valor_inscripcion' => '',
            'inscripciones_inicio' => '',
            'inscripciones_cierre' => '',
        ]);
        $resp = $ajustesCtrl->guardarAction();
        $this->assertInstanceOf(Response::class, $resp);
        $location = $resp->getHeaders()->get('Location')->getFieldValue();
        $this->assertStringContainsString('/ligas/padel/ajustes/edit/', $location);

        $evRow = self::$pdo->query("SELECT * FROM mod_eventos WHERE titulo = 'Torneo PHPUnit Integral 2026' ORDER BY id DESC LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotEmpty($evRow);
        $eventoId = (int) $evRow['id'];
        $eventoUuid = (string) $evRow['uuid'];
        self::$cleanupEventIds[] = $eventoId;

        // 2. SEDES: Crear sede en lista, día, cancha y restricciones
        $sedesCtrl = new SedesController($auth, self::$db);
        $this->attachEvent($sedesCtrl, ['deporte' => 'padel', 'uuid' => $eventoUuid], 'POST', [
            'nombre' => 'Club Test PHPUnit',
            'direccion' => 'Av. Siempre Viva 123',
        ]);
        $resSL = $sedesCtrl->storeSedeListaAction();
        $this->assertTrue($resSL->getVariable('ok'));
        $sedeListaUuid = (string) $resSL->getVariable('uuid');
        self::$cleanupSedeListaUuids[] = $sedeListaUuid;

        $this->attachEvent($sedesCtrl, ['deporte' => 'padel', 'uuid' => $eventoUuid], 'POST', [
            'fecha_inicio' => '2026-12-28 09:00:00',
            'fecha_cierre' => '2026-12-28 18:00:00',
        ]);
        $resDia = $sedesCtrl->agregarDiaAction();
        $this->assertTrue($resDia->getVariable('ok'));
        $sedeRow = self::$pdo->query("SELECT id FROM mod_gestion_sedes WHERE mod_evento_id = {$eventoId} LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        $sedeId = (int) $sedeRow['id'];

        $this->attachEvent($sedesCtrl, ['deporte' => 'padel'], 'POST', [
            'mod_gestion_sede_id' => $sedeId,
            'sede_lista_uuid' => $sedeListaUuid,
            'cantidad' => 4,
        ]);
        $resCancha = $sedesCtrl->agregarCanchaAction();
        $this->assertTrue($resCancha->getVariable('ok'));

        $this->attachEvent($sedesCtrl, ['deporte' => 'padel'], 'POST', [
            'mod_gestion_sede_id' => $sedeId,
            'hora_inicio' => ['2026-12-28 09:00:00', '2026-12-28 10:00:00'],
        ]);
        $resRestr = $sedesCtrl->agregarRestriccionesAction();
        $this->assertTrue($resRestr->getVariable('ok'));

        $this->attachEvent($sedesCtrl, ['deporte' => 'padel', 'uuid' => $eventoUuid]);
        $vmSedes = $sedesCtrl->indexAction();
        $sedesLoaded = $vmSedes->getVariable('sedes');
        $this->assertCount(1, $sedesLoaded);
        $this->assertCount(1, $sedesLoaded[0]['canchas']);
        $this->assertCount(2, $sedesLoaded[0]['restricciones']);

        // 3. CATEGORÍAS: Crear categoría, actualizar y verificar index
        $catLista = self::$pdo->query("SELECT id, uuid FROM mod_gestion_categorias_listas WHERE deporte = 'padel' AND uuid != '' LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        $catCtrl = new CategoriasController($auth, self::$db);
        $this->attachEvent($catCtrl, ['deporte' => 'padel', 'uuid' => $eventoUuid], 'POST', [
            'categoria' => $catLista['uuid'],
            'color' => '#4F46E5',
            'limite' => 8,
            'a_considerar' => 4,
        ]);
        $resCat = $catCtrl->nuevacatAction();
        $this->assertTrue($resCat->getVariable('ok'));
        $catUuid = (string) $resCat->getVariable('uuid');

        $this->attachEvent($catCtrl, ['deporte' => 'padel', 'uuid' => $eventoUuid]);
        $vmCat = $catCtrl->indexAction();
        $this->assertCount(1, $vmCat->getVariable('categorias'));
        $this->assertNotEmpty($vmCat->getVariable('categoriasOrdenadas'));
        $catId = (int) $vmCat->getVariable('categorias')[0]['id'];

        $this->attachEvent($catCtrl, ['deporte' => 'padel', 'uuid' => $catUuid], 'POST', ['limite' => 12, 'a_considerar' => 6]);
        $this->assertTrue($catCtrl->actcatAction()->getVariable('ok'));

        // 4. NÓMINAS: Inscribir 2 parejas de jugadores reales FEPACHI, ordenar y registrar marcas
        $jugadores = self::$pdo->query("SELECT u.uuid FROM users u INNER JOIN jugador_membresias_fepachi m ON m.user_id = u.id GROUP BY u.id LIMIT 4")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(4, $jugadores);

        $nomCtrl = new NominasController($auth, self::$db);
        $this->attachEvent($nomCtrl, ['deporte' => 'padel', 'uuid' => $eventoUuid], 'POST', [
            'mod_gestion_categoria_uuid' => $catUuid,
            'usuarios_uuids' => [$jugadores[0], $jugadores[1]],
        ]);
        $resNom1 = $nomCtrl->inscribirAction();
        $this->assertTrue($resNom1->getVariable('ok'));

        $this->attachEvent($nomCtrl, ['deporte' => 'padel', 'uuid' => $eventoUuid], 'POST', [
            'mod_gestion_categoria_uuid' => $catUuid,
            'usuarios_uuids' => [$jugadores[2], $jugadores[3]],
        ]);
        $resNom2 = $nomCtrl->inscribirAction();
        $this->assertTrue($resNom2->getVariable('ok'));

        $this->attachEvent($nomCtrl, ['deporte' => 'padel', 'uuid' => $eventoUuid], 'POST', [
            'categoria_uuid' => $catUuid,
            'tipo' => 'ranking',
        ]);
        $this->assertTrue($nomCtrl->ordenarAction()->getVariable('success'));

        $this->attachEvent($nomCtrl, ['deporte' => 'padel', 'uuid' => $eventoUuid], 'POST', ['nombre' => 'Pago', 'valores' => ['Pagado', 'Pendiente']]);
        $this->assertTrue($nomCtrl->marcasGuardarAction()->getVariable('ok'));

        // 5. FIXTURE: Bloqueo, agregar partido, validar movimiento y registrar resultado
        $fixCtrl = new FixtureController($auth, self::$db);
        $this->attachEvent($fixCtrl, ['deporte' => 'padel'], 'POST', [], [], json_encode([
            'evento_id' => $eventoId, 'sede_id' => $sedeId, 'bloque' => '09:00', 'cancha' => '1',
        ]));
        $this->assertTrue($fixCtrl->toggleAction()->getVariable('ok'));

        $this->attachEvent($fixCtrl, ['deporte' => 'padel'], 'POST', [
            'evento_id' => $eventoId, 'sede_id' => $sedeId, 'bloque' => '10:00', 'cancha' => '1',
            'categoria_id' => $catId, 'partido_idx' => 1,
        ]);
        $this->assertTrue($fixCtrl->agregarAction()->getVariable('ok'));

        $this->attachEvent($fixCtrl, ['deporte' => 'padel'], 'POST', []);
        $resVal = $fixCtrl->validarMovimientoAction();
        $this->assertIsArray($resVal->getVariable('conflictos'));

        $this->attachEvent($fixCtrl, ['deporte' => 'padel'], 'POST', [
            'evento_id' => $eventoId, 'categoria_id' => $catId, 'partido_idx' => 1,
        ]);
        $resIniciar = $fixCtrl->iniciarAction();
        $this->assertTrue((bool) $resIniciar->getVariable('success'));

        $this->attachEvent($fixCtrl, ['deporte' => 'padel'], 'POST', [
            'evento_id' => $eventoId, 'categoria_id' => $catId, 'partido_idx' => 1,
            'ganador' => 'parejaA', 'sets' => json_encode([[6, 4], [6, 3]]),
        ]);
        $this->assertTrue($fixCtrl->resultadoAction()->getVariable('ok'));

        // 6. RANKING: Crear ranking, asociar y desasociar
        $rnkCtrl = new RankingController($auth, self::$db);
        $this->attachEvent($rnkCtrl, ['deporte' => 'padel', 'uuid' => $eventoUuid], 'POST', [
            'nombre_ranking' => 'Ranking Test PHPUnit',
            'puntos_ganador' => 1000,
        ]);
        $resRnk = $rnkCtrl->storeAction();
        $this->assertTrue($resRnk->getVariable('ok'));
        $rnkUuid = (string) $resRnk->getVariable('uuid');
        self::$cleanupRankingUuids[] = $rnkUuid;

        $this->attachEvent($rnkCtrl, ['deporte' => 'padel', 'uuid' => $eventoUuid], 'POST', [
            'ranking_uuid' => $rnkUuid,
            'categorias' => [$catId],
            'porcentajes' => ["{$catId}_1"],
        ]);
        $this->assertTrue($rnkCtrl->asociarAction()->getVariable('ok'));

        // 7. NOTIFICACIONES: Generar pendientes y marcar notificadas
        $notCtrl = new NotificacionesController($auth, self::$db);
        $this->attachEvent($notCtrl, ['deporte' => 'padel', 'uuid' => $eventoUuid], 'POST');
        $resNot = $notCtrl->obtenerAction();
        $this->assertTrue($resNot->getVariable('ok'));
        $this->assertGreaterThanOrEqual(4, (int) $resNot->getVariable('created'));

        $this->attachEvent($notCtrl, ['deporte' => 'padel', 'uuid' => $eventoUuid], 'POST');
        $this->assertTrue($notCtrl->notificarTodosAction()->getVariable('ok'));

        // 8. LOGS: Verificar que filtra logs del evento recién creado
        $logsCtrl = new LogsController($auth, self::$db);
        $this->attachEvent($logsCtrl, ['deporte' => 'padel', 'uuid' => $eventoUuid]);
        $vmLogs = $logsCtrl->indexAction();
        $this->assertNotEmpty($vmLogs->getVariable('logs'));
    }

    public function testAdminEstadisticasAndBuscarUsuario(): void
    {
        $ctrl = new AdminController(self::$db);
        $this->attachEvent($ctrl);
        $vm = $ctrl->estadisticasAction();
        $this->assertGreaterThan(1800, (int) $vm->getVariable('totalUsuarios'));

        $this->attachEvent($ctrl, [], 'GET', [], ['q' => 'valdez']);
        $json = $ctrl->buscarUsuarioAction();
        $this->assertInstanceOf(JsonModel::class, $json);
        $this->assertNotEmpty($json->getVariable('results'));

        // Verificar que __() acepta valores int en $replace sin TypeError (bug reportado en nomina_tabla.phtml)
        $translated = __('deporte_padel.categoria_duplicada', ['count' => 2]);
        $this->assertIsString($translated);
        $this->assertStringNotContainsString(':count', $translated);

        // Verificar creación de cuenta desde Admin (/admin/ceo/usuarios/crear)
        $dios = self::$pdo->query("SELECT id, uuid, name, email FROM users WHERE id = 14 LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        $this->mockSessionUser((int) $dios['id'], (string) $dios['uuid'], (string) $dios['name'], (string) $dios['email'], ['dios']);
        $auth = new AuthService(new \Laminas\Authentication\AuthenticationService(), self::$db);
        $adminWithAuth = new AdminController(self::$db, $auth);
        $testEmail = 'presi.test.' . time() . '@mavoo.fit';

        $this->attachEvent($adminWithAuth, [], 'POST', [
            'name' => 'Presidente Test',
            'email' => $testEmail,
            'password' => 'claveSegura123',
            'documento' => '11222333-4',
            'genero' => 'hombre',
            'roles' => ['admin_padel', 'jugador'],
        ]);
        // Simular cabecera AJAX para recibir JsonModel
        $adminWithAuth->getRequest()->getHeaders()->addHeaderLine('X-Requested-With', 'XMLHttpRequest');
        $resCreate = $adminWithAuth->crearUsuarioAction();
        $this->assertInstanceOf(JsonModel::class, $resCreate);
        $this->assertTrue((bool) $resCreate->getVariable('ok'));
        $createdUser = $resCreate->getVariable('user');
        $this->assertSame($testEmail, $createdUser['email']);
        $this->assertContains('admin_padel', $createdUser['roles']);

        // Verificar ruta de tutoriales por slug válido e inválido
        $this->attachEvent($adminWithAuth, ['slug' => 'crear-cuenta']);
        $vmTut = $adminWithAuth->tutorialesAction();
        $this->assertSame('crear-cuenta', $vmTut->getVariable('activeSlug'));

        $this->attachEvent($adminWithAuth, ['slug' => 'no-existe']);
        $vmTutInv = $adminWithAuth->tutorialesAction();
        $this->assertSame('', $vmTutInv->getVariable('activeSlug'));

        // Verificar login con bcrypt y limpiar usuario temporal
        $this->assertTrue($auth->login($testEmail, 'claveSegura123'));
        $createdId = (int) $createdUser['id'];
        self::$pdo->prepare('DELETE FROM model_has_roles WHERE model_id = ?')->execute([$createdId]);
        self::$pdo->prepare('DELETE FROM users_detalle WHERE user_id = ?')->execute([$createdId]);
        self::$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$createdId]);
    }

    public function testJugadorControllerQueries(): void
    {
        $jug = self::$pdo->query("SELECT u.id, u.uuid, u.name, u.email FROM users u INNER JOIN jugador_membresias_fepachi m ON m.user_id = u.id WHERE m.puntos > 0 LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotEmpty($jug);
        $this->mockSessionUser((int) $jug['id'], (string) $jug['uuid'], (string) $jug['name'], (string) $jug['email'], ['jugador']);

        $ctrl = new JugadorController(self::$db, new JugadorAuthService());
        $this->attachEvent($ctrl, ['id' => 'padel']);

        $vmIdx = $ctrl->indexAction();
        $this->assertGreaterThan(0, (int) $vmIdx->getVariable('stat_ranking'));

        $vmDisc = $ctrl->disciplinasAction();
        $this->assertGreaterThanOrEqual(4, count($vmDisc->getVariable('deportes')));

        $vmDep = $ctrl->deporteAction();
        $this->assertNotEmpty($vmDep->getVariable('rankings'));

        $vmStats = $ctrl->estadisticasAction();
        $this->assertGreaterThan(1800, (int) $vmStats->getVariable('stats')['usuarios']);
    }

    public function testReservasAndMetaWebhook(): void
    {
        $dios = self::$pdo->query("SELECT id, uuid, name, email FROM users WHERE id = 14 LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        $this->mockSessionUser((int) $dios['id'], (string) $dios['uuid'], (string) $dios['name'], (string) $dios['email'], ['dios']);

        $resCtrl = new ReservasController(self::$db, new ReservasAuthService());
        $this->attachEvent($resCtrl);
        $vm = $resCtrl->dashboardAction();
        $this->assertInstanceOf(ViewModel::class, $vm);

        $mockTable = $this->createMock(ApiWhatsappTable::class);
        $metaCtrl = new MetaWebhookController($mockTable);
        $this->attachEvent($metaCtrl, [], 'GET', [], [
            'hub_mode' => 'subscribe',
            'hub_verify_token' => 'ESTES_ES_MI_TOCKEN_SECRETO_LAMINAS_123',
            'hub_challenge' => 'challenge_ok_123',
        ]);
        $resp = $metaCtrl->getList();
        $this->assertSame('challenge_ok_123', $resp->getContent());
    }

    public function testAjustesInscripcionPublicaYTraspasoTorneo(): void
    {
        $ownerA = self::$pdo->query("SELECT id, uuid, name, email FROM users WHERE id = 14 LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        $targetRows = self::$pdo->query(
            "SELECT u.id, u.uuid, u.name, u.email
               FROM users u
              WHERE u.id != 14
                AND NOT EXISTS (
                    SELECT 1 FROM model_has_roles mhr
                    INNER JOIN roles r ON r.id = mhr.role_id
                    WHERE mhr.model_id = u.id AND r.name IN ('dios', 'ceo')
                )
              ORDER BY u.id ASC
              LIMIT 2"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $targetB = $targetRows[0] ?? null;
        $userC = $targetRows[1] ?? null;
        $this->assertNotEmpty($ownerA);
        $this->assertNotEmpty($targetB);
        $this->assertNotEmpty($userC);

        $auth = new AuthService(new \Laminas\Authentication\AuthenticationService(), self::$db);
        $ajustesCtrl = new AjustesController($auth, self::$db);

        // 1. Crear torneo como ownerA y verificar generación automática de link de inscripción
        $this->mockSessionUser((int) $ownerA['id'], (string) $ownerA['uuid'], (string) $ownerA['name'], (string) $ownerA['email'], ['admin_padel']);
        $tsSuffix = time();
        $titulo = 'TestInscripcionYTraspaso_' . $tsSuffix;
        $inicio = date('Y-m-d\TH:i', time() - 3600);
        $cierre = date('Y-m-d\TH:i', time() + 86400);

        $this->attachEvent($ajustesCtrl, ['deporte' => 'padel'], 'POST', [
            'nombre_evento' => $titulo,
            'modalidad' => 'Dobles',
            'inscripciones_inicio' => $inicio,
            'inscripciones_cierre' => $cierre,
            'restriccion_total' => '0',
            'restriccion_diaria' => '0',
        ]);
        $ajustesCtrl->guardarAction();

        $stmtEv = self::$pdo->prepare('SELECT * FROM mod_eventos WHERE titulo = ? ORDER BY id DESC LIMIT 1');
        $stmtEv->execute([$titulo]);
        $evRow = $stmtEv->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotEmpty($evRow);
        self::$cleanupEventIds[] = (int) $evRow['id'];

        $token = (string) ($evRow['inscripcion'] ?? '');
        $this->assertNotSame('', $token, 'Al crear un evento debe generarse automáticamente mod_eventos.inscripcion');

        // 2. Simular evento legado sin token (NULL) y validar backfill automático al guardar ajustes
        self::$pdo->prepare('UPDATE mod_eventos SET inscripcion = NULL WHERE id = ?')->execute([(int) $evRow['id']]);
        $this->attachEvent($ajustesCtrl, ['deporte' => 'padel'], 'POST', [
            'uuid' => $evRow['uuid'],
            'nombre_evento' => $titulo,
            'modalidad' => 'Dobles',
            'inscripciones_inicio' => $inicio,
            'inscripciones_cierre' => $cierre,
        ]);
        $ajustesCtrl->guardarAction();
        $stmtTok = self::$pdo->prepare('SELECT inscripcion FROM mod_eventos WHERE id = ?');
        $stmtTok->execute([(int) $evRow['id']]);
        $tokenBackfill = (string) $stmtTok->fetchColumn();
        $this->assertNotSame('', $tokenBackfill, 'Al guardar ajustes de un evento con inscripcion=NULL debe regenerar el token');

        // Verificar que editAction expone linkInscripcionPublico y ventana abierta
        $this->attachEvent($ajustesCtrl, ['deporte' => 'padel', 'uuid' => $evRow['uuid']]);
        $vmEdit = $ajustesCtrl->editAction();
        $this->assertStringContainsString('/registro/' . $tokenBackfill, (string) $vmEdit->getVariable('linkInscripcionPublico'));
        $this->assertSame('abierto', $vmEdit->getVariable('ventanaInscripcion')['estado']);

        // 3. Crear categoría activa para probar formulario público sin sesión
        $catLista = self::$pdo->query("SELECT uuid FROM mod_gestion_categorias_listas WHERE deporte = 'padel' LIMIT 1")->fetchColumn();
        $catUuid = \Ramsey\Uuid\Uuid::uuid4()->toString();
        self::$pdo->prepare(
            "INSERT INTO mod_gestion_categorias (mod_evento_id, uuid, categoria, color, inscritos, limite, a_considerar, activo, created_at, updated_at)
             VALUES (?, ?, ?, '#0165ef', 0, 8, 8, 1, NOW(), NOW())"
        )->execute([(int) $evRow['id'], $catUuid, $catLista]);

        // Limpiar sesión simulada para garantizar que /registro/:token funciona públicamente sin login
        (new Container('auth'))->getManager()->getStorage()->clear('auth');
        $regCtrl = new RegistroController(self::$db);
        $this->attachEvent($regCtrl, ['token' => $tokenBackfill]);
        $vmReg = $regCtrl->indexAction();
        $this->assertNotNull($vmReg->getVariable('evento'));
        $this->assertSame('abierto', $vmReg->getVariable('ventana')['estado']);

        $chileUuid = (string) self::$pdo->query("SELECT uuid FROM paises WHERE LOWER(sigla) = 'cl' LIMIT 1")->fetchColumn();
        $mail1 = "pub1.{$tsSuffix}@mavoo.fit";
        $mail2 = "pub2.{$tsSuffix}@mavoo.fit";
        $this->attachEvent($regCtrl, ['token' => $tokenBackfill], 'POST', [
            'nombre1' => 'Jugador Publico Uno',
            'modalidad1' => 'hombre',
            'pais1' => $chileUuid,
            'documento1' => '11111111-1',
            'correo1' => $mail1,
            'telefono1' => '56912345678',
            'nombre2' => 'Jugador Publico Dos',
            'modalidad2' => 'hombre',
            'pais2' => $chileUuid,
            'documento2' => '22222222-2',
            'correo2' => $mail2,
            'telefono2' => '56987654321',
            'categoria' => $catUuid,
        ]);
        $vmRes = $regCtrl->inscribirAction();
        $this->assertSame('ligas/registro/exito', $vmRes->getTemplate());

        $stmtInsc = self::$pdo->prepare('SELECT inscritos FROM mod_gestion_categorias WHERE uuid = ?');
        $stmtInsc->execute([$catUuid]);
        $this->assertSame(1, (int) $stmtInsc->fetchColumn());

        foreach ([$mail1, $mail2] as $mTmp) {
            $uidTmp = self::$pdo->prepare('SELECT id FROM users WHERE email = ?');
            $uidTmp->execute([$mTmp]);
            $uVal = (int) $uidTmp->fetchColumn();
            if ($uVal > 0) {
                self::$cleanupUserIds[] = $uVal;
            }
        }

        // Re-intento duplicado debe rechazarse (422) y no incrementar inscritos
        $this->attachEvent($regCtrl, ['token' => $tokenBackfill], 'POST', [
            'nombre1' => 'Jugador Publico Uno',
            'modalidad1' => 'hombre',
            'pais1' => $chileUuid,
            'documento1' => '11111111-1',
            'correo1' => $mail1,
            'telefono1' => '56912345678',
            'nombre2' => 'Jugador Publico Tres',
            'modalidad2' => 'hombre',
            'pais2' => $chileUuid,
            'documento2' => '12345678-5',
            'correo2' => "pub3.{$tsSuffix}@mavoo.fit",
            'telefono2' => '56911112222',
            'categoria' => $catUuid,
        ]);
        $vmDup = $regCtrl->inscribirAction();
        $this->assertSame('ligas/registro/index', $vmDup->getTemplate());
        $this->assertNotEmpty($vmDup->getVariable('errores'));

        // 4. Compartir y Traspasar propiedad del torneo desde SuperAdmin (ownerA, id=14) hacia targetB
        $this->mockSessionUser((int) $ownerA['id'], (string) $ownerA['uuid'], (string) $ownerA['name'], (string) $ownerA['email'], ['dios']);
        $this->attachEvent($ajustesCtrl, ['deporte' => 'padel'], 'POST', [
            'evento_uuid' => $evRow['uuid'],
            'user_id' => (int) $targetB['id'],
            'mantener_acceso' => '0',
        ]);
        $resTraspaso = $ajustesCtrl->traspasarAction();
        $this->assertInstanceOf(JsonModel::class, $resTraspaso);
        $this->assertTrue((bool) $resTraspaso->getVariable('ok'));
        $this->assertFalse((bool) $resTraspaso->getVariable('perdio_acceso'), 'SuperAdmin conserva visibilidad');

        $stmtNewOwner = self::$pdo->prepare('SELECT user_id FROM mod_eventos WHERE id = ?');
        $stmtNewOwner->execute([(int) $evRow['id']]);
        $this->assertSame((int) $targetB['id'], (int) $stmtNewOwner->fetchColumn());

        // Verificar que targetB ahora ve el torneo en Ajustes (sin rol dios/ceo)
        $this->mockSessionUser((int) $targetB['id'], (string) $targetB['uuid'], (string) $targetB['name'], (string) $targetB['email'], ['admin_padel']);
        $this->attachEvent($ajustesCtrl, ['deporte' => 'padel', 'uuid' => $evRow['uuid']]);
        $vmB = $ajustesCtrl->editAction();
        $eventosB = $vmB->getVariable('eventos');
        $idsB = array_map(static fn ($e) => (int) $e['id'], $eventosB);
        $this->assertContains((int) $evRow['id'], $idsB);

        // Compartir con userC como co-administrador, luego traspasar de targetB a userC sin mantener acceso
        $this->attachEvent($ajustesCtrl, ['deporte' => 'padel'], 'POST', [
            'evento_uuid' => $evRow['uuid'],
            'user_id' => (int) $userC['id'],
        ]);
        $resShare = $ajustesCtrl->compartirAction();
        $this->assertTrue((bool) $resShare->getVariable('ok'));

        $this->attachEvent($ajustesCtrl, ['deporte' => 'padel'], 'POST', [
            'evento_uuid' => $evRow['uuid'],
            'user_id' => (int) $userC['id'],
            'mantener_acceso' => '0',
        ]);
        $resTraspasoB = $ajustesCtrl->traspasarAction();
        $this->assertTrue((bool) $resTraspasoB->getVariable('ok'));
        $this->assertTrue((bool) $resTraspasoB->getVariable('perdio_acceso'));

        // targetB ya no ve el torneo tras cederlo sin mantener acceso
        $this->attachEvent($ajustesCtrl, ['deporte' => 'padel']);
        $vmBAfter = $ajustesCtrl->indexAction();
        $idsBAfter = array_map(static fn ($e) => (int) $e['id'], $vmBAfter->getVariable('eventos'));
        $this->assertNotContains((int) $evRow['id'], $idsBAfter);

        // Verificar helper de WhatsApp y resumen de difusión
        $resumenShare = \Ligas\Service\InscripcionService::resumenCompartir(
            $evRow,
            ['nombre_evento' => $titulo, 'inscripciones_inicio' => $inicio, 'inscripciones_cierre' => $cierre],
            'https://gestion.mavoo.fit/registro/' . $tokenBackfill
        );
        $this->assertSame('abierto', $resumenShare['estado']);
        $this->assertStringStartsWith('https://wa.me/?text=', $resumenShare['whatsapp_url']);
        $this->assertStringContainsString($tokenBackfill, urldecode($resumenShare['whatsapp_url']));
    }

    public function testPagoObligatorioYConfirmacionPorCorreo(): void
    {
        $owner = self::$pdo->query("SELECT id, uuid, name, email FROM users WHERE id = 14 LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotEmpty($owner);
        $auth = new AuthService(new \Laminas\Authentication\AuthenticationService(), self::$db);
        $ajustesCtrl = new AjustesController($auth, self::$db);

        $this->mockSessionUser((int) $owner['id'], (string) $owner['uuid'], (string) $owner['name'], (string) $owner['email'], ['dios']);
        $ts = time();
        $titulo = 'TestPagoYCorreo_' . $ts;
        $inicio = date('Y-m-d\TH:i', time() - 3600);
        $cierre = date('Y-m-d\TH:i', time() + 86400);

        // 1. Verificar detección de enlace de pago desde descripción + guardado explícito de link_pago
        $this->assertSame(
            'https://mpago.la/2mFP7V2',
            \Ligas\Service\InscripcionService::resolverLinkPago([
                'descripcion_evento' => '<p>Valor $65.000. Pagar en https://mpago.la/2mFP7V2</p>',
            ])
        );

        $this->attachEvent($ajustesCtrl, ['deporte' => 'padel'], 'POST', [
            'nombre_evento' => $titulo,
            'correo_notificaciones' => "org.{$ts}@mavoo.fit",
            'valor_inscripcion' => '65000',
            'link_pago' => 'https://mpago.la/2mFP7V2',
            'pago_obligatorio' => '1',
            'modalidad' => 'Dobles',
            'inscripciones_inicio' => $inicio,
            'inscripciones_cierre' => $cierre,
        ]);
        $ajustesCtrl->guardarAction();

        $stmtEv = self::$pdo->prepare('SELECT * FROM mod_eventos WHERE titulo = ? ORDER BY id DESC LIMIT 1');
        $stmtEv->execute([$titulo]);
        $evRow = $stmtEv->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotEmpty($evRow);
        self::$cleanupEventIds[] = (int) $evRow['id'];
        $token = (string) $evRow['inscripcion'];

        $catLista = self::$pdo->query("SELECT uuid FROM mod_gestion_categorias_listas WHERE deporte = 'padel' LIMIT 1")->fetchColumn();
        $catUuid = \Ramsey\Uuid\Uuid::uuid4()->toString();
        self::$pdo->prepare(
            "INSERT INTO mod_gestion_categorias (mod_evento_id, uuid, categoria, color, inscritos, limite, a_considerar, activo, created_at, updated_at)
             VALUES (?, ?, ?, '#0165ef', 0, 10, 10, 1, NOW(), NOW())"
        )->execute([(int) $evRow['id'], $catUuid, $catLista]);

        $sentMails = [];
        $fakeMailer = new \Ligas\Service\MailerService([], static function (string $toEmail, string $toName, string $subject, string $html) use (&$sentMails): void {
            $sentMails[] = compact('toEmail', 'toName', 'subject', 'html');
        });
        $regCtrl = new RegistroController(self::$db, [], $fakeMailer);
        $chileUuid = (string) self::$pdo->query("SELECT uuid FROM paises WHERE LOWER(sigla) = 'cl' LIMIT 1")->fetchColumn();
        $mail1 = "pay1.{$ts}@mavoo.fit";
        $mail2 = "pay2.{$ts}@mavoo.fit";

        // 2. Intentar inscribirse SIN confirma_pago => debe rechazar (422) y NO enviar correos
        $this->attachEvent($regCtrl, ['token' => $token], 'POST', [
            'nombre1' => 'Pago Prueba Uno',
            'modalidad1' => 'hombre',
            'pais1' => $chileUuid,
            'documento1' => '11111111-1',
            'correo1' => $mail1,
            'telefono1' => '56912345678',
            'nombre2' => 'Pago Prueba Dos',
            'modalidad2' => 'hombre',
            'pais2' => $chileUuid,
            'documento2' => '22222222-2',
            'correo2' => $mail2,
            'telefono2' => '56987654321',
            'categoria' => $catUuid,
        ]);
        $vmNoPay = $regCtrl->inscribirAction();
        $this->assertSame('ligas/registro/index', $vmNoPay->getTemplate());
        $this->assertSame(422, $regCtrl->getResponse()->getStatusCode());
        $this->assertEmpty($sentMails);

        // 3. Con confirma_pago = 1 + comprobante => inscribe y despacha 3 correos (jugador 1, jugador 2, organizador)
        $this->attachEvent($regCtrl, ['token' => $token], 'POST', [
            'nombre1' => 'Pago Prueba Uno',
            'modalidad1' => 'hombre',
            'pais1' => $chileUuid,
            'documento1' => '11111111-1',
            'correo1' => $mail1,
            'telefono1' => '56912345678',
            'nombre2' => 'Pago Prueba Dos',
            'modalidad2' => 'hombre',
            'pais2' => $chileUuid,
            'documento2' => '22222222-2',
            'correo2' => $mail2,
            'telefono2' => '56987654321',
            'categoria' => $catUuid,
            'confirma_pago' => '1',
            'comprobante_pago' => 'MP-998877',
        ]);
        $vmOk = $regCtrl->inscribirAction();
        $this->assertSame('ligas/registro/exito', $vmOk->getTemplate());
        $this->assertCount(3, $sentMails);

        $recipients = array_column($sentMails, 'toEmail');
        $this->assertContains($mail1, $recipients);
        $this->assertContains($mail2, $recipients);
        $this->assertContains("org.{$ts}@mavoo.fit", $recipients);
        $this->assertStringContainsString('https://mpago.la/2mFP7V2', $sentMails[0]['html']);
        $this->assertStringContainsString('MP-998877', $sentMails[2]['html']);

        foreach ([$mail1, $mail2] as $mTmp) {
            $stmtU = self::$pdo->prepare('SELECT id FROM users WHERE email = ?');
            $stmtU->execute([$mTmp]);
            $uVal = (int) $stmtU->fetchColumn();
            if ($uVal > 0) {
                self::$cleanupUserIds[] = $uVal;
            }
        }
    }

    public function testSubidaAfichePersistenteEnBdYEndpointPublico(): void
    {
        $owner = self::$pdo->query('SELECT id, uuid, name, email FROM users WHERE id = 14 LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotEmpty($owner);

        $auth = new AuthService(new \Laminas\Authentication\AuthenticationService(), self::$db);
        $ajustesCtrl = new AjustesController($auth, self::$db);
        $this->mockSessionUser((int) $owner['id'], (string) $owner['uuid'], (string) $owner['name'], (string) $owner['email'], ['admin_padel']);

        $ts = time();
        $evUuid = \Ramsey\Uuid\Uuid::uuid4()->toString();
        $token = 'tst_af_' . $ts;
        self::$pdo->prepare(
            "INSERT INTO mod_eventos (uuid, inscripcion, titulo, user_id, deporte, referencia_utc, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'padel', NOW(), NOW(), NOW())"
        )->execute([$evUuid, $token, 'Torneo Flyer Test ' . $ts, (int) $owner['id']]);
        $evId = (int) self::$pdo->lastInsertId();
        self::$cleanupEventIds[] = $evId;

        $pngBin = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        $this->assertNotFalse($pngBin);

        // 1. Subir archivo invalido (texto plano) debe rechazar con RuntimeException
        $tmpTxt = tempnam(sys_get_temp_dir(), 'bad_af_');
        file_put_contents($tmpTxt, 'no-soy-imagen');
        try {
            $threw = false;
            try {
                \Ligas\Service\InscripcionService::guardarAficheDesdeRequest(self::$pdo, $evId, [
                    'filepond' => [
                        'name' => 'malo.txt',
                        'tmp_name' => $tmpTxt,
                        'error' => UPLOAD_ERR_OK,
                        'size' => strlen('no-soy-imagen'),
                    ],
                ]);
            } catch (\RuntimeException $e) {
                $threw = true;
            }
            $this->assertTrue($threw, 'Debe rechazar archivos no imagen.');
        } finally {
            @unlink($tmpTxt);
        }

        // 2. Guardar ajustes incluyendo flyer real via respaldo base64 JSON en filepond
        $this->attachEvent($ajustesCtrl, ['deporte' => 'padel'], 'POST', [
            'uuid' => $evUuid,
            'nombre_evento' => 'Torneo Flyer Test ' . $ts,
            'modalidad' => 'Dobles',
            'filepond' => json_encode([
                'name' => 'flyer_prueba.png',
                'data' => 'data:image/png;base64,' . base64_encode($pngBin),
            ]),
        ]);
        $ajustesCtrl->guardarAction();

        $stmtAj = self::$pdo->prepare('SELECT afiche_promocional, afiche_promocional_min FROM mod_gestion_ajustes WHERE evento_id = ? ORDER BY id DESC LIMIT 1');
        $stmtAj->execute([$evId]);
        $aj1 = $stmtAj->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotEmpty($aj1['afiche_promocional'] ?? '');
        $this->assertStringStartsWith('/afiche/', (string) $aj1['afiche_promocional']);

        // 3. Al guardar ajustes nuevamente sin adjuntar otro archivo, el flyer debe conservarse
        $this->attachEvent($ajustesCtrl, ['deporte' => 'padel'], 'POST', [
            'uuid' => $evUuid,
            'nombre_evento' => 'Torneo Flyer Actualizado ' . $ts,
            'modalidad' => 'Dobles',
        ]);
        $ajustesCtrl->guardarAction();

        $stmtAj->execute([$evId]);
        $aj2 = $stmtAj->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame($aj1['afiche_promocional'], $aj2['afiche_promocional']);

        // 4. El endpoint publico /afiche/:uuid sirve el binario original con Content-Type correcto
        (new Container('auth'))->getManager()->getStorage()->clear('auth');
        $aficheUuid = str_replace('/afiche/', '', (string) $aj2['afiche_promocional']);
        $regCtrl = new RegistroController(self::$db);
        $this->attachEvent($regCtrl, ['uuid' => $aficheUuid]);
        $resp = $regCtrl->aficheAction();
        $this->assertSame(200, $resp->getStatusCode());
        $this->assertSame('image/png', $resp->getHeaders()->get('Content-Type')->getFieldValue());
        $this->assertSame($pngBin, $resp->getContent());

        // 5. UUID inexistente devuelve 404
        $regCtrl404 = new RegistroController(self::$db);
        $this->attachEvent($regCtrl404, ['uuid' => '00000000-0000-4000-8000-000000000000']);
        $resp404 = $regCtrl404->aficheAction();
        $this->assertSame(404, $resp404->getStatusCode());

        self::$pdo->prepare('DELETE FROM mod_gestion_afiches WHERE evento_id = ?')->execute([$evId]);
    }
}
