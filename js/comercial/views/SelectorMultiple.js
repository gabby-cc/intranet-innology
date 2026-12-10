import { esc } from './util.js';

/*
 * Selección múltiple: las opciones elegidas se ven como etiquetas (con ✕ para quitarlas) y al hacer clic
 * se abre la lista con casillas. Se usa en "Redes sociales" y "Países" de clientes y alianzas.
 *   <div id="..." class="multi"></div>
 */
export class SelectorMultiple {
    constructor(contenedor, { vacio = 'Selecciona una o varias', etiqueta = '' } = {}) {
        this.cont = contenedor;
        this.vacio = vacio;
        this.disponibles = [];   // [{id, nombre}] opciones activas del catálogo
        this.elegidas = [];      // [{id, nombre}]
        if (!contenedor) return;

        contenedor.innerHTML = `
            <div class="multi-caja">
                <div class="multi-chips"></div>
                <button type="button" class="multi-abrir" aria-expanded="false" aria-label="${esc(etiqueta)}: ver opciones">▼</button>
            </div>
            <div class="multi-lista" hidden></div>`;
        this.caja = contenedor.querySelector('.multi-caja');
        this.chips = contenedor.querySelector('.multi-chips');
        this.boton = contenedor.querySelector('.multi-abrir');
        this.lista = contenedor.querySelector('.multi-lista');

        this.caja.addEventListener('click', (e) => {
            const quitar = e.target.closest('[data-quitar]');
            if (quitar) this.alternar(Number(quitar.dataset.quitar), false);
            else this.abrir(this.lista.hidden);
        });
        this.lista.addEventListener('change', (e) => this.alternar(Number(e.target.value), e.target.checked));
        contenedor.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && !this.lista.hidden) { e.stopPropagation(); this.abrir(false); this.boton.focus(); }
        });
        // Se usa la fase de captura: al quitar una etiqueta su botón desaparece y el clic ya no "pertenecería" al componente
        document.addEventListener('click', (e) => { if (!contenedor.contains(e.target)) this.abrir(false); }, true);
        this.pintar();
    }

    /** Opciones del catálogo que se pueden elegir. */
    opciones(lista) {
        this.disponibles = lista.map(({ id, nombre }) => ({ id, nombre }));
        this.pintar();
    }

    /** Pone lo que ya tiene el registro: [{id, nombre}]. */
    poner(elegidas = []) {
        this.elegidas = elegidas.map(({ id, nombre }) => ({ id, nombre }));
        this.abrir(false);
        this.pintar();
    }

    /** Ids elegidos. */
    valores() { return this.elegidas.map((o) => o.id); }

    abrir(abierta) {
        if (!this.cont) return;
        this.lista.hidden = !abierta;
        this.boton.setAttribute('aria-expanded', String(abierta));
        if (abierta) this.lista.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }

    alternar(id, elegir) {
        this.elegidas = this.elegidas.filter((o) => o.id !== id);
        const opcion = this.todas.find((o) => o.id === id);
        if (elegir && opcion) this.elegidas.push(opcion);
        this.pintarChips();
        this.lista.querySelectorAll('input').forEach((i) => { if (Number(i.value) === id) i.checked = elegir; });
    }

    pintar() {
        if (!this.cont) return;
        // Una opción desactivada en el catálogo sigue apareciendo si el registro la tiene, para no perderla
        const inactivas = this.elegidas.filter((e) => !this.disponibles.some((o) => o.id === e.id));
        this.todas = [...this.disponibles, ...inactivas];
        this.lista.innerHTML = this.todas.length === 0
            ? '<p class="multi-vacio">No hay opciones en el catálogo.</p>'
            : this.todas.map((o) => `
                <label class="multi-opcion">
                    <input type="checkbox" value="${o.id}" ${this.elegidas.some((e) => e.id === o.id) ? 'checked' : ''}>
                    ${esc(o.nombre)}${inactivas.includes(o) ? ' (inactiva)' : ''}
                </label>`).join('');
        this.pintarChips();
    }

    pintarChips() {
        this.chips.innerHTML = this.elegidas.length === 0
            ? `<span class="multi-vacio">${esc(this.vacio)}</span>`
            : this.elegidas.map((o) => `<span class="multi-chip">${esc(o.nombre)}<button type="button" data-quitar="${o.id}" aria-label="Quitar ${esc(o.nombre)}">✕</button></span>`).join('');
    }
}
