<?php
/**
 * Couverture d'un site, jour par jour : prévu (besoins du site) contre présent (pointages),
 * trous de couverture, agents et événements posés sur une ligne de temps continue.
 * Le client ne voit le prévu et les trous d'une journée qu'après validation par un responsable (pt_couverture_jours).
 */

/**
 * Calcule une journée. Renvoie :
 * debut, fin (bornes du jour), fin_calc (maintenant pour aujourd'hui), segments [[a, b, requis, presents]],
 * trous [[a, b, manque]], taux (0..1 ou null), min_requises, min_couvertes, agents [[nom, type, matricule, a, b, en_cours, alertes, service_id]],
 * evenements [[heure, type, categorie, gravite, libelle, visible_client, id]], valide (ligne pt_couverture_jours ou null).
 */
function ptCouvertureJour(int $missionId, string $jour, ?int $now = null, ?array $cache = null): array {
    $now = $now ?? time();
    $db = getDB();
    $d0 = strtotime($jour . ' 00:00:00'); $d1 = $d0 + 86400;
    $finCalc = min($d1, max($d0, $now));
    $postes = $cache['postes'] ?? ptPostes($missionId);

    // Créneaux prévus touchant ce jour (ceux de la veille peuvent déborder après minuit)
    $creneaux = array_merge(ptCreneauxJour($missionId, date('Y-m-d', $d0 - 86400), $postes), ptCreneauxJour($missionId, $jour, $postes));
    $creneaux = array_values(array_filter($creneaux, function ($c) use ($d0, $d1) { return $c['fin'] > $d0 && $c['debut'] < $d1; }));

    // Présences : services qui chevauchent le jour
    $st = $db->prepare("SELECT s.id, s.debut_retenu, s.fin_retenu, s.statut, s.alertes, a.prenom, a.nom, a.matricule, a.pt_type_agent
        FROM pt_services s JOIN agents a ON a.id = s.agent_id
        WHERE s.mission_id = ? AND s.statut <> 'annule' AND s.debut_retenu < ? AND (s.fin_retenu IS NULL OR s.fin_retenu > ?)
        ORDER BY s.debut_retenu");
    $st->execute([$missionId, date('Y-m-d H:i:s', $d1), date('Y-m-d H:i:s', $d0)]);
    $agents = [];
    foreach ($st->fetchAll() as $s) {
        $a = max($d0, strtotime($s['debut_retenu']));
        $b = $s['fin_retenu'] ? min($d1, strtotime($s['fin_retenu'])) : min($d1, max($a, $now));
        if ($b <= $a) continue;
        $agents[] = ['prenom' => $s['prenom'], 'nom' => $s['nom'], 'matricule' => $s['matricule'], 'type' => $s['pt_type_agent'],
                     'a' => $a, 'b' => $b, 'en_cours' => !$s['fin_retenu'], 'statut' => $s['statut'],
                     'prise' => strtotime($s['debut_retenu']), 'fin_pointee' => $s['fin_retenu'] ? strtotime($s['fin_retenu']) : null,
                     'alertes' => array_values(array_filter(explode(',', (string)$s['alertes']), function ($x) { return $x !== 'hors_ligne'; })), 'service_id' => (int)$s['id']];
    }

    // Balayage : à chaque changement (début/fin de créneau ou de présence), requis et présents
    $pts = [$d0, $finCalc];
    foreach ($creneaux as $c) { $pts[] = max($d0, $c['debut']); $pts[] = min($d1, $c['fin']); }
    foreach ($agents as $g) { $pts[] = $g['a']; $pts[] = $g['b']; }
    $pts = array_values(array_unique(array_filter($pts, function ($t) use ($d0, $finCalc) { return $t >= $d0 && $t <= $finCalc; })));
    sort($pts);
    $segments = []; $trous = []; $minReq = 0; $minCouv = 0;
    for ($i = 0; $i + 1 < count($pts); $i++) {
        [$a, $b] = [$pts[$i], $pts[$i + 1]];
        if ($b <= $a) continue;
        $m = ($a + $b) / 2; $req = 0; $pres = 0;
        foreach ($creneaux as $c) if ($m >= $c['debut'] && $m < $c['fin']) $req += $c['nb'];
        foreach ($agents as $g) if ($m >= $g['a'] && $m < $g['b']) $pres++;
        $segments[] = [$a, $b, $req, $pres];
        $dur = ($b - $a) / 60;
        $minReq += $req * $dur; $minCouv += min($req, $pres) * $dur;
        if ($pres < $req) {
            $last = count($trous) - 1;
            if ($last >= 0 && $trous[$last][1] === $a && $trous[$last][2] === $req - $pres) $trous[$last][1] = $b;
            else $trous[] = [$a, $b, $req - $pres];
        }
    }
    // On ignore les micro-trous (moins de 5 min : relève, arrondis de pointage)
    $trous = array_values(array_filter($trous, function ($t) { return $t[1] - $t[0] >= 300; }));

    // Événements du jour
    $st = $db->prepare("SELECT id, type, categorie, gravite, survenu_le, visible_client, description FROM pt_evenements
        WHERE mission_id = ? AND survenu_le >= ? AND survenu_le < ? ORDER BY survenu_le");
    $st->execute([$missionId, date('Y-m-d H:i:s', $d0), date('Y-m-d H:i:s', $d1)]);
    $evs = [];
    foreach ($st->fetchAll() as $e) {
        $lib = $e['type'] === 'sos' ? ($e['categorie'] === 'sans_reponse' ? 'Sans réponse « Êtes-vous OK ? »' : 'SOS')
             : (ptCategories($e['type'])[$e['categorie']] ?? ucfirst((string)$e['categorie']));
        $evs[] = ['t' => strtotime($e['survenu_le']), 'type' => $e['type'], 'gravite' => $e['gravite'], 'libelle' => $lib,
                  'visible_client' => (int)$e['visible_client'], 'id' => (int)$e['id'], 'texte' => mb_substr((string)$e['description'], 0, 140)];
    }
    // Rondes : nombre de passages (affiché en petites marques)
    $st = $db->prepare("SELECT scanne_le FROM pt_passages WHERE mission_id = ? AND scanne_le >= ? AND scanne_le < ? ORDER BY scanne_le");
    $st->execute([$missionId, date('Y-m-d H:i:s', $d0), date('Y-m-d H:i:s', $d1)]);
    $rondes = array_map('strtotime', $st->fetchAll(PDO::FETCH_COLUMN));

    $st = $db->prepare("SELECT * FROM pt_couverture_jours WHERE mission_id = ? AND jour = ?");
    $st->execute([$missionId, $jour]);

    return ['mission_id' => $missionId, 'jour' => $jour, 'debut' => $d0, 'fin' => $d1, 'fin_calc' => $finCalc, 'creneaux' => $creneaux, 'segments' => $segments, 'trous' => $trous,
            'taux' => $minReq > 0 ? $minCouv / $minReq : null, 'min_requises' => (int)round($minReq), 'min_couvertes' => (int)round($minCouv),
            'agents' => $agents, 'evenements' => $evs, 'rondes' => $rondes, 'valide' => $st->fetch() ?: null,
            'aujourdhui' => $jour === date('Y-m-d', $now), 'futur' => $d0 > $now];
}

/**
 * Pointages attendus d'une journée : un élément par créneau prévu qui commence ce jour-là.
 * statut : a_venir (pas encore commencé), attente (commencé, dans la tolérance), retard (tolérance dépassée),
 *          manque (délai « poste non pris » dépassé, ou créneau passé, sans assez d'arrivées), ok, ok_retard (tous arrivés, au moins un en retard),
 *          continu (poste 24 h/24 : suivi par la ligne de présence).
 * arrivees : [['agent_id', 'nom', 'heure', 'retard_min', 'service_id']], manquants : nombre d'agents qui ne sont pas venus.
 */
function ptCreneauxStatut(int $missionId, string $jour, ?int $now = null, ?array $postes = null): array {
    $now = $now ?? time();
    $postes = $postes ?? ptPostes($missionId);
    $creneaux = ptCreneauxJour($missionId, $jour, $postes);
    if (!$creneaux) return [];
    usort($creneaux, function ($a, $b) { return $a['debut'] <=> $b['debut']; });
    $tol = max(0, (int)getParam('pointage_tolerance_min', '5')) * 60;
    $nonPris = max(5, (int)getParam('pointage_alerte_non_pris_min', '15')) * 60;
    $d0 = strtotime($jour);
    $st = getDB()->prepare("SELECT s.id, s.agent_id, s.debut_reel, s.fin_retenu, a.prenom, a.nom, a.pt_type_agent FROM pt_services s JOIN agents a ON a.id = s.agent_id
        WHERE s.mission_id = ? AND s.statut <> 'annule' AND s.debut_reel >= ? AND s.debut_reel < ? ORDER BY s.debut_reel");
    $st->execute([$missionId, date('Y-m-d H:i:s', $d0 - 3 * 3600), date('Y-m-d H:i:s', $d0 + 2 * 86400)]);
    $services = $st->fetchAll();
    $pris = [];
    $res = [];
    foreach ($creneaux as $c) {
        $h24 = ($c['fin'] - $c['debut']) >= 86400;
        $r = $c + ['h24' => $h24, 'arrivees' => [], 'manquants' => 0, 'statut' => 'a_venir', 'retard_min' => 0];
        if ($h24) { $r['statut'] = $c['debut'] > $now ? 'a_venir' : 'continu'; $res[] = $r; continue; }
        // Arrivées : prise de service entre 2 h avant le début et la fin du créneau. D'abord les agents du bon type
        // (ou sans type) ; s'il en manque, un agent présent d'un autre type compte aussi (signalé) — comme sur la ligne de présence.
        foreach ([true, false] as $memeType) {
            foreach ($services as $s) {
                if (count($r['arrivees']) >= $c['nb'] || isset($pris[$s['id']])) continue;
                $t = strtotime($s['debut_reel']);
                if ($t < $c['debut'] - 2 * 3600 || $t >= $c['fin']) continue;
                $ok = !$s['pt_type_agent'] || $s['pt_type_agent'] === $c['type'];
                if ($ok !== $memeType) continue;
                $pris[$s['id']] = 1;
                $r['arrivees'][] = ['agent_id' => (int)$s['agent_id'], 'nom' => $s['prenom'] . ' ' . $s['nom'], 'heure' => date('H\hi', $t),
                                    'retard_min' => $t - $c['debut'] > $tol ? (int)round(($t - $c['debut']) / 60) : 0, 'service_id' => (int)$s['id'],
                                    'autre_type' => $ok ? null : ptTypeLibelle($s['pt_type_agent'])];
            }
        }
        $r['manquants'] = max(0, $c['nb'] - count($r['arrivees']));
        $enRetard = array_filter($r['arrivees'], function ($a) { return $a['retard_min'] > 0; });
        if ($c['debut'] > $now) $r['statut'] = 'a_venir';
        elseif (!$r['manquants']) $r['statut'] = $enRetard ? 'ok_retard' : 'ok';
        elseif ($now >= $c['fin'] || $now >= $c['debut'] + $nonPris) $r['statut'] = 'manque';
        elseif ($now > $c['debut'] + $tol) $r['statut'] = 'retard';
        else $r['statut'] = 'attente';
        $r['retard_min'] = $c['debut'] <= $now ? (int)floor((min($now, $c['fin']) - $c['debut']) / 60) : 0;
        $res[] = $r;
    }
    return $res;
}

/** Libellé et classe d'un statut de créneau. */
function ptCreneauLibelle(array $c): array {
    $h = date('H\hi', $c['debut']);
    switch ($c['statut']) {
        case 'a_venir': return ['À faire à ' . $h, 'avenir', 'fa-hourglass-start'];
        case 'attente': return ['En attente de pointage', 'attente', 'fa-hourglass-half'];
        case 'retard':  return ['En retard (+' . $c['retard_min'] . ' min)', 'retard', 'fa-clock'];
        case 'manque':  return [$c['manquants'] . ' pointage(s) manqué(s)', 'manque', 'fa-circle-xmark'];
        case 'ok_retard': return ['Fait, avec retard', 'okretard', 'fa-circle-check'];
        case 'continu': return ['Présence continue', 'continu', 'fa-infinity'];
        default: return ['Fait à l\'heure', 'ok', 'fa-circle-check'];
    }
}

/**
 * Relance les agents affectés au site (du type demandé, ou tous), qui ne sont pas en service : notification urgente.
 * Renvoie ['agents' => [[id, nom, telephone, notifie (nb d'appareils)]], 'notifies' => n].
 */
function ptRelancerAgents(int $missionId, ?string $type, ?int $debut = null): array {
    $db = getDB();
    $site = ptSite($missionId);
    $st = $db->prepare("SELECT a.id, a.prenom, a.nom, a.telephone, a.pt_type_agent FROM mission_agents ma JOIN agents a ON a.id = ma.agent_id AND a.actif = 1
        WHERE ma.mission_id = ? AND (? IS NULL OR COALESCE(a.pt_type_agent, ?) = ?)
          AND NOT EXISTS (SELECT 1 FROM pt_services s WHERE s.agent_id = a.id AND s.fin_retenu IS NULL AND s.statut <> 'annule')
        ORDER BY a.nom, a.prenom");
    $st->execute([$missionId, $type, $type, $type]);
    $agents = []; $n = 0;
    foreach ($st->fetchAll() as $a) {
        $nb = 0;
        try {
            $nb = ptNotifierAgent((int)$a['id'], 'Votre responsable vous relance',
                ($debut ? 'Le poste ' . ptTypeLibelle($type) . ' de ' . date('H\hi', $debut) . ' sur ' : 'Poste sur ') . ($site['nom'] ?? 'votre site')
                . ' n\'est pas pointé. Pointez votre prise de service, ou appelez votre responsable.', 'app.php', true);
        } catch (Throwable $e) { error_log('OV Pointage — relance : ' . $e->getMessage()); }
        if ($nb) $n++;
        $agents[] = ['id' => (int)$a['id'], 'nom' => $a['prenom'] . ' ' . $a['nom'], 'telephone' => (string)$a['telephone'], 'notifie' => $nb];
    }
    return ['agents' => $agents, 'notifies' => $n];
}

/** Valide (ou dé-valide) la couverture d'une journée pour le client. */
function ptCouvertureValider(int $missionId, string $jour, int $userId, ?string $commentaire = null): void {
    getDB()->prepare("INSERT INTO pt_couverture_jours (mission_id, jour, commentaire, valide_par, valide_le) VALUES (?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE commentaire = VALUES(commentaire), valide_par = VALUES(valide_par), valide_le = NOW()")
       ->execute([$missionId, $jour, $commentaire !== null && trim($commentaire) !== '' ? mb_substr(trim($commentaire), 0, 500) : null, $userId ?: null]);
}
function ptCouvertureDevalider(int $missionId, string $jour): void {
    getDB()->prepare("DELETE FROM pt_couverture_jours WHERE mission_id = ? AND jour = ?")->execute([$missionId, $jour]);
}

/** Position en % d'un instant dans la journée. */
function ptPctJour(int $t, int $d0): string { return rtrim(rtrim(number_format(max(0, min(100, ($t - $d0) / 864)), 3, '.', ''), '0'), '.'); }

/**
 * HTML d'une journée sur la ligne de temps.
 * $vue : 'admin' (tout), 'client' (initiales, événements visibles du client ; prévu et trous seulement si validé).
 */
function ptFriseJour(array $j, string $vue = 'admin', int $delai = 0): string {
    $client = $vue === 'client';
    $montrerPrevu = !$client || $j['valide'];
    $d0 = $j['debut'];
    $h = '<div class="cv-frise" style="--delai:' . $delai . 'ms">';
    // Graduation
    $h .= '<div class="cv-axe">';
    foreach ([0, 3, 6, 9, 12, 15, 18, 21] as $hh) $h .= '<span style="left:' . ($hh / 24 * 100) . '%">' . sprintf('%02d', $hh) . 'h</span>';
    $h .= '</div><div class="cv-piste cv-principale">';
    if ($montrerPrevu) {
        foreach ($j['segments'] as [$a, $b, $req, $pres]) {
            if ($req <= 0 && $pres <= 0) continue;
            $cls = $req === 0 ? 'hors' : ($pres >= $req ? 'ok' : ($pres > 0 ? 'partiel' : 'vide'));
            $tip = date('H\hi', $a) . ' → ' . date('H\hi', $b) . ' · ' . $pres . ' présent(s)' . ($req ? ' / ' . $req . ' prévu(s)' : '');
            $h .= '<i class="cv-seg ' . $cls . '" style="left:' . ptPctJour($a, $d0) . '%;width:' . ptPctJour($d0 + ($b - $a), $d0) . '%" title="' . h($tip) . '"></i>';
        }
    } else {
        // Client, journée non validée : seulement la présence, sans prévu ni trous
        foreach ($j['segments'] as [$a, $b, $req, $pres]) {
            if ($pres <= 0) continue;
            $h .= '<i class="cv-seg ok" style="left:' . ptPctJour($a, $d0) . '%;width:' . ptPctJour($d0 + ($b - $a), $d0) . '%" title="' . h(date('H\hi', $a) . ' → ' . date('H\hi', $b) . ' · ' . $pres . ' présent(s)') . '"></i>';
        }
    }
    if ($j['aujourdhui']) $h .= '<b class="cv-maintenant" style="left:' . ptPctJour($j['fin_calc'], $d0) . '%" title="Maintenant"></b>';
    // Événements posés sur la ligne
    foreach ($j['evenements'] as $e) {
        if ($client && !$e['visible_client']) continue;
        $ic = $e['type'] === 'sos' ? 'fa-bell' : ($e['type'] === 'incident' ? 'fa-triangle-exclamation' : 'fa-book');
        $cl = $e['type'] === 'sos' ? 'sos' : ($e['type'] === 'incident' ? ('inc g-' . $e['gravite']) : 'mc');
        $tip = date('H\hi', $e['t']) . ' · ' . $e['libelle'] . ($e['texte'] !== '' ? ' — ' . $e['texte'] : '');
        $tag = $client ? 'span' : 'a';
        $h .= '<' . $tag . ' class="cv-ev ' . $cl . '" style="left:' . ptPctJour($e['t'], $d0) . '%"' . ($client ? '' : ' href="evenements.php?id=' . $e['id'] . '"')
            . ' title="' . h($tip) . '"><i class="fa ' . $ic . '"></i></' . $tag . '>';
    }
    foreach ($j['rondes'] as $t) $h .= '<u class="cv-ronde" style="left:' . ptPctJour($t, $d0) . '%" title="Passage de ronde ' . date('H\hi', $t) . '"></u>';
    $h .= '</div>';
    // Une piste par agent
    foreach ($j['agents'] as $g) {
        $nom = $client ? ptNomClient($g['prenom'], $g['nom'], $g['matricule'], $g['type']) : $g['prenom'] . ' ' . $g['nom'] . ' · ' . ptTypeLibelle($g['type']);
        $alerte = !$client && $g['alertes'];
        $tip = $nom . ' · ' . date('H\hi', $g['a']) . ' → ' . ($g['en_cours'] ? 'en cours' : date('H\hi', $g['b']))
             . ($alerte ? ' · ' . implode(', ', array_map('ptLibelleAlerte', $g['alertes'])) : '');
        $tagB = $client ? 'i' : 'a';
        $lienB = $client ? '' : ' href="pointages.php?statut=tous&amp;site=' . (int)$j['mission_id'] . '&amp;du=' . date('Y-m-d', $g['prise']) . '&amp;au=' . date('Y-m-d', $g['prise']) . '"';
        $h .= '<div class="cv-piste cv-agent"><' . $tagB . $lienB . ' class="cv-barre' . ($g['en_cours'] ? ' en-cours' : '') . ($alerte ? ' alerte' : '') . '" style="left:' . ptPctJour($g['a'], $d0)
            . '%;width:' . ptPctJour($d0 + ($g['b'] - $g['a']), $d0) . '%" title="' . h($tip) . '"><span>' . h($nom) . '</span></' . $tagB . '>';
        // Repères de pointage : prise et fin de service (heures pointées)
        if ($g['prise'] >= $d0 && $g['prise'] < $j['fin']) $h .= '<s class="cv-pt" style="left:' . ptPctJour($g['prise'], $d0) . '%" title="' . h('Prise de service ' . date('H\hi', $g['prise'])) . '">' . date('H\hi', $g['prise']) . '</s>';
        if ($g['fin_pointee'] && $g['fin_pointee'] > $d0 && $g['fin_pointee'] <= $j['fin']) $h .= '<s class="cv-pt fin" style="left:' . ptPctJour($g['fin_pointee'], $d0) . '%" title="' . h('Fin de service ' . date('H\hi', $g['fin_pointee'])) . '">' . date('H\hi', $g['fin_pointee']) . '</s>';
        $h .= '</div>';
    }
    return $h . '</div>';
}
