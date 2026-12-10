'use strict';

const CART_KEY = 'avivaride_cart';

function getCart() {
  try {
    const raw = localStorage.getItem(CART_KEY);
    const items = raw ? JSON.parse(raw) : [];
    return Array.isArray(items) ? items : [];
  } catch {
    return [];
  }
}

function saveCart(items) {
  localStorage.setItem(CART_KEY, JSON.stringify(items));
  updateCartUI();
}

function clearCart() {
  localStorage.removeItem(CART_KEY);
  updateCartUI();
}

function addToCart(product, preparation, quantite = 1) {
  const qty = Math.max(1, parseInt(quantite, 10) || 1);
  const items = getCart();
  const idx = items.findIndex(
    (it) => it.id_produit === product.id_produit && it.preparation_choisie === preparation
  );

  if (idx !== -1) {
    items[idx].quantite += qty;
    items[idx].prix_unitaire = product.prix_unitaire;
    items[idx].stock_disponible = product.stock_disponible;
  } else {
    items.push({
      id_produit: product.id_produit,
      designation: product.designation,
      unite_vente: product.unite_vente,
      prix_unitaire: product.prix_unitaire,
      preparation_choisie: preparation,
      quantite: qty,
      stock_disponible: product.stock_disponible,
    });
  }

  saveCart(items);
  showToast(`${product.designation} (${prepLabel(preparation)}) ajouté au panier.`, 'success');
}

function updateCartItemQty(index, deltaOrValue, absolute = false) {
  const items = getCart();
  if (!items[index]) return;
  const nextQty = absolute ? parseInt(deltaOrValue, 10) : items[index].quantite + parseInt(deltaOrValue, 10);
  if (!nextQty || nextQty <= 0) {
    items.splice(index, 1);
  } else {
    items[index].quantite = nextQty;
  }
  saveCart(items);
}

function removeCartItem(index) {
  const items = getCart();
  items.splice(index, 1);
  saveCart(items);
}

function getCartTotalQty() {
  return getCart().reduce((sum, it) => sum + (Number(it.quantite) || 0), 0);
}

function getCartSubtotal() {
  return getCart().reduce((sum, it) => sum + Number(it.prix_unitaire) * Number(it.quantite), 0);
}

function updateCartUI() {
  const badge = document.getElementById('cartBadgeCount');
  if (badge) {
    const count = getCartTotalQty();
    badge.textContent = String(count);
    badge.classList.toggle('d-none', count === 0);
  }

  const container = document.getElementById('offcanvasCartBody');
  const totalEl = document.getElementById('offcanvasCartSubtotal');
  const checkoutBtn = document.getElementById('offcanvasCheckoutBtn');
  if (!container) return;

  const items = getCart();
  if (items.length === 0) {
    container.innerHTML = `
      <div class="text-center text-muted py-5">
        <i class="bi bi-basket fs-1 d-block mb-2"></i>
        Votre panier est vide.
      </div>`;
    if (totalEl) totalEl.textContent = formatFCFA(0);
    if (checkoutBtn) checkoutBtn.classList.add('disabled');
    return;
  }

  container.innerHTML = items.map((it, idx) => `
    <div class="border rounded-3 p-2 mb-2 bg-light">
      <div class="d-flex justify-content-between align-items-start">
        <div>
          <div class="fw-semibold">${escapeHtml(it.designation)}</div>
          <small class="text-muted">${escapeHtml(it.unite_vente)} • ${escapeHtml(prepLabel(it.preparation_choisie))}</small>
        </div>
        <button class="btn btn-sm btn-outline-danger border-0" onclick="removeCartItem(${idx})" title="Retirer">
          <i class="bi bi-trash"></i>
        </button>
      </div>
      <div class="d-flex justify-content-between align-items-center mt-2">
        <div class="input-group input-group-sm" style="width: 110px;">
          <button class="btn btn-outline-secondary" type="button" onclick="updateCartItemQty(${idx}, -1)">-</button>
          <input type="text" class="form-control text-center" value="${Number(it.quantite)}" readonly>
          <button class="btn btn-outline-secondary" type="button" onclick="updateCartItemQty(${idx}, 1)">+</button>
        </div>
        <span class="fw-bold text-success">${formatFCFA(it.prix_unitaire * it.quantite)}</span>
      </div>
    </div>
  `).join('');

  if (totalEl) totalEl.textContent = formatFCFA(getCartSubtotal());
  if (checkoutBtn) checkoutBtn.classList.remove('disabled');
}

document.addEventListener('DOMContentLoaded', updateCartUI);
