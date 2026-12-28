// OV-Gestion — JS global

// Confirmation avant suppression
document.addEventListener('click', function(e) {
    const btn = e.target.closest('[data-confirm]');
    if (btn) {
        const msg = btn.dataset.confirm || 'Confirmer cette action ?';
        if (!confirm(msg)) e.preventDefault();
    }
});

// Prévisualisation photo agent
function previewPhoto(input, previewId) {
    if (input.files && input.files[0]) {
        const reader = new FileReader();
        reader.onload = e => {
            const el = document.getElementById(previewId);
            if (el) el.src = e.target.result;
        };
        reader.readAsDataURL(input.files[0]);
    }
}

// Formatage automatique N° Sécurité Sociale
document.addEventListener('input', function(e) {
    if (e.target.matches('[data-format="secu"]')) {
        let v = e.target.value.replace(/\s/g, '').replace(/[^0-9]/g, '');
        e.target.value = v.match(/.{1,1}/g)?.join('').replace(/(.{1})(.{2})(.{2})(.{2})(.{3})(.{3})(.{2})/, '$1 $2 $3 $4 $5 $6 $7') ?? v;
    }
});

// Planning : met à jour le tableau après une saisie, sans recharger la page.
// On relit la page et on ne remplace que #planningZone : totaux et couverture
// restent calculés par le serveur. Au moindre doute, rechargement classique.
let planningMaj = 0;
function rafraichirPlanning(agentId, date) {
    const zone = document.getElementById('planningZone');
    if (!zone) { location.reload(); return; }
    const trouverCase = () => agentId && date
        ? zone.querySelector('td[data-agent="' + agentId + '"][data-date="' + date + '"]') : null;
    // Colonnes affichées + versions du planning : si elles changent, le reste de la page est périmé
    const colonnes = z => [...new Set([...z.querySelectorAll('td[data-date]')]
        .map(td => td.dataset.date + ':' + td.dataset.version))].sort().join();
    trouverCase()?.classList.add('cell-saving');
    const numero = ++planningMaj;
    fetch(location.href, {cache: 'no-store'})
        .then(r => { if (!r.ok) throw new Error(r.status); return r.text(); })
        .then(html => {
            if (numero !== planningMaj) return; // une saisie plus récente va rafraîchir
            const neuf = new DOMParser().parseFromString(html, 'text/html').getElementById('planningZone');
            if (!neuf || !colonnes(neuf) || colonnes(neuf) !== colonnes(zone)) { location.reload(); return; }
            const avant = zone.querySelector('.planning-scroll');
            const x = avant ? avant.scrollLeft : 0, y = avant ? avant.scrollTop : 0;
            zone.innerHTML = neuf.innerHTML;
            const apres = zone.querySelector('.planning-scroll');
            if (apres) { apres.scrollLeft = x; apres.scrollTop = y; }
            trouverCase()?.classList.add('cell-saved');
        })
        .catch(() => { if (numero === planningMaj) location.reload(); });
}
