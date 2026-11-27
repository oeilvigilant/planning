<?php
/** Ma société : nom affiché, logo, couleur et coordonnées légales (marque blanche). */
require_once __DIR__ . '/_init.php';
ptRequireAdmin('view');

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    ptRequireAdmin('edit');
    if (!ptCsrfCheck()) $errors[] = 'Session expirée, réessayez.';
    $action = (string)($_POST['action'] ?? 'enregistrer');

    if (!$errors && $action === 'supprimer_logo') {
        ptSupprimerLogo();
        ptFlash('success', 'Logo retiré : l\'icône par défaut est de nouveau utilisée.');
        ptRedirect('admin/societe.php');
    }

    $vals = [];
    foreach (array_keys(ptSocieteChamps()) as $k) $vals[$k] = mb_substr(trim((string)($_POST[$k] ?? '')), 0, 200);
    $vals['entreprise_siret'] = preg_replace('/\s+/', '', $vals['entreprise_siret']);
    if ($vals['entreprise_siret'] !== '' && !preg_match('/^\d{14}$/', $vals['entreprise_siret'])) $errors[] = 'Le SIRET doit comporter 14 chiffres.';
    if ($vals['entreprise_email'] !== '' && !filter_var($vals['entreprise_email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'E-mail de la société invalide.';
    if ($vals['entreprise_tel'] !== '' && !preg_match('/^[\d\s+().-]{6,25}$/', $vals['entreprise_tel'])) $errors[] = 'Téléphone de la société invalide.';
    if ($vals['entreprise_site'] !== '' && !preg_match('#^https?://#i', $vals['entreprise_site'])) $vals['entreprise_site'] = 'https://' . $vals['entreprise_site'];
    $couleur = strtolower(trim((string)($_POST['couleur'] ?? '')));
    if (!preg_match('/^#[0-9a-f]{6}$/', $couleur)) $errors[] = 'Couleur invalide.';
    $marque = mb_substr(trim((string)($_POST['marque'] ?? '')), 0, 80);

    if (!$errors && !empty($_FILES['logo']['name'])) {
        $err = ptEnregistrerLogo($_FILES['logo']);
        if ($err !== '') $errors[] = $err;
    }
    if (!$errors) {
        foreach ($vals as $k => $v) setParam($k, $v);
        setParam('pointage_marque', $marque);
        setParam('pointage_couleur', $couleur);
        ptFlash('success', 'Votre société est enregistrée : nom, logo et couleur sont appliqués à l\'application des agents, au portail client et aux rapports.');
        ptRedirect('admin/societe.php');
    }
}

$s = ptSociete();
$couleurs = ['#c9a84c' => 'Or', '#2563eb' => 'Bleu', '#16a34a' => 'Vert', '#dc2626' => 'Rouge', '#7c3aed' => 'Violet', '#ea580c' => 'Orange', '#0891b2' => 'Turquoise'];

ptAdminHead('Ma société', 'societe');
?>
<div class="pta-title"><div><h1>Ma société</h1>
    <div class="text-muted small">Votre identité sur l'application des agents, le portail client, les messages et les rapports PDF.</div></div></div>
<?php foreach ($errors as $e): ?><div class="alert alert-danger"><?= h($e) ?></div><?php endforeach; ?>

<form method="post" enctype="multipart/form-data" class="row g-3" id="fSociete">
    <?= ptCsrfField() ?>
    <div class="col-lg-5">
        <div class="pta-card" data-visite="identite">
            <h2><i class="fa fa-palette me-1 text-warning"></i> Identité visuelle</h2>
            <label class="form-label small fw-semibold" for="marque">Nom affiché</label>
            <input class="form-control" id="marque" name="marque" maxlength="80" value="<?= h(getParam('pointage_marque', '')) ?>" placeholder="<?= h($s['nom'] ?: 'Nom de votre société') ?>">
            <div class="small text-muted mt-1 mb-3">Nom court vu par les agents et les clients. Vide = raison sociale.</div>

            <label class="form-label small fw-semibold" for="logo">Logo</label>
            <div class="d-flex align-items-center gap-3 mb-1">
                <img src="<?= h(ptLogoUrl('logo')) ?>" alt="Logo actuel" style="max-width:110px;max-height:70px;border-radius:8px;background:#f5f6f8;padding:4px" data-apercu-logo>
                <input class="form-control" type="file" id="logo" name="logo" accept="image/png,image/jpeg,image/webp">
            </div>
            <div class="small text-muted">PNG (fond transparent idéal), JPEG ou WebP, 4 Mo max. Les icônes de l'application installée sont créées automatiquement.</div>
            <?php if (ptLogoPerso()): ?>
                <button class="btn btn-link btn-sm text-danger px-0" name="action" value="supprimer_logo" formnovalidate onclick="return confirm('Retirer le logo ?')"><i class="fa fa-trash me-1"></i>Retirer le logo</button>
            <?php endif; ?>

            <label class="form-label small fw-semibold mt-3 d-block">Couleur principale</label>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <?php foreach ($couleurs as $hex => $lib): ?>
                    <button type="button" class="btn p-0 rounded-circle border" style="width:30px;height:30px;background:<?= $hex ?>" title="<?= h($lib) ?>" data-couleur="<?= $hex ?>"></button>
                <?php endforeach; ?>
                <input type="color" class="form-control form-control-color" name="couleur" id="couleur" value="<?= h(ptCouleur()) ?>" title="Autre couleur">
            </div>
            <div class="small text-muted mt-1">Boutons, menus, liens du portail client et rapports.</div>
        </div>

        <div class="pta-card" data-visite="apercu">
            <h2><i class="fa fa-eye me-1 text-warning"></i> Aperçu</h2>
            <div class="rounded-3 p-3" style="background:#0d1520;color:#fff;border-bottom:3px solid var(--apercu)" data-apercu>
                <div class="d-flex align-items-center gap-2">
                    <img src="<?= h(ptLogoUrl('192')) ?>" alt="" style="width:40px;height:40px;border-radius:10px" data-apercu-logo>
                    <div><div class="fw-bold" style="color:var(--apercu);letter-spacing:1px" data-apercu-nom><?= h(mb_strtoupper($s['marque'])) ?></div><div class="small text-white-50">Pointage terrain</div></div>
                </div>
                <div class="mt-3 rounded-3 text-center fw-bold py-2" style="background:var(--apercu);color:#0d1520">Prise de service</div>
            </div>
            <div class="small text-muted mt-2">Ce que voient vos agents sur leur téléphone.</div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="pta-card" data-visite="coordonnees">
            <h2><i class="fa fa-building me-1 text-warning"></i> Coordonnées et mentions légales</h2>
            <div class="row g-2">
                <?php foreach (ptSocieteChamps() as $k => [$lib, $aide]):
                    $col = $k === 'entreprise_cp' ? 'col-md-4' : ($k === 'entreprise_ville' ? 'col-md-8' : (in_array($k, ['entreprise_adresse', 'entreprise_slogan', 'entreprise_cnaps'], true) ? 'col-12' : 'col-md-6')); ?>
                    <div class="<?= $col ?>">
                        <label class="form-label small fw-semibold mb-1" for="<?= $k ?>"><?= h($lib) ?></label>
                        <input class="form-control" id="<?= $k ?>" name="<?= $k ?>" value="<?= h(getParam($k, '')) ?>" maxlength="200"
                               <?= $k === 'entreprise_email' ? 'type="email"' : '' ?> <?= $k === 'entreprise_siret' ? 'inputmode="numeric"' : '' ?>>
                        <?php if ($aide): ?><div class="small text-muted"><?= h($aide) ?></div><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="small text-muted mt-3"><i class="fa fa-circle-info me-1"></i>Ces informations figurent en pied des rapports PDF et du portail client<?= ptHasPlanning() ? ', et sont partagées avec le planning' : '' ?>.</div>
            <?php $ment = ptSocieteMentions(); if ($ment !== ''): ?><div class="pta-link-box mt-2"><?= h($ment) ?></div><?php endif; ?>
        </div>
        <button class="btn btn-pta w-100 py-2"><i class="fa fa-check me-1"></i>Enregistrer</button>
    </div>
</form>
<?php
ptVisite('admin-societe');
ptAdminFoot(<<<'HTML'
<script>
(function () {
    var c = document.getElementById('couleur'), ap = document.querySelector('[data-apercu]').parentNode;
    function maj() { ap.style.setProperty('--apercu', c.value); }
    c.addEventListener('input', maj); maj();
    document.querySelectorAll('[data-couleur]').forEach(function (b) { b.onclick = function () { c.value = b.getAttribute('data-couleur'); maj(); }; });
    document.getElementById('marque').addEventListener('input', function () {
        document.querySelector('[data-apercu-nom]').textContent = (this.value || this.placeholder).toUpperCase();
    });
    document.getElementById('logo').addEventListener('change', function () {
        var f = this.files && this.files[0]; if (!f) return;
        var u = URL.createObjectURL(f);
        document.querySelectorAll('[data-apercu-logo]').forEach(function (i) { i.src = u; });
    });
})();
</script>
HTML);
