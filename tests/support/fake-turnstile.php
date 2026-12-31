<?php

// Turnstile의 siteverify를 흉내 냅니다. integration.php가 실행합니다.
if (($_POST['response'] ?? '') === 'broken') {
    http_response_code(500);
    exit('error');
}
$success = ($_POST['secret'] ?? '') === 'secret' && ($_POST['response'] ?? '') === 'ok' && ($_POST['remoteip'] ?? '') === '192.0.2.1';
echo json_encode(['success' => $success, 'error-codes' => $success ? [] : ['invalid-input-response']]);
