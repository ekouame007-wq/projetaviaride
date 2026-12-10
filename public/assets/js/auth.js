'use strict';

function renderNavbarAuth() {
  const user = getCurrentUser();
  const navAuthArea = document.getElementById('navAuthArea');
  const navAdminLink = document.getElementById('navAdminLink');
  const navLivreurLink = document.getElementById('navLivreurLink');
  const navSuiviLink = document.getElementById('navSuiviLink');

  if (navAdminLink) navAdminLink.classList.toggle('d-none', !user || user.role_user !== 'ADMIN');
  if (navLivreurLink) navLivreurLink.classList.toggle('d-none', !user || user.role_user !== 'LIVREUR');
  if (navSuiviLink) navSuiviLink.classList.toggle('d-none', !user || user.role_user !== 'CLIENT');

  if (!navAuthArea) return;

  if (!user) {
    navAuthArea.innerHTML = `
      <button class="btn btn-outline-light btn-sm" data-bs-toggle="modal" data-bs-target="#authModal">
        <i class="bi bi-person-circle me-1"></i> Connexion
      </button>
    `;
    return;
  }

  navAuthArea.innerHTML = `
    <div class="dropdown">
      <button class="btn btn-outline-light btn-sm dropdown-toggle" data-bs-toggle="dropdown">
        <i class="bi bi-person-check me-1"></i>${escapeHtml(user.nom_complet)}
        <span class="badge bg-warning text-dark ms-1">${escapeHtml(user.role_user)}</span>
      </button>
      <ul class="dropdown-menu dropdown-menu-end">
        <li class="dropdown-item-text small text-muted">${escapeHtml(user.email)}</li>
        <li><hr class="dropdown-divider"></li>
        ${user.role_user === 'CLIENT' ? '<li><a class="dropdown-item" href="suivi.html"><i class="bi bi-truck me-2"></i>Mes commandes</a></li>' : ''}
        ${user.role_user === 'ADMIN' ? '<li><a class="dropdown-item" href="admin.html"><i class="bi bi-speedometer2 me-2"></i>Espace Éleveur</a></li>' : ''}
        ${user.role_user === 'LIVREUR' ? '<li><a class="dropdown-item" href="livreur.html"><i class="bi bi-bicycle me-2"></i>Mes courses</a></li>' : ''}
        <li><button class="dropdown-item text-danger" id="btnLogout"><i class="bi bi-box-arrow-right me-2"></i>Déconnexion</button></li>
      </ul>
    </div>
  `;

  const btnLogout = document.getElementById('btnLogout');
  if (btnLogout) {
    btnLogout.addEventListener('click', () => {
      clearSession();
      renderNavbarAuth();
      showToast('Vous êtes déconnecté.', 'info');
      window.dispatchEvent(new CustomEvent('avivaride:auth-changed', { detail: { user: null } }));
    });
  }
}

async function initAuthModal() {
  const modalEl = document.getElementById('authModal');
  if (!modalEl) return;

  const regZoneSelect = document.getElementById('regZone');
  if (regZoneSelect && regZoneSelect.options.length <= 1) {
    try {
      const zones = await apiFetch('/zones');
      zones.forEach((z) => {
        const opt = document.createElement('option');
        opt.value = String(z.id_zone);
        opt.textContent = `${z.commune} (${formatFCFA(z.frais_livraison)})`;
        regZoneSelect.appendChild(opt);
      });
    } catch {
      // Ignorer si hors ligne
    }
  }

  const loginForm = document.getElementById('loginForm');
  if (loginForm && !loginForm.dataset.bound) {
    loginForm.dataset.bound = '1';
    loginForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const errBox = document.getElementById('loginError');
      errBox.classList.add('d-none');
      try {
        const data = await apiFetch('/auth/login', {
          method: 'POST',
          body: JSON.stringify({
            email: document.getElementById('loginEmail').value.trim(),
            mot_de_passe: document.getElementById('loginPassword').value,
          }),
        });
        saveSession(data.token, data.user);
        renderNavbarAuth();
        bootstrap.Modal.getOrCreateInstance(modalEl).hide();
        showToast(`Bienvenue ${data.user.nom_complet} !`, 'success');
        window.dispatchEvent(new CustomEvent('avivaride:auth-changed', { detail: { user: data.user } }));
      } catch (err) {
        errBox.textContent = err.message;
        errBox.classList.remove('d-none');
      }
    });
  }

  const registerForm = document.getElementById('registerForm');
  if (registerForm && !registerForm.dataset.bound) {
    registerForm.dataset.bound = '1';
    registerForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const errBox = document.getElementById('registerError');
      errBox.classList.add('d-none');
      try {
        const data = await apiFetch('/auth/register', {
          method: 'POST',
          body: JSON.stringify({
            nom_complet: document.getElementById('regNom').value.trim(),
            telephone: document.getElementById('regTel').value.trim(),
            email: document.getElementById('regEmail').value.trim(),
            mot_de_passe: document.getElementById('regPassword').value,
            id_zone: document.getElementById('regZone').value || null,
            adresse_defaut: document.getElementById('regAdresse').value.trim(),
          }),
        });
        saveSession(data.token, data.user);
        renderNavbarAuth();
        bootstrap.Modal.getOrCreateInstance(modalEl).hide();
        showToast('Compte client créé avec succès !', 'success');
        window.dispatchEvent(new CustomEvent('avivaride:auth-changed', { detail: { user: data.user } }));
      } catch (err) {
        errBox.textContent = err.message;
        errBox.classList.remove('d-none');
      }
    });
  }

  document.querySelectorAll('[data-demo-email]').forEach((btn) => {
    if (btn.dataset.bound) return;
    btn.dataset.bound = '1';
    btn.addEventListener('click', () => {
      document.getElementById('loginEmail').value = btn.dataset.demoEmail;
      document.getElementById('loginPassword').value = btn.dataset.demoPass;
    });
  });

  setupForgotPasswordFlow(modalEl, loginForm);
}

function setupForgotPasswordFlow(modalEl, loginForm) {
  if (!loginForm || document.getElementById('forgotPasswordLink')) return;

  // Ajouter le lien "Mot de passe oublié ?" juste après le bouton de soumission du formulaire de connexion
  const forgotWrap = document.createElement('div');
  forgotWrap.className = 'text-end mt-2';
  forgotWrap.innerHTML = `
    <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" id="forgotPasswordLink">
      Mot de passe oublié ?
    </button>
  `;
  loginForm.appendChild(forgotWrap);

  const modalBody = modalEl.querySelector('.modal-body');
  const resetPane = document.createElement('div');
  resetPane.id = 'forgotPasswordPane';
  resetPane.className = 'd-none';
  resetPane.innerHTML = `
    <div class="d-flex justify-content-between align-items-center mb-3">
      <h6 class="fw-bold mb-0"><i class="bi bi-key text-success me-1"></i>Réinitialiser mon mot de passe</h6>
      <button type="button" class="btn btn-outline-secondary btn-sm" id="btnBackToLogin">
        <i class="bi bi-arrow-left me-1"></i>Connexion
      </button>
    </div>
    <div id="forgotError" class="alert alert-danger d-none small"></div>
    <div id="forgotInfo" class="alert alert-info d-none small"></div>

    <form id="forgotRequestForm">
      <div class="mb-3">
        <label class="form-label small fw-semibold">Adresse e-mail du compte</label>
        <input type="email" id="forgotEmailInput" class="form-control" placeholder="exemple@avivaride.ci" required>
      </div>
      <button type="submit" class="btn btn-avr w-100">Envoyer le code de réinitialisation</button>
    </form>

    <form id="forgotConfirmForm" class="d-none">
      <div class="mb-2">
        <label class="form-label small fw-semibold">Code de réinitialisation (6 chiffres)</label>
        <input type="text" id="resetCodeInput" class="form-control text-center fw-bold" maxlength="6" pattern="\\d{6}" inputmode="numeric" placeholder="000000" required>
      </div>
      <div class="mb-2">
        <label class="form-label small fw-semibold">Nouveau mot de passe (8 caractères min.)</label>
        <input type="password" id="resetNewPass" class="form-control" minlength="8" required>
      </div>
      <div class="mb-3">
        <label class="form-label small fw-semibold">Confirmer le nouveau mot de passe</label>
        <input type="password" id="resetConfirmPass" class="form-control" minlength="8" required>
      </div>
      <button type="submit" class="btn btn-avr-accent w-100 fw-semibold">Valider le nouveau mot de passe</button>
      <div class="text-center mt-2">
        <button type="button" class="btn btn-link btn-sm p-0" id="btnResendResetCode">Renvoyer un code</button>
      </div>
    </form>
  `;
  modalBody.appendChild(resetPane);

  const navTabs = modalBody.querySelector('.nav-tabs');
  const tabContent = modalBody.querySelector('.tab-content');

  const showLoginView = () => {
    resetPane.classList.add('d-none');
    if (navTabs) navTabs.classList.remove('d-none');
    if (tabContent) tabContent.classList.remove('d-none');
  };

  const showForgotView = () => {
    if (navTabs) navTabs.classList.add('d-none');
    if (tabContent) tabContent.classList.add('d-none');
    resetPane.classList.remove('d-none');
    document.getElementById('forgotError').classList.add('d-none');
    document.getElementById('forgotInfo').classList.add('d-none');
    document.getElementById('forgotRequestForm').classList.remove('d-none');
    document.getElementById('forgotConfirmForm').classList.add('d-none');
    const typedEmail = document.getElementById('loginEmail').value.trim();
    if (typedEmail) {
      document.getElementById('forgotEmailInput').value = typedEmail;
    }
  };

  document.getElementById('forgotPasswordLink').addEventListener('click', showForgotView);
  document.getElementById('btnBackToLogin').addEventListener('click', showLoginView);
  document.getElementById('btnResendResetCode').addEventListener('click', () => {
    document.getElementById('forgotConfirmForm').classList.add('d-none');
    document.getElementById('forgotRequestForm').classList.remove('d-none');
  });
  modalEl.addEventListener('hidden.bs.modal', showLoginView);

  document.getElementById('forgotRequestForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const errBox = document.getElementById('forgotError');
    const infoBox = document.getElementById('forgotInfo');
    errBox.classList.add('d-none');
    infoBox.classList.add('d-none');

    const email = document.getElementById('forgotEmailInput').value.trim();
    try {
      const data = await apiFetch('/auth/forgot-password', {
        method: 'POST',
        body: JSON.stringify({ email }),
      });
      let infoHtml = escapeHtml(data.message);
      if (data.reset_simulation && data.reset_simulation.code) {
        infoHtml += `<div class="mt-2 pt-2 border-top">
          <strong>Simulation démo :</strong> votre code est
          <span class="badge bg-dark fs-6">${escapeHtml(data.reset_simulation.code)}</span>
        </div>`;
      }
      infoBox.innerHTML = infoHtml;
      infoBox.classList.remove('d-none');
      document.getElementById('forgotRequestForm').classList.add('d-none');
      document.getElementById('forgotConfirmForm').classList.remove('d-none');
    } catch (err) {
      errBox.textContent = err.message;
      errBox.classList.remove('d-none');
    }
  });

  document.getElementById('forgotConfirmForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const errBox = document.getElementById('forgotError');
    errBox.classList.add('d-none');

    const email = document.getElementById('forgotEmailInput').value.trim();
    const code = document.getElementById('resetCodeInput').value.trim();
    const newPass = document.getElementById('resetNewPass').value;
    const confirmPass = document.getElementById('resetConfirmPass').value;

    if (newPass !== confirmPass) {
      errBox.textContent = 'Les deux mots de passe ne correspondent pas.';
      errBox.classList.remove('d-none');
      return;
    }

    try {
      await apiFetch('/auth/reset-password', {
        method: 'POST',
        body: JSON.stringify({
          email,
          code,
          nouveau_mot_de_passe: newPass,
        }),
      });
      document.getElementById('forgotConfirmForm').reset();
      showLoginView();
      document.getElementById('loginEmail').value = email;
      document.getElementById('loginPassword').value = '';
      showToast('Mot de passe réinitialisé ! Connectez-vous avec votre nouveau mot de passe.', 'success');
    } catch (err) {
      errBox.textContent = err.message;
      errBox.classList.remove('d-none');
    }
  });
}

document.addEventListener('DOMContentLoaded', () => {
  renderNavbarAuth();
  initAuthModal();
});
