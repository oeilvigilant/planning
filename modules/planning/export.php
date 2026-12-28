<?php
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/pdf.php';
requireLogin();
requirePerm('planning', 'export');
ensureMissionsSchema();

$db       = getDB();
$format   = $_GET['format']    ?? 'pdf';
$type     = $_GET['type']      ?? 'month';
$agentIds = trim($_GET['agent_ids'] ?? '');

$missionId = (int)($_GET['mission'] ?? 0);
if (!$missionId) {
    $missionId = (int)$db->query("SELECT id FROM missions WHERE is_default = 1 AND actif = 1 LIMIT 1")->fetchColumn();
    if (!$missionId) $missionId = (int)$db->query("SELECT id FROM missions WHERE actif = 1 ORDER BY nom LIMIT 1")->fetchColumn();
}

// ── Filtre agents ─────────────────────────────────────────────────────────────
if ($agentIds !== '') {
    $ids = array_values(array_filter(array_map('intval', explode(',', $agentIds))));
    if ($ids) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("
            SELECT a.id, a.nom, a.prenom, a.matricule, a.poste, a.sexe
            FROM agents a
            JOIN mission_agents ma ON ma.agent_id = a.id AND ma.mission_id = ?
            WHERE a.actif=1 AND a.id IN ($placeholders) ORDER BY CASE WHEN a.sexe='F' THEN 0 ELSE 1 END, a.nom, a.prenom
        ");
        $stmt->execute(array_merge([$missionId], $ids));
        $agents = $stmt->fetchAll();
    } else {
        $agents = [];
    }
} else {
    $stmt = $db->prepare("
        SELECT a.id, a.nom, a.prenom, a.matricule, a.poste, a.sexe
        FROM agents a
        JOIN mission_agents ma ON ma.agent_id = a.id AND ma.mission_id = ?
        WHERE a.actif=1 ORDER BY CASE WHEN a.sexe='F' THEN 0 ELSE 1 END, a.nom, a.prenom
    ");
    $stmt->execute([$missionId]);
    $agents = $stmt->fetchAll();
}

$nomsJs = ['','Lun','Mar','Mer','Jeu','Ven','Sam','Dim'];
$params = getAllParams();

// Options d'affichage des heures
$hoursDisplay      = $_GET['hours_display'] ?? 'full'; // full | none | factor
$hoursPct          = max(1, min(200, (int)($_GET['hours_pct'] ?? 100)));
$hoursFactor       = $hoursDisplay === 'factor' ? ($hoursPct / 100) : ($hoursDisplay === 'none' ? 0.0 : 1.0);
$showHours         = ($hoursDisplay !== 'none');
// Plage horaire (07h-19h) : masquée par défaut en mode "none", sinon affichée sauf opt-out explicite
$showPlage         = $hoursDisplay === 'none'
    ? (($_GET['show_plage'] ?? '0') === '1')
    : (($_GET['show_plage'] ?? '1') !== '0');
$showHeuresContrat = !empty($_GET['heures_contrat']);
$heuresContratMode = in_array($_GET['heures_contrat_mode'] ?? '', ['mois_complet', 'mois_prorata'], true)
    ? $_GET['heures_contrat_mode'] : 'periode';
$version           = null;

$shifts = [
    'J'  => ['label'=>'Journée', 'debut'=>'07:00', 'fin'=>'19:00', 'color'=>'#16a34a'],
    'N'  => ['label'=>'Nuit',    'debut'=>'19:00', 'fin'=>'07:00', 'color'=>'#4f46e5'],
    'M'  => ['label'=>'Matin',   'debut'=>'06:00', 'fin'=>'14:00', 'color'=>'#ea580c'],
    'S'  => ['label'=>'Soir',    'debut'=>'14:00', 'fin'=>'22:00', 'color'=>'#7c3aed'],
    'NC' => ['label'=>'Nuit C.', 'debut'=>'22:00', 'fin'=>'06:00', 'color'=>'#1d4ed8'],
];

function detectShiftExport($hDeb, $hFin, $shifts) {
    foreach ($shifts as $code => $s) {
        if (substr($s['debut'],0,5) === $hDeb && substr($s['fin'],0,5) === $hFin) {
            return $code;
        }
    }
    return null;
}

// Rien à exporter : retour au planning avec un message
function exportVide(string $raison, int $missionId): void {
    flash('danger', 'Export impossible : ' . $raison);
    header('Location: index.php?mission=' . $missionId);
    exit;
}

// Les exports longs ou individuels génèrent beaucoup de pages
@ini_set('memory_limit', '512M');
@set_time_limit(180);
@ini_set('display_errors', '0'); // une erreur affichée corromprait le fichier téléchargé
register_shutdown_function(function () use ($missionId) {
    $err = error_get_last();
    if (!$err || $err['type'] !== E_ERROR || headers_sent()) return;
    if (!preg_match('/Allowed memory|Maximum execution time/', $err['message'])) return;
    exportVide('trop de pages pour un seul fichier. Choisissez moins d\'agents ou des dates plus courtes.', $missionId);
});

$planningData    = [];
$feries          = [];
$dateDebutFilter = $_GET['date_debut'] ?? '';
$dateFinFilter   = $_GET['date_fin']   ?? '';
$dates           = [];

// ── Données planning ──────────────────────────────────────────────────────────
if ($type === 'week') {
    $semaine = (int)($_GET['semaine'] ?? date('W'));
    $annee   = (int)($_GET['annee']   ?? date('Y'));
    if ($semaine < 1)  $semaine = 1;
    if ($semaine > 53) $semaine = 52;

    $lundi    = new DateTime();
    $lundi->setISODate($annee, $semaine, 1);
    $dimanche = clone $lundi;
    $dimanche->modify('+6 days');

    $dateDebut = $lundi->format('Y-m-d');
    $dateFin   = $dimanche->format('Y-m-d');

    $stmt = $db->prepare("
        SELECT pl.* FROM planning_lignes pl
        JOIN planning_versions pv ON pv.id = pl.version_id AND pv.is_current = 1 AND pv.mission_id = ?
        WHERE pl.date_travail BETWEEN ? AND ?");
    $stmt->execute([$missionId, $dateDebut, $dateFin]);
    foreach ($stmt->fetchAll() as $l) {
        $planningData[$l['agent_id']][$l['date_travail']] = $l;
    }

    $feries = getJoursFeries($annee);
    if ((int)$dimanche->format('Y') !== $annee) {
        $feries = array_merge($feries, getJoursFeries((int)$dimanche->format('Y')));
    }

    $dates = [];
    for ($i = 0; $i < 7; $i++) {
        $d = clone $lundi;
        $d->modify("+$i days");
        $ds = $d->format('Y-m-d');
        if ($dateDebutFilter && $ds < $dateDebutFilter) continue;
        if ($dateFinFilter   && $ds > $dateFinFilter)   continue;
        $dates[] = $d;
    }

    $moisFrArr = ['','janvier','février','mars','avril','mai','juin','juillet','août','septembre','octobre','novembre','décembre'];
    $periodeLabel = 'Semaine '.$semaine.' — '
        .$lundi->format('d').' '.$moisFrArr[(int)$lundi->format('n')]
        .' au '.$dimanche->format('d').' '.$moisFrArr[(int)$dimanche->format('n')].' '.$dimanche->format('Y');
    $fileLabel = 'sem'.$semaine.'_'.$annee;

} elseif ($type === 'mission') {
    $dateDebut = date('Y-m-d', strtotime($_GET['date_debut'] ?? date('Y-m-d')));
    $dateFin   = date('Y-m-d', strtotime($_GET['date_fin']   ?? date('Y-m-d', strtotime('+6 days'))));
    if ($dateDebut > $dateFin) [$dateDebut, $dateFin] = [$dateFin, $dateDebut];
    $nbJ = (int)round((strtotime($dateFin) - strtotime($dateDebut)) / 86400) + 1;
    if ($nbJ > 62) $dateFin = date('Y-m-d', strtotime($dateDebut . ' +61 days'));

    $stmtM = $db->prepare("
        SELECT pl.* FROM planning_lignes pl
        JOIN planning_versions pv ON pv.id = pl.version_id AND pv.is_current = 1 AND pv.mission_id = ?
        WHERE pl.date_travail BETWEEN ? AND ?");
    $stmtM->execute([$missionId, $dateDebut, $dateFin]);
    foreach ($stmtM->fetchAll() as $l) {
        $planningData[$l['agent_id']][$l['date_travail']] = $l;
    }

    $dates  = [];
    $dM     = new DateTime($dateDebut);
    $endM   = new DateTime($dateFin);
    while ($dM <= $endM) { $dates[] = clone $dM; $dM->modify('+1 day'); }

    $anneeD = (int)substr($dateDebut, 0, 4);
    $anneeF = (int)substr($dateFin, 0, 4);
    $feries = getJoursFeries($anneeD);
    if ($anneeF !== $anneeD) $feries = array_merge($feries, getJoursFeries($anneeF));

    $dfDebut      = date('d/m/Y', strtotime($dateDebut));
    $dfFin        = date('d/m/Y', strtotime($dateFin));
    $periodeLabel = "Mission du $dfDebut au $dfFin";
    $fileLabel    = 'mission_'.str_replace('-','', $dateDebut).'_'.str_replace('-','', $dateFin);

} elseif ($type === 'mission_complete') {
    // Toute la mission, du premier au dernier jour, sans limite de durée

    $stmtM = $db->prepare("SELECT m.*, c.nom AS client_nom FROM missions m LEFT JOIN clients c ON c.id = m.client_id WHERE m.id = ?");
    $stmtM->execute([$missionId]);
    $mission = $stmtM->fetch();

    $stmtL = $db->prepare("
        SELECT pl.* FROM planning_lignes pl
        JOIN planning_versions pv ON pv.id = pl.version_id AND pv.is_current = 1 AND pv.mission_id = ?
        WHERE pl.date_travail BETWEEN ? AND ?
        ORDER BY pl.date_travail");
    $stmtL->execute([$missionId, $dateDebutFilter ?: '1000-01-01', $dateFinFilter ?: '9999-12-31']);
    $lignes = $stmtL->fetchAll();
    if (!$mission || !$lignes) {
        exportVide('aucun créneau planifié sur ' . ($dateDebutFilter || $dateFinFilter ? 'ces dates.' : 'cette mission.'), $missionId);
    }
    foreach ($lignes as $l) {
        $planningData[$l['agent_id']][$l['date_travail']] = $l;
    }

    // Agents retirés de la mission ou désactivés : leurs heures faites doivent rester dans l'export
    if ($agentIds === '') {
        $ph = implode(',', array_fill(0, count($planningData), '?'));
        $stmtA = $db->prepare("SELECT id, nom, prenom, matricule, poste, sexe FROM agents WHERE id IN ($ph)
            ORDER BY CASE WHEN sexe='F' THEN 0 ELSE 1 END, nom, prenom");
        $stmtA->execute(array_keys($planningData));
        $agents = $stmtA->fetchAll();
    }

    // Dates de la mission, élargies aux créneaux saisis en dehors
    $periodeM  = missionPeriode($db, $missionId);
    $premier   = $lignes[0]['date_travail'];
    $dernier   = $lignes[count($lignes) - 1]['date_travail'];
    $dateDebut = $periodeM['debut'] ? min($periodeM['debut'], $premier) : $premier;
    $dateFin   = $periodeM['fin']   ? max($periodeM['fin'],   $dernier) : $dernier;
    if ($dateDebutFilter) $dateDebut = max($dateDebut, $dateDebutFilter);
    if ($dateFinFilter)   $dateFin   = min($dateFin, $dateFinFilter);
    $jours = [];
    for ($dM = new DateTime($dateDebut); $dM->format('Y-m-d') <= $dateFin; $dM->modify('+1 day')) $jours[] = $dM->format('Y-m-d');
    $dates = array_map(function ($j) { return new DateTime($j); }, joursAffichesPeriode($periodeM, $jours, $agents, $planningData));

    for ($a = (int)substr($dateDebut, 0, 4); $a <= (int)substr($dateFin, 0, 4); $a++) $feries = array_merge($feries, getJoursFeries($a));

    $missionTitre = $mission['nom'] . ($mission['client_nom'] ? ' — ' . $mission['client_nom'] : '') . ($mission['lieu'] ? ' — ' . $mission['lieu'] : '');
    $periodeLabel = $missionTitre . ' — du ' . date('d/m/Y', strtotime($dateDebut)) . ' au ' . date('d/m/Y', strtotime($dateFin));
    $slug         = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(preg_replace('/&([a-z]{1,2})(?:acute|grave|circ|uml|cedil|tilde|lig|ring);/i', '$1', htmlentities($mission['nom'], ENT_QUOTES, 'UTF-8')))), '_');
    $fileLabel    = 'mission_' . ($slug ?: $missionId) . '_' . str_replace('-', '', $dateDebut) . '_' . str_replace('-', '', $dateFin);

} else {
    $versionId = (int)($_GET['version_id'] ?? 0);
    if (!$versionId) die('Version invalide.');

    $stmtV = $db->prepare("SELECT * FROM planning_versions WHERE id=?");
    $stmtV->execute([$versionId]);
    $version = $stmtV->fetch();
    if (!$version) die('Version introuvable.');

    $mois  = $version['mois'];
    $annee = $version['annee'];

    $stmtL = $db->prepare("SELECT * FROM planning_lignes WHERE version_id=?");
    $stmtL->execute([$versionId]);
    foreach ($stmtL->fetchAll() as $l) {
        $planningData[$l['agent_id']][$l['date_travail']] = $l;
    }

    $feries       = getJoursFeries($annee);
    $nbJours      = (int)date('t', mktime(0,0,0,$mois,1,$annee));
    // Plage filtrée
    $jourDebut = 1;
    $jourFin   = $nbJours;
    if ($dateDebutFilter) {
        $df = date('Y-m-d', mktime(0,0,0,$mois,$jourDebut,$annee));
        if ($dateDebutFilter > $df) $jourDebut = (int)date('j', strtotime($dateDebutFilter));
    }
    if ($dateFinFilter) {
        $df = date('Y-m-d', mktime(0,0,0,$mois,$jourFin,$annee));
        if ($dateFinFilter < $df) $jourFin = (int)date('j', strtotime($dateFinFilter));
    }
    $dates = [];
    for ($d = $jourDebut; $d <= $jourFin; $d++) $dates[] = new DateTime(sprintf('%04d-%02d-%02d', $annee, $mois, $d));
    $periodeLabel = formatMois($mois, $annee) . ' — V' . $version['version'];
    if ($dateDebutFilter || $dateFinFilter) {
        $periodeLabel .= ' (du '.($dateDebutFilter ? date('d/m', strtotime($dateDebutFilter)) : '01')
                       .' au '.($dateFinFilter ? date('d/m', strtotime($dateFinFilter)) : date('d/m', mktime(0,0,0,$mois,$nbJours,$annee))).')';
    }
    $fileLabel    = sprintf('%02d', $mois) . '_' . $annee . '_v' . $version['version'];
}

// ── Charger les heures contrat par agent si demandé (après résolution mois/année) ──
$heuresContratMap = [];
if ($showHeuresContrat) {
    $agentIdsList = array_column($agents, 'id');
    if ($agentIdsList) {
        $ph = implode(',', array_fill(0, count($agentIdsList), '?'));
        $stC = $db->prepare("SELECT agent_id, total_heures_contrat, heures_unite, date_debut, date_fin FROM contrats WHERE agent_id IN ($ph) AND statut='actif' ORDER BY created_at DESC");
        $stC->execute($agentIdsList);
        $contratsParAgent = [];
        foreach ($stC->fetchAll() as $cr) {
            if (!isset($contratsParAgent[$cr['agent_id']])) $contratsParAgent[$cr['agent_id']] = $cr;
        }
        foreach ($contratsParAgent as $agentId => $cr) {
            if ($heuresContratMode !== 'periode' && $type === 'month') {
                $heuresContratMap[$agentId] = calculerHeuresContratMois($cr, $mois, $annee)[$heuresContratMode];
            } else {
                $heuresContratMap[$agentId] = (float)$cr['total_heures_contrat'];
            }
        }
    }
}
$heuresContratLabel = 'Contrat';
if ($showHeuresContrat && $heuresContratMode === 'mois_complet') $heuresContratLabel = 'Contrat (mois complet)';
elseif ($showHeuresContrat && $heuresContratMode === 'mois_prorata') $heuresContratLabel = 'Contrat (mois prévu)';

// ── Export CSV/Excel ──────────────────────────────────────────────────────────
$typesHeures = ['normal' => 'Normal', 'nuit' => 'Nuit', 'dimanche' => 'Dimanche', 'nuit_dimanche' => 'Nuit Dim.', 'ferie_normal' => 'Férié', 'ferie_nuit' => 'Nuit Fér.'];

function minutesLigne(array $l): int {
    return $l['min_normal'] + $l['min_nuit'] + $l['min_dimanche'] + $l['min_nuit_dimanche'] + $l['min_ferie_normal'] + $l['min_ferie_nuit'];
}

if ($format === 'excel') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="planning_' . $fileLabel . '.csv"');
    $f = fopen('php://output', 'w');
    fprintf($f, chr(0xEF).chr(0xBB).chr(0xBF));

    $formatJour = $type === 'month' ? 'j' : ($type === 'mission_complete' ? 'd/m/Y' : 'd/m');
    $headers = ['Agent', 'Poste'];
    foreach ($dates as $dt) $headers[] = $nomsJs[(int)$dt->format('N')] . ' ' . $dt->format($formatJour);
    fputcsv($f, array_merge($headers, ['Total h'], array_values($typesHeures)), ';');

    foreach ($agents as $ag) {
        $row    = [$ag['prenom'].' '.$ag['nom'], $ag['poste']??''];
        $totMin = array_fill_keys(array_keys($typesHeures), 0);
        foreach ($dates as $dt) {
            $ligne = $planningData[$ag['id']][$dt->format('Y-m-d')] ?? null;
            if (!$ligne) { $row[] = ''; continue; }
            $hD   = substr($ligne['heure_debut'],0,5);
            $hF   = substr($ligne['heure_fin'],0,5);
            $code = detectShiftExport($hD, $hF, $shifts);
            $row[] = ($code ? $code.' ' : '').formatHeureCourte($hD).' - '.formatHeureCourte($hF).' '.round(minutesLigne($ligne)/60).'h';
            foreach ($totMin as $t => $_) $totMin[$t] += (int)$ligne['min_'.$t];
        }
        $row[] = number_format(array_sum($totMin) / 60, 2);
        foreach ($totMin as $m) $row[] = number_format($m/60, 2);
        fputcsv($f, $row, ';');
    }
    fclose($f);
    exit;
}

// ── Options de présentation du PDF ────────────────────────────────────────────
$sansEntete   = ($_GET['entete'] ?? '1') === '0'; // seulement le tableau, avec le nom des agents
$showFooter   = !empty($_GET['footer']);
$marginBottom = $showFooter ? '22mm' : '5mm';
$entreprise   = $params['entreprise_nom'] ?? 'Oeil Vigilant';

// Un tableau par section. Mission complète de plus de 31 jours : une section par mois,
// les mois sans créneau sont omis.
$sections = [$periodeLabel => $dates];
if ($type === 'mission_complete' && count($dates) > 31) {
    $moisAvecCreneaux = [];
    foreach ($planningData as $parJour) {
        foreach ($parJour as $j => $_) $moisAvecCreneaux[substr($j, 0, 7)] = true;
    }
    $sections = [];
    foreach ($dates as $dt) {
        if (!isset($moisAvecCreneaux[$dt->format('Y-m')])) continue;
        $sections[$missionTitre . ' — ' . formatMois((int)$dt->format('n'), (int)$dt->format('Y'))][] = $dt;
    }
}
$plusieursMois = count($sections) > 1;

// Sur plusieurs mois, les heures du contrat n'ont de sens que face au total : elles vont dans le récapitulatif
$contratDansTableau = $showHeuresContrat && !$plusieursMois;
$avecRecap = $type === 'mission_complete' && $showHours && (!$sansEntete || ($showHeuresContrat && $plusieursMois));

$heures = function ($min, $vide = '—') use ($hoursFactor) {
    return $min > 0 ? number_format($min * $hoursFactor / 60, 1) . 'h' : $vide;
};
$styleContrat = 'background:#fef9ec;color:#92400e';

// Contenu d'une case du planning
$caseHtml = function (?array $ligne) use ($shifts, $showHours, $showPlage, $hoursDisplay, $hoursFactor) {
    if (!$ligne) return '—';
    $hDeb  = substr($ligne['heure_debut'],0,5);
    $hFin  = substr($ligne['heure_fin'],0,5);
    $code  = detectShiftExport($hDeb, $hFin, $shifts);
    $color = $code ? $shifts[$code]['color'] : '#374151';
    $min   = (int)round(minutesLigne($ligne) * $hoursFactor);
    $dur   = '<span class="shift-dur">' . round($min/60) . 'h</span>';
    if ($hoursDisplay === 'factor') {
        // Heure de fin recalculée selon la fraction demandée
        list($hh, $mm) = explode(':', $hDeb);
        $fin   = (int)$hh * 60 + (int)$mm + $min;
        $plage = formatHeureCourte($hDeb) . ' - ' . formatHeureCourte(sprintf('%02d:%02d', (int)floor($fin/60) % 24, $fin % 60));
        return ($showPlage ? '<span class="shift-code" style="color:'.$color.'">'.$plage.'</span><br>' : '') . $dur;
    }
    $plage = formatHeureCourte($hDeb) . ' - ' . formatHeureCourte($hFin);
    $o = '';
    if ($showPlage) {
        $o = '<span class="shift-code" style="color:'.$color.'">'.($code ?: $plage).'</span>';
        if ($code) $o .= '<br><span class="shift-times" style="color:'.$color.'">'.$plage.'</span>';
    }
    if ($showHours) $o .= ($showPlage ? '<br>' : '') . $dur;
    if ($o === '') {
        $nuit = $ligne['min_nuit'] > 0 || $ligne['min_nuit_dimanche'] > 0 || $ligne['min_ferie_nuit'] > 0;
        $o = '<span class="shift-code" style="color:'.$color.'">'.($code ?: ($nuit ? 'N' : 'J')).'</span>';
    }
    return $o;
};

// Tableau d'une section, pour toute l'équipe ou pour un seul agent
$tableauHtml = function (array $dates, array $liste, bool $individuel) use (
    $planningData, $feries, $nomsJs, $type, $typesHeures, $sansEntete, $showHours,
    $contratDansTableau, $heuresContratMap, $heuresContratLabel, $styleContrat, $heures, $caseHtml
) {
    // Sans titre, le mois n'est écrit nulle part : on le met dans l'en-tête des jours
    $formatJour = $sansEntete ? 'd/m' : ($type === 'month' ? 'j' : 'd');
    $colTotal   = $showHours || !$sansEntete;
    $colPoste   = $individuel && !$sansEntete; // le nom de l'agent est déjà dans le titre
    $o = '<table><thead><tr><th class="agent-col" style="min-width:' . ($colPoste ? 30 : 80) . 'px">' . ($colPoste ? 'Poste' : 'Agent') . '</th>';
    $classes = $totauxJour = $covJour = [];
    foreach ($dates as $dt) {
        $j    = $dt->format('Y-m-d');
        $dim  = $dt->format('N') === '7';
        $fer  = in_array($j, $feries);
        $bg   = $fer ? 'background:#fde68a;color:#92400e;' : ($dim ? 'background:#fca5a5;color:#7f1d1d;' : '');
        $o   .= '<th style="'.$bg.'">'.$nomsJs[(int)$dt->format('N')].'<br>'.$dt->format($formatJour).'</th>';
        $classes[$j]    = $fer ? 'ferie' : ($dim ? 'dimanche' : '');
        $totauxJour[$j] = 0;
        $covJour[$j]    = ['hj'=>0,'hn'=>0,'fj'=>0,'fn'=>0];
    }
    if ($colTotal) $o .= '<th class="total-col">Total planifié</th>';
    if ($contratDansTableau) $o .= '<th class="total-col" style="'.$styleContrat.'">'.htmlspecialchars($heuresContratLabel).'</th>';
    $o .= '</tr></thead><tbody>';

    $prevSexe = null;
    $parType  = array_fill_keys(array_keys($typesHeures), 0);
    foreach ($liste as $ag) {
        $sexe     = $ag['sexe'] ?? 'M';
        $sep      = ($prevSexe === 'F' && $sexe === 'M') ? 'border-top:2px dashed #c9a84c;' : '';
        $prevSexe = $sexe;
        $totalMin = 0;
        $row      = '';
        foreach ($classes as $j => $cls) {
            $ligne = $planningData[$ag['id']][$j] ?? null;
            if ($ligne) {
                $min = minutesLigne($ligne);
                $totalMin       += $min;
                $totauxJour[$j] += $min;
                foreach ($parType as $t => $_) $parType[$t] += (int)$ligne['min_'.$t];
                $nuit = $ligne['min_nuit'] > 0 || $ligne['min_nuit_dimanche'] > 0 || $ligne['min_ferie_nuit'] > 0;
                $covJour[$j][($sexe === 'F' ? 'f' : 'h') . ($nuit ? 'n' : 'j')]++;
            }
            $row .= '<td class="'.$cls.'">'.$caseHtml($ligne).'</td>';
        }
        if ($totalMin == 0) continue;
        $o .= '<tr style="'.$sep.'"><td class="agent-name" style="'.$sep.'">'
            . htmlspecialchars($colPoste ? ($ag['poste'] ?? '') : $ag['prenom'].' '.$ag['nom']) . '</td>' . $row
            . ($colTotal ? '<td class="total-col">' . ($showHours ? $heures($totalMin) : '—') . '</td>' : '');
        if ($contratDansTableau) {
            $hCt = $heuresContratMap[$ag['id']] ?? null;
            $o .= '<td class="total-col" style="'.$styleContrat.'">'.($hCt !== null ? number_format($hCt, 1).'h' : '—').'</td>';
        }
        $o .= '</tr>';
    }
    $o .= '</tbody>';
    if ($sansEntete) return $o . '</table>'; // le nom des agents et leurs jours, rien d'autre

    $o .= '<tfoot>';
    if ($individuel) {
        // Heures par type de l'agent
        $parts = [];
        foreach ($parType as $t => $min) if ($min > 0) $parts[] = $typesHeures[$t] . ' : ' . $heures($min);
        $o .= '<tr><td class="agent-name">Récap.</td><td colspan="'.count($dates).'" style="text-align:left;padding-left:6px;font-size:6pt;color:#666">'
            . ($showHours ? implode(' &nbsp;·&nbsp; ', $parts) : '') . '</td><td class="total-col">' . ($showHours ? $heures(array_sum($parType)) : '—') . '</td>'
            . ($contratDansTableau ? '<td class="total-col" style="'.$styleContrat.'"></td>' : '') . '</tr>';
        return $o . '</tfoot></table>';
    }

    // Couverture (hommes/femmes, jour/nuit)
    $o .= '<tr style="background:#f1f5f9"><td class="agent-name" style="font-size:6pt;color:#6b7280">Couverture</td>';
    foreach ($covJour as $cov) {
        $cell = '';
        foreach (['h' => ['H', '#3b82f6'], 'f' => ['F', '#ec4899']] as $s => $def) {
            $nJ = $cov[$s.'j']; $nN = $cov[$s.'n'];
            if ($nJ + $nN === 0) continue;
            $cell .= '<div style="color:'.$def[1].';font-weight:700">'.$def[0].':';
            if ($nJ > 0) $cell .= ' <span style="color:#16a34a">'.$nJ.'j</span>';
            if ($nN > 0) $cell .= ($nJ > 0 ? ',' : '').' <span style="color:#4f46e5">'.$nN.'n</span>';
            $cell .= '</div>';
        }
        $o .= '<td style="text-align:center;font-size:5.5pt;line-height:1.5;padding:2px 1px">'.($cell ?: '—').'</td>';
    }
    $o .= '<td class="total-col"></td>' . ($contratDansTableau ? '<td class="total-col" style="'.$styleContrat.'"></td>' : '') . '</tr>';

    $o .= '<tr><td class="agent-name">Total h/jour</td>';
    foreach ($totauxJour as $min) $o .= '<td>' . ($showHours ? $heures($min) : '—') . '</td>';
    $o .= '<td class="total-col">' . ($showHours ? $heures(array_sum($totauxJour), '0.0h') : '—') . '</td>';
    if ($contratDansTableau) {
        $totalContrat = array_sum($heuresContratMap);
        $o .= '<td class="total-col" style="'.$styleContrat.'">'.($totalContrat > 0 ? number_format($totalContrat,1).'h' : '—').'</td>';
    }
    return $o . '</tr></tfoot></table>';
};

// Récapitulatif des heures par agent sur toute la mission
$recapHtml = function (array $liste) use ($planningData, $typesHeures, $heures, $showHeuresContrat, $heuresContratMap, $styleContrat) {
    $o = '<table><thead><tr><th class="agent-col">Agent</th><th>Jours</th>';
    foreach ($typesHeures as $lib) $o .= '<th>'.$lib.'</th>';
    $o .= '<th class="total-col">Total planifié</th>' . ($showHeuresContrat ? '<th class="total-col" style="'.$styleContrat.'">Contrat</th>' : '') . '</tr></thead><tbody>';
    $totaux = array_fill_keys(array_keys($typesHeures), 0);
    $nbJ = 0;
    foreach ($liste as $ag) {
        $lignes = $planningData[$ag['id']] ?? [];
        if (!$lignes) continue;
        $nbJ += count($lignes);
        $tot  = 0;
        $o   .= '<tr><td class="agent-name">'.htmlspecialchars($ag['prenom'].' '.$ag['nom']).'</td><td>'.count($lignes).'</td>';
        foreach ($typesHeures as $t => $_) {
            $min = array_sum(array_column($lignes, 'min_'.$t));
            $totaux[$t] += $min;
            $tot += $min;
            $o .= '<td>'.$heures($min).'</td>';
        }
        $o .= '<td class="total-col">'.$heures($tot).'</td>';
        if ($showHeuresContrat) $o .= '<td class="total-col" style="'.$styleContrat.'">'.(isset($heuresContratMap[$ag['id']]) ? number_format($heuresContratMap[$ag['id']], 1).'h' : '—').'</td>';
        $o .= '</tr>';
    }
    $o .= '</tbody>';
    if (count($liste) > 1) {
        $o .= '<tfoot><tr><td class="agent-name">Total</td><td>'.$nbJ.'</td>';
        foreach ($totaux as $min) $o .= '<td>'.$heures($min).'</td>';
        $o .= '<td class="total-col">'.$heures(array_sum($totaux)).'</td>' . ($showHeuresContrat ? '<td class="total-col"></td>' : '') . '</tr></tfoot>';
    }
    return $o . '</table>';
};

$titreHtml = function (string $titre, string $sousTitre) use ($type, $version) {
    return '<div style="margin-bottom:10px;border-bottom:3px solid #c9a84c;padding-bottom:8px"><h1>' . htmlspecialchars($titre) . '</h1>'
        . '<div>' . htmlspecialchars($sousTitre) . ' &nbsp;|&nbsp; Généré le ' . date('d/m/Y') . '</div>'
        . ($type === 'month' ? '<span class="version-badge">V' . $version['version'] . '</span>' : '') . '</div>';
};
$sautPage = '<div style="page-break-before:always"></div>';

$debutHtml = '<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8">
<style>
@page { size: A4 landscape; margin: 5mm 5mm ' . $marginBottom . ' 5mm; }
body { font-family: Arial, sans-serif; font-size: 7pt; margin: 0; padding: 0; color: #1a2332; }
h1 { font-size: 12pt; color: #1a2332; margin-bottom: 3px; }
h2 { font-size: 9pt; color: #1a2332; margin: 10px 0 0; }
.version-badge { background: #c9a84c; color: white; padding: 2px 8px; border-radius: 10px; font-size: 7pt; }
table { width: 100%; border-collapse: collapse; margin-top: 8px; }
th { background: #eef0f4; color: #1a2332; padding: 4px 3px; text-align: center; font-size: 6.5pt; font-weight: bold; border-bottom: 1.5px solid #c9a84c; }
th.agent-col { text-align: left; padding-left: 6px; }
td { padding: 3px 2px; text-align: center; border-bottom: 1px solid #f0f2f5; font-size: 6.5pt; }
td.agent-name { text-align: left; padding-left: 6px; font-weight: bold; }
.ferie { background: rgba(234,179,8,0.1); }
.dimanche { background: rgba(239,68,68,0.06); }
.total-col { font-weight: 700; border-left: 2px solid #e5e7eb; }
tr:nth-child(even) td { background: rgba(0,0,0,0.02); }
.shift-code { font-weight: 900; font-size: 7pt; line-height: 1.1; }
.shift-times { font-size: 5.5pt; line-height: 1.2; }
.shift-dur { font-size: 5.5pt; color: #6b7280; }
tfoot td { background: #f4f6fa; font-weight: 700; border-top: 2px solid #c9a84c; font-size: 6.5pt; color: #1a2332; }
tfoot td.agent-name { text-align: left; padding-left: 6px; color: #666; font-size: 6pt; }
.bloc-mois { page-break-inside: avoid; }
.footer-pdf { position: fixed; bottom: 0; left: 0; right: 0; font-size: 6pt; color: #555; border-top: 1.5px solid #c9a84c; padding: 3px 10mm 2px 10mm; background: #fafaf8; }
.footer-pdf-l1 { font-weight: 700; color: #1a2332; text-align: center; }
.footer-pdf-l2 { color: #555; }
.footer-pdf-legal { color: #888; font-style: italic; }
</style>
</head><body>';
// Mentions légales : placées avant le contenu pour être répétées sur toutes les pages
if ($showFooter) {
    $debutHtml .= '<div class="footer-pdf">'
        . '<div class="footer-pdf-l1">Oeil Vigilant (SAS) &nbsp;·&nbsp; 58 RUE DE MONCEAU 75008 PARIS &nbsp;·&nbsp; contact@oeilvigilant.com</div>'
        . '<div class="footer-pdf-l2">SIREN : 928 552 702 &nbsp;·&nbsp; TVA : FR90928552702 &nbsp;·&nbsp; Tél : +33 (0)7 78 54 24 35 / +33 (0)7 84 90 19 93 &nbsp;·&nbsp; N° autorisation : AUT-075-2123-06-21-20240934026</div>'
        . '<div class="footer-pdf-legal">L\'autorisation d\'exercice ne confère aucune prérogative de puissance publique à l\'entreprise ou aux personnes qui en bénéficient.</div>'
        . '</div>';
}

// ── Export individuel : un PDF par agent dans un ZIP ──────────────────────────
if ($format === 'zip') {
    $pages = [];
    foreach ($agents as $ag) {
        $aDesCreneaux = false;
        foreach ($dates as $dt) if (isset($planningData[$ag['id']][$dt->format('Y-m-d')])) { $aDesCreneaux = true; break; }
        if (!$aDesCreneaux) continue;

        $page = $sansEntete ? '' : $titreHtml($ag['prenom'] . ' ' . mb_strtoupper($ag['nom'], 'UTF-8'), $entreprise . ' | ' . $periodeLabel);
        foreach ($sections as $titre => $joursSection) {
            $travaille = false;
            foreach ($joursSection as $dt) if (isset($planningData[$ag['id']][$dt->format('Y-m-d')])) { $travaille = true; break; }
            if (!$travaille) continue;
            $page .= '<div class="bloc-mois">';
            if ($plusieursMois && !$sansEntete) $page .= '<h2>' . formatMois((int)$joursSection[0]->format('n'), (int)$joursSection[0]->format('Y')) . '</h2>';
            $page .= $tableauHtml($joursSection, [$ag], true) . '</div>';
        }
        if ($avecRecap && $plusieursMois) $page .= '<div class="bloc-mois">' . ($sansEntete ? '' : '<h2>Total mission</h2>') . $recapHtml([$ag]) . '</div>';
        $pages[$ag['id']] = $page;
    }
    if (!$pages) exportVide('aucun agent avec des créneaux sur cette période.', $missionId);

    if (!class_exists('ZipArchive')) die('L\'extension PHP ZipArchive est requise.');
    $tmpZip = tempnam(sys_get_temp_dir(), 'ov_zip_');
    $zip    = new ZipArchive();
    if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) die('Impossible de créer le fichier ZIP.');
    foreach ($agents as $ag) {
        if (!isset($pages[$ag['id']])) continue;
        $nom = 'planning_' . preg_replace('/[^a-zA-Z0-9_\-]/', '_', strtolower($ag['nom'].'_'.$ag['prenom'])) . '_' . $fileLabel;
        if ($zip->locateName($nom . '.pdf') !== false) $nom .= '_' . $ag['id']; // homonymes
        $zip->addFromString($nom . '.pdf', renderPdfToString($debutHtml . $pages[$ag['id']] . '</body></html>', 'landscape'));
    }
    $zip->close();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="planning_individuel_' . $fileLabel . '.zip"');
    header('Content-Length: ' . filesize($tmpZip));
    header('Cache-Control: no-cache');
    readfile($tmpZip);
    unlink($tmpZip);
    exit;
}

// ── Export PDF de l'équipe ────────────────────────────────────────────────────
$pages = [];
foreach ($sections as $titre => $joursSection) {
    $pages[] = ($sansEntete ? '' : $titreHtml('Planning — ' . $titre, $entreprise)) . $tableauHtml($joursSection, $agents, false);
}
if ($avecRecap) {
    $pages[] = ($sansEntete ? '' : $titreHtml('Récapitulatif — ' . $periodeLabel, $entreprise)) . $recapHtml($agents);
}
renderPdf($debutHtml . implode($sautPage, $pages) . '</body></html>', 'planning_' . $fileLabel . '.pdf', 'landscape');
