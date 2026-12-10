'use strict';

let activeOtpCourse = null;
let capturedLat = null;
let capturedLng = null;

function checkLivreurAccess() {
  const user = getCurrentUser();
  const ok = user && user.role_user === 'LIVREUR';
  document.getElementById('livreurGuard').classList.toggle('d-none', Boolean(ok));
  document.getElementById('coursesList').classList.toggle('d-none', !ok);
  return ok;
}

async function loadCourses() {
  if (!checkLivreurAccess()) return;
  const listEl = document.getElementById('coursesList');
  listEl.innerHTML = '<div class="col-12 text-center py-4"><div class="spinner-border text-success"></div></div>';

  try {
    const courses = await apiFetch('/livreur/courses');
    if (!courses.length) {
      listEl.innerHTML = `
        <div class="col-12">
          <div class="avr-card p-5 text-center text-muted">
            <i class="bi bi-bicycle fs-1 d-block mb-2"></i>
            Aucune course affectée pour le moment.
          </div>
        </div>`;
      return;
    }

    listEl.innerHTML = courses.map((c) => {
      const mapsUrl = 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(`${c.adresse_livraison}, ${c.commune}, Abidjan, Côte d'Ivoire`);
      const canStart = c.statut_commande === 'PRETE';
      const canValidate = c.statut_commande === 'EN_ROUTE' && c.statut_livraison !== 'BLOQUEE';
      const isBlocked = c.statut_livraison === 'BLOQUEE';
      const isDelivered = c.statut_commande === 'LIVREE';

      const lignesText = (c.lignes || []).map((l) =>
        `<li>${l.quantite} × ${escapeHtml(l.designation)} (${escapeHtml(prepLabel(l.preparation_choisie))})</li>`
      ).join('');

      return `
        <div class="col-md-6 col-lg-4">
          <div class="avr-card p-3 h-100 d-flex flex-column">
            <div class="d-flex justify-content-between align-items-start mb-2">
              <div>
                <span class="badge bg-success-subtle text-success mb-1">${escapeHtml(c.commune)}</span>
                <h5 class="fw-bold mb-0">${escapeHtml(c.reference)}</h5>
              </div>
              ${statusBadgeHtml(c.statut_commande)}
            </div>

            <div class="small text-muted mb-2">
              <i class="bi bi-clock me-1"></i>${formatSlotFr(c.creneau_debut, c.creneau_fin)}
            </div>

            <div class="bg-light rounded-3 p-2 small mb-2">
              <div><strong>Client :</strong> ${escapeHtml(c.client_nom)}</div>
              <div><strong>Tél :</strong> <a href="tel:${escapeHtml(c.client_telephone)}">${escapeHtml(c.client_telephone)}</a></div>
              <div><strong>Adresse :</strong> ${escapeHtml(c.adresse_livraison)}</div>
              <a href="${mapsUrl}" target="_blank" rel="noopener noreferrer" class="btn btn-outline-primary btn-sm mt-2 w-100">
                <i class="bi bi-map me-1"></i>Ouvrir l'itinéraire
              </a>
            </div>

            <ul class="small ps-3 mb-2">${lignesText}</ul>

            <div class="mt-auto pt-2 border-top">
              <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="small text-muted">À encaisser :</span>
                <strong class="${c.montant_a_encaisser > 0 ? 'text-danger fs-5' : 'text-success'}">
                  ${c.montant_a_encaisser > 0 ? formatFCFA(c.montant_a_encaisser) : 'Déjà payé (0 FCFA)'}
                </strong>
              </div>

              ${isBlocked ? '<div class="alert alert-danger py-2 small mb-0">Course bloquée après 5 essais OTP erronés.</div>' : ''}
              ${isDelivered ? `<div class="alert alert-success py-2 small mb-0"><i class="bi bi-check2-all me-1"></i>Livrée le ${formatDateTimeFr(c.date_remise_reelle)}</div>` : ''}

              ${canStart ? `
                <button class="btn btn-avr w-100 fw-semibold" onclick="startCourse(${c.id_livraison})">
                  <i class="bi bi-play-fill me-1"></i>Démarrer la course
                </button>` : ''}

              ${!canStart && !canValidate && !isDelivered && !isBlocked ? `
                <button class="btn btn-secondary w-100" disabled>
                  En attente de préparation (${escapeHtml(statusLabel(c.statut_commande))})
                </button>` : ''}

              ${canValidate ? `
                <button class="btn btn-avr-accent w-100 fw-semibold" onclick="openOtpModal(${c.id_livraison}, '${escapeHtml(c.reference)}', ${c.montant_a_encaisser}, ${c.otp_tentatives})">
                  <i class="bi bi-key me-1"></i>Saisir le code OTP (${5 - c.otp_tentatives} essai(s) restant(s))
                </button>` : ''}
            </div>
          </div>
        </div>
      `;
    }).join('');
  } catch (err) {
    listEl.innerHTML = `<div class="col-12"><div class="alert alert-danger">${escapeHtml(err.message)}</div></div>`;
  }
}

async function startCourse(idLivraison) {
  try {
    await apiFetch(`/livreur/courses/${idLivraison}/demarrer`, { method: 'POST' });
    showToast('Course démarrée ! Statut : En route.', 'success');
    await loadCourses();
  } catch (err) {
    showToast(err.message, 'danger');
  }
}

function openOtpModal(idLivraison, reference, amountToCollect, attempts) {
  activeOtpCourse = idLivraison;
  capturedLat = null;
  capturedLng = null;

  document.getElementById('otpCodeInput').value = '';
  document.getElementById('otpErrorBox').classList.add('d-none');
  document.getElementById('gpsCoordsLabel').textContent = 'Position non capturée';
  document.getElementById('otpModalOrderInfo').textContent =
    `Commande ${reference} • Essais restants : ${5 - attempts}` +
    (amountToCollect > 0 ? ` • Encaisser ${formatFCFA(amountToCollect)} à la remise.` : '');

  bootstrap.Modal.getOrCreateInstance(document.getElementById('otpModal')).show();
}

document.addEventListener('DOMContentLoaded', () => {
  loadCourses();
  document.getElementById('btnRefreshCourses').addEventListener('click', loadCourses);
  window.addEventListener('avivaride:auth-changed', loadCourses);

  document.getElementById('btnCaptureGps').addEventListener('click', () => {
    const label = document.getElementById('gpsCoordsLabel');
    if (!navigator.geolocation) {
      label.textContent = 'Géolocalisation non supportée par ce navigateur.';
      return;
    }
    label.textContent = 'Acquisition GPS en cours...';
    navigator.geolocation.getCurrentPosition(
      (pos) => {
        capturedLat = pos.coords.latitude;
        capturedLng = pos.coords.longitude;
        label.textContent = `GPS capturé : ${capturedLat.toFixed(5)}, ${capturedLng.toFixed(5)}`;
      },
      () => {
        label.textContent = 'Position GPS indisponible (autorisation refusée).';
      },
      { timeout: 6000 }
    );
  });

  document.getElementById('btnConfirmOtp').addEventListener('click', async () => {
    if (!activeOtpCourse) return;
    const errBox = document.getElementById('otpErrorBox');
    errBox.classList.add('d-none');
    const otp = document.getElementById('otpCodeInput').value.trim();

    try {
      const res = await apiFetch(`/livreur/courses/${activeOtpCourse}/valider`, {
        method: 'POST',
        body: JSON.stringify({
          otp,
          latitude: capturedLat,
          longitude: capturedLng,
        }),
      });
      bootstrap.Modal.getOrCreateInstance(document.getElementById('otpModal')).hide();
      const extra = res.paiement_encaisse ? ` Paiement encaissé : ${formatFCFA(res.montant_encaisse)}.` : '';
      showToast(`Livraison ${res.reference} validée !${extra}`, 'success');
      await loadCourses();
    } catch (err) {
      errBox.textContent = err.message;
      errBox.classList.remove('d-none');
      if (err.code === 'OTP_LOCKED') {
        await loadCourses();
      }
    }
  });
});
