<?php
/*
 * Обработчик формы заявки (components/form_request.html + js/core.js).
 * Защита от спама:
 *   1. Honeypot-поле "website" — если заполнено, это бот: письмо не шлём.
 *   2. Google reCAPTCHA v3 — проверяем токен на сервере. Подозрительные
 *      заявки пока НЕ блокируем, а шлём с пометкой [SPAM?] в теме.
 * Ответ — JSON: {"ok": bool, "message": string}
 */

header('Content-Type: application/json; charset=utf-8');

function respond($ok, $message) {
    echo json_encode(['ok' => $ok, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

// Проверка токена у Google. Возвращает массив-ответ siteverify или null, если Google недоступен.
function recaptcha_verify($secret, $token, $remote_ip) {
    $url = 'https://www.google.com/recaptcha/api/siteverify';
    $post = http_build_query([
        'secret'   => $secret,
        'response' => $token,
        'remoteip' => $remote_ip,
    ]);

    $raw = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $post,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 5,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => $post,
            'timeout' => 5,
        ]]);
        $raw = @file_get_contents($url, false, $ctx);
    }

    if ($raw === false) {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}


if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    respond(false, 'Метод не поддерживается.');
}

// 1. Honeypot: человек это поле не видит. Боту говорим "успешно", чтобы не подбирал обход.
if (!empty($_POST['website'])) {
    respond(true, 'Сообщение отправлено!');
}

if (empty($_POST['form_fio']) || empty($_POST['form_email'])) {
    respond(false, 'Вы забыли указать ваши данные!');
}

// 2. reCAPTCHA v3
$cfg_file = __DIR__ . '/recaptcha_config.php';
$cfg = file_exists($cfg_file) ? include $cfg_file : [];
$secret    = isset($cfg['secret']) ? $cfg['secret'] : '';
$threshold = isset($cfg['threshold']) ? (float)$cfg['threshold'] : 0.5;
$action    = isset($cfg['action']) ? $cfg['action'] : 'submit_request';
$hostnames = isset($cfg['hostnames']) ? $cfg['hostnames'] : ['boris-trip.com'];

$token = isset($_POST['g-recaptcha-response']) ? trim($_POST['g-recaptcha-response']) : '';
$suspicious = false;
$reason = '';
$score = null;

if ($secret === '') {
    $suspicious = true;
    $reason = 'не настроен secret key на сервере';
} elseif ($token === '') {
    $suspicious = true;
    $reason = 'нет токена (бот или капча не загрузилась у пользователя)';
} else {
    $rc = recaptcha_verify($secret, $token, $_SERVER['REMOTE_ADDR']);
    if ($rc === null) {
        $suspicious = true;
        $reason = 'Google не ответил';
    } else {
        $score = isset($rc['score']) ? (float)$rc['score'] : null;
        if (empty($rc['success'])) {
            $suspicious = true;
            $codes = isset($rc['error-codes']) ? implode(', ', (array)$rc['error-codes']) : '';
            $reason = 'токен не прошёл проверку' . ($codes !== '' ? " ($codes)" : '');
        } elseif (!isset($rc['action']) || $rc['action'] !== $action) {
            $suspicious = true;
            $reason = 'чужой action: ' . (isset($rc['action']) ? $rc['action'] : '—');
        } elseif (!isset($rc['hostname']) || !in_array($rc['hostname'], $hostnames, true)) {
            $suspicious = true;
            $reason = 'чужой домен: ' . (isset($rc['hostname']) ? $rc['hostname'] : '—');
        } elseif ($score === null || $score < $threshold) {
            $suspicious = true;
            $reason = 'низкий балл';
        }
    }
}

// 3. Письмо
$to_form_email = "lovekamski@mail.ru";
$subject = "Заявка с сайта БОРИС-ТРИП";
if ($suspicious) {
    $subject = "[SPAM?] " . $subject;
}
$subject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

// Поле формы в UTF-8. Браузер шлёт UTF-8, но боты/скрипты могут прислать
// Windows-1251 — тогда перекодируем, иначе письмо превращается в "кракозябры".
$post = function ($key) {
    $v = isset($_POST[$key]) && is_string($_POST[$key]) ? $_POST[$key] : '';
    if ($v !== '' && !preg_match('//u', $v)) {
        $converted = @iconv('Windows-1251', 'UTF-8//IGNORE', $v);
        if ($converted !== false) {
            $v = $converted;
        }
    }
    return trim($v);
};

$body  = "ФИО: " . $post('form_fio') . "\r\n";
$body .= "E-mail: " . $post('form_email') . "\r\n";
$body .= "Комментарии: " . $post('form_comments') . "\r\n";
$body .= "Телефон: " . $post('form_phone') . "\r\n";
$body .= "Со страницы: " . $post('src-page') . "\r\n";
$body .= "Дата обращения: " . date('D, d M Y H:i:s O') . "\r\n";
$body .= "\r\n";
$body .= "reCAPTCHA: score=" . ($score === null ? '—' : $score)
       . ($suspicious ? ", причина: " . $reason : ", OK") . "\r\n";
$body .= "IP: " . $_SERVER['REMOTE_ADDR'] . "\r\n";

$headers  = "MIME-Version: 1.0\r\n";
$headers .= "Content-Type: text/plain; charset=utf-8\r\n";
$headers .= "Content-Transfer-Encoding: 8bit\r\n";
$headers .= "From: info@boris-trip.com\r\n";
$headers .= "Bcc: kamarkadash@gmail.com\r\n";

if (mail($to_form_email, $subject, $body, $headers)) {
    respond(true, 'Сообщение отправлено!');
} else {
    respond(false, 'Ошибка отправки сообщения. Попробуйте ещё раз или свяжитесь со мной напрямую.');
}
