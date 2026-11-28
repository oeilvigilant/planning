<?php
/** Mise en page de l'espace responsable (bureau + mobile). */

function ptAdminHead(string $title, string $active = '', string $extraHead = ''): void {
    $u = ptAdminUser();
    // Deux familles : le suivi au quotidien, puis la configuration (dans l'ordre de mise en route)
    $groupes = [
        'suivi' => ['Suivi', [
            'dashboard'  => ['index.php', 'fa-gauge', 'Accueil'],
            'carte'      => ['carte.php', 'fa-map-location-dot', 'Carte'],
            'couverture' => ['couverture.php', 'fa-chart-gantt', 'Couverture'],
            'pointages'  => ['pointages.php', 'fa-clock', 'Pointages'],
            'evenements' => ['evenements.php', 'fa-triangle-exclamation', 'Événements'],
            'rondes'     => ['rondes.php', 'fa-qrcode', 'Rondes'],
            'rapports'   => ['rapports.php', 'fa-chart-column', 'Rapports'],
            'qualite'    => ['qualite.php', 'fa-award', 'Qualité'],
        ]],
        'gestion' => ['Gestion', [
            'sites'      => ['missions.php', 'fa-location-dot', 'Sites'],
            'agents'     => ['agents.php', 'fa-users', 'Agents'],
            'portails'   => ['portails.php', 'fa-handshake', 'Clients'],
            'societe'    => ['societe.php', 'fa-building', 'Ma société'],
            'parametres' => ['parametres.php', 'fa-sliders', 'Paramètres'],
        ]],
    ];
    ?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= h($title) ?> · <?= h(ptMarque()) ?> — Responsable</title>
<link rel="icon" type="image/png" href="<?= h(ptLogoUrl('192')) ?>">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
<link href="<?= h(ptUrl('admin/admin.css')) ?>?v=<?= PT_ASSETS_V ?>" rel="stylesheet">
<?= ptStyleMarque() ?>
<?= $extraHead ?>
</head>
<body class="pta-body" data-base="<?= h(ptBaseUrl()) ?>" data-csrf="<?= h(ptCsrfToken()) ?>">
<?php if ($u): ?>
<header class="pta-top">
    <a class="pta-brand" href="<?= h(ptUrl('admin/index.php')) ?>">
        <img src="<?= h(ptLogoUrl('192')) ?>" alt="">
        <span><?= h(ptMarque()) ?> <strong>Pointage</strong></span>
    </a>
    <nav class="pta-nav">
        <?php foreach ($groupes as $g => [$titreG, $liens]): ?>
            <div class="pta-nav-grp" data-visite="grp-<?= $g ?>">
                <span class="pta-nav-lbl"><?= h($titreG) ?></span>
                <?php foreach ($liens as $key => [$href, $icon, $label]): ?>
                    <a href="<?= h(ptUrl('admin/' . $href)) ?>" class="<?= $active === $key ? 'active' : '' ?>"><i class="fa <?= $icon ?>"></i><span><?= h($label) ?></span></a>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </nav>
    <div class="pta-user">
        <a class="btn btn-sm <?= $active === 'supervision' ? 'btn-warning' : 'btn-outline-light' ?>" href="<?= h(ptUrl('admin/supervision.php')) ?>" title="Supervision en direct (écran)" data-visite="supervision-btn">
            <i class="fa fa-tv"></i><span class="d-none d-xxl-inline ms-1">Supervision</span></a>
        <div class="dropdown" data-visite="cloche">
            <button type="button" class="btn btn-sm btn-outline-light position-relative pta-cloche" id="ptaCloche" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" title="À traiter">
                <i class="fa fa-bell"></i><span class="pta-cloche-n" hidden>0</span></button>
            <div class="dropdown-menu dropdown-menu-end pta-notifs p-0" id="ptaNotifs">
                <div class="px-3 py-2 border-bottom fw-semibold small">À traiter</div>
                <div data-liste><div class="text-muted small p-3">Chargement…</div></div>
            </div>
        </div>
        <button type="button" class="btn btn-sm btn-outline-warning d-none" id="ptaPushBtn" title="Recevoir les alertes (SOS, poste non pris) sur cet appareil">
            <i class="fa fa-bell"></i><span class="d-none d-lg-inline ms-1">Activer les alertes</span></button>
        <span class="d-none d-xl-inline"><?= h($u['prenom'] . ' ' . $u['nom']) ?></span>
        <form method="post" action="<?= h(ptUrl('admin/logout.php')) ?>" class="d-inline">
            <?= ptCsrfField() ?>
            <button class="btn btn-sm btn-outline-light" title="Déconnexion"><i class="fa fa-right-from-bracket"></i></button>
        </form>
    </div>
</header>
<?php endif; ?>
<?php if ($u && ptDemoActif()): ?>
<div class="text-center small py-1" style="background:#fef3c7;color:#92400e"><i class="fa fa-wand-magic-sparkles me-1"></i>Données de démonstration chargées · <a href="<?= h(ptUrl('admin/demo.php')) ?>" style="color:#92400e;font-weight:600">gérer / supprimer</a></div>
<?php endif; ?>
<main class="pta-main container-xl">
<?php foreach (ptGetFlash() as $f): ?>
    <div class="alert alert-<?= h($f['type']) ?> alert-dismissible fade show mt-3"><?= h($f['message']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endforeach;
}

function ptAdminFoot(string $extraScripts = ''): void {
    ?>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if (ptAdminUser()): ?>
<script>
/* Centre de notifications : tout ce qui demande une action, mis à jour toutes les 30 s */
(function () {
    var btn = document.getElementById('ptaCloche'), menu = document.getElementById('ptaNotifs');
    if (!btn || !menu) return;
    var api = document.body.getAttribute('data-base') + '/admin/notifs.php', liste = menu.querySelector('[data-liste]'), badge = btn.querySelector('.pta-cloche-n');
    var CLE = 'ptaNotifsVues', vues = {};
    try { vues = JSON.parse(sessionStorage.getItem(CLE) || '{}'); } catch (e) {}
    var toasts = document.createElement('div'); toasts.className = 'pta-toasts'; document.body.appendChild(toasts);
    function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
    function toast(it) {
        var t = document.createElement('a'); t.className = 'pta-toast ' + it.niveau; t.href = it.lien;
        t.innerHTML = '<i class="fa ' + esc(it.icone) + '"></i><div><strong>' + esc(it.titre) + '</strong><br><small>' + esc(it.texte) + '</small></div>';
        toasts.appendChild(t);
        setTimeout(function () { t.classList.add('sort'); setTimeout(function () { t.remove(); }, 400); }, 8000);
    }
    function rendre(d) {
        var n = d.total || 0;
        badge.hidden = !n; badge.textContent = n > 99 ? '99+' : n;
        btn.classList.toggle('urgent', !!d.urgent);
        if (!d.items.length) { liste.innerHTML = '<div class="text-muted small p-3"><i class="fa fa-circle-check text-success me-1"></i>Rien à traiter pour le moment.</div>'; return; }
        liste.innerHTML = d.items.map(function (it) {
            return '<a class="pta-notif ' + esc(it.niveau) + '" href="' + esc(it.lien) + '"><i class="fa ' + esc(it.icone) + '"></i><div><div class="t">' + esc(it.titre) + '</div><div class="s">' + esc(it.texte) + '</div></div></a>';
        }).join('');
        // Nouvelles alertes urgentes depuis le dernier passage : petit toast + la cloche s'agite
        var nouv = d.items.filter(function (it) { return it.niveau !== 'info' && !vues[it.cle]; });
        if (nouv.length && Object.keys(vues).length) { nouv.slice(0, 3).forEach(toast); btn.classList.remove('secoue'); void btn.offsetWidth; btn.classList.add('secoue'); }
        d.items.forEach(function (it) { vues[it.cle] = 1; });
        try { sessionStorage.setItem(CLE, JSON.stringify(vues)); } catch (e) {}
    }
    function charger() {
        if (document.hidden) return;
        fetch(api, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) { if (d && d.ok) rendre(d); }).catch(function () {});
    }
    btn.addEventListener('shown.bs.dropdown', function () {
        if (!liste.querySelector('.pta-notif .fa-ban')) return;   // tentatives de pointage refusées : vues à l'ouverture
        var f = new FormData(); f.append('action', 'vu_tentatives'); f.append('csrf', document.body.getAttribute('data-csrf'));
        fetch(api, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF': document.body.getAttribute('data-csrf') }, body: f }).catch(function () {});
    });
    document.addEventListener('visibilitychange', charger);
    charger(); setInterval(charger, 30000);
})();

/* Alertes push pour le responsable (SOS, poste non pris, incidents graves) */
(function () {
    var btn = document.getElementById('ptaPushBtn');
    if (!btn || !('serviceWorker' in navigator) || !('PushManager' in window)) return;
    var base = document.body.getAttribute('data-base'), api = base + '/api/push.php';
    function u8(b) { var p = '='.repeat((4 - b.length % 4) % 4), r = atob((b + p).replace(/-/g, '+').replace(/_/g, '/')), a = new Uint8Array(r.length); for (var i = 0; i < r.length; i++) a[i] = r.charCodeAt(i); return a; }
    function post(sub, action) {
        return fetch(api, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-OV-Pointage': '1' },
            body: JSON.stringify({ qui: 'responsable', action: action, subscription: sub.toJSON() }) }).then(function (r) { return r.json(); });
    }
    navigator.serviceWorker.register(base + '/sw.js').then(function () { return navigator.serviceWorker.ready; }).then(function (reg) {
        return reg.pushManager.getSubscription().then(function (sub) {
            if (sub && Notification.permission === 'granted') { post(sub, 'enregistrer'); return; }
            btn.classList.remove('d-none');
            btn.onclick = function () {
                btn.disabled = true;
                Notification.requestPermission().then(function (perm) {
                    if (perm !== 'granted') throw new Error('Notifications refusées par le navigateur.');
                    return fetch(api, { credentials: 'same-origin' }).then(function (r) { return r.json(); });
                }).then(function (k) {
                    return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: u8(k.publicKey) });
                }).then(function (s) { return post(s, 'abonner'); }).then(function (res) {
                    alert(res.message); if (res.ok) btn.classList.add('d-none');
                }).catch(function (e) { alert(e.message || 'Impossible d\'activer les alertes.'); }).then(function () { btn.disabled = false; });
            };
        });
    }).catch(function () {});
})();
</script>
<?php endif; ?>
<?= $extraScripts ?>
</body>
</html>
<?php
}

/**
 * Pagination des listes : renvoie [page courante, décalage SQL, HTML de navigation].
 * Les autres paramètres de l'URL (filtres) sont conservés.
 */
function ptaPagination(int $total, int $parPage = 25): array {
    $pages = max(1, (int)ceil($total / $parPage));
    $page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
    if ($pages <= 1) return [$page, 0, ''];
    $url = function (int $p) { $q = $_GET; $q['page'] = $p; return '?' . http_build_query($q); };
    $html = '<nav class="d-flex justify-content-between align-items-center flex-wrap gap-2 px-3 py-2 border-top small" aria-label="Pages">'
          . '<span class="text-muted">' . (($page - 1) * $parPage + 1) . '–' . min($total, $page * $parPage) . ' sur ' . $total . '</span><ul class="pagination pagination-sm mb-0">';
    $html .= '<li class="page-item' . ($page <= 1 ? ' disabled' : '') . '"><a class="page-link" href="' . h($url($page - 1)) . '" aria-label="Précédent">‹</a></li>';
    foreach (range(1, $pages) as $p) {
        if ($p !== 1 && $p !== $pages && abs($p - $page) > 2) { if (abs($p - $page) === 3) $html .= '<li class="page-item disabled"><span class="page-link">…</span></li>'; continue; }
        $html .= '<li class="page-item' . ($p === $page ? ' active' : '') . '"><a class="page-link" href="' . h($url($p)) . '">' . $p . '</a></li>';
    }
    $html .= '<li class="page-item' . ($page >= $pages ? ' disabled' : '') . '"><a class="page-link" href="' . h($url($page + 1)) . '" aria-label="Suivant">›</a></li></ul></nav>';
    return [$page, ($page - 1) * $parPage, $html];
}

/** Onglets de filtre (« À traiter », « Tous »…) : [valeur => libellé (+ compteur)]. */
function ptaOnglets(string $param, array $onglets, string $actif): string {
    $h = '<div class="pta-onglets mb-3" role="tablist">';
    foreach ($onglets as $v => $lib) {
        $q = $_GET; $q[$param] = $v; unset($q['page']);
        $h .= '<a role="tab" class="' . ($v === $actif ? 'active' : '') . '" href="?' . h(http_build_query($q)) . '">' . $lib . '</a>';
    }
    return $h . '</div>';
}
