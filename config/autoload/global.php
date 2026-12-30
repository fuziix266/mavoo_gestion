<?php

/**
 * Global Configuration Override
 *
 * Configuración global del proyecto Laminas.
 * El baseUrl se auto-detecta desde SCRIPT_NAME vs REQUEST_URI
 * (ver fix en public/index.php).
 */

return [
    // Configuración SMTP (Maileroo, alineada con proyecto Mavoo)
    'mail_config' => [
        'smtp_host'      => getenv('MAIL_SMTP_HOST') ?: 'smtp.maileroo.com',
        'smtp_port'      => (int) (getenv('MAIL_SMTP_PORT') ?: 587),
        'mail_smtp_user' => getenv('MAIL_SMTP_USER') ?: 'no-reply@mavoo.fit',
        'mail_smtp_key'  => getenv('MAIL_SMTP_KEY') ?: '',
        'sender_email'   => getenv('MAIL_FROM_ADDRESS') ?: 'no-reply@mavoo.fit',
        'sender_name'    => getenv('MAIL_FROM_NAME') ?: 'Mavoo Gestión',
        'app_base_url'   => getenv('APP_BASE_URL') ?: 'https://gestion.mavoo.fit',
    ],
];
