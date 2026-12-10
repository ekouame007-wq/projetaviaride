'use strict';

let adminProductsCache = [];
let adminCategoriesCache = [];
let adminDriversCache = [];

function checkAdminAccess() {
  const user = getCurrentUser();
  const ok = user && user.role_user === 'ADMIN';
  document.getElementById('adminGuard').classList.toggle('d-none', Boolean(ok));
  document.getElementById('adminWorkspace').classList.toggle('d-none', !ok);
  return ok;
}

async function loadAllAdminData() {
  if (!checkAdminAccess()) return;
  try {
    await Promise.all([
      loadDashboard(),
      loadAdminOrders(),
      loadAdminProducts(),
      loadAdminLots(),
      loadAdminAlertes(),
      loadAdminDrivers(),
    ]);
  } catch (err) {
    showToast(err.message, 'danger');
  }
}

async function loadDashboard() {
  const stats = await apiFetch('/admin/stats');
  const kpiHtml = `
    <div class="col-6 col-lg-3"><div class="avr-card p-3"><div class="small text-muted">Commandes du jour</div><div class="fs-3 fw-bold text-success">${stats.commandes_jour}</div></div></div>
    <div class="col-6 col-lg-3"><div class="avr-card p-3"><div class="small text-muted">CA du jour</div><div class="fs-3 fw-bold text-success">${formatFCFA(stats.ca_jour)}</div></div></div>
    <div class="col-6 col-lg-3"><div class="avr-card p-3"><div class="small text-muted">Lots alerte DLC (J-${stats.alertes_fraicheur.seuil_jours})</div><div class="fs-3 fw-bold text-warning">${stats.alertes_fraicheur.nb_lots_alerte}</div></div></div>
    <div class="col-6 col-lg-3"><div class="avr-card p-3"><div class="small text-muted">Lots périmés en stock</div><div class="fs-3 fw-bold text-danger">${stats.alertes_fraicheur.nb_lots_perimes}</div></div></div>
  `;
  document.getElementById('kpiCards').innerHTML = kpiHtml;

  const totalAlerts = stats.alertes_fraicheur.nb_lots_alerte + stats.alertes_fraicheur.nb_lots_perimes;
  const badge = document.getElementById('badgeAlertesCount');
  badge.textContent = String(totalAlerts);
  badge.classList.toggle('d-none', totalAlerts === 0);

  const maxCa = Math.max(1, ...stats.ventes_7_jours.map((d) => d.chiffre_affaires));
  document.getElementById('sales7dContainer').innerHTML = stats.ventes_7_jours.map((d) => {
    const pct = Math.round((d.chiffre_affaires / maxCa) * 100);
    return `
      <div class="mb-2">
        <div class="d-flex justify-content-between small mb-1">
          <span>${formatDateFr(d.jour)} (${d.nb_commandes} cmd)</span>
          <strong>${formatFCFA(d.chiffre_affaires)}</strong>
        </div>
        <div class="avr-bar-track"><div class="avr-bar-fill" style="width:${pct}%"></div></div>
      </div>
    `;
  }).join('');

  document.getElementById('topProductsContainer').innerHTML = stats.top_produits.length
    ? stats.top_produits.map((tp) => `
        <div class="d-flex justify-content-between align-items-center border-bottom py-2 small">
          <div><strong>${escapeHtml(tp.designation)}</strong><div class="text-muted">${tp.quantite_vendue} ${escapeHtml(tp.unite_vente)}</div></div>
          <span class="fw-bold text-success">${formatFCFA(tp.ca_produit)}</span>
        </div>`).join('')
    : '<div class="text-muted small">Aucune vente enregistrée.</div>';

  document.getElementById('statusCountsContainer').innerHTML = Object.entries(stats.commandes_par_statut).map(([st, cnt]) =>
    `<span class="badge-status status-${escapeHtml(st)}">${escapeHtml(statusLabel(st))} : <strong>${cnt}</strong></span>`
  ).join('');
}

async function loadAdminOrders() {
  const statut = document.getElementById('adminOrderStatusFilter').value;
  const q = document.getElementById('adminOrderSearch').value.trim();
  const params = new URLSearchParams();
  if (statut) params.set('statut', statut);
  if (q) params.set('q', q);

  const orders = await apiFetch('/admin/commandes' + (params.toString() ? '?' + params.toString() : ''));
  const tbody = document.getElementById('adminOrdersTable');
  if (!orders.length) {
    tbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-4">Aucune commande trouvée.</td></tr>';
    return;
  }

  tbody.innerHTML = orders.map((o) => {
    const nextAction = o.statut_commande === 'CONFIRMEE'
      ? `<button class="btn btn-sm btn-outline-primary" onclick="changeOrderStatus(${o.id_commande}, 'EN_PREPARATION')">Préparer</button>`
      : o.statut_commande === 'EN_PREPARATION'
      ? `<button class="btn btn-sm btn-outline-success" onclick="changeOrderStatus(${o.id_commande}, 'PRETE')">Déclarer prête</button>`
      : '';
    const cancelBtn = ['EN_ATTENTE', 'CONFIRMEE', 'EN_PREPARATION', 'PRETE'].includes(o.statut_commande)
      ? `<button class="btn btn-sm btn-outline-danger" onclick="changeOrderStatus(${o.id_commande}, 'ANNULEE')" title="Annuler"><i class="bi bi-x"></i></button>`
      : '';
    const assignBtn = !['EN_ROUTE', 'LIVREE', 'ANNULEE'].includes(o.statut_commande)
      ? `<button class="btn btn-sm btn-outline-secondary" onclick="openAssignDriver(${o.id_commande}, '${escapeHtml(o.reference)}', ${o.id_livreur || 0})" title="Affecter livreur"><i class="bi bi-person-plus"></i></button>`
      : '';

    return `
      <tr>
        <td class="fw-bold">${escapeHtml(o.reference)}<div class="small text-muted fw-normal">${escapeHtml(o.statut_paiement)}</div></td>
        <td><div>${escapeHtml(o.client_nom)}</div><small class="text-muted">${escapeHtml(o.commune)} • ${escapeHtml(o.client_telephone)}</small></td>
        <td class="small">${formatSlotFr(o.creneau_debut, o.creneau_fin)}</td>
        <td class="fw-semibold">${formatFCFA(o.montant_total)}</td>
        <td>${statusBadgeHtml(o.statut_commande)}</td>
        <td class="small">${o.livreur_nom ? escapeHtml(o.livreur_nom) : '<span class="text-muted">Non affecté</span>'}</td>
        <td class="text-end">
          <div class="btn-group btn-group-sm">
            <button class="btn btn-outline-dark" onclick="openPrepSlip(${o.id_commande})" title="Bon de préparation"><i class="bi bi-printer"></i></button>
            ${nextAction}
            ${assignBtn}
            ${cancelBtn}
          </div>
        </td>
      </tr>
    `;
  }).join('');
}

async function changeOrderStatus(idCommande, newStatus) {
  if (newStatus === 'ANNULEE' && !window.confirm('Annuler cette commande et restituer les lots ?')) return;
  try {
    await apiFetch(`/admin/commandes/${idCommande}/statut`, {
      method: 'PATCH',
      body: JSON.stringify({ statut_commande: newStatus }),
    });
    showToast(`Statut mis à jour : ${statusLabel(newStatus)}`, 'success');
    await Promise.all([loadAdminOrders(), loadDashboard(), loadAdminLots()]);
  } catch (err) {
    showToast(err.message, 'danger');
  }
}

async function openPrepSlip(idCommande) {
  const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('printPrepSlipModal'));
  const body = document.getElementById('prepSlipBody');
  body.innerHTML = '<div class="text-center py-4"><div class="spinner-border text-success"></div></div>';
  modal.show();

  try {
    const o = await apiFetch(`/admin/commandes/${idCommande}`);
    const rows = (o.lignes || []).map((l) => {
      const lotsList = (l.lots || []).map((lot) =>
        `<div><strong>${escapeHtml(lot.numero_lot)}</strong> : prélever <strong>${lot.quantite}</strong> (Prod. ${formatDateFr(lot.date_production)} / DLC ${formatDateFr(lot.date_limite_cons)})</div>`
      ).join('');
      return `
        <tr>
          <td><strong>${escapeHtml(l.designation)}</strong><br><small>${escapeHtml(l.unite_vente)}</small></td>
          <td>${escapeHtml(prepLabel(l.preparation_choisie))}</td>
          <td class="text-center fw-bold">${l.quantite}</td>
          <td class="small">${lotsList}</td>
        </tr>
      `;
    }).join('');

    body.innerHTML = `
      <div class="border-bottom pb-2 mb-3 d-flex justify-content-between">
        <div>
          <h4 class="fw-bold mb-0">AvivaRide — Bon de préparation</h4>
          <div class="small text-muted">Référence : <strong>${escapeHtml(o.reference)}</strong> • ${statusLabel(o.statut_commande)}</div>
        </div>
        <div class="text-end small">
          <div>Client : <strong>${escapeHtml(o.client.nom_complet)}</strong> (${escapeHtml(o.client.telephone)})</div>
          <div>${escapeHtml(o.zone.commune)} — ${escapeHtml(o.adresse_livraison)}</div>
          <div>Créneau : <strong>${formatSlotFr(o.creneau_debut, o.creneau_fin)}</strong></div>
        </div>
      </div>
      <table class="table table-bordered table-sm align-middle">
        <thead class="table-light"><tr><th>Produit</th><th>Préparation</th><th class="text-center">Qté</th><th>Lots FIFO à prélever</th></tr></thead>
        <tbody>${rows}</tbody>
      </table>
      <div class="small text-muted mt-2">
        Mode de paiement : <strong>${escapeHtml(o.mode_paiement)}</strong> (${escapeHtml(o.paiement.statut_paiement)}) • Total : <strong>${formatFCFA(o.montant_total)}</strong>
      </div>
    `;
  } catch (err) {
    body.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div>`;
  }
}

async function loadAdminDrivers() {
  adminDriversCache = await apiFetch('/admin/livreurs');
}

function openAssignDriver(idCommande, reference, currentDriverId) {
  document.getElementById('assignDriverInfo').textContent = `Commande ${reference}`;
  const select = document.getElementById('assignDriverSelect');
  select.innerHTML = adminDriversCache.map((d) =>
    `<option value="${d.id_utilisateur}" ${d.id_utilisateur === currentDriverId ? 'selected' : ''}>
       ${escapeHtml(d.nom_complet)} (${escapeHtml(d.commune || 'Abidjan')} • ${d.courses_en_cours} en cours)
     </option>`
  ).join('');

  const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('assignDriverModal'));
  modal.show();

  document.getElementById('btnConfirmAssignDriver').onclick = async () => {
    try {
      await apiFetch(`/admin/commandes/${idCommande}/affecter`, {
        method: 'POST',
        body: JSON.stringify({ id_livreur: parseInt(select.value, 10) }),
      });
      modal.hide();
      showToast('Livreur affecté avec succès.', 'success');
      await Promise.all([loadAdminOrders(), loadAdminDrivers()]);
    } catch (err) {
      showToast(err.message, 'danger');
    }
  };
}

async function loadAdminLots() {
  const lots = await apiFetch('/admin/lots');
  const tbody = document.getElementById('adminLotsTable');
  tbody.innerHTML = lots.map((l) => {
    const badge = l.etat_fraicheur === 'PERIME' ? '<span class="badge bg-danger">Périmé</span>'
      : l.etat_fraicheur === 'ALERTE_DLC' ? `<span class="badge bg-warning text-dark">Alerte (J+${l.jours_restants})</span>`
      : l.etat_fraicheur === 'EPUISE' ? '<span class="badge bg-secondary">Épuisé</span>'
      : `<span class="badge bg-success">OK (J+${l.jours_restants})</span>`;
    return `
      <tr>
        <td class="fw-semibold">${escapeHtml(l.numero_lot)}</td>
        <td>${escapeHtml(l.produit_designation)}</td>
        <td class="small">${formatDateFr(l.date_production)}</td>
        <td class="small">${formatDateFr(l.date_limite_cons)}</td>
        <td><strong>${l.quantite_restante}</strong> / ${l.quantite_initiale}</td>
        <td>${badge}</td>
      </tr>
    `;
  }).join('');
}

async function loadAdminAlertes() {
  const jours = parseInt(document.getElementById('alertThresholdInput').value, 10) || 2;
  const data = await apiFetch(`/admin/alertes?jours=${jours}`);

  const renderAlertList = (items, emptyMsg) => {
    if (!items.length) return `<div class="text-muted small">${emptyMsg}</div>`;
    return `<div class="list-group list-group-flush">${items.map((l) => `
      <div class="list-group-item px-0 d-flex justify-content-between align-items-center">
        <div>
          <div class="fw-semibold">${escapeHtml(l.numero_lot)} — ${escapeHtml(l.produit_designation)}</div>
          <small class="text-muted">DLC : ${formatDateFr(l.date_limite_cons)} (J${l.jours_restants >= 0 ? '+' : ''}${l.jours_restants})</small>
        </div>
        <span class="badge bg-dark">${l.quantite_restante} restant(s)</span>
      </div>`).join('')}</div>`;
  };

  document.getElementById('alertsNearTable').innerHTML = renderAlertList(data.lots_alerte_dlc, 'Aucun lot proche de la DLC.');
  document.getElementById('alertsExpiredTable').innerHTML = renderAlertList(data.lots_perimes, 'Aucun lot périmé en stock.');
}

async function loadAdminProducts() {
  const [products, categories] = await Promise.all([apiFetch('/admin/produits'), apiFetch('/categories')]);
  adminProductsCache = products;
  adminCategoriesCache = categories;

  const lotProdSel = document.getElementById('lotProductSelect');
  lotProdSel.innerHTML = products.map((p) => `<option value="${p.id_produit}">${escapeHtml(p.designation)}</option>`).join('');

  const prodCatSel = document.getElementById('prodCategorie');
  prodCatSel.innerHTML = categories.map((c) => `<option value="${c.id_categorie}">${escapeHtml(c.libelle_categorie)}</option>`).join('');

  document.getElementById('adminProductsTable').innerHTML = products.map((p) => `
    <tr>
      <td class="fw-semibold">${escapeHtml(p.designation)}</td>
      <td class="small">${escapeHtml(p.libelle_categorie)}</td>
      <td class="small">${escapeHtml(p.unite_vente)} ${p.calibre ? '• ' + escapeHtml(p.calibre) : ''}</td>
      <td class="fw-semibold">${formatFCFA(p.prix_unitaire)}</td>
      <td>${p.stock_vendable} <small class="text-muted">(total ${p.stock_total})</small></td>
      <td>${p.actif ? '<span class="badge bg-success">Actif</span>' : '<span class="badge bg-secondary">Inactif</span>'}</td>
      <td class="text-end"><button class="btn btn-sm btn-outline-primary" onclick="openProductCrud(${p.id_produit})">Modifier</button></td>
    </tr>
  `).join('');
}

function openProductCrud(idProduit = null) {
  document.getElementById('productCrudErr').classList.add('d-none');
  const form = document.getElementById('productCrudForm');
  form.reset();

  if (idProduit) {
    const p = adminProductsCache.find((x) => x.id_produit === idProduit);
    if (!p) return;
    document.getElementById('productCrudTitle').textContent = `Modifier : ${p.designation}`;
    document.getElementById('prodId').value = String(p.id_produit);
    document.getElementById('prodDesignation').value = p.designation;
    document.getElementById('prodCategorie').value = String(p.id_categorie);
    document.getElementById('prodUnite').value = p.unite_vente;
    document.getElementById('prodCalibre').value = p.calibre || '';
    document.getElementById('prodPrix').value = String(p.prix_unitaire);
    document.getElementById('prodDescription').value = p.description || '';
    document.getElementById('prodActif').checked = Boolean(p.actif);
    document.querySelectorAll('.prod-prep').forEach((cb) => {
      cb.checked = (p.options_preparation || []).includes(cb.value);
    });
  } else {
    document.getElementById('productCrudTitle').textContent = 'Nouveau produit';
    document.getElementById('prodId').value = '';
    document.getElementById('prodActif').checked = true;
    document.querySelectorAll('.prod-prep').forEach((cb) => {
      cb.checked = ['vivant', 'plume_vide', 'decoupe'].includes(cb.value);
    });
  }

  bootstrap.Modal.getOrCreateInstance(document.getElementById('productCrudModal')).show();
}

document.addEventListener('DOMContentLoaded', () => {
  const today = new Date().toISOString().slice(0, 10);
  const nextWeek = new Date(Date.now() + 7 * 86400 * 1000).toISOString().slice(0, 10);
  document.getElementById('lotDateProd').value = today;
  document.getElementById('lotDateDlc').value = nextWeek;

  loadAllAdminData();
  window.addEventListener('avivaride:auth-changed', loadAllAdminData);
  document.getElementById('btnRefreshAdmin').addEventListener('click', loadAllAdminData);
  document.getElementById('btnFilterAdminOrders').addEventListener('click', loadAdminOrders);
  document.getElementById('btnApplyAlertThreshold').addEventListener('click', loadAdminAlertes);
  document.getElementById('btnNewProduct').addEventListener('click', () => openProductCrud(null));

  document.getElementById('createLotForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const errBox = document.getElementById('lotFormErr');
    errBox.classList.add('d-none');
    try {
      await apiFetch('/admin/lots', {
        method: 'POST',
        body: JSON.stringify({
          id_produit: parseInt(document.getElementById('lotProductSelect').value, 10),
          numero_lot: document.getElementById('lotNumero').value.trim(),
          quantite_initiale: parseInt(document.getElementById('lotQuantite').value, 10),
          date_production: document.getElementById('lotDateProd').value,
          date_limite_cons: document.getElementById('lotDateDlc').value,
        }),
      });
      document.getElementById('lotNumero').value = '';
      document.getElementById('lotQuantite').value = '';
      showToast('Lot enregistré dans le stock FIFO.', 'success');
      await Promise.all([loadAdminLots(), loadAdminAlertes(), loadAdminProducts(), loadDashboard()]);
    } catch (err) {
      errBox.textContent = err.message;
      errBox.classList.remove('d-none');
    }
  });

  document.getElementById('productCrudForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const errBox = document.getElementById('productCrudErr');
    errBox.classList.add('d-none');

    const id = document.getElementById('prodId').value;
    const preps = Array.from(document.querySelectorAll('.prod-prep:checked')).map((cb) => cb.value);
    const payload = {
      designation: document.getElementById('prodDesignation').value.trim(),
      id_categorie: parseInt(document.getElementById('prodCategorie').value, 10),
      unite_vente: document.getElementById('prodUnite').value.trim(),
      calibre: document.getElementById('prodCalibre').value.trim(),
      prix_unitaire: parseFloat(document.getElementById('prodPrix').value),
      description: document.getElementById('prodDescription').value.trim(),
      options_preparation: preps,
      actif: document.getElementById('prodActif').checked,
    };

    try {
      if (id) {
        await apiFetch(`/admin/produits/${id}`, { method: 'PUT', body: JSON.stringify(payload) });
        showToast('Produit mis à jour.', 'success');
      } else {
        await apiFetch('/admin/produits', { method: 'POST', body: JSON.stringify(payload) });
        showToast('Produit créé.', 'success');
      }
      bootstrap.Modal.getOrCreateInstance(document.getElementById('productCrudModal')).hide();
      await loadAdminProducts();
    } catch (err) {
      errBox.textContent = err.message;
      errBox.classList.remove('d-none');
    }
  });
});
