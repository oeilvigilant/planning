<?php
/** Sites (missions) : en mission par défaut, besoins, agents, présents ; création ou import d'une mission existante. */
require_once __DIR__ . '/_init.php';
ptRequireAdmin('view');
$db = getDB();

// Import d'une mission existante (créée ailleurs, ex. dans le planning) : elle devient gérée par l'outil
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'importer') {
    ptRequireAdmin('create');
    if (!ptCsrfCheck()) { ptFlash('danger', 'Session expirée, réessayez.'); ptRedirect('admin/missions.php'); }
    $mid = (int)($_POST['mission_id'] ?? 0);
    $st = $db->prepare("UPDATE missions SET pt_gere = 1, pt_date_debut = COALESCE(pt_date_debut, CURDATE()) WHERE id = ? AND pt_gere = 0");
    $st->execute([$mid]);
    if ($st->rowCount()) {
        ptFlash('success', 'Mission importée : précisez sa période, ses besoins, sa position et ses agents.');
        ptRedirect('admin/mission.php?id=' . $mid);
    }
    ptRedirect('admin/missions.php');
}

$filtre = in_array($_GET['f'] ?? '', ['mission', 'terminees', 'tous'], true) ? $_GET['f'] : 'mission';
$auj = date('Y-m-d');
$conds = [
    'mission'   => "m.actif = 1 AND (m.pt_date_fin IS NULL OR m.pt_date_fin >= '$auj')",
    'terminees' => "(m.actif = 0 OR m.pt_date_fin < '$auj')",
    'tous'      => '1 = 1',
];
$compte = function (string $c) use ($db) { return (int)$db->query("SELECT COUNT(*) FROM missions m WHERE m.pt_gere = 1 AND $c")->fetchColumn(); };
$total = $compte($conds[$filtre]);
[$page, $offset, $nav] = ptaPagination($total, 25);

$missions = $db->query("SELECT m.*, c.nom AS client_nom,
        (SELECT COUNT(*) FROM mission_agents ma WHERE ma.mission_id = m.id) AS nb_agents,
        (SELECT COUNT(*) FROM pt_services s WHERE s.mission_id = m.id AND s.fin_retenu IS NULL AND s.statut <> 'annule') AS nb_presents
    FROM missions m LEFT JOIN clients c ON c.id = m.client_id
    WHERE m.pt_gere = 1 AND {$conds[$filtre]}
    ORDER BY m.actif DESC, (m.pt_date_debut > '$auj'), m.nom LIMIT 25 OFFSET $offset")->fetchAll();
$importables = $db->query("SELECT m.id, m.nom, c.nom AS client_nom FROM missions m LEFT JOIN clients c ON c.id = m.client_id
    WHERE m.pt_gere = 0 AND m.actif = 1 ORDER BY m.nom")->fetchAll();

ptAdminHead('Sites', 'sites');
?>
<div class="pta-title">
    <div>
        <h1>Sites et missions</h1>
        <div class="text-muted small">Période de mission, besoins en agents, affectations, position et contact de chaque site.</div>
    </div>
    <?php if (ptAdminCan('create')): ?>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($importables): ?>
        <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#importer"><i class="fa fa-file-import me-1"></i>Importer une mission existante</button>
        <?php endif; ?>
        <a class="btn btn-sm btn-pta" href="mission.php"><i class="fa fa-plus me-1"></i>Nouveau site</a>
    </div>
    <?php endif; ?>
</div>

<?php if ($importables && ptAdminCan('create')): ?>
<form method="post" class="collapse pta-card" id="importer">
    <?= ptCsrfField() ?><input type="hidden" name="action" value="importer">
    <h2><i class="fa fa-file-import me-1 text-warning"></i> Importer une mission existante</h2>
    <div class="small text-muted mb-2">Missions déjà créées (par exemple dans le planning) mais pas encore suivies ici.</div>
    <div class="d-flex gap-2 flex-wrap">
        <select class="form-select form-select-sm" name="mission_id" style="max-width:420px" required>
            <?php foreach ($importables as $im): ?><option value="<?= (int)$im['id'] ?>"><?= h($im['nom'] . ($im['client_nom'] ? ' — ' . $im['client_nom'] : '')) ?></option><?php endforeach; ?>
        </select>
        <button class="btn btn-sm btn-pta">Importer et configurer</button>
    </div>
</form>
<?php endif; ?>

<?= ptaOnglets('f', [
    'mission'   => 'En mission et à venir <span class="n">' . $compte($conds['mission']) . '</span>',
    'terminees' => 'Terminées / inactives <span class="n">' . $compte($conds['terminees']) . '</span>',
    'tous'      => 'Toutes',
], $filtre) ?>

<div class="pta-card p-0">
<div class="table-responsive">
<table class="pta-table">
    <thead><tr><th class="ps-3">Site</th><th>Mission</th><th>Besoins</th><th class="text-center">Agents</th><th class="text-center">Présents</th><th>Position</th><th class="text-end pe-3"></th></tr></thead>
    <tbody>
    <?php foreach ($missions as $m): $res = ptPostesResume((int)$m['id']); [$eLib, $eCls] = ptEtatMissionBadge(ptEtatMission($m)); ?>
        <tr class="<?= $m['actif'] ? '' : 'opacity-50' ?>">
            <td class="ps-3"><a class="fw-semibold text-decoration-none text-reset" href="mission.php?id=<?= (int)$m['id'] ?>"><?= h($m['nom']) ?></a>
                <div class="text-muted small"><?= h($m['client_nom'] ?: 'Sans client') ?></div></td>
            <td class="small"><span class="pta-badge <?= $eCls ?>"><?= h($eLib) ?></span><div class="text-muted mt-1"><?= h(ptPeriodeTexte($m)) ?></div></td>
            <td class="small">
                <?php if ($res['lignes']): ?>
                    <?php foreach ($res['lignes'] as $l): ?><div><?= h($l) ?></div><?php endforeach; ?>
                    <div class="text-muted"><?= (int)$res['heures_semaine'] ?> h / semaine</div>
                <?php else: ?><span class="pta-badge wait">Besoins à définir</span><?php endif; ?>
            </td>
            <td class="text-center"><span class="fw-bold"><?= (int)$m['nb_agents'] ?></span></td>
            <td class="text-center"><?php if ((int)$m['nb_presents']): ?><span class="pta-badge ok"><i class="fa fa-circle fa-beat-fade me-1" style="font-size:.5rem"></i><?= (int)$m['nb_presents'] ?></span><?php else: ?><span class="text-muted">0</span><?php endif; ?></td>
            <td class="small"><?= $m['pt_latitude'] ? '<span class="pta-badge ok"><i class="fa fa-location-dot me-1"></i>' . (int)$m['pt_rayon_m'] . ' m</span>' : '<span class="pta-badge wait">À positionner</span>' ?></td>
            <td class="text-end pe-3 text-nowrap">
                <a class="btn btn-sm btn-outline-secondary" href="couverture.php?site=<?= (int)$m['id'] ?>" title="Couverture"><i class="fa fa-chart-gantt"></i></a>
                <a class="btn btn-sm btn-pta" href="mission.php?id=<?= (int)$m['id'] ?>"><i class="fa fa-pen me-1"></i>Configurer</a></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$missions): ?><tr><td colspan="7" class="text-center text-muted py-4">Aucun site dans cette liste.
        <?php if ($filtre === 'mission'): ?><a href="mission.php">Créez un site</a><?= $importables ? ' ou importez une mission existante' : '' ?>.<?php endif; ?></td></tr><?php endif; ?>
    </tbody>
</table>
</div>
<?= $nav ?>
</div>
<?php ptVisite('admin-sites');
ptAdminFoot();
