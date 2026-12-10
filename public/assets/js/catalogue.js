'use strict';

let allProducts = [];

async function loadCategories() {
  const select = document.getElementById('categoryFilter');
  const categories = await apiFetch('/categories');
  categories.forEach((c) => {
    const opt = document.createElement('option');
    opt.value = String(c.id_categorie);
    opt.textContent = `${c.libelle_categorie} (${c.nb_produits})`;
    select.appendChild(opt);
  });
}

async function loadProducts() {
  const loader = document.getElementById('catalogueLoader');
  const grid = document.getElementById('catalogueGrid');
  loader.classList.remove('d-none');
  grid.innerHTML = '';

  const q = document.getElementById('searchInput').value.trim();
  const cat = document.getElementById('categoryFilter').value;
  const dispo = document.getElementById('onlyAvailableSwitch').checked ? '1' : '0';

  const params = new URLSearchParams();
  if (q) params.set('q', q);
  if (cat) params.set('id_categorie', cat);
  if (dispo === '1') params.set('disponible', '1');

  try {
    allProducts = await apiFetch('/produits' + (params.toString() ? '?' + params.toString() : ''));
    loader.classList.add('d-none');
    renderProducts(allProducts);
  } catch (err) {
    loader.classList.add('d-none');
    grid.innerHTML = `<div class="col-12"><div class="alert alert-danger">${escapeHtml(err.message)}</div></div>`;
  }
}

function renderProducts(products) {
  const grid = document.getElementById('catalogueGrid');
  if (!products.length) {
    grid.innerHTML = `
      <div class="col-12">
        <div class="avr-card p-5 text-center text-muted">
          <i class="bi bi-search fs-1 d-block mb-2"></i>
          Aucun produit ne correspond à votre recherche.
        </div>
      </div>`;
    return;
  }

  grid.innerHTML = products.map((p) => {
    const outOfStock = p.stock_disponible <= 0;
    const isGiant = String(p.designation || '').toLowerCase().includes('géant');
    const prepOptions = (p.options_preparation || []).map((opt) =>
      `<option value="${escapeHtml(opt)}">${escapeHtml(prepLabel(opt))}</option>`
    ).join('');

    return `
      <div class="col-sm-6 col-lg-4 col-xl-3">
        <div class="avr-card avr-product-card h-100 p-3 d-flex flex-column">
          <div class="avr-product-thumb${isGiant ? ' avr-product-thumb--giant' : ''} mb-3">
            <img src="${escapeHtml(getSpeciesImage(p.libelle_categorie, p.designation))}" alt="${escapeHtml(p.designation)}" loading="lazy">
            ${isGiant ? '<span class="badge rounded-pill bg-warning text-dark position-absolute top-0 end-0 m-2">Format géant</span>' : ''}
          </div>
          <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
            <span class="badge bg-success-subtle text-success">${escapeHtml(p.libelle_categorie)}</span>
            <span class="badge ${outOfStock ? 'bg-danger-subtle text-danger' : 'bg-light text-dark border'}">
              ${outOfStock ? 'Rupture' : `${p.stock_disponible} en stock`}
            </span>
          </div>
          <h5 class="fw-bold mb-1">${escapeHtml(p.designation)}</h5>
          <div class="small text-muted mb-2">
            ${escapeHtml(p.unite_vente)}${p.calibre ? ' • ' + escapeHtml(p.calibre) : ''}
          </div>
          <div class="small bg-light rounded-2 p-2 mb-3">
            <div><i class="bi bi-calendar-check text-success me-1"></i>Prod. : <strong>${formatDateFr(p.date_production_prochaine)}</strong></div>
            <div><i class="bi bi-clock-history text-warning me-1"></i>Prochaine DLC : <strong>${formatDateFr(p.prochaine_dlc)}</strong></div>
          </div>
          <div class="mt-auto">
            <div class="d-flex justify-content-between align-items-center mb-2">
              <span class="avr-price">${formatFCFA(p.prix_unitaire)}</span>
              <button class="btn btn-link btn-sm p-0 text-decoration-none" onclick="openProductDetail(${p.id_produit})">
                <i class="bi bi-info-circle me-1"></i>Lots FIFO
              </button>
            </div>
            <div class="mb-2">
              <select class="form-select form-select-sm" id="prep-${p.id_produit}" ${outOfStock ? 'disabled' : ''}>
                ${prepOptions}
              </select>
            </div>
            <div class="input-group input-group-sm">
              <input type="number" class="form-control" id="qty-${p.id_produit}" value="1" min="1" max="${Math.max(1, p.stock_disponible)}" ${outOfStock ? 'disabled' : ''}>
              <button class="btn btn-avr fw-semibold" type="button" onclick="handleAddProduct(${p.id_produit})" ${outOfStock ? 'disabled' : ''}>
                <i class="bi bi-cart-plus me-1"></i>Ajouter
              </button>
            </div>
          </div>
        </div>
      </div>
    `;
  }).join('');
}

function handleAddProduct(idProduit) {
  const product = allProducts.find((p) => p.id_produit === idProduit);
  if (!product) return;
  const prep = document.getElementById(`prep-${idProduit}`).value;
  const qty = parseInt(document.getElementById(`qty-${idProduit}`).value, 10) || 1;
  if (qty > product.stock_disponible) {
    showToast(`Stock disponible limité à ${product.stock_disponible}.`, 'warning');
    return;
  }
  addToCart(product, prep, qty);
}

async function openProductDetail(idProduit) {
  const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('productDetailModal'));
  const titleEl = document.getElementById('detailModalTitle');
  const bodyEl = document.getElementById('detailModalBody');
  titleEl.textContent = 'Chargement...';
  bodyEl.innerHTML = '<div class="text-center py-4"><div class="spinner-border text-success"></div></div>';
  modal.show();

  try {
    const p = await apiFetch(`/produits/${idProduit}`);
    titleEl.textContent = p.designation;
    const lotsRows = (p.lots_vendables || []).map((l, idx) => `
      <tr>
        <td><span class="badge ${idx === 0 ? 'bg-success' : 'bg-secondary'}">${idx === 0 ? 'Prochain FIFO' : '#' + (idx + 1)}</span></td>
        <td class="fw-semibold">${escapeHtml(l.numero_lot)}</td>
        <td>${formatDateFr(l.date_production)}</td>
        <td>${formatDateFr(l.date_limite_cons)}</td>
        <td class="text-end fw-bold">${l.quantite_restante}</td>
      </tr>
    `).join('');

    bodyEl.innerHTML = `
      <div class="d-flex gap-3 align-items-center mb-3">
        <img src="${escapeHtml(getSpeciesImage(p.libelle_categorie, p.designation))}" alt="${escapeHtml(p.designation)}" class="rounded-3 border" style="width: 110px; height: 86px; object-fit: cover;">
        <p class="text-muted mb-0">${escapeHtml(p.description || 'Produit fermier frais.')}</p>
      </div>
      <div class="row g-2 mb-3 small">
        <div class="col-4"><div class="border rounded p-2"><strong>Catégorie :</strong><br>${escapeHtml(p.libelle_categorie)}</div></div>
        <div class="col-4"><div class="border rounded p-2"><strong>Unité :</strong><br>${escapeHtml(p.unite_vente)}</div></div>
        <div class="col-4"><div class="border rounded p-2"><strong>Prix :</strong><br>${formatFCFA(p.prix_unitaire)}</div></div>
      </div>
      <h6 class="fw-bold mb-2">Lots vendables (ordre de prélèvement FIFO, DLC ≥ J+1)</h6>
      ${lotsRows ? `
        <div class="table-responsive">
          <table class="table table-sm table-bordered mb-0">
            <thead class="table-light"><tr><th>Priorité</th><th>N° Lot</th><th>Production</th><th>DLC</th><th class="text-end">Dispo</th></tr></thead>
            <tbody>${lotsRows}</tbody>
          </table>
        </div>` : '<div class="alert alert-warning mb-0">Aucun lot vendable actuellement.</div>'}
    `;
  } catch (err) {
    bodyEl.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div>`;
  }
}

document.addEventListener('DOMContentLoaded', async () => {
  await loadCategories();
  const catParam = new URLSearchParams(window.location.search).get('categorie');
  if (catParam) {
    document.getElementById('categoryFilter').value = catParam;
  }
  await loadProducts();

  let searchTimer = null;
  document.getElementById('searchInput').addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(loadProducts, 250);
  });
  document.getElementById('categoryFilter').addEventListener('change', loadProducts);
  document.getElementById('onlyAvailableSwitch').addEventListener('change', loadProducts);
});
