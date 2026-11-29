<?php
require __DIR__.'/../includes/init.php';

// The server, not the JavaScript timer, remains the authority for login lockouts.
function loginLockRemaining(): int {
    $until = max(
        (int)($_SESSION['login_lock'] ?? 0),
        (int)($_SESSION['login_lock_notice_until'] ?? 0)
    );
    return max(0, $until - time());
}

function rejectLockedLogin(int $unlockAt): never {
    // Remember database-based lockouts in this browser session for page refreshes.
    $_SESSION['login_lock_notice_until'] = max(
        (int)($_SESSION['login_lock_notice_until'] ?? 0),
        $unlockAt
    );
    $seconds = max(1, $unlockAt - time());
    header('Retry-After: '.$seconds);
    respond(['retry_after'=>$seconds], 'Too many attempts. Please wait for the countdown to finish.', 429);
}

if ($method === 'GET') {
    $remaining = loginLockRemaining();
    respond([
        'user'=>user(),
        'csrf'=>$_SESSION['csrf'],
        'login_lock'=>$remaining > 0 ? ['retry_after'=>$remaining] : null
    ]);
}

$d=input();
if (($d['action'] ?? '')==='logout') {
    protect(); audit('logout','users');
    $_SESSION=[];
    setcookie(session_name(),'', ['expires'=>time()-3600,'path'=>'/','httponly'=>true,'samesite'=>'Lax','secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off']);
    session_destroy(); respond(null,'Signed out.');
}
if (($d['action'] ?? '')!=='login') fail('Unknown action.',400);
$email=text_value($d,'email',150);
$password=text_value($d,'password',1024);
if (!filter_var($email,FILTER_VALIDATE_EMAIL)) fail('Enter a valid email.');

$remaining = (int)($_SESSION['login_lock'] ?? 0) - time();
if ($remaining > 0) rejectLockedLogin((int)$_SESSION['login_lock']);

db()->beginTransaction();
$u=query('SELECT * FROM users WHERE email=? FOR UPDATE',[$email])->fetch();
if ($u && $u['locked_until'] && strtotime($u['locked_until']) > time()) {
    $until = strtotime($u['locked_until']);
    db()->commit();
    rejectLockedLogin($until);
}
if (!$u || !$u['is_active'] || !password_verify($password,$u['password_hash'])) {
    $now = time();
    $sessionUnlockAt = 0;
    $userUnlockAt = 0;
    $_SESSION['login_failures'] = ($_SESSION['login_failures'] ?? 0) + 1;
    if ($_SESSION['login_failures'] >= 5) {
        $sessionUnlockAt = $now + 900;
        $_SESSION['login_lock'] = $sessionUnlockAt;
        $_SESSION['login_failures'] = 0;
    }
    if ($u) {
        $n = ($u['locked_until'] ? 0 : (int)$u['failed_attempts']) + 1;
        if ($n >= 5) $userUnlockAt = $now + 900;
        query('UPDATE users SET failed_attempts=?,locked_until=? WHERE user_id=?',[
            $n,
            $userUnlockAt ? date('Y-m-d H:i:s', $userUnlockAt) : null,
            $u['user_id']
        ]);
    }
    db()->commit();

    // Show the countdown immediately on the fifth failed attempt.
    $unlockAt = max($sessionUnlockAt, $userUnlockAt);
    if ($unlockAt > $now) rejectLockedLogin($unlockAt);
    fail('Invalid email or password.',401);
}
query('UPDATE users SET failed_attempts=0,locked_until=NULL,last_login=NOW() WHERE user_id=?',[$u['user_id']]);
session_regenerate_id(true);
$_SESSION=['user_id'=>$u['user_id'],'last_activity'=>time(),'csrf'=>bin2hex(random_bytes(32))];
audit('login','users'); db()->commit();
respond(['user'=>user(),'csrf'=>$_SESSION['csrf']],'Signed in.');
