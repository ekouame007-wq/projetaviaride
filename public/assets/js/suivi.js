'use strict';

let selectedOrderId = null;
let pollTimer = null;

const LIFECYCLE_STEPS = ['EN_ATTENTE', 'CONFIRMEE', 'EN_PREPARATION', 'PRETE', 'EN_ROUTE', 'LIVREE'];

function checkSuiviAccess() {
  const user = getCurrentUser();
  const isClient = user && user.role_user === 'CLIENT';
  document.getElementById('suiviGuard').classList.toggle('d-none', Boolean(isClient));
  document.getElementById('suiviContent').classList.toggle('d-none', !isClient);
  return isClient;
}

async function loadOrders(selectFirst = false) {
  if (!checkSuiviAccess()) return;
  const listEl = document.getElementById('ordersList');
  try {
    const orders = await apiFetch('/commandes');
    if (!orders.length) {
      listEl.innerHTML = '<div class="text-muted text-center py-4">Aucune commande passée pour le moment.</div>';
      return;
    }

    const urlId = parseInt(new URLSearchParams(window.location.search).get('id') || '0', 10);
    if (!selectedOrderId && urlId > 0) {
      selectedOrderId = urlId;
    } else if ((!selectedOrderId || selectFirst) && orders.length) {
      selectedOrderId = orders[0].id_commande;
    }

    listEl.innerHTML = orders.map((o) => `
      <button type="button"
        class="list-group-item list-group-item-action ${o.id_commande === selectedOrderId ? 'active bg-success-subtle text-dark border-success' : ''}"
        onclick="selectOrder(${o.id_commande})">
        <div class="d-flex justify-content-between align-items-center mb-1">
          <strong>${escapeHtml(o.reference)}</strong>
          ${statusBadgeHtml(o.statut_commande)}
        </div>
        <div class="d-flex justify-content-between small text-muted">
          <span>${escapeHtml(o.commune)} • ${formatDateFr(o.date_commande)}</span>
          <strong class="text-dark">${formatFCFA(o.montant_total)}</strong>
        </div>
      </button>
    `).join('');

    if (selectedOrderId) {
      await loadOrderDetail(selectedOrderId);
    }
  } catch (err) {
    listEl.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div>`;
  }
}

async function selectOrder(id) {
  selectedOrderId = id;
  await loadOrders(false);
}

async function loadOrderDetail(id) {
  const panel = document.getElementById('orderDetailPanel');
  try {
    const o = await apiFetch(`/commandes/${id}`);
    const currentIdx = LIFECYCLE_STEPS.indexOf(o.statut_commande);
    const isCancelled = o.statut_commande === 'ANNULEE';

    const stepperHtml = isCancelled
      ? '<div class="alert alert-danger fw-semibold mb-3"><i class="bi bi-x-circle me-1"></i>Commande annulée — Les lots prélevés ont été restitués au stock.</div>'
      : `<div class="avr-stepper mb-3">
          ${LIFECYCLE_STEPS.map((st, idx) => {
            const cls = idx < currentIdx ? 'done' : idx === currentIdx ? 'active' : '';
            return `<div class="avr-step-pill ${cls} text-center small py-2">${escapeHtml(statusLabel(st))}</div>`;
          }).join('')}
        </div>`;

    const smsDemo = getDemoSms(o.reference);
    const smsHtml = smsDemo
      ? `<div class="alert alert-info small mb-3">
           <i class="bi bi-chat-dots me-1"></i> <strong>SMS OTP reçu (démo) :</strong> Code à remettre au livreur :
           <span class="badge bg-dark ms-1">${escapeHtml(smsDemo.otp)}</span>
         </div>`
      : '';

    const canCancel = ['EN_ATTENTE', 'CONFIRMEE'].includes(o.statut_commande);
    const canPay = o.statut_commande === 'EN_ATTENTE' && o.mode_paiement !== 'A_LA_LIVRAISON' && o.paiement.statut_paiement !== 'PAYE';

    const linesHtml = (o.lignes || []).map((l) => {
      const lotsBadges = (l.lots || []).map((lot) =>
        `<span class="badge bg-light text-dark border me-1 mb-1">
           Lot ${escapeHtml(lot.numero_lot)} (×${lot.quantite}) • Prod. ${formatDateFr(lot.date_production)} • DLC ${formatDateFr(lot.date_limite_cons)}
         </span>`
      ).join('');
      return `
        <tr>
          <td>
            <div class="fw-semibold">${escapeHtml(l.designation)}</div>
            <small class="text-muted">${escapeHtml(prepLabel(l.preparation_choisie))}</small>
            <div class="mt-1">${lotsBadges}</div>
          </td>
          <td class="text-center">${l.quantite}</td>
          <td class="text-end">${formatFCFA(l.prix_applique)}</td>
          <td class="text-end fw-bold">${formatFCFA(l.sous_total_ligne)}</td>
        </tr>
      `;
    }).join('');

    const histHtml = (o.historique || []).map((h) => `
      <div class="avr-timeline-item">
        <div class="fw-semibold">${escapeHtml(statusLabel(h.nouveau_statut))}</div>
        <small class="text-muted">${formatDateTimeFr(h.date_changement)} • par ${escapeHtml(h.acteur_nom)} (${escapeHtml(h.acteur_role)})</small>
      </div>
    `).join('');

    panel.innerHTML = `
      <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
        <div>
          <h4 class="fw-bold mb-1">${escapeHtml(o.reference)}</h4>
          <div class="small text-muted">Créée le ${formatDateTimeFr(o.date_commande)}</div>
        </div>
        <div class="d-flex gap-2 align-items-center">
          ${statusBadgeHtml(o.statut_commande)}
          ${canPay ? `<button class="btn btn-sm btn-avr-accent" onclick="openPayModal(${o.id_commande}, '${escapeHtml(o.mode_paiement)}')"><i class="bi bi-credit-card me-1"></i>Payer</button>` : ''}
          ${canCancel ? `<button class="btn btn-sm btn-outline-danger" onclick="cancelClientOrder(${o.id_commande})"><i class="bi bi-x-lg me-1"></i>Annuler</button>` : ''}
        </div>
      </div>

      ${stepperHtml}
      ${smsHtml}

      <div class="row g-3 small mb-3">
        <div class="col-md-6">
          <div class="border rounded-3 p-3 h-100 bg-light">
            <div class="fw-bold mb-1"><i class="bi bi-geo-alt text-success me-1"></i>Livraison</div>
            <div>Commune : <strong>${escapeHtml(o.zone.commune)}</strong></div>
            <div>Adresse : ${escapeHtml(o.adresse_livraison)}</div>
            <div>Créneau : <strong>${formatSlotFr(o.creneau_debut, o.creneau_fin)}</strong></div>
            ${o.livraison && o.livraison.livreur ? `<div class="mt-1 text-success">Livreur : <strong>${escapeHtml(o.livraison.livreur.nom_complet)}</strong> (${escapeHtml(o.livraison.livreur.telephone)})</div>` : ''}
          </div>
        </div>
        <div class="col-md-6">
          <div class="border rounded-3 p-3 h-100 bg-light">
            <div class="fw-bold mb-1"><i class="bi bi-wallet2 text-success me-1"></i>Paiement</div>
            <div>Mode : <strong>${escapeHtml(o.mode_paiement.replace(/_/g, ' '))}</strong></div>
            <div>Statut : <strong>${escapeHtml(o.paiement.statut_paiement)}</strong></div>
            ${o.paiement.operateur ? `<div>Opérateur : ${escapeHtml(o.paiement.operateur)} (${escapeHtml(o.paiement.reference_operateur || '')})</div>` : ''}
            <div class="mt-1">Total : <strong class="text-success fs-6">${formatFCFA(o.montant_total)}</strong> (dont frais ${formatFCFA(o.frais_livraison)})</div>
          </div>
        </div>
      </div>

      <h6 class="fw-bold">Détail des produits et lots d'origine (Traçabilité FIFO)</h6>
      <div class="table-responsive mb-3">
        <table class="table table-sm align-middle">
          <thead class="table-light"><tr><th>Produit & Lots</th><th class="text-center">Qté</th><th class="text-end">P.U.</th><th class="text-end">Total</th></tr></thead>
          <tbody>${linesHtml}</tbody>
        </table>
      </div>

      <h6 class="fw-bold">Historique daté</h6>
      <div class="avr-timeline">${histHtml}</div>
    `;
  } catch (err) {
    panel.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div>`;
  }
}

async function cancelClientOrder(id) {
  if (!window.confirm('Confirmer l\'annulation de cette commande ? Le stock réservé sera restitué.')) return;
  try {
    await apiFetch(`/commandes/${id}/annuler`, { method: 'POST' });
    showToast('Commande annulée et stock restitué.', 'info');
    await loadOrders(false);
  } catch (err) {
    showToast(err.message, 'danger');
  }
}

function openPayModal(id, mode) {
  const select = document.getElementById('payModalOperator');
  const errBox = document.getElementById('payModalErr');
  errBox.classList.add('d-none');

  const ops = mode === 'CARTE'
    ? ['VISA', 'MASTERCARD']
    : ['WAVE', 'ORANGE_MONEY', 'MTN_MONEY', 'MOOV_MONEY'];
  select.innerHTML = ops.map((op) => `<option value="${op}">${op.replace('_', ' ')}</option>`).join('');

  const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('payModal'));
  modal.show();

  const btn = document.getElementById('btnConfirmPayModal');
  btn.onclick = async () => {
    try {
      await apiFetch(`/commandes/${id}/payer`, {
        method: 'POST',
        body: JSON.stringify({ operateur: select.value }),
      });
      modal.hide();
      showToast('Paiement confirmé !', 'success');
      await loadOrders(false);
    } catch (err) {
      errBox.textContent = err.message;
      errBox.classList.remove('d-none');
    }
  };
}

document.addEventListener('DOMContentLoaded', () => {
  loadOrders(true);
  document.getElementById('btnRefreshOrders').addEventListener('click', () => loadOrders(false));
  window.addEventListener('avivaride:auth-changed', () => loadOrders(true));
  pollTimer = setInterval(() => {
    if (checkSuiviAccess() && selectedOrderId) {
      loadOrderDetail(selectedOrderId);
    }
  }, 15000);
});
