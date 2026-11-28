<?php
/**
 * Tâches planifiées (toutes les 5 min) : rappels agents, alerte « poste non pris »,
 * fin de service oubliée, rapport hebdo client, purge RGPD.
 * Déclenchées par cron.php (tâche planifiée LWS / cron-job.org) et, en secours,
 * par les visites du site (au plus une fois toutes les 5 min).
 * Chaque envoi est protégé par ptUneFois() : jamais deux fois le même rappel.
 */

function ptExecuterTaches(?int $now = null): array {
    $now = $now ?? time();
    $db = getDB();
    $log = [];
    if (!(int)$db->query("SELECT GET_LOCK('ovpt_taches', 0)")->fetchColumn()) return ['déjà en cours'];
    try {
        setParam('pointage_taches_ts', (string)$now);
        $avant = max(0, (int)getParam('pointage_rappel_avant_min', '15'));
        $nonPris = max(5, (int)getParam('pointage_alerte_non_pris_min', '15'));

        // 1. Couverture des besoins (indépendant du planning) : avant chaque créneau prévu, rappel aux agents
        //    affectés pas encore en service ; après le délai « poste non pris », alerte si moins d'agents présents que prévu.
        $sitesM = $db->query("SELECT m.* FROM missions m WHERE m.actif = 1 AND m.pt_gere = 1 AND m.pt_demo = 0
            AND EXISTS (SELECT 1 FROM pt_postes p WHERE p.mission_id = m.id)")->fetchAll();
        $presents = $db->prepare("SELECT COUNT(*) FROM pt_services WHERE mission_id = ? AND statut <> 'annule' AND debut_reel <= ? AND (fin_retenu IS NULL OR fin_retenu > ?)");
        foreach ($sitesM as $m) {
            if (!ptSiteEnMission($m, $now)) continue;
            $postes = ptPostes((int)$m['id']);
            $creneaux = array_merge(ptCreneauxJour((int)$m['id'], date('Y-m-d', $now - 86400), $postes), ptCreneauxJour((int)$m['id'], date('Y-m-d', $now), $postes),
                                    ptCreneauxJour((int)$m['id'], date('Y-m-d', $now + 86400), $postes));
            $attendus = 0;
            foreach ($creneaux as $c) if ($now >= $c['debut'] && $now < $c['fin']) $attendus += $c['nb'];
            foreach ($creneaux as $c) {
                $h = date('H\hi', $c['debut']);
                $cle = (int)$m['id'] . '_' . $c['debut'] . '_' . $c['type'];
                if ($now >= $c['debut'] - $avant * 60 && $now < $c['debut'] && ($c['fin'] - $c['debut']) < 86400 && ptUneFois('rappel_poste_' . $cle)) {
                    $st = $db->prepare("SELECT ma.agent_id FROM mission_agents ma JOIN agents a ON a.id = ma.agent_id AND a.actif = 1
                        WHERE ma.mission_id = ? AND COALESCE(a.pt_type_agent, 'ads') = ?
                        AND NOT EXISTS (SELECT 1 FROM pt_services s WHERE s.agent_id = a.id AND s.fin_retenu IS NULL)");
                    $st->execute([$m['id'], $c['type']]);
                    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $aid) {
                        ptNotifierAgent((int)$aid, 'Poste à ' . $h . ' — ' . $m['nom'], 'Si vous êtes de service, pensez à pointer votre prise de poste.');
                    }
                    $log[] = "rappel poste {$m['nom']} ($h)";
                }
                if ($now >= $c['debut'] + $nonPris * 60 && $now < $c['fin'] && $attendus > 0) {
                    $presents->execute([$m['id'], date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now)]);
                    $n = (int)$presents->fetchColumn();
                    if ($n < $attendus && ptUneFois('noncouvert_' . (int)$m['id'] . '_' . $c['debut'] . '_' . $n)) {
                        ptNotifierResponsables('Poste non couvert : ' . $m['nom'],
                            $n . ' agent(s) présent(s) sur ' . $attendus . ' prévu(s) — créneau de ' . $h . ' (' . ptTypeLibelle($c['type']) . ').',
                            'admin/couverture.php?site=' . (int)$m['id'], true, true);
                        $log[] = "poste non couvert {$m['nom']} ($n/$attendus, $h)";
                    }
                }
            }
        }

        // 1 bis. Travailleur isolé : demandes « Êtes-vous OK ? » et alertes sans réponse
        $nOk = ptOkPlanifier($now);
        $nAl = ptOkEscalader($now);
        if ($nOk) $log[] = "$nOk contrôle(s) « Êtes-vous OK ? » envoyé(s)";
        if ($nAl) $log[] = "$nAl alerte(s) sans réponse";

        // 2. Services en cours : fin oubliée
        $ouverts = $db->query("SELECT s.id, s.agent_id, s.prevu_fin, s.debut_reel, a.prenom, a.nom, m.nom AS site_nom
            FROM pt_services s JOIN agents a ON a.id = s.agent_id JOIN missions m ON m.id = s.mission_id
            WHERE s.fin_retenu IS NULL AND s.statut <> 'annule' AND m.pt_demo = 0")->fetchAll();
        foreach ($ouverts as $s) {
            if ($s['prevu_fin']) {
                $f = strtotime($s['prevu_fin']);
                if ($now >= $f + 15 * 60 && ptUneFois('finoubli_' . $s['id'])) {
                    ptNotifierAgent((int)$s['agent_id'], 'Pensez à pointer votre fin de service', 'Votre vacation ' . $s['site_nom'] . ' devait finir à ' . date('H\hi', $f) . '.');
                    $log[] = "fin oubliée (agent) {$s['prenom']} {$s['nom']}";
                }
                if ($now >= $f + 60 * 60 && ptUneFois('finresp_' . $s['id'])) {
                    ptNotifierResponsables('Fin de service non pointée', $s['prenom'] . ' ' . $s['nom'] . ' (' . $s['site_nom'] . ') est toujours « en service » 1 h après la fin prévue.', 'admin/pointages.php?statut=en_cours');
                    $log[] = "fin oubliée (resp) {$s['prenom']} {$s['nom']}";
                }
            } elseif ($now >= strtotime($s['debut_reel']) + 12 * 3600 && ptUneFois('long_' . $s['id'])) {
                ptNotifierAgent((int)$s['agent_id'], 'Service en cours depuis 12 h', 'Avez-vous oublié de pointer votre fin de service ?');
                ptNotifierResponsables('Service ouvert depuis 12 h', $s['prenom'] . ' ' . $s['nom'] . ' (' . $s['site_nom'] . ') n\'a pas pointé sa fin.', 'admin/pointages.php?statut=en_cours');
                $log[] = "service long {$s['prenom']} {$s['nom']}";
            }
        }

        // 2 bis. Rondes en retard : sur les sites avec une fréquence de ronde, chaque agent en
        // service doit terminer une ronde complète toutes les N minutes (+ marge).
        $marge = max(0, (int)getParam('pointage_ronde_marge_min', '15'));
        $rs = $db->query("SELECT s.id, s.agent_id, s.mission_id, s.debut_reel, a.prenom, a.nom, m.nom AS site_nom, m.pt_ronde_freq_min AS freq
            FROM pt_services s JOIN agents a ON a.id = s.agent_id JOIN missions m ON m.id = s.mission_id
            WHERE s.fin_retenu IS NULL AND s.statut <> 'annule' AND m.pt_demo = 0 AND m.pt_ronde_freq_min > 0 AND m.pt_ronde_mode <> 'aucune'
              AND EXISTS (SELECT 1 FROM pt_points p WHERE p.mission_id = m.id AND p.actif = 1)")->fetchAll();
        foreach ($rs as $s) {
            $freq = (int)$s['freq'] * 60;
            $etat = ptEtatRonde((int)$s['mission_id'], (int)$s['agent_id'], $now);
            $ref = strtotime($s['debut_reel']);
            if ($etat['derniere_complete'] && strtotime($etat['derniere_complete']) > $ref) $ref = strtotime($etat['derniere_complete']);
            $retard = $now - ($ref + $freq + $marge * 60);
            if ($retard < 0) continue;
            $cycle = intdiv($now - $ref, $freq);
            if (ptUneFois('ronde_agent_' . $s['id'] . '_' . $ref . '_' . $cycle)) {
                ptNotifierAgent((int)$s['agent_id'], 'Ronde à faire', 'Il est temps de faire votre ronde sur ' . $s['site_nom']
                    . ($etat['restants'] ? ' (points restants : ' . implode(', ', array_slice($etat['restants'], 0, 3)) . ')' : '') . '.', 'ronde.php');
                $log[] = "ronde en retard (agent) {$s['prenom']} {$s['nom']}";
            }
            if ($retard >= 15 * 60 && ptUneFois('ronde_resp_' . $s['id'] . '_' . $ref)) {
                ptNotifierResponsables('Ronde non effectuée : ' . $s['site_nom'],
                    $s['prenom'] . ' ' . $s['nom'] . ' n\'a pas terminé de ronde depuis ' . date('H\hi', $ref)
                    . ' (fréquence : toutes les ' . (int)$s['freq'] . ' min).', 'admin/rondes.php?site=' . (int)$s['mission_id']);
                $log[] = "ronde en retard (resp) {$s['site_nom']}";
            }
        }

        // 3. Rapport hebdomadaire aux clients (lundi à partir de 7 h)
        if (date('N', $now) === '1' && (int)date('G', $now) >= 7) {
            $sem = date('o-W', $now);
            $du = date('Y-m-d', strtotime('monday last week', $now));
            $au = date('Y-m-d', strtotime('sunday last week', $now));
            $portails = $db->query("SELECT * FROM pt_portails WHERE envoi_hebdo = 1 AND revoque = 0 AND email IS NOT NULL AND email <> ''
                AND (expire_le IS NULL OR expire_le >= CURDATE())")->fetchAll();
            foreach ($portails as $p) {
                if (!ptUneFois('hebdo_' . $p['id'] . '_' . $sem)) continue;
                $lien = ptUrl('client/index.php?t=' . $p['token'] . '&v=rapport&du=' . $du . '&au=' . $au);
                $texte = "Bonjour,\n\nVeuillez trouver ci-joint le rapport de prestation du " . date('d/m', strtotime($du)) . ' au ' . date('d/m/Y', strtotime($au))
                    . ".\n\nVous pouvez aussi le consulter et le signer en ligne :\n$lien\n\nCordialement,\n" . ptMarque();
                try {
                    require_once __DIR__ . '/pdf.php';
                    $p['mission_ids'] = array_values(array_filter(array_map('intval', explode(',', $p['missions'])))) ?: [0];
                    $p['client_nom'] = null;
                    ptMailPj($p['email'], 'Rapport de la semaine — ' . ptMarque(), $texte, 'rapport_' . $du . '_' . $au . '.pdf', ptRapportClientPdf($p, $du, $au));
                } catch (Throwable $e) {
                    error_log('OV Pointage — PDF hebdo : ' . $e->getMessage());
                    ptMail($p['email'], 'Rapport de la semaine — ' . ptMarque(), $texte);
                }
                $log[] = "rapport hebdo envoyé à {$p['email']}";
            }
        }

        // 4. Purge RGPD quotidienne : positions et photos de plus d'un an
        if (ptUneFois('purge_' . date('Ymd', $now))) {
            $limite = date('Y-m-d H:i:s', $now - 365 * 86400);
            $db->prepare("UPDATE pt_services SET debut_lat = NULL, debut_lng = NULL, fin_lat = NULL, fin_lng = NULL, debut_photo = NULL, fin_photo = NULL
                WHERE debut_reel < ? AND (debut_lat IS NOT NULL OR fin_lat IS NOT NULL OR debut_photo IS NOT NULL OR fin_photo IS NOT NULL)")->execute([$limite]);
            $db->prepare("UPDATE pt_evenements SET lat = NULL, lng = NULL, photos = NULL WHERE survenu_le < ? AND (lat IS NOT NULL OR photos IS NOT NULL)")->execute([$limite]);
            $base = ptUploadsDir();
            foreach (glob($base . '/[0-9][0-9][0-9][0-9]/[0-9][0-9]', GLOB_ONLYDIR) ?: [] as $dir) {
                $ym = substr($dir, -7);   // AAAA/MM
                if (strtotime(str_replace('/', '-', $ym) . '-01 +13 months') < $now) {
                    array_map('unlink', glob($dir . '/*') ?: []);
                    @rmdir($dir);
                }
            }
            $db->exec("DELETE FROM pt_notifs WHERE created_at < DATE_SUB(NOW(), INTERVAL 45 DAY)");
            $log[] = 'purge RGPD';
        }
    } finally {
        $db->query("SELECT RELEASE_LOCK('ovpt_taches')");
    }
    return $log;
}

/** Secours sans cron : au plus une exécution toutes les 5 min, après l'envoi de la page. */
function ptTachesSiBesoin(): void {
    if (PHP_SAPI === 'cli') return;
    register_shutdown_function(function () {
        try {
            if (time() - (int)getParam('pointage_taches_ts', '0') < 300) return;
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            ignore_user_abort(true);
            ptExecuterTaches();
        } catch (Throwable $e) {
            error_log('OV Pointage — tâches : ' . $e->getMessage());
        }
    });
}
