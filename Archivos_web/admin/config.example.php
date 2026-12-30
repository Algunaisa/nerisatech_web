<?php
declare(strict_types=1);

// Copia este archivo como config.local.php en el servidor y ajusta los valores.
// config.local.php NO se sube a git ni se publica con deploy.py.
return [
    'admin_user' => 'admin',
    'admin_pass_hash' => '$2y$10$reemplaza_este_hash_con_password_hash',
    'public_base_url' => 'https://nerisatech.com',
    'session_name' => 'nerisatech_admin',
    'timezone' => 'America/Mexico_City',
];
