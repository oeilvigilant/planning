/* OV Pointage — supervision en direct : blocs des sites, alertes, fil d'activité, mise à jour toutes les 15 s sans recharger. */
(function () {
    'use strict';
    var root = document.querySelector('[data-sv]');
    if (!root) return;
    var API = root.getAttribute('data-api');
    var grille = root.querySelector('[data-sv-grille]'), fil = root.querySelector('[data-sv-fil]');
    var reduit = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
    var avant = {}, filVu = {}, premier = true, son = false, ctxAudio = null, derniereMaj = Date.now();
    var base = document.body.getAttribute('data-base') + '/admin/';

    function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

    // Compteur animé
    function compter(el, v) {
        var de = parseInt(el.textContent, 10) || 0;
        if (reduit || de === v) { el.textContent = v; return; }
        var t0 = null;
        (function pas(t) { t0 = t0 || t; var p = Math.min(1, (t - t0) / 600); el.textContent = Math.round(de + (v - de) * (1 - Math.pow(1 - p, 3))); if (p < 1) requestAnimationFrame(pas); })(performance.now());
    }
    function bip() {
        if (!son) return;
        try {
            ctxAudio = ctxAudio || new (window.AudioContext || window.webkitAudioContext)();
            [0, 0.25].forEach(function (d) {
                var o = ctxAudio.createOscillator(), g = ctxAudio.createGain();
                o.frequency.value = 880; o.connect(g); g.connect(ctxAudio.destination);
                g.gain.setValueAtTime(0.0001, ctxAudio.currentTime + d);
                g.gain.exponentialRampToValueAtTime(0.3, ctxAudio.currentTime + d + 0.02);
                g.gain.exponentialRampToValueAtTime(0.0001, ctxAudio.currentTime + d + 0.2);
                o.start(ctxAudio.currentTime + d); o.stop(ctxAudio.currentTime + d + 0.22);
            });
        } catch (e) {}
    }

    function bloc(s, i) {
        var lib = { alerte: 'Alerte', attention: 'À surveiller', ok: 'Tout va bien', calme: 'Pas de poste en ce moment' }[s.niveau];
        var ligne = s.segments.map(function (g) { return '<i class="sv-seg ' + g[2] + '" style="left:' + g[0] + '%;width:' + g[1] + '%"></i>'; }).join('')
            + '<b class="sv-now" style="left:' + s.maintenant + '%"></b>'
            + s.evts.map(function (e) { return '<u class="sv-ev ' + e[1] + (e[2] === 'haute' || e[2] === 'critique' ? ' grave' : '') + '" style="left:' + e[0] + '%" title="' + esc(e[3]) + '"></u>'; }).join('');
        var agents = s.agents.length ? s.agents.map(function (a) {
            return '<li><span class="sv-pt"></span><strong>' + esc(a.nom) + '</strong> <em>' + esc(a.type) + '</em><span class="sv-depuis">depuis ' + esc(a.depuis) + ' · ' + esc(a.duree) + '</span></li>';
        }).join('') : '<li class="sv-vide">Personne en poste</li>';
        var alertes = s.alertes.map(function (a) {
            return '<a class="sv-al ' + a.niveau + '" href="' + esc(base + a.lien) + '"><i class="fa ' + esc(a.icone) + '"></i>' + esc(a.texte) + '</a>';
        }).join('');
        var couvert = s.requis ? s.presents + '<small>/' + s.requis + '</small>' : s.presents;
        return '<article class="sv-site ' + s.niveau + '" data-id="' + s.id + '" style="--i:' + i + '">'
            + '<header><div><h3><a href="' + esc(base + 'couverture.php?site=' + s.id) + '">' + esc(s.nom) + '</a></h3><div class="sv-client">' + esc(s.client || '') + '</div></div>'
            + '<div class="sv-etat"><span class="sv-pastille"></span>' + lib + '</div></header>'
            + '<div class="sv-chiffres"><div><b>' + couvert + '</b><span>présent(s)' + (s.requis ? ' / prévu(s)' : '') + '</span></div>'
            + '<div><b>' + (s.taux === null ? '—' : s.taux + '<small>%</small>') + '</b><span>couverture du jour</span></div></div>'
            + (alertes ? '<div class="sv-alertes">' + alertes + '</div>' : '')
            + '<div class="sv-ligne">' + ligne + '</div><div class="sv-axe"><span>0h</span><span>6h</span><span>12h</span><span>18h</span><span>24h</span></div>'
            + '<ul class="sv-agents">' + agents + '</ul>'
            + (s.prochain ? '<div class="sv-prochain"><i class="fa fa-hourglass-start"></i> Prochain pointage : ' + esc(s.prochain) + '</div>' : '')
            + (s.dernier ? '<div class="sv-dernier"><i class="fa fa-clock-rotate-left"></i> ' + esc(s.dernier) + '</div>' : '')
            + '</article>';
    }

    function rendre(d) {
        derniereMaj = Date.now();
        Object.keys(d.totaux).forEach(function (k) { var el = root.querySelector('[data-t="' + k + '"]'); if (el) compter(el, d.totaux[k]); });
        var rq = root.querySelector('[data-t-requis]'); if (rq) rq.textContent = d.totaux.requis ? '(' + d.totaux.requis + ' prévus)' : '';
        root.querySelector('[data-sv-maj]').textContent = 'Mis à jour à ' + d.heure;
        // Blocs : nouvelle alerte rouge → le bloc clignote (et bip si le son est activé)
        var nouvelleAlerte = false;
        grille.innerHTML = d.sites.length ? d.sites.map(bloc).join('') :
            '<div class="sv-rien"><i class="fa fa-moon"></i><br>Aucun site en mission pour le moment.<br><a href="' + esc(base + 'missions.php') + '">Configurer les sites</a></div>';
        d.sites.forEach(function (s) {
            var el = grille.querySelector('[data-id="' + s.id + '"]'), prec = avant[s.id];
            if (!premier && prec && prec !== s.niveau) { el.classList.add('change'); if (s.niveau === 'alerte') nouvelleAlerte = true; }
            if (!premier && !prec && s.niveau === 'alerte') nouvelleAlerte = true;
            if (premier && !reduit) el.classList.add('entre');
            avant[s.id] = s.niveau;
        });
        if (nouvelleAlerte) bip();
        // Fil d'activité : les nouvelles lignes glissent en haut
        fil.innerHTML = d.fil.length ? d.fil.map(function (f) {
            var neuf = !premier && !filVu[f.cle];
            filVu[f.cle] = 1;
            var ic = { sos: 'fa-bell', incident: 'fa-triangle-exclamation', mc: 'fa-book', debut: 'fa-right-to-bracket', fin: 'fa-right-from-bracket' }[f.type];
            return '<div class="sv-f ' + f.type + (neuf ? ' neuf' : '') + '"><i class="fa ' + ic + '"></i><div><div><b>' + esc(f.heure) + '</b> ' + esc(f.texte) + '</div>'
                + '<small>' + esc(f.site) + (f.detail ? ' · ' + esc(f.detail) : '') + '</small></div></div>';
        }).join('') : '<div class="sv-vide">Pas d\'activité récente.</div>';
        if (premier) d.fil.forEach(function (f) { filVu[f.cle] = 1; });
        premier = false;
    }

    function charger() {
        fetch(API, { credentials: 'same-origin' }).then(function (r) { if (!r.ok) throw r; return r.json(); }).then(function (d) {
            root.classList.remove('hors-ligne'); rendre(d);
        }).catch(function () { root.classList.add('hors-ligne'); });
    }

    // Horloge et indicateur « données anciennes » si le réseau tombe
    setInterval(function () {
        var n = new Date();
        root.querySelector('[data-sv-horloge]').textContent = ('0' + n.getHours()).slice(-2) + ':' + ('0' + n.getMinutes()).slice(-2);
        root.classList.toggle('ancien', Date.now() - derniereMaj > 60000);
    }, 1000);

    // Son (doit être activé par un clic : règle des navigateurs)
    var bSon = root.querySelector('[data-sv-son]');
    bSon.addEventListener('click', function () {
        son = !son;
        bSon.innerHTML = son ? '<i class="fa fa-volume-high me-1"></i><span>Son actif</span>' : '<i class="fa fa-volume-xmark me-1"></i><span>Son coupé</span>';
        if (son) bip();
    });
    // Plein écran (écran mural) : l'en-tête de l'application disparaît
    root.querySelector('[data-sv-plein]').addEventListener('click', function () {
        if (document.fullscreenElement) document.exitFullscreen();
        else if (document.documentElement.requestFullscreen) document.documentElement.requestFullscreen().catch(function () {});
    });
    document.addEventListener('fullscreenchange', function () { document.body.classList.toggle('sv-plein', !!document.fullscreenElement); });
    if (/[?&]ecran=1/.test(location.search)) document.body.classList.add('sv-plein');

    try { rendre(JSON.parse(document.getElementById('svInitial').textContent)); } catch (e) { charger(); }
    setInterval(function () { if (!document.querySelector('.ovv-bulle')) charger(); }, 15000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) charger(); });
})();
