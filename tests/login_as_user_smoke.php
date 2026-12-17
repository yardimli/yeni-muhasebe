<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
const APP_ROOT=__DIR__.'/..';
require APP_ROOT.'/app/access.php';
function users(): array {
    return [
        ['id'=>1,'username'=>'protected','role'=>'user'],
        ['id'=>2,'username'=>'manager','role'=>'administrator'],
        ['id'=>3,'username'=>'stock','role'=>'user','permissions'=>['menu:Stok','table:asp_urun'],'password_hash'=>'fixture'],
        ['id'=>4,'username'=>'other','role'=>'user'],
    ];
}
function current_user(): ?array {
    foreach (users() as $row) if ($row['id']===($_SESSION['user']['id'] ?? null)) return public_user($row);
    return null;
}
function audit_log($action,$table,$id,$details): void {
    $GLOBALS['logged']=[$action,$id,$details['admin_id']];
}
function verify_switch(bool $ok): void {
    if (!$ok) throw new RuntimeException('Failed at line '.debug_backtrace()[0]['line']);
}
function deny_switch(string $id): void {
    $before=$_SESSION;
    try { login_as_user($id); verify_switch(false); }
    catch (InvalidArgumentException $e) { verify_switch($_SESSION===$before); }
}
session_start();
try {
    deny_switch('3');
    $_SESSION=['user'=>users()[1],'csrf_token'=>'old','catalog_secret'=>'old','admin_state'=>true];
    $before=session_id();
    foreach (['','environment','1','2','missing'] as $id) deny_switch($id);
    login_as_user('3');
    verify_switch(session_id()!==$before);
    verify_switch($_SESSION===['user'=>['id'=>3,'username'=>'stock','role'=>'user']]);
    verify_switch(!can_access('users') && can_access('table:asp_urun') && !can_access('table:faturabaslik'));
    verify_switch($logged===['login_as_user',3,2]);
    deny_switch('4');
    deny_switch('2');
    echo "Session rotation, permissions, restricted targets and audit passed.\n";
} finally {
    $_SESSION=[];
    session_destroy();
}
