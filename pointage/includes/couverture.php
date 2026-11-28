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

    return ['jour' => $jour, 'debut' => $d0, 'fin' => $d1, 'fin_calc' => $finCalc, 'creneaux' => $creneaux, 'segments' => $segments, 'trous' => $trous,
            'taux' => $minReq > 0 ? $minCouv / $minReq : null, 'min_requises' => (int)round($minReq), 'min_couvertes' => (int)round($minCouv),
            'agents' => $agents, 'evenements' => $evs, 'rondes' => $rondes, 'valide' => $st->fetch() ?: null,
            'aujourdhui' => $jour === date('Y-m-d', $now), 'futur' => $d0 > $now];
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
        $h .= '<div class="cv-piste cv-agent"><i class="cv-barre' . ($g['en_cours'] ? ' en-cours' : '') . ($alerte ? ' alerte' : '') . '" style="left:' . ptPctJour($g['a'], $d0)
            . '%;width:' . ptPctJour($d0 + ($g['b'] - $g['a']), $d0) . '%" title="' . h($tip) . '"><span>' . h($nom) . '</span></i></div>';
    }
    return $h . '</div>';
}
