<?php
/**
 * Layout del panel. Las vistas hijas definen la sección "content".
 *
 * @var array $nav
 * @var array|null $user
 * @var string $title
 */
$navItems = [
    ['key' => 'dashboard',  'url' => 'panel',                           'icon' => 'dashboard', 'label' => 'Inicio'],
    ['key' => 'new',        'url' => 'panel/tickets/nuevo',             'icon' => 'plus',      'label' => 'Nueva solicitud'],
    ['key' => 'tickets',    'url' => 'panel/tickets?status=pendientes', 'icon' => 'list',      'label' => 'Tickets',       'count' => $nav['pending']],
    ['key' => 'mine',       'url' => 'panel/tickets?assigned=me&status=pendientes', 'icon' => 'user', 'label' => 'Mis asignados', 'count' => $nav['mine']],
    ['key' => 'unassigned', 'url' => 'panel/tickets?assigned=none&status=pendientes', 'icon' => 'inbox', 'label' => 'Sin asignar', 'count' => $nav['unassigned'], 'alert' => true],
    ['key' => 'developments', 'url' => 'panel/desarrollos',             'icon' => 'code',      'label' => 'Desarrollos',   'count' => $nav['developments'] ?? 0],
    ['key' => 'purchases',  'url' => 'panel/compras',                   'icon' => 'cart',      'label' => 'Compras',       'count' => $nav['purchases'] ?? 0],
    ['key' => 'reports',    'url' => 'panel/reportes',                  'icon' => 'chart',     'label' => 'Reportes'],
    ['key' => 'catalog',    'url' => 'panel/catalogo',                  'icon' => 'grid',      'label' => 'Catálogo'],
];

if (! \App\Libraries\Purchases::available()) {
    $navItems = array_values(array_filter($navItems, static fn ($i) => $i['key'] !== 'purchases'));
}

if (panel_is_admin()) {
    array_splice($navItems, 5, 0, [
        ['key' => 'escalated', 'url' => 'panel/tickets?escalated=1', 'icon' => 'flag', 'label' => 'Escalados', 'count' => $nav['escalated'] ?? 0, 'alert' => true],
    ]);
    $navItems[] = ['key' => 'notifications', 'url' => 'panel/admin/notificaciones', 'icon' => 'bell', 'label' => 'Notificaciones'];
    $navItems[] = ['key' => 'users', 'url' => 'panel/admin/usuarios', 'icon' => 'users', 'label' => 'Usuarios'];
    $navItems[] = ['key' => 'admin', 'url' => 'panel/admin', 'icon' => 'settings', 'label' => 'Administración'];
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token-name" content="<?= csrf_token() ?>">
    <meta name="csrf-token" content="<?= csrf_hash() ?>">
    <?php $fcm = config(\Config\Fcm::class); ?>
    <meta name="fcm-config" content="<?= esc(json_encode($fcm->webConfig), 'attr') ?>">
    <meta name="fcm-vapid-key" content="<?= esc($fcm->vapidKey, 'attr') ?>">
    <meta name="fcm-sw-url" content="<?= base_url('firebase-messaging-sw.js') ?>">
    <meta name="fcm-icon" content="<?= base_url('icons/icon-192.png') ?>">
    <?php if ($fcm->debug): ?><meta name="fcm-debug" content="1"><?php endif ?>
    <meta name="fcm-user" content="<?= esc($user['email'] ?? '', 'attr') ?>">
    <meta name="fcm-sound" content="<?= base_url('assets/sounds/notificacion.mp3') ?>">
    <meta name="fcm-register-url" content="<?= site_url('panel/push/token') ?>">
    <link rel="manifest" href="<?= base_url('manifest.json') ?>">
    <link rel="icon" type="image/png" href="<?= base_url('icons/icon-192.png') ?>">
    <link rel="apple-touch-icon" href="<?= base_url('icons/apple-touch-icon.png') ?>">
    <meta name="theme-color" content="#00897b">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Mesa de Ayuda">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <title><?= esc($title ?? 'Panel') ?> · Mesa de Ayuda</title>
    <script>
        // Aplica el tema guardado antes de pintar para evitar parpadeo.
        try {
            const theme = localStorage.getItem('panel-theme');
            if (theme) document.documentElement.dataset.theme = theme;
            if (localStorage.getItem('panel-sidebar') === 'hidden') document.documentElement.classList.add('sidebar-collapsed');
        } catch (e) {}
    </script>
    <link rel="stylesheet" href="<?= base_url('assets/panel/panel.css') ?>?v=<?= (int) @filemtime(FCPATH . 'assets/panel/panel.css') ?>">
</head>
<body>
<div class="app">

    <header class="topbar">
        <button type="button" class="icon-btn" data-toggle-sidebar aria-label="Mostrar u ocultar el menú" title="Mostrar u ocultar el menú"><?= icon('menu') ?></button>

        <a href="<?= site_url('panel') ?>" class="brand">
            <img class="brand-logo" src="<?= base_url('icons/icon-192.png') ?>" alt="" width="32" height="32">
            <span class="brand-name">Mesa de Ayuda <b>TI</b></span>
        </a>

        <form class="topbar-search" action="<?= site_url('panel/tickets') ?>" method="get" role="search">
            <?= icon('search') ?>
            <input type="search" name="q" placeholder="Buscar por ticket, asunto o solicitante…" value="<?= esc(service('request')->getGet('q') ?? '') ?>">
        </form>

        <div class="topbar-actions">
            <button type="button" class="btn" data-enable-push hidden title="Recibir avisos de tickets y mensajes"><?= icon('bell') ?> <span>Activar notificaciones</span></button>
            <a href="<?= site_url('panel/tickets/nuevo') ?>" class="btn btn-accent hide-mobile"><?= icon('plus') ?> Nueva solicitud</a>

            <div class="user-menu">
                <button type="button" class="avatar" data-toggle-menu aria-label="Cuenta"><?php if (! empty($user['photo'])): ?><img src="<?= site_url('panel/foto/' . rawurlencode((string) ($user['id'] ?? ''))) ?>" alt="<?= esc(initials($user['name'] ?? ''), 'attr') ?>" width="38" height="38"><?php else: ?><?= esc(initials($user['name'] ?? '')) ?><?php endif ?></button>
                <div class="menu" hidden>
                    <div class="menu-head">
                        <strong><?= esc($user['name'] ?? '') ?></strong>
                        <span><?= esc($user['email'] ?? '') ?></span>
                        <?php if (! empty($user['role'])): ?><span class="chip"><?= esc($user['role']) ?></span><?php endif ?>
                    </div>
                    <button type="button" class="menu-item" data-toggle-sound style="width:100%;border:0;background:none;font:inherit;cursor:pointer;text-align:left">
                        <?= icon('bell') ?> <span data-sound-label>Sonido de avisos: activado</span>
                    </button>
                    <a href="<?= site_url('logout') ?>" class="menu-item"><?= icon('logout') ?> Cerrar sesión</a>
                </div>
            </div>
        </div>
    </header>

    <aside class="sidebar" id="sidebar">
        <nav>
            <?php foreach ($navItems as $item): ?>
                <a href="<?= site_url($item['url']) ?>" class="nav-item <?= $nav['active'] === $item['key'] ? 'active' : '' ?>">
                    <?= icon($item['icon']) ?>
                    <span class="nav-label"><?= esc($item['label']) ?></span>
                    <?php if (! empty($item['count'])): ?>
                        <span class="nav-count <?= ! empty($item['alert']) ? 'alert' : '' ?>"><?= (int) $item['count'] ?></span>
                    <?php endif ?>
                </a>
            <?php endforeach ?>
        </nav>

        <div class="sidebar-foot">
            <span>Tema</span>
            <button type="button" class="icon-btn" data-toggle-theme aria-label="Cambiar tema">
                <span class="theme-dark"><?= icon('moon') ?></span>
                <span class="theme-light"><?= icon('sun') ?></span>
            </button>
        </div>
    </aside>
    <div class="sidebar-backdrop" data-toggle-sidebar></div>

    <main class="main">
        <?php if ($msg = session()->getFlashdata('success')): ?>
            <div class="flash flash-success" data-flash><?= icon('check') ?> <?= esc($msg) ?></div>
        <?php endif ?>
        <?php if ($msg = session()->getFlashdata('error')): ?>
            <div class="flash flash-error" data-flash><?= icon('alert') ?> <?= esc($msg) ?></div>
        <?php endif ?>

        <?= $this->renderSection('content') ?>
    </main>
</div>

<dialog class="preview-modal" data-preview-modal aria-label="Vista previa del adjunto">
    <div class="preview-bar">
        <strong class="preview-name" data-preview-title></strong>
        <a class="btn btn-outline btn-sm" data-preview-download download>Descargar</a>
        <button type="button" class="btn btn-primary btn-sm" data-preview-close>Cerrar</button>
    </div>
    <div class="preview-body" data-preview-body></div>
</dialog>
<script src="<?= base_url('assets/panel/panel.js') ?>?v=<?= (int) @filemtime(FCPATH . 'assets/panel/panel.js') ?>" defer></script>
<script type="module" src="<?= base_url('assets/panel/push.js') ?>"></script>
<?= $this->renderSection('scripts') ?>
</body>
</html>
