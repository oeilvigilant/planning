<?php
/**
 * Centre de notifications du responsable (JSON) : tout ce qui demande une action, du plus urgent au moins urgent.
 * GET  : { total, urgent, items: [{ niveau: danger|warning|info, icone, titre, texte, lien, cle }] }
 * POST action=vu_tentatives : marque les tentatives de pointage refusées comme vues.
 */
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/../includes/couverture.php';
$user = ptRequireAdmin('view');
$db = getDB();
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!ptCsrfCheck() && ($_SERVER['HTTP_X_CSRF'] ?? '') !== ptCsrfToken()) { http_response_code(403); echo json_encode(['ok' => false]); exit; }
    if (($_POST['action'] ?? '') === 'vu_tentatives') $db->exec("UPDATE pt_tentatives SET vu = 1 WHERE vu = 0");
    echo json_encode(['ok' => true]); exit;
}

$items = [];
$base = ptUrl('admin/');
// 1. SOS et alertes « sans réponse » ouverts
foreach ($db->query("SELECT e.id, e.categorie, e.survenu_le, a.prenom, a.nom, m.nom AS site FROM pt_evenements e JOIN agents a ON a.id = e.agent_id
        LEFT JOIN missions m ON m.id = e.mission_id WHERE e.type = 'sos' AND e.statut <> 'clos' ORDER BY e.survenu_le DESC LIMIT 10") as $e) {
    $items[] = ['niveau' => 'danger', 'icone' => 'fa-bell', 'cle' => 'sos' . $e['id'],
        'titre' => ($e['categorie'] === 'sans_reponse' ? 'Sans réponse — ' : 'SOS — ') . $e['prenom'] . ' ' . $e['nom'],
        'texte' => ($e['site'] ?: 'site inconnu') . ' · ' . date('d/m H\hi', strtotime($e['survenu_le'])), 'lien' => $base . 'evenements.php?id=' . $e['id']];
}
// 2. Postes non couverts maintenant
$now = time();
foreach ($db->query("SELECT m.* FROM missions m WHERE m.actif = 1 AND m.pt_gere = 1 AND EXISTS (SELECT 1 FROM pt_postes p WHERE p.mission_id = m.id)")->fetchAll() as $m) {
    if (!ptSiteEnMission($m, $now)) continue;
    $j = ptCouvertureJour((int)$m['id'], date('Y-m-d', $now), $now);
    $dernier = end($j['segments']);
    if ($dernier && $dernier[2] > $dernier[3]) {
        $items[] = ['niveau' => 'danger', 'icone' => 'fa-user-slash', 'cle' => 'cv' . $m['id'] . '_' . $dernier[3],
            'titre' => 'Poste non couvert — ' . $m['nom'], 'texte' => $dernier[3] . ' présent(s) sur ' . $dernier[2] . ' prévu(s) en ce moment',
            'lien' => $base . 'couverture.php?site=' . $m['id']];
    }
}
// 3. Incidents graves ouverts
$n = (int)$db->query("SELECT COUNT(*) FROM pt_evenements WHERE type = 'incident' AND statut <> 'clos' AND gravite IN ('haute', 'critique')")->fetchColumn();
if ($n) $items[] = ['niveau' => 'danger', 'icone' => 'fa-triangle-exclamation', 'cle' => 'incg' . $n, 'titre' => $n . ' incident(s) grave(s) à traiter', 'texte' => 'Gravité haute ou critique', 'lien' => $base . 'evenements.php?type=incident'];
// 4. Tentatives de pointage refusées (agent hors mission)
foreach ($db->query("SELECT t.id, t.motif, t.created_at, a.prenom, a.nom FROM pt_tentatives t JOIN agents a ON a.id = t.agent_id WHERE t.vu = 0 ORDER BY t.id DESC LIMIT 5") as $t) {
    $items[] = ['niveau' => 'warning', 'icone' => 'fa-ban', 'cle' => 'tent' . $t['id'], 'titre' => 'Pointage refusé — ' . $t['prenom'] . ' ' . $t['nom'],
        'texte' => date('d/m H\hi', strtotime($t['created_at'])) . ' · ' . $t['motif'], 'lien' => $base . 'agents.php', 'tentative' => true];
}
// 5. Autres incidents, pointages à vérifier, inscriptions, journées à valider
$n = (int)$db->query("SELECT COUNT(*) FROM pt_evenements WHERE type = 'incident' AND statut <> 'clos' AND gravite NOT IN ('haute', 'critique')")->fetchColumn();
if ($n) $items[] = ['niveau' => 'warning', 'icone' => 'fa-circle-exclamation', 'cle' => 'inc' . $n, 'titre' => $n . ' incident(s) à traiter', 'texte' => 'Main courante et suites à donner', 'lien' => $base . 'evenements.php'];
$n = (int)$db->query("SELECT COUNT(*) FROM pt_services WHERE statut = 'a_verifier'")->fetchColumn();
if ($n) $items[] = ['niveau' => 'warning', 'icone' => 'fa-clock', 'cle' => 'verif' . $n, 'titre' => $n . ' pointage(s) à vérifier', 'texte' => 'Retard, hors zone, départ anticipé…', 'lien' => $base . 'pointages.php'];
$n = (int)$db->query("SELECT COUNT(*) FROM agents WHERE statut_inscription = 'en_attente'")->fetchColumn();
if ($n) $items[] = ['niveau' => 'warning', 'icone' => 'fa-user-clock', 'cle' => 'insc' . $n, 'titre' => $n . ' inscription(s) à valider', 'texte' => 'Agents inscrits par lien', 'lien' => $base . 'inscriptions.php'];
$n = (int)$db->query("SELECT COUNT(*) FROM (SELECT m.id, d.jour FROM missions m
    JOIN (SELECT CURDATE() - INTERVAL 1 DAY AS jour UNION SELECT CURDATE() - INTERVAL 2 DAY UNION SELECT CURDATE() - INTERVAL 3 DAY
          UNION SELECT CURDATE() - INTERVAL 4 DAY UNION SELECT CURDATE() - INTERVAL 5 DAY UNION SELECT CURDATE() - INTERVAL 6 DAY UNION SELECT CURDATE() - INTERVAL 7 DAY) d
    WHERE m.actif = 1 AND m.pt_gere = 1 AND EXISTS (SELECT 1 FROM pt_postes p WHERE p.mission_id = m.id)
      AND (m.pt_date_debut IS NULL OR m.pt_date_debut <= d.jour) AND (m.pt_date_fin IS NULL OR m.pt_date_fin >= d.jour)
      AND NOT EXISTS (SELECT 1 FROM pt_couverture_jours c WHERE c.mission_id = m.id AND c.jour = d.jour)) x")->fetchColumn();
if ($n) $items[] = ['niveau' => 'info', 'icone' => 'fa-chart-gantt', 'cle' => 'cvj' . $n, 'titre' => $n . ' journée(s) de couverture à valider', 'texte' => 'Avant que le client voie le détail', 'lien' => $base . 'couverture.php?f=valider'];

$urgent = count(array_filter($items, function ($i) { return $i['niveau'] === 'danger'; }));
echo json_encode(['ok' => true, 'total' => count(array_filter($items, function ($i) { return $i['niveau'] !== 'info'; })), 'urgent' => $urgent, 'items' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
