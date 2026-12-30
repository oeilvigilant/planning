<?php
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/suivi_agents.php';
requireLogin();
requirePerm('agents', 'view');
requirePerm('planning', 'view');
ensureMissionsSchema();

$db = getDB();

// ── Mois et filtres ───────────────────────────────────────────────────────────
$mois  = (int)($_GET['mois']  ?? date('n'));
$annee = (int)($_GET['annee'] ?? date('Y'));
if ($mois < 1 || $mois > 12 || $annee < 2000 || $annee > 2100) { $mois = (int)date('n'); $annee = (int)date('Y'); }
$moisCourant = $mois === (int)date('n') && $annee === (int)date('Y');

$choix = [
    'presence' => ['' => 'Tous', 'poste' => 'En poste maintenant', 'jour' => 'Travaille aujourd\'hui'],
    'contrat'  => ['' => 'Tous', 'a_regler' => 'À régler (sans contrat ou non signé)', 'sans' => 'Sans contrat', 'non_signe' => 'Non signé',
                   'signe' => 'Signé', 'bientot' => 'Se termine sous ' . SUIVI_JOURS_FIN_PROCHE . ' jours', 'termine' => 'Terminé'],
    'decalage' => ['' => 'Tous', 'oui' => 'Avec décalage', 'plus' => 'Trop d\'heures planifiées', 'moins' => 'Pas assez d\'heures planifiées',
                   'hors' => 'Planifié hors contrat', 'ok' => 'Sans décalage'],
];
$f = ['mission' => (int)($_GET['mission'] ?? 0), 'q' => is_string($_GET['q'] ?? '') ? trim($_GET['q'] ?? '') : ''];
foreach ($choix as $cle => $options) {
    $v = $_GET[$cle] ?? '';
    $f[$cle] = is_string($v) && isset($options[$v]) ? $v : '';
}
if (!$moisCourant) $f['presence'] = '';   // « maintenant » n'a de sens que sur le mois en cours

$lien = function (array $change) use ($mois, $annee, $f): string {
    $p = array_merge(['mois' => $mois, 'annee' => $annee], $f, $change);
    return 'suivi.php?' . http_build_query(array_filter($p, function ($v) { return $v !== '' && $v !== 0; }));
};

// ── Données ───────────────────────────────────────────────────────────────────
$missions = $db->query("SELECT id, nom, actif FROM missions ORDER BY actif DESC, nom")->fetchAll();
$tous     = suiviAgents($db, $mois, $annee);
// Les compteurs suivent la mission et la recherche, pas les autres filtres
$base     = array_filter($tous, function ($s) use ($f) { return suiviCorrespond($s, ['mission' => $f['mission'], 'q' => $f['q']]); });
$lignes   = array_filter($base, function ($s) use ($f) { return suiviCorrespond($s, $f); });

$compteurs = [
    ['presence', 'poste',    'En poste maintenant',         'fa-user-check',          'green'],
    ['presence', 'jour',     'Travaillent aujourd\'hui',    'fa-calendar-day',        'navy'],
    ['contrat',  'a_regler', 'Contrats à régler',           'fa-file-circle-xmark',   'red'],
    ['contrat',  'bientot',  'Se terminent sous ' . SUIVI_JOURS_FIN_PROCHE . ' jours', 'fa-hourglass-half', 'gold'],
    ['decalage', 'oui',      'Décalages avec le planning',  'fa-scale-unbalanced',    'red'],
];

$precedent = $mois === 1  ? ['mois' => 12, 'annee' => $annee - 1] : ['mois' => $mois - 1, 'annee' => $annee];
$suivant   = $mois === 12 ? ['mois' => 1,  'annee' => $annee + 1] : ['mois' => $mois + 1, 'annee' => $annee];
$filtreActif = $f['mission'] || $f['q'] !== '' || $f['presence'] || $f['contrat'] || $f['decalage'];

$heures  = function (float $n): string { return str_replace(',00', '', number_format($n, 2, ',', ' ')) . ' h'; };
$jourMois = function (string $d): string { return date('d/m', strtotime($d)); };
$horaire = function (array $l): string { return formatHeureCourte($l['heure_debut']) . ' – ' . formatHeureCourte($l['heure_fin']); };

$pageTitle     = 'Suivi des agents';
$currentModule = 'agents-suivi';
$extraCss = '<style>
.suivi-tile { text-decoration:none; padding:0.75rem 0.9rem; gap:0.7rem; height:100%; border:2px solid transparent; }
.suivi-tile .stat-icon { width:38px; height:38px; font-size:1rem; flex-shrink:0; }
.suivi-tile .stat-value { font-size:1.35rem; }
.suivi-tile:hover, .suivi-tile:focus-visible { border-color:rgba(201,168,76,0.5); }
.suivi-tile.actif { border-color:var(--ov-gold); }
.suivi-filtres label { font-size:0.75rem; color:#6b7280; margin-bottom:2px; }
.suivi-table td { font-size:0.84rem; vertical-align:top; }
.suivi-sous { font-size:0.76rem; color:#6b7280; }
.suivi-b { display:inline-block; padding:2px 8px; border-radius:20px; font-size:0.72rem; font-weight:600; white-space:nowrap; }
.suivi-b.vert  { background:#dcfce7; color:#166534; }
.suivi-b.rouge { background:#fee2e2; color:#b91c1c; }
.suivi-b.ambre { background:#fef3c7; color:#92400e; }
.suivi-b.bleu  { background:#e0e7ff; color:#3730a3; }
.suivi-b.gris  { background:#f3f4f6; color:#4b5563; }
.suivi-contrat + .suivi-contrat { margin-top:0.45rem; }
</style>';
require_once __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex align-items-center gap-2 mb-3 flex-wrap">
    <a href="<?= h($lien($precedent)) ?>" class="btn btn-ov-secondary btn-sm" aria-label="Mois précédent"><i class="fa fa-chevron-left"></i></a>
    <strong style="min-width:130px;text-align:center;color:var(--ov-navy)"><?= h(formatMois($mois, $annee)) ?></strong>
    <a href="<?= h($lien($suivant)) ?>" class="btn btn-ov-secondary btn-sm" aria-label="Mois suivant"><i class="fa fa-chevron-right"></i></a>
    <?php if (!$moisCourant): ?>
    <a href="<?= h($lien(['mois' => (int)date('n'), 'annee' => (int)date('Y')])) ?>" class="btn btn-ov-secondary btn-sm">Mois en cours</a>
    <?php endif; ?>
</div>

<div class="row g-2 mb-3">
    <?php foreach ($compteurs as [$cle, $val, $libelle, $icone, $couleur]):
        if ($cle === 'presence' && !$moisCourant) continue;
        $n = count(array_filter($base, function ($s) use ($cle, $val) { return suiviCorrespond($s, [$cle => $val]); }));
        $actif = $f[$cle] === $val; ?>
    <div class="col-6 col-md-4 col-xl">
        <a href="<?= h($lien([$cle => $actif ? '' : $val])) ?>" class="stat-card suivi-tile <?= $actif ? 'actif' : '' ?>"
           title="<?= $actif ? 'Retirer ce filtre' : 'Afficher uniquement ces agents' ?>">
            <div class="stat-icon <?= $couleur === 'red' && !$n ? 'green' : $couleur ?>"><i class="fa <?= $icone ?>"></i></div>
            <div><div class="stat-value"><?= $n ?></div><div class="stat-label"><?= h($libelle) ?></div></div>
        </a>
    </div>
    <?php endforeach; ?>
</div>

<div class="ov-card">
    <div class="ov-card-header">
        <form method="GET" class="suivi-filtres d-flex gap-2 align-items-end flex-wrap w-100" id="suiviFiltres">
            <input type="hidden" name="mois" value="<?= $mois ?>">
            <input type="hidden" name="annee" value="<?= $annee ?>">
            <div>
                <label for="f-mission">Mission</label>
                <select name="mission" id="f-mission" class="form-select form-select-sm" style="max-width:220px">
                    <option value="">Toutes</option>
                    <?php foreach ($missions as $m): ?>
                    <option value="<?= $m['id'] ?>" <?= $f['mission'] === (int)$m['id'] ? 'selected' : '' ?>><?= h($m['nom']) ?><?= $m['actif'] ? '' : ' (inactive)' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php foreach (['presence' => 'Présence', 'contrat' => 'Contrat', 'decalage' => 'Décalage'] as $cle => $libelle):
                if ($cle === 'presence' && !$moisCourant) continue; ?>
            <div>
                <label for="f-<?= $cle ?>"><?= $libelle ?></label>
                <select name="<?= $cle ?>" id="f-<?= $cle ?>" class="form-select form-select-sm" style="max-width:220px">
                    <?php foreach ($choix[$cle] as $v => $t): ?>
                    <option value="<?= h($v) ?>" <?= $f[$cle] === (string)$v ? 'selected' : '' ?>><?= h($t) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endforeach; ?>
            <div>
                <label for="f-q">Agent</label>
                <input type="search" name="q" id="f-q" value="<?= h($f['q']) ?>" class="form-control form-control-sm" placeholder="Nom ou matricule" style="width:160px">
            </div>
            <button class="btn btn-sm btn-ov-primary" aria-label="Filtrer"><i class="fa fa-search"></i></button>
            <?php if ($filtreActif): ?>
            <a href="<?= h('suivi.php?mois=' . $mois . '&annee=' . $annee) ?>" class="btn btn-sm btn-ov-secondary">Tout afficher</a>
            <?php endif; ?>
            <span class="ms-auto suivi-sous"><?= count($lignes) ?> agent<?= count($lignes) > 1 ? 's' : '' ?></span>
        </form>
    </div>
    <div class="ov-card-body p-0">
        <?php if (!$lignes): ?>
        <div class="text-center py-5 text-muted">
            <i class="fa fa-user-clock fa-2x mb-2 d-block opacity-25"></i>
            <?= $filtreActif ? 'Aucun agent ne correspond à ces filtres.' : 'Aucun agent planifié ni sous contrat sur ' . h(formatMois($mois, $annee)) . '.' ?>
        </div>
        <?php else: ?>
        <div class="table-responsive">
        <table class="ov-table suivi-table">
            <thead>
                <tr>
                    <th>Agent</th>
                    <?php if ($moisCourant): ?><th>Présence</th><?php endif; ?>
                    <th>Missions du mois</th>
                    <th>Contrat</th>
                    <th>Décalage contrat / planning</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($lignes as $id => $s): $a = $s['agent']; $p = $s['presence']; $d = $s['decalage']; ?>
            <tr>
                <td>
                    <a href="view.php?id=<?= $id ?>" class="fw-600" style="color:var(--ov-navy);text-decoration:none"><?= h($a['prenom'] . ' ' . $a['nom']) ?></a>
                    <?php if (!$a['actif']): ?><span class="suivi-b gris">Désactivé</span><?php endif; ?>
                    <div class="suivi-sous"><?= h($a['matricule'] ?: '—') ?></div>
                    <?php if ($a['telephone']): ?>
                    <div class="suivi-sous"><a href="tel:<?= h(preg_replace('/[^0-9+]/', '', $a['telephone'])) ?>" style="color:inherit"><?= h($a['telephone']) ?></a></div>
                    <?php endif; ?>
                </td>

                <?php if ($moisCourant):
                    $aVenir = $p['prochain'] && $p['prochain']['date_travail'] === date('Y-m-d'); ?>
                <td>
                    <?php if ($p['en_poste']): ?>
                        <span class="suivi-b vert">En poste</span>
                        <div class="suivi-sous"><?= h($horaire($p['en_poste'])) ?> · <?= h($p['en_poste']['mission'] ?? '—') ?></div>
                    <?php elseif ($aVenir): ?>
                        <span class="suivi-b bleu">Attendu aujourd'hui</span>
                        <div class="suivi-sous"><?= h($horaire($p['prochain'])) ?> · <?= h($p['prochain']['mission'] ?? '—') ?></div>
                    <?php elseif ($p['aujourdhui']): ?>
                        <span class="suivi-b gris">Service du jour terminé</span>
                        <div class="suivi-sous"><?= h($horaire($p['aujourdhui'])) ?> · <?= h($p['aujourdhui']['mission'] ?? '—') ?></div>
                    <?php elseif ($p['prochain']): ?>
                        <span class="suivi-sous">Prochain : <?= $jourMois($p['prochain']['date_travail']) ?>, <?= h($horaire($p['prochain'])) ?></span>
                    <?php else: ?>
                        <span class="suivi-sous">Rien de prévu</span>
                    <?php endif; ?>
                </td>
                <?php endif; ?>

                <td>
                    <?php foreach ($s['missions'] as $mid => $m): ?>
                    <div>
                        <a href="../planning/index.php?vue=mois&amp;mission=<?= $mid ?>&amp;mois=<?= $mois ?>&amp;annee=<?= $annee ?>" style="color:inherit" title="Ouvrir le planning"><?= h($m['nom']) ?></a>
                        <span class="suivi-sous"><?= $heures($m['heures']) ?></span>
                    </div>
                    <?php endforeach; ?>
                    <?php if (!$s['missions']): ?><span class="suivi-sous">Pas planifié ce mois</span><?php endif; ?>
                </td>

                <td>
                    <?php foreach ($s['contrats'] as $c): ?>
                    <div class="suivi-contrat">
                        <a href="contrat.php?id=<?= $id ?>&amp;contrat_id=<?= $c['id'] ?>" style="color:inherit" title="Ouvrir le contrat"><?= h($c['type_contrat'] ?: 'Contrat') ?></a>
                        <?php if ($c['date_debut']): ?>
                        <?= $c['date_fin'] ? h('du ' . formatDate($c['date_debut']) . ' au ' . formatDate($c['date_fin'])) : h('depuis le ' . formatDate($c['date_debut'])) ?>
                        <?php endif; ?>
                        <div class="mt-1">
                            <?php if ($c['signe']): ?><span class="suivi-b vert">Signé</span>
                            <?php else: ?><span class="suivi-b ambre">Non signé<?= $c['envoye'] ? ' · lien envoyé' : '' ?></span><?php endif; ?>
                            <?php if (!$c['date_debut']): ?><span class="suivi-b ambre">Dates à compléter</span><?php endif; ?>
                            <?php if ($c['statut'] !== 'actif'): ?><span class="suivi-b gris">Archivé</span><?php endif; ?>
                            <?php if ($c['date_fin'] && $c['date_fin'] < date('Y-m-d')): ?><span class="suivi-b gris">Terminé</span><?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php if (in_array('bientot', $s['etats'], true)): ?>
                    <div class="mt-1"><span class="suivi-b ambre">Se termine bientôt</span></div>
                    <?php endif; ?>
                    <?php if (in_array('sans', $s['etats'], true)): ?>
                    <span class="suivi-b rouge">Sans contrat</span>
                    <?php if (canDo('agents', 'edit')): ?>
                    <div class="suivi-sous mt-1"><a href="contrat.php?id=<?= $id ?>&amp;action=new">Créer le contrat</a></div>
                    <?php endif; ?>
                    <?php endif; ?>
                </td>

                <td>
                    <?php if ($d['ecart'] !== null): ?>
                        <?php if ($d['ecart'] > 0): ?><span class="suivi-b rouge"><?= $heures($d['ecart']) ?> en trop au planning</span>
                        <?php elseif ($d['ecart'] < 0): ?><span class="suivi-b ambre"><?= $heures(-$d['ecart']) ?> manquantes au planning</span>
                        <?php else: ?><span class="suivi-b vert">Heures conformes</span><?php endif; ?>
                        <div class="suivi-sous"><?= $heures($d['planning']) ?> planifiées pour <?= $heures($d['contrat']) ?> au contrat</div>
                    <?php elseif ($s['contrats']): ?>
                        <span class="suivi-b gris">Heures non comparables</span>
                        <div class="suivi-sous">Dates ou heures du contrat à compléter</div>
                    <?php endif; ?>
                    <?php if ($d['hors']): $nb = count($d['hors']); ?>
                        <div class="mt-1"><span class="suivi-b rouge"><?= $nb ?> jour<?= $nb > 1 ? 's' : '' ?> hors contrat</span></div>
                        <div class="suivi-sous" title="<?= h(implode(', ', array_map($jourMois, $d['hors']))) ?>"><?= h(implode(', ', array_map($jourMois, array_slice($d['hors'], 0, 5)))) ?><?= $nb > 5 ? '…' : '' ?></div>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<p class="suivi-sous mt-2">
    <i class="fa fa-circle-info me-1"></i>Les heures sont comparées sur toute la durée du contrat, toutes missions confondues.
    Pour un contrat « par mois », la comparaison porte sur le mois affiché.
</p>

<?php
$extraJs = '<script>
document.querySelectorAll("#suiviFiltres select").forEach(function (s) {
    s.addEventListener("change", function () { s.form.submit(); });
});
</script>';
include __DIR__ . '/../../includes/footer.php';
