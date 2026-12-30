<?php

declare(strict_types=1);

namespace Ligas\Service;

/**
 * InscripcionService
 *
 * Centraliza la generación de tokens públicos de inscripción (compatibles con
 * la tabla `auto_token`), el cálculo del estado de la ventana de inscripción y
 * la normalización/validación de documentos de identidad para el formulario
 * público de registro.
 */
class InscripcionService
{
    private const TOKEN_ALPHABET = [
        'x', '9', 'M', '-', 'K', '2', 'q', 'B', 'u', '_', 'P', '5', 'w', 'J', '1', 't',
        'Y', '0', 'g', 'R', '8', 'n', 'C', 'i', 'X', '4', 'L', 'b', 'v', 'A', 'e', 'F',
        '6', 'h', 'N', '3', 'S', 'd', 'p', 'T', 'y', 'r', 'U', 'f', 'z', 'W', 'G', 'Q',
        'I', 'c', 'O', 'j', 'D', 'l', 'V', 'E', 'H', 'a', 'k', 'Z', '7', 'm', 's', '8',
    ];

    /**
     * Genera un token único para `mod_eventos.inscripcion` replicando la
     * secuencia de `auto_token` ('registro') y verificando que no colisione
     * con ningún evento existente.
     */
    public static function generarTokenUnico(\PDO $pdo, string $seccion = 'registro'): string
    {
        $seccion = trim($seccion) !== '' ? trim($seccion) : 'defecto';

        $ultimo = null;
        $hasAutoToken = false;
        try {
            $stmtCheck = $pdo->query("SHOW TABLES LIKE 'auto_token'");
            $hasAutoToken = (bool) $stmtCheck->fetch(\PDO::FETCH_NUM);
            if ($hasAutoToken) {
                $stmtLast = $pdo->prepare('SELECT token FROM auto_token WHERE tipo = ? ORDER BY id DESC LIMIT 1');
                $stmtLast->execute([$seccion]);
                $val = $stmtLast->fetchColumn();
                if (is_string($val) && $val !== '') {
                    $ultimo = $val;
                } else {
                    $ultimo = 'xs9sM';
                    $stmtIns = $pdo->prepare(
                        'INSERT INTO auto_token (tipo, token, fecha, created_at, updated_at)
                         VALUES (?, ?, NOW(), NOW(), NOW())'
                    );
                    $stmtIns->execute([$seccion, $ultimo]);
                }
            }
        } catch (\Throwable $e) {
            $hasAutoToken = false;
        }

        if ($ultimo === null) {
            $ultimo = 'xs9sM';
        }

        $candidato = $ultimo;
        for ($intento = 0; $intento < 25; $intento++) {
            $candidato = self::avanzarToken($candidato);
            $stmtDup = $pdo->prepare('SELECT 1 FROM mod_eventos WHERE inscripcion = ? LIMIT 1');
            $stmtDup->execute([$candidato]);
            if (! $stmtDup->fetchColumn()) {
                if ($hasAutoToken) {
                    try {
                        $stmtUpd = $pdo->prepare(
                            'UPDATE auto_token SET token = ?, fecha = NOW(), updated_at = NOW() WHERE tipo = ?'
                        );
                        $stmtUpd->execute([$candidato, $seccion]);
                    } catch (\Throwable $e) {
                        // Continuar: la unicidad contra mod_eventos ya fue verificada
                    }
                }

                return $candidato;
            }
        }

        // Fallback criptográfico garantizado si hubiese alta contención
        do {
            $fallback = substr(strtr(base64_encode(random_bytes(6)), '+/', '-_'), 0, 8);
            $stmtDup = $pdo->prepare('SELECT 1 FROM mod_eventos WHERE inscripcion = ? LIMIT 1');
            $stmtDup->execute([$fallback]);
        } while ($stmtDup->fetchColumn());

        return $fallback;
    }

    private static function avanzarToken(string $ultimo): string
    {
        $clave = self::TOKEN_ALPHABET;
        $num = str_split($ultimo);
        $m = count($num) - 1;
        $incrementa = 'si';
        $id = '';

        for ($i = 0; isset($num[$m]); $i++) {
            $m = count($num) - 1 - (2 * $i);
            if (! isset($num[$m])) {
                continue;
            }
            if ($incrementa === 'si') {
                $pos = array_search($num[$m], $clave, true);
                $pos = $pos === false ? 0 : $pos + 1;
                if ($pos > 63) {
                    $id = $clave[random_int(0, 63)] . $clave[0] . $id;
                } else {
                    $incrementa = 'no';
                    $id = $clave[random_int(0, 63)] . $clave[$pos] . $id;
                }
            } else {
                $id = $clave[random_int(0, 63)] . $num[$m] . $id;
            }
        }

        if ($incrementa === 'si') {
            return $clave[0] . $id;
        }

        $trimmed = substr($id, 1);

        return $trimmed !== '' ? $trimmed : $clave[random_int(0, 63)] . substr(bin2hex(random_bytes(3)), 0, 5);
    }

    /**
     * Evalúa el estado de apertura de inscripciones según `inscripciones_inicio` y `inscripciones_cierre`.
     *
     * @return array{estado:string, inicio:?string, cierre:?string, inicio_iso:?string, cierre_iso:?string, mensaje:string}
     */
    public static function estadoVentanaInscripcion(?array $ajuste): array
    {
        $rawInicio = trim((string) ($ajuste['inscripciones_inicio'] ?? ''));
        $rawCierre = trim((string) ($ajuste['inscripciones_cierre'] ?? ''));

        if ($rawInicio === '' || $rawCierre === '') {
            return [
                'estado' => 'sin_fechas',
                'inicio' => null,
                'cierre' => null,
                'inicio_iso' => null,
                'cierre_iso' => null,
                'mensaje' => 'Las fechas de inscripción aún no han sido configuradas por la organización.',
            ];
        }

        $tsInicio = strtotime($rawInicio);
        $tsCierre = strtotime($rawCierre);
        if ($tsInicio === false || $tsCierre === false) {
            return [
                'estado' => 'sin_fechas',
                'inicio' => null,
                'cierre' => null,
                'inicio_iso' => null,
                'cierre_iso' => null,
                'mensaje' => 'Las fechas de inscripción no tienen un formato válido.',
            ];
        }

        $tz = new \DateTimeZone('America/Santiago');
        $dtInicio = (new \DateTimeImmutable('@' . $tsInicio))->setTimezone($tz);
        $dtCierre = (new \DateTimeImmutable('@' . $tsCierre))->setTimezone($tz);
        $now = time();

        if ($now < $tsInicio) {
            return [
                'estado' => 'pendiente',
                'inicio' => date('Y-m-d H:i:s', $tsInicio),
                'cierre' => date('Y-m-d H:i:s', $tsCierre),
                'inicio_iso' => $dtInicio->format(\DateTimeInterface::ATOM),
                'cierre_iso' => $dtCierre->format(\DateTimeInterface::ATOM),
                'mensaje' => 'Las inscripciones abrirán el ' . $dtInicio->format('d/m/Y H:i') . '.',
            ];
        }

        if ($now > $tsCierre) {
            return [
                'estado' => 'cerrado',
                'inicio' => date('Y-m-d H:i:s', $tsInicio),
                'cierre' => date('Y-m-d H:i:s', $tsCierre),
                'inicio_iso' => $dtInicio->format(\DateTimeInterface::ATOM),
                'cierre_iso' => $dtCierre->format(\DateTimeInterface::ATOM),
                'mensaje' => 'El proceso de inscripción cerró el ' . $dtCierre->format('d/m/Y H:i') . '.',
            ];
        }

        return [
            'estado' => 'abierto',
            'inicio' => date('Y-m-d H:i:s', $tsInicio),
            'cierre' => date('Y-m-d H:i:s', $tsCierre),
            'inicio_iso' => $dtInicio->format(\DateTimeInterface::ATOM),
            'cierre_iso' => $dtCierre->format(\DateTimeInterface::ATOM),
            'mensaje' => 'Inscripciones abiertas hasta el ' . $dtCierre->format('d/m/Y H:i') . '.',
        ];
    }

    /**
     * Limpia y valida documento según sigla del país ('cl' valida formato RUT).
     * Devuelve el documento limpio comparable contra `users_detalle.documento`.
     *
     * @return array{valido:bool, documento:string, sin_guion:string, error:string}
     */
    public static function validarDocumento(?string $paisSigla, string $documento): array
    {
        $sigla = strtolower(trim((string) $paisSigla));
        $raw = trim($documento);
        if ($raw === '') {
            return ['valido' => false, 'documento' => '', 'sin_guion' => '', 'error' => 'El documento es obligatorio.'];
        }

        if ($sigla === 'cl') {
            $clean = strtoupper(preg_replace('/[^0-9kK]/', '', $raw) ?? '');
            if (strlen($clean) < 7 || strlen($clean) > 10) {
                return ['valido' => false, 'documento' => '', 'sin_guion' => '', 'error' => 'RUT chileno inválido (ingresa cuerpo y dígito verificador, ej: 12.345.678-9).'];
            }

            $cuerpo = substr($clean, 0, -1);
            $dv = substr($clean, -1);
            if (! ctype_digit($cuerpo)) {
                return ['valido' => false, 'documento' => '', 'sin_guion' => '', 'error' => 'RUT chileno inválido.'];
            }

            // Verificar dígito verificador Módulo 11 si viene con guión o formato completo
            $suma = 0;
            $mult = 2;
            for ($i = strlen($cuerpo) - 1; $i >= 0; $i--) {
                $suma += (int) $cuerpo[$i] * $mult;
                $mult = $mult === 7 ? 2 : $mult + 1;
            }
            $resto = 11 - ($suma % 11);
            $dvEsperado = $resto === 11 ? '0' : ($resto === 10 ? 'K' : (string) $resto);

            if ($dv !== $dvEsperado) {
                return ['valido' => false, 'documento' => '', 'sin_guion' => '', 'error' => 'El dígito verificador del RUT no coincide.'];
            }

            return [
                'valido' => true,
                'documento' => $cuerpo . '-' . $dv,
                'sin_guion' => $cuerpo,
                'error' => '',
            ];
        }

        $clean = strtoupper(preg_replace('/[^A-Za-z0-9\-]/', '', $raw) ?? '');
        if (strlen($clean) < 5) {
            return ['valido' => false, 'documento' => '', 'sin_guion' => '', 'error' => 'Documento inválido (mínimo 5 caracteres).'];
        }

        return [
            'valido' => true,
            'documento' => $clean,
            'sin_guion' => str_replace('-', '', $clean),
            'error' => '',
        ];
    }

    /**
     * Construye la URL absoluta del formulario público respetando HTTPS detrás de reverse proxy.
     */
    public static function buildPublicUrl(string $path): string
    {
        $path = '/' . ltrim($path, '/');
        $host = trim((string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? ($_SERVER['HTTP_HOST'] ?? '')));
        if ($host === '') {
            return $path;
        }
        $forwardedProto = strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
        $httpsOn = (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || $forwardedProto === 'https'
            || str_contains($host, 'mavoo.fit');
        $scheme = $httpsOn ? 'https' : 'http';

        return $scheme . '://' . $host . $path;
    }

    /**
     * Genera un enlace directo de WhatsApp (wa.me) con mensaje listo para difundir.
     */
    public static function buildWhatsAppShareUrl(string $tituloEvento, string $urlRegistro): string
    {
        $titulo = trim($tituloEvento) !== '' ? trim($tituloEvento) : 'nuestro torneo';
        $texto = "¡Inscripciones abiertas para {$titulo}!\nInscríbete aquí: {$urlRegistro}";

        return 'https://wa.me/?text=' . rawurlencode($texto);
    }

    /**
     * Devuelve metadata de presentación (estado, badge, URL y enlace WhatsApp) para compartir el formulario.
     *
     * @return array{url:string, whatsapp_url:string, estado:string, badge_class:string, badge_text:string, mensaje:string}
     */
    public static function resumenCompartir(?array $evento, ?array $ajuste, string $urlRegistro): array
    {
        $ventana = self::estadoVentanaInscripcion($ajuste);
        $estado = $ventana['estado'];
        $badgeClass = match ($estado) {
            'abierto' => 'bg-success',
            'pendiente' => 'bg-warning text-dark',
            'cerrado' => 'bg-danger',
            default => 'bg-secondary',
        };
        $badgeText = match ($estado) {
            'abierto' => 'Inscripciones abiertas',
            'pendiente' => 'Próximas a abrir',
            'cerrado' => 'Inscripciones cerradas',
            default => 'Faltan fechas de inscripción',
        };
        $titulo = trim((string) ($ajuste['nombre_evento'] ?? ($evento['titulo'] ?? 'Torneo Mavoo')));

        return [
            'url' => $urlRegistro,
            'whatsapp_url' => $urlRegistro !== '' ? self::buildWhatsAppShareUrl($titulo, $urlRegistro) : '',
            'estado' => $estado,
            'badge_class' => $badgeClass,
            'badge_text' => $badgeText,
            'mensaje' => $ventana['mensaje'],
        ];
    }

    /**
     * Garantiza de forma idempotente que `mod_gestion_ajustes` tenga `link_pago` y `pago_obligatorio`.
     */
    public static function ensureAjustesPagoSchema(\PDO $pdo): void
    {
        static $verified = false;
        if ($verified) {
            return;
        }
        try {
            $col = $pdo->query("SHOW COLUMNS FROM mod_gestion_ajustes LIKE 'link_pago'")->fetch(\PDO::FETCH_ASSOC);
            if (! $col) {
                $pdo->exec(
                    'ALTER TABLE mod_gestion_ajustes
                     ADD COLUMN link_pago VARCHAR(500) NULL AFTER valor_inscripcion,
                     ADD COLUMN pago_obligatorio TINYINT(1) NOT NULL DEFAULT 1 AFTER link_pago'
                );
            }
            $verified = true;
        } catch (\Throwable $e) {
            // Si falta privilegio DDL o ya existe por concurrencia, continuar sin interrumpir
            $verified = true;
        }
    }

    /**
     * Resuelve el enlace de pago oficial desde `link_pago` o, como respaldo, detectándolo en `descripcion_evento`.
     */
    public static function resolverLinkPago(?array $ajuste): ?string
    {
        $directo = trim((string) ($ajuste['link_pago'] ?? ''));
        if ($directo !== '' && preg_match('#^https?://#i', $directo)) {
            return $directo;
        }

        $desc = html_entity_decode(strip_tags((string) ($ajuste['descripcion_evento'] ?? '')), ENT_QUOTES, 'UTF-8');
        if ($desc !== '' && preg_match('#https?://(?:[^\s<>"\']*?(?:mpago\.la|mercadopago\.|flow\.cl|webpay|khipu|stripe\.com|pagos?\.)[^\s<>"\']*)#i', $desc, $m)) {
            return rtrim($m[0], '.,;)]');
        }

        return null;
    }

    /**
     * Indica si el torneo exige confirmar el pago antes de completar la inscripción.
     */
    public static function esPagoObligatorio(?array $ajuste): bool
    {
        if (self::resolverLinkPago($ajuste) === null) {
            return false;
        }
        if (! isset($ajuste['pago_obligatorio'])) {
            return true;
        }

        return (int) $ajuste['pago_obligatorio'] === 1;
    }

    /**
     * Garantiza de forma idempotente la tabla persistente `mod_gestion_afiches` en MariaDB.
     */
    public static function ensureAfichesSchema(\PDO $pdo): void
    {
        static $verified = false;
        if ($verified) {
            return;
        }
        try {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS mod_gestion_afiches (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    uuid CHAR(36) NOT NULL UNIQUE,
                    evento_id BIGINT UNSIGNED NOT NULL,
                    mime_type VARCHAR(100) NOT NULL,
                    filename VARCHAR(255) NOT NULL,
                    size_bytes INT UNSIGNED NOT NULL,
                    data MEDIUMBLOB NOT NULL,
                    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_afiche_evento (evento_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            $verified = true;
        } catch (\Throwable $e) {
            $verified = true;
        }
    }

    /**
     * Procesa y persiste en BD un flyer subido vía <input type="file" name="filepond">
     * o mediante JSON base64 de FilePond. Devuelve metadata o null si no se adjuntó archivo.
     * Lanza \RuntimeException con mensaje en español si el archivo supera límite o tiene formato inválido.
     *
     * @return array{uuid:string, url:string, mime_type:string, size_bytes:int, filename:string}|null
     */
    public static function guardarAficheDesdeRequest(\PDO $pdo, int $eventoId, array $filesData, array $postData = []): ?array
    {
        $binary = null;
        $origName = 'flyer.jpg';

        $fileEntry = $filesData['filepond'] ?? ($_FILES['filepond'] ?? null);
        if (is_array($fileEntry) && isset($fileEntry['error'])) {
            $errCode = (int) $fileEntry['error'];
            if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
                throw new \RuntimeException('El flyer excede el tamaño máximo permitido (12 MB).');
            }
            if ($errCode !== UPLOAD_ERR_NO_FILE) {
                if ($errCode !== UPLOAD_ERR_OK) {
                    throw new \RuntimeException('Error al recibir el archivo del flyer (código ' . $errCode . ').');
                }
                $tmpPath = (string) ($fileEntry['tmp_name'] ?? '');
                if ($tmpPath !== '' && is_file($tmpPath)) {
                    $binary = @file_get_contents($tmpPath);
                    $origName = basename((string) ($fileEntry['name'] ?? 'flyer.jpg'));
                }
            }
        }

        // Respaldo si el frontend enviara JSON base64 (FilePondPluginFileEncode)
        if ($binary === null && is_string($postData['filepond'] ?? null) && trim($postData['filepond']) !== '') {
            $decoded = json_decode($postData['filepond'], true);
            if (is_array($decoded) && ! empty($decoded['data'])) {
                $rawB64 = (string) $decoded['data'];
                if (str_contains($rawB64, ',')) {
                    $rawB64 = explode(',', $rawB64, 2)[1];
                }
                $b = base64_decode($rawB64, true);
                if ($b !== false && $b !== '') {
                    $binary = $b;
                    $origName = basename((string) ($decoded['name'] ?? 'flyer.jpg'));
                }
            }
        }

        if ($binary === null || $binary === '') {
            return null;
        }

        $maxBytes = 12 * 1024 * 1024;
        $size = strlen($binary);
        if ($size > $maxBytes) {
            throw new \RuntimeException('El flyer pesa más de 12 MB. Comprímelo un poco antes de subirlo.');
        }

        $mime = '';
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $mime = (string) finfo_buffer($finfo, $binary);
                finfo_close($finfo);
            }
        }
        $allowedMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        if (! in_array($mime, $allowedMimes, true)) {
            throw new \RuntimeException('Formato de flyer no válido. Solo se permiten imágenes PNG, JPG, GIF o WEBP.');
        }

        self::ensureAfichesSchema($pdo);
        $uuid = \Ramsey\Uuid\Uuid::uuid4()->toString();
        $safeFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', $origName) ?: 'flyer.jpg';

        $stmt = $pdo->prepare(
            'INSERT INTO mod_gestion_afiches (uuid, evento_id, mime_type, filename, size_bytes, data, created_at)
             VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
        );
        $stmt->execute([$uuid, $eventoId, $mime, mb_substr($safeFilename, 0, 200, 'UTF-8'), $size, $binary]);

        return [
            'uuid' => $uuid,
            'url' => '/afiche/' . $uuid,
            'mime_type' => $mime,
            'size_bytes' => $size,
            'filename' => $safeFilename,
        ];
    }
}
