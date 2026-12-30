<?php

declare(strict_types=1);

namespace Ligas\Service;

/**
 * MailerService
 *
 * Servicio de correo electrónico para Mavoo Gestión usando exactamente el mismo
 * esquema SMTP de Mavoo (Maileroo SMTP con STARTTLS vía stream_socket_client),
 * sin requerir dependencias externas en Composer.
 */
class MailerService
{
    private string $smtpHost;

    private int $smtpPort;

    private string $smtpUser;

    private string $smtpPass;

    private string $senderEmail;

    private string $senderName;

    /** @var callable|null */
    private $transport;

    public function __construct(array $config = [], ?callable $transport = null)
    {
        $mail = $config['mail_config'] ?? [];
        $this->smtpHost = (string) ($mail['smtp_host'] ?? (getenv('MAIL_SMTP_HOST') ?: 'smtp.maileroo.com'));
        $this->smtpPort = (int) ($mail['smtp_port'] ?? (getenv('MAIL_SMTP_PORT') ?: 587));
        $this->smtpUser = (string) ($mail['mail_smtp_user'] ?? (getenv('MAIL_SMTP_USER') ?: 'no-reply@mavoo.fit'));
        $this->smtpPass = (string) ($mail['mail_smtp_key'] ?? (getenv('MAIL_SMTP_KEY') ?: ''));
        $this->senderEmail = (string) ($mail['sender_email'] ?? (getenv('MAIL_FROM_ADDRESS') ?: $this->smtpUser));
        $this->senderName = (string) ($mail['sender_name'] ?? (getenv('MAIL_FROM_NAME') ?: 'Mavoo Gestión'));
        $this->transport = $transport;
    }

    public function isConfigured(): bool
    {
        return $this->transport !== null || ($this->smtpUser !== '' && $this->smtpPass !== '');
    }

    /**
     * Envía confirmación al(los) jugador(es) y al organizador sin propagar excepciones fuera de este método.
     *
     * @return array{enviados:array<int,string>, errores:array<int,string>}
     */
    public function enviarConfirmacionesInscripcion(array $context): array
    {
        $enviados = [];
        $errores = [];

        $eventoTitulo = (string) ($context['evento_titulo'] ?? 'Torneo Mavoo');
        $categoriaNombre = (string) ($context['categoria_nombre'] ?? 'Categoría');
        $jugadores = (array) ($context['jugadores'] ?? []);
        $correoAdmin = trim((string) ($context['correo_admin'] ?? ''));

        // 1. Correos a jugadores inscritos
        $htmlJugador = $this->buildJugadorInscripcionHtml($context);
        $subjectJugador = '✅ Tu Inscripción en: ' . $eventoTitulo . ' (' . $categoriaNombre . ')';
        $destinosJugadores = [];

        foreach ($jugadores as $j) {
            $email = strtolower(trim((string) ($j['correo'] ?? '')));
            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL) || isset($destinosJugadores[$email])) {
                continue;
            }
            $destinosJugadores[$email] = (string) ($j['nombre'] ?? 'Deportista');
        }

        foreach ($destinosJugadores as $email => $nombre) {
            try {
                $this->sendHtmlEmail($email, $nombre, $subjectJugador, $htmlJugador);
                $enviados[] = $email;
            } catch (\Throwable $e) {
                $errores[] = $email . ': ' . $e->getMessage();
                error_log('[MailerService] Error enviando a jugador ' . $email . ': ' . $e->getMessage());
            }
        }

        // 2. Correo al organizador / administración del torneo
        if ($correoAdmin !== '' && filter_var($correoAdmin, FILTER_VALIDATE_EMAIL)) {
            $htmlAdmin = $this->buildAdminInscripcionHtml($context);
            $subjectAdmin = '✅ NUEVA INSCRIPCIÓN: ' . $categoriaNombre . ' - ' . $eventoTitulo;
            try {
                $this->sendHtmlEmail($correoAdmin, 'Organización ' . $eventoTitulo, $subjectAdmin, $htmlAdmin);
                $enviados[] = $correoAdmin;
            } catch (\Throwable $e) {
                $errores[] = $correoAdmin . ': ' . $e->getMessage();
                error_log('[MailerService] Error enviando a admin ' . $correoAdmin . ': ' . $e->getMessage());
            }
        }

        return ['enviados' => $enviados, 'errores' => $errores];
    }

    public function sendHtmlEmail(string $toEmail, string $toName, string $subject, string $htmlBody): void
    {
        $toEmail = trim(preg_replace('/[\r\n]+/', '', $toEmail) ?? '');
        $toName = trim(preg_replace('/[\r\n]+/', ' ', $toName) ?? '');
        $subject = trim(preg_replace('/[\r\n]+/', ' ', $subject) ?? '');

        if ($this->transport !== null) {
            ($this->transport)($toEmail, $toName, $subject, $htmlBody);

            return;
        }

        if ($this->smtpUser === '' || $this->smtpPass === '') {
            error_log("[MailerService] SMTP no configurado (falta MAIL_SMTP_KEY). Omitido envío a {$toEmail} | {$subject}");
            throw new \RuntimeException('SMTP no configurado (falta MAIL_SMTP_KEY)');
        }

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            "tcp://{$this->smtpHost}:{$this->smtpPort}",
            $errno,
            $errstr,
            15
        );
        if (! $socket) {
            throw new \RuntimeException("No se pudo conectar al servidor SMTP ({$this->smtpHost}:{$this->smtpPort}): {$errstr} ({$errno})");
        }

        stream_set_timeout($socket, 15);

        $read = static function () use ($socket): string {
            $response = '';
            while ($line = fgets($socket, 512)) {
                $response .= $line;
                if (substr($line, 3, 1) === ' ') {
                    break;
                }
            }

            return $response;
        };

        $send = static function (string $cmd) use ($socket, $read): string {
            fwrite($socket, $cmd . "\r\n");

            return $read();
        };

        $expect = static function (string $reply, string ...$codes) use ($socket): void {
            foreach ($codes as $code) {
                if (strncmp($reply, $code, 3) === 0) {
                    return;
                }
            }
            fclose($socket);
            throw new \RuntimeException('Respuesta SMTP inesperada: ' . trim(substr($reply, 0, 140)));
        };

        $expect($read(), '220');
        $expect($send('EHLO mavoo.fit'), '250');
        $expect($send('STARTTLS'), '220');

        $tls = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if ($tls !== true) {
            fclose($socket);
            throw new \RuntimeException('No se pudo negociar TLS con el servidor SMTP');
        }

        $expect($send('EHLO mavoo.fit'), '250');
        $expect($send('AUTH LOGIN'), '334');
        $expect($send(base64_encode($this->smtpUser)), '334');
        $expect($send(base64_encode($this->smtpPass)), '235');
        $expect($send("MAIL FROM:<{$this->senderEmail}>"), '250');
        $expect($send("RCPT TO:<{$toEmail}>"), '250', '251');
        $expect($send('DATA'), '354');

        // Normalizar saltos de línea CRLF y aplicar dot-stuffing RFC 5321
        $bodyNorm = str_replace(["\r\n", "\r"], "\n", $htmlBody);
        $bodyNorm = str_replace("\n", "\r\n", $bodyNorm);
        $bodyNorm = preg_replace('/^\./m', '..', $bodyNorm) ?? $bodyNorm;

        $encodedFromName = '=?UTF-8?B?' . base64_encode($this->senderName) . '?=';
        $encodedToName = '=?UTF-8?B?' . base64_encode($toName ?: $toEmail) . '?=';
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

        $rawMessage = implode("\r\n", [
            "From: {$encodedFromName} <{$this->senderEmail}>",
            "To: {$encodedToName} <{$toEmail}>",
            "Subject: {$encodedSubject}",
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'X-Mailer: Mavoo-Gestion-PHP',
            '',
            $bodyNorm,
            '.',
        ]);

        $expect($send($rawMessage), '250');
        $send('QUIT');
        fclose($socket);
    }

    public function buildJugadorInscripcionHtml(array $data): string
    {
        $eventoTitulo = htmlspecialchars((string) ($data['evento_titulo'] ?? 'Torneo Mavoo'), ENT_QUOTES, 'UTF-8');
        $categoriaNombre = htmlspecialchars((string) ($data['categoria_nombre'] ?? 'Categoría'), ENT_QUOTES, 'UTF-8');
        $orden = (int) ($data['orden'] ?? 1);
        $jugadores = (array) ($data['jugadores'] ?? []);
        $valorNum = is_numeric($data['valor_inscripcion'] ?? null) ? (float) $data['valor_inscripcion'] : 0.0;
        $linkPago = trim((string) ($data['link_pago'] ?? ''));
        $comprobante = trim((string) ($data['comprobante_pago'] ?? ''));
        $mensajeHtml = trim((string) ($data['descripcion_evento'] ?? ''));
        $mensajeSafe = $mensajeHtml !== '' ? strip_tags($mensajeHtml, '<p><br><strong><em><ul><ol><li><b><i><a>') : '';

        $jugadoresHtml = '';
        foreach ($jugadores as $idx => $j) {
            $num = $idx + 1;
            $mod = ($j['modalidad'] ?? '') === 'hombre' ? 'Varón' : 'Dama';
            $nombre = htmlspecialchars((string) ($j['nombre'] ?? ''), ENT_QUOTES, 'UTF-8');
            $correo = htmlspecialchars((string) ($j['correo'] ?? ''), ENT_QUOTES, 'UTF-8');
            $tel = htmlspecialchars((string) (($j['telefono'] ?? '') !== '' ? $j['telefono'] : 'N/A'), ENT_QUOTES, 'UTF-8');
            $doc = htmlspecialchars((string) ($j['documento'] ?? 'N/A'), ENT_QUOTES, 'UTF-8');
            $jugadoresHtml .= <<<HTML
            <div style="flex:1 1 45%; min-width:220px; margin-bottom:12px;">
                <strong style="display:block; margin-bottom:4px; color:#004bb8;">Jugador {$num} ({$mod})</strong>
                Nombre: {$nombre}<br>
                Documento: {$doc}<br>
                Email: <a href="mailto:{$correo}" style="color:#0165ef; text-decoration:none;">{$correo}</a><br>
                Teléfono: {$tel}
            </div>
HTML;
        }

        $pagoHtml = '';
        if ($linkPago !== '' || $valorNum > 0) {
            $valorTexto = $valorNum > 0 ? '$' . number_format($valorNum, 0, ',', '.') : 'Ver detalle en portal de pago';
            $compHtml = $comprobante !== '' ? '<p style="margin:6px 0 0; font-size:14px;"><strong>Comprobante / Referencia:</strong> ' . htmlspecialchars($comprobante, ENT_QUOTES, 'UTF-8') . '</p>' : '';
            $btnPago = $linkPago !== ''
                ? '<div style="margin-top:12px;"><a href="' . htmlspecialchars($linkPago, ENT_QUOTES, 'UTF-8') . '" target="_blank" style="display:inline-block; background:#009ee3; color:#ffffff; text-decoration:none; font-weight:700; padding:11px 22px; border-radius:8px;">💳 Ir al Enlace de Pago</a></div>'
                : '';
            $pagoHtml = <<<HTML
            <div style="background:#fffbeb; border:1px solid #fde68a; border-left:5px solid #f59e0b; padding:16px; border-radius:8px; margin-top:20px;">
                <p style="margin:0; font-size:15px;"><strong>💳 Información de Pago ({$valorTexto}):</strong></p>
                {$compHtml}
                {$btnPago}
            </div>
HTML;
        }

        $aficheUrl = trim((string) ($data['afiche_url'] ?? ''));
        $aficheHtml = '';
        if ($aficheUrl !== '' && preg_match('#^https?://#i', $aficheUrl)) {
            $safeAfiche = htmlspecialchars($aficheUrl, ENT_QUOTES, 'UTF-8');
            $aficheHtml = '<div style="margin-bottom:20px; text-align:center;"><a href="' . $safeAfiche . '" target="_blank" rel="noopener"><img src="' . $safeAfiche . '" alt="Afiche oficial del torneo" style="max-width:100%; max-height:320px; border-radius:10px; border:1px solid #e2e8f0; display:inline-block;"></a></div>';
        }

        $customBlock = $mensajeSafe !== ''
            ? '<div style="margin-top:24px; padding:20px; border:2px dashed #0165ef; border-radius:10px; background-color:#fff9e6;"><h3 style="margin-top:0; color:#0165ef;">📢 Información del Torneo</h3>' . $mensajeSafe . '</div>'
            : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="es">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"></head>
<body style="font-family:'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color:#f4f4f4; margin:0; padding:20px;">
    <div style="max-width:600px; margin:0 auto; background-color:#ffffff; border-radius:12px; box-shadow:0 4px 12px rgba(0,0,0,0.1); overflow:hidden; border:1px solid #e0e0e0;">
        <div style="background:linear-gradient(135deg, #0165ef 0%, #004bb8 100%); color:#ffffff; padding:28px; text-align:center;">
            <h1 style="margin:0; font-size:25px;">🎉 ¡Inscripción Realizada!</h1>
        </div>
        <div style="padding:28px; line-height:1.6; color:#333333;">
            <p style="font-size:17px; text-align:center; font-weight:600; color:#16a34a; margin:0 0 22px;">
                ¡Tu inscripción ha sido registrada exitosamente!
            </p>
            {$aficheHtml}
            <div style="background-color:#f0f7ff; border-left:5px solid #ceff00; padding:15px; margin-bottom:20px; border-radius:6px;">
                <p style="margin:4px 0;"><strong>Torneo:</strong> {$eventoTitulo}</p>
                <p style="margin:4px 0;"><strong>Categoría:</strong> {$categoriaNombre}</p>
                <p style="margin:4px 0;"><strong>N° de inscripción:</strong> #{$orden}</p>
            </div>
            <div style="border:1px solid #e6f0ff; padding:18px; border-radius:8px; background-color:#f8fbff;">
                <h3 style="color:#0165ef; margin-top:0; margin-bottom:14px; border-bottom:1px dotted #d0d7de; padding-bottom:6px;">👥 Datos Inscritos</h3>
                <div style="display:flex; gap:18px; flex-wrap:wrap;">
                    {$jugadoresHtml}
                </div>
            </div>
            {$pagoHtml}
            {$customBlock}
        </div>
        <div style="text-align:center; padding:18px; font-size:12px; color:#888; border-top:1px solid #eeeeee;">
            <p style="margin:0;">Este es un correo automático enviado por Mavoo Gestión. Por favor no respondas a este mensaje.</p>
        </div>
    </div>
</body>
</html>
HTML;
    }

    public function buildAdminInscripcionHtml(array $data): string
    {
        $eventoTitulo = htmlspecialchars((string) ($data['evento_titulo'] ?? 'Torneo Mavoo'), ENT_QUOTES, 'UTF-8');
        $categoriaNombre = htmlspecialchars((string) ($data['categoria_nombre'] ?? 'Categoría'), ENT_QUOTES, 'UTF-8');
        $totalInscritos = (int) ($data['total_inscritos'] ?? 1);
        $cuposDisponibles = $data['cupos_disponibles'] ?? 'Sin Límite';
        $jugadores = (array) ($data['jugadores'] ?? []);
        $nominaActual = (array) ($data['nomina_actual'] ?? []);
        $linkPago = trim((string) ($data['link_pago'] ?? ''));
        $comprobante = trim((string) ($data['comprobante_pago'] ?? ''));
        $pagoConfirmado = ! empty($data['pago_confirmado']);

        $cuposHtml = $cuposDisponibles === 'Sin Límite'
            ? '<span style="font-size:32px; font-weight:700; color:#28a745; display:block;">∞</span>'
            : '<span style="font-size:32px; font-weight:700; color:' . ((int) $cuposDisponibles < 5 ? '#dc3545' : '#0165ef') . '; display:block;">' . (int) $cuposDisponibles . '</span>';

        $jugadoresBoxes = '';
        foreach ($jugadores as $idx => $j) {
            $num = $idx + 1;
            $mod = ($j['modalidad'] ?? '') === 'hombre' ? 'Varón' : 'Dama';
            $nombre = htmlspecialchars((string) ($j['nombre'] ?? ''), ENT_QUOTES, 'UTF-8');
            $correo = htmlspecialchars((string) ($j['correo'] ?? ''), ENT_QUOTES, 'UTF-8');
            $tel = htmlspecialchars((string) (($j['telefono'] ?? '') !== '' ? $j['telefono'] : 'N/A'), ENT_QUOTES, 'UTF-8');
            $doc = htmlspecialchars((string) ($j['documento'] ?? 'N/A'), ENT_QUOTES, 'UTF-8');
            $jugadoresBoxes .= <<<HTML
            <div style="border:2px solid #e6f0ff; padding:16px; margin-bottom:14px; border-radius:10px; background:#f8fbff;">
                <h3 style="margin:0 0 8px; color:#0165ef; font-size:16px;">🏆 Jugador {$num} ({$mod})</h3>
                <p style="margin:4px 0;"><strong>Nombre:</strong> {$nombre}</p>
                <p style="margin:4px 0;"><strong>Email:</strong> <a href="mailto:{$correo}" style="color:#0165ef;">{$correo}</a></p>
                <p style="margin:4px 0;"><strong>Teléfono:</strong> {$tel}</p>
                <p style="margin:4px 0;"><strong>Documento:</strong> {$doc}</p>
            </div>
HTML;
        }

        $pagoAdminHtml = '';
        if ($linkPago !== '' || $comprobante !== '') {
            $estadoPagoTxt = $pagoConfirmado ? 'Confirmado por el participante al inscribirse' : 'Pendiente / Por validar';
            $compTxt = $comprobante !== '' ? htmlspecialchars($comprobante, ENT_QUOTES, 'UTF-8') : 'No ingresado';
            $pagoAdminHtml = <<<HTML
            <div style="background:#ecfdf5; border-left:5px solid #10b981; padding:14px; border-radius:8px; margin-bottom:18px;">
                <p style="margin:0 0 4px;"><strong>💳 Estado de pago:</strong> {$estadoPagoTxt}</p>
                <p style="margin:0;"><strong>Comprobante / Referencia:</strong> {$compTxt}</p>
            </div>
HTML;
        }

        $filasTabla = '';
        foreach ($nominaActual as $nomItem) {
            $ord = (int) ($nomItem['orden'] ?? 0);
            $dets = (array) ($nomItem['detalles'] ?? []);
            $d1 = $dets[0] ?? null;
            $d2 = $dets[1] ?? null;
            $c1 = $d1 ? '<strong>' . htmlspecialchars((string) ($d1['name'] ?? ''), ENT_QUOTES, 'UTF-8') . '</strong><br><small style="color:#666;">Doc: ' . htmlspecialchars((string) ($d1['documento'] ?? 'N/A'), ENT_QUOTES, 'UTF-8') . '</small>' : '';
            $c2 = $d2 ? '<strong>' . htmlspecialchars((string) ($d2['name'] ?? ''), ENT_QUOTES, 'UTF-8') . '</strong><br><small style="color:#666;">Doc: ' . htmlspecialchars((string) ($d2['documento'] ?? 'N/A'), ENT_QUOTES, 'UTF-8') . '</small>' : '';
            $filasTabla .= "<tr><td style=\"padding:10px; text-align:center; font-weight:700; color:#0165ef; background:#f0f7ff; border-bottom:1px solid #e6f0ff;\">#{$ord}</td><td style=\"padding:10px; border-bottom:1px solid #e6f0ff;\">{$c1}</td><td style=\"padding:10px; border-bottom:1px solid #e6f0ff;\">{$c2}</td></tr>";
        }

        $tablaHtml = $filasTabla !== '' ? <<<HTML
            <h3 style="color:#004bb8; margin-top:24px;">📋 Nómina Actualizada de la Categoría</h3>
            <table style="width:100%; border-collapse:collapse; background:#ffffff; border:1px solid #e6f0ff;">
                <thead>
                    <tr style="background:#0165ef; color:#ffffff;">
                        <th style="padding:10px; width:60px;">Orden</th>
                        <th style="padding:10px; text-align:left;">Jugador 1</th>
                        <th style="padding:10px; text-align:left;">Jugador 2</th>
                    </tr>
                </thead>
                <tbody>{$filasTabla}</tbody>
            </table>
HTML : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="es">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"></head>
<body style="font-family:'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background:#f4f6fb; margin:0; padding:20px;">
    <div style="max-width:650px; margin:0 auto; background-color:#ffffff; border-radius:14px; box-shadow:0 8px 28px rgba(0,0,0,0.12); overflow:hidden;">
        <div style="background:linear-gradient(135deg, #0165ef 0%, #004bb8 100%); color:#ffffff; padding:28px 20px; text-align:center;">
            <h1 style="margin:0; font-size:24px;">✨ Nueva Inscripción Recibida</h1>
            <p style="margin:6px 0 0; opacity:0.9;">{$eventoTitulo}</p>
        </div>
        <div style="padding:28px; line-height:1.6; color:#333333;">
            <div style="background:#f0f7ff; border-left:5px solid #ceff00; padding:14px 18px; border-radius:8px; margin-bottom:20px;">
                <p style="margin:0; font-size:16px;"><strong>Categoría:</strong> {$categoriaNombre}</p>
            </div>
            <div style="display:flex; gap:14px; margin-bottom:22px; text-align:center;">
                <div style="flex:1; padding:14px; border-radius:10px; background:#e6f7ff;">
                    <span style="font-size:32px; font-weight:700; color:#0165ef; display:block;">{$totalInscritos}</span>
                    <span style="font-size:12px; color:#555; font-weight:600; text-transform:uppercase;">Total Inscritos</span>
                </div>
                <div style="flex:1; padding:14px; border-radius:10px; background:#fffbe6;">
                    {$cuposHtml}
                    <span style="font-size:12px; color:#555; font-weight:600; text-transform:uppercase;">Cupos Disponibles</span>
                </div>
            </div>
            {$pagoAdminHtml}
            <h3 style="color:#004bb8;">Nueva Inscripción:</h3>
            {$jugadoresBoxes}
            {$tablaHtml}
        </div>
        <div style="text-align:center; padding:16px; background:#f8fbff; border-top:1px solid #e6f0ff; font-size:12px; color:#888;">
            <p style="margin:0;">Notificación generada automáticamente por Mavoo Gestión.</p>
        </div>
    </div>
</body>
</html>
HTML;
    }
}
