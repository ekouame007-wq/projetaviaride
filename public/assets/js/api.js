'use strict';

(function () {
  const path = window.location.pathname;
  const publicIdx = path.indexOf('/public/');
  const basePrefix = publicIdx !== -1 ? path.slice(0, publicIdx + 7) : '';
  window.AVIVARIDE_API_BASE = basePrefix + '/api';
  window.AVIVARIDE_BASE_PATH = basePrefix;
})();

function escapeHtml(value) {
  if (value === null || value === undefined) return '';
  return String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function formatFCFA(amount) {
  const num = Number(amount || 0);
  return new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 0 }).format(num) + ' FCFA';
}

function formatDateFr(dateStr) {
  if (!dateStr) return '—';
  const d = new Date(dateStr.replace(' ', 'T'));
  if (Number.isNaN(d.getTime())) return escapeHtml(dateStr);
  return d.toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric' });
}

function formatDateTimeFr(dateStr) {
  if (!dateStr) return '—';
  const d = new Date(dateStr.replace(' ', 'T'));
  if (Number.isNaN(d.getTime())) return escapeHtml(dateStr);
  return d.toLocaleString('fr-FR', {
    day: '2-digit', month: '2-digit', year: 'numeric',
    hour: '2-digit', minute: '2-digit',
  });
}

function formatSlotFr(debut, fin) {
  if (!debut || !fin) return '—';
  const d1 = new Date(debut.replace(' ', 'T'));
  const d2 = new Date(fin.replace(' ', 'T'));
  if (Number.isNaN(d1.getTime()) || Number.isNaN(d2.getTime())) return '—';
  const datePart = d1.toLocaleDateString('fr-FR', { weekday: 'short', day: '2-digit', month: 'short' });
  const h1 = String(d1.getHours()).padStart(2, '0') + 'h';
  const h2 = String(d2.getHours()).padStart(2, '0') + 'h';
  return `${datePart} • ${h1}-${h2}`;
}

const STATUS_LABELS = {
  EN_ATTENTE: 'En attente de paiement',
  CONFIRMEE: 'Confirmée',
  EN_PREPARATION: 'En préparation',
  PRETE: 'Prête',
  EN_ROUTE: 'En route',
  LIVREE: 'Livrée',
  ANNULEE: 'Annulée',
};

const PREP_LABELS = {
  vivant: 'Vivant',
  plume_vide: 'Plumé et vidé',
  decoupe: 'Découpé',
  standard: 'Conditionnement standard',
};

function statusLabel(statut) {
  return STATUS_LABELS[statut] || statut;
}

function statusBadgeHtml(statut) {
  const safe = escapeHtml(statut);
  return `<span class="badge-status status-${safe}">${escapeHtml(statusLabel(statut))}</span>`;
}

function prepLabel(key) {
  return PREP_LABELS[key] || key;
}

function getToken() {
  return localStorage.getItem('avivaride_token');
}

function getCurrentUser() {
  const raw = localStorage.getItem('avivaride_user');
  if (!raw) return null;
  try {
    return JSON.parse(raw);
  } catch {
    return null;
  }
}

function saveSession(token, user) {
  localStorage.setItem('avivaride_token', token);
  localStorage.setItem('avivaride_user', JSON.stringify(user));
}

function clearSession() {
  localStorage.removeItem('avivaride_token');
  localStorage.removeItem('avivaride_user');
}

function showToast(message, type = 'success') {
  let container = document.getElementById('avrToastContainer');
  if (!container) {
    container = document.createElement('div');
    container.id = 'avrToastContainer';
    container.className = 'toast-container position-fixed bottom-0 end-0 p-3';
    container.style.zIndex = '1100';
    document.body.appendChild(container);
  }

  const bgClass = type === 'danger' ? 'text-bg-danger'
    : type === 'warning' ? 'text-bg-warning'
    : type === 'info' ? 'text-bg-info'
    : 'text-bg-success';

  const el = document.createElement('div');
  el.className = `toast align-items-center ${bgClass} border-0`;
  el.setAttribute('role', 'alert');
  el.innerHTML = `
    <div class="d-flex">
      <div class="toast-body">${escapeHtml(message)}</div>
      <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
    </div>
  `;
  container.appendChild(el);
  const toast = new bootstrap.Toast(el, { delay: 4000 });
  toast.show();
  el.addEventListener('hidden.bs.toast', () => el.remove());
}

async function apiFetch(endpoint, options = {}) {
  const headers = Object.assign({ 'Accept': 'application/json' }, options.headers || {});
  if (options.body && !(options.body instanceof FormData)) {
    headers['Content-Type'] = 'application/json';
  }
  const token = getToken();
  if (token) {
    headers['Authorization'] = 'Bearer ' + token;
  }

  const res = await fetch(window.AVIVARIDE_API_BASE + endpoint, Object.assign({}, options, { headers }));
  let json = null;
  try {
    json = await res.json();
  } catch {
    throw new Error(`Réponse serveur invalide (HTTP ${res.status})`);
  }

  if (!res.ok || (json && json.error)) {
    const errObj = (json && json.error) ? json.error : { code: 'HTTP_ERROR', message: `Erreur HTTP ${res.status}`, details: {} };
    if (res.status === 401 && token && !endpoint.startsWith('/auth/login')) {
      clearSession();
    }
    const err = new Error(errObj.message || 'Erreur API');
    err.code = errObj.code;
    err.status = res.status;
    err.details = errObj.details || {};
    throw err;
  }

  return json.data;
}

function saveDemoSms(reference, smsObj) {
  if (!smsObj) return;
  const list = JSON.parse(localStorage.getItem('avivaride_demo_sms') || '{}');
  list[reference] = smsObj;
  localStorage.setItem('avivaride_demo_sms', JSON.stringify(list));
}

function getDemoSms(reference) {
  const list = JSON.parse(localStorage.getItem('avivaride_demo_sms') || '{}');
  return list[reference] || null;
}

function getSpeciesImage(categoryOrTitle, designation = '') {
  const text = `${categoryOrTitle || ''} ${designation || ''}`.toLowerCase();
  if (text.includes('pintade')) return 'assets/images/pintade.jpg';
  if (text.includes('dinde')) return 'assets/images/dinde.jpg';
  if (text.includes('pondeuse')) return 'assets/images/pondeuse.jpg';
  if (text.includes('carton')) return 'assets/images/oeufs-carton.jpg';
  if (text.includes('œuf') || text.includes('oeuf') || text.includes('plateau')) {
    return 'assets/images/oeufs-plateau.jpg';
  }
  return 'assets/images/poulet-chair.jpg';
}
