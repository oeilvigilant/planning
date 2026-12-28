<?php
require_once __DIR__ . '/../config/db.php';

// ── Migration automatique ────────────────────────────────────────────────────

function ensureAgentsSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db  = getDB();
        $has = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'agents' AND COLUMN_NAME = 'sexe'")->fetchColumn();
        if (!$has) {
            $db->exec("ALTER TABLE agents ADD COLUMN sexe ENUM('M','F') NOT NULL DEFAULT 'M' AFTER prenom");
            $db->exec("UPDATE agents SET sexe = CASE WHEN LEFT(TRIM(num_secu),1) = '2' THEN 'F' ELSE 'M' END WHERE num_secu IS NOT NULL AND num_secu != ''");
        }
    } catch (Exception $e) {}
}

/**
 * Schéma pour l'auto-inscription candidats : colonnes de statut sur agents
 * (réutilise actif=0 pour rester invisible des requêtes normales, sans
 * mélanger avec les agents archivés/supprimés qui utilisent aussi actif=0),
 * table des invitations nominatives, et garantie que 'rib' existe bien dans
 * l'ENUM agent_documents.type_document (sinon dépend de l'ouverture préalable
 * de view.php qui contient le même MODIFY).
 */
function ensureInscriptionSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db = getDB();

        $has = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'agents' AND COLUMN_NAME = 'statut_inscription'")->fetchColumn();
        if (!$has) {
            $db->exec("ALTER TABLE agents ADD COLUMN statut_inscription ENUM('en_attente','validee','refusee') NULL DEFAULT NULL AFTER actif");
        }
        $has = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'agents' AND COLUMN_NAME = 'motif_refus_inscription'")->fetchColumn();
        if (!$has) {
            $db->exec("ALTER TABLE agents ADD COLUMN motif_refus_inscription VARCHAR(255) NULL AFTER statut_inscription");
        }
        $has = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'agents' AND COLUMN_NAME = 'ip_inscription'")->fetchColumn();
        if (!$has) {
            $db->exec("ALTER TABLE agents ADD COLUMN ip_inscription VARCHAR(45) NULL AFTER motif_refus_inscription");
        }

        // Défensif : 'rib' doit exister dans l'ENUM même si view.php n'a jamais tourné
        $db->exec("ALTER TABLE agent_documents MODIFY COLUMN type_document ENUM('piece_identite','carte_vitale','attestation_domicile','titre_sejour','attestation_cnaps','rib','contrat','autre') NOT NULL");

        $db->exec("CREATE TABLE IF NOT EXISTS invitations_recrutement (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            token         VARCHAR(64) NOT NULL UNIQUE,
            email         VARCHAR(255) NULL,
            expires_at    DATETIME NOT NULL,
            used          TINYINT(1) NOT NULL DEFAULT 0,
            created_by    INT NULL,
            created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
            agent_id_cree INT NULL,
            INDEX idx_token (token)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) {}
}

function countInscriptionsEnAttente(): int {
    try {
        return (int)getDB()->query("SELECT COUNT(*) FROM agents WHERE actif=0 AND statut_inscription='en_attente'")->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * Crée un rôle "Planificateur" prêt à l'emploi : accès au planning
 * (voir/créer/modifier/exporter) sans droit de suppression, rien d'autre.
 * Pensé pour des comptes donnés à plusieurs personnes pour saisir le
 * planning sans risque de tout effacer par erreur.
 */
function ensurePlanificateurRole(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db  = getDB();
        $has = $db->query("SELECT id FROM roles WHERE slug='planificateur'")->fetchColumn();
        if ($has) return;

        $db->prepare("INSERT INTO roles (nom, slug, description) VALUES (?,?,?)")
           ->execute(['Planificateur', 'planificateur', 'Gestion du planning uniquement, sans droit de suppression.']);
        $roleId = (int)$db->lastInsertId();

        $perms = [
            'dashboard' => [1,0,0,0,0],
            'planning'  => [1,1,1,0,1],
        ];
        foreach ($perms as $module => [$view,$create,$edit,$delete,$export]) {
            $db->prepare("INSERT INTO role_permissions (role_id,module,can_view,can_create,can_edit,can_delete,can_export) VALUES (?,?,?,?,?,?,?)")
               ->execute([$roleId, $module, $view, $create, $edit, $delete, $export]);
        }
    } catch (Exception $e) {}
}

/**
 * Journal des modifications du planning — table séparée (et non des colonnes
 * updated_by/updated_at sur planning_lignes) pour survivre aux suppressions :
 * une case supprimée disparaît de planning_lignes, mais on veut savoir qui
 * l'a supprimée et quand malgré tout.
 */
function ensurePlanningAuditSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db = getDB();
        $db->exec("CREATE TABLE IF NOT EXISTS planning_audit (
            id                 INT AUTO_INCREMENT PRIMARY KEY,
            version_id         INT NOT NULL,
            agent_id           INT NOT NULL,
            date_travail       DATE NOT NULL,
            action             ENUM('creation','modification','suppression') NOT NULL,
            heure_debut_avant  VARCHAR(5) NULL,
            heure_fin_avant    VARCHAR(5) NULL,
            heure_debut_apres  VARCHAR(5) NULL,
            heure_fin_apres    VARCHAR(5) NULL,
            user_id            INT NULL,
            created_at         DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_version (version_id),
            INDEX idx_agent_date (agent_id, date_travail)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) {}
}

function logPlanningAudit(PDO $db, int $versionId, int $agentId, string $dateTravail, string $action,
                           ?string $hDebutAvant, ?string $hFinAvant, ?string $hDebutApres, ?string $hFinApres): void {
    try {
        $userId = null;
        if (function_exists('getCurrentUser')) {
            $u = getCurrentUser();
            $userId = $u['id'] ?? null;
        }
        $db->prepare("INSERT INTO planning_audit
            (version_id, agent_id, date_travail, action, heure_debut_avant, heure_fin_avant, heure_debut_apres, heure_fin_apres, user_id)
            VALUES (?,?,?,?,?,?,?,?,?)")
           ->execute([$versionId, $agentId, $dateTravail, $action, $hDebutAvant, $hFinAvant, $hDebutApres, $hFinApres, $userId]);
    } catch (Exception $e) {}
}

/**
 * Archive la version courante du mois et crée la suivante en copiant toutes
 * les lignes — logique partagée entre "Nouvelle version" (manuelle) et
 * l'instantané automatique quotidien.
 */
function creerVersionPlanningAvecCopie(PDO $db, int $missionId, int $mois, int $annee, string $note, ?int $userId): array {
    $stmtCur = $db->prepare("SELECT * FROM planning_versions WHERE mission_id=? AND mois=? AND annee=? AND is_current=1 LIMIT 1");
    $stmtCur->execute([$missionId, $mois, $annee]);
    $curV = $stmtCur->fetch();

    // Rien à archiver si le contenu n'a pas changé depuis la dernière version archivée —
    // évite de dupliquer indéfiniment le même planning (instantané auto quotidien notamment).
    if ($curV) {
        $stmtPrev = $db->prepare("SELECT id FROM planning_versions WHERE mission_id=? AND mois=? AND annee=? AND is_current=0 ORDER BY version DESC LIMIT 1");
        $stmtPrev->execute([$missionId, $mois, $annee]);
        $prevId = (int)$stmtPrev->fetchColumn();
        if ($prevId && planningLignesIdentiques($db, $prevId, (int)$curV['id'])) {
            return ['version_id' => (int)$curV['id'], 'created' => false];
        }
    }

    $db->prepare("UPDATE planning_versions SET is_current=0 WHERE mission_id=? AND mois=? AND annee=?")->execute([$missionId, $mois, $annee]);
    $stmtMax = $db->prepare("SELECT MAX(version) as mv FROM planning_versions WHERE mission_id=? AND mois=? AND annee=?");
    $stmtMax->execute([$missionId, $mois, $annee]);
    $nextV = ((int)$stmtMax->fetch()['mv']) + 1;

    $db->prepare("INSERT INTO planning_versions (mission_id,mois,annee,version,note,is_current,created_by) VALUES (?,?,?,?,?,1,?)")
       ->execute([$missionId, $mois, $annee, $nextV, $note, $userId]);
    $newVId = (int)$db->lastInsertId();

    if ($curV) {
        $oldL = $db->prepare("SELECT * FROM planning_lignes WHERE version_id=?");
        $oldL->execute([$curV['id']]);
        foreach ($oldL->fetchAll() as $ol) {
            $db->prepare("INSERT INTO planning_lignes
                (version_id,agent_id,date_travail,heure_debut,heure_fin,depasse_minuit,note,
                 min_normal,min_nuit,min_dimanche,min_nuit_dimanche,min_ferie_normal,min_ferie_nuit,calcul_ok)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
               ->execute([$newVId,$ol['agent_id'],$ol['date_travail'],$ol['heure_debut'],$ol['heure_fin'],
                          $ol['depasse_minuit'],$ol['note'],
                          $ol['min_normal'],$ol['min_nuit'],$ol['min_dimanche'],$ol['min_nuit_dimanche'],
                          $ol['min_ferie_normal'],$ol['min_ferie_nuit'],$ol['calcul_ok']]);
        }
    }
    return ['version_id' => $newVId, 'created' => true];
}

/**
 * Compare le contenu de deux versions de planning (agent/date/horaires/note),
 * indépendamment de l'id des lignes — sert à éviter d'archiver un doublon exact.
 */
function planningLignesIdentiques(PDO $db, int $versionIdA, int $versionIdB): bool {
    $sql = "SELECT agent_id, date_travail, heure_debut, heure_fin, depasse_minuit, IFNULL(note,'') AS note
            FROM planning_lignes WHERE version_id = ?
            ORDER BY agent_id, date_travail";
    $stmtA = $db->prepare($sql); $stmtA->execute([$versionIdA]);
    $stmtB = $db->prepare($sql); $stmtB->execute([$versionIdB]);
    return $stmtA->fetchAll(PDO::FETCH_ASSOC) === $stmtB->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Crée un instantané du planning une fois par jour, avant toute modification
 * possible — filet de sécurité qui ne dépend plus de la mémoire de l'admin.
 * Ne fait rien si un instantané existe déjà aujourd'hui, ou si aucune version
 * n'existe encore pour ce mois (rien à sauvegarder).
 */
function ensureSnapshotAutoDuJour(PDO $db, int $missionId, int $mois, int $annee): void {
    try {
        $hasToday = $db->prepare("SELECT COUNT(*) FROM planning_versions WHERE mission_id=? AND mois=? AND annee=? AND DATE(created_at)=CURDATE()");
        $hasToday->execute([$missionId, $mois, $annee]);
        if ((int)$hasToday->fetchColumn() > 0) return;

        $hasAny = $db->prepare("SELECT COUNT(*) FROM planning_versions WHERE mission_id=? AND mois=? AND annee=?");
        $hasAny->execute([$missionId, $mois, $annee]);
        if ((int)$hasAny->fetchColumn() === 0) return;

        creerVersionPlanningAvecCopie($db, $missionId, $mois, $annee, 'Instantané automatique quotidien', null);
    } catch (Exception $e) {}
}

function ensureDevisSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = getDB();

    // Tables de base devis / devis_profils / devis_lignes
    try {
        $exists = (int)$db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devis'")->fetchColumn();
        if (!$exists) {
            $db->exec("CREATE TABLE devis (
                id INT AUTO_INCREMENT PRIMARY KEY,
                numero VARCHAR(50) NOT NULL UNIQUE,
                client_nom VARCHAR(255) DEFAULT '',
                client_adresse TEXT,
                periode_debut DATE NOT NULL,
                periode_fin DATE NOT NULL,
                description TEXT,
                tva_taux DECIMAL(5,2) NOT NULL DEFAULT 20.00,
                remise_type ENUM('pct','val') DEFAULT NULL,
                remise_valeur DECIMAL(10,2) NOT NULL DEFAULT 0,
                statut ENUM('brouillon','envoye','accepte','refuse') NOT NULL DEFAULT 'brouillon',
                created_by INT DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $db->exec("CREATE TABLE devis_profils (
                id INT AUTO_INCREMENT PRIMARY KEY,
                devis_id INT NOT NULL,
                ordre INT NOT NULL DEFAULT 0,
                label VARCHAR(255) NOT NULL DEFAULT '',
                activite VARCHAR(255) DEFAULT '',
                plage VARCHAR(100) DEFAULT '',
                taux_jn DECIMAL(8,2) NOT NULL DEFAULT 0,
                taux_nn DECIMAL(8,2) NOT NULL DEFAULT 0,
                taux_jd DECIMAL(8,2) NOT NULL DEFAULT 0,
                taux_nd DECIMAL(8,2) NOT NULL DEFAULT 0,
                taux_jf DECIMAL(8,2) NOT NULL DEFAULT 0,
                taux_nf DECIMAL(8,2) NOT NULL DEFAULT 0,
                INDEX (devis_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $db->exec("CREATE TABLE devis_lignes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                profil_id INT NOT NULL,
                date DATE NOT NULL,
                h_jn DECIMAL(8,2) NOT NULL DEFAULT 0,
                h_nn DECIMAL(8,2) NOT NULL DEFAULT 0,
                h_jd DECIMAL(8,2) NOT NULL DEFAULT 0,
                h_nd DECIMAL(8,2) NOT NULL DEFAULT 0,
                h_jf DECIMAL(8,2) NOT NULL DEFAULT 0,
                h_nf DECIMAL(8,2) NOT NULL DEFAULT 0,
                UNIQUE KEY profil_date (profil_id, date),
                INDEX (profil_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
    } catch (Exception $e) {}

    // Migration taux_jdf / taux_ndf sur devis_profils et devis_lignes
    try {
        $cols = $db->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='devis_profils'")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('taux_jdf', $cols)) $db->exec("ALTER TABLE devis_profils ADD COLUMN taux_jdf DECIMAL(8,2) NOT NULL DEFAULT 0 AFTER taux_nf");
        if (!in_array('taux_ndf', $cols)) $db->exec("ALTER TABLE devis_profils ADD COLUMN taux_ndf DECIMAL(8,2) NOT NULL DEFAULT 0 AFTER taux_jdf");
        $cols2 = $db->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='devis_lignes'")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('h_jdf', $cols2)) $db->exec("ALTER TABLE devis_lignes ADD COLUMN h_jdf DECIMAL(8,2) NOT NULL DEFAULT 0 AFTER h_nf");
        if (!in_array('h_ndf', $cols2)) $db->exec("ALTER TABLE devis_lignes ADD COLUMN h_ndf DECIMAL(8,2) NOT NULL DEFAULT 0 AFTER h_jdf");
    } catch (Exception $e) {}

    // Colonnes remise (migration auto)
    try {
        $devisExists = (int)$db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devis'")->fetchColumn();
        if ($devisExists) {
            $hasRemise = (int)$db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devis' AND COLUMN_NAME = 'remise_type'")->fetchColumn();
            if (!$hasRemise) {
                $db->exec("ALTER TABLE devis ADD COLUMN remise_type ENUM('pct','val') DEFAULT NULL AFTER tva_taux");
                $db->exec("ALTER TABLE devis ADD COLUMN remise_valeur DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER remise_type");
            }
        }
    } catch (Exception $e) {}

    // Table devis_periodes
    try {
        $hasPeriodes = (int)$db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devis_periodes'")->fetchColumn();
        if (!$hasPeriodes) {
            $db->exec("CREATE TABLE devis_periodes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                devis_id INT NOT NULL,
                ordre INT NOT NULL DEFAULT 0,
                date_debut DATE NOT NULL,
                date_fin DATE NOT NULL,
                INDEX (devis_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            // Migrer les devis existants (une période par devis = la plage complète)
            $db->exec("INSERT IGNORE INTO devis_periodes (devis_id, ordre, date_debut, date_fin)
                SELECT id, 0, periode_debut, periode_fin FROM devis
                WHERE periode_debut IS NOT NULL AND periode_fin IS NOT NULL");
        }
    } catch (Exception $e) {}

    // Table devis_dates_exclues
    try {
        $hasExclues = (int)$db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devis_dates_exclues'")->fetchColumn();
        if (!$hasExclues) {
            $db->exec("CREATE TABLE devis_dates_exclues (
                devis_id INT NOT NULL,
                date DATE NOT NULL,
                PRIMARY KEY (devis_id, date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
    } catch (Exception $e) {}
}

// ── Helpers devis : périodes & jours ────────────────────────────────────────

function buildJoursDevis(PDO $db, int $devisId): array {
    $stmtP = $db->prepare("SELECT date_debut, date_fin FROM devis_periodes WHERE devis_id = ? ORDER BY date_debut");
    $stmtP->execute([$devisId]);
    $periodes = $stmtP->fetchAll();

    $stmtE = $db->prepare("SELECT date FROM devis_dates_exclues WHERE devis_id = ?");
    $stmtE->execute([$devisId]);
    $exclu = array_flip(array_column($stmtE->fetchAll(), 'date'));

    $jourSet = [];
    foreach ($periodes as $p) {
        $cur = strtotime($p['date_debut']);
        $end = strtotime($p['date_fin']);
        while ($cur <= $end) {
            $d = date('Y-m-d', $cur);
            if (!isset($exclu[$d])) $jourSet[$d] = true;
            $cur = strtotime('+1 day', $cur);
        }
    }
    ksort($jourSet);
    return array_keys($jourSet);
}

function syncDevisBounds(PDO $db, int $devisId): void {
    $row = $db->prepare("SELECT MIN(date_debut) AS dmin, MAX(date_fin) AS dmax FROM devis_periodes WHERE devis_id = ?");
    $row->execute([$devisId]);
    $row = $row->fetch();
    if ($row && $row['dmin']) {
        $db->prepare("UPDATE devis SET periode_debut = ?, periode_fin = ? WHERE id = ?")
           ->execute([$row['dmin'], $row['dmax'], $devisId]);
    }
}

function insertLignesProfil(PDO $db, int $profilId, array $jours): void {
    $stmt = $db->prepare("INSERT IGNORE INTO devis_lignes (profil_id, date, h_jn, h_nn, h_jd, h_nd, h_jf, h_nf, h_jdf, h_ndf) VALUES (?,?,0,0,0,0,0,0,0,0)");
    foreach ($jours as $jour) $stmt->execute([$profilId, $jour]);
}

function ensureClientsSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db = getDB();
        $exists = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clients'")->fetchColumn();
        if (!$exists) {
            $db->exec("CREATE TABLE clients (
                id INT AUTO_INCREMENT PRIMARY KEY,
                nom VARCHAR(255) NOT NULL,
                adresse TEXT,
                email VARCHAR(255) DEFAULT '',
                telephone VARCHAR(30) DEFAULT '',
                contact VARCHAR(255) DEFAULT '',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        // Ajouter client_id à devis si absent
        $hasDevis = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devis'")->fetchColumn();
        if ($hasDevis) {
            $hasClientId = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devis' AND COLUMN_NAME = 'client_id'")->fetchColumn();
            if (!$hasClientId) {
                $db->exec("ALTER TABLE devis ADD COLUMN client_id INT DEFAULT NULL AFTER id");
            }
        }
    } catch (Exception $e) {}
}

/**
 * Schéma pour les missions (plannings multiples avec affectation d'agents) :
 * table missions, table d'affectation mission_agents, colonne mission_id sur
 * planning_versions. Migre l'historique existant vers une mission par défaut
 * ("Planning général") et y affecte automatiquement tous les agents actifs,
 * pour que rien ne disparaisse du planning actuel après déploiement.
 */
function ensureMissionsSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db = getDB();

        $existsM = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'missions'")->fetchColumn();
        if (!$existsM) {
            $db->exec("CREATE TABLE missions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                nom VARCHAR(255) NOT NULL,
                client_id INT DEFAULT NULL,
                lieu VARCHAR(255) DEFAULT NULL,
                description TEXT,
                actif TINYINT(1) DEFAULT 1,
                is_default TINYINT(1) DEFAULT 0,
                created_by INT DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }

        // Période de la mission (facultative) : le planning n'affiche que ces jours-là.
        // Distincte de pt_date_debut/pt_date_fin, qui décident qui peut pointer.
        $hasPeriode = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'missions' AND COLUMN_NAME = 'date_debut'")->fetchColumn();
        if (!$hasPeriode) {
            $db->exec("ALTER TABLE missions ADD COLUMN date_debut DATE DEFAULT NULL, ADD COLUMN date_fin DATE DEFAULT NULL");
        }

        $existsMA = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_agents'")->fetchColumn();
        if (!$existsMA) {
            $db->exec("CREATE TABLE mission_agents (
                id INT AUTO_INCREMENT PRIMARY KEY,
                mission_id INT NOT NULL,
                agent_id INT NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY mission_agent (mission_id, agent_id),
                INDEX idx_agent (agent_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }

        $hasCol = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'planning_versions' AND COLUMN_NAME = 'mission_id'")->fetchColumn();
        if (!$hasCol) {
            $db->exec("ALTER TABLE planning_versions ADD COLUMN mission_id INT DEFAULT NULL AFTER annee");
        }

        $defaultId = (int)$db->query("SELECT id FROM missions WHERE is_default=1 LIMIT 1")->fetchColumn();
        if (!$defaultId) {
            $anyMission = (int)$db->query("SELECT COUNT(*) FROM missions")->fetchColumn();
            if ($anyMission === 0) {
                $db->exec("INSERT INTO missions (nom, is_default, actif) VALUES ('Planning général', 1, 1)");
                $defaultId = (int)$db->lastInsertId();
                // Migration unique, au moment de la création de la mission par défaut :
                // affecter tous les agents actuellement actifs, pour ne rien perdre de l'existant.
                // Ne JAMAIS refaire cet INSERT à chaque exécution — sinon un agent désaffecté
                // manuellement de la mission par défaut serait ré-affecté au chargement de page suivant.
                $db->exec("INSERT IGNORE INTO mission_agents (mission_id, agent_id)
                           SELECT $defaultId, id FROM agents WHERE actif = 1");
            }
        }
        if ($defaultId) {
            $db->exec("UPDATE planning_versions SET mission_id = $defaultId WHERE mission_id IS NULL");
        }

        // Accorder au rôle Manager les mêmes droits que sur 'planning', sans écraser un réglage déjà fait par un admin
        $hasPerm = (int)$db->query("SELECT COUNT(*) FROM role_permissions rp
            JOIN roles r ON r.id = rp.role_id
            WHERE r.slug = 'manager' AND rp.module = 'missions'")->fetchColumn();
        if (!$hasPerm) {
            $db->exec("INSERT INTO role_permissions (role_id, module, can_view, can_create, can_edit, can_delete, can_export)
                SELECT rp.role_id, 'missions', rp.can_view, rp.can_create, rp.can_edit, rp.can_delete, rp.can_export
                FROM role_permissions rp
                JOIN roles r ON r.id = rp.role_id
                WHERE r.slug = 'manager' AND rp.module = 'planning'");
        }
    } catch (Exception $e) {}
}

/** Période d'une mission : ['debut' => 'Y-m-d'|null, 'fin' => 'Y-m-d'|null]. */
function missionPeriode(PDO $db, int $missionId): array {
    $st = $db->prepare("SELECT * FROM missions WHERE id = ?");
    $st->execute([$missionId]);
    $m = $st->fetch() ?: [];
    return ['debut' => ($m['date_debut'] ?? null) ?: null, 'fin' => ($m['date_fin'] ?? null) ?: null];
}

/**
 * Lit et valide une période saisie : [debut, fin, erreur].
 * Une date vide est acceptée (pas de limite de ce côté).
 */
function lirePeriodeMission(array $src): array {
    $dates = [];
    foreach (['date_debut', 'date_fin'] as $champ) {
        $v = trim((string)($src[$champ] ?? ''));
        if ($v === '') { $dates[] = null; continue; }
        $d = DateTime::createFromFormat('!Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) return [null, null, 'Date de mission invalide.'];
        $dates[] = $v;
    }
    if ($dates[0] && $dates[1] && $dates[0] > $dates[1]) {
        return [$dates[0], $dates[1], 'La date de fin de la mission doit être après la date de début.'];
    }
    return [$dates[0], $dates[1], null];
}

function periodeDefinie(array $p): bool {
    return $p['debut'] || $p['fin'];
}

function dansPeriode(array $p, string $date): bool {
    return !($p['debut'] && $date < $p['debut']) && !($p['fin'] && $date > $p['fin']);
}

/** Aujourd'hui, ramené dans la période : jour sur lequel ouvrir le planning. */
function dateReferencePeriode(array $p): string {
    $j = date('Y-m-d');
    if ($p['debut'] && $j < $p['debut']) return $p['debut'];
    if ($p['fin'] && $j > $p['fin'])     return $p['fin'];
    return $j;
}

/**
 * Plage à afficher par défaut : toute la mission si elle tient dans la grille,
 * sinon le mois de référence limité à la période.
 */
function fenetrePeriode(array $p, int $maxJours = 62): array {
    if ($p['debut'] && $p['fin']
        && (new DateTime($p['debut']))->diff(new DateTime($p['fin']))->days < $maxJours) {
        return [$p['debut'], $p['fin']];
    }
    $ref   = strtotime(dateReferencePeriode($p));
    $debut = date('Y-m-01', $ref);
    $fin   = date('Y-m-t', $ref);
    if ($p['debut'] && $debut < $p['debut']) $debut = $p['debut'];
    if ($p['fin'] && $fin > $p['fin'])       $fin   = $p['fin'];
    return [$debut, $fin];
}

/**
 * Jours à afficher : ceux de la période, plus ceux hors période où un agent
 * affiché a déjà un créneau (ces heures comptent dans les salaires : on ne les cache pas).
 */
function joursAffichesPeriode(array $p, array $dates, array $agents, array $planningData): array {
    return array_values(array_filter($dates, function ($date) use ($p, $agents, $planningData) {
        if (dansPeriode($p, $date)) return true;
        foreach ($agents as $ag) {
            if (isset($planningData[$ag['id']][$date])) return true;
        }
        return false;
    }));
}

function periodeMissionTexte(array $p): string {
    $d = $p['debut'] ? date('d/m/Y', strtotime($p['debut'])) : '';
    $f = $p['fin']   ? date('d/m/Y', strtotime($p['fin']))   : '';
    if ($d && $f) return "du $d au $f";
    if ($d) return "à partir du $d";
    if ($f) return "jusqu'au $f";
    return 'sans dates';
}

/**
 * Bouton ouvrant la fenêtre d'export (includes/export_modal.php doit être sur la page).
 * $params : paramètres de modules/planning/export.php décrivant ce qu'on exporte.
 */
function boutonExport(string $params, string $titre, string $libelle = '', bool $icone = false): string {
    $attr = 'type="button" data-export="' . h($params) . '" data-export-titre="' . h($titre) . '"';
    if ($icone) return '<button ' . $attr . ' class="btn-sm-icon print" title="Exporter"><i class="fa fa-file-export"></i></button>';
    return '<button ' . $attr . ' class="btn btn-ov-secondary btn-sm"><i class="fa fa-file-export me-1"></i>' . h($libelle ?: 'Exporter') . '</button>';
}

/**
 * Bandeau du planning : période de la mission, modifiable sur place.
 * $vue : mois | semaine | mission | hebdo (vue où revenir après enregistrement).
 */
function bandeauPeriodeMission(int $missionId, array $p, string $vue, array $joursAffiches): string {
    $peutModifier = canDo('missions', 'edit');
    $peutExporter = canDo('planning', 'export');
    if (!periodeDefinie($p) && !$peutModifier && !$peutExporter) return '';
    $retour = ['mois' => 'index.php?vue=mois', 'semaine' => 'index.php?vue=semaine',
               'mission' => 'mission.php?', 'hebdo' => 'semaine.php?'][$vue] . '&mission=' . $missionId;
    $hors = array_filter($joursAffiches, function ($d) use ($p) { return !dansPeriode($p, $d); });

    $o = '<div class="d-flex align-items-center gap-2 mb-2 flex-wrap" style="font-size:0.82rem">'
       . '<span style="color:var(--ov-navy)"><i class="fa fa-calendar-check me-1" style="color:var(--ov-gold)"></i>Dates de la mission : <strong>'
       . h(periodeMissionTexte($p)) . '</strong></span>';
    if ($peutModifier) {
        $o .= '<button type="button" class="btn btn-ov-secondary btn-sm" data-bs-toggle="collapse" data-bs-target="#periodeMissionForm">'
            . '<i class="fa fa-pen me-1"></i>' . (periodeDefinie($p) ? 'Modifier' : 'Définir') . '</button>'
            . '<div class="collapse" id="periodeMissionForm"><form method="POST" action="' . APP_URL . '/modules/missions/periode.php" class="d-flex align-items-center gap-1 flex-wrap">'
            . '<input type="hidden" name="id" value="' . $missionId . '"><input type="hidden" name="vue" value="' . h($vue) . '">'
            . '<input type="date" name="date_debut" aria-label="Début de la mission" class="form-control form-control-sm" style="width:140px" value="' . h((string)$p['debut']) . '">'
            . '<span class="text-muted">→</span>'
            . '<input type="date" name="date_fin" aria-label="Fin de la mission" class="form-control form-control-sm" style="width:140px" value="' . h((string)$p['fin']) . '">'
            . '<button type="submit" class="btn btn-ov-primary btn-sm">Enregistrer</button></form></div>';
    }
    if ($peutExporter) {
        $o .= boutonExport('type=mission_complete&mission=' . $missionId, 'Toute la mission' . (periodeDefinie($p) ? ' — ' . periodeMissionTexte($p) : ''), 'Exporter toute la mission');
    }
    $o .= '</div>';
    if (!$joursAffiches) {
        $o .= '<div class="alert alert-info py-2 mb-2" style="font-size:0.85rem"><i class="fa fa-circle-info me-2"></i>'
            . 'La mission n\'a aucun jour sur cette période. <a href="' . h($retour) . '">Aller aux dates de la mission</a></div>';
    } elseif ($hors) {
        $o .= '<div class="alert alert-warning py-2 mb-2" style="font-size:0.85rem"><i class="fa fa-triangle-exclamation me-2"></i>'
            . 'Des créneaux existent hors des dates de la mission (' . h(implode(', ', array_map(function ($d) { return date('d/m', strtotime($d)); }, $hors)))
            . '). Ces jours restent affichés : effacez les créneaux ou modifiez les dates.</div>';
    }
    return $o;
}

function ensureAvenantSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db = getDB();

        $existsA = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'avenants'")->fetchColumn();
        if (!$existsA) {
            $db->exec("CREATE TABLE avenants (
                id                     INT AUTO_INCREMENT PRIMARY KEY,
                agent_id               INT NOT NULL,
                type_document          VARCHAR(30)  NOT NULL DEFAULT 'avenant',
                titre_document         VARCHAR(255) DEFAULT NULL,
                numero                 VARCHAR(20)  DEFAULT NULL,
                civilite               VARCHAR(10)  DEFAULT NULL,
                nom_prenom             VARCHAR(255) DEFAULT NULL,
                adresse                VARCHAR(255) DEFAULT NULL,
                poste                  VARCHAR(150) DEFAULT NULL,
                type_contrat           VARCHAR(50)  DEFAULT NULL,
                date_contrat_reference VARCHAR(10)  DEFAULT NULL,
                date_effet             VARCHAR(10)  DEFAULT NULL,
                corps_html             LONGTEXT     NULL,
                lieu_signature         VARCHAR(100) DEFAULT NULL,
                date_signature         VARCHAR(10)  DEFAULT NULL,
                signature              LONGTEXT     NULL,
                signature_date         DATETIME     NULL,
                signature_ip           VARCHAR(45)  NULL,
                statut                 ENUM('actif','archive') DEFAULT 'actif',
                created_at             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_agent_id (agent_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }

        $hasColTok = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'signature_tokens' AND COLUMN_NAME = 'avenant_id'")->fetchColumn();
        if (!$hasColTok) {
            $db->exec("ALTER TABLE signature_tokens ADD COLUMN avenant_id INT NULL AFTER contrat_id");
        }

        $hasColLog = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'signatures_log' AND COLUMN_NAME = 'avenant_id'")->fetchColumn();
        if (!$hasColLog) {
            $db->exec("ALTER TABLE signatures_log ADD COLUMN avenant_id INT NULL AFTER contrat_id");
        }
    } catch (Exception $e) {}
}

/**
 * Catalogue produits/prestations (module Produits).
 * Famille "agent_securite" : combinaison qualification × type_heure (ex: AS-STD-JN).
 * Familles "evenementiel" / "divers" : prestations hors grille horaire (forfait, intervention).
 * À la création de la table, seed automatiquement le catalogue de départ et
 * accorde les permissions du module aux rôles existants (view pour tous,
 * create/edit en plus pour manager, tout pour admin).
 */
function ensureProduitsSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db = getDB();

        $exists = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produits'")->fetchColumn();
        if ($exists) return;

        $db->exec("CREATE TABLE produits (
            id INT AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(30) NOT NULL,
            famille VARCHAR(30) NOT NULL DEFAULT 'agent_securite',
            qualification VARCHAR(20) DEFAULT NULL,
            type_heure VARCHAR(20) DEFAULT NULL,
            designation_courte VARCHAR(100) NOT NULL,
            designation_longue VARCHAR(255) NOT NULL DEFAULT '',
            unite VARCHAR(20) NOT NULL DEFAULT 'heure',
            prix_defaut DECIMAL(10,2) NOT NULL DEFAULT 0,
            tva_taux DECIMAL(5,2) NOT NULL DEFAULT 20.00,
            actif TINYINT(1) NOT NULL DEFAULT 1,
            notes TEXT,
            ordre INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_code (code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $qualifs = [
            'STD'   => ['label' => 'Agent de sécurité',              'court' => 'Agent',           'prix' => ['JN'=>25.90,'NN'=>27.90,'JD'=>29.90,'ND'=>32.90,'JF'=>51.80,'NF'=>55.80]],
            'ROND'  => ['label' => 'Agent rondier / mobile',         'court' => 'Agent rondier',    'prix' => ['JN'=>28.90,'NN'=>30.90,'JD'=>32.90,'ND'=>35.90,'JF'=>54.80,'NF'=>58.80]],
            'CYN'   => ['label' => 'Agent cynophile (maître-chien)', 'court' => 'Agent cynophile',  'prix' => ['JN'=>35.00,'NN'=>38.50,'JD'=>40.00,'ND'=>43.50,'JF'=>60.00,'NF'=>64.00]],
            'SSIAP' => ['label' => 'Agent SSIAP (sécurité incendie)','court' => 'Agent SSIAP',      'prix' => ['JN'=>29.90,'NN'=>31.90,'JD'=>33.90,'ND'=>36.90,'JF'=>55.80,'NF'=>59.80]],
        ];
        $types = [
            'JN' => ['court' => 'Jour',         'long' => 'Jour (tarif normal, jour ouvré)'],
            'NN' => ['court' => 'Nuit',         'long' => 'Nuit (tarif normal, jour ouvré)'],
            'JD' => ['court' => 'Jour Dim.',    'long' => 'Jour Dimanche'],
            'ND' => ['court' => 'Nuit Dim.',    'long' => 'Nuit Dimanche'],
            'JF' => ['court' => 'Jour Férié',   'long' => 'Jour Férié'],
            'NF' => ['court' => 'Nuit Férié',   'long' => 'Nuit Férié'],
        ];

        $stmt = $db->prepare("INSERT INTO produits
            (code, famille, qualification, type_heure, designation_courte, designation_longue, unite, prix_defaut, tva_taux, ordre)
            VALUES (?, 'agent_securite', ?, ?, ?, ?, 'heure', ?, 20.00, ?)");

        $ordre = 0;
        foreach ($qualifs as $qCode => $q) {
            foreach ($types as $tCode => $t) {
                $ordre++;
                $code = "AS-{$qCode}-{$tCode}";
                $stmt->execute([
                    $code, $qCode, $tCode,
                    $q['court'] . ' ' . $t['court'],
                    $q['label'] . ' — ' . $t['long'],
                    $q['prix'][$tCode],
                    $ordre,
                ]);
            }
        }

        $divers = [
            ['EVT-RONDE', 'evenementiel', 'Ronde de sécurité', 'Ronde de sécurité / intervention ponctuelle', 'intervention', 45.00],
            ['EVT-SURV',  'evenementiel', 'Surveillance événementielle', 'Surveillance événementielle (heure ou forfait)', 'heure', 32.00],
            ['DIV-DEPL',  'divers', 'Frais de déplacement', 'Frais de déplacement (forfait)', 'forfait', 25.00],
            ['DIV-FORF',  'divers', 'Forfait divers', 'Forfait prestation diverse (à préciser sur le devis)', 'forfait', 0.00],
        ];
        $stmtD = $db->prepare("INSERT INTO produits
            (code, famille, designation_courte, designation_longue, unite, prix_defaut, tva_taux, ordre)
            VALUES (?, ?, ?, ?, ?, ?, 20.00, ?)");
        foreach ($divers as $d) {
            $ordre++;
            $stmtD->execute([$d[0], $d[1], $d[2], $d[3], $d[4], $d[5], $ordre]);
        }

        // Permissions par défaut pour les rôles existants
        try {
            $roles = $db->query("SELECT id, slug FROM roles")->fetchAll();
            $stmtPerm = $db->prepare("
                INSERT IGNORE INTO role_permissions (role_id, module, can_view, can_create, can_edit, can_delete, can_export)
                VALUES (?, 'produits', ?, ?, ?, ?, ?)
            ");
            foreach ($roles as $role) {
                if ($role['slug'] === 'admin') {
                    $stmtPerm->execute([$role['id'], 1, 1, 1, 1, 1]);
                } elseif ($role['slug'] === 'manager') {
                    $stmtPerm->execute([$role['id'], 1, 1, 1, 0, 1]);
                } else {
                    $stmtPerm->execute([$role['id'], 1, 0, 0, 0, 0]);
                }
            }
        } catch (Exception $e) {}
    } catch (Exception $e) {}
}

function produitFamilles(): array {
    return [
        'agent_securite' => 'Agent de sécurité',
        'evenementiel'   => 'Événementiel / ponctuel',
        'divers'         => 'Divers / forfaits',
    ];
}
function produitQualifications(): array {
    return [
        'STD'   => 'Agent de sécurité',
        'ROND'  => 'Agent rondier / mobile',
        'CYN'   => 'Agent cynophile (maître-chien)',
        'SSIAP' => 'Agent SSIAP (sécurité incendie)',
    ];
}
function produitTypesHeure(): array {
    return [
        'JN' => 'Jour',
        'NN' => 'Nuit',
        'JD' => 'Jour Dimanche',
        'ND' => 'Nuit Dimanche',
        'JF' => 'Jour Férié',
        'NF' => 'Nuit Férié',
    ];
}
function produitUnites(): array {
    return [
        'heure'        => 'Heure',
        'forfait'      => 'Forfait',
        'jour'         => 'Jour',
        'intervention' => 'Intervention',
        'unite'        => 'Unité',
    ];
}

// ── Paramètres ──────────────────────────────────────────────────────────────

function getParam(string $cle, string $default = ''): string {
    static $cache = [];
    if (!isset($cache[$cle])) {
        $db   = getDB();
        $stmt = $db->prepare("SELECT valeur FROM parametres WHERE cle = ?");
        $stmt->execute([$cle]);
        $row  = $stmt->fetch();
        $cache[$cle] = $row ? $row['valeur'] : $default;
    }
    return $cache[$cle];
}

function setParam(string $cle, string $valeur): void {
    $db = getDB();
    $db->prepare("INSERT INTO parametres (cle, valeur) VALUES (?, ?)
                  ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)")
       ->execute([$cle, $valeur]);
}

function getAllParams(): array {
    $db   = getDB();
    $rows = $db->query("SELECT cle, valeur FROM parametres")->fetchAll();
    $out  = [];
    foreach ($rows as $r) $out[$r['cle']] = $r['valeur'];
    return $out;
}

// ── Matricule ────────────────────────────────────────────────────────────────

/**
 * Génère le prochain matricule disponible.
 * Format : YY + M|F + NN  (ex: 25F07, 26M03)
 * YY  = 2 derniers chiffres de l'année
 * M|F = sexe de l'agent
 * NN  = numéro séquentiel sur 2+ chiffres (unique par préfixe YY+genre)
 */
function generateMatricule(string $sexe = 'M', int $year = 0): string {
    $db = getDB();
    if ($year <= 0) $year = (int)date('y');
    $s    = strtoupper(substr($sexe, 0, 1));
    if (!in_array($s, ['M', 'F'])) $s = 'M';
    $pref = sprintf('%02d%s', $year, $s);
    // SUBSTRING(matricule, pos) = partie numérique après le préfixe (1-indexé)
    $pos  = strlen($pref) + 1;
    $stmt = $db->prepare(
        "SELECT COALESCE(MAX(CAST(SUBSTRING(matricule, ?) AS UNSIGNED)), 0)
         FROM agents
         WHERE matricule LIKE ? AND matricule REGEXP ?"
    );
    $stmt->execute([$pos, $pref . '%', '^' . $pref . '[0-9]+$']);
    $next = (int)$stmt->fetchColumn() + 1;
    return $pref . sprintf('%02d', $next);
}

// ── Jours fériés & Types de jours ───────────────────────────────────────────

/** Dimanche de Pâques (calendrier grégorien, algorithme de Meeus/Butcher) — sans dépendre de l'extension « calendar ». */
function datePaques(int $annee): string {
    $a = $annee % 19; $b = intdiv($annee, 100); $c = $annee % 100;
    $d = intdiv($b, 4); $e = $b % 4; $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3);
    $h = (19 * $a + $b - $d - $g + 15) % 30; $i = intdiv($c, 4); $k = $c % 4;
    $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $mois = intdiv($h + $l - 7 * $m + 114, 31); $jour = (($h + $l - 7 * $m + 114) % 31) + 1;
    return sprintf('%04d-%02d-%02d', $annee, $mois, $jour);
}

/**
 * Jours fériés légaux en France pour une année, calculés automatiquement :
 * 8 fixes + 3 mobiles (Pâques + 1, + 39, + 50 jours). Option Alsace-Moselle : Vendredi saint et 26 décembre.
 * Renvoie [clé => [date Y-m-d, nom]].
 */
function joursFeriesLegaux(int $annee, bool $alsace = false): array {
    $p = strtotime(datePaques($annee) . ' 12:00:00');
    $j = function (int $n) use ($p) { return date('Y-m-d', $p + $n * 86400); };
    $l = [
        'jour_an'    => ["$annee-01-01", 'Jour de l\'An'],
        'paques'     => [$j(1), 'Lundi de Pâques'],
        'travail'    => ["$annee-05-01", 'Fête du Travail'],
        'victoire'   => ["$annee-05-08", 'Victoire 1945'],
        'ascension'  => [$j(39), 'Ascension'],
        'pentecote'  => [$j(50), 'Lundi de Pentecôte'],
        'nationale'  => ["$annee-07-14", 'Fête nationale'],
        'assomption' => ["$annee-08-15", 'Assomption'],
        'toussaint'  => ["$annee-11-01", 'Toussaint'],
        'armistice'  => ["$annee-11-11", 'Armistice 1918'],
        'noel'       => ["$annee-12-25", 'Noël'],
    ];
    if ($alsace) {
        $l['vendredi_saint'] = [$j(-2), 'Vendredi saint (Alsace-Moselle)'];
        $l['saint_etienne']  = ["$annee-12-26", 'Saint-Étienne (Alsace-Moselle)'];
    }
    return $l;
}

/** Fériés légaux que la société ne compte pas (ex. lundi de Pentecôte travaillé : journée de solidarité). */
function feriesDesactives(): array {
    return array_values(array_filter(explode(',', getParam('feries_desactives', ''))));
}

/**
 * Tous les jours fériés d'une année : fériés légaux calculés (sauf désactivés) + jours ajoutés à la main
 * (ceux de l'année, et les « récurrents » reportés au même jour chaque année).
 * Les anciennes saisies manuelles d'un férié légal sont ignorées : il est géré automatiquement (et sa désactivation est respectée).
 * Renvoie [date => ['nom', 'source' => 'auto'|'manuel', 'cle' | 'id']], trié par date.
 */
function joursFeriesAnnee(int $annee): array {
    $res = [];
    $off = feriesDesactives();
    foreach (joursFeriesLegaux($annee, getParam('feries_alsace', '0') === '1') as $cle => [$date, $nom]) {
        if (!in_array($cle, $off, true)) $res[$date] = ['nom' => $nom, 'source' => 'auto', 'cle' => $cle];
    }
    $datesLegales = array_column(joursFeriesLegaux($annee, true), 0);
    try {
        $stmt = getDB()->prepare("SELECT id, date, nom, recurrent FROM jours_feries WHERE YEAR(date) = ? OR recurrent = 1 ORDER BY date");
        $stmt->execute([$annee]);
        foreach ($stmt->fetchAll() as $r) {
            $md = substr($r['date'], 5);
            if (!checkdate((int)substr($md, 0, 2), (int)substr($md, 3, 2), $annee)) continue;   // 29 février
            $date = "$annee-$md";
            if ((int)substr($r['date'], 0, 4) !== $annee && !(int)$r['recurrent']) continue;
            if (isset($res[$date]) || in_array($date, $datesLegales, true)) continue;
            $res[$date] = ['nom' => $r['nom'], 'source' => 'manuel', 'id' => (int)$r['id']];
        }
    } catch (PDOException $e) {}
    ksort($res);
    return $res;
}

function getJoursFeries(int $annee): array {
    static $cache = [];
    if (!isset($cache[$annee])) $cache[$annee] = array_keys(joursFeriesAnnee($annee));
    return $cache[$annee];
}

/**
 * Devis : remet les heures de chaque date dans les colonnes de son type de jour (normal, dimanche, férié, dimanche férié),
 * jour et nuit séparément, sans changer le total. Utile quand une date devient (ou cesse d'être) fériée après la saisie :
 * sinon ses heures resteraient dans une colonne grisée, perdues au prochain enregistrement.
 * $devisId : un seul devis, ou tous (null). Renvoie le nombre de lignes corrigées.
 */
function reclasserLignesDevis(?int $devisId = null): int {
    $db = getDB();
    try { ensureDevisSchema(); } catch (Throwable $e) {}   // colonnes « dimanche férié » ajoutées si besoin
    $sql = "SELECT dl.* FROM devis_lignes dl" . ($devisId ? " JOIN devis_profils dp ON dp.id = dl.profil_id WHERE dp.devis_id = " . (int)$devisId : '');
    try { $lignes = $db->query($sql)->fetchAll(); } catch (PDOException $e) { return 0; }
    $upd = $db->prepare("UPDATE devis_lignes SET h_jn=?, h_nn=?, h_jd=?, h_nd=?, h_jf=?, h_nf=?, h_jdf=?, h_ndf=? WHERE id=?");
    $n = 0;
    foreach ($lignes as $l) {
        $f = isFerie($l['date']); $d = isDimanche($l['date']);
        $jour = (float)$l['h_jn'] + (float)$l['h_jd'] + (float)$l['h_jf'] + (float)$l['h_jdf'];
        $nuit = (float)$l['h_nn'] + (float)$l['h_nd'] + (float)$l['h_nf'] + (float)$l['h_ndf'];
        $cible = ['h_jn' => 0.0, 'h_nn' => 0.0, 'h_jd' => 0.0, 'h_nd' => 0.0, 'h_jf' => 0.0, 'h_nf' => 0.0, 'h_jdf' => 0.0, 'h_ndf' => 0.0];
        [$cj, $cn] = $f && $d ? ['h_jdf', 'h_ndf'] : ($f ? ['h_jf', 'h_nf'] : ($d ? ['h_jd', 'h_nd'] : ['h_jn', 'h_nn']));
        $cible[$cj] = $jour; $cible[$cn] = $nuit;
        $change = false;
        foreach ($cible as $k => $v) if (abs((float)$l[$k] - $v) > 0.001) $change = true;
        if (!$change) continue;
        $upd->execute(array_merge(array_values($cible), [$l['id']]));
        $n++;
    }
    return $n;
}

/**
 * Recalcule les minutes par type (normal, nuit, dimanche, férié…) des lignes de planning d'une année
 * après un changement des jours fériés. Renvoie le nombre de lignes dont le calcul a changé.
 */
function recalculerHeuresAnnee(int $annee): int {
    $db = getDB();
    // Les lignes du 31/12 de l'année précédente peuvent déborder sur le 1er janvier
    $stmt = $db->prepare("SELECT id, date_travail, heure_debut, heure_fin, min_normal, min_nuit, min_dimanche, min_nuit_dimanche, min_ferie_normal, min_ferie_nuit
        FROM planning_lignes WHERE date_travail BETWEEN ? AND ?");
    $stmt->execute([($annee - 1) . '-12-31', $annee . '-12-31']);
    $upd = $db->prepare("UPDATE planning_lignes SET min_normal=?,min_nuit=?,min_dimanche=?,min_nuit_dimanche=?,min_ferie_normal=?,min_ferie_nuit=?,calcul_ok=1 WHERE id=?");
    $n = 0;
    foreach ($stmt->fetchAll() as $lig) {
        if (!$lig['heure_debut'] || !$lig['heure_fin']) continue;
        $m = calculerHeuresParType($lig['date_travail'], substr($lig['heure_debut'], 0, 5), substr($lig['heure_fin'], 0, 5));
        $nouv = [(int)$m['normal'], (int)$m['nuit'], (int)$m['dimanche'], (int)$m['nuit_dimanche'], (int)$m['ferie_normal'], (int)$m['ferie_nuit']];
        $anc = [(int)$lig['min_normal'], (int)$lig['min_nuit'], (int)$lig['min_dimanche'], (int)$lig['min_nuit_dimanche'], (int)$lig['min_ferie_normal'], (int)$lig['min_ferie_nuit']];
        if ($nouv === $anc) continue;
        $upd->execute(array_merge($nouv, [$lig['id']]));
        $n++;
    }
    return $n;
}

function isFerie(string $date): bool {
    $annee = (int)date('Y', strtotime($date));
    return in_array(date('Y-m-d', strtotime($date)), getJoursFeries($annee));
}

function isDimanche(string $date): bool {
    return date('N', strtotime($date)) == 7;
}

// ── Calcul des heures par type ───────────────────────────────────────────────
// Retourne un tableau de minutes par type pour une plage heure_debut→heure_fin
// sur une date donnée. Gère le dépassement de minuit.

function calculerHeuresParType(string $date, string $hDebut, string $hFin): array {
    $nuitDebut = getParam('nuit_debut', '21:00');
    $nuitFin   = getParam('nuit_fin',   '06:00');

    $result = [
        'normal'        => 0,
        'nuit'          => 0,
        'dimanche'      => 0,
        'nuit_dimanche' => 0,
        'ferie_normal'  => 0,
        'ferie_nuit'    => 0,
    ];

    // Décomposer la plage en segments par jour
    $segments = decouperParJour($date, $hDebut, $hFin);

    foreach ($segments as $seg) {
        $segDate  = $seg['date'];
        $segStart = $seg['debut'];   // minutes depuis minuit
        $segEnd   = $seg['fin'];     // minutes depuis minuit

        $ferie    = isFerie($segDate);
        $dimanche = isDimanche($segDate);

        $ndMin = timeToMinutes($nuitDebut);
        $nfMin = timeToMinutes($nuitFin);

        // Construire la liste des plages nuit pour ce jour
        // Nuit = [0, nfMin) et [ndMin, 1440)
        $nuitPlages = [
            ['debut' => 0,      'fin' => $nfMin],
            ['debut' => $ndMin, 'fin' => 1440],
        ];

        $totalMin = $segEnd - $segStart;

        // Calculer les minutes nuit dans ce segment
        $minNuit = 0;
        foreach ($nuitPlages as $np) {
            $ov = min($segEnd, $np['fin']) - max($segStart, $np['debut']);
            if ($ov > 0) $minNuit += $ov;
        }
        $minJour = $totalMin - $minNuit;

        if ($ferie && $dimanche) {
            $result['ferie_normal']   += $minJour;   // Férié annule dimanche (IDCC 1351)
            $result['ferie_nuit']     += $minNuit;
        } elseif ($ferie) {
            $result['ferie_normal']   += $minJour;
            $result['ferie_nuit']     += $minNuit;
        } elseif ($dimanche) {
            $result['dimanche']       += $minJour;
            $result['nuit_dimanche']  += $minNuit;
        } else {
            $result['normal']         += $minJour;
            $result['nuit']           += $minNuit;
        }
    }

    return $result;
}

function decouperParJour(string $date, string $hDebut, string $hFin): array {
    $segments  = [];
    $startMin  = timeToMinutes($hDebut);
    $endMin    = timeToMinutes($hFin);

    if ($endMin <= $startMin) {
        // Dépassement minuit
        $segments[] = ['date' => $date, 'debut' => $startMin, 'fin' => 1440];
        $lendemain  = date('Y-m-d', strtotime($date . ' +1 day'));
        $segments[] = ['date' => $lendemain, 'debut' => 0, 'fin' => $endMin];
    } else {
        $segments[] = ['date' => $date, 'debut' => $startMin, 'fin' => $endMin];
    }
    return $segments;
}

function timeToMinutes(string $time): int {
    [$h, $m] = explode(':', $time);
    return (int)$h * 60 + (int)$m;
}

function minutesToHeures(int $min): float {
    return round($min / 60, 2);
}

// ── Salaire ──────────────────────────────────────────────────────────────────

function getTauxHoraires(): array {
    static $taux = null;
    if ($taux === null) {
        $db   = getDB();
        $rows = $db->query("SELECT type_heure, taux FROM taux_horaires")->fetchAll();
        $taux = [];
        foreach ($rows as $r) $taux[$r['type_heure']] = (float)$r['taux'];
    }
    return $taux;
}

function calculerSalaire(array $minutesParType): float {
    $taux    = getTauxHoraires();
    $salaire = 0;
    foreach ($minutesParType as $type => $minutes) {
        $heures   = $minutes / 60;
        $tauxUnit = $taux[$type] ?? 0;
        $salaire += $heures * $tauxUnit;
    }
    return round($salaire, 2);
}

// ── Primes légales (IDCC 1351) ───────────────────────────────────────────────

function getPrimesConfig(): array {
    return [
        'panier_montant'    => (float)getParam('panier_montant',    '4.48'),
        'panier_min_heures' => (float)getParam('panier_min_heures', '6'),
        'prime_habillage'   => (float)getParam('prime_habillage',   '13.00'),
        'prime_entretien'   => (float)getParam('prime_entretien',   '8.78'),
    ];
}

// Calcule la paie complète (brut → net) pour un agent sur un mois.
// $nbVacationsPanier = nombre de shifts d'au moins panier_min_heures heures continues.
function calculerPaie(float $brut, int $nbVacationsPanier): array {
    $cotis   = calculerCotisations($brut);
    $primes  = getPrimesConfig();
    $panier  = round($nbVacationsPanier * $primes['panier_montant'], 2);
    $habill  = $primes['prime_habillage'];
    $entret  = $primes['prime_entretien'];
    return [
        'brut'           => $brut,
        'cotisations'    => $cotis['salarial'],
        'net_base'       => $cotis['net'],
        'panier'         => $panier,
        'habillage'      => $habill,
        'entretien'      => $entret,
        'total_primes'   => round($panier + $habill + $entret, 2),
        'net_total'      => round($cotis['net'] + $panier + $habill + $entret, 2),
        'cout_employeur' => $cotis['cout_employeur'],
        'cotis_detail'   => $cotis['detail'],
    ];
}

// ── Cotisations sociales ──────────────────────────────────────────────────────

function initCotisationsTable(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = getDB();
    $db->exec("CREATE TABLE IF NOT EXISTS cotisations_taux (
        id            INT AUTO_INCREMENT PRIMARY KEY,
        libelle       VARCHAR(100) NOT NULL,
        categorie     ENUM('secu_sociale','retraite','chomage','prevoyance','csg_crds','autres') DEFAULT 'autres',
        taux_salarial DECIMAL(6,3) NOT NULL DEFAULT 0.000,
        taux_patronal DECIMAL(6,3) NOT NULL DEFAULT 0.000,
        actif         TINYINT(1)   NOT NULL DEFAULT 1,
        ordre         INT          NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if ((int)$db->query("SELECT COUNT(*) FROM cotisations_taux")->fetchColumn() === 0) {
        $stmt = $db->prepare("INSERT INTO cotisations_taux (libelle,categorie,taux_salarial,taux_patronal,ordre) VALUES (?,?,?,?,?)");
        foreach ([
            ['Maladie / Maternité / Invalidité', 'secu_sociale', 0.000,  7.000,  1],
            ['Vieillesse plafonnée (SS)',         'secu_sociale', 6.900,  8.550,  2],
            ['Vieillesse déplafonnée (SS)',       'secu_sociale', 0.400,  1.900,  3],
            ['AT/MP',                             'secu_sociale', 0.000,  2.500,  4],
            ['Allocations familiales',            'secu_sociale', 0.000,  3.450,  5],
            ['Assurance chômage',                 'chomage',      2.400,  4.050,  6],
            ['AGIRC-ARRCO T1',                    'retraite',     3.150,  4.720,  7],
            ['CEG (complément retraite)',          'retraite',     0.860,  1.290,  8],
            ['CSG déductible',                    'csg_crds',     6.800,  0.000,  9],
            ['CSG non déductible + CRDS',         'csg_crds',     2.900,  0.000, 10],
            ['Prévoyance IDCC 1351',              'prevoyance',   0.500,  1.000, 11],
        ] as $d) $stmt->execute($d);
    }
}

function getCotisationsTaux(): array {
    static $cotis = null;
    if ($cotis === null) {
        initCotisationsTable();
        $cotis = getDB()->query(
            "SELECT * FROM cotisations_taux WHERE actif=1 ORDER BY ordre,id"
        )->fetchAll(PDO::FETCH_ASSOC);
    }
    return $cotis;
}

function calculerCotisations(float $brut): array {
    $lignes   = getCotisationsTaux();
    $totalSal = 0.0;
    $totalPat = 0.0;
    $detail   = [];
    foreach ($lignes as $c) {
        $mSal = round($brut * ((float)$c['taux_salarial'] / 100), 2);
        $mPat = round($brut * ((float)$c['taux_patronal'] / 100), 2);
        $totalSal += $mSal;
        $totalPat += $mPat;
        $detail[] = [
            'libelle'     => $c['libelle'],
            'categorie'   => $c['categorie'],
            'taux_sal'    => (float)$c['taux_salarial'],
            'taux_pat'    => (float)$c['taux_patronal'],
            'montant_sal' => $mSal,
            'montant_pat' => $mPat,
        ];
    }
    return [
        'brut'           => $brut,
        'salarial'       => round($totalSal, 2),
        'patronal'       => round($totalPat, 2),
        'net'            => round($brut - $totalSal, 2),
        'cout_employeur' => round($brut + $totalPat, 2),
        'detail'         => $detail,
    ];
}

// ── Upload ────────────────────────────────────────────────────────────────────

function uploadFichier(array $file, string $sousDossier, array $extAutorisees = ['pdf','jpg','jpeg','png']) {
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $extAutorisees)) return false;
    if ($file['size'] > 10 * 1024 * 1024) return false;

    $dossier = UPLOAD_PATH . '/' . $sousDossier;
    if (!is_dir($dossier)) mkdir($dossier, 0755, true);

    $nom = uniqid('', true) . '.' . $ext;
    if (move_uploaded_file($file['tmp_name'], $dossier . '/' . $nom)) {
        return $sousDossier . '/' . $nom;
    }
    return false;
}

// ── Utilitaires ───────────────────────────────────────────────────────────────

function h($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function formatHeureCourte(string $h): string {
    $parts = explode(':', $h);
    $heure = (int)($parts[0] ?? 0);
    $min   = (int)($parts[1] ?? 0);
    return sprintf('%02d', $heure) . 'h' . ($min !== 0 ? sprintf('%02d', $min) : '');
}

function formatDate(?string $date): string {
    if (!$date) return '—';
    return date('d/m/Y', strtotime($date));
}

function formatMois(int $mois, int $annee): string {
    $noms = ['','Janvier','Février','Mars','Avril','Mai','Juin',
             'Juillet','Août','Septembre','Octobre','Novembre','Décembre'];
    return $noms[$mois] . ' ' . $annee;
}

function generateToken(): string {
    return bin2hex(random_bytes(32));
}

/**
 * Calcule les heures de contrat applicables à un mois calendaire donné.
 * - Contrat au forfait mensuel (heures_unite='mois') : le "mois complet" est
 *   le taux mensuel brut du contrat ; le "mois prévu" est ce taux proratisé
 *   selon le nombre de jours du mois réellement couverts par le contrat.
 * - Contrat sur la période totale (heures_unite='periode') : on dérive un
 *   taux journalier moyen (total_heures_contrat / nb jours du contrat) pour
 *   obtenir les mêmes deux valeurs.
 * $contrat doit contenir : total_heures_contrat, heures_unite, date_debut, date_fin (Y-m-d).
 * Retourne ['periode'=>float, 'mois_complet'=>float, 'mois_prorata'=>float].
 */
function calculerHeuresContratMois(array $contrat, int $mois, int $annee): array {
    $totalHeures = (float)($contrat['total_heures_contrat'] ?? 0);
    $unite       = $contrat['heures_unite'] ?? 'periode';
    $dateDebut   = $contrat['date_debut'] ?? null;
    $dateFin     = $contrat['date_fin']   ?? null;

    $joursMois = (int)date('t', mktime(0, 0, 0, $mois, 1, $annee));
    $moisDebut = sprintf('%04d-%02d-01', $annee, $mois);
    $moisFin   = sprintf('%04d-%02d-%02d', $annee, $mois, $joursMois);

    $joursCouverts = 0;
    if ($dateDebut && $dateFin) {
        $ovDebut = max($dateDebut, $moisDebut);
        $ovFin   = min($dateFin, $moisFin);
        if ($ovDebut <= $ovFin) {
            $joursCouverts = (int)((strtotime($ovFin) - strtotime($ovDebut)) / 86400) + 1;
        }
    }

    if ($unite === 'mois') {
        $moisComplet = $totalHeures;
        $moisProrata = ($dateDebut && $dateFin) ? round($totalHeures * $joursCouverts / $joursMois, 2) : $totalHeures;
    } else {
        $joursContrat   = ($dateDebut && $dateFin) ? (int)((strtotime($dateFin) - strtotime($dateDebut)) / 86400) + 1 : 0;
        $tauxJournalier = $joursContrat > 0 ? $totalHeures / $joursContrat : 0;
        $moisComplet    = round($tauxJournalier * $joursMois, 2);
        $moisProrata    = round($tauxJournalier * $joursCouverts, 2);
    }

    return [
        'periode'      => $totalHeures,
        'mois_complet' => $moisComplet,
        'mois_prorata' => $moisProrata,
    ];
}

function flash(string $type, string $message): void {
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function getFlash(): array {
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function getNomMois(int $mois): string {
    $noms = ['','Janvier','Février','Mars','Avril','Mai','Juin',
             'Juillet','Août','Septembre','Octobre','Novembre','Décembre'];
    return $noms[$mois] ?? '';
}

/**
 * Vérifie la complétude contractuelle et légale d'un agent.
 * @param array $a           Ligne agents (SELECT *)
 * @param array $docTypes    Types de documents uploadés
 * @param array $documents   Lignes complètes agent_documents (pour les dates d'expiration)
 * @param array $ignoredKeys Clés d'alertes ignorées (agents.alertes_ignorees JSON)
 * @return array ['ok','errors','warnings','ignored','count','champs','docs']
 */
function agentCompletion(array $a, array $docTypes, array $documents = [], array $ignoredKeys = []): array {
    $errors   = [];
    $warnings = [];
    $ignored  = [];

    // Helper : ajoute l'alerte dans la bonne liste selon si elle est ignorée ou non
    $add = function(array $entry, string $bucket) use (&$errors, &$warnings, &$ignored, $ignoredKeys) {
        if (in_array($entry['key'], $ignoredKeys)) {
            $ignored[] = $entry;
        } elseif ($bucket === 'error') {
            $errors[] = $entry;
        } else {
            $warnings[] = $entry;
        }
    };

    // Index date_expiration par type de document
    $expByType = [];
    foreach ($documents as $doc) {
        if (!empty($doc['date_expiration'])) $expByType[$doc['type_document']] = $doc['date_expiration'];
    }

    // ── Identité contractuelle ────────────────────────────────────────────────
    foreach ([
        'nom'           => 'Nom',
        'prenom'        => 'Prénom',
        'date_naissance'=> 'Date de naissance',
        'lieu_naissance'=> 'Lieu de naissance',
        'num_secu'      => 'N° sécurité sociale',
        'adresse'       => 'Adresse',
        'cp'            => 'Code postal',
        'ville'         => 'Ville',
    ] as $k => $lbl) {
        if (empty($a[$k])) $add(['label'=>$lbl, 'icon'=>'fa-user', 'cat'=>'Identité', 'key'=>'champ_'.$k], 'error');
    }

    // ── CNAPS ────────────────────────────────────────────────────────────────
    if (empty($a['num_autorisation_cnaps'])) {
        $add(['label'=>'N° autorisation CNAPS manquant', 'icon'=>'fa-shield-halved', 'cat'=>'CNAPS', 'key'=>'cnaps_num'], 'error');
    }
    if (empty($a['date_expiration_cnaps'])) {
        $add(['label'=>'Date d\'expiration CNAPS manquante', 'icon'=>'fa-calendar-xmark', 'cat'=>'CNAPS', 'key'=>'cnaps_date'], 'error');
    } else {
        $expTs = strtotime($a['date_expiration_cnaps']);
        if ($expTs < time()) {
            $add(['label'=>'Autorisation CNAPS expirée le '.date('d/m/Y', $expTs), 'icon'=>'fa-circle-xmark', 'cat'=>'CNAPS', 'key'=>'cnaps_expire'], 'error');
        } elseif ($expTs < strtotime('+60 days')) {
            $add(['label'=>'CNAPS expire le '.date('d/m/Y', $expTs).' ('.ceil(($expTs-time())/86400).' j)', 'icon'=>'fa-hourglass-half', 'cat'=>'CNAPS', 'key'=>'cnaps_bientot'], 'warning');
        }
    }

    // ── Document d'identité (selon nationalité) ───────────────────────────────
    $nat = strtolower(trim($a['nationalite'] ?? ''));

    if ($nat === '') {
        $add(['label'=>'Nationalité non renseignée (détermine la pièce d\'identité requise)', 'icon'=>'fa-flag', 'cat'=>'Identité', 'key'=>'nat_manquante'], 'error');
    } elseif (str_contains($nat, 'fran')) {
        if (!in_array('piece_identite', $docTypes)) {
            $add(['label'=>"Carte d'identité manquante", 'icon'=>'fa-id-card', 'cat'=>'Documents', 'key'=>'doc_cni'], 'error');
        } elseif (isset($expByType['piece_identite'])) {
            $exp = strtotime($expByType['piece_identite']);
            if ($exp < time()) {
                $add(['label'=>"Carte d'identité expirée le ".date('d/m/Y',$exp), 'icon'=>'fa-id-card', 'cat'=>'Documents', 'key'=>'doc_cni_exp'], 'error');
            } elseif ($exp < strtotime('+60 days')) {
                $add(['label'=>"Carte d'identité expire le ".date('d/m/Y',$exp).' ('.ceil(($exp-time())/86400).' j)', 'icon'=>'fa-id-card', 'cat'=>'Documents', 'key'=>'doc_cni_soon'], 'warning');
            }
        }
    } else {
        if (!in_array('titre_sejour', $docTypes)) {
            $add(['label'=>'Carte de séjour manquante', 'icon'=>'fa-passport', 'cat'=>'Documents', 'key'=>'doc_sejour'], 'error');
        } elseif (isset($expByType['titre_sejour'])) {
            $exp = strtotime($expByType['titre_sejour']);
            if ($exp < time()) {
                $add(['label'=>'Carte de séjour expirée le '.date('d/m/Y',$exp), 'icon'=>'fa-passport', 'cat'=>'Documents', 'key'=>'doc_sejour_exp'], 'error');
            } elseif ($exp < strtotime('+60 days')) {
                $add(['label'=>'Carte de séjour expire le '.date('d/m/Y',$exp).' ('.ceil(($exp-time())/86400).' j)', 'icon'=>'fa-passport', 'cat'=>'Documents', 'key'=>'doc_sejour_soon'], 'warning');
            }
        }
    }

    // ── Autres documents contractuels ─────────────────────────────────────────
    if (!in_array('attestation_cnaps', $docTypes)) {
        $add(['label'=>'Attestation CNAPS manquante', 'icon'=>'fa-shield-halved', 'cat'=>'Documents', 'key'=>'doc_cnaps'], 'error');
    }
    if (!in_array('attestation_domicile', $docTypes)) {
        $add(['label'=>'Justificatif de domicile manquant', 'icon'=>'fa-house', 'cat'=>'Documents', 'key'=>'doc_domicile'], 'warning');
    } elseif (isset($expByType['attestation_domicile'])) {
        $exp = strtotime($expByType['attestation_domicile']);
        if ($exp < time()) {
            $add(['label'=>'Justificatif de domicile expiré le '.date('d/m/Y',$exp), 'icon'=>'fa-house', 'cat'=>'Documents', 'key'=>'doc_domicile_exp'], 'warning');
        } elseif ($exp < strtotime('+60 days')) {
            $add(['label'=>'Justificatif de domicile expire le '.date('d/m/Y',$exp).' ('.ceil(($exp-time())/86400).' j)', 'icon'=>'fa-house', 'cat'=>'Documents', 'key'=>'doc_domicile_soon'], 'warning');
        }
    }
    if (!in_array('carte_vitale', $docTypes)) {
        $add(['label'=>'Carte vitale manquante', 'icon'=>'fa-heart-pulse', 'cat'=>'Documents', 'key'=>'doc_vitale'], 'warning');
    }
    if (!in_array('rib', $docTypes)) {
        $add(['label'=>'RIB manquant', 'icon'=>'fa-building-columns', 'cat'=>'Documents', 'key'=>'doc_rib'], 'warning');
    }

    $count = count($errors) + count($warnings);
    return [
        'ok'       => $count === 0,
        'errors'   => $errors,
        'warnings' => $warnings,
        'ignored'  => $ignored,
        'count'    => $count,
        'champs'   => array_column(array_filter($errors, fn($e) => $e['cat'] === 'Identité'), 'label'),
        'docs'     => array_column(array_filter($errors, fn($e) => $e['cat'] === 'Documents'), 'label'),
    ];
}
