<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require APP_ROOT . '/app/parasut_service.php';
require_permission('parasut:settings');
header('Referrer-Policy: no-referrer');
try {
    parasut_state(function (array &$state): void {
        $pending = parasut_validate_callback($state, $_SESSION, $_GET);
        $parameters = ['grant_type'=>'authorization_code', 'code'=>$_GET['code'], 'redirect_uri'=>$state['config']['callback_url']];
        if ($state['config']['auth_mode'] === 'pkce') $parameters['code_verifier'] = $pending['verifier'];
        parasut_token_exchange($state, $parameters);
    });
    $_SESSION['parasut_notice'] = ['message'=>'Paraşüt hesabı bağlandı. Firma ID seçimini kontrol edin.', 'error'=>false];
    audit_log('parasut_connected', null, null, []);
} catch (Throwable $error) {
    $_SESSION['parasut_notice'] = ['message'=>$error->getMessage(), 'error'=>true];
}
header('Location: /');
exit;
