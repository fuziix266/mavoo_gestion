<?php

declare(strict_types=1);

/**
 * Seeder idempotente de catálogos base para Mavoo Gestión:
 * - Limpieza y normalización de `deportes`
 * - Poblado de `deporte_accesos` para deportes activos
 * - Reparación de UUID vacío y limpieza de filas E2E en `mod_gestion_categorias_listas`
 * - Categorías base para tenis, fútbol y pickleball (pádel ya cuenta con FEPACHI)
 * - Asignación de acceso en `mod_gestion_categorias_lista_acceso` para organizadores
 *
 * Uso:
 *   php bin/seed_catalogos.php
 */

require __DIR__ . '/../vendor/autoload.php';

use Ramsey\Uuid\Uuid;

$dbConfig = require __DIR__ . '/../config/autoload/database.global.php';
$db       = $dbConfig['db'];

$host     = getenv('DB_HOST') ?: $db['hostname'];
$port     = getenv('DB_PORT') ?: $db['port'];
$database = getenv('DB_DATABASE') ?: $db['database'];
$username = getenv('DB_USERNAME') ?: $db['username'];
$password = getenv('DB_PASSWORD') !== false ? (string) getenv('DB_PASSWORD') : (string) $db['password'];
$charset  = getenv('DB_CHARSET') ?: ($db['charset'] ?? 'utf8mb4');

$pdo = new PDO(
    "mysql:host={$host};port={$port};dbname={$database};charset={$charset}",
    $username,
    $password,
    [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES '{$charset}'",
    ]
);

echo "Ejecutando seed_catalogos en {$host}:{$port} / {$database}...\n";

$pdo->beginTransaction();

try {
    // 1. Normalizar deportes
    $pdo->exec("UPDATE deportes SET deporte = 'Vóleibol', alias = 'voleibol', updated_at = NOW() WHERE alias = 'boley'");

    $deportesBase = [
        ['Pádel', 'padel', 1],
        ['Tenis', 'tenis', 1],
        ['Fútbol', 'futbol', 1],
        ['Pickleball', 'pickleball', 1],
        ['Vóleibol', 'voleibol', 0],
        ['Tenis de Mesa', 'tenismesa', 0],
        ['Básquetbol', 'basquet', 0],
    ];
    $stmtCheckDep = $pdo->prepare('SELECT id, uuid FROM deportes WHERE alias = ? LIMIT 1');
    $stmtInsDep   = $pdo->prepare('INSERT INTO deportes (uuid, deporte, alias, activo, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())');
    $deporteUuids = [];

    foreach ($deportesBase as [$nombre, $alias, $activo]) {
        $stmtCheckDep->execute([$alias]);
        $row = $stmtCheckDep->fetch();
        if ($row) {
            $deporteUuids[$alias] = $row['uuid'];
        } else {
            $uuid = Uuid::uuid4()->toString();
            $stmtInsDep->execute([$uuid, $nombre, $alias, $activo]);
            $deporteUuids[$alias] = $uuid;
        }
    }

    // 2. Poblar deporte_accesos para los deportes activos
    $stmtCheckAcc = $pdo->prepare('SELECT id FROM deporte_accesos WHERE deporte_uuid = ? AND nombre = ? LIMIT 1');
    $stmtInsAcc   = $pdo->prepare(
        'INSERT INTO deporte_accesos (uuid, nombre, deporte_uuid, roles, permisos, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, NOW(), NOW())'
    );
    $accesosCreados = 0;
    foreach (['padel', 'tenis', 'futbol', 'pickleball'] as $alias) {
        $depUuid = $deporteUuids[$alias] ?? null;
        if (! $depUuid) {
            continue;
        }
        $definiciones = [
            [
                'nombre'   => 'Gestión de Torneos y Ligas',
                'roles'    => ["moderador_{$alias}", "admin_{$alias}", "dios_{$alias}"],
                'permisos' => ["moderador {$alias} gestion", "admin {$alias} gestion"],
            ],
            [
                'nombre'   => 'Administración de Categorías y Rankings',
                'roles'    => ["admin_{$alias}", "dios_{$alias}"],
                'permisos' => ["admin {$alias} gestion", 'gestionar_categorias'],
            ],
        ];
        foreach ($definiciones as $def) {
            $stmtCheckAcc->execute([$depUuid, $def['nombre']]);
            if (! $stmtCheckAcc->fetch()) {
                $stmtInsAcc->execute([
                    Uuid::uuid4()->toString(),
                    $def['nombre'],
                    $depUuid,
                    json_encode($def['roles']),
                    json_encode($def['permisos']),
                ]);
                $accesosCreados++;
            }
        }
    }

    // 3. Limpiar y reparar mod_gestion_categorias_listas
    $deletedTestCats = $pdo->exec("DELETE FROM mod_gestion_categorias_listas WHERE titulo LIKE 'TEST_CAT_E2E_%'");

    $emptyUuidRows = $pdo->query("SELECT id FROM mod_gestion_categorias_listas WHERE uuid IS NULL OR uuid = ''")->fetchAll();
    $stmtFixUuid   = $pdo->prepare('UPDATE mod_gestion_categorias_listas SET uuid = ?, updated_at = NOW() WHERE id = ?');
    foreach ($emptyUuidRows as $r) {
        $stmtFixUuid->execute([Uuid::uuid4()->toString(), $r['id']]);
    }

    // 4. Categorías base para tenis, fútbol y pickleball
    $icon = '<i class="ti ti-trophy text-primary" style="font-size: 2rem;"></i>';
    $categoriasPorDeporte = [
        'tenis' => [
            ['Honor / 1ra Masculino', 'Avanzado'],
            ['2da Masculino', 'Intermedio-alto'],
            ['3ra Masculino', 'Intermedio'],
            ['4ta Masculino', 'Iniciación'],
            ['1ra Femenino', 'Avanzado'],
            ['2da Femenino', 'Intermedio'],
            ['Seniors +35', 'Categoría etaria'],
            ['Seniors +45', 'Categoría etaria'],
            ['Dobles Mixto', 'Mixto'],
            ['Juvenil Sub 18', 'Menores'],
        ],
        'futbol' => [
            ['Todo Competidor', 'Libre'],
            ['Serie Honor', 'Competitivo'],
            ['Femenino Todo Competidor', 'Damas'],
            ['Senior +35', 'Categoría etaria'],
            ['Super Senior +45', 'Categoría etaria'],
            ['Juvenil Sub 18', 'Formación'],
            ['Infantil Sub 14', 'Formación'],
            ['Fútbol 7', 'Modalidad reducida'],
        ],
        'pickleball' => [
            ['Open Masculino', 'Nivel 4.5+'],
            ['Open Femenino', 'Nivel 4.5+'],
            ['Intermedio 3.5 - 4.0', 'Intermedio'],
            ['Iniciación 3.0', 'Principiante'],
            ['Dobles Mixto Open', 'Mixto'],
            ['Seniors +50', 'Categoría etaria'],
        ],
    ];

    $stmtCheckCat = $pdo->prepare('SELECT id FROM mod_gestion_categorias_listas WHERE deporte = ? AND LOWER(titulo) = LOWER(?) LIMIT 1');
    $stmtInsCat   = $pdo->prepare(
        'INSERT INTO mod_gestion_categorias_listas (uuid, icono, titulo, subtitulo, deporte, orden, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())'
    );
    $catsCreadas = 0;

    foreach ($categoriasPorDeporte as $deporte => $lista) {
        $orden = 1;
        foreach ($lista as [$titulo, $subtitulo]) {
            $stmtCheckCat->execute([$deporte, $titulo]);
            if (! $stmtCheckCat->fetch()) {
                $stmtInsCat->execute([Uuid::uuid4()->toString(), $icon, $titulo, $subtitulo, $deporte, $orden]);
                $catsCreadas++;
            }
            $orden++;
        }
    }

    // 5. Dar acceso a todas las categorías a los organizadores (dios, ceo, admin, moderador)
    $orgUserIds = $pdo->query(
        "SELECT DISTINCT mhr.model_id
           FROM model_has_roles mhr
           INNER JOIN roles r ON r.id = mhr.role_id
          WHERE mhr.model_type = 'App\\\\Models\\\\User'
            AND r.name IN ('dios','ceo','admin','moderador','admin_padel','admin_tenis','admin_futbol','admin_pickleball','moderador_padel','moderador_tenis','moderador_futbol','moderador_pickleball')"
    )->fetchAll(PDO::FETCH_COLUMN);

    $catIds = $pdo->query('SELECT id FROM mod_gestion_categorias_listas')->fetchAll(PDO::FETCH_COLUMN);
    $stmtInsCatAcc = $pdo->prepare('INSERT IGNORE INTO mod_gestion_categorias_lista_acceso (user_id, categoria_lista_id) VALUES (?, ?)');
    $catAccCreados = 0;
    foreach ($orgUserIds as $uid) {
        foreach ($catIds as $cid) {
            $stmtInsCatAcc->execute([(int) $uid, (int) $cid]);
            $catAccCreados += $stmtInsCatAcc->rowCount();
        }
    }

    $pdo->commit();

    echo "OK: deporte_accesos creados={$accesosCreados}, TEST_CAT eliminadas={$deletedTestCats}, UUIDs reparados=" . count($emptyUuidRows) . ", categorías nuevas={$catsCreadas}, accesos categoría={$catAccCreados}\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "[ERROR] " . $e->getMessage() . "\n");
    exit(1);
}
