<?php
/** Enregistre les dates d'une mission depuis le bandeau du planning. */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
requireLogin();
requirePerm('missions', 'edit');
ensureMissionsSchema();

$id = (int)($_POST['id'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$id) { header('Location: index.php'); exit; }

[$debut, $fin, $erreur] = lirePeriodeMission($_POST);
if ($erreur) {
    flash('danger', $erreur);
} else {
    getDB()->prepare("UPDATE missions SET date_debut = ?, date_fin = ? WHERE id = ?")->execute([$debut, $fin, $id]);
    flash('success', 'Dates de la mission enregistrées : ' . h(periodeMissionTexte(['debut' => $debut, 'fin' => $fin])) . '.');
}

$vues = ['mois' => 'index.php?vue=mois&', 'semaine' => 'index.php?vue=semaine&', 'mission' => 'mission.php?', 'hebdo' => 'semaine.php?'];
header('Location: ../planning/' . ($vues[$_POST['vue'] ?? ''] ?? $vues['mois']) . 'mission=' . $id);
exit;
