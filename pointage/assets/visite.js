/* OV Pointage — visite guidée (bulles d'aide pas à pas), commune aux espaces agent, responsable et client.
 * Données : <script type="application/json" id="ov-visite" data-cle="…" data-auto="1">[{el, titre, texte}]</script>
 * « el » : sélecteur CSS, ou « sélecteur::texte » (premier élément dont le texte contient « texte »).
 * Une étape dont l'élément est absent ou caché s'affiche au centre de l'écran. */
(function () {
    'use strict';
    var src = document.getElementById('ov-visite');
    if (!src) return;
    var etapes;
    try { etapes = JSON.parse(src.textContent || '[]'); } catch (e) { return; }
    if (!etapes.length) return;
    var CLE = 'ovpt_visite_' + (src.getAttribute('data-cle') || 'x');

    var css = ''
        + '.ovv-voile{position:fixed;inset:0;z-index:2000;background:transparent}'
        + '.ovv-spot{position:fixed;z-index:2001;border-radius:12px;box-shadow:0 0 0 9999px rgba(8,12,20,.62);transition:all .25s ease;pointer-events:none;outline:2px solid #c9a84c;outline-offset:2px}'
        + '.ovv-spot.centre{width:0!important;height:0!important;left:50%!important;top:50%!important;outline:0}'
        + '.ovv-bulle{position:fixed;z-index:2002;width:340px;max-width:calc(100vw - 32px);background:#fff;color:#1a2332;border-radius:14px;padding:16px 16px 12px;box-shadow:0 18px 40px rgba(0,0,0,.35);font:15px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;transition:top .25s ease,left .25s ease}'
        + '.ovv-bulle h3{font-size:1.02rem;font-weight:700;margin:0 0 6px;color:#0d1520}'
        + '.ovv-bulle p{margin:0 0 4px;color:#374151;white-space:pre-line}'
        + '.ovv-pied{display:flex;align-items:center;gap:8px;margin-top:12px}'
        + '.ovv-pied .n{font-size:.78rem;color:#6b7280;margin-right:auto}'
        + '.ovv-pied button{border:0;border-radius:9px;padding:8px 13px;font-weight:600;font-size:.88rem;cursor:pointer}'
        + '.ovv-pass{background:none;color:#6b7280;padding-left:0!important}'
        + '.ovv-prec{background:#eef0f4;color:#1a2332}'
        + '.ovv-suiv{background:#c9a84c;color:#0d1520}'
        + '.ovv-barre{height:3px;background:#eef0f4;border-radius:3px;margin-bottom:10px;overflow:hidden}'
        + '.ovv-barre i{display:block;height:100%;background:#c9a84c;transition:width .25s}'
        + '.ovv-btn{position:fixed;left:14px;bottom:calc(14px + env(safe-area-inset-bottom,0px));z-index:1040;display:flex;align-items:center;gap:6px;border-radius:22px;padding:9px 14px;background:#0d1520;color:#fff;font:600 .85rem system-ui,sans-serif;box-shadow:0 6px 16px rgba(0,0,0,.3);border:1px solid #c9a84c;cursor:pointer}'
        + '.ovv-btn i{color:#c9a84c}'
        + 'body.pt-body{padding-bottom:calc(env(safe-area-inset-bottom,0px) + 72px)!important}.pta-main{padding-bottom:72px!important}'
        + '@media print{.ovv-btn,.ovv-voile,.ovv-spot,.ovv-bulle{display:none!important}}';
    var st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);

    function lire() { try { return localStorage.getItem(CLE); } catch (e) { return 'x'; } }
    function marquer() { try { localStorage.setItem(CLE, '1'); } catch (e) {} }

    function trouver(sel) {
        if (!sel) return null;
        var txt = null, i = sel.indexOf('::');
        if (i > -1) { txt = sel.slice(i + 2).toLowerCase(); sel = sel.slice(0, i); }
        var els;
        try { els = document.querySelectorAll(sel); } catch (e) { return null; }
        for (var k = 0; k < els.length; k++) {
            var el = els[k], r = el.getBoundingClientRect();
            if (!r.width && !r.height) continue;            // caché
            if (txt && (el.textContent || '').toLowerCase().indexOf(txt) === -1) continue;
            return el;
        }
        return null;
    }

    var voile, spot, bulle, idx = 0, cible = null;
    function fermer() {
        [voile, spot, bulle].forEach(function (x) { if (x && x.parentNode) x.parentNode.removeChild(x); });
        voile = spot = bulle = null; cible = null;
        window.removeEventListener('resize', placer); window.removeEventListener('scroll', placer, true);
        document.removeEventListener('keydown', clavier);
        marquer();
    }
    function clavier(e) {
        if (e.key === 'Escape') fermer();
        else if (e.key === 'ArrowRight') aller(idx + 1);
        else if (e.key === 'ArrowLeft') aller(idx - 1);
    }
    function placer() {
        if (!bulle) return;
        var vw = window.innerWidth, vh = window.innerHeight, bw = bulle.offsetWidth, bh = bulle.offsetHeight, m = 16;
        if (!cible) {
            spot.className = 'ovv-spot centre';
            bulle.style.left = Math.max(m, (vw - bw) / 2) + 'px';
            bulle.style.top = Math.max(m, (vh - bh) / 2) + 'px';
            return;
        }
        var r = cible.getBoundingClientRect(), pad = 6;
        spot.className = 'ovv-spot';
        spot.style.left = (r.left - pad) + 'px'; spot.style.top = (r.top - pad) + 'px';
        spot.style.width = (r.width + pad * 2) + 'px'; spot.style.height = (r.height + pad * 2) + 'px';
        var top;
        if (r.bottom + pad + 12 + bh <= vh - m) top = r.bottom + pad + 12;         // dessous
        else if (r.top - pad - 12 - bh >= m) top = r.top - pad - 12 - bh;          // dessus
        else top = Math.max(m, vh - bh - m);                                       // en bas de l'écran
        var left = Math.min(Math.max(m, r.left + r.width / 2 - bw / 2), vw - bw - m);
        bulle.style.top = top + 'px'; bulle.style.left = Math.max(m, left) + 'px';
    }
    function aller(i) {
        if (i < 0 || !bulle) return;
        if (i >= etapes.length) { fermer(); return; }
        idx = i;
        var e = etapes[i];
        cible = trouver(e.el);
        var dernier = i === etapes.length - 1;
        bulle.innerHTML = '<div class="ovv-barre"><i style="width:' + Math.round((i + 1) * 100 / etapes.length) + '%"></i></div>'
            + '<h3></h3><p></p><div class="ovv-pied"><span class="n">' + (i + 1) + ' / ' + etapes.length + '</span>'
            + (dernier ? '' : '<button type="button" class="ovv-pass">Passer</button>')
            + (i ? '<button type="button" class="ovv-prec">Précédent</button>' : '')
            + '<button type="button" class="ovv-suiv">' + (dernier ? 'Terminer' : 'Suivant') + '</button></div>';
        bulle.querySelector('h3').textContent = e.titre || '';
        bulle.querySelector('p').textContent = e.texte || '';
        var b;
        if ((b = bulle.querySelector('.ovv-pass'))) b.onclick = function () { fermer(); };
        if ((b = bulle.querySelector('.ovv-prec'))) b.onclick = function () { aller(idx - 1); };
        bulle.querySelector('.ovv-suiv').onclick = function () { aller(idx + 1); };
        if (cible) {
            var r = cible.getBoundingClientRect();
            if (r.top < 70 || r.bottom > window.innerHeight - 40) cible.scrollIntoView({ block: 'center', behavior: 'auto' });
        }
        placer();
        try { bulle.querySelector('.ovv-suiv').focus({ preventScroll: true }); } catch (x) {}
    }
    var toutes = etapes;
    function demarrer() {
        if (bulle) return;
        // Les étapes « opt » ne s'affichent que si leur élément est visible maintenant
        etapes = toutes.filter(function (e) { return !e.opt || trouver(e.el); });
        if (!etapes.length) return;
        voile = document.createElement('div'); voile.className = 'ovv-voile';
        spot = document.createElement('div'); spot.className = 'ovv-spot centre';
        bulle = document.createElement('div'); bulle.className = 'ovv-bulle'; bulle.setAttribute('role', 'dialog'); bulle.setAttribute('aria-live', 'polite');
        voile.onclick = function () { aller(idx + 1); };
        document.body.appendChild(voile); document.body.appendChild(spot); document.body.appendChild(bulle);
        window.addEventListener('resize', placer); window.addEventListener('scroll', placer, true);
        document.addEventListener('keydown', clavier);
        aller(0);
    }
    window.OVVisite = { demarrer: demarrer };

    // Bouton « Guide » permanent + tout élément [data-visite-start]
    var btn = document.createElement('button');
    btn.type = 'button'; btn.className = 'ovv-btn'; btn.innerHTML = '<i class="fa fa-circle-question"></i> Guide';
    btn.setAttribute('aria-label', 'Lancer la visite guidée de cette page');
    btn.onclick = demarrer;
    document.body.appendChild(btn);
    document.addEventListener('click', function (e) {
        var t = e.target.closest && e.target.closest('[data-visite-start]');
        if (t) { e.preventDefault(); demarrer(); }
    });

    // Première visite de la page : démarrage automatique (seulement si le navigateur peut s'en souvenir)
    if (src.getAttribute('data-auto') === '1' && lire() === null) setTimeout(demarrer, 600);
})();
