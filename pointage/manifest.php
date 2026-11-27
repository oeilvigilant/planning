<?php
/** Manifeste de l'application installable : nom et icônes de la société (remplace manifest.webmanifest). */
require_once __DIR__ . '/includes/bootstrap.php';

$nom = ptMarque();
header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: no-cache');
echo json_encode([
    'name'             => $nom . ' — Pointage',
    'short_name'       => mb_substr($nom, 0, 12),
    'description'      => 'Pointage, rondes, signalements et contact responsable pour les agents ' . $nom . '.',
    'lang'             => 'fr',
    'start_url'        => './app.php?source=pwa',
    'scope'            => './',
    'display'          => 'standalone',
    'orientation'      => 'portrait',
    'background_color' => '#0d1520',
    'theme_color'      => '#0d1520',
    'icons'            => [
        ['src' => ptLogoUrl('192'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => ptLogoUrl('512'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => ptLogoUrl('maskable'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
