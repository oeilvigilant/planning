<?php
/** Sert le logo de la société et ses icônes (public : affichés sur les pages de connexion et le portail client). */
require_once __DIR__ . '/includes/bootstrap.php';

$var = ptLogoVariantes()[(string)($_GET['f'] ?? '192')] ?? null;
$f = $var ? ptMarqueDir() . '/' . $var[0] : '';
if (!$var || !is_file($f)) {
    header('Location: ' . ptLogoUrl((string)($_GET['f'] ?? '192')));   // logo supprimé : icône par défaut
    exit;
}
header('Content-Type: image/png');
header('Content-Length: ' . filesize($f));
header('X-Content-Type-Options: nosniff');
// L'URL contient la version (?v=) : on peut garder l'image longtemps en cache
header('Cache-Control: public, max-age=31536000, immutable');
readfile($f);
