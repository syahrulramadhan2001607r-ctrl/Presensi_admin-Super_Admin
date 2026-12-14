<?php
/**
 * Layout atas (sidebar + topbar).
 * Variabel yang dipakai: $pageTitle, $activeMenu
 */
$user       = current_user();
$pageTitle  = $pageTitle ?? 'Dashboard';
$activeMenu = $activeMenu ?? '';

$menu = [
    'Akademik' => [
        'dashboard' => ['Dashboard',    'admin/dashboard.php', 'dashboard'],
        'jurusan'   => ['Jurusan',      'admin/jurusan.php',   'jurusan'],
        'prodi'     => ['Prodi',        'admin/prodi.php',     'prodi'],
        'kelas'     => ['Kelas',        'admin/kelas.php',     'kelas'],
        'matkul'    => ['Mata kuliah',  'admin/matakuliah.php','matkul'],
        'mahasiswa' => ['Mahasiswa',    'admin/mahasiswa.php', 'mahasiswa'],
        'pendaftaran' => ['Pendaftaran', 'pendaftaran/index.php', 'tambah'],
    ],
    'Absensi' => [
        'wilayah'   => ['Wilayah absen',  'admin/wilayah.php', 'wilayah'],
        'sesi'      => ['Sesi pertemuan', 'admin/sesi.php',    'sesi'],
        'absensi'   => ['Data absensi',   'admin/absensi.php', 'absensi'],
        'rekap'     => ['Rekap absensi',  'admin/rekap.php',   'rekap'],
    ],
];
$jmlMenunggu = 0;
if ($user && tabel_ada('pendaftaran_mhs')) {
    $jmlMenunggu = (int)q("SELECT COUNT(*) FROM pendaftaran_mhs WHERE status = 'menunggu'")->fetchColumn();
}
$menuSuper = [
    's_dashboard' => ['Ringkasan sistem',  'superadmin/dashboard.php',   'admin'],
    's_users'     => ['Kelola admin',      'superadmin/users.php',       'profil'],
    's_config'    => ['Konfigurasi',       'superadmin/konfigurasi.php', 'gear'],
    's_backup'    => ['Backup data',       'superadmin/backup.php',      'backup'],
    's_audit'     => ['Audit log',         'superadmin/audit.php',       'audit'],
];
?><!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?> · <?= e(APP_NAME) ?></title>
    <link rel="icon" type="image/png" href="<?= e(url('assets/img/favicon.png')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>">
</head>
<body>
<div class="layout">
    <aside class="sidebar" id="sidebar">
        <div class="brand">
            <img class="brand-logo" src="<?= e(url('assets/img/logo-sm.png')) ?>" alt="Logo ITH">
            <div><strong><?= e(APP_NAME) ?></strong><small>Panel pengelola</small></div>
        </div>

        <?php if ($user): ?>
        <nav>
            <?php foreach ($menu as $grup => $items): ?>
                <div class="nav-title"><?= e($grup) ?></div>
                <?php foreach ($items as $key => [$label, $href, $ik]): ?>
                    <a href="<?= e(url($href)) ?>" class="<?= $activeMenu === $key ? 'active' : '' ?>"><?= ikon($ik) ?><?= e($label) ?><?php if ($key === 'pendaftaran' && $jmlMenunggu > 0): ?><span class="badge badge-amber" style="margin-left:auto"><?= $jmlMenunggu ?></span><?php endif; ?></a>
                <?php endforeach; ?>
            <?php endforeach; ?>

            <?php if (($user['role'] ?? '') === 'superadmin'): ?>
                <div class="nav-title">Super admin</div>
                <?php foreach ($menuSuper as $key => [$label, $href, $ik]): ?>
                    <a href="<?= e(url($href)) ?>" class="<?= $activeMenu === $key ? 'active' : '' ?>"><?= ikon($ik) ?><?= e($label) ?></a>
                <?php endforeach; ?>
            <?php endif; ?>
        </nav>

        <div class="sidebar-foot">
            <div class="me">
                <span class="avatar"><?= e(mb_strtoupper(mb_substr($user['nama'], 0, 1))) ?></span>
                <div style="min-width:0"><b><?= e($user['nama']) ?></b><small><?= e(role_label($user['role'])) ?></small></div>
            </div>
            <a class="btn btn-light btn-sm btn-block" style="margin-bottom:.4rem" href="<?= e(url('admin/profil.php')) ?>">Profil &amp; password</a>
            <form method="post" action="<?= e(url('logout.php')) ?>" data-confirm="Keluar dari aplikasi?">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-light btn-sm btn-block"><?= ikon('keluar') ?>Keluar</button>
            </form>
        </div>
        <?php endif; ?>
    </aside>

    <div class="main">
        <header class="topbar">
            <button class="menu-toggle" type="button" aria-label="Buka menu" onclick="document.getElementById('sidebar').classList.toggle('open')"><?= ikon('menu') ?></button>
            <b><?= e($pageTitle) ?></b>
        </header>
        <main class="content">
            <div class="page-head">
                <div>
                    <h1><?= e($pageTitle) ?></h1>
                    <?php if (!empty($pageDesc)): ?><p><?= e($pageDesc) ?></p><?php endif; ?>
                </div>
                <?php if (!empty($pageActions)): ?><div class="page-actions"><?= $pageActions ?></div><?php endif; ?>
            </div>
            <?= flash_render() ?>
