<?php
/** Tableau de bord qualité : indice global, ponctualité, zone, rondes, « Êtes-vous OK ? », incidents ; par site et par agent. */
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/../includes/qualite.php';
ptRequireAdmin('view');
$db = getDB();

$du = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['du'] ?? '') ? $_GET['du'] : date('Y-m-d', strtotime('-29 days'));
$au = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['au'] ?? '') ? $_GET['au'] : date('Y-m-d');
if ($au < $du) [$du, $au] = [$au, $du];
if ((strtotime($au) - strtotime($du)) > 366 * 86400) $du = date('Y-m-d', strtotime($au . ' -366 days'));
$site = (int)($_GET['site'] ?? 0);
$sites = $db->query("SELECT id, nom FROM missions WHERE actif = 1 ORDER BY nom")->fetchAll();

$q = ptQualite($du, $au, $site);
$g = $q['global'];
$raccourcis = ['7 jours' => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')], '30 jours' => [date('Y-m-d', strtotime('-29 days')), date('Y-m-d')],
               'Ce mois' => [date('Y-m-01'), date('Y-m-d')], 'Mois dernier' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month'))]];

$kpis = [
    ['Ponctualité', 'fa-clock', $g['ponctualite'], $g['ponct_base'] ? "{$g['ponct_ok']} prises de service à l'heure sur {$g['ponct_base']}" : 'Aucun horaire prévu sur la période'],
    ['Pointages dans la zone', 'fa-location-dot', $g['zone'], $g['zone_base'] ? "{$g['zone_ok']} services pointés sur place sur {$g['zone_base']}" : 'Aucun pointage géolocalisé'],
    ['Rondes réalisées', 'fa-route', $g['rondes'], $g['ronde_attendu'] ? "{$g['ronde_fait']} passages sur {$g['ronde_attendu']} attendus" . ($g['pass_zone_t'] !== null ? ' · ' . ptPct($g['pass_zone_t']) . ' sur place' : '') : 'Aucune fréquence de ronde imposée'],
    ['« Êtes-vous OK ? »', 'fa-user-shield', $g['ok'], $g['ok_base'] ? "{$g['ok_temps']} réponses à temps sur {$g['ok_base']}" . ($g['ok_delai'] !== null ? ' · réponse en ' . ptDureeCourte($g['ok_delai']) : '') : 'Contrôle non activé sur la période'],
    ['Incidents traités', 'fa-triangle-exclamation', $g['inc_clos_t'], $g['inc'] ? "{$g['inc_clos']} clos sur {$g['inc']}" . ($g['inc_delai'] !== null ? ' · pris en charge en ' . ptDureeCourte($g['inc_delai']) : '') : 'Aucun incident sur la période'],
];
$couleurs = ['bon' => '#16a34a', 'moyen' => '#d97706', 'faible' => '#dc2626', 'na' => '#9ca3af'];

ptAdminHead('Qualité', 'qualite', '<style>
.qk-v { font-size: 1.9rem; font-weight: 800; line-height: 1; }
.qk-barre { height: 6px; background: #eef0f4; border-radius: 4px; overflow: hidden; margin: 8px 0 6px; }
.qk-barre i { display: block; height: 100%; border-radius: 4px; }
.q-bon { color: #16a34a; } .q-moyen { color: #d97706; } .q-faible { color: #dc2626; } .q-na { color: #9ca3af; }
.q-pastille { display: inline-block; min-width: 46px; text-align: center; padding: 3px 8px; border-radius: 20px; font-weight: 700; font-size: .8rem; color: #fff; }
.q-jauge { width: 150px; height: 150px; }
@media print { .pta-top, .ovv-btn, form.pta-card, .no-print { display: none !important; } .pta-card { break-inside: avoid; } }
</style>');
?>
<div class="pta-title">
    <div><h1>Qualité de la prestation</h1>
        <div class="text-muted small">Du <?= date('d/m/Y', strtotime($du)) ?> au <?= date('d/m/Y', strtotime($au)) ?><?= $site ? ' · ' . h(array_column($sites, 'nom', 'id')[$site] ?? '') : ' · tous les sites' ?></div></div>
    <button type="button" class="btn btn-sm btn-outline-secondary no-print" onclick="window.print()"><i class="fa fa-print me-1"></i>Imprimer / PDF</button>
</div>

<form class="pta-card py-3 row g-2 align-items-end" method="get" data-visite="q-filtre">
    <div class="col-6 col-md-2"><label class="form-label small mb-1">Du</label><input class="form-control form-control-sm" type="date" name="du" value="<?= h($du) ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-1">Au</label><input class="form-control form-control-sm" type="date" name="au" value="<?= h($au) ?>"></div>
    <div class="col-12 col-md-3"><label class="form-label small mb-1">Site</label>
        <select class="form-select form-select-sm" name="site"><option value="0">Tous les sites</option>
            <?php foreach ($sites as $s): ?><option value="<?= (int)$s['id'] ?>" <?= $site === (int)$s['id'] ? 'selected' : '' ?>><?= h($s['nom']) ?></option><?php endforeach; ?>
        </select></div>
    <div class="col-12 col-md-5 d-flex flex-wrap gap-1 align-items-end">
        <button class="btn btn-sm btn-pta"><i class="fa fa-filter me-1"></i>Afficher</button>
        <?php foreach ($raccourcis as $lib => [$a, $b]): ?>
            <a class="btn btn-sm btn-outline-secondary" href="?du=<?= $a ?>&amp;au=<?= $b ?>&amp;site=<?= $site ?>"><?= h($lib) ?></a>
        <?php endforeach; ?>
    </div>
</form>

<?php if (!$g['services'] && !$g['ok_base'] && !$g['inc']): ?>
    <div class="pta-card text-center text-muted py-5"><i class="fa fa-chart-line fa-2x mb-2 d-block"></i>Aucune activité sur cette période.
        <div class="small mt-1">Les indicateurs apparaissent dès les premières prises de service.</div></div>
<?php else:
    $niv = ptQualiteNiveau($g['indice'] === null ? null : (float)$g['indice'], true);
    $pctJ = $g['indice'] ?? 0; $circ = 2 * M_PI * 60; ?>
<div class="row g-3 mb-1">
    <div class="col-lg-4">
        <div class="pta-card h-100 text-center" data-visite="q-indice">
            <h2>Indice qualité</h2>
            <svg class="q-jauge" viewBox="0 0 150 150" role="img" aria-label="Indice qualité <?= $g['indice'] ?? 'non mesuré' ?> sur 100">
                <circle cx="75" cy="75" r="60" fill="none" stroke="#eef0f4" stroke-width="14"/>
                <circle cx="75" cy="75" r="60" fill="none" stroke="<?= $couleurs[$niv] ?>" stroke-width="14" stroke-linecap="round"
                        stroke-dasharray="<?= round($circ * $pctJ / 100, 1) ?> <?= round($circ, 1) ?>" transform="rotate(-90 75 75)"/>
                <text x="75" y="80" text-anchor="middle" font-size="34" font-weight="800" fill="#1a2332"><?= $g['indice'] ?? '—' ?></text>
                <text x="75" y="102" text-anchor="middle" font-size="12" fill="#6b7280">sur 100</text>
            </svg>
            <div class="small text-muted mt-2"><?= (int)$g['services'] ?> service(s) · <?= ptFormatDuree((int)$g['minutes']) ?> réalisées</div>
            <div class="small text-muted">Moyenne des indicateurs mesurés ci-contre.</div>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="row g-3" data-visite="q-kpis">
            <?php foreach ($kpis as $ix => [$lib, $ic, $v, $det]): $n = ptQualiteNiveau($v); ?>
                <div class="col-md-6 <?= $ix === 4 ? 'col-xl-12' : '' ?>">
                    <div class="pta-kpi">
                        <div class="d-flex justify-content-between align-items-start gap-2">
                            <div class="l fw-semibold"><i class="fa <?= $ic ?> me-1"></i><?= h($lib) ?></div>
                            <div class="qk-v q-<?= $n ?>"><?= ptPct($v) ?></div>
                        </div>
                        <div class="qk-barre"><i style="width:<?= $v === null ? 0 : round($v * 100) ?>%;background:<?= $couleurs[$n] ?>"></i></div>
                        <div class="small text-muted"><?= h($det) ?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<?php $jours = array_filter($q['jours'], function ($v) { return $v !== null; }); if (count($jours) > 1):
    $n = count($jours); $w = 100 / $n; $i = 0; ?>
<div class="pta-card mt-3" data-visite="q-jours">
    <h2>Jour par jour</h2>
    <svg viewBox="0 0 100 32" preserveAspectRatio="none" style="width:100%;height:120px" role="img" aria-label="Indice qualité par jour">
        <?php foreach ($jours as $j => $v): $hgt = max(1, $v * 0.3); $c = $couleurs[ptQualiteNiveau((float)$v, true)]; ?>
            <rect x="<?= round($i * $w + $w * 0.15, 2) ?>" y="<?= round(31 - $hgt, 2) ?>" width="<?= round($w * 0.7, 2) ?>" height="<?= round($hgt, 2) ?>" fill="<?= $c ?>" rx="0.4"><title><?= date('d/m', strtotime($j)) ?> : <?= $v ?>/100</title></rect>
        <?php $i++; endforeach; ?>
    </svg>
    <div class="d-flex justify-content-between small text-muted"><span><?= date('d/m', strtotime(array_key_first($jours))) ?></span><span>survolez une barre pour le détail</span><span><?= date('d/m', strtotime(array_key_last($jours))) ?></span></div>
</div>
<?php endif; ?>

<?php foreach (['sites' => ['Par site', 'fa-location-dot'], 'agents' => ['Par agent (à accompagner en premier)', 'fa-users']] as $cle => [$titre, $ic]): if (!$q[$cle]) continue; ?>
<div class="pta-card mt-3 p-0" data-visite="q-<?= $cle ?>">
    <h2 class="px-3 pt-3"><i class="fa <?= $ic ?> me-1 text-warning"></i><?= h($titre) ?></h2>
    <div class="table-responsive"><table class="pta-table">
        <thead><tr><th class="ps-3"><?= $cle === 'sites' ? 'Site' : 'Agent' ?></th><th class="text-center">Indice</th><th class="text-end">Heures</th>
            <th class="text-end">Ponctualité</th><th class="text-end">Dans la zone</th><th class="text-end">Rondes</th><th class="text-end">Êtes-vous OK</th><th class="text-end pe-3">Incidents</th></tr></thead>
        <tbody>
        <?php foreach ($q[$cle] as $r): $ni = ptQualiteNiveau($r['indice'] === null ? null : (float)$r['indice'], true); ?>
            <tr><td class="ps-3 fw-semibold"><?= h($r['libelle']) ?></td>
                <td class="text-center"><span class="q-pastille" style="background:<?= $couleurs[$ni] ?>"><?= $r['indice'] ?? '—' ?></span></td>
                <td class="text-end"><?= ptFormatDuree((int)$r['minutes']) ?></td>
                <?php foreach (['ponctualite', 'zone', 'rondes', 'ok'] as $k): ?><td class="text-end q-<?= ptQualiteNiveau($r[$k]) ?>"><?= ptPct($r[$k]) ?></td><?php endforeach; ?>
                <td class="text-end pe-3"><?= (int)$r['inc'] ?><?= $r['inc'] ? ' <span class="small text-muted">(' . ptPct($r['inc_clos_t']) . ' clos)</span>' : '' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
<?php endforeach; ?>
<?php endif; ?>

<details class="pta-card mt-3 small no-print">
    <summary class="fw-semibold">Comment sont calculés les indicateurs ?</summary>
    <ul class="mt-2 mb-0 text-muted">
        <li><strong>Ponctualité</strong> : prise de service au plus tard à l'heure prévue + la tolérance (<?= (int)getParam('pointage_tolerance_min', '5') ?> min, réglable dans Paramètres).</li>
        <li><strong>Dans la zone</strong> : prise et fin de service pointées dans le périmètre du site.</li>
        <li><strong>Rondes</strong> : passages réalisés / passages attendus (durée du service ÷ fréquence de ronde × nombre de points).</li>
        <li><strong>Êtes-vous OK ?</strong> : réponses données avant l'échéance.</li>
        <li><strong>Incidents traités</strong> : incidents et alertes clos par un responsable.</li>
        <li><strong>Indice</strong> : moyenne des indicateurs mesurés sur la période (un indicateur sans donnée n'est pas compté). Vert ≥ 90, orange ≥ 75, rouge en dessous.</li>
    </ul>
</details>
<?php
ptVisite('admin-qualite');
ptAdminFoot();
