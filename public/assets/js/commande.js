'use strict';

let zonesList = [];
let appConfig = null;
let selectedSlot = '';

function updateAuthBanner() {
  const user = getCurrentUser();
  const box = document.getElementById('checkoutAuthAlert');
  box.classList.toggle('d-none', Boolean(user && user.role_user === 'CLIENT'));
}

function renderStep1Cart() {
  const container = document.getElementById('checkoutCartList');
  const items = getCart();
  const btnNext = document.getElementById('btnToStep2');

  if (!items.length) {
    container.innerHTML = `
      <div class="text-center py-4 text-muted">
        <i class="bi bi-basket fs-1 d-block mb-2"></i>
        Votre panier est vide. <a href="catalogue.html">Parcourir le catalogue</a>.
      </div>`;
    btnNext.disabled = true;
    updateSummary();
    return;
  }

  btnNext.disabled = false;
  container.innerHTML = `
    <div class="table-responsive">
      <table class="table align-middle">
        <thead class="table-light">
          <tr><th>Produit</th><th>Préparation</th><th style="width:130px;">Quantité</th><th class="text-end">Sous-total</th><th></th></tr>
        </thead>
        <tbody>
          ${items.map((it, idx) => `
            <tr>
              <td>
                <div class="fw-semibold">${escapeHtml(it.designation)}</div>
                <small class="text-muted">${formatFCFA(it.prix_unitaire)} / ${escapeHtml(it.unite_vente)}</small>
              </td>
              <td><span class="badge bg-light text-dark border">${escapeHtml(prepLabel(it.preparation_choisie))}</span></td>
              <td>
                <div class="input-group input-group-sm">
                  <button class="btn btn-outline-secondary" type="button" onclick="changeStep1Qty(${idx}, -1)">-</button>
                  <input type="text" class="form-control text-center" value="${Number(it.quantite)}" readonly>
                  <button class="btn btn-outline-secondary" type="button" onclick="changeStep1Qty(${idx}, 1)">+</button>
                </div>
              </td>
              <td class="text-end fw-bold">${formatFCFA(it.prix_unitaire * it.quantite)}</td>
              <td class="text-end">
                <button class="btn btn-sm btn-outline-danger border-0" onclick="removeStep1Item(${idx})"><i class="bi bi-trash"></i></button>
              </td>
            </tr>
          `).join('')}
        </tbody>
      </table>
    </div>
  `;
  updateSummary();
}

function changeStep1Qty(idx, delta) {
  updateCartItemQty(idx, delta);
  renderStep1Cart();
}

function removeStep1Item(idx) {
  removeCartItem(idx);
  renderStep1Cart();
}

function getSelectedZone() {
  const id = parseInt(document.getElementById('zoneSelect').value, 10);
  return zonesList.find((z) => z.id_zone === id) || null;
}

function updateSummary() {
  const sub = getCartSubtotal();
  const zone = getSelectedZone();
  const fee = zone ? Number(zone.frais_livraison) : 0;
  document.getElementById('summarySubtotal').textContent = formatFCFA(sub);
  document.getElementById('summaryDeliveryFee').textContent = zone ? formatFCFA(fee) : 'À définir';
  document.getElementById('summaryTotal').textContent = formatFCFA(sub + fee);
}

function goToStep(stepNum) {
  [1, 2, 3].forEach((n) => {
    document.getElementById(`step${n}Pane`).classList.toggle('d-none', n !== stepNum);
    const pill = document.getElementById(`stepPill${n}`);
    pill.classList.remove('active', 'done');
    if (n < stepNum) pill.classList.add('done');
    if (n === stepNum) pill.classList.add('active');
  });
}

function renderSlotsForDate() {
  const dateVal = document.getElementById('deliveryDate').value;
  const container = document.getElementById('slotButtons');
  const slots = (appConfig && appConfig.creneaux_livraison) || ['08h-10h', '10h-12h', '14h-16h', '16h-18h'];
  const minDelay = (appConfig && appConfig.delai_min_heures) || 2;
  const minDate = new Date(Date.now() + minDelay * 3600 * 1000);

  container.innerHTML = slots.map((slot) => {
    const startHour = parseInt(slot.slice(0, 2), 10);
    const slotStart = new Date(`${dateVal}T${String(startHour).padStart(2, '0')}:00:00`);
    const valid = dateVal && !Number.isNaN(slotStart.getTime()) && slotStart >= minDate;
    const active = selectedSlot === slot && valid;

    return `
      <div class="col-6 col-md-3">
        <button type="button"
          class="btn w-100 ${active ? 'btn-avr' : 'btn-outline-secondary'}"
          ${valid ? '' : 'disabled'}
          onclick="selectSlot('${escapeHtml(slot)}')">
          <i class="bi bi-clock me-1"></i>${escapeHtml(slot)}
        </button>
      </div>
    `;
  }).join('');

  if (selectedSlot) {
    const startHour = parseInt(selectedSlot.slice(0, 2), 10);
    const slotStart = new Date(`${dateVal}T${String(startHour).padStart(2, '0')}:00:00`);
    if (Number.isNaN(slotStart.getTime()) || slotStart < minDate) {
      selectedSlot = '';
    }
  }
}

function selectSlot(slot) {
  selectedSlot = slot;
  renderSlotsForDate();
}

function refreshOperatorOptions() {
  const mode = document.querySelector('input[name="paymentMode"]:checked').value;
  const box = document.getElementById('operatorBox');
  const select = document.getElementById('operatorSelect');
  const label = document.getElementById('operatorLabel');
  const input = document.getElementById('simulatedPayInput');

  if (mode === 'A_LA_LIVRAISON') {
    box.classList.add('d-none');
    return;
  }
  box.classList.remove('d-none');

  if (mode === 'MOBILE_MONEY') {
    label.textContent = 'Opérateur Mobile Money';
    input.placeholder = 'Numéro Mobile Money (simulation — non enregistré)';
    const ops = (appConfig && appConfig.operateurs_mobile) || ['WAVE', 'ORANGE_MONEY', 'MTN_MONEY', 'MOOV_MONEY'];
    select.innerHTML = ops.map((op) => `<option value="${escapeHtml(op)}">${escapeHtml(op.replace('_', ' '))}</option>`).join('');
  } else {
    label.textContent = 'Réseau de carte bancaire';
    input.placeholder = 'Numéro de carte factice (simulation — non enregistré)';
    const ops = (appConfig && appConfig.operateurs_carte) || ['VISA', 'MASTERCARD'];
    select.innerHTML = ops.map((op) => `<option value="${escapeHtml(op)}">${escapeHtml(op)}</option>`).join('');
  }
}

async function submitOrder() {
  const user = getCurrentUser();
  if (!user || user.role_user !== 'CLIENT') {
    bootstrap.Modal.getOrCreateInstance(document.getElementById('authModal')).show();
    return;
  }

  const errBox = document.getElementById('step3Error');
  errBox.classList.add('d-none');

  const btn = document.getElementById('btnSubmitOrder');
  btn.disabled = true;
  btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Traitement...';

  const mode = document.querySelector('input[name="paymentMode"]:checked').value;
  const payload = {
    id_zone: parseInt(document.getElementById('zoneSelect').value, 10),
    adresse_livraison: document.getElementById('deliveryAddress').value.trim(),
    date_livraison: document.getElementById('deliveryDate').value,
    creneau: selectedSlot,
    mode_paiement: mode,
    lignes: getCart().map((it) => ({
      id_produit: it.id_produit,
      quantite: it.quantite,
      preparation_choisie: it.preparation_choisie,
    })),
  };

  try {
    let order = await apiFetch('/commandes', {
      method: 'POST',
      body: JSON.stringify(payload),
    });

    if (order.notification_sms_simulee) {
      saveDemoSms(order.reference, order.notification_sms_simulee);
    }

    let paymentInfo = null;
    if (mode === 'MOBILE_MONEY' || mode === 'CARTE') {
      const operateur = document.getElementById('operatorSelect').value;
      paymentInfo = await apiFetch(`/commandes/${order.id_commande}/payer`, {
        method: 'POST',
        body: JSON.stringify({ operateur }),
      });
      order.statut_commande = paymentInfo.statut_commande;
    }

    clearCart();
    [1, 2, 3].forEach((n) => document.getElementById(`step${n}Pane`).classList.add('d-none'));
    const successPane = document.getElementById('orderSuccessPane');
    successPane.classList.remove('d-none');

    const smsNotice = order.notification_sms_simulee
      ? `<div class="alert alert-info mt-3">
           <div class="fw-bold"><i class="bi bi-chat-dots me-1"></i>SMS OTP simulé (mode développement)</div>
           <div>${escapeHtml(order.notification_sms_simulee.message)}</div>
           <div class="mt-1">Code OTP à communiquer au livreur : <span class="badge bg-dark fs-6">${escapeHtml(order.notification_sms_simulee.otp)}</span></div>
         </div>`
      : '';

    successPane.innerHTML = `
      <div class="text-center py-2">
        <i class="bi bi-check-circle-fill text-success fs-1"></i>
        <h3 class="fw-bold mt-2">Commande enregistrée !</h3>
        <p class="text-muted mb-1">Référence : <strong>${escapeHtml(order.reference)}</strong></p>
        <div class="mb-2">${statusBadgeHtml(order.statut_commande)}</div>
        <p class="mb-0">Total : <strong class="text-success">${formatFCFA(order.montant_total)}</strong></p>
        ${paymentInfo ? `<p class="small text-muted mt-1">Paiement ${escapeHtml(paymentInfo.operateur)} validé (Réf. ${escapeHtml(paymentInfo.reference_operateur)})</p>` : ''}
      </div>
      ${smsNotice}
      <div class="d-flex justify-content-center gap-2 mt-4">
        <a href="suivi.html?id=${order.id_commande}" class="btn btn-avr">Suivre ma commande</a>
        <a href="catalogue.html" class="btn btn-outline-secondary">Retour au catalogue</a>
      </div>
    `;
  } catch (err) {
    errBox.textContent = err.message;
    errBox.classList.remove('d-none');
    btn.disabled = false;
    btn.innerHTML = '<i class="bi bi-check2-circle me-1"></i> Confirmer et commander';
  }
}

document.addEventListener('DOMContentLoaded', async () => {
  updateAuthBanner();
  renderStep1Cart();

  window.addEventListener('avivaride:auth-changed', (e) => {
    updateAuthBanner();
    const u = e.detail.user;
    if (u) {
      if (u.id_zone) document.getElementById('zoneSelect').value = String(u.id_zone);
      if (u.adresse_defaut && !document.getElementById('deliveryAddress').value) {
        document.getElementById('deliveryAddress').value = u.adresse_defaut;
      }
      updateSummary();
    }
  });

  try {
    const [zones, cfg] = await Promise.all([apiFetch('/zones'), apiFetch('/config')]);
    zonesList = zones;
    appConfig = cfg;

    const zoneSelect = document.getElementById('zoneSelect');
    zones.forEach((z) => {
      const opt = document.createElement('option');
      opt.value = String(z.id_zone);
      opt.textContent = `${z.commune} (+${formatFCFA(z.frais_livraison)})`;
      zoneSelect.appendChild(opt);
    });

    const user = getCurrentUser();
    if (user) {
      if (user.id_zone) zoneSelect.value = String(user.id_zone);
      if (user.adresse_defaut) document.getElementById('deliveryAddress').value = user.adresse_defaut;
    }

    const tomorrow = new Date(Date.now() + 86400 * 1000).toISOString().slice(0, 10);
    const today = new Date().toISOString().slice(0, 10);
    const dateInput = document.getElementById('deliveryDate');
    dateInput.min = today;
    dateInput.value = tomorrow;

    renderSlotsForDate();
    refreshOperatorOptions();
    updateSummary();
  } catch (err) {
    showToast(err.message, 'danger');
  }

  document.getElementById('zoneSelect').addEventListener('change', updateSummary);
  document.getElementById('deliveryDate').addEventListener('change', renderSlotsForDate);
  document.querySelectorAll('input[name="paymentMode"]').forEach((r) => {
    r.addEventListener('change', refreshOperatorOptions);
  });

  document.getElementById('btnToStep2').addEventListener('click', () => goToStep(2));
  document.getElementById('btnToStep3').addEventListener('click', () => {
    const errBox = document.getElementById('step2Error');
    errBox.classList.add('d-none');
    if (!document.getElementById('zoneSelect').value) {
      errBox.textContent = 'Veuillez choisir une commune de livraison.';
      errBox.classList.remove('d-none');
      return;
    }
    if (document.getElementById('deliveryAddress').value.trim().length < 5) {
      errBox.textContent = 'Veuillez saisir une adresse de livraison précise (5 caractères minimum).';
      errBox.classList.remove('d-none');
      return;
    }
    if (!selectedSlot) {
      errBox.textContent = 'Veuillez sélectionner une plage horaire valide (délai min. 2 heures).';
      errBox.classList.remove('d-none');
      return;
    }
    goToStep(3);
  });
  document.getElementById('btnSubmitOrder').addEventListener('click', submitOrder);
});
