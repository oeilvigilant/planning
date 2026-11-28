<?php
/**
 * Visites guidées : textes des bulles d'aide, par page.
 * Usage dans une page : ptVisite('admin-sites');  (avant le pied de page)
 * « el » : sélecteur CSS, ou « sélecteur::texte » (élément contenant ce texte). Sans élément visible → bulle centrée.
 */

function ptVisiteEtapes(string $cle): array {
    $guide = ['el' => '.ovv-btn', 'titre' => 'Besoin d\'aide plus tard ?', 'texte' => 'Le bouton « Guide » relance cette visite à tout moment. Chaque page a la sienne.'];
    $v = [
        /* ===================== RESPONSABLE ===================== */
        'admin-accueil' => [
            ['titre' => 'Bienvenue dans OV Pointage', 'texte' => "L'outil a trois espaces :\n• vous, le responsable (ici) ;\n• les agents, sur leur téléphone ;\n• vos clients, sur un lien de consultation.\n\nCette visite vous montre où tout se trouve."],
            ['el' => '[data-visite="grp-suivi"]', 'titre' => 'Suivre l\'activité', 'texte' => 'Au quotidien : qui est en poste, la carte en direct, les pointages, les événements (incidents, SOS, main courante), les rondes et les rapports d\'heures.'],
            ['el' => '[data-visite="grp-gestion"]', 'titre' => 'Configurer', 'texte' => 'À faire au départ, puis de temps en temps : vos sites, vos agents, les accès de vos clients et les réglages.'],
            ['el' => '[data-visite="mise-en-route"]', 'titre' => 'Par où commencer', 'texte' => 'Suivez ces étapes dans l\'ordre. Chacune ouvre la bonne page et se coche toute seule quand c\'est fait.'],
            ['el' => '[data-visite="kpi"]', 'titre' => 'En un coup d\'œil', 'texte' => 'Agents en poste, pointages à vérifier (retards, hors zone…), agents équipés et sites positionnés. Cliquez sur un chiffre pour voir le détail.'],
            ['el' => '[data-visite="en-poste"]', 'titre' => 'En poste maintenant', 'texte' => 'La liste se met à jour toute seule chaque minute. Un badge rouge signale une anomalie (retard, hors zone…).'],
            ['el' => '[data-visite="supervision-btn"]', 'titre' => 'Supervision en direct', 'texte' => 'L\'écran de contrôle de tous vos sites actifs, à afficher sur un écran au mur.'],
            ['el' => '[data-visite="cloche"]', 'titre' => 'À traiter', 'texte' => 'La cloche rassemble tout ce qui demande votre action : SOS, poste non couvert, pointage refusé, incident, journée à valider. Elle se met à jour toute seule.'],
            ['opt' => true, 'el' => '#ptaPushBtn', 'titre' => 'Recevoir les alertes', 'texte' => 'Activez les alertes sur cet ordinateur ou votre téléphone : vous serez prévenu d\'un SOS ou d\'un poste non pris, même page fermée.'],
            ['el' => '[data-visite="lien-agent"]', 'titre' => 'L\'adresse des agents', 'texte' => 'C\'est l\'application que vos agents ouvrent sur leur téléphone. Le plus simple : les inviter depuis la page Agents, ils reçoivent un lien personnel.'],
            $guide,
        ],
        'admin-sites' => [
            ['titre' => 'Vos sites', 'texte' => 'Un site = un lieu où vos agents travaillent. C\'est là que l\'on règle la position GPS, les agents affectés, les rondes et les consignes.'],
            ['el' => 'a[href="mission.php"]', 'titre' => 'Créer un site', 'texte' => 'Donnez un nom, placez-le sur la carte, affectez les agents. Le pointage n\'est possible que sur un site où l\'agent est affecté.'],
            ['opt' => true, 'el' => 'a[href^="mission.php?id="]', 'titre' => 'Configurer un site', 'texte' => 'Ouvre la fiche du site : position, périmètre, agents, responsable à contacter, rondes et consignes.'],
            $guide,
        ],
        'admin-site' => [
            ['opt' => true, 'el' => '[data-visite="site-resume"]', 'titre' => 'Le site en un coup d\'œil', 'texte' => 'État de la mission, agents affectés, heures prévues par semaine et types d\'agents demandés.'],
            ['el' => 'h2::Site et client', 'titre' => '1. Le site', 'texte' => 'Nom du site et client concerné.'],
            ['el' => '[data-visite="mission-besoins"]', 'titre' => 'La mission et ses besoins', 'texte' => "Dates de la mission : les agents affectés ne peuvent pointer que pendant cette période.\nBesoins : par exemple « 2 ADS 24 h/24 » et « 1 Cynophile de 20h à 08h ». Ils servent à mesurer la couverture du site et la ponctualité."],
            ['el' => 'h2::Position du site', 'titre' => '2. La position', 'texte' => 'Tapez une adresse ou un nom de lieu, collez un lien Google Maps, ou cliquez sur la carte. Le périmètre (en mètres) définit la zone où le pointage est accepté sans alerte.'],
            ['el' => 'h2::Agents affectés', 'titre' => '3. Les agents', 'texte' => 'Cochez les agents qui travaillent ici. Seuls eux verront ce site dans leur application.'],
            ['el' => 'h2::Responsable à contacter', 'titre' => '4. Le contact', 'texte' => 'Le numéro que l\'agent appelle (ou contacte sur WhatsApp) depuis son application.'],
            ['el' => 'h2::Rondes', 'titre' => '5. Les rondes (facultatif)', 'texte' => 'Choisissez comment l\'agent prouve son passage : QR code à scanner, photo à chaque point, ou simple validation. Enregistrez, puis créez les points et imprimez les étiquettes QR.'],
            ['el' => 'h2::Travailleur isolé', 'titre' => '6. Travailleur isolé', 'texte' => 'Activez « Êtes-vous OK ? » : l\'agent seul confirme régulièrement qu\'il va bien. Sans réponse dans le délai, vous êtes alerté comme pour un SOS.'],
            ['el' => 'h2::Consignes', 'titre' => '7. Les consignes', 'texte' => 'Elles s\'affichent sur le téléphone de l\'agent en poste.'],
            ['el' => 'button.btn-pta.w-100', 'titre' => 'Enregistrer', 'texte' => 'N\'oubliez pas d\'enregistrer en bas de la page.'],
            $guide,
        ],
        'admin-points' => [
            ['el' => 'h2::Ajouter un point', 'titre' => 'Les points de ronde', 'texte' => 'Créez un point par endroit à contrôler (ex. « Portail nord », « Local technique »), avec une consigne si besoin.'],
            ['opt' => true, 'el' => 'a[href^="qr.php"]', 'titre' => 'Imprimer les étiquettes', 'texte' => 'Imprimez les QR codes et collez-les sur place. L\'agent les scanne avec le bouton « Faire ma ronde » de son application, ou avec l\'appareil photo du téléphone.'],
            $guide,
        ],
        'admin-agents' => [
            ['titre' => 'Vos agents', 'texte' => 'La liste de vos agents et l\'état de leur accès à l\'application.'],
            ['el' => 'a[href="inscriptions.php"]', 'titre' => 'Inviter des agents (le plus simple)', 'texte' => 'Créez un lien d\'inscription et envoyez-le par WhatsApp ou SMS : l\'agent remplit lui-même sa fiche, vous la validez.'],
            ['el' => 'a[href="agent.php"]', 'titre' => 'Ou créer l\'agent vous-même', 'texte' => 'Saisissez sa fiche et affectez-le à ses sites, puis envoyez-lui son lien personnel.'],
            ['opt' => true, 'el' => '[data-bs-target^="#lien-"]', 'titre' => 'Envoyer le lien personnel', 'texte' => 'Le lien permet à l\'agent de choisir son code PIN. Envoyez-le par WhatsApp, SMS ou e-mail.'],
            $guide,
        ],
        'admin-inscriptions' => [
            ['el' => 'h2::Nouveau lien', 'titre' => '1. Créer un lien', 'texte' => 'Un même lien peut servir à plusieurs agents. Vous pouvez limiter sa durée et le nombre d\'inscriptions.'],
            ['opt' => true, 'el' => '.pta-envoi', 'titre' => '2. L\'envoyer à un agent', 'texte' => 'Tapez son numéro, puis WhatsApp ou SMS : le message avec le lien est prêt, il reste à appuyer sur « Envoyer ».'],
            ['opt' => true, 'el' => 'h2::À valider', 'titre' => '3. Valider les inscriptions', 'texte' => 'Les agents inscrits attendent votre validation ici. Une fois validés, affectez-les à leurs sites.'],
            $guide,
        ],
        'admin-agent' => [
            ['el' => 'h2::Identité', 'titre' => 'La fiche de l\'agent', 'texte' => 'Nom, téléphone (utile pour lui envoyer son lien), e-mail.'],
            ['el' => 'h2::Sites affectés', 'titre' => 'Ses sites', 'texte' => 'Indispensable : un agent ne peut pointer que sur les sites cochés ici.'],
            $guide,
        ],
        'admin-carte' => [
            ['el' => '#ptaLive', 'titre' => 'La carte en direct', 'texte' => 'Chaque agent en poste apparaît à la position relevée lors de son pointage (il n\'y a pas de suivi en continu).'],
            ['el' => '#liveList', 'titre' => 'La liste', 'texte' => 'Agents en poste, SOS et incidents ouverts. Mise à jour automatique.'],
            $guide,
        ],
        'admin-pointages' => [
            ['el' => 'form.pta-card[method="get"]', 'titre' => 'Rechercher', 'texte' => 'Filtrez par période, agent, site ou statut. « À vérifier » regroupe les pointages en retard, hors zone ou incomplets.'],
            ['titre' => 'Corriger ou valider', 'texte' => 'Ouvrez un pointage pour corriger les heures retenues ou le valider. Chaque correction est tracée. Vous pouvez aussi ajouter un service oublié.'],
            $guide,
        ],
        'admin-evenements' => [
            ['el' => 'form.pta-card[method="get"]', 'titre' => 'Les événements', 'texte' => 'Incidents, SOS et main courante envoyés par les agents, avec photos et position. Filtrez par type, statut ou site.'],
            ['titre' => 'Traiter', 'texte' => 'Ouvrez un événement pour écrire la suite donnée, le clore, et choisir s\'il est visible par le client.'],
            $guide,
        ],
        'admin-rondes' => [
            ['el' => 'form.pta-card[method="get"]', 'titre' => 'Suivi des rondes', 'texte' => 'Choisissez un site et une période pour voir chaque passage : heure, agent, et si la position était dans la zone.'],
            ['opt' => true, 'el' => 'h2::Passages par point', 'titre' => 'Par point', 'texte' => 'Repérez d\'un coup d\'œil les points oubliés. Pour créer des points, allez dans Sites → Configurer → Rondes.'],
            $guide,
        ],
        'admin-rapports' => [
            ['el' => 'form.pta-card[method="get"]:not(#pdfH)', 'titre' => 'Les heures', 'texte' => 'Choisissez la période : les heures sont totalisées par site et par agent.'],
            ['opt' => true, 'el' => '[data-bs-target="#pdfH"]', 'titre' => 'Les PDF', 'texte' => 'Rapport client (prestations, événements) ou relevé d\'heures, à télécharger ou envoyer.'],
            $guide,
        ],
        'admin-supervision' => [
            ['el' => '[data-visite="sv-totaux"]', 'titre' => 'Supervision en direct', 'texte' => 'L\'écran de contrôle : il se met à jour tout seul toutes les 15 secondes. Idéal sur un écran au mur, en plein écran.'],
            ['opt' => true, 'el' => '.sv-site', 'titre' => 'Un bloc par site', 'texte' => "Rouge : alerte (SOS, poste non couvert, sans réponse…). Orange : à surveiller. Vert : tout va bien.\nPrésents / prévus, couverture du jour, agents en poste et ligne de la journée. Touchez une alerte pour l'ouvrir."],
            ['el' => '[data-visite="sv-fil"]', 'titre' => 'Le fil d\'activité', 'texte' => 'Prises et fins de service, incidents, main courante : les nouveautés arrivent en haut.'],
            ['el' => '[data-sv-son]', 'titre' => 'Son et plein écran', 'texte' => 'Activez le son pour un signal à chaque nouvelle alerte rouge, puis passez en plein écran.'],
            $guide,
        ],
        'admin-couverture' => [
            ['el' => '[data-visite="cv-legende"]', 'titre' => 'La couverture des sites', 'texte' => "Chaque journée est une ligne de 0 h à 24 h.\nVert : besoin couvert. Orange : partiellement. Rouge : personne alors qu'un agent était prévu.\nDessous, une barre par agent présent ; les ronds sont les événements (cliquez pour les ouvrir)."],
            ['opt' => true, 'el' => '.pta-onglets', 'titre' => 'Aujourd\'hui ou à valider', 'texte' => 'Vue de tous les sites en direct, ou les journées passées à vérifier.'],
            ['opt' => true, 'el' => '.cv-actions form', 'titre' => 'Valider une journée', 'texte' => 'Un oubli de pointage ? Corrigez d\'abord les pointages. Puis validez : votre client voit alors la journée et ses éventuels écarts, avec votre explication.'],
            $guide,
        ],
        'admin-qualite' => [
            ['el' => '[data-visite="q-filtre"]', 'titre' => 'La période', 'texte' => 'Choisissez les dates et, si besoin, un site. Les raccourcis donnent les 7 ou 30 derniers jours, ou le mois.'],
            ['el' => '[data-visite="q-indice"]', 'titre' => 'L\'indice qualité', 'texte' => 'Une note sur 100 qui résume la prestation : vert à partir de 90, orange à partir de 75. Idéal à montrer à vos clients.'],
            ['opt' => true, 'el' => '[data-visite="q-kpis"]', 'titre' => 'Le détail', 'texte' => 'Ponctualité, pointages sur place, rondes réalisées, réponses « Êtes-vous OK ? » et incidents traités.'],
            ['opt' => true, 'el' => '[data-visite="q-agents"]', 'titre' => 'Par agent', 'texte' => 'Les agents à accompagner apparaissent en premier.'],
            ['opt' => true, 'el' => '.btn-outline-secondary::Imprimer', 'titre' => 'À présenter', 'texte' => 'Imprimez ou enregistrez la page en PDF pour un point avec un client.'],
            $guide,
        ],
        'admin-demo' => [
            ['opt' => true, 'el' => '[data-visite="demo-contenu"]', 'titre' => 'Une démonstration en un clic', 'texte' => 'Des données fictives mais réalistes remplissent l\'outil : idéal pour présenter l\'application sans montrer vos vrais agents ni vos clients.'],
            ['opt' => true, 'el' => '[data-visite="demo-parcours"]', 'titre' => 'Le parcours', 'texte' => 'Suivez ces étapes pendant la présentation : chaque lien ouvre la bonne page.'],
            ['opt' => true, 'el' => '[data-visite="demo-liens"]', 'titre' => 'Côté client et côté agent', 'texte' => 'Ouvrez le portail client, et scannez le QR code avec votre téléphone pour montrer l\'application de l\'agent.'],
            $guide,
        ],
        'admin-clients' => [
            ['el' => 'h2::portail', 'titre' => 'Donner un accès à un client', 'texte' => 'Créez un portail : choisissez les sites visibles et ce que le client voit (heures, main courante, photos). Vous obtenez un lien à lui envoyer, sans mot de passe.'],
            ['titre' => 'Ce que voit le client', 'texte' => 'Les agents en poste sur ses sites, les heures, la main courante, et un rapport qu\'il peut signer en ligne. Vous pouvez couper l\'accès à tout moment.'],
            $guide,
        ],
        'admin-societe' => [
            ['el' => '[data-visite="identite"]', 'titre' => 'Votre identité', 'texte' => 'Nom affiché, logo et couleur : ils remplacent ceux de l\'outil sur l\'application des agents, le portail client et les rapports PDF. Les icônes de l\'application installée sont créées à partir du logo.'],
            ['el' => '[data-visite="apercu"]', 'titre' => 'Aperçu', 'texte' => 'Le rendu change en direct pendant que vous choisissez.'],
            ['el' => '[data-visite="coordonnees"]', 'titre' => 'Mentions légales', 'texte' => 'Raison sociale, adresse, SIRET et n° d\'autorisation CNAPS figurent en pied de chaque rapport et du portail client.'],
            $guide,
        ],
        'admin-parametres' => [
            ['el' => 'h2::Votre société', 'titre' => 'Votre société', 'texte' => 'Nom, logo, couleur et mentions légales se règlent dans la page « Ma société ».'],
            ['el' => 'h2::Tolérance', 'titre' => 'Les règles de pointage', 'texte' => 'Tolérance de retard, périmètre par défaut autour des sites, photo obligatoire ou non.'],
            ['el' => 'h2::Alertes', 'titre' => 'Alertes et rappels', 'texte' => 'Qui est prévenu, et quand (poste non pris, SOS…). Les rappels à l\'heure nécessitent la tâche planifiée décrite juste en dessous.'],
            $guide,
        ],

        /* ===================== AGENT ===================== */
        'agent-accueil' => [
            ['titre' => 'Bienvenue', 'texte' => 'Voici votre application de pointage. En 30 secondes, voyons comment l\'utiliser.'],
            ['opt' => true, 'el' => '[data-visite="aucune-mission"]', 'titre' => 'Pas de mission aujourd\'hui', 'texte' => 'Vous ne pouvez pointer que sur un site où vous êtes affecté, pendant sa mission. Une erreur ? Appelez votre responsable avec le bouton.'],
            ['opt' => true, 'el' => '[data-visite="choix-site"]', 'titre' => 'Étape 1 : votre site', 'texte' => 'Touchez le site où vous travaillez aujourd\'hui. L\'écran de pointage s\'ouvre ensuite.'],
            ['el' => '[data-pt-btn]', 'titre' => 'Prendre et finir son service', 'texte' => 'En arrivant, touchez « Prise de service ». En partant, « Fin de service ». L\'heure et votre position sont enregistrées automatiquement.'],
            ['el' => '[data-pt-gps]', 'titre' => 'Votre position', 'texte' => 'Autorisez la localisation quand le téléphone le demande. Sans réseau, le pointage est gardé et envoyé plus tard.'],
            ['el' => '.pt-actions', 'titre' => 'Contacter et signaler', 'texte' => 'Appelez votre responsable, écrivez-lui sur WhatsApp, signalez un incident avec photo ou notez une main courante.'],
            ['opt' => true, 'el' => 'a[href$="ronde.php"]', 'titre' => 'Votre ronde', 'texte' => 'Touchez « Faire ma ronde » puis scannez le QR code de chaque point.'],
            ['el' => '[data-pt-sos]', 'titre' => 'SOS', 'texte' => 'En cas de danger, maintenez le bouton 2 secondes : votre responsable est alerté immédiatement avec votre position.'],
            ['opt' => true, 'el' => '[data-pt-ok-info]', 'titre' => 'Êtes-vous OK ?', 'texte' => 'Sur ce site, l\'application vous demande régulièrement si tout va bien. Touchez « Je vais bien » avant l\'heure indiquée, sinon votre responsable est alerté.'],
            ['opt' => true, 'el' => '[data-pt-push]', 'titre' => 'Les rappels', 'texte' => 'Activez les notifications pour être prévenu avant votre prise de poste.'],
            ['opt' => true, 'el' => '[data-pt-install]', 'titre' => 'Installer l\'application', 'texte' => 'Ajoutez-la à votre écran d\'accueil pour l\'ouvrir comme une vraie application.'],
            $guide,
        ],
        'agent-ronde' => [
            ['el' => '.pt-total', 'titre' => 'Où en est la ronde', 'texte' => 'Le nombre de points faits sur le total.'],
            ['opt' => true, 'el' => '[data-scan]', 'titre' => 'Scanner un point', 'texte' => 'Touchez le bouton, autorisez la caméra, et visez le QR code collé sur place. Le passage s\'enregistre tout seul.'],
            ['opt' => true, 'el' => 'details', 'titre' => 'QR code abîmé ?', 'texte' => 'Tapez le code à 16 caractères inscrit sous l\'étiquette.'],
            ['opt' => true, 'el' => '[data-point]', 'titre' => 'Valider un point', 'texte' => 'Touchez le bouton du point une fois contrôlé (avec une photo si c\'est demandé).'],
            ['el' => 'h2::Points de contrôle', 'titre' => 'La liste des points', 'texte' => 'Un point vert est fait. Lisez la consigne sous chaque point.'],
            $guide,
        ],
        'agent-evenement' => [
            ['el' => '[data-pt-evenement]', 'titre' => 'Signaler', 'texte' => 'Choisissez le site et la catégorie, décrivez ce qui se passe, ajoutez des photos si possible, puis envoyez. Votre position est jointe automatiquement.'],
            ['opt' => true, 'el' => 'h2::Journal du site', 'titre' => 'Le journal du site', 'texte' => 'Ce qui a été noté sur le site ces dernières 24 heures, pour la passation entre agents.'],
            $guide,
        ],

        /* ===================== CLIENT ===================== */
        'client' => [
            ['titre' => 'Bienvenue sur votre espace', 'texte' => 'Suivez la prestation de sécurité sur vos sites, en temps réel. Cet espace est en lecture seule.'],
            ['el' => '.cl-tabs a[href*="v=direct"]', 'titre' => 'En direct', 'texte' => 'Les agents actuellement en poste sur vos sites, avec leur heure d\'arrivée.'],
            ['opt' => true, 'el' => '.cl-tabs a[href*="v=heures"]', 'titre' => 'Heures', 'texte' => 'Les heures réalisées sur la période de votre choix, par agent.'],
            ['el' => '.cl-tabs a[href*="v=couverture"]', 'titre' => 'Couverture', 'texte' => 'La présence des agents sur une ligne de temps, jour par jour, avec les événements. Le détail est affiché une fois la journée vérifiée par votre prestataire.'],
            ['opt' => true, 'el' => '.cl-tabs a[href*="v=evenements"]', 'titre' => 'Main courante', 'texte' => 'Les événements et observations notés par les agents.'],
            ['el' => '.cl-tabs a[href*="v=rapport"]', 'titre' => 'Rapport à signer', 'texte' => 'Le rapport de la période, que vous pouvez valider avec une signature en ligne et imprimer.'],
            $guide,
        ],
    ];
    return $v[$cle] ?? [];
}

/** Affiche les données de la visite et charge le moteur. $auto : démarre seule à la première visite. */
function ptVisite(string $cle, bool $auto = true): void {
    $etapes = ptVisiteEtapes($cle);
    if (!$etapes) return;
    echo '<script type="application/json" id="ov-visite" data-cle="' . h($cle) . '" data-auto="' . ($auto ? '1' : '0') . '">'
       . json_encode($etapes, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>'
       . '<script src="' . h(ptUrl('assets/visite.js')) . '?v=' . PT_ASSETS_V . '" defer></script>';
}
