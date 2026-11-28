<?php
/**
 * Travailleur isolé — contrôle « Êtes-vous OK ? ».
 * Sur un site où il est activé (missions.pt_ok_freq_min > 0), l'agent en service reçoit une demande
 * toutes les N minutes. Sans réponse dans le délai (pt_ok_delai_min), une alerte de type SOS
 * (catégorie « sans_reponse ») est créée et les responsables sont prévenus (notification + e-mail).
 * Création des demandes : tâches planifiées (cron, toutes les 5 min) et, plus finement, l'application
 * de l'agent quand elle est ouverte (api/ok.php, toutes les 30 s).
 */

require_once __DIR__ . '/evenements.php';

/** Identifiant unique (UUID v4) généré côté serveur. */
function ptUuidV4(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/** Fréquences et délais proposés (minutes). */
function ptOkFrequences(): array { return [0 => 'Désactivé', 30 => 'Toutes les 30 min', 45 => 'Toutes les 45 min', 60 => 'Toutes les heures', 90 => 'Toutes les 1 h 30', 120 => 'Toutes les 2 h']; }
function ptOkDelais(): array { return [3 => '3 min', 5 => '5 min', 10 => '10 min', 15 => '15 min']; }

/**
 * Crée les demandes arrivées à échéance pour les services ouverts (tous, ou d'un seul agent).
 * Renvoie le nombre de demandes créées.
 */
function ptOkPlanifier(?int $now = null, ?int $agentId = null): int {
    $now = $now ?? time();
    $db = getDB();
    $sql = "SELECT s.id, s.agent_id, s.mission_id, s.debut_reel, m.nom AS site_nom, m.pt_ok_freq_min AS freq, m.pt_ok_delai_min AS delai,
            (SELECT MAX(c.demande_le) FROM pt_ok_controles c WHERE c.service_id = s.id) AS derniere,
            (SELECT COUNT(*) FROM pt_ok_controles c LEFT JOIN pt_evenements e ON e.id = c.evenement_id
                WHERE c.service_id = s.id AND (c.statut = 'attente'
                    OR (c.statut = 'sans_reponse' AND c.repondu_le IS NULL AND COALESCE(e.statut, 'ouvert') <> 'clos'))) AS en_attente
        FROM pt_services s JOIN missions m ON m.id = s.mission_id
        WHERE s.fin_retenu IS NULL AND s.statut <> 'annule' AND m.pt_ok_freq_min > 0"
        // Sites de démo : demandes seulement quand l'agent de démo a l'application ouverte (jamais par les tâches automatiques)
        . ($agentId ? " AND s.agent_id = " . (int)$agentId : " AND m.pt_demo = 0");
    $n = 0;
    $ins = $db->prepare("INSERT INTO pt_ok_controles (service_id, agent_id, mission_id, demande_le, echeance) VALUES (?,?,?,?,?)");
    foreach ($db->query($sql)->fetchAll() as $s) {
        if ((int)$s['en_attente']) continue;
        $base = strtotime($s['derniere'] ?: $s['debut_reel']);
        if ($now < $base + (int)$s['freq'] * 60) continue;
        $delai = max(1, (int)$s['delai']);
        $ins->execute([$s['id'], $s['agent_id'], $s['mission_id'], date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now + $delai * 60)]);
        $n++;
        try {
            ptNotifierAgent((int)$s['agent_id'], 'Êtes-vous OK ?', 'Touchez pour confirmer que tout va bien (avant ' . date('H\hi', $now + $delai * 60) . ').', 'app.php?ok=1', true);
        } catch (Throwable $e) { error_log('OV Pointage — notif OK : ' . $e->getMessage()); }
    }
    return $n;
}

/**
 * Demandes sans réponse à l'échéance → alerte SOS « sans réponse » + responsables prévenus.
 * Demandes d'un service terminé entre-temps → annulées. Renvoie le nombre d'alertes.
 */
function ptOkEscalader(?int $now = null): int {
    $now = $now ?? time();
    $db = getDB();
    $db->exec("UPDATE pt_ok_controles c JOIN pt_services s ON s.id = c.service_id SET c.statut = 'annule'
        WHERE c.statut = 'attente' AND (s.fin_retenu IS NOT NULL OR s.statut = 'annule')");
    $st = $db->prepare("SELECT c.*, a.prenom, a.nom, m.nom AS site_nom, s.debut_lat, s.debut_lng
        FROM pt_ok_controles c JOIN agents a ON a.id = c.agent_id JOIN missions m ON m.id = c.mission_id JOIN pt_services s ON s.id = c.service_id
        WHERE c.statut = 'attente' AND c.echeance < ? AND m.pt_demo = 0");
    $st->execute([date('Y-m-d H:i:s', $now)]);
    $n = 0;
    foreach ($st->fetchAll() as $c) {
        // Verrou : une seule alerte même si deux exécutions se croisent
        $up = $db->prepare("UPDATE pt_ok_controles SET statut = 'sans_reponse' WHERE id = ? AND statut = 'attente'");
        $up->execute([$c['id']]);
        if (!$up->rowCount()) continue;
        $qui = $c['prenom'] . ' ' . $c['nom'];
        $desc = 'Absence de réponse au contrôle « Êtes-vous OK ? » demandé à ' . date('H\hi', strtotime($c['demande_le']))
              . ' (délai dépassé à ' . date('H\hi', strtotime($c['echeance'])) . ').';
        $lat = $c['debut_lat'] !== null ? (float)$c['debut_lat'] : null;
        $lng = $c['debut_lng'] !== null ? (float)$c['debut_lng'] : null;
        $db->prepare("INSERT INTO pt_evenements (uuid, agent_id, mission_id, service_id, type, categorie, gravite, description, lat, lng, survenu_le, statut, visible_client)
            VALUES (?,?,?,?, 'sos', 'sans_reponse', 'critique', ?, ?, ?, ?, 'ouvert', 0)")
           ->execute([ptUuidV4(), $c['agent_id'], $c['mission_id'], $c['service_id'], $desc, $lat, $lng, date('Y-m-d H:i:s', $now)]);
        $evId = (int)$db->lastInsertId();
        $db->prepare("UPDATE pt_ok_controles SET evenement_id = ? WHERE id = ?")->execute([$evId, $c['id']]);
        $pos = $lat !== null ? "\nDernière position connue (prise de service) : https://www.google.com/maps?q=$lat,$lng" : '';
        try {
            ptNotifierResponsables('🚨 Sans réponse — ' . $qui, $qui . ' (' . $c['site_nom'] . ') n\'a pas répondu au contrôle « Êtes-vous OK ? ». Appelez-le immédiatement.' . $pos,
                'admin/evenements.php?id=' . $evId, true, true);
            ptNotifierAgent((int)$c['agent_id'], 'Êtes-vous OK ?', 'Sans réponse de votre part, votre responsable a été alerté. Touchez pour le rassurer.', 'app.php?ok=1', true);
        } catch (Throwable $e) { error_log('OV Pointage — alerte OK : ' . $e->getMessage()); }
        $n++;
    }
    return $n;
}

/** État pour l'application de l'agent : demande en attente, réglage du site, prochaine demande. */
function ptOkEtatAgent(int $agentId, ?int $now = null): array {
    $now = $now ?? time();
    $ouvert = ptServiceOuvert($agentId);
    if (!$ouvert) return ['actif' => false];
    $site = ptSite((int)$ouvert['mission_id']);
    $freq = (int)($site['pt_ok_freq_min'] ?? 0);
    if ($freq <= 0) return ['actif' => false];
    $db = getDB();
    $st = $db->prepare("SELECT c.*, e.statut AS ev_statut FROM pt_ok_controles c LEFT JOIN pt_evenements e ON e.id = c.evenement_id
        WHERE c.service_id = ? ORDER BY c.demande_le DESC, c.id DESC LIMIT 1");
    $st->execute([$ouvert['id']]);
    $c = $st->fetch() ?: null;
    // En attente, ou alerte « sans réponse » que le responsable n'a pas encore close
    $attente = $c && !$c['repondu_le'] && ($c['statut'] === 'attente' || ($c['statut'] === 'sans_reponse' && ($c['ev_statut'] ?? 'ouvert') !== 'clos'));
    $base = strtotime($c['demande_le'] ?? $ouvert['debut_reel']);
    return [
        'actif'     => true,
        'freq'      => $freq,
        'attente'   => $attente,
        'alerte'    => $attente && $c['statut'] === 'sans_reponse',
        'id'        => $attente ? (int)$c['id'] : null,
        'echeance'  => $attente ? date('H\hi', strtotime($c['echeance'])) : null,
        'reste_s'   => $attente ? max(0, strtotime($c['echeance']) - $now) : null,
        'prochain'  => $attente ? null : date('H\hi', max($now, $base + $freq * 60)),
    ];
}

/**
 * Réponse de l'agent : « ok » (tout va bien) ou « aide » (déclenche un SOS).
 * $p : reponse, lat, lng, precision.
 */
function ptOkRepondre(array $agent, array $p, ?int $now = null): array {
    $now = $now ?? time();
    $agentId = (int)$agent['id'];
    $rep = (string)($p['reponse'] ?? '');
    if (!in_array($rep, ['ok', 'aide'], true)) return ptErr(400, 'Réponse inconnue.');
    $db = getDB();
    $st = $db->prepare("SELECT c.* FROM pt_ok_controles c WHERE c.agent_id = ? AND c.repondu_le IS NULL AND c.statut IN ('attente','sans_reponse')
        AND c.demande_le >= ? ORDER BY c.demande_le DESC LIMIT 1");
    $st->execute([$agentId, date('Y-m-d H:i:s', $now - 12 * 3600)]);
    $c = $st->fetch();
    $lat = is_numeric($p['lat'] ?? null) ? (float)$p['lat'] : null;
    $lng = is_numeric($p['lng'] ?? null) ? (float)$p['lng'] : null;
    if ($c) {
        $statut = $rep === 'aide' ? 'aide' : ($c['statut'] === 'sans_reponse' ? 'ok_tardif' : 'ok');
        $db->prepare("UPDATE pt_ok_controles SET repondu_le = ?, statut = ?, lat = ?, lng = ? WHERE id = ?")
           ->execute([date('Y-m-d H:i:s', $now), $statut, $lat, $lng, $c['id']]);
        if ($statut === 'ok_tardif') {
            // L'alerte a été donnée : on rassure les responsables et on le note sur l'événement
            $qui = $agent['prenom'] . ' ' . $agent['nom'];
            if ($c['evenement_id']) {
                $db->prepare("UPDATE pt_evenements SET commentaire = CONCAT(COALESCE(commentaire, ''), ?) WHERE id = ?")
                   ->execute(['L\'agent a répondu « Je vais bien » à ' . date('H\hi', $now) . '. ', $c['evenement_id']]);
            }
            try { ptNotifierResponsables('✔ ' . $qui . ' va bien', $qui . ' a répondu « Je vais bien » à ' . date('H\hi', $now) . ' (après l\'alerte).', 'admin/evenements.php?id=' . (int)$c['evenement_id'], true); }
            catch (Throwable $e) { error_log('OV Pointage — notif OK tardif : ' . $e->getMessage()); }
        }
    } elseif ($rep === 'ok') {
        return ['http' => 200, 'ok' => true, 'message' => 'Merci, aucune demande en attente.'];
    }
    if ($rep === 'aide') {
        // Besoin d'aide : même chaîne d'alerte qu'un SOS
        $res = ptEnregistrerEvenement($agent, ['type' => 'sos', 'uuid' => ptUuidV4(), 'lat' => $lat, 'lng' => $lng, 'precision' => $p['precision'] ?? null,
            'description' => 'Réponse « J\'ai besoin d\'aide » au contrôle « Êtes-vous OK ? ».'], $now);
        if ($c && !empty($res['id'])) $db->prepare("UPDATE pt_ok_controles SET evenement_id = ? WHERE id = ?")->execute([$res['id'], $c['id']]);
        return ['http' => 200, 'ok' => true, 'message' => 'Alerte envoyée : votre responsable est prévenu et va vous appeler.'];
    }
    return ['http' => 200, 'ok' => true, 'message' => 'Merci, c\'est noté. Bon service !'];
}
