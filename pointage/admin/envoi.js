/* Envoi direct d'un lien à un numéro saisi (WhatsApp ou SMS).
 * Bloc attendu : [data-msg] contenant input[data-num], boutons [data-send="wa"|"sms"], [data-err]. */
(function () {
    'use strict';
    // Format international sans « + » pour WhatsApp : 06… → 336…, +33… / 0033… → 33…
    function numero(v) {
        var d = String(v || '').replace(/[^\d+]/g, '');
        if (d.charAt(0) === '+') d = d.slice(1);
        else if (d.indexOf('00') === 0) d = d.slice(2);
        else if (/^0\d{9}$/.test(d)) d = '33' + d.slice(1);
        return d.replace(/\D/g, '');
    }
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-send]');
        if (!b) return;
        var box = b.closest('[data-msg]');
        if (!box) return;
        var input = box.querySelector('[data-num]'), err = box.querySelector('[data-err]');
        var n = numero(input.value);
        if (n.length < 9 || n.length > 15) {
            if (err) err.hidden = false;
            input.focus();
            return;
        }
        if (err) err.hidden = true;
        var msg = encodeURIComponent(box.getAttribute('data-msg'));
        if (b.getAttribute('data-send') === 'wa') {
            window.open('https://wa.me/' + n + '?text=' + msg, '_blank', 'noopener');
        } else {
            // SMS : numéro tel que saisi (format local accepté par le téléphone)
            location.href = 'sms:' + String(input.value).replace(/[^\d+]/g, '') + '?&body=' + msg;
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target.matches && e.target.matches('[data-num]')) {
            e.preventDefault();
            var wa = e.target.closest('[data-msg]').querySelector('[data-send="wa"]');
            if (wa) wa.click();
        }
    });
})();
