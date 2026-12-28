<?php
/**
 * Fenêtre d'export du planning, commune à toutes les pages.
 * L'ouvrir avec boutonExport() ; l'inclure une fois par page :
 *   $exportAgents = [...]; // facultatif : agents proposés au choix
 *   require __DIR__ . '/../../includes/export_modal.php';
 */
if (!defined('APP_URL')) { http_response_code(404); exit; } // jamais ouvert directement
$exportAgents = $exportAgents ?? [];
?>
<div class="modal fade" id="exportModal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content" style="border-radius:12px;border:none;box-shadow:0 20px 60px rgba(0,0,0,0.18)">
      <div class="modal-header" style="background:var(--ov-navy);border-radius:12px 12px 0 0;border:none">
        <h5 class="modal-title text-white" style="font-size:0.9rem"><i class="fa fa-file-export me-2" style="color:var(--ov-gold)"></i>Exporter le planning</h5>
        <button type="button" class="btn-close btn-close-white btn-sm" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body" style="padding:16px">
        <div class="mb-3">
          <label class="form-label" style="font-size:0.82rem;font-weight:600">Période</label>
          <div id="exportPeriodInfo" style="font-size:0.85rem;color:var(--ov-navy);font-weight:700;padding:7px 12px;background:#f8f9fa;border-radius:6px;border-left:3px solid var(--ov-gold)"></div>
        </div>
        <div class="mb-3">
          <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" id="exportCustomDates">
            <label class="form-check-label" style="font-size:0.82rem;font-weight:600" for="exportCustomDates">Dates spécifiques</label>
          </div>
          <div id="exportDateRange" style="display:none" class="row g-2 ps-1">
            <div class="col-6">
              <label class="form-label" style="font-size:0.78rem">Du</label>
              <input type="date" id="exportDateDebut" class="form-control form-control-sm">
            </div>
            <div class="col-6">
              <label class="form-label" style="font-size:0.78rem">Au</label>
              <input type="date" id="exportDateFin" class="form-control form-control-sm">
            </div>
          </div>
        </div>
        <?php if ($exportAgents): ?>
        <div class="mb-3">
          <label class="form-label" style="font-size:0.82rem;font-weight:600">Agents</label>
          <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" id="exportAllAgents" checked>
            <label class="form-check-label" style="font-size:0.82rem" for="exportAllAgents">Tous les agents</label>
          </div>
          <div id="exportAgentList" style="display:none;max-height:160px;overflow-y:auto;border:1px solid #e5e7eb;border-radius:8px;padding:8px">
            <?php foreach ($exportAgents as $ag): ?>
            <div class="form-check">
              <input class="form-check-input export-agent-cb" type="checkbox" value="<?= $ag['id'] ?>" id="eag<?= $ag['id'] ?>" checked>
              <label class="form-check-label" style="font-size:0.8rem" for="eag<?= $ag['id'] ?>"><?= h($ag['prenom'].' '.$ag['nom']) ?><?= $ag['poste'] ? ' <span style="color:#9ca3af;font-size:0.72rem">('.h($ag['poste']).')</span>' : '' ?></label>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>
        <div class="mb-3">
          <label class="form-label" style="font-size:0.82rem;font-weight:600">Format</label>
          <div class="d-flex gap-3 flex-wrap">
            <div class="form-check">
              <input class="form-check-input" type="radio" name="exportFormat" id="exportFmtPdf" value="pdf" checked>
              <label class="form-check-label" style="font-size:0.82rem" for="exportFmtPdf"><i class="fa fa-file-pdf me-1" style="color:#dc2626"></i>PDF (paysage)</label>
            </div>
            <div class="form-check">
              <input class="form-check-input" type="radio" name="exportFormat" id="exportFmtExcel" value="excel">
              <label class="form-check-label" style="font-size:0.82rem" for="exportFmtExcel"><i class="fa fa-file-excel me-1" style="color:#16a34a"></i>Excel / CSV</label>
            </div>
            <div class="form-check">
              <input class="form-check-input" type="radio" name="exportFormat" id="exportFmtZip" value="zip">
              <label class="form-check-label" style="font-size:0.82rem" for="exportFmtZip"><i class="fa fa-file-zipper me-1" style="color:#7c3aed"></i>PDF individuels (ZIP)</label>
            </div>
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label" style="font-size:0.82rem;font-weight:600">Affichage des heures (export)</label>
          <div class="form-check mb-1">
            <input class="form-check-input" type="radio" name="exportHours" id="exportHoursFull" value="full" checked>
            <label class="form-check-label" style="font-size:0.82rem" for="exportHoursFull">Heures réelles</label>
          </div>
          <div class="form-check mb-1">
            <input class="form-check-input" type="radio" name="exportHours" id="exportHoursNone" value="none">
            <label class="form-check-label" style="font-size:0.82rem" for="exportHoursNone">Ne pas afficher les heures</label>
          </div>
          <div class="form-check mb-1">
            <input class="form-check-input" type="radio" name="exportHours" id="exportHoursFactor" value="factor">
            <label class="form-check-label" style="font-size:0.82rem" for="exportHoursFactor">Fraction des heures</label>
          </div>
          <div id="exportHoursFactorRow" style="display:none;padding-left:24px;margin-top:4px">
            <input type="number" id="exportHoursPct" aria-label="Pourcentage des heures" class="form-control form-control-sm d-inline-block" style="width:80px" value="50" min="1" max="200">
            <span style="font-size:0.82rem;color:#6b7280">% des heures affichées</span>
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label" style="font-size:0.82rem;font-weight:600">Options d'affichage</label>
          <div class="form-check mb-1">
            <input class="form-check-input" type="checkbox" id="exportShowEntete" checked>
            <label class="form-check-label" style="font-size:0.82rem" for="exportShowEntete">Afficher l'en-tête <span style="color:#6b7280">(titre, société, date)</span></label>
          </div>
          <div class="form-check mb-1">
            <input class="form-check-input" type="checkbox" id="exportShowPlage" checked>
            <label class="form-check-label" style="font-size:0.82rem" for="exportShowPlage">Afficher la plage horaire <span style="color:#6b7280">(ex : 07h–19h)</span></label>
          </div>
          <div class="form-check mb-1">
            <input class="form-check-input" type="checkbox" id="exportHeuresContrat">
            <label class="form-check-label" style="font-size:0.82rem" for="exportHeuresContrat">Afficher les heures du contrat <span style="color:#92400e">(colonne dorée)</span></label>
          </div>
          <div id="exportHeuresContratModeRow" style="display:none;padding-left:24px;margin-top:2px;margin-bottom:6px">
            <div class="form-check mb-1">
              <input class="form-check-input" type="radio" name="exportHeuresContratMode" id="ehcPeriode" value="periode" checked>
              <label class="form-check-label" style="font-size:0.8rem" for="ehcPeriode">Total période <span style="color:#6b7280">(valeur du contrat)</span></label>
            </div>
            <div class="form-check mb-1">
              <input class="form-check-input" type="radio" name="exportHeuresContratMode" id="ehcMoisComplet" value="mois_complet">
              <label class="form-check-label" style="font-size:0.8rem" for="ehcMoisComplet">Mois complet <span style="color:#6b7280">(taux mensuel plein)</span></label>
            </div>
            <div class="form-check">
              <input class="form-check-input" type="radio" name="exportHeuresContratMode" id="ehcMoisProrata" value="mois_prorata">
              <label class="form-check-label" style="font-size:0.8rem" for="ehcMoisProrata">Mois prévu selon contrat <span style="color:#6b7280">(prorata selon les dates réelles)</span></label>
            </div>
            <div class="form-text" style="font-size:0.72rem">Disponible uniquement pour un export mensuel (pas semaine).</div>
          </div>
          <div class="form-check">
            <input class="form-check-input" type="checkbox" id="exportShowFooter" checked>
            <label class="form-check-label" style="font-size:0.82rem" for="exportShowFooter">Inclure les mentions légales</label>
          </div>
        </div>
      </div>
      <div class="modal-footer border-0 pt-0" style="padding:0 16px 14px">
        <button type="button" class="btn btn-sm btn-ov-secondary" data-bs-dismiss="modal">Annuler</button>
        <button type="button" class="btn btn-sm btn-ov-primary" onclick="doExport()"><i class="fa fa-download me-1"></i>Télécharger</button>
      </div>
    </div>
  </div>
</div>
<script>
(function() {
    var $ = function(id) { return document.getElementById(id); };
    var choix = function(nom) { return document.querySelector('input[name="' + nom + '"]:checked').value; };
    var base = '';

    function actualiser() {
        var afficher = function(id, oui) { if ($(id)) $(id).style.display = oui ? '' : 'none'; };
        afficher('exportDateRange', $('exportCustomDates').checked);
        afficher('exportAgentList', $('exportAllAgents') && !$('exportAllAgents').checked);
        afficher('exportHoursFactorRow', choix('exportHours') === 'factor');
        // Modes « mois » : seulement pour l'export d'un mois
        afficher('exportHeuresContratModeRow', $('exportHeuresContrat').checked && /(^|&)version_id=/.test(base));
    }
    $('exportModal').addEventListener('change', function(e) {
        // Sans heures, la plage est décochée par défaut (on peut la recocher)
        if (e.target.name === 'exportHours') $('exportShowPlage').checked = e.target.value !== 'none';
        actualiser();
    });

    // Délégation : le bandeau du planning est remplacé après chaque saisie
    document.addEventListener('click', function(e) {
        var btn = e.target.closest('[data-export]');
        if (!btn) return;
        base = btn.dataset.export;
        $('exportPeriodInfo').textContent = btn.dataset.exportTitre || '';
        actualiser();
        bootstrap.Modal.getOrCreateInstance($('exportModal')).show();
    });

    window.doExport = function() {
        var p = new URLSearchParams(base);
        p.set('format', choix('exportFormat'));
        if ($('exportCustomDates').checked) {
            var du = $('exportDateDebut').value, au = $('exportDateFin').value;
            if (!du || !au) { alert('Veuillez saisir les deux dates.'); return; }
            if (du > au) { alert('La date de fin doit être après la date de début.'); return; }
            p.set('date_debut', du); p.set('date_fin', au);
        }
        if ($('exportAllAgents') && !$('exportAllAgents').checked) {
            var ids = Array.from(document.querySelectorAll('.export-agent-cb:checked')).map(function(c) { return c.value; });
            if (!ids.length) { alert('Sélectionnez au moins un agent.'); return; }
            p.set('agent_ids', ids.join(','));
        }
        if (!$('exportShowEntete').checked) p.set('entete', '0');
        if ($('exportShowFooter').checked) p.set('footer', '1');
        p.set('show_plage', $('exportShowPlage').checked ? '1' : '0');
        p.set('hours_display', choix('exportHours'));
        if (choix('exportHours') === 'factor') p.set('hours_pct', parseInt($('exportHoursPct').value, 10) || 50);
        if ($('exportHeuresContrat').checked) {
            p.set('heures_contrat', '1');
            if (/(^|&)version_id=/.test(base)) p.set('heures_contrat_mode', choix('exportHeuresContratMode'));
        }
        bootstrap.Modal.getOrCreateInstance($('exportModal')).hide();
        location.href = '<?= APP_URL ?>/modules/planning/export.php?' + p;
    };
})();
</script>
