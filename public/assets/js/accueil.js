'use strict';

document.addEventListener('DOMContentLoaded', async () => {
  const catGrid = document.getElementById('homeCategoriesGrid');
  const zonesList = document.getElementById('homeZonesList');

  try {
    const [categories, zones] = await Promise.all([apiFetch('/categories'), apiFetch('/zones')]);

    catGrid.innerHTML = categories.map((c) => `
      <div class="col-sm-6 col-lg-4">
        <a href="catalogue.html?categorie=${c.id_categorie}" class="text-decoration-none text-dark">
          <div class="avr-card avr-product-card p-3 h-100 d-flex gap-3 align-items-center">
            <img src="${escapeHtml(getSpeciesImage(c.libelle_categorie))}" alt="${escapeHtml(c.libelle_categorie)}" class="avr-cat-thumb" loading="lazy">
            <div class="flex-grow-1">
              <div class="d-flex justify-content-between align-items-center mb-1 gap-2">
                <h6 class="fw-bold mb-0 text-success">${escapeHtml(c.libelle_categorie)}</h6>
                <span class="badge bg-success-subtle text-success">${c.nb_produits}</span>
              </div>
              <p class="small text-muted mb-0">${escapeHtml(c.description || '')}</p>
            </div>
          </div>
        </a>
      </div>
    `).join('');

    zonesList.innerHTML = zones.map((z) => `
      <span class="badge bg-light text-dark border px-3 py-2 fw-normal">
        <strong>${escapeHtml(z.commune)}</strong> • ${formatFCFA(z.frais_livraison)}
      </span>
    `).join('');
  } catch (err) {
    catGrid.innerHTML = `<div class="col-12"><div class="alert alert-danger">${escapeHtml(err.message)}</div></div>`;
  }
});
