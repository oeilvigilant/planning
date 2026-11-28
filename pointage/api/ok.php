<?php
/**
 * API JSON « Êtes-vous OK ? » (agent connecté).
 * GET  : crée la demande si elle est due, renvoie l'état (demande en attente, échéance, prochaine demande).
 * POST : { reponse: "ok" | "aide", lat, lng, precision }.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/pointer.php';

$agent = ptRequireAgentApi();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        ptOkPlanifier(null, (int)$agent['id']);
        ptJson(['ok' => true] + ptOkEtatAgent((int)$agent['id']));
    } catch (Throwable $e) {
        error_log('OV Pointage — OK état : ' . $e->getMessage());
        ptJson(['ok' => false, 'message' => 'Erreur serveur.'], 500);
    }
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') ptJson(['ok' => false, 'message' => 'Méthode non autorisée.'], 405);
if (($_SERVER['HTTP_X_OV_POINTAGE'] ?? '') !== '1') ptJson(['ok' => false, 'message' => 'Requête refusée.'], 403);
$p = json_decode((string)file_get_contents('php://input', false, null, 0, 65536), true);
if (!is_array($p)) ptJson(['ok' => false, 'message' => 'Données illisibles.'], 400);
try {
    $res = ptOkRepondre($agent, $p);
} catch (Throwable $e) {
    error_log('OV Pointage — OK réponse : ' . $e->getMessage());
    ptJson(['ok' => false, 'message' => 'Erreur serveur, réessayez.'], 500);
}
$http = $res['http'];
unset($res['http']);
ptJson($res, $http);
