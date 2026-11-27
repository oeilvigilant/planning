<?php
/**
 * Configuration de l'outil de pointage.
 *
 * Copiez ce fichier en « config.php » dans le même dossier, puis remplissez-le.
 * - Installation seule : une base MySQL vide suffit, les tables sont créées
 *   au premier passage sur admin/installation.php.
 * - Avec le planning OV-Gestion : mettez LES MÊMES valeurs de base de données
 *   que le planning (planning/config/config.php).
 *
 * Le nom, le logo, la couleur et les coordonnées de la société se règlent
 * ensuite dans l'espace responsable → Ma société (rien à coder).
 *
 * config.php n'est jamais envoyé par le déploiement automatique :
 * il reste uniquement sur le serveur.
 */

define('DB_HOST', 'localhost');        // serveur MySQL indiqué par l'hébergeur
define('DB_NAME', 'nom_de_la_base');
define('DB_USER', 'utilisateur_mysql');
define('DB_PASS', 'mot_de_passe_mysql');

// Adresse publique de l'outil (facultatif : détectée automatiquement sinon)
define('POINTAGE_URL', 'https://pointage.votre-societe.fr');

// Avec le planning uniquement : adresse des photos des agents qu'il gère (sinon, supprimez la ligne)
define('PT_PHOTOS_URL', 'https://votre-societe.fr/planning/uploads/photos');
