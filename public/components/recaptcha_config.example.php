<?php
/*
 * Шаблон настроек Google reCAPTCHA v3.
 *
 * 1. Скопируйте этот файл в recaptcha_config.php (в эту же папку).
 * 2. Впишите ключи из https://www.google.com/recaptcha/admin
 * 3. recaptcha_config.php НЕ коммитится в git (см. .gitignore) —
 *    заливайте его на хостинг вручную.
 */
return [
    'site_key'  => '',                 // публичный ключ (попадает в HTML)
    'secret'    => '',                 // секретный ключ (только на сервере!)
    'threshold' => 0.5,                // ниже этого балла заявка помечается [SPAM?]
    'action'    => 'submit_request',   // должно совпадать с action в core.js
    'hostnames' => ['boris-trip.com', 'www.boris-trip.com', 'localhost'],
];
