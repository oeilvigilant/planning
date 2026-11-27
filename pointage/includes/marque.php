<?php
/**
 * Identité de la société qui exploite l'outil (marque blanche) : nom, logo, couleur, coordonnées.
 * Coordonnées : clés « entreprise_* » de la table parametres, partagées avec le planning quand il existe.
 * Logo : envoyé depuis admin/societe.php, décliné en icônes carrées dans uploads/marque/, servi par marque.php.
 */

/** Champs de la fiche société : clé parametres => [libellé, aide]. */
function ptSocieteChamps(): array {
    return [
        'entreprise_nom'      => ['Raison sociale', 'Telle qu\'elle figure sur le Kbis'],
        'entreprise_adresse'  => ['Adresse', ''],
        'entreprise_cp'       => ['Code postal', ''],
        'entreprise_ville'    => ['Ville', ''],
        'entreprise_siret'    => ['SIRET', '14 chiffres'],
        'entreprise_cnaps'    => ['N° d\'autorisation CNAPS', 'Mention obligatoire sur les documents d\'une société de sécurité privée'],
        'entreprise_tel'      => ['Téléphone', ''],
        'entreprise_email'    => ['E-mail', 'Contact affiché aux clients et sur les rapports'],
        'entreprise_site'     => ['Site internet', ''],
        'entreprise_slogan'   => ['Slogan', 'Affiché sous le nom sur les rapports'],
    ];
}

function ptSociete(): array {
    $s = ['marque' => ptMarque()];
    foreach (array_keys(ptSocieteChamps()) as $k) $s[substr($k, 11)] = trim(getParam($k, ''));
    $s['ville_cp'] = trim($s['cp'] . ' ' . $s['ville']);
    return $s;
}

/** Ligne de mentions légales (pied des rapports et du portail client). */
function ptSocieteMentions(): string {
    $s = ptSociete();
    $adr = trim($s['adresse'] . ($s['ville_cp'] !== '' ? ', ' . $s['ville_cp'] : ''), ', ');
    return implode(' · ', array_filter([
        $s['nom'] ?: $s['marque'], $adr,
        $s['siret'] !== '' ? 'SIRET ' . $s['siret'] : '',
        $s['cnaps'] !== '' ? 'Autorisation CNAPS ' . $s['cnaps'] : '',
        $s['tel'], $s['email'],
    ]));
}

/** Couleur d'accent de la marque (#rrggbb). */
function ptCouleur(): string {
    $c = strtolower(trim(getParam('pointage_couleur', '')));
    return preg_match('/^#[0-9a-f]{6}$/', $c) ? $c : '#c9a84c';
}

/** Teinte plus sombre de la couleur (survol des boutons). */
function ptCouleurSombre(float $f = 0.86): string {
    $c = ptCouleur(); $r = '#';
    for ($i = 1; $i < 7; $i += 2) $r .= str_pad(dechex((int)round(hexdec(substr($c, $i, 2)) * $f)), 2, '0', STR_PAD_LEFT);
    return $r;
}

/** Feuille de style qui applique la couleur de la marque aux trois espaces. */
function ptStyleMarque(): string {
    $c = ptCouleur(); $d = ptCouleurSombre();
    return "<style>:root{--pt-gold:$c;--pta-gold:$c;--cl-or:$c}.btn-pta:hover{background:$d}</style>";
}

function ptMarqueDir(): string {
    $dir = ptUploadsDir() . '/marque';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    return $dir;
}

/** Variantes du logo : nom => [fichier, taille carrée (0 = proportions d'origine), marge intérieure]. */
function ptLogoVariantes(): array {
    return [
        'logo'     => ['logo.png', 0, 0],
        '192'      => ['icon-192.png', 192, 0.08],
        '512'      => ['icon-512.png', 512, 0.08],
        'maskable' => ['icon-maskable-512.png', 512, 0.2],
        'apple'    => ['apple-touch-icon.png', 180, 0.1],
    ];
}

function ptLogoPerso(): bool {
    return getParam('pointage_logo_v', '') !== '' && is_file(ptMarqueDir() . '/logo.png');
}

/** URL du logo ou d'une icône ; l'icône par défaut de l'outil si aucun logo n'a été envoyé. */
function ptLogoUrl(string $variante = '192'): string {
    if (ptLogoPerso()) return ptUrl('marque.php?f=' . $variante . '&v=' . rawurlencode(getParam('pointage_logo_v', '')));
    $def = ['logo' => 'icon-512.png', '192' => 'icon-192.png', '512' => 'icon-512.png', 'maskable' => 'icon-maskable-512.png', 'apple' => 'apple-touch-icon.png'];
    return ptUrl('assets/icons/' . ($def[$variante] ?? 'icon-192.png'));
}

/** Logo en data URI pour les PDF (Dompdf). */
function ptLogoDataUri(): string {
    $f = ptLogoPerso() ? ptMarqueDir() . '/logo.png' : dirname(__DIR__) . '/assets/icons/icon-192.png';
    return is_file($f) ? 'data:image/png;base64,' . base64_encode((string)file_get_contents($f)) : '';
}

/**
 * Enregistre un logo envoyé (PNG, JPEG ou WebP, 4 Mo max) et génère les icônes.
 * Renvoie '' si tout va bien, sinon le message d'erreur.
 */
function ptEnregistrerLogo(array $file): string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return 'Le fichier n\'a pas pu être envoyé.';
    if ($file['size'] > 4 * 1024 * 1024) return 'Logo trop lourd (4 Mo maximum).';
    if (!function_exists('imagecreatefromstring')) return 'Le serveur ne sait pas traiter les images (extension GD absente).';
    $bin = (string)file_get_contents($file['tmp_name']);
    $info = @getimagesizefromstring($bin);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) return 'Format non reconnu : envoyez un PNG, un JPEG ou un WebP.';
    $src = @imagecreatefromstring($bin);
    if (!$src) return 'Image illisible.';
    $w = imagesx($src); $h = imagesy($src);
    if ($w < 64 || $h < 64) return 'Logo trop petit (64 × 64 pixels minimum).';
    $dir = ptMarqueDir();
    foreach (ptLogoVariantes() as [$nom, $taille, $marge]) {
        if ($taille === 0) {                                     // logo d'origine (transparence gardée), 800 px max
            $r = min(1, 800 / max($w, $h)); $cw = (int)round($w * $r); $ch = (int)round($h * $r);
            $dst = imagecreatetruecolor($cw, $ch);
            imagealphablending($dst, false); imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $cw, $ch, $w, $h);
        } else {                                                 // icône carrée sur fond blanc, logo centré
            $dst = imagecreatetruecolor($taille, $taille);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
            imagealphablending($dst, true);
            $zone = $taille * (1 - 2 * $marge); $r = min($zone / $w, $zone / $h);
            $cw = (int)round($w * $r); $ch = (int)round($h * $r);
            imagecopyresampled($dst, $src, (int)(($taille - $cw) / 2), (int)(($taille - $ch) / 2), 0, 0, $cw, $ch, $w, $h);
        }
        imagepng($dst, $dir . '/' . $nom, 6);
        imagedestroy($dst);
    }
    imagedestroy($src);
    setParam('pointage_logo_v', (string)time());
    return '';
}

function ptSupprimerLogo(): void {
    foreach (ptLogoVariantes() as [$nom]) @unlink(ptMarqueDir() . '/' . $nom);
    setParam('pointage_logo_v', '');
}
