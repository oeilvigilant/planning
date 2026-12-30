<?php
/**
 * Suivi des agents sur un mois : présence, missions, contrat et décalage avec le planning.
 * Utilisé par modules/agents/suivi.php.
 */

const SUIVI_JOURS_FIN_PROCHE = 7;    // contrat signalé « se termine bientôt »
const SUIVI_TOLERANCE_HEURES = 0.5;  // écart d'heures ignoré (arrondis)

/**
 * Une entrée par agent ayant un créneau ou un contrat dans le mois.
 *
 * Heures comparées : contrat « sur la période » → toute la durée du contrat, même à cheval
 * sur deux mois ; contrat « par mois » → le mois affiché, au prorata des jours couverts.
 * Les heures planifiées comptent toutes les missions : un contrat n'est pas lié à une mission.
 */
function suiviAgents(PDO $db, int $mois, int $annee, ?DateTimeImmutable $maintenant = null): array {
    $maintenant = $maintenant ?: new DateTimeImmutable();
    $auj       = $maintenant->format('Y-m-d');
    $moisDebut = sprintf('%04d-%02d-01', $annee, $mois);
    $moisFin   = date('Y-m-t', strtotime($moisDebut));

    $contrats = suiviContratsDuMois($db, $moisDebut, $moisFin);

    // Créneaux à charger : le mois, toute la durée des contrats concernés, et autour d'aujourd'hui
    $du = min($moisDebut, $maintenant->modify('-1 day')->format('Y-m-d'));
    $au = max($moisFin, $maintenant->modify('+31 days')->format('Y-m-d'));
    foreach ($contrats as $liste) {
        foreach ($liste as $c) {
            if (!$c['fenetre']) continue;
            $du = min($du, $c['fenetre'][0]);
            $au = max($au, $c['fenetre'][1]);
        }
    }
    $st = $db->prepare("
        SELECT pl.agent_id, pl.date_travail, pl.heure_debut, pl.heure_fin, pv.mission_id, m.nom AS mission,
               (pl.min_normal + pl.min_nuit + pl.min_dimanche + pl.min_nuit_dimanche
                + pl.min_ferie_normal + pl.min_ferie_nuit) AS minutes
        FROM planning_lignes pl
        JOIN planning_versions pv ON pv.id = pl.version_id AND pv.is_current = 1
        LEFT JOIN missions m ON m.id = pv.mission_id
        WHERE pl.date_travail BETWEEN ? AND ?
        ORDER BY pl.date_travail, pl.heure_debut
    ");
    $st->execute([$du, $au]);
    $creneaux = [];
    foreach ($st->fetchAll() as $l) $creneaux[(int)$l['agent_id']][] = $l;

    $affectations = [];
    foreach ($db->query("SELECT agent_id, mission_id FROM mission_agents")->fetchAll() as $r) {
        $affectations[(int)$r['agent_id']][] = (int)$r['mission_id'];
    }

    $suivi  = [];
    $agents = $db->query("SELECT id, nom, prenom, matricule, poste, photo, telephone, actif FROM agents ORDER BY nom, prenom")->fetchAll();
    foreach ($agents as $a) {
        $id     = (int)$a['id'];
        $lignes = $creneaux[$id] ?? [];
        $duMois = array_filter($lignes, function ($l) use ($moisDebut, $moisFin) {
            return $l['date_travail'] >= $moisDebut && $l['date_travail'] <= $moisFin;
        });
        $liste = $contrats[$id] ?? [];
        $presence = suiviPresence($lignes, $maintenant);
        // Nuit du dernier jour du mois : encore en poste le 1er, sans créneau dans le nouveau mois
        $finDeNuit = $presence['en_poste'] && substr($auj, 0, 7) === substr($moisDebut, 0, 7);
        // Un agent désactivé ne reste visible que s'il est encore au planning
        if (!$duMois && !$finDeNuit && (!$liste || !$a['actif'])) continue;

        $missions = [];
        $minutesMois = 0;
        foreach ($duMois as $l) {
            $mid = (int)$l['mission_id'];
            if (!isset($missions[$mid])) $missions[$mid] = ['nom' => $l['mission'] ?? '—', 'heures' => 0];
            $missions[$mid]['heures'] += $l['minutes'] / 60;
            $minutesMois += $l['minutes'];
        }

        $suivi[$id] = [
            'agent'       => $a,
            'missions'    => $missions,
            'mission_ids' => array_values(array_unique(array_merge(array_keys($missions), $affectations[$id] ?? []))),
            'heures_mois' => round($minutesMois / 60, 2),
            'presence'    => $presence,
            'contrats'    => $liste,
            'etats'       => $liste || $duMois ? suiviEtatsContrat($liste, $auj) : [],
            'decalage'    => suiviDecalage($liste, $lignes, $duMois),
        ];
    }
    return $suivi;
}

/** Contrats qui touchent le mois, par agent. Les contrats archivés ne servent qu'à défaut de contrat actif. */
function suiviContratsDuMois(PDO $db, string $moisDebut, string $moisFin): array {
    $st = $db->prepare("
        SELECT c.id, c.agent_id, c.type_contrat, c.date_debut, c.date_fin, c.total_heures_contrat, c.heures_unite, c.statut,
               (COALESCE(c.signature, '') <> '' OR EXISTS (SELECT 1 FROM signature_tokens s
                   WHERE s.contrat_id = c.id AND s.signed_at IS NOT NULL)) AS signe,
               EXISTS (SELECT 1 FROM signature_tokens s
                   WHERE s.contrat_id = c.id AND s.signed_at IS NULL) AS envoye
        FROM contrats c
        WHERE (c.date_debut IS NULL OR c.date_debut <= ?) AND (c.date_fin IS NULL OR c.date_fin >= ?)
        ORDER BY c.date_debut, c.id
    ");
    $st->execute([$moisFin, $moisDebut]);

    $parAgent = [];
    foreach ($st->fetchAll() as $c) {
        $c['signe']   = (bool)$c['signe'];
        $c['envoye']  = (bool)$c['envoye'];
        $c['heures']  = null;   // heures à comparer au planning
        $c['fenetre'] = null;   // jours sur lesquels les comparer
        $total = (float)$c['total_heures_contrat'];
        if ($total > 0 && $c['date_debut']) {
            if ($c['heures_unite'] === 'mois') {
                $borne = ['date_fin' => $c['date_fin'] ?: $moisFin] + $c;
                $c['heures']  = calculerHeuresContratMois($borne, (int)substr($moisDebut, 5, 2), (int)substr($moisDebut, 0, 4))['mois_prorata'];
                $c['fenetre'] = [max($c['date_debut'], $moisDebut), min($borne['date_fin'], $moisFin)];
            } elseif ($c['date_fin']) {
                $c['heures']  = $total;
                $c['fenetre'] = [$c['date_debut'], $c['date_fin']];
            }
        }
        $parAgent[(int)$c['agent_id']][] = $c;
    }

    foreach ($parAgent as $id => $liste) {
        $actifs = array_filter($liste, function ($c) { return $c['statut'] === 'actif'; });
        $retenus = $actifs ?: $liste;
        // Un contrat sans date de début ne couvre rien : on ne le montre que s'il est seul
        $dates = array_filter($retenus, function ($c) { return (bool)$c['date_debut']; });
        $parAgent[$id] = array_values($dates ?: $retenus);
    }
    return $parAgent;
}

/** Où en est l'agent : en poste, attendu aujourd'hui, prochain créneau. */
function suiviPresence(array $lignes, DateTimeImmutable $maintenant): array {
    $auj = $maintenant->format('Y-m-d');
    $p = ['en_poste' => null, 'aujourdhui' => null, 'prochain' => null];
    foreach ($lignes as $l) {
        $debut = new DateTimeImmutable($l['date_travail'] . ' ' . $l['heure_debut']);
        $fin   = new DateTimeImmutable($l['date_travail'] . ' ' . $l['heure_fin']);
        if ($fin <= $debut) $fin = $fin->modify('+1 day');
        if (!$p['en_poste'] && $debut <= $maintenant && $maintenant < $fin) $p['en_poste'] = $l;
        if (!$p['aujourdhui'] && $l['date_travail'] === $auj)               $p['aujourdhui'] = $l;
        if (!$p['prochain'] && $debut > $maintenant)                        $p['prochain'] = $l;
    }
    return $p;
}

/** États du contrat (cumulables) : sans, incomplet, non_signe, signe, bientot, termine. */
function suiviEtatsContrat(array $contrats, string $auj): array {
    if (!$contrats) return ['sans'];
    $etats = [];
    $fins  = [];
    foreach ($contrats as $c) {
        if (!$c['date_debut']) $etats['incomplet'] = true;
        if (!$c['signe'])      $etats['non_signe'] = true;
        $fins[] = $c['date_fin'] ?: '9999-12-31';
    }
    if (!isset($etats['non_signe'])) $etats['signe'] = true;
    $fin = max($fins);
    if ($fin < $auj) {
        $etats['termine'] = true;
    } elseif ($fin <= date('Y-m-d', strtotime($auj . ' +' . SUIVI_JOURS_FIN_PROCHE . ' days'))) {
        $etats['bientot'] = true;
    }
    return array_keys($etats);
}

/**
 * ['contrat' => heures|null, 'planning' => heures, 'ecart' => heures|null, 'hors' => dates sans contrat]
 * Chaque jour n'est compté qu'une fois, même si deux contrats se chevauchent.
 */
function suiviDecalage(array $contrats, array $lignes, array $duMois): array {
    $comparables = array_filter($contrats, function ($c) { return $c['fenetre'] !== null; });
    // Un seul contrat sans heures rendrait la comparaison fausse : on ne conclut pas
    $complet = $contrats && count($comparables) === count($contrats);

    $minutes = 0;
    foreach ($lignes as $l) {
        foreach ($comparables as $c) {
            if ($l['date_travail'] >= $c['fenetre'][0] && $l['date_travail'] <= $c['fenetre'][1]) {
                $minutes += $l['minutes'];
                break;
            }
        }
    }

    $hors = [];
    foreach ($duMois as $l) {
        $couvert = false;
        foreach ($contrats as $c) {
            if ($c['date_debut'] && $l['date_travail'] >= $c['date_debut']
                && (!$c['date_fin'] || $l['date_travail'] <= $c['date_fin'])) { $couvert = true; break; }
        }
        if (!$couvert) $hors[$l['date_travail']] = true;
    }

    $prevu = $complet ? round(array_sum(array_column($comparables, 'heures')), 2) : null;
    $fait  = round($minutes / 60, 2);
    $ecart = null;
    if ($complet) {
        $ecart = round($fait - $prevu, 2);
        if (abs($ecart) < SUIVI_TOLERANCE_HEURES) $ecart = 0.0;
    }
    return ['contrat' => $prevu, 'planning' => $fait, 'ecart' => $ecart, 'hors' => array_keys($hors)];
}

/** Une ligne du suivi correspond-elle aux filtres ? (valeur vide = pas de filtre) */
function suiviCorrespond(array $s, array $f): bool {
    if (!empty($f['mission']) && !in_array((int)$f['mission'], $s['mission_ids'], true)) return false;

    if (($f['q'] ?? '') !== '') {
        $a = $s['agent'];
        $texte = $a['nom'] . ' ' . $a['prenom'] . ' ' . $a['nom'] . ' ' . $a['matricule'];
        if (mb_stripos($texte, $f['q'], 0, 'UTF-8') === false) return false;
    }

    $presence = $f['presence'] ?? '';
    if ($presence === 'poste' && !$s['presence']['en_poste']) return false;
    if ($presence === 'jour' && !$s['presence']['aujourdhui'] && !$s['presence']['en_poste']) return false;

    $contrat = $f['contrat'] ?? '';
    if ($contrat === 'a_regler') {
        if (!array_intersect(['sans', 'incomplet', 'non_signe'], $s['etats'])) return false;
    } elseif ($contrat !== '' && !in_array($contrat, $s['etats'], true)) {
        return false;
    }

    $d = $s['decalage'];
    switch ($f['decalage'] ?? '') {
        case 'oui':   return $d['hors'] || (float)$d['ecart'] != 0;
        case 'plus':  return (float)$d['ecart'] > 0;
        case 'moins': return (float)$d['ecart'] < 0;
        case 'hors':  return (bool)$d['hors'];
        case 'ok':    return !$d['hors'] && $d['ecart'] !== null && $d['ecart'] == 0;
    }
    return true;
}
