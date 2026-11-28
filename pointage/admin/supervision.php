<?php
/** Supervision en direct : un bloc par site actif (état, présents, alertes, ligne du jour), fil d'activité. Pensé pour un écran mural. */
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/../includes/supervision.php';
ptRequireAdmin('view');

if (($_GET['json'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(ptSupervision(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
$donnees = ptSupervision();

ptAdminHead('Supervision', 'supervision', '<link rel="stylesheet" href="' . h(ptUrl('assets/supervision.css')) . '?v=' . PT_ASSETS_V . '">');
?>
<div class="sv" data-sv data-api="<?= h(ptUrl('admin/supervision.php?json=1')) ?>">
    <div class="sv-entete">
        <div>
            <h1 class="sv-titre"><span class="sv-direct"></span> Supervision en direct</h1>
            <div class="sv-sous"><span data-sv-maj>Mis à jour à <?= h($donnees['heure']) ?></span></div>
        </div>
        <div class="sv-horloge" data-sv-horloge><?= date('H:i') ?></div>
        <div class="sv-boutons">
            <button type="button" class="btn btn-sm btn-outline-light" data-sv-son title="Son à chaque nouvelle alerte rouge"><i class="fa fa-volume-xmark me-1"></i><span>Son coupé</span></button>
            <button type="button" class="btn btn-sm btn-pta" data-sv-plein><i class="fa fa-expand me-1"></i>Plein écran</button>
        </div>
    </div>
    <div class="sv-totaux" data-visite="sv-totaux">
        <div class="sv-tot rouge"><b data-t="alerte">0</b><span>site(s) en alerte</span></div>
        <div class="sv-tot orange"><b data-t="attention">0</b><span>à surveiller</span></div>
        <div class="sv-tot vert"><b data-t="ok">0</b><span>sans souci</span></div>
        <div class="sv-tot bleu"><b data-t="presents">0</b><span>agent(s) en poste <small data-t-requis></small></span></div>
    </div>
    <div class="sv-corps">
        <div class="sv-grille" data-sv-grille data-visite="sv-grille"></div>
        <aside class="sv-fil" data-visite="sv-fil">
            <h2><i class="fa fa-wave-square me-1"></i> Activité <small>12 dernières heures</small></h2>
            <div data-sv-fil></div>
        </aside>
    </div>
</div>
<script type="application/json" id="svInitial"><?= json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php
ptVisite('admin-supervision');
ptAdminFoot('<script src="' . h(ptUrl('assets/supervision.js')) . '?v=' . PT_ASSETS_V . '"></script>');
