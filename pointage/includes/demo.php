<?php
/**
 * Mode démonstration : crée un jeu de données fictif et réaliste (3 sites, 6 agents, 14 jours d'activité,
 * 2 agents en poste, un portail client) pour présenter l'outil à un prospect, puis le supprime entièrement.
 * Tout ce qui est créé est noté (identifiants) dans parametres.pointage_demo : la suppression ne touche qu'à ça.
 * Les sites de démo ont missions.pt_demo = 1 : les tâches automatiques les ignorent (aucune alerte, aucun e-mail).
 */

function ptDemoEtat(): array {
    $e = json_decode(getParam('pointage_demo', ''), true);
    return is_array($e) ? $e : [];
}
function ptDemoActif(): bool { return !empty(ptDemoEtat()['missions']); }

/** Point à $m mètres environ du centre, dans une direction aléatoire. */
function ptDemoAutour(float $lat, float $lng, float $m): array {
    $a = mt_rand(0, 359) * M_PI / 180;
    return [round($lat + $m * cos($a) / 111320, 7), round($lng + $m * sin($a) / (111320 * cos(deg2rad($lat))), 7)];
}

/** Crée les données de démonstration. Renvoie l'état (identifiants, liens). */
function ptDemoCharger(int $userId = 0, ?int $now = null): array {
    if (ptDemoActif()) throw new RuntimeException('Des données de démonstration sont déjà chargées.');
    $now = $now ?? time();
    $db = getDB();
    mt_srand(20261128);
    $E = ['clients' => [], 'missions' => [], 'agents' => [], 'portails' => [], 'cree_le' => date('Y-m-d H:i:s', $now), 'par' => $userId];
    $db->beginTransaction();
    try {
        // Clients
        $insC = $db->prepare("INSERT INTO clients (nom, adresse, email, telephone, contact) VALUES (?,?,?,?,?)");
        foreach ([['Foncière des Platanes (démo)', 'Paris 15e', 'Mme Durand'], ['Groupe Horizon Retail (démo)', 'La Défense', 'M. Benali'],
                  ['LogiNord Transports (démo)', 'Saint-Denis', 'M. Petit']] as [$n, $v, $ct]) {
            $insC->execute([$n, $v, null, null, $ct]); $E['clients'][] = (int)$db->lastInsertId();
        }
        // Sites : [nom, client, lat, lng, adresse, mode ronde, fréquence ronde, nb points, OK fréquence, horaires [[début, durée h]...]]
        $defs = [
            ['Résidence Les Platanes (démo)', 0, 48.8414, 2.2995, 'Rue de Vaugirard, Paris 15e', 'qr', 120, 4, 60, [[7, 12], [19, 12]]],
            ['Centre commercial Horizon (démo)', 1, 48.8925, 2.2380, 'Parvis de La Défense, Puteaux', 'simple', 180, 3, 0, [[9, 12]]],
            ['Entrepôt LogiNord (démo)', 2, 48.9362, 2.3574, 'Avenue du Président Wilson, Saint-Denis', 'qr', 60, 4, 45, [[6, 8], [14, 8], [22, 8]]],
        ];
        $points = ['Portail d\'entrée', 'Hall principal', 'Parking sous-sol', 'Local technique', 'Issue de secours nord', 'Quai de chargement', 'Toit-terrasse'];
        $consignes = "Contrôler la fermeture des accès à chaque ronde.\nRegistre des visiteurs à l'accueil.\nEn cas d'incident : appeler la permanence puis le client.";
        $insM = $db->prepare("INSERT INTO missions (nom, client_id, lieu, actif, pt_adresse, pt_latitude, pt_longitude, pt_rayon_m, pt_responsable_nom, pt_responsable_tel,
            pt_consignes, pt_ronde_mode, pt_ronde_freq_min, pt_ok_freq_min, pt_ok_delai_min, pt_demo, pt_gere, pt_date_debut) VALUES (?,?,?,1,?,?,?,150,'Permanence (démo)','01 23 45 67 89',?,?,?,?,5,1,1,?)");
        $insPo = $db->prepare("INSERT INTO pt_postes (mission_id, type_agent, nb, heure_debut, heure_fin, jours) VALUES (?,?,?,?,?,'1234567')");
        $insP = $db->prepare("INSERT INTO pt_points (mission_id, nom, code, ordre) VALUES (?,?,?,?)");
        $sites = [];
        foreach ($defs as $i => $d) {
            $insM->execute([$d[0], $E['clients'][$d[1]], $d[4], $d[4], $d[2], $d[3], $consignes, $d[5], $d[6], $d[8], date('Y-m-d', $now - 30 * 86400)]);
            $mid = (int)$db->lastInsertId(); $E['missions'][] = $mid;
            // Besoins : un agent par créneau (+ un cynophile de nuit à la résidence)
            // Un besoin par créneau de vacation ; la nuit de la résidence est tenue par un cynophile
            foreach ($d[9] as [$hd, $du]) $insPo->execute([$mid, $i === 2 ? 'ssiap1' : ($i === 0 && $hd >= 19 ? 'cynophile' : 'ads'), 1, sprintf('%02d:00:00', $hd), sprintf('%02d:00:00', ($hd + $du) % 24)]);
            $pts = [];
            for ($k = 0; $k < $d[7]; $k++) { $insP->execute([$mid, $points[($i * 2 + $k) % count($points)], ptGenererCodePoint(), $k + 1]); $pts[] = (int)$db->lastInsertId(); }
            $sites[] = ['id' => $mid, 'nom' => $d[0], 'lat' => $d[2], 'lng' => $d[3], 'mode' => $d[5], 'freq' => $d[6], 'ok' => $d[8], 'pts' => $pts, 'h' => $d[9],
                        'pt_latitude' => $d[2], 'pt_longitude' => $d[3], 'pt_rayon_m' => 150];
        }
        // Agents (fictifs) et affectations
        $noms = [['Karim', 'BELKACEM'], ['Sophie', 'MARCHAND'], ['Moussa', 'DIALLO'], ['Julie', 'ROUSSEAU'], ['Thomas', 'LEROY'], ['Awa', 'KONATÉ']];
        $typesDemo = ['ads', 'cynophile', 'ads', 'ads', 'ssiap1', 'ssiap1'];   // Karim, Sophie, Moussa, Julie, Thomas, Awa
        $insA = $db->prepare("INSERT INTO agents (matricule, nom, prenom, sexe, telephone, actif, statut_inscription, pt_type_agent) VALUES (?,?,?,?,NULL,1,'validee',?)");
        foreach ($noms as $i => [$p, $n]) {
            $insA->execute([sprintf('26%s%02d', in_array($p, ['Sophie', 'Julie', 'Awa'], true) ? 'F' : 'M', 90 + $i), $n . ' (démo)', $p, in_array($p, ['Sophie', 'Julie', 'Awa'], true) ? 'F' : 'M', $typesDemo[$i]]);
            $E['agents'][] = (int)$db->lastInsertId();
        }
        $aff = [0 => [0, 1, 3], 1 => [2, 3], 2 => [4, 5, 0]];   // site => agents
        $insMA = $db->prepare("INSERT INTO mission_agents (mission_id, agent_id) VALUES (?,?)");
        foreach ($aff as $si => $as) foreach ($as as $ai) $insMA->execute([$sites[$si]['id'], $E['agents'][$ai]]);
        // Accès : agents 2 à 6 « équipés » (PIN aléatoire inconnu) ; agent 1 reçoit un lien d'activation à ouvrir sur votre téléphone
        $insAcc = $db->prepare("INSERT INTO pt_acces (agent_id, pin_hash, rgpd_version, rgpd_accepte_le, active_le) VALUES (?,?,?,?,?)");
        foreach (array_slice($E['agents'], 1) as $aid) $insAcc->execute([$aid, password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT), ptRgpdVersion(), date('Y-m-d H:i:s', $now - 20 * 86400), date('Y-m-d H:i:s', $now - 20 * 86400)]);
        $E['activation'] = ptGenererActivation($E['agents'][0], 30);

        // 14 jours d'activité
        $insS = $db->prepare("INSERT INTO pt_services (agent_id, mission_id, prevu_debut, prevu_fin, debut_reel, debut_retenu, debut_lat, debut_lng, debut_precision_m,
                debut_distance_m, debut_hors_zone, fin_reel, fin_retenu, fin_lat, fin_lng, fin_precision_m, fin_distance_m, fin_hors_zone, statut, alertes, source)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'agent')");
        $insPass = $db->prepare("INSERT INTO pt_passages (uuid, point_id, mission_id, agent_id, service_id, scanne_le, lat, lng, precision_m, methode, distance_m, hors_zone)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
        $insOk = $db->prepare("INSERT INTO pt_ok_controles (service_id, agent_id, mission_id, demande_le, echeance, repondu_le, statut, evenement_id) VALUES (?,?,?,?,?,?,?,?)");
        $insEv = $db->prepare("INSERT INTO pt_evenements (uuid, agent_id, mission_id, service_id, type, categorie, gravite, description, lat, lng, precision_m, survenu_le, statut,
                visible_client, commentaire, traite_par, traite_le) VALUES (?,?,?,?,?,?,?,?,?,?,25,?,?,?,?,?,?)");
        $dt = function (int $t) { return date('Y-m-d H:i:s', $t); };
        $mc = ['ronde' => 'Ronde effectuée, RAS. Toutes les issues sont fermées.', 'passation' => 'Passation avec l\'équipe suivante : badge visiteur n°12 non rendu.',
               'visite' => 'Visite du technicien ascenseur de 10h à 11h30, accompagné.', 'livraison' => 'Livraison de 12 palettes réceptionnée quai 2.',
               'observation' => 'Éclairage du parking niveau -1 défaillant (3 néons).', 'consigne' => 'Consigne du client : fermeture anticipée du hall à 20h ce soir.'];
        $inc = [['degradation', 'moyenne', 'Tag sur la porte du local poubelles, photos prises, client prévenu.'], ['alarme', 'faible', 'Déclenchement alarme intrusion zone B : levée de doute, porte mal fermée.'],
                ['intrusion', 'haute', 'Deux individus aperçus sur le parking à 2h10, partis à l\'arrivée de l\'agent. Police informée.'],
                ['panne', 'faible', 'Barrière du parking bloquée en position ouverte, technicien appelé.'], ['malaise', 'haute', 'Malaise d\'un client à l\'accueil, secours appelés, pris en charge à 15h20.'],
                ['colis', 'moyenne', 'Sac abandonné près de l\'entrée, propriétaire retrouvé après 10 min.']];
        $nbJ = 14; $ouverts = 0; $tour = 0; $occupes = [];
        for ($j = $nbJ; $j >= 0; $j--) {
            $jour = strtotime(date('Y-m-d', $now - $j * 86400));
            foreach ($sites as $si => $s) {
                foreach ($s['h'] as $hi => [$hDeb, $dur]) {
                    $pDeb = $jour + $hDeb * 3600; $pFin = $pDeb + $dur * 3600;
                    $enCours = $pDeb <= $now && $pFin > $now;
                    if ($pDeb > $now) continue;                                  // vacations futures : non créées
                    if ($enCours && $ouverts >= 2) continue;                     // deux agents en poste suffisent
                    // Un agent du type demandé par le créneau (l'agent de votre téléphone reste libre pendant les créneaux en cours)
                    $typeSlot = $si === 2 ? 'ssiap1' : ($si === 0 && $hDeb >= 19 ? 'cynophile' : 'ads');
                    $libre = function ($ai) use ($occupes, $enCours, $pDeb) { return !($enCours && $ai === 0) && (!isset($occupes[$ai]) || $occupes[$ai] <= $pDeb - 3600); };
                    $cand = array_values(array_filter($aff[$si], function ($ai) use ($typesDemo, $typeSlot, $libre) { return $typesDemo[$ai] === $typeSlot && $libre($ai); }));
                    if (!$cand) $cand = array_values(array_filter($aff[$si], $libre));
                    if (!$cand) continue;   // personne de libre : créneau non tenu (visible comme « manqué »)
                    $aiChoisi = $cand[($j + $hi + $tour) % count($cand)];
                    $occupes[$aiChoisi] = $enCours ? PHP_INT_MAX : $pFin + 15 * 60;   // un agent ne tient qu'un poste à la fois (1 h de repos)
                    $tour++; $aid = $E['agents'][$aiChoisi];
                    $r = mt_rand(1, 100);
                    $retard = $r <= 10 ? mt_rand(8, 26) * 60 : -mt_rand(1, 12) * 60;
                    $deb = $pDeb + $retard;
                    $horsZ = mt_rand(1, 100) <= 4;
                    [$la, $ln] = ptDemoAutour($s['lat'], $s['lng'], $horsZ ? mt_rand(400, 900) : mt_rand(5, 60));
                    [$dist, $hz] = ptControleZone($s, $la, $ln);
                    $alertes = array_filter([$retard > 5 * 60 ? 'retard' : '', $hz ? 'hors_zone' : '']);
                    $fin = $enCours ? null : $pFin + mt_rand(-4, 12) * 60;
                    [$fla, $fln] = $fin ? ptDemoAutour($s['lat'], $s['lng'], mt_rand(5, 60)) : [null, null];
                    [$fd, $fhz] = $fin ? ptControleZone($s, $fla, $fln) : [null, false];
                    $statut = $enCours ? 'en_cours' : ($alertes ? ($j > 2 ? 'valide' : 'a_verifier') : ($j > 2 ? 'valide' : 'ok'));
                    $insS->execute([$aid, $s['id'], $dt($pDeb), $dt($pFin), $dt($deb), $dt($deb), $la, $ln, mt_rand(6, 30), $dist, $hz ? 1 : 0,
                        $fin ? $dt($fin) : null, $fin ? $dt($fin) : null, $fla, $fln, $fin ? mt_rand(6, 30) : null, $fd, $fhz ? 1 : 0, $statut, implode(',', $alertes)]);
                    $sid = (int)$db->lastInsertId();
                    if ($enCours) $ouverts++;
                    $finEff = $fin ?? $now;
                    // Rondes
                    if ($s['freq'] > 0) {
                        for ($t = $deb + 20 * 60; $t + 10 * 60 < $finEff; $t += $s['freq'] * 60) {
                            foreach ($s['pts'] as $k => $pid) {
                                if (mt_rand(1, 100) <= 6) continue;              // point oublié
                                $hzP = mt_rand(1, 100) <= 3;
                                [$pla, $pln] = ptDemoAutour($s['lat'], $s['lng'], $hzP ? mt_rand(300, 600) : mt_rand(5, 80));
                                [$pd, $phz] = ptControleZone($s, $pla, $pln);
                                $insPass->execute([ptUuidV4(), $pid, $s['id'], $aid, $sid, $dt($t + $k * mt_rand(120, 300)), $pla, $pln, mt_rand(5, 25), $s['mode'] === 'simple' ? 'simple' : 'qr', $pd, $phz ? 1 : 0]);
                            }
                        }
                    }
                    // « Êtes-vous OK ? »
                    if ($s['ok'] > 0) {
                        for ($t = $deb + $s['ok'] * 60; $t + 5 * 60 < $finEff; $t += $s['ok'] * 60) {
                            $x = mt_rand(1, 100);
                            if ($x <= 96) { $insOk->execute([$sid, $aid, $s['id'], $dt($t), $dt($t + 300), $dt($t + mt_rand(15, 200)), 'ok', null]); continue; }
                            // Réponse tardive : alerte « sans réponse » puis l'agent rassure
                            $insEv->execute([ptUuidV4(), $aid, $s['id'], $sid, 'sos', 'sans_reponse', 'critique', 'Absence de réponse au contrôle « Êtes-vous OK ? » demandé à ' . date('H\hi', $t) . '.',
                                $la, $ln, $dt($t + 300), 'clos', 0, 'Agent joint par téléphone : batterie faible, tout va bien. L\'agent a répondu « Je vais bien » à ' . date('H\hi', $t + 540) . '.', $userId ?: null, $dt($t + 600)]);
                            $insOk->execute([$sid, $aid, $s['id'], $dt($t), $dt($t + 300), $dt($t + 540), 'ok_tardif', (int)$db->lastInsertId()]);
                        }
                    }
                    // Main courante et incidents
                    if (mt_rand(1, 100) <= 55) {
                        $cat = array_rand($mc); $t = $deb + mt_rand(1, max(1, (int)(($finEff - $deb) / 60) - 1)) * 60;
                        [$ela, $eln] = ptDemoAutour($s['lat'], $s['lng'], mt_rand(5, 60));
                        $insEv->execute([ptUuidV4(), $aid, $s['id'], $sid, 'main_courante', $cat, 'info', $mc[$cat], $ela, $eln, $dt($t), 'clos', 1, null, null, null]);
                    }
                    if (!$enCours && mt_rand(1, 100) <= 14) {
                        [$cat, $grav, $txt] = $inc[mt_rand(0, count($inc) - 1)];
                        $t = $deb + mt_rand(30, max(31, (int)(($finEff - $deb) / 60) - 30)) * 60;
                        $clos = $j > 1 || mt_rand(1, 100) <= 50;
                        [$ela, $eln] = ptDemoAutour($s['lat'], $s['lng'], mt_rand(5, 80));
                        $insEv->execute([ptUuidV4(), $aid, $s['id'], $sid, 'incident', $cat, $grav, $txt, $ela, $eln, $dt($t), $clos ? 'clos' : 'ouvert', 1,
                            $clos ? 'Pris en charge, client informé.' : null, $clos ? ($userId ?: null) : null, $clos ? $dt($t + mt_rand(4, 45) * 60) : null]);
                    }
                }
            }
        }
        // Portail client de démonstration (site 1)
        $tok = bin2hex(random_bytes(32));
        $db->prepare("INSERT INTO pt_portails (token, libelle, client_id, missions, voir_heures, voir_evenements, voir_photos, created_by) VALUES (?,?,?,?,1,1,0,?)")
           ->execute([$tok, 'Résidence Les Platanes (démo)', $E['clients'][0], (string)$sites[0]['id'], $userId ?: null]);
        $E['portails'][] = (int)$db->lastInsertId();
        $E['portail_token'] = $tok;
        setParam('pointage_demo', json_encode($E));
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return $E;
}

/** Supprime toutes les données de démonstration (et uniquement elles). Renvoie le nombre de lignes supprimées. */
function ptDemoSupprimer(): int {
    $E = ptDemoEtat();
    if (!$E) return 0;
    $db = getDB();
    $in = function (array $ids) { $ids = array_values(array_filter(array_map('intval', $ids))); return $ids ? implode(',', $ids) : '0'; };
    $m = $in($E['missions'] ?? []); $a = $in($E['agents'] ?? []); $c = $in($E['clients'] ?? []); $p = $in($E['portails'] ?? []);
    $n = 0;
    $db->beginTransaction();
    try {
        // Photos éventuelles (passages et événements) des agents de démo
        foreach ($db->query("SELECT photo FROM pt_passages WHERE agent_id IN ($a) AND photo IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $f) @unlink(ptUploadsDir() . '/' . $f);
        foreach ($db->query("SELECT photos FROM pt_evenements WHERE agent_id IN ($a) AND photos IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $j)
            foreach ((array)json_decode((string)$j, true) as $f) @unlink(ptUploadsDir() . '/' . $f);
        foreach ([
            "DELETE FROM pt_ok_controles WHERE agent_id IN ($a) OR mission_id IN ($m)",
            "DELETE FROM pt_passages WHERE agent_id IN ($a) OR mission_id IN ($m)",
            "DELETE FROM pt_evenements WHERE agent_id IN ($a) OR mission_id IN ($m)",
            "DELETE FROM pt_corrections WHERE service_id IN (SELECT id FROM pt_services WHERE agent_id IN ($a) OR mission_id IN ($m))",
            "DELETE FROM pt_services WHERE agent_id IN ($a) OR mission_id IN ($m)",
            "DELETE FROM pt_rgpd_log WHERE agent_id IN ($a)",
            "DELETE FROM pt_push WHERE agent_id IN ($a)",
            "DELETE FROM pt_points WHERE mission_id IN ($m)",
            "DELETE FROM pt_postes WHERE mission_id IN ($m)",
            "DELETE FROM pt_tentatives WHERE agent_id IN ($a) OR mission_id IN ($m)",
            "DELETE FROM pt_couverture_jours WHERE mission_id IN ($m)",
            "DELETE FROM mission_agents WHERE agent_id IN ($a) OR mission_id IN ($m)",
            "DELETE FROM pt_appareils WHERE agent_id IN ($a)",
            "DELETE FROM pt_acces WHERE agent_id IN ($a)",
            "DELETE FROM pt_signatures WHERE portail_id IN ($p)",
            "DELETE FROM pt_portails WHERE id IN ($p)",
            "DELETE FROM agents WHERE id IN ($a)",
            "DELETE FROM missions WHERE id IN ($m) AND pt_demo = 1",
            "DELETE FROM clients WHERE id IN ($c)",
        ] as $sql) $n += $db->exec($sql);
        setParam('pointage_demo', '');
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return $n;
}
