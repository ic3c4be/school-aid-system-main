<?php
require_once __DIR__ . "/core/core.php";

if(!is_logged_in()){
    header("Location: " . BASE_URL . "/login/index.php");
    exit();
}

$role = (int)($_SESSION['role'] ?? 0);
$currentPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';

if (!function_exists('app_nav_class')) {
    function app_nav_class(string $path, string $currentPath): string
    {
        return strpos($currentPath, BASE_URL . $path) === 0 ? ' class="active"' : '';
    }
}

if (empty($GLOBALS['APP_STYLES_LOADED'])):
    $GLOBALS['APP_STYLES_LOADED'] = true;
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/css/app.css">
<?php endif; ?>

<nav class="app-nav" aria-label="Hauptnavigation">
    <a class="app-brand" href="<?= BASE_URL ?>/dashboard/">
        <img src="<?= BASE_URL ?>/img/schoolaid.svg" alt="" class="app-logo">
        <span>School Aid</span>
    </a>
    <button class="app-menu-toggle" type="button" aria-label="Menue oeffnen" aria-expanded="false" aria-controls="app-nav-links">
        <span></span>
        <span></span>
        <span></span>
    </button>
    <div class="app-nav-links" id="app-nav-links">
        <a<?= app_nav_class('/dashboard/', $currentPath) ?> href="<?= BASE_URL ?>/dashboard/">Dashboard</a>

        <?php if ($role >= 1): ?>
            <a<?= app_nav_class('/calendar/', $currentPath) ?> href="<?= BASE_URL ?>/calendar/">Kalender</a>
            <a<?= app_nav_class('/absence/', $currentPath) ?> href="<?= BASE_URL ?>/absence/">Abmelden</a>
        <?php endif; ?>

        <?php if ($role >= 2): ?>
            <a<?= app_nav_class('/users/', $currentPath) ?> href="<?= BASE_URL ?>/users/">Benutzer</a>
            <a<?= app_nav_class('/statistics/', $currentPath) ?> href="<?= BASE_URL ?>/statistics/">Statistik</a>
        <?php endif; ?>

    <a href="<?= BASE_URL ?>/php/logout.php">Logout</a>
</nav>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var toggle = document.querySelector('.app-menu-toggle');
    var nav = document.getElementById('app-nav-links');
    if (!toggle || !nav) {
        return;
    }

    function setMenu(open) {
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        nav.classList.toggle('is-open', open);
        document.body.classList.toggle('app-menu-open', open);
    }

    toggle.addEventListener('click', function () {
        setMenu(toggle.getAttribute('aria-expanded') !== 'true');
    });

    nav.querySelectorAll('a').forEach(function (link) {
        link.addEventListener('click', function () {
            setMenu(false);
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            setMenu(false);
        }
    });

    document.addEventListener('click', function (event) {
        if (!event.target.closest('.app-nav')) {
            setMenu(false);
        }
    });
});
</script>
