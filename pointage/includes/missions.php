<?php
/**
 * Missions (sites) indépendantes du planning :
 * - période de mission (missions.pt_date_debut / pt_date_fin) : les agents affectés peuvent pointer pendant cette période ;
 * - besoins (pt_postes) : « 2 ADS 24 h/24 », « 1 cynophile de nuit »… servent de prévu (ponctualité, couverture) ;
 * - type d'agent (agents.pt_type_agent) ;
 * - tentatives de pointage refusées (pt_tentatives), signalées aux responsables ;
 * - identité affichée au client : initiales · matricule · type (jamais le nom complet).
 */

/** Types d'agent proposés. */
function ptTypesAgent(): array {
    return ['ads' => 'ADS', 'ssiap1' => 'SSIAP 1', 'ssiap2' => 'SSIAP 2', 'ssiap3' => 'SSIAP 3', 'cynophile' => 'Cynophile',
            'rondier' => 'Rondier', 'chef_poste' => 'Chef de poste', 'video' => 'Opérateur vidéo', 'accueil' => 'Agent d\'accueil'];
}
function ptTypeLibelle(?string $t): string { return ptTypesAgent()[$t ?: 'ads'] ?? 'ADS'; }

/** Jours ISO (1 = lundi … 7 = dimanche). */
function ptJoursCourts(): array { return ['1' => 'lun', '2' => 'mar', '3' => 'mer', '4' => 'jeu', '5' => 'ven', '6' => 'sam', '7' => 'dim']; }

function ptJoursTexte(string $jours): string {
    if ($jours === '1234567') return 'tous les jours';
    if ($jours === '12345') return 'du lundi au vendredi';
    if ($jours === '67') return 'le week-end';
    $l = ptJoursCourts();
    return implode(', ', array_map(function ($j) use ($l) { return $l[$j] ?? $j; }, str_split($jours)));
}

/** Besoins (postes) d'un site. */
function ptPostes(int $missionId): array {
    $st = getDB()->prepare("SELECT * FROM pt_postes WHERE mission_id = ? ORDER BY heure_debut, type_agent, id");
    $st->execute([$missionId]);
    return $st->fetchAll();
}

/** Durée d'un poste en minutes (heure de fin ≤ début : passe minuit ; égales : 24 h). */
function ptPosteMinutes(array $p): int {
    $d = strtotime('1970-01-01 ' . $p['heure_debut']); $f = strtotime('1970-01-01 ' . $p['heure_fin']);
    if ($f <= $d) $f += 86400;
    return (int)(($f - $d) / 60);
}

function ptPosteTexte(array $p): string {
    $h = ptPosteMinutes($p) === 1440 ? '24 h/24' : str_replace(':', 'h', substr($p['heure_debut'], 0, 5) . ' → ' . substr($p['heure_fin'], 0, 5));
    return (int)$p['nb'] . ' × ' . ptTypeLibelle($p['type_agent']) . ' · ' . $h . ' · ' . ptJoursTexte((string)$p['jours']);
}

/** Résumé des besoins : agents par type, heures par semaine. */
function ptPostesResume(int $missionId): array {
    $types = []; $min = 0; $lignes = [];
    foreach (ptPostes($missionId) as $p) {
        $t = ptTypeLibelle($p['type_agent']);
        $types[$t] = max($types[$t] ?? 0, (int)$p['nb']);
        $min += (int)$p['nb'] * ptPosteMinutes($p) * strlen((string)$p['jours']);
        $lignes[] = ptPosteTexte($p);
    }
    return ['types' => $types, 'heures_semaine' => (int)round($min / 60), 'lignes' => $lignes, 'nb_postes' => count($lignes)];
}

/** Le site est-il en mission à cette date (actif et dans la période) ? */
function ptSiteEnMission(array $site, ?int $ts = null): bool {
    return ptEtatMission($site, $ts) === 'en_cours';
}

function ptPeriodeTexte(array $site): string {
    $d = !empty($site['pt_date_debut']) ? date('d/m/Y', strtotime($site['pt_date_debut'])) : '';
    $f = !empty($site['pt_date_fin']) ? date('d/m/Y', strtotime($site['pt_date_fin'])) : '';
    if ($d && $f) return "du $d au $f";
    if ($d) return "à partir du $d";
    if ($f) return "jusqu'au $f";
    return 'sans date de fin';
}

/** État de la mission : en_cours, a_venir, terminee, inactive. */
function ptEtatMission(array $site, ?int $ts = null): string {
    $j = date('Y-m-d', $ts ?? time());
    if (isset($site['actif']) && !(int)$site['actif']) return 'inactive';
    if (!empty($site['pt_date_debut']) && $j < $site['pt_date_debut']) return 'a_venir';
    if (!empty($site['pt_date_fin']) && $j > $site['pt_date_fin']) return 'terminee';
    return 'en_cours';
}
function ptEtatMissionBadge(string $e): array {
    return ['en_cours' => ['En mission', 'ok'], 'a_venir' => ['À venir', 'wait'], 'terminee' => ['Terminée', 'off'], 'inactive' => ['Inactif', 'off']][$e];
}

/** Sites de l'agent où il peut pointer maintenant / ses missions à venir. */
function ptSitesAgentDispo(int $agentId, ?int $ts = null): array {
    return array_values(array_filter(ptSitesAgent($agentId), function ($s) use ($ts) { return ptSiteEnMission($s, $ts); }));
}
function ptSitesAgentAVenir(int $agentId, ?int $ts = null): array {
    return array_values(array_filter(ptSitesAgent($agentId), function ($s) use ($ts) { return ptEtatMission($s, $ts) === 'a_venir'; }));
}

/**
 * Créneaux prévus d'un site sur une journée (postes commençant ce jour-là) :
 * [['debut' => ts, 'fin' => ts, 'type' => code, 'nb' => n], …].
 */
function ptCreneauxJour(int $missionId, string $jour, ?array $postes = null): array {
    $postes = $postes ?? ptPostes($missionId);
    $n = date('N', strtotime($jour)); $r = [];
    foreach ($postes as $p) {
        if (strpos((string)$p['jours'], $n) === false) continue;
        $d = strtotime($jour . ' ' . $p['heure_debut']);
        $r[] = ['debut' => $d, 'fin' => $d + ptPosteMinutes($p) * 60, 'type' => $p['type_agent'], 'nb' => (int)$p['nb']];
    }
    return $r;
}

/** Créneau prévu correspondant à une prise de service (le plus proche, commencé depuis moins de 2 h ou dans moins de 3 h). */
function ptPostePourPrise(int $missionId, int $ts, ?string $type = null): ?array {
    $postes = ptPostes($missionId);
    if (!$postes) return null;
    $best = null;
    foreach ([date('Y-m-d', $ts - 86400), date('Y-m-d', $ts), date('Y-m-d', $ts + 86400)] as $j) {
        foreach (ptCreneauxJour($missionId, $j, $postes) as $c) {
            if (($c['fin'] - $c['debut']) >= 86400) continue;                 // 24 h/24 : pas d'heure de prise attendue
            if ($c['debut'] > $ts + 3 * 3600 || $c['debut'] < $ts - 2 * 3600) continue;
            $score = abs($c['debut'] - $ts) + ($type && $c['type'] !== $type ? 86400 : 0);
            if (!$best || $score < $best[0]) $best = [$score, $c];
        }
    }
    return $best ? ['debut_dt' => date('Y-m-d H:i:s', $best[1]['debut']), 'fin_dt' => date('Y-m-d H:i:s', $best[1]['fin'])] : null;
}

/** Matricule lisible : 26M25 → 26-M-25. */
function ptMatriculeAffiche(?string $m): string {
    $m = strtoupper(trim((string)$m));
    return preg_match('/^(\d{2})([A-Z])(\d+)$/', $m, $x) ? "$x[1]-$x[2]-$x[3]" : $m;
}

/** Identité vue par le client : « K.B. · 26-M-25 · Cynophile » (jamais le nom complet). */
function ptNomClient(string $prenom, string $nom, ?string $matricule = null, ?string $type = null): string {
    $i = function ($s) { $s = trim(preg_replace('/\(.*?\)/u', '', $s)); return $s === '' ? '' : mb_strtoupper(mb_substr($s, 0, 1)) . '.'; };
    return implode(' · ', array_filter([$i($prenom) . $i($nom), ptMatriculeAffiche($matricule), ptTypeLibelle($type)]));
}

/**
 * Pointage refusé (hors mission / non affecté) : noté pour les responsables et notifié (une fois par agent, site et heure).
 */
function ptTentativeHorsMission(array $agent, int $missionId, string $motif, ?float $lat = null, ?float $lng = null, ?int $now = null): void {
    $now = $now ?? time();
    $db = getDB();
    $db->prepare("INSERT INTO pt_tentatives (agent_id, mission_id, motif, lat, lng, created_at) VALUES (?,?,?,?,?,?)")
       ->execute([(int)$agent['id'], $missionId ?: null, mb_substr($motif, 0, 255), $lat, $lng, date('Y-m-d H:i:s', $now)]);
    if (!ptUneFois('tentative_' . (int)$agent['id'] . '_' . $missionId . '_' . date('YmdH', $now))) return;
    $site = $missionId ? ptSite($missionId) : null;
    try {
        ptNotifierResponsables('Pointage refusé : ' . trim($agent['prenom'] . ' ' . $agent['nom']),
            trim($agent['prenom'] . ' ' . $agent['nom']) . ' a essayé de pointer' . ($site ? ' sur « ' . $site['nom'] . ' »' : '') . ' à ' . date('H\hi', $now) . ' : ' . $motif,
            'admin/index.php');
    } catch (Throwable $e) { error_log('OV Pointage — notif tentative : ' . $e->getMessage()); }
}
