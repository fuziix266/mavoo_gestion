<?php

declare(strict_types=1);

/**
 * Importador CLI idempotente de jugadores desde jugadores.xlsx hacia la BD de Mavoo Gestión.
 *
 * Uso:
 *   php bin/import_jugadores.php [--file=../jugadores.xlsx] [--dry-run] [--export-csv=../jugadores_importados.csv]
 *
 * Conexión BD:
 *   Usa variables de entorno DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD, DB_CHARSET.
 *   Si no se definen, usa los defaults de config/autoload/database.global.php.
 */

require __DIR__ . '/../vendor/autoload.php';

use Ramsey\Uuid\Uuid;

// ============================================================================
// 1. Parseo de argumentos CLI
// ============================================================================
$options = getopt('', ['file::', 'dry-run', 'export-csv::', 'help']);

if (isset($options['help'])) {
    echo "Uso: php bin/import_jugadores.php [--file=RUTA] [--dry-run] [--export-csv=RUTA]\n";
    exit(0);
}

$dryRun    = array_key_exists('dry-run', $options);
$excelPath = $options['file'] ?? (__DIR__ . '/../../jugadores.xlsx');
$exportCsv = $options['export-csv'] ?? null;

if (! file_exists($excelPath)) {
    fwrite(STDERR, "[ERROR] Archivo Excel no encontrado: {$excelPath}\n");
    exit(1);
}

// ============================================================================
// 2. Conexión a Base de Datos
// ============================================================================
$dbConfig = require __DIR__ . '/../config/autoload/database.global.php';
$db       = $dbConfig['db'];

$host     = getenv('DB_HOST') ?: $db['hostname'];
$port     = getenv('DB_PORT') ?: $db['port'];
$database = getenv('DB_DATABASE') ?: $db['database'];
$username = getenv('DB_USERNAME') ?: $db['username'];
$password = getenv('DB_PASSWORD') !== false ? (string) getenv('DB_PASSWORD') : (string) $db['password'];
$charset  = getenv('DB_CHARSET') ?: ($db['charset'] ?? 'utf8mb4');

$dsn = "mysql:host={$host};port={$port};dbname={$database};charset={$charset}";
try {
    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES '{$charset}'",
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, "[ERROR] No se pudo conectar a MySQL ({$host}:{$port}/{$database}): " . $e->getMessage() . "\n");
    exit(1);
}

echo "=================================================================\n";
echo " IMPORTADOR DE JUGADORES MAVOO GESTIÓN\n";
echo "=================================================================\n";
echo "Archivo : " . realpath($excelPath) . "\n";
echo "Destino : {$host}:{$port} / {$database}\n";
echo "Modo    : " . ($dryRun ? "DRY-RUN (simulación sin escritura)" : "PRODUCCIÓN / ESCRITURA REAL") . "\n";
echo "-----------------------------------------------------------------\n";

// ============================================================================
// 3. Funciones auxiliares de limpieza y normalización
// ============================================================================
function fixMojibake(string $str): string
{
    if ($str === '') {
        return '';
    }
    // Detectar secuencias típicas de UTF-8 decodificado erróneamente como Latin-1 / Windows-1252
    // Ej: "Ã¡" (U+00C3 U+00A1), "Ã©" (U+00C3 U+00A9), "Ã±" (U+00C3 U+00B1), "Ã­" (U+00C3 U+00AD)
    if (preg_match('/(?:Ã[\x{0080}-\x{00BF}]|Â[\x{0080}-\x{00BF}])/u', $str)) {
        $converted = @mb_convert_encoding($str, 'ISO-8859-1', 'UTF-8');
        if ($converted !== false && mb_check_encoding($converted, 'UTF-8')) {
            return $converted;
        }
    }
    return $str;
}

function cleanSpaces(string $str): string
{
    $str = fixMojibake($str);
    $str = preg_replace('/\s+/u', ' ', trim($str)) ?? trim($str);
    return $str;
}

function titleCase(string $str): string
{
    if ($str === '') {
        return '';
    }
    return mb_convert_case($str, MB_CASE_TITLE, 'UTF-8');
}

function normalizeDni(string $dni): string
{
    $clean = strtoupper(trim($dni));
    $clean = preg_replace('/[^0-9K]/', '', $clean) ?? '';
    return $clean;
}

function isDummyDni(string $dniNorm): bool
{
    if ($dniNorm === '' || strlen($dniNorm) < 6) {
        return true;
    }
    // Dígito repetido (11111111, 1111111111, 66666666, 77777777, 88888888, 00000000, etc.)
    if (preg_match('/^(\d)\1{5,}$/', $dniNorm)) {
        return true;
    }
    return in_array($dniNorm, ['12345678', '123456789', '12345678K', '98765432', '987654321'], true);
}

function normalizeNameForCompare(string $name): string
{
    $s = mb_strtolower(cleanSpaces($name), 'UTF-8');
    $map = [
        'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ã' => 'a',
        'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
        'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'õ' => 'o',
        'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
        'ñ' => 'n', 'ç' => 'c',
    ];
    $s = strtr($s, $map);
    $s = preg_replace('/[^a-z0-9\s]/', ' ', $s) ?? $s;
    return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
}

function namesLookLikeSamePerson(string $nameA, string $nameB): bool
{
    $a = normalizeNameForCompare($nameA);
    $b = normalizeNameForCompare($nameB);
    if ($a === '' || $b === '') {
        return false;
    }
    if ($a === $b) {
        return true;
    }
    $tokA = explode(' ', $a);
    $tokB = explode(' ', $b);
    // Si comparten al menos 1 palabra significativa (primer nombre o apellido >= 3 letras)
    $shared = array_intersect(
        array_filter($tokA, static fn (string $t): bool => strlen($t) >= 3),
        array_filter($tokB, static fn (string $t): bool => strlen($t) >= 3)
    );
    if (! empty($shared)) {
        return true;
    }
    similar_text($a, $b, $pct);
    return $pct >= 60.0;
}

function slugToken(string $str): string
{
    $str = mb_strtolower($str, 'UTF-8');
    $map = [
        'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ã' => 'a',
        'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
        'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'õ' => 'o',
        'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
        'ñ' => 'n', 'ç' => 'c',
    ];
    $str = strtr($str, $map);
    $str = preg_replace('/[^a-z0-9]/', '', $str) ?? '';
    return $str;
}

function buildEmailBase(string $nombre, string $apellido, string $fallbackKey): string
{
    $nomParts = preg_split('/\s+/u', trim($nombre), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $apeParts = preg_split('/\s+/u', trim($apellido), -1, PREG_SPLIT_NO_EMPTY) ?: [];

    $first = isset($nomParts[0]) ? slugToken($nomParts[0]) : '';
    $last  = isset($apeParts[0]) ? slugToken($apeParts[0]) : '';

    if ($first !== '' && $last !== '') {
        return "{$first}.{$last}";
    }
    if ($first !== '') {
        return $first;
    }
    if ($last !== '') {
        return $last;
    }
    return 'jugador.' . slugToken($fallbackKey);
}

function inferGenero(array $categorias): ?string
{
    $hasFem  = false;
    $hasMasc = false;
    foreach ($categorias as $cat) {
        $lower = mb_strtolower($cat, 'UTF-8');
        if (str_contains($lower, 'femenino') || str_contains($lower, 'damas') || str_contains($lower, 'ladies')) {
            $hasFem = true;
        }
        if (str_contains($lower, 'masculino') || str_contains($lower, 'varones')) {
            $hasMasc = true;
        }
    }
    if ($hasFem && ! $hasMasc) {
        return 'mujer';
    }
    if ($hasMasc && ! $hasFem) {
        return 'hombre';
    }
    return null;
}

// ============================================================================
// 4. Lectura de jugadores.xlsx (CSV embebido en columna A)
// ============================================================================
$zip = new ZipArchive();
if ($zip->open($excelPath) !== true) {
    fwrite(STDERR, "[ERROR] No se pudo abrir el archivo xlsx como ZIP.\n");
    exit(1);
}

$ssXml = simplexml_load_string((string) $zip->getFromName('xl/sharedStrings.xml'));
$sharedStrings = [];
if ($ssXml !== false) {
    foreach ($ssXml->si as $si) {
        if (isset($si->t)) {
            $sharedStrings[] = (string) $si->t;
        } else {
            $text = '';
            foreach ($si->r as $r) {
                $text .= (string) $r->t;
            }
            $sharedStrings[] = $text;
        }
    }
}

$sheetXml = simplexml_load_string((string) $zip->getFromName('xl/worksheets/sheet1.xml'));
$zip->close();

if ($sheetXml === false) {
    fwrite(STDERR, "[ERROR] No se pudo parsear xl/worksheets/sheet1.xml.\n");
    exit(1);
}

$rawRows = [];
$rowNum  = 0;
foreach ($sheetXml->sheetData->row as $row) {
    $rowNum++;
    if ($rowNum === 1) {
        continue; // Saltar encabezado
    }
    if (! isset($row->c[0])) {
        continue;
    }
    $c = $row->c[0];
    $t = (string) $c['t'];
    $v = isset($c->v) ? (string) $c->v : '';
    if ($t === 's' && $v !== '') {
        $v = $sharedStrings[(int) $v] ?? '';
    } elseif ($t === 'inlineStr') {
        $v = (string) $c->is->t;
    }

    $fields = str_getcsv($v);
    if (count($fields) < 10) {
        continue;
    }

    $rawRows[] = [
        'row_num'       => $rowNum,
        'nombre'        => cleanSpaces($fields[0]),
        'apellido'      => cleanSpaces($fields[1]),
        'dni_raw'       => cleanSpaces($fields[2]),
        'dni_norm'      => normalizeDni($fields[2]),
        'categoria'     => cleanSpaces($fields[3]),
        'asociacion'    => cleanSpaces($fields[4]),
        'federacion'    => cleanSpaces($fields[5]),
        'puntos'        => (int) trim($fields[6]),
        'estado'        => cleanSpaces($fields[7]) ?: 'Activo',
        'external_uid'  => trim($fields[8]),
        'membership_id' => trim($fields[9]),
    ];
}

echo "Filas leídas del Excel: " . count($rawRows) . "\n";

// ============================================================================
// 5. Enriquecimiento por UserId y deduplicación por RUT normalizado (o UserId)
// ============================================================================
// Paso A: indexar datos no vacíos por external_uid para rellenar filas con nombre vacío del mismo UserId
$uidMeta = [];
foreach ($rawRows as $r) {
    $uid = $r['external_uid'];
    if ($uid === '') {
        continue;
    }
    if (! isset($uidMeta[$uid])) {
        $uidMeta[$uid] = ['nombre' => '', 'apellido' => '', 'dni_raw' => '', 'dni_norm' => ''];
    }
    if ($uidMeta[$uid]['nombre'] === '' && $r['nombre'] !== '') {
        $uidMeta[$uid]['nombre'] = $r['nombre'];
    }
    if ($uidMeta[$uid]['apellido'] === '' && $r['apellido'] !== '') {
        $uidMeta[$uid]['apellido'] = $r['apellido'];
    }
    if ($uidMeta[$uid]['dni_norm'] === '' && $r['dni_norm'] !== '') {
        $uidMeta[$uid]['dni_raw']  = $r['dni_raw'];
        $uidMeta[$uid]['dni_norm'] = $r['dni_norm'];
    }
}

$players     = []; // key => player struct
$skippedRows = [];
$ignoredCats = ['', 'PruebaCat'];

foreach ($rawRows as $r) {
    $uid = $r['external_uid'];
    if ($r['nombre'] === '' && isset($uidMeta[$uid])) {
        $r['nombre'] = $uidMeta[$uid]['nombre'];
    }
    if ($r['apellido'] === '' && isset($uidMeta[$uid])) {
        $r['apellido'] = $uidMeta[$uid]['apellido'];
    }
    if ($r['dni_norm'] === '' && isset($uidMeta[$uid])) {
        $r['dni_raw']  = $uidMeta[$uid]['dni_raw'];
        $r['dni_norm'] = $uidMeta[$uid]['dni_norm'];
    }

    if ($r['nombre'] === '' && $r['apellido'] === '') {
        $skippedRows[] = $r;
        continue;
    }

    $candidateFull = trim(titleCase($r['nombre']) . ' ' . titleCase($r['apellido']));
    $candidateNorm = normalizeNameForCompare($candidateFull);
    // Omitir placeholders de sistema que no representan jugadores reales
    if ($candidateNorm === 'bye bye') {
        $skippedRows[] = $r;
        continue;
    }

    $dniIsValid = $r['dni_norm'] !== '' && ! isDummyDni($r['dni_norm']);
    if ($dniIsValid) {
        $dniKey = 'DNI:' . $r['dni_norm'];
        if (! isset($players[$dniKey]) || namesLookLikeSamePerson($players[$dniKey]['full_name'], $candidateFull)) {
            $dedupKey = $dniKey;
        } else {
            // Dos personas distintas con el mismo RUT digitado por error en el Excel: no fusionarlas
            $dedupKey = 'UID:' . ($uid !== '' ? $uid : md5($candidateNorm . '|' . $r['row_num']));
        }
    } else {
        $dedupKey = 'UID:' . ($uid !== '' ? $uid : md5($candidateNorm . '|' . $r['row_num']));
    }

    if (! isset($players[$dedupKey])) {
        $players[$dedupKey] = [
            'dedup_key'     => $dedupKey,
            'nombre'        => titleCase($r['nombre']),
            'apellido'      => titleCase($r['apellido']),
            'full_name'     => $candidateFull,
            'dni_raw'       => $dniIsValid ? $r['dni_raw'] : '',
            'dni_norm'      => $dniIsValid ? $r['dni_norm'] : '',
            'external_uids' => [],
            'categorias'    => [],
            'memberships'   => [],
        ];
    }

    if ($uid !== '') {
        $players[$dedupKey]['external_uids'][$uid] = true;
    }
    if (! in_array($r['categoria'], $ignoredCats, true)) {
        $players[$dedupKey]['categorias'][$r['categoria']] = true;
    }
    $players[$dedupKey]['memberships'][] = [
        'external_uid'  => $uid,
        'membership_id' => $r['membership_id'],
        'categoria'     => $r['categoria'],
        'asociacion'    => $r['asociacion'],
        'federacion'    => $r['federacion'],
        'puntos'        => $r['puntos'],
        'estado'        => $r['estado'],
    ];
}

// Recolectar catálogo único de categorías reales
$allCategories = [];
foreach ($players as $p) {
    foreach (array_keys($p['categorias']) as $cat) {
        $allCategories[$cat] = true;
    }
}
$categoryList = array_keys($allCategories);
sort($categoryList, SORT_NATURAL | SORT_FLAG_CASE);

echo "Jugadores únicos (deduplicados): " . count($players) . "\n";
echo "Filas omitidas (sin nombre/apellido): " . count($skippedRows) . "\n";
echo "Categorías de pádel detectadas: " . count($categoryList) . "\n";

// ============================================================================
// 6. Consultar catálogos base en BD (rol jugador, país Chile, emails y DNIs existentes)
// ============================================================================
$roleRow = $pdo->query("SELECT id FROM roles WHERE name = 'jugador' LIMIT 1")->fetch();
if (! $roleRow) {
    fwrite(STDERR, "[ERROR] No existe el rol 'jugador' en la tabla roles.\n");
    exit(1);
}
$jugadorRoleId = (int) $roleRow['id'];

$paisRow = $pdo->query("SELECT uuid FROM paises WHERE pais LIKE '%Chile%' LIMIT 1")->fetch();
$chileUuid = $paisRow ? (string) $paisRow['uuid'] : null;

// Emails y nombres existentes en users
$usedEmails = [];
$existingUserNames = [];
$existingByNormName = [];
foreach ($pdo->query("SELECT id, name, email FROM users") as $u) {
    $uidRow = (int) $u['id'];
    $usedEmails[mb_strtolower((string) $u['email'], 'UTF-8')] = $uidRow;
    $existingUserNames[$uidRow] = (string) $u['name'];
    $normN = normalizeNameForCompare((string) $u['name']);
    if ($normN !== '' && ! isset($existingByNormName[$normN])) {
        $existingByNormName[$normN] = $uidRow;
    }
}

// DNIs existentes en users_detalle (solo DNIs válidos, no dummy)
$existingByDni = [];
foreach ($pdo->query("SELECT user_id, documento FROM users_detalle WHERE documento IS NOT NULL AND documento != ''") as $d) {
    $norm = normalizeDni((string) $d['documento']);
    if ($norm !== '' && ! isDummyDni($norm)) {
        $existingByDni[$norm] = (int) $d['user_id'];
    }
}

// External UIDs ya importados previamente (si existe la tabla)
$existingByExtUid = [];
$tableCheck = $pdo->query("SHOW TABLES LIKE 'jugador_membresias_fepachi'")->fetch();
if ($tableCheck) {
    foreach ($pdo->query("SELECT DISTINCT external_user_id, user_id FROM jugador_membresias_fepachi") as $m) {
        $existingByExtUid[(string) $m['external_user_id']] = (int) $m['user_id'];
    }
}

// Categorías existentes en mod_gestion_categorias_listas (deporte = 'padel')
$existingCats = []; // lowercase titulo => uuid
foreach ($pdo->query("SELECT id, uuid, titulo FROM mod_gestion_categorias_listas WHERE deporte = 'padel'") as $c) {
    if (! empty($c['uuid'])) {
        $existingCats[mb_strtolower(trim((string) $c['titulo']), 'UTF-8')] = (string) $c['uuid'];
    }
}

// ============================================================================
// 7. Preparación de creación de tabla y ejecución (o simulación dry-run)
// ============================================================================
$passwordHash = password_hash('temporal1234', PASSWORD_BCRYPT);

$stats = [
    'users_created'        => 0,
    'users_reused'         => 0,
    'detalles_created'     => 0,
    'roles_assigned'       => 0,
    'categories_created'   => 0,
    'user_cats_linked'     => 0,
    'memberships_upserted' => 0,
];

$csvRows = [];

if (! $dryRun) {
    // Crear tabla de membresías FEPACHI si no existe (DDL fuera de transacción en MySQL/MariaDB)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS jugador_membresias_fepachi (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            external_user_id VARCHAR(100) NOT NULL,
            membership_id VARCHAR(100) NOT NULL,
            categoria VARCHAR(150) NULL,
            categoria_lista_uuid CHAR(36) NULL,
            asociacion VARCHAR(150) NULL,
            federacion VARCHAR(150) NULL,
            puntos INT NOT NULL DEFAULT 0,
            estado VARCHAR(50) NOT NULL DEFAULT 'Activo',
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_membership_id (membership_id),
            KEY idx_user_id (user_id),
            KEY idx_external_user_id (external_user_id),
            CONSTRAINT fk_jmf_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

// Preparar statements si no es dry-run
if (! $dryRun) {
    $pdo->beginTransaction();
}

try {
    // 7.1 Categorías de pádel
    $maxOrden = (int) $pdo->query("SELECT COALESCE(MAX(orden), 0) FROM mod_gestion_categorias_listas WHERE deporte = 'padel'")->fetchColumn();
    $stmtInsertCat = $dryRun ? null : $pdo->prepare(
        "INSERT INTO mod_gestion_categorias_listas (uuid, icono, titulo, subtitulo, deporte, orden, created_at, updated_at)
         VALUES (?, ?, ?, 'FEPACHI Pádel', 'padel', ?, NOW(), NOW())"
    );
    $catIcon = '<i class="ti ti-trophy text-primary" style="font-size: 2rem;"></i>';

    foreach ($categoryList as $catTitle) {
        $key = mb_strtolower($catTitle, 'UTF-8');
        if (! isset($existingCats[$key])) {
            $newCatUuid = Uuid::uuid4()->toString();
            $maxOrden++;
            if (! $dryRun) {
                $stmtInsertCat->execute([$newCatUuid, $catIcon, $catTitle, $maxOrden]);
            }
            $existingCats[$key] = $newCatUuid;
            $stats['categories_created']++;
        }
    }

    // 7.2 Statements para usuarios, detalles, roles, categorías y membresías
    $stmtInsertUser = $dryRun ? null : $pdo->prepare(
        "INSERT INTO users (uuid, pais_uuid, name, email, email_verified_at, password, created_at, updated_at)
         VALUES (?, ?, ?, ?, NOW(), ?, NOW(), NOW())"
    );
    $stmtCheckDetalle = $dryRun ? null : $pdo->prepare("SELECT id FROM users_detalle WHERE user_id = ? LIMIT 1");
    $stmtInsertDetalle = $dryRun ? null : $pdo->prepare(
        "INSERT INTO users_detalle (uuid, user_id, nacimiento, genero, idioma, documento, created_at, updated_at)
         VALUES (?, ?, NULL, ?, 'es-CL', ?, NOW(), NOW())"
    );
    $stmtInsertRole = $dryRun ? null : $pdo->prepare(
        "INSERT IGNORE INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)"
    );
    $stmtCheckUserCat = $dryRun ? null : $pdo->prepare(
        "SELECT id FROM user_categoria_lista WHERE user_id = ? AND categoria_lista_uuid = ? LIMIT 1"
    );
    $stmtInsertUserCat = $dryRun ? null : $pdo->prepare(
        "INSERT INTO user_categoria_lista (user_id, categoria_lista_uuid, created_at, updated_at)
         VALUES (?, ?, NOW(), NOW())"
    );
    $stmtUpsertMemb = $dryRun ? null : $pdo->prepare(
        "INSERT INTO jugador_membresias_fepachi
            (user_id, external_user_id, membership_id, categoria, categoria_lista_uuid, asociacion, federacion, puntos, estado, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
         ON DUPLICATE KEY UPDATE
            user_id = VALUES(user_id),
            categoria = VALUES(categoria),
            categoria_lista_uuid = VALUES(categoria_lista_uuid),
            asociacion = VALUES(asociacion),
            federacion = VALUES(federacion),
            puntos = VALUES(puntos),
            estado = VALUES(estado),
            updated_at = NOW()"
    );
    $stmtGetEmailById = $dryRun ? null : $pdo->prepare("SELECT email FROM users WHERE id = ? LIMIT 1");

    $fakeIdCounter = 100000;

    foreach ($players as $p) {
        // Buscar si el usuario ya existe (por external_uid previo o por DNI normalizado),
        // verificando que realmente corresponda a la misma persona (evita reutilizar fusiones previas por DNI dummy).
        $userId = null;
        foreach (array_keys($p['external_uids']) as $extUid) {
            if (isset($existingByExtUid[$extUid])) {
                $candId = $existingByExtUid[$extUid];
                $candName = $existingUserNames[$candId] ?? '';
                if ($candName !== '' && namesLookLikeSamePerson($candName, $p['full_name'])) {
                    $userId = $candId;
                    break;
                }
            }
        }
        if ($userId === null && $p['dni_norm'] !== '' && ! isDummyDni($p['dni_norm']) && isset($existingByDni[$p['dni_norm']])) {
            $candId = $existingByDni[$p['dni_norm']];
            $candName = $existingUserNames[$candId] ?? '';
            if ($candName !== '' && namesLookLikeSamePerson($candName, $p['full_name'])) {
                $userId = $candId;
            }
        }
        // Evitar duplicar "Por Confirmar" si ya existe en BD
        if ($userId === null && normalizeNameForCompare($p['full_name']) === 'por confirmar' && isset($existingByNormName['por confirmar'])) {
            $userId = $existingByNormName['por confirmar'];
        }

        $catsArray = array_keys($p['categorias']);
        $genero    = inferGenero($catsArray);

        if ($userId === null) {
            // Generar email único: primernombre.primerapellido@mavoo.fit
            $base = buildEmailBase($p['nombre'], $p['apellido'], $p['dedup_key']);
            $email = "{$base}@mavoo.fit";
            $suffix = 2;
            while (isset($usedEmails[$email])) {
                $email = "{$base}{$suffix}@mavoo.fit";
                $suffix++;
            }

            if (! $dryRun) {
                $userUuid = Uuid::uuid4()->toString();
                $stmtInsertUser->execute([$userUuid, $chileUuid, $p['full_name'], $email, $passwordHash]);
                $userId = (int) $pdo->lastInsertId();
            } else {
                $userId = ++$fakeIdCounter;
            }

            $usedEmails[$email] = $userId;
            $existingUserNames[$userId] = $p['full_name'];
            if ($p['dni_norm'] !== '' && ! isDummyDni($p['dni_norm'])) {
                $existingByDni[$p['dni_norm']] = $userId;
            }
            $stats['users_created']++;
        } else {
            if (! $dryRun) {
                $stmtGetEmailById->execute([$userId]);
                $email = (string) ($stmtGetEmailById->fetchColumn() ?: '');
            } else {
                $email = array_search($userId, $usedEmails, true) ?: 'existente';
            }
            $stats['users_reused']++;
        }

        // Registrar external_uids
        foreach (array_keys($p['external_uids']) as $extUid) {
            $existingByExtUid[$extUid] = $userId;
        }

        // users_detalle
        if (! $dryRun) {
            $stmtCheckDetalle->execute([$userId]);
            if (! $stmtCheckDetalle->fetch()) {
                $stmtInsertDetalle->execute([
                    Uuid::uuid4()->toString(),
                    $userId,
                    $genero,
                    $p['dni_raw'] !== '' ? $p['dni_raw'] : null,
                ]);
                $stats['detalles_created']++;
            }
        } else {
            $stats['detalles_created']++;
        }

        // Rol jugador
        if (! $dryRun) {
            $stmtInsertRole->execute([$jugadorRoleId, $userId]);
            $stats['roles_assigned'] += $stmtInsertRole->rowCount();
        } else {
            $stats['roles_assigned']++;
        }

        // Relación user_categoria_lista
        foreach ($catsArray as $catTitle) {
            $catUuid = $existingCats[mb_strtolower($catTitle, 'UTF-8')] ?? null;
            if (! $catUuid) {
                continue;
            }
            if (! $dryRun) {
                $stmtCheckUserCat->execute([$userId, $catUuid]);
                if (! $stmtCheckUserCat->fetch()) {
                    $stmtInsertUserCat->execute([$userId, $catUuid]);
                    $stats['user_cats_linked']++;
                }
            } else {
                $stats['user_cats_linked']++;
            }
        }

        // Membresías FEPACHI y puntos
        $puntosTotal = 0;
        foreach ($p['memberships'] as $m) {
            $puntosTotal += $m['puntos'];
            $catUuid = $m['categoria'] !== ''
                ? ($existingCats[mb_strtolower($m['categoria'], 'UTF-8')] ?? null)
                : null;
            if (! $dryRun) {
                $stmtUpsertMemb->execute([
                    $userId,
                    $m['external_uid'],
                    $m['membership_id'],
                    $m['categoria'] !== '' ? $m['categoria'] : null,
                    $catUuid,
                    $m['asociacion'] !== '' ? $m['asociacion'] : null,
                    $m['federacion'] !== '' ? $m['federacion'] : null,
                    $m['puntos'],
                    $m['estado'],
                ]);
            }
            $stats['memberships_upserted']++;
        }

        $csvRows[] = [
            $userId,
            $p['full_name'],
            $p['dni_raw'],
            $email,
            $genero ?? '',
            implode(' | ', $catsArray),
            $puntosTotal,
            count($p['memberships']),
        ];
    }

    if (! $dryRun) {
        $pdo->commit();
    }
} catch (Throwable $e) {
    if (! $dryRun && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "[ERROR] Transacción revertida: " . $e->getMessage() . "\n");
    exit(1);
}

// ============================================================================
// 8. Exportar CSV de credenciales si se solicitó
// ============================================================================
if ($exportCsv !== null && ! $dryRun) {
    $fp = fopen($exportCsv, 'wb');
    if ($fp !== false) {
        // BOM UTF-8 para Excel
        fwrite($fp, "\xEF\xBB\xBF");
        fputcsv($fp, ['user_id', 'nombre', 'documento', 'email', 'genero', 'categorias', 'puntos_total', 'membresias']);
        foreach ($csvRows as $r) {
            fputcsv($fp, $r);
        }
        fclose($fp);
        echo "CSV exportado en: {$exportCsv}\n";
    }
}

echo "-----------------------------------------------------------------\n";
echo "RESUMEN:\n";
foreach ($stats as $k => $v) {
    echo sprintf("  %-22s: %d\n", $k, $v);
}
if (! empty($skippedRows)) {
    echo "\nFilas omitidas por no tener nombre ni apellido:\n";
    foreach ($skippedRows as $sr) {
        echo "  Fila {$sr['row_num']} | UID={$sr['external_uid']} | MID={$sr['membership_id']} | Cat={$sr['categoria']}\n";
    }
}
echo "\nMuestra de primeros 10 emails generados:\n";
foreach (array_slice($csvRows, 0, 10) as $sample) {
    echo "  [{$sample[0]}] {$sample[1]} (RUT: {$sample[2]}) -> {$sample[3]} | Cats: {$sample[5]} | Pts: {$sample[6]}\n";
}
echo "=================================================================\n";
