<?php
/**
 * Indicateurs de qualité de la prestation, sur une période (et éventuellement un site) :
 * ponctualité, pointages dans la zone, couverture des rondes, réponses « Êtes-vous OK ? »,
 * incidents traités, et un indice global /100 (moyenne des taux disponibles).
 * Chaque taux vaut null quand il n'y a rien à mesurer (il est alors ignoré dans l'indice).
 */

/** Accumulateur vide d'indicateurs. */
function ptQualiteVide(string $libelle = ''): array {
    return ['libelle' => $libelle, 'services' => 0, 'minutes' => 0,
        'ponct_base' => 0, 'ponct_ok' => 0, 'zone_base' => 0, 'zone_ok' => 0,
        'ronde_attendu' => 0, 'ronde_fait' => 0, 'pass_base' => 0, 'pass_zone' => 0,
        'ok_base' => 0, 'ok_temps' => 0, 'ok_delai_s' => 0, 'ok_repondu' => 0, 'ok_sans' => 0,
        'inc' => 0, 'inc_clos' => 0, 'inc_delai_s' => 0, 'inc_traite' => 0];
}

function ptTaux(int $ok, int $base): ?float { return $base > 0 ? $ok / $base : null; }

/** Taux calculés et indice global à partir d'un accumulateur. */
function ptQualiteFinir(array $a): array {
    $a['ponctualite'] = ptTaux($a['ponct_ok'], $a['ponct_base']);
    $a['zone']        = ptTaux($a['zone_ok'], $a['zone_base']);
    $a['rondes']      = ptTaux($a['ronde_fait'], $a['ronde_attendu']);
    $a['pass_zone_t'] = ptTaux($a['pass_zone'], $a['pass_base']);
    $a['ok']          = ptTaux($a['ok_temps'], $a['ok_base']);
    $a['ok_delai']    = $a['ok_repondu'] ? (int)round($a['ok_delai_s'] / $a['ok_repondu']) : null;
    $a['inc_clos_t']  = ptTaux($a['inc_clos'], $a['inc']);
    $a['inc_delai']   = $a['inc_traite'] ? (int)round($a['inc_delai_s'] / $a['inc_traite']) : null;
    $t = array_filter([$a['ponctualite'], $a['zone'], $a['rondes'], $a['ok'], $a['inc_clos_t']], function ($x) { return $x !== null; });
    $a['indice'] = $t ? (int)round(array_sum($t) / count($t) * 100) : null;
    return $a;
}

/**
 * Calcule les indicateurs. Renvoie ['global' => [...], 'sites' => [id => [...]], 'agents' => [id => [...]], 'jours' => [Y-m-d => indice]].
 */
function ptQualite(string $du, string $au, int $missionId = 0): array {
    $db = getDB();
    $tol = max(0, (int)getParam('pointage_tolerance_min', '5')) * 60;
    $d1 = $du . ' 00:00:00'; $d2 = $au . ' 23:59:59';
    $filtre = $missionId ? ' AND s.mission_id = ' . (int)$missionId : '';
    $G = ptQualiteVide('Ensemble'); $S = []; $A = []; $J = [];
    $acc = function (array &$tab, $cle, string $lib, array $delta) {
        if (!isset($tab[$cle])) $tab[$cle] = ptQualiteVide($lib);
        foreach ($delta as $k => $v) $tab[$cle][$k] += $v;
    };
    $ajout = function (int $site, string $siteNom, int $agent, string $agentNom, string $jour, array $d) use (&$G, &$S, &$A, &$J, $acc) {
        foreach ($d as $k => $v) $G[$k] += $v;
        $acc($S, $site, $siteNom, $d); $acc($A, $agent, $agentNom, $d); $acc($J, $jour, $jour, $d);
    };

    // Services : ponctualité, zone, heures, rondes
    $st = $db->prepare("SELECT s.*, m.nom AS site_nom, m.pt_ronde_freq_min AS freq, m.pt_ronde_mode AS rmode, a.prenom, a.nom AS agent_nom,
            (SELECT COUNT(*) FROM pt_points p WHERE p.mission_id = s.mission_id AND p.actif = 1) AS nb_points,
            (SELECT COUNT(*) FROM pt_passages pp WHERE pp.service_id = s.id) AS nb_pass,
            (SELECT COUNT(*) FROM pt_passages pp WHERE pp.service_id = s.id AND pp.distance_m IS NOT NULL) AS pass_gps,
            (SELECT COUNT(*) FROM pt_passages pp WHERE pp.service_id = s.id AND pp.distance_m IS NOT NULL AND pp.hors_zone = 0) AS pass_zone
        FROM pt_services s JOIN missions m ON m.id = s.mission_id JOIN agents a ON a.id = s.agent_id
        WHERE s.statut <> 'annule' AND s.debut_retenu BETWEEN ? AND ? $filtre");
    $st->execute([$d1, $d2]);
    foreach ($st->fetchAll() as $s) {
        $d = ['services' => 1, 'minutes' => $s['fin_retenu'] ? ptDureeMin($s) : 0];
        if ($s['prevu_debut']) {
            $d['ponct_base'] = 1;
            $d['ponct_ok'] = strtotime($s['debut_reel']) <= strtotime($s['prevu_debut']) + $tol ? 1 : 0;
        } elseif (strpos((string)$s['alertes'], 'retard') !== false) {
            $d['ponct_base'] = 1;                       // pas d'horaire prévu connu, mais retard signalé
        }
        if ($s['debut_lat'] !== null) {
            $d['zone_base'] = 1;
            $d['zone_ok'] = (!(int)$s['debut_hors_zone'] && !(int)$s['fin_hors_zone']) ? 1 : 0;
        }
        $freq = (int)$s['freq'];
        if ($freq > 0 && $s['rmode'] !== 'aucune' && (int)$s['nb_points'] && $s['fin_retenu']) {
            $attendu = (int)floor(ptDureeMin($s) / $freq) * (int)$s['nb_points'];
            if ($attendu > 0) { $d['ronde_attendu'] = $attendu; $d['ronde_fait'] = min($attendu, (int)$s['nb_pass']); }
        }
        $d['pass_base'] = (int)$s['pass_gps']; $d['pass_zone'] = (int)$s['pass_zone'];
        $ajout((int)$s['mission_id'], $s['site_nom'], (int)$s['agent_id'], $s['prenom'] . ' ' . $s['agent_nom'], substr($s['debut_retenu'], 0, 10), $d);
    }

    // « Êtes-vous OK ? »
    $st = $db->prepare("SELECT c.*, m.nom AS site_nom, a.prenom, a.nom AS agent_nom FROM pt_ok_controles c
        JOIN missions m ON m.id = c.mission_id JOIN agents a ON a.id = c.agent_id
        WHERE c.statut NOT IN ('annule', 'attente') AND c.demande_le BETWEEN ? AND ?" . ($missionId ? ' AND c.mission_id = ' . (int)$missionId : ''));
    $st->execute([$d1, $d2]);
    foreach ($st->fetchAll() as $c) {
        $d = ['ok_base' => 1, 'ok_temps' => in_array($c['statut'], ['ok', 'aide'], true) ? 1 : 0, 'ok_sans' => in_array($c['statut'], ['sans_reponse', 'ok_tardif'], true) ? 1 : 0];
        if ($c['repondu_le']) { $d['ok_repondu'] = 1; $d['ok_delai_s'] = max(0, strtotime($c['repondu_le']) - strtotime($c['demande_le'])); }
        $ajout((int)$c['mission_id'], $c['site_nom'], (int)$c['agent_id'], $c['prenom'] . ' ' . $c['agent_nom'], substr($c['demande_le'], 0, 10), $d);
    }

    // Incidents et alertes : traités (clos) et délai de prise en charge
    $st = $db->prepare("SELECT e.*, m.nom AS site_nom, a.prenom, a.nom AS agent_nom FROM pt_evenements e
        LEFT JOIN missions m ON m.id = e.mission_id JOIN agents a ON a.id = e.agent_id
        WHERE e.type IN ('incident', 'sos') AND e.survenu_le BETWEEN ? AND ?" . ($missionId ? ' AND e.mission_id = ' . (int)$missionId : ''));
    $st->execute([$d1, $d2]);
    foreach ($st->fetchAll() as $e) {
        $d = ['inc' => 1, 'inc_clos' => $e['statut'] === 'clos' ? 1 : 0];
        if ($e['traite_le']) { $d['inc_traite'] = 1; $d['inc_delai_s'] = max(0, strtotime($e['traite_le']) - strtotime($e['survenu_le'])); }
        $ajout((int)$e['mission_id'], $e['site_nom'] ?: 'Site inconnu', (int)$e['agent_id'], $e['prenom'] . ' ' . $e['agent_nom'], substr($e['survenu_le'], 0, 10), $d);
    }

    $fin = function (array $t) { return array_map('ptQualiteFinir', $t); };
    $S = $fin($S); $A = $fin($A); $J = $fin($J);
    uasort($S, function ($x, $y) { return strcmp($x['libelle'], $y['libelle']); });
    uasort($A, function ($x, $y) { return ($x['indice'] ?? 101) <=> ($y['indice'] ?? 101) ?: strcmp($x['libelle'], $y['libelle']); });
    ksort($J);
    return ['global' => ptQualiteFinir($G), 'sites' => $S, 'agents' => $A, 'jours' => array_map(function ($j) { return $j['indice']; }, $J)];
}

/** Classe de couleur d'un taux (0..1) ou d'un indice (0..100). */
function ptQualiteNiveau(?float $v, bool $indice = false): string {
    if ($v === null) return 'na';
    if ($indice) $v /= 100;
    return $v >= 0.9 ? 'bon' : ($v >= 0.75 ? 'moyen' : 'faible');
}

function ptPct(?float $v): string { return $v === null ? '—' : (string)round($v * 100) . ' %'; }

function ptDureeCourte(?int $s): string {
    if ($s === null) return '—';
    if ($s < 60) return $s . ' s';
    if ($s < 3600) return round($s / 60) . ' min';
    return floor($s / 3600) . ' h ' . str_pad((string)round(($s % 3600) / 60), 2, '0', STR_PAD_LEFT);
}
