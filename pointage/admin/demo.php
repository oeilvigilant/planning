<?php
/** Mode démonstration : charger un jeu de données fictif pour présenter l'outil, puis le supprimer. */
require_once __DIR__ . '/_init.php';
$user = ptRequireAdmin('view');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    ptRequireAdmin('create');
    if (!ptCsrfCheck()) { ptFlash('danger', 'Session expirée, réessayez.'); ptRedirect('admin/demo.php'); }
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'charger') {
            ptDemoCharger((int)($user['id'] ?? 0));
            ptFlash('success', 'Démonstration chargée : 3 sites, 6 agents et 14 jours d\'activité. Faites le tour : Accueil, Carte, Qualité…');
        } elseif ($action === 'supprimer') {
            $n = ptDemoSupprimer();
            ptFlash('success', "Données de démonstration supprimées ($n lignes). Vos vraies données n'ont pas été touchées.");
        }
    } catch (Throwable $e) {
        error_log('OV Pointage — démo : ' . $e->getMessage());
        ptFlash('danger', 'Opération impossible : ' . $e->getMessage());
    }
    ptRedirect('admin/demo.php');
}

$E = ptDemoEtat();
$actif = ptDemoActif();
$db = getDB();
if ($actif) {
    $in = implode(',', array_map('intval', $E['missions'])) ?: '0';
    $cpt = [
        'services' => (int)$db->query("SELECT COUNT(*) FROM pt_services WHERE mission_id IN ($in)")->fetchColumn(),
        'passages' => (int)$db->query("SELECT COUNT(*) FROM pt_passages WHERE mission_id IN ($in)")->fetchColumn(),
        'evenements' => (int)$db->query("SELECT COUNT(*) FROM pt_evenements WHERE mission_id IN ($in)")->fetchColumn(),
        'ok' => (int)$db->query("SELECT COUNT(*) FROM pt_ok_controles WHERE mission_id IN ($in)")->fetchColumn(),
    ];
    $lienClient = ptUrl('client/index.php?t=' . ($E['portail_token'] ?? ''));
    $tokA = (string)$db->query("SELECT activation_token FROM pt_acces WHERE agent_id = " . (int)$E['agents'][0])->fetchColumn();
    $lienAgent = $tokA !== '' ? ptUrl('activer.php?t=' . $tokA) : '';
}

ptAdminHead('Mode démonstration', 'parametres');
?>
<div class="pta-title"><div><h1>Mode démonstration</h1>
    <div class="text-muted small">Pour présenter l'outil à un prospect avec des données réalistes, sans montrer les vôtres.</div></div></div>

<?php if (!$actif): ?>
<div class="row g-3">
    <div class="col-lg-7">
        <div class="pta-card" data-visite="demo-contenu">
            <h2><i class="fa fa-wand-magic-sparkles me-1 text-warning"></i> Ce qui sera créé</h2>
            <ul class="mb-3">
                <li><strong>3 sites</strong> autour de Paris (résidence, centre commercial, entrepôt), avec position, rondes QR et consignes ;</li>
                <li><strong>6 agents</strong> fictifs, affectés aux sites ;</li>
                <li><strong>14 jours d'activité</strong> : vacations, rondes, main courante, incidents traités, contrôles « Êtes-vous OK ? » ;</li>
                <li><strong>2 agents en poste</strong> en ce moment, visibles sur la carte ;</li>
                <li>un <strong>accès client</strong> et un <strong>lien agent</strong> à ouvrir sur votre téléphone.</li>
            </ul>
            <div class="small text-muted mb-3">Tous les noms portent la mention « (démo) ». Les sites de démonstration ne déclenchent <strong>aucune alerte ni aucun e-mail</strong> automatique.</div>
            <?php if (ptAdminCan('create')): ?>
            <form method="post"><?= ptCsrfField() ?><input type="hidden" name="action" value="charger">
                <button class="btn btn-pta px-4"><i class="fa fa-play me-1"></i>Charger la démonstration</button></form>
            <?php else: ?><div class="alert alert-secondary small mb-0">Votre compte ne permet pas de créer des données.</div><?php endif; ?>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="pta-card">
            <h2><i class="fa fa-circle-info me-1 text-warning"></i> Bon à savoir</h2>
            <p class="small mb-2">Un bouton « Supprimer la démonstration » efface tout ce qui a été créé, et uniquement cela.</p>
            <?php if (ptHasPlanning()): ?>
                <p class="small mb-0 text-danger"><i class="fa fa-triangle-exclamation me-1"></i>Cet outil partage sa base avec le planning : les agents et sites de démo y apparaîtront aussi tant qu'ils ne sont pas supprimés. L'idéal est une installation dédiée aux démonstrations (ex. demo.votre-domaine.fr).</p>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php else: ?>
<div class="alert alert-warning d-flex align-items-center gap-2"><i class="fa fa-wand-magic-sparkles"></i>
    <div>Démonstration chargée le <?= date('d/m/Y à H:i', strtotime($E['cree_le'])) ?> : <?= $cpt['services'] ?> vacations, <?= $cpt['passages'] ?> passages de ronde, <?= $cpt['evenements'] ?> événements, <?= $cpt['ok'] ?> contrôles « Êtes-vous OK ? ».</div></div>
<div class="row g-3">
    <div class="col-lg-7">
        <div class="pta-card" data-visite="demo-parcours">
            <h2><i class="fa fa-route me-1 text-warning"></i> Parcours de présentation conseillé</h2>
            <ol class="mb-0">
                <li class="mb-2"><a href="index.php">Accueil</a> : agents en poste, alertes, mise en route.</li>
                <li class="mb-2"><a href="carte.php">Carte en direct</a> : les 2 agents en poste.</li>
                <li class="mb-2"><a href="qualite.php">Qualité</a> : indice sur 100, ponctualité, rondes, par agent.</li>
                <li class="mb-2"><a href="evenements.php?du=<?= date('Y-m-d', strtotime('-15 days')) ?>">Événements</a> : incidents traités, main courante, alerte « sans réponse ».</li>
                <li class="mb-2"><a href="rondes.php">Rondes</a> et <a href="rapports.php">Rapports</a> PDF.</li>
                <li class="mb-2">Le <strong>portail client</strong> (ci-contre) : ce que voit votre client.</li>
                <li>L'<strong>application agent</strong> sur votre téléphone (ci-contre) : prise de service, ronde, SOS, « Êtes-vous OK ? ».</li>
            </ol>
        </div>
        <?php if (ptAdminCan('create')): ?>
        <form method="post" class="pta-card" onsubmit="return confirm('Supprimer toutes les données de démonstration ? Vos vraies données ne sont pas touchées.')">
            <?= ptCsrfField() ?><input type="hidden" name="action" value="supprimer">
            <h2><i class="fa fa-broom me-1 text-warning"></i> Après la présentation</h2>
            <button class="btn btn-outline-danger"><i class="fa fa-trash me-1"></i>Supprimer la démonstration</button>
        </form>
        <?php endif; ?>
    </div>
    <div class="col-lg-5">
        <div class="pta-card" data-visite="demo-liens">
            <h2><i class="fa fa-handshake me-1 text-warning"></i> Portail client (démo)</h2>
            <div class="pta-link-box mb-2"><?= h($lienClient) ?></div>
            <a class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener" href="<?= h($lienClient) ?>"><i class="fa fa-up-right-from-square me-1"></i>Ouvrir</a>
            <hr>
            <h2><i class="fa fa-mobile-screen me-1 text-warning"></i> Application agent (démo)</h2>
            <?php if ($lienAgent): ?>
                <div class="small text-muted mb-2">Scannez avec votre téléphone, choisissez un code PIN : vous êtes « Karim BELKACEM (démo) », affecté à la résidence et à l'entrepôt.</div>
                <div class="d-flex gap-3 align-items-center flex-wrap">
                    <div id="qrAgent" class="bg-white p-2 rounded border"></div>
                    <div class="flex-grow-1" style="min-width:180px"><div class="pta-link-box mb-2"><?= h($lienAgent) ?></div>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-copy="<?= h($lienAgent) ?>"><i class="fa fa-copy me-1"></i>Copier</button></div>
                </div>
            <?php else: ?>
                <div class="small text-muted">Le lien a déjà servi : l'agent de démo est activé sur un téléphone. Connectez-vous avec le PIN choisi.</div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>
<?php
ptVisite('admin-demo');
$qr = $actif && $lienAgent ? '<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script><script>new QRCode(document.getElementById("qrAgent"), { text: ' . json_encode($lienAgent) . ', width: 140, height: 140 });</script>' : '';
ptAdminFoot($qr . '<script>document.addEventListener("click", function (e) { var b = e.target.closest("[data-copy]"); if (!b) return; navigator.clipboard.writeText(b.getAttribute("data-copy")).then(function () { b.innerHTML = "<i class=\"fa fa-check me-1\"></i>Copié"; }); });</script>');
