import { pedir, esc } from '../servidor.js';

/*
 * Buscador global de la barra superior.
 * Busca en TODOS los módulos a los que el usuario tiene acceso (php/busqueda/buscar.php decide qué puede ver):
 * tickets, documentos, noticias, reuniones, usuarios, Recursos Humanos y Comercial.
 * Además muestra las pantallas del menú cuyo nombre coincide (p. ej. "reportes" → Reportes).
 *
 * Al elegir un resultado:
 *   - ticket  → abre el detalle del ticket
 *   - noticia → abre la noticia en el Inicio
 *   - lo demás → va a la pantalla del módulo y deja escrito el registro en su buscador, para que quede a la vista
 */

const ESPERA_MS = 250;   // se espera a que el usuario deje de escribir antes de consultar al servidor

const COLOR_ICONO = {
    'Pantallas': 'pantalla-icon',
    'Tickets': 'ticket-icon',
    'Documentos': 'doc-icon',
    'Noticias': 'noticia-icon',
    'Reuniones': 'reunion-icon',
    'Usuarios': 'usuario-icon',
    'Recursos Humanos': 'rh-icon',
    'Comercial': 'comercial-icon',
};

const sinAcentos = (t) => String(t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').trim();

export class GlobalSearchController {
    constructor() {
        this.searchInput = document.getElementById('global-search');
        this.resultsContainer = document.getElementById('global-search-results');
        this.temporizador = null;
        this.consulta = 0;          // para ignorar respuestas viejas si el usuario siguió escribiendo
        this.resultados = [];       // resultados en el orden en que se muestran (para Enter y flechas)
        this.seleccionado = -1;
        this.init();
    }

    init() {
        if (!this.searchInput || !this.resultsContainer) return;

        this.searchInput.addEventListener('input', () => {
            clearTimeout(this.temporizador);
            const term = this.searchInput.value.trim();
            if (term.length < 2) {
                this.consulta++;
                this.cerrar();
                return;
            }
            this.temporizador = setTimeout(() => this.performSearch(term), ESPERA_MS);
        });

        this.searchInput.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                this.cerrar();
                this.searchInput.blur();
            } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                if (!this.resultados.length) return;
                e.preventDefault();
                const paso = e.key === 'ArrowDown' ? 1 : -1;
                this.marcar((this.seleccionado + paso + this.resultados.length) % this.resultados.length);
            } else if (e.key === 'Enter') {
                const r = this.resultados[this.seleccionado >= 0 ? this.seleccionado : 0];
                if (r) {
                    e.preventDefault();
                    this.abrir(r);
                }
            }
        });

        this.searchInput.addEventListener('focus', () => {
            if (this.resultsContainer.innerHTML.trim() !== '' && this.searchInput.value.trim().length >= 2) {
                this.resultsContainer.classList.add('active');
            }
        });

        // Atajo "/" para ir al buscador (salvo que se esté escribiendo en otro campo)
        document.addEventListener('keydown', (e) => {
            if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
            const el = document.activeElement;
            if (el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT' || el.isContentEditable)) return;
            e.preventDefault();
            this.searchInput.focus();
        });

        document.addEventListener('click', (e) => {
            if (!this.searchInput.contains(e.target) && !this.resultsContainer.contains(e.target)) {
                this.resultsContainer.classList.remove('active');
            }
        });

        this.resultsContainer.addEventListener('click', (e) => {
            const item = e.target.closest('.search-result-item');
            if (!item) return;
            const r = this.resultados[Number(item.dataset.indice)];
            if (r) this.abrir(r);
        });
    }

    cerrar() {
        this.resultsContainer.classList.remove('active');
        this.resultsContainer.innerHTML = '';
        this.resultados = [];
        this.seleccionado = -1;
    }

    /** Pantallas del menú lateral que el usuario puede ver y cuyo nombre coincide con lo escrito. */
    buscarPantallas(term) {
        const buscado = sinAcentos(term);
        const vistas = [];
        document.querySelectorAll('.sidebar .menu-item[data-target]').forEach(item => {
            // Oculta por permisos (ella misma o su sección del menú)
            if (item.style.display === 'none' || item.closest('.menu-section')?.style.display === 'none') return;
            const nombre = item.textContent.replace(/\s+/g, ' ').trim();
            const seccion = item.closest('.menu-section')?.querySelector('.menu-title')?.textContent.trim() || '';
            if (sinAcentos(nombre).includes(buscado) || sinAcentos(seccion).includes(buscado)) {
                vistas.push({ icono: '→', titulo: nombre, detalle: seccion ? `Ir a la pantalla · ${seccion}` : 'Ir a la pantalla', vista: item.dataset.target });
            }
        });
        return vistas;
    }

    async performSearch(term) {
        const numero = ++this.consulta;
        this.resultsContainer.innerHTML = '<div class="search-no-results">Buscando…</div>';
        this.resultsContainer.classList.add('active');

        const grupos = [];
        const pantallas = this.buscarPantallas(term);
        if (pantallas.length) grupos.push({ nombre: 'Pantallas', total: pantallas.length, items: pantallas.slice(0, 4) });

        let error = null;
        try {
            const data = await pedir('php/busqueda/buscar.php?q=' + encodeURIComponent(term));
            grupos.push(...(data.grupos || []));
        } catch (e) {
            error = e;
            console.warn('Buscador global:', e);
        }
        if (numero !== this.consulta) return;   // ya hay una búsqueda más nueva

        this.render(grupos, error);
    }

    render(grupos, error) {
        this.resultados = [];
        this.seleccionado = -1;
        let html = '';

        grupos.forEach(grupo => {
            const extra = grupo.total > grupo.items.length ? ` <em>(${grupo.items.length} de ${grupo.total})</em>` : '';
            html += `<div class="search-header">${esc(grupo.nombre)}${extra}</div>`;
            grupo.items.forEach(item => {
                const indice = this.resultados.push(item) - 1;
                html += `
                    <div class="search-result-item" data-indice="${indice}" role="option">
                        <div class="search-result-icon ${COLOR_ICONO[grupo.nombre] || 'doc-icon'}">${esc(item.icono)}</div>
                        <div class="search-result-info">
                            <strong>${esc(item.titulo)}</strong>
                            <span>${esc(item.detalle)}</span>
                        </div>
                    </div>`;
            });
        });

        if (!this.resultados.length) {
            html = `<div class="search-no-results">${error ? 'No se pudo completar la búsqueda: ' + esc(error.message) : 'No se encontraron resultados.'}</div>`;
        }
        this.resultsContainer.innerHTML = html;
        this.resultsContainer.classList.add('active');
    }

    marcar(indice) {
        const items = this.resultsContainer.querySelectorAll('.search-result-item');
        items.forEach(el => el.classList.remove('seleccionado'));
        this.seleccionado = indice;
        const el = items[indice];
        if (el) {
            el.classList.add('seleccionado');
            el.scrollIntoView({ block: 'nearest' });
        }
    }

    abrir(r) {
        this.searchInput.value = '';
        this.cerrar();
        this.searchInput.blur();

        if (typeof window.switchView === 'function') window.switchView(r.vista);

        // Ticket: se abre el detalle (si todavía no está en la lista, se recargan los tickets primero)
        if (r.ticket && window.ticketDetailController) {
            const abrirTicket = () => window.ticketDetailController.openTicket(r.ticket);
            if (!window.ticketDetailController.model.getTicketById(r.ticket) && typeof window.recargarTickets === 'function') {
                window.recargarTickets().then(abrirTicket);
            } else {
                setTimeout(abrirTicket, 150);
            }
            return;
        }

        // Noticia: se abre en el Inicio
        if (r.noticia && typeof window.abrirNoticia === 'function') {
            window.abrirNoticia(r.noticia);
            return;
        }

        // Lo demás: se escribe el registro en el buscador de esa pantalla para que quede filtrado
        // (filtroExtra: otro filtro que hay que ajustar, p. ej. mostrar inactivos en Trainees)
        [r.filtroExtra, r.filtro].forEach(f => {
            if (!Array.isArray(f)) return;
            const [idCampo, valor] = f;
            const campo = document.getElementById(idCampo);
            if (!campo) return;
            campo.value = valor;
            campo.dispatchEvent(new Event(campo.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
            if (f === r.filtro) campo.scrollIntoView({ block: 'center', behavior: 'smooth' });
        });
    }
}
