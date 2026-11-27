<?php
declare(strict_types=1);

use LabLink\Http\RuleViolation;
use LabLink\Identity\Identity;
use LabLink\Infrastructure\Database;
use LabLink\Reservations\ReservationError;

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Http/helpers.php';

$pages = require __DIR__ . '/../app/Http/pages.php';
$page = inputValue('page', $_GET) ?: 'home';
$method = $_SERVER['REQUEST_METHOD'];
$db = null;
$actor = null;
$error = null;
$notice = null;
$content = '';
$fatal = false;
$secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
$cookiePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') . '/';
session_name('LabLinkSession');
session_start([
    'use_strict_mode' => 1,
    'use_only_cookies' => 1,
    'cookie_path' => $cookiePath,
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'cookie_secure' => $secure,
]);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

try {
    if (!in_array($method, ['GET', 'HEAD', 'POST'], true) || ($page === 'logout' && $method !== 'POST')) {
        header('Allow: ' . ($page === 'logout' ? 'POST' : 'GET, HEAD, POST'));
        throw new RuleViolation('This request method is unavailable.', '该请求方式不可用。', 405);
    }
    if ($page !== 'logout' && !isset($pages[$page])) {
        requireRecord(null);
    }
    if ($method === 'POST' && !hash_equals(csrf(), inputValue('csrf', $_POST))) {
        throw new RuleViolation('Your form expired. Reload the page and try again.', '表单已失效，请刷新后重试。', 403);
    }
    if ($page !== 'logout' && ($page !== 'home' || isset($_SESSION['user_id']))) {
        $db = Database::connect();
        $identity = new Identity($db);
        if (isset($_SESSION['user_id'])) {
            $actor = $identity->current((int) $_SESSION['user_id']);
            if (!$actor) {
                $_SESSION = [];
                session_regenerate_id(true);
            }
        }
    }
    if ($page === 'logout') {
        $_SESSION = [];
        session_destroy();
        setcookie(session_name(), '', ['expires' => 1, 'path' => $cookiePath,
            'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
        redirect('home');
    }

    [$title, $titleZh, $view] = $pages[$page];
    $access = $pages[$page][3] ?? 'PUBLIC';
    if ($access === 'GUEST' && $actor) {
        redirect(homeFor($actor));
    }
    if (!in_array($access, ['GUEST', 'PUBLIC'], true)) {
        if (!$actor) {
            flash('Sign in to continue.', '请登录后继续。');
            redirect('login');
        }
        if ($access !== 'MEMBER' && $actor['role'] !== $access) {
            throw new RuleViolation('Your account cannot access this workspace.', '当前账号没有此工作区的访问权限。', 403);
        }
    }

    if ($method === 'POST') {
        try {
            if ($page === 'register') {
                $identity->register(trim(inputValue('account', $_POST)), inputValue('password', $_POST),
                    inputValue('confirm', $_POST));
                flash('Account created. Sign in to continue.', '账号已创建，请登录后继续。', $db);
                redirect('login');
            }
            if ($page === 'login') {
                $actor = $identity->login(trim(inputValue('account', $_POST)), inputValue('password', $_POST));
                session_regenerate_id(true);
                $_SESSION = ['user_id' => (int) $actor['user_id']];
                flash('Signed in.', '已登录。', $db);
                redirect(homeFor($actor));
            }
            if ($db) {
                require __DIR__ . '/../app/Http/actions.php';
            }
            throw new RuleViolation('This action is unavailable.', '该操作不可用。', 405);
        } catch (RuleViolation $e) {
            http_response_code($e->getCode());
            $error = [$e->getMessage(), $e->chinese];
        } catch (ReservationError $e) {
            http_response_code($e->getCode());
            $error = reservationMessage($e, $db);
        } catch (PDOException $e) {
            $driver = (int) ($e->errorInfo[1] ?? 0);
            if (!in_array($driver, [1062, 1452], true)) {
                throw $e;
            }
            http_response_code(409);
            $error = $driver === 1062
                ? ['That record already exists.', '该记录已存在。']
                : ['Select an existing reference record.', '请选择已存在的关联记录。'];
        }
    }

    $notice = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    ob_start();
    require __DIR__ . '/../app/Views/' . $view . '.php';
    $content = ob_get_clean();
} catch (Throwable $e) {
    if (ob_get_level()) {
        ob_end_clean();
    }
    $fatal = true;
    $title = 'LabLink';
    $titleZh = 'LabLink';
    if ($e instanceof RuleViolation) {
        http_response_code($e->getCode());
        $error = [$e->getMessage(), $e->chinese];
    } elseif ($e instanceof ReservationError) {
        http_response_code($e->getCode());
        $error = reservationMessage($e);
    } else {
        error_log((string) $e);
        http_response_code(503);
        $error = ['LabLink is temporarily unavailable. Try again shortly.', 'LabLink 暂时无法访问，请稍后再试。'];
    }
}

$nav = $actor && $actor['role'] === 'STAFF'
    ? ['admin-dashboard', 'admin-assets', 'admin-reservations', 'admin-circulation', 'admin-maintenance', 'admin-analytics']
    : ['my-reservations', 'my-loans', 'favorites'];
$workspace = !$fatal && $actor && !in_array($access, ['PUBLIC', 'GUEST'], true);
require __DIR__ . '/../app/Views/layout.php';
