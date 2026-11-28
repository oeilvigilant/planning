<?php
/**
 * Supervision en direct (écran mural) : état de chaque site actif, alertes, fil d'activité.
 * Niveau d'un site : alerte (rouge) > attention (orange) > ok (vert) > calme (gris : rien de prévu, personne en poste).
 */
require_once __DIR__ . '/evenements.php';
require_once __DIR__ . '/couverture.php';

function ptSupervision(?int $now = null): array {
    $now = $now ?? time();
    $db = getDB();
    $jour = date('Y-m-d', $now);
    $marge = max(0, (int)getParam('pointage_ronde_marge_min', '15')) * 60;
    $sites = [];
    $tous = $db->query("SELECT m.*, c.nom AS client_nom FROM missions m LEFT JOIN clients c ON c.id = m.client_id
        WHERE m.actif = 1 AND m.pt_gere = 1 ORDER BY m.nom")->fetchAll();
    $qPres = $db->prepare("SELECT s.id, s.debut_reel, s.alertes, a.prenom, a.nom, a.pt_type_agent FROM pt_services s JOIN agents a ON a.id = s.agent_id
        WHERE s.mission_id = ? AND s.fin_retenu IS NULL AND s.statut <> 'annule' ORDER BY s.debut_reel");
    $qSos = $db->prepare("SELECT id, categorie, survenu_le FROM pt_evenements WHERE mission_id = ? AND type = 'sos' AND statut <> 'clos' ORDER BY survenu_le DESC");
    $qInc = $db->prepare("SELECT COUNT(*) AS n, SUM(gravite IN ('haute','critique')) AS graves FROM pt_evenements WHERE mission_id = ? AND type = 'incident' AND statut <> 'clos'");
    $qOk = $db->prepare("SELECT COUNT(*) FROM pt_ok_controles WHERE mission_id = ? AND statut = 'attente'");
    $qPass = $db->prepare("SELECT MAX(scanne_le) FROM pt_passages WHERE mission_id = ?");
    $qTent = $db->prepare("SELECT COUNT(*) FROM pt_tentatives WHERE mission_id = ? AND vu = 0 AND created_at >= ?");
    $qDer = $db->prepare("SELECT type, categorie, gravite, survenu_le, description FROM pt_evenements WHERE mission_id = ? ORDER BY survenu_le DESC LIMIT 1");
    foreach ($tous as $m) {
        if (!ptSiteEnMission($m, $now)) continue;
        $id = (int)$m['id'];
        $postes = ptPostes($id);
        $j = ptCouvertureJour($id, $jour, $now, ['postes' => $postes]);
        $requis = 0;
        foreach (array_merge(ptCreneauxJour($id, date('Y-m-d', $now - 86400), $postes), ptCreneauxJour($id, $jour, $postes)) as $c) {
            if ($now >= $c['debut'] && $now < $c['fin']) $requis += $c['nb'];
        }
        $qPres->execute([$id]); $pres = $qPres->fetchAll();
        $qSos->execute([$id]); $sos = $qSos->fetchAll();
        $qInc->execute([$id]); $inc = $qInc->fetch();
        $qOk->execute([$id]); $okAtt = (int)$qOk->fetchColumn();
        $qTent->execute([$id, $jour . ' 00:00:00']); $tent = (int)$qTent->fetchColumn();
        $qDer->execute([$id]); $der = $qDer->fetch();
        // Ronde en retard : fréquence imposée, quelqu'un en poste, dernier passage trop ancien
        $rondeRetard = false;
        if ((int)$m['pt_ronde_freq_min'] > 0 && $m['pt_ronde_mode'] !== 'aucune' && $pres) {
            $qPass->execute([$id]); $dp = $qPass->fetchColumn();
            $ref = max($dp ? strtotime($dp) : 0, strtotime($pres[0]['debut_reel']));
            $rondeRetard = $now - $ref > (int)$m['pt_ronde_freq_min'] * 60 + $marge;
        }
        $alertes = [];
        foreach ($sos as $s) $alertes[] = ['rouge', $s['categorie'] === 'sans_reponse' ? 'fa-user-shield' : 'fa-bell', $s['categorie'] === 'sans_reponse' ? 'Sans réponse « Êtes-vous OK ? »' : 'SOS', 'evenements.php?id=' . $s['id']];
        if ($requis > count($pres)) $alertes[] = ['rouge', 'fa-user-slash', 'Poste non couvert (' . count($pres) . '/' . $requis . ')', 'couverture.php?site=' . $id];
        if ((int)$inc['graves']) $alertes[] = ['rouge', 'fa-triangle-exclamation', (int)$inc['graves'] . ' incident(s) grave(s)', 'evenements.php?site=' . $id];
        if ((int)$inc['n'] - (int)$inc['graves'] > 0) $alertes[] = ['orange', 'fa-circle-exclamation', ((int)$inc['n'] - (int)$inc['graves']) . ' incident(s) ouvert(s)', 'evenements.php?site=' . $id];
        if ($okAtt) $alertes[] = ['orange', 'fa-hourglass-half', '« Êtes-vous OK ? » en attente', 'couverture.php?site=' . $id];
        if ($rondeRetard) $alertes[] = ['orange', 'fa-route', 'Ronde en retard', 'rondes.php?site=' . $id];
        if ($tent) $alertes[] = ['orange', 'fa-ban', $tent . ' pointage(s) refusé(s)', 'agents.php'];
        foreach ($pres as $p) if (array_intersect(explode(',', (string)$p['alertes']), ['hors_zone', 'retard'])) { $alertes[] = ['orange', 'fa-location-crosshairs', 'Prise de service à vérifier', 'pointages.php?site=' . $id]; break; }
        // Pointages attendus : créneaux en cours (y compris une nuit commencée la veille) et prochain créneau
        $prochain = null;
        foreach (array_merge(ptCreneauxStatut($id, date('Y-m-d', $now - 86400), $now, $postes), ptCreneauxStatut($id, $jour, $now, $postes)) as $c) {
            $quoi = date('H\hi', $c['debut']) . ' · ' . ptTypeLibelle($c['type']);
            if ($c['statut'] === 'a_venir' && $c['debut'] - $now <= 3 * 3600 && !$prochain) $prochain = $quoi;
            if ($now < $c['debut'] || $now >= $c['fin']) continue;
            if ($c['statut'] === 'retard') $alertes[] = ['orange', 'fa-clock', 'Pointage en retard : ' . $quoi . ' (+' . $c['retard_min'] . ' min)', 'couverture.php?site=' . $id];
            if ($c['statut'] === 'manque') $alertes[] = ['rouge', 'fa-circle-xmark', 'Pointage manqué : ' . $quoi, 'couverture.php?site=' . $id];
        }
        $niveau = 'ok';
        foreach ($alertes as $a) { if ($a[0] === 'rouge') { $niveau = 'alerte'; break; } $niveau = 'attention'; }
        if ($niveau === 'ok' && !$requis && !$pres) $niveau = 'calme';
        // Mini-ligne du jour (couvert / partiel / non couvert) et événements
        $d0 = $j['debut']; $segs = [];
        foreach ($j['segments'] as [$a, $b, $r, $p]) {
            if ($r <= 0 && $p <= 0) continue;
            $segs[] = [round(($a - $d0) / 864, 2), round(($b - $a) / 864, 2), $r === 0 ? 'hors' : ($p >= $r ? 'ok' : ($p > 0 ? 'partiel' : 'vide'))];
        }
        $sites[] = [
            'id' => $id, 'nom' => $m['nom'], 'client' => (string)$m['client_nom'], 'niveau' => $niveau, 'prochain' => $prochain,
            'requis' => $requis, 'presents' => count($pres), 'taux' => $j['taux'] === null ? null : (int)round($j['taux'] * 100),
            'agents' => array_map(function ($p) use ($now) {
                return ['nom' => $p['prenom'] . ' ' . mb_strtoupper(mb_substr($p['nom'], 0, 1)) . '.', 'type' => ptTypeLibelle($p['pt_type_agent']),
                        'depuis' => date('H\hi', strtotime($p['debut_reel'])), 'duree' => ptFormatDuree((int)floor(($now - strtotime($p['debut_reel'])) / 60))];
            }, $pres),
            'alertes' => array_map(function ($a) { return ['niveau' => $a[0], 'icone' => $a[1], 'texte' => $a[2], 'lien' => $a[3]]; }, $alertes),
            'segments' => $segs, 'maintenant' => round(($now - $d0) / 864, 2),
            'evts' => array_map(function ($e) use ($d0) { return [round(($e['t'] - $d0) / 864, 2), $e['type'], $e['gravite'], date('H\hi', $e['t']) . ' · ' . $e['libelle']]; }, $j['evenements']),
            'dernier' => $der ? date('H\hi', strtotime($der['survenu_le'])) . ' · ' . ($der['type'] === 'sos' ? 'Alerte' : (ptCategories($der['type'])[$der['categorie']] ?? $der['categorie']))
                                . ($der['description'] ? ' — ' . mb_substr((string)$der['description'], 0, 80) : '') : '',
        ];
    }
    $rang = ['alerte' => 0, 'attention' => 1, 'ok' => 2, 'calme' => 3];
    usort($sites, function ($a, $b) use ($rang) { return $rang[$a['niveau']] <=> $rang[$b['niveau']] ?: strcmp($a['nom'], $b['nom']); });

    // Fil d'activité (dernières 12 h) : événements, prises et fins de service, sur les sites suivis
    $fil = [];
    $depuis = date('Y-m-d H:i:s', $now - 12 * 3600);
    $st = $db->prepare("SELECT e.id, e.type, e.categorie, e.gravite, e.survenu_le AS t, e.description, a.prenom, a.nom, m.nom AS site FROM pt_evenements e
        JOIN agents a ON a.id = e.agent_id JOIN missions m ON m.id = e.mission_id AND m.pt_gere = 1 WHERE e.survenu_le >= ? ORDER BY e.survenu_le DESC LIMIT 15");
    $st->execute([$depuis]);
    foreach ($st->fetchAll() as $e) {
        $lib = $e['type'] === 'sos' ? ($e['categorie'] === 'sans_reponse' ? 'Sans réponse « Êtes-vous OK ? »' : 'SOS') : (ptCategories($e['type'])[$e['categorie']] ?? $e['categorie']);
        $fil[] = ['cle' => 'e' . $e['id'], 't' => strtotime($e['t']), 'type' => $e['type'] === 'sos' ? 'sos' : ($e['type'] === 'incident' ? 'incident' : 'mc'),
                  'texte' => $lib . ' — ' . $e['prenom'] . ' ' . mb_substr($e['nom'], 0, 1) . '.', 'site' => $e['site'], 'detail' => mb_substr((string)$e['description'], 0, 90)];
    }
    $st = $db->prepare("SELECT s.id, s.debut_reel, s.fin_reel, a.prenom, a.nom, m.nom AS site FROM pt_services s JOIN agents a ON a.id = s.agent_id
        JOIN missions m ON m.id = s.mission_id AND m.pt_gere = 1 WHERE s.statut <> 'annule' AND (s.debut_reel >= ? OR s.fin_reel >= ?) ORDER BY GREATEST(s.debut_reel, COALESCE(s.fin_reel, s.debut_reel)) DESC LIMIT 15");
    $st->execute([$depuis, $depuis]);
    foreach ($st->fetchAll() as $s) {
        $qui = $s['prenom'] . ' ' . mb_substr($s['nom'], 0, 1) . '.';
        if (strtotime($s['debut_reel']) >= $now - 12 * 3600) $fil[] = ['cle' => 'd' . $s['id'], 't' => strtotime($s['debut_reel']), 'type' => 'debut', 'texte' => 'Prise de service — ' . $qui, 'site' => $s['site'], 'detail' => ''];
        if ($s['fin_reel'] && strtotime($s['fin_reel']) >= $now - 12 * 3600) $fil[] = ['cle' => 'f' . $s['id'], 't' => strtotime($s['fin_reel']), 'type' => 'fin', 'texte' => 'Fin de service — ' . $qui, 'site' => $s['site'], 'detail' => ''];
    }
    usort($fil, function ($a, $b) { return $b['t'] <=> $a['t']; });
    $fil = array_slice($fil, 0, 15);
    foreach ($fil as &$f) $f['heure'] = date('H\hi', $f['t']);
    unset($f);

    $tot = ['sites' => count($sites), 'alerte' => 0, 'attention' => 0, 'ok' => 0, 'calme' => 0, 'presents' => 0, 'requis' => 0];
    foreach ($sites as $s) { $tot[$s['niveau']]++; $tot['presents'] += $s['presents']; $tot['requis'] += $s['requis']; }
    return ['heure' => date('H:i:s', $now), 'totaux' => $tot, 'sites' => $sites, 'fil' => $fil];
}
