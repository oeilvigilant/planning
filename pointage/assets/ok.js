/* OV Pointage — « Êtes-vous OK ? » (travailleur isolé) : interroge le serveur toutes les 30 s pendant le service,
 * affiche la demande avec un compte à rebours, envoie la réponse (avec la position si possible). */
(function () {
    'use strict';
    var box = document.querySelector('[data-pt-ok]');
    if (!box) return;
    var API = box.getAttribute('data-api');
    var info = document.querySelector('[data-pt-ok-info]');
    var texte = box.querySelector('[data-ok-texte]'), statusEl = box.querySelector('[data-ok-status]');
    var etat = null, finCompte = 0, dejaVibre = {};

    function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
    function compte() {
        if (!etat || !etat.attente) return;
        var r = Math.max(0, Math.round((finCompte - Date.now()) / 1000));
        if (etat.alerte || r === 0) {
            texte.innerHTML = '<strong>Votre responsable a été alerté.</strong> Répondez pour le rassurer.';
            box.classList.add('alerte');
        } else {
            texte.innerHTML = 'Répondez avant <strong>' + esc(etat.echeance) + '</strong> · reste ' + Math.floor(r / 60) + ' min ' + ('0' + r % 60).slice(-2) + ' s';
            box.classList.remove('alerte');
        }
    }
    function afficher(e) {
        etat = e;
        if (!e || !e.actif) { box.hidden = true; if (info) info.hidden = true; return; }
        if (e.attente) {
            finCompte = Date.now() + (e.reste_s || 0) * 1000;
            box.hidden = false; if (info) info.hidden = true;
            if (!dejaVibre[e.id]) {
                dejaVibre[e.id] = true;
                if (navigator.vibrate) navigator.vibrate([400, 200, 400, 200, 400]);
                box.scrollIntoView({ block: 'center', behavior: 'smooth' });
            }
            compte();
        } else {
            box.hidden = true;
            if (info) { info.hidden = false; info.innerHTML = '<i class="fa fa-user-shield"></i> Contrôle « Êtes-vous OK ? » actif · prochaine demande vers ' + esc(e.prochain); }
        }
    }
    function lire() {
        if (document.hidden) return;
        fetch(API, { credentials: 'same-origin', headers: { 'X-OV-Pointage': '1' } })
            .then(function (r) { return r.json(); }).then(function (e) { if (e && e.ok !== false) afficher(e); })
            .catch(function () {});
    }
    function position() {
        if (!(window.OVPT && OVPT.position)) return Promise.resolve(null);
        return Promise.race([OVPT.position().catch(function () { return null; }), new Promise(function (r) { setTimeout(function () { r(null); }, 4000); })]);
    }
    function repondre(rep) {
        box.querySelectorAll('[data-ok-rep]').forEach(function (b) { b.disabled = true; });
        statusEl.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Envoi…';
        statusEl.style.color = '';
        position().then(function (c) {
            var p = { reponse: rep };
            if (c) { p.lat = c.lat; p.lng = c.lng; p.precision = c.precision; }
            return fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-OV-Pointage': '1' }, body: JSON.stringify(p) })
                .then(function (r) { return r.json(); });
        }).then(function (res) {
            statusEl.innerHTML = esc(res.message || '');
            statusEl.style.color = res.ok ? '#16a34a' : '#dc2626';
            if (res.ok) setTimeout(function () { statusEl.innerHTML = ''; lire(); }, 2500);
        }).catch(function () {
            statusEl.innerHTML = 'Pas de réseau : réessayez, ou appelez votre responsable.';
            statusEl.style.color = '#dc2626';
        }).then(function () { box.querySelectorAll('[data-ok-rep]').forEach(function (b) { b.disabled = false; }); });
    }
    box.querySelector('[data-ok-rep="ok"]').addEventListener('click', function () { repondre('ok'); });
    // « Besoin d'aide » : un second appui confirme (évite une alerte par erreur)
    var aide = box.querySelector('[data-ok-rep="aide"]'), arme = null, libAide = aide.innerHTML;
    aide.addEventListener('click', function () {
        if (arme) { clearTimeout(arme); arme = null; aide.innerHTML = libAide; repondre('aide'); return; }
        aide.innerHTML = '<i class="fa fa-bell"></i> Touchez encore pour alerter';
        arme = setTimeout(function () { arme = null; aide.innerHTML = libAide; }, 4000);
    });
    document.addEventListener('visibilitychange', function () { if (!document.hidden) lire(); });
    setInterval(compte, 1000);
    setInterval(lire, 30000);
    lire();
})();
