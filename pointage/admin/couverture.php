<?php
/** Couverture des sites : ligne de temps continue (prévu / présents / trous / événements), validation par journée. */
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/../includes/evenements.php';
require_once __DIR__ . '/../includes/couverture.php';
$user = ptRequireAdmin('view');
$db = getDB();

$site = (int)($_GET['site'] ?? $_POST['site'] ?? 0);
$date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'] ?? '') ? $_GET['date'] : date('Y-m-d');

// Validation d'une journée : le client voit alors le prévu et les éventuels trous
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    ptRequireAdmin('edit');
    $jour = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['jour'] ?? '') ? $_POST['jour'] : '';
    if (!ptCsrfCheck() || !$site || !$jour) { ptFlash('danger', 'Action impossible, réessayez.'); ptRedirect('admin/couverture.php'); }
    if (($_POST['action'] ?? '') === 'devalider') { ptCouvertureDevalider($site, $jour); ptFlash('success', 'Validation retirée : le client ne voit plus le détail de cette journée.'); }
    else { ptCouvertureValider($site, $jour, (int)($user['id'] ?? 0), (string)($_POST['commentaire'] ?? '')); ptFlash('success', 'Journée du ' . date('d/m', strtotime($jour)) . ' validée : visible par le client.'); }
    $retour = (string)($_POST['retour'] ?? '');
    ptRedirect('admin/couverture.php' . (preg_match('/^\?[\w=&%.-]*$/', $retour) ? $retour : '?site=' . $site . '&date=' . $date));
}

$sitesM = $db->query("SELECT m.*, c.nom AS client_nom FROM missions m LEFT JOIN clients c ON c.id = m.client_id
    WHERE m.pt_gere = 1 AND m.actif = 1 ORDER BY m.nom")->fetchAll();
$sitesM = array_values(array_filter($sitesM, function ($m) use ($date) { return ptEtatMission($m, strtotime($date . ' 12:00')) !== 'a_venir'; }));
$retourQs = '?' . http_build_query(array_intersect_key($_GET, array_flip(['site', 'date', 'f', 'page'])));

ptAdminHead('Couverture', 'couverture', '<link rel="stylesheet" href="' . h(ptUrl('assets/couverture.css')) . '?v=' . PT_ASSETS_V . '">');

/** Ligne d'une journée (date, frise, taux, validation). */
function cvLigne(array $j, array $m, string $retour, bool $avecSite, int $delai): void {
    $taux = $j['taux']; $niv = $taux === null ? 'na' : ($taux >= .95 ? 'bon' : ($taux >= .8 ? 'moyen' : 'faible'));
    $jl = ['Dim', 'Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam'][(int)date('w', $j['debut'])]; ?>
    <div class="cv-jour">
        <div class="cv-date"><?php if ($avecSite): ?><a class="text-reset text-decoration-none" href="?site=<?= (int)$m['id'] ?>&amp;date=<?= h($j['jour']) ?>"><?= h($m['nom']) ?></a>
            <small><?= h($jl . ' ' . date('d/m', $j['debut'])) ?></small>
            <?php else: ?><?= h($jl . ' ' . date('d/m', $j['debut'])) ?><small><?= $j['aujourdhui'] ? 'aujourd\'hui · en direct' : count($j['agents']) . ' présence(s)' ?></small><?php endif; ?></div>
        <div><?= ptFriseJour($j, 'admin', $delai) ?>
            <?php if ($j['trous']): ?><div class="cv-trous"><i class="fa fa-triangle-exclamation me-1"></i><?= implode(' · ', array_map(function ($t) {
                return date('H\hi', $t[0]) . '–' . date('H\hi', $t[1]) . ' (' . $t[2] . ' manquant' . ($t[2] > 1 ? 's' : '') . ')'; }, array_slice($j['trous'], 0, 4))) . (count($j['trous']) > 4 ? ' …' : '') ?></div><?php endif; ?></div>
        <div class="cv-actions">
            <div class="cv-taux <?= $niv ?>" data-compteur="<?= $taux === null ? '' : (int)round($taux * 100) ?>"><?= $taux === null ? 'Pas de besoin' : round($taux * 100) . ' %' ?></div>
            <?php if ($j['futur']): ?>
            <?php elseif ($j['valide']): ?>
                <span class="cv-valide mt-1" title="<?= h('Validé le ' . date('d/m H\hi', strtotime($j['valide']['valide_le'])) . ($j['valide']['commentaire'] ? ' — ' . $j['valide']['commentaire'] : '')) ?>"><i class="fa fa-check me-1"></i>Validé</span>
                <?php if (ptAdminCan('edit')): ?><form method="post" class="d-inline"><?= ptCsrfField() ?><input type="hidden" name="site" value="<?= (int)$m['id'] ?>"><input type="hidden" name="jour" value="<?= h($j['jour']) ?>">
                    <input type="hidden" name="retour" value="<?= h($retour) ?>"><button class="btn btn-link btn-sm p-0 ms-1 small" name="action" value="devalider">annuler</button></form><?php endif; ?>
            <?php elseif (!$j['aujourdhui'] && ptAdminCan('edit')): ?>
                <span class="cv-attente mt-1 d-inline-block">À valider</span>
                <form method="post" class="mt-1"><?= ptCsrfField() ?><input type="hidden" name="site" value="<?= (int)$m['id'] ?>"><input type="hidden" name="jour" value="<?= h($j['jour']) ?>">
                    <input type="hidden" name="retour" value="<?= h($retour) ?>">
                    <?php if ($j['trous']): ?><input class="form-control form-control-sm mb-1" name="commentaire" maxlength="500" placeholder="Explication pour le client (facultatif)"><?php endif; ?>
                    <button class="btn btn-sm btn-pta w-100" name="action" value="valider"><i class="fa fa-check me-1"></i>Valider</button></form>
                <a class="small" href="pointages.php?site=<?= (int)$m['id'] ?>&amp;du=<?= h($j['jour']) ?>&amp;au=<?= h($j['jour']) ?>&amp;statut=tous">Corriger les pointages</a>
            <?php endif; ?>
        </div>
    </div>
<?php }
?>
<div class="pta-title">
    <div><h1>Couverture des sites</h1>
        <div class="text-muted small">Présence réelle des agents face aux besoins de chaque site. Validez chaque journée : le client voit alors le détail.</div></div>
    <div class="cv-legende" data-visite="cv-legende">
        <span><i style="background:#16a34a"></i>Couvert</span><span><i style="background:#f59e0b"></i>Partiel</span><span><i style="background:#ef4444"></i>Non couvert</span>
        <span><i style="background:#93c5fd"></i>Hors besoins</span><span><i style="background:#1e3a5f"></i>Agent</span>
    </div>
</div>

<?php if (!$site):
    $f = ($_GET['f'] ?? 'jour') === 'valider' ? 'valider' : 'jour';
    // Journées passées à valider (14 derniers jours, sites avec des besoins)
    $aValider = [];
    $chk = $db->prepare("SELECT 1 FROM pt_couverture_jours WHERE mission_id = ? AND jour = ?");
    foreach ($sitesM as $m) {
        $postes = ptPostes((int)$m['id']);
        if (!$postes) continue;
        for ($k = 1; $k <= 14; $k++) {
            $jr = date('Y-m-d', strtotime("-$k days"));
            if (!ptSiteEnMission($m, strtotime($jr . ' 12:00'))) continue;
            $chk->execute([$m['id'], $jr]);
            if (!$chk->fetchColumn()) $aValider[] = [$m, $jr, $postes];
        }
    }
    echo ptaOnglets('f', ['jour' => 'Aujourd\'hui · tous les sites', 'valider' => 'À valider <span class="n' . ($aValider ? ' alerte' : '') . '">' . count($aValider) . '</span>'], $f);
?>
<div class="pta-card" data-visite="cv-liste">
    <?php if ($f === 'jour'):
        [$page, $offset, $nav] = ptaPagination(count($sitesM), 15);
        foreach (array_slice($sitesM, $offset, 15) as $i => $m) cvLigne(ptCouvertureJour((int)$m['id'], $date), $m, $retourQs, true, $i * 70);
        if (!$sitesM): ?><div class="text-muted text-center py-4">Aucun site en mission. <a href="missions.php">Configurez vos sites</a>.</div><?php endif;
        echo $nav;
    else:
        [$page, $offset, $nav] = ptaPagination(count($aValider), 15);
        foreach (array_slice($aValider, $offset, 15) as $i => [$m, $jr, $postes]) cvLigne(ptCouvertureJour((int)$m['id'], $jr, null, ['postes' => $postes]), $m, $retourQs, true, $i * 70);
        if (!$aValider): ?><div class="text-muted text-center py-4"><i class="fa fa-circle-check text-success me-1"></i>Tout est validé sur les 14 derniers jours.</div><?php endif;
        echo $nav;
    endif; ?>
</div>

<?php else:
    $m = ptSite($site);
    if (!$m) { echo '<div class="alert alert-danger">Site introuvable.</div>'; ptAdminFoot(); exit; }
    $res = ptPostesResume($site);
    $fin = strtotime($date); $jours = [];
    for ($k = 6; $k >= 0; $k--) $jours[] = date('Y-m-d', $fin - $k * 86400);
    $postes = ptPostes($site);
    $tot = ['req' => 0, 'couv' => 0];
?>
<div class="pta-card" data-visite="cv-site">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
        <div><a class="small text-muted text-decoration-none" href="couverture.php"><i class="fa fa-arrow-left me-1"></i>Tous les sites</a>
            <h2 class="mb-0 mt-1"><?= h($m['nom']) ?> <span class="text-muted fw-normal small">· <?= h(ptPeriodeTexte($m)) ?></span></h2>
            <div class="small text-muted"><?php if ($res['lignes']): ?><?= h(implode(' + ', $res['lignes'])) ?><?php else: ?>Aucun besoin défini : <a href="mission.php?id=<?= $site ?>">définir les besoins</a><?php endif; ?></div></div>
        <div class="btn-group btn-group-sm">
            <a class="btn btn-outline-secondary" href="?site=<?= $site ?>&amp;date=<?= date('Y-m-d', $fin - 7 * 86400) ?>"><i class="fa fa-chevron-left"></i> 7 jours</a>
            <a class="btn btn-outline-secondary" href="?site=<?= $site ?>">Aujourd'hui</a>
            <?php if ($fin + 86400 <= time()): ?><a class="btn btn-outline-secondary" href="?site=<?= $site ?>&amp;date=<?= date('Y-m-d', min(time(), $fin + 7 * 86400)) ?>">7 jours <i class="fa fa-chevron-right"></i></a><?php endif; ?>
        </div>
    </div>
    <?php foreach (array_reverse($jours) as $i => $jr):
        $j = ptCouvertureJour($site, $jr, null, ['postes' => $postes]);
        $tot['req'] += $j['min_requises']; $tot['couv'] += $j['min_couvertes'];
        cvLigne($j, $m, $retourQs, false, $i * 70);
    endforeach; ?>
    <div class="d-flex justify-content-end gap-3 pt-2 border-top small text-muted">
        <span>Sur 7 jours : <strong><?= $tot['req'] ? round($tot['couv'] / $tot['req'] * 100) . ' %' : '—' ?></strong> des heures prévues couvertes
            (<?= ptFormatDuree((int)$tot['couv']) ?> / <?= ptFormatDuree((int)$tot['req']) ?>)</span>
    </div>
</div>
<?php endif;
ptVisite('admin-couverture');
// Les pourcentages s'animent (compteur) ; la page se met à jour chaque minute, sauf pendant une visite guidée ou une saisie
ptAdminFoot('<script>
document.querySelectorAll("[data-compteur]").forEach(function (el) {
    var v = parseInt(el.getAttribute("data-compteur"), 10); if (isNaN(v) || matchMedia("(prefers-reduced-motion: reduce)").matches) return;
    var t0 = null; function pas(t) { t0 = t0 || t; var p = Math.min(1, (t - t0) / 700); el.textContent = Math.round(v * (1 - Math.pow(1 - p, 3))) + " %"; if (p < 1) requestAnimationFrame(pas); }
    requestAnimationFrame(pas);
});
setInterval(function () { var a = document.activeElement; if (!document.querySelector(".ovv-bulle") && !(a && a.matches && a.matches("input, textarea"))) location.reload(); }, 60000);
</script>');
