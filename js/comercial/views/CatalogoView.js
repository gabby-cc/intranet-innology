import { $, esc, abrirOverlay, cerrarOverlay } from './util.js';

/* Qué catálogos existen y cómo se explican en pantalla.
   fijo: el catálogo es de una sola cartera; si no, cada opción puede aplicar a Clientes, Alianzas o ambas. */
export const CATALOGOS = {
    giros: { titulo: 'Giro (clientes)', desc: 'Sector al que pertenecen las empresas de la Cartera de Clientes.', fijo: 'clientes' },
    tipos_alianza: { titulo: 'Tipo / giro (alianzas)', desc: 'Giro o tipo de las empresas de la Cartera de Alianzas.', fijo: 'alianzas' },
    paises: {
        titulo: 'País', iso: true, desc: 'País de las empresas.',
        aviso: 'Este catálogo también lo usa el módulo de Tickets: cambiar un nombre o desactivar un país se refleja allá.',
    },
    erp: { titulo: 'ERP', desc: 'Sistemas ERP que utilizan las empresas de la Cartera de Clientes.', fijo: 'clientes' },
    redes: { titulo: 'Red social', desc: 'Medio por el que se contacta a la empresa.' },
    status: {
        titulo: 'Estado comercial', desc: 'Situación actual del seguimiento de la empresa.',
        aviso: 'Este catálogo está pendiente de validar con el área Comercial. Cada opción se puede renombrar o desactivar sin perder el historial.',
    },
    intentos: { titulo: 'Intento de contacto', desc: 'Etapa o número de acercamientos realizados.' },
};

export class CatalogoView {
    constructor() {
        this.tbody = $('cat-tbody');
        this.modal = $('opcion-modal');
        this.items = document.querySelectorAll('.cat-item');
    }

    /* ---------- Eventos ---------- */
    alElegirCatalogo(cb) { this.items.forEach((b) => b.addEventListener('click', () => cb(b.dataset.cat))); }
    alBuscar(cb) { $('filter-cat-texto')?.addEventListener('input', cb); }
    alClicNueva(cb) { $('btn-nueva-opcion')?.addEventListener('click', cb); }
    alClicTabla(cb) {
        this.tbody?.addEventListener('click', (e) => {
            const b = e.target.closest('button[data-action]');
            if (b) cb(b.dataset.action, Number(b.dataset.id));
        });
    }
    alGuardar(cb) { $('btn-guardar-opcion')?.addEventListener('click', cb); }
    alCerrarModal(cb) {
        ['btn-cerrar-modal-opcion', 'btn-cancelar-modal-opcion'].forEach((id) => $(id)?.addEventListener('click', cb));
        this.modal?.addEventListener('click', (e) => { if (e.target === this.modal) cb(); });
    }

    textoBusqueda() { return ($('filter-cat-texto')?.value || '').toLowerCase().trim(); }

    /* ---------- Pantalla ---------- */
    renderMenu(clave, datos) {
        this.items.forEach((b) => {
            const activo = b.dataset.cat === clave;
            b.classList.toggle('activo', activo);
            const n = (datos[b.dataset.cat] || []).length;
            b.querySelector('.cat-item-n').textContent = n;
        });
    }

    renderCatalogo(clave, opciones, soportaCartera) {
        const meta = CATALOGOS[clave];
        $('cat-titulo').textContent = meta.titulo;
        $('cat-descripcion').textContent = meta.desc;

        const avisos = [];
        if (meta.aviso) avisos.push(meta.aviso);
        if (!meta.fijo && !soportaCartera) {
            avisos.push('Para decidir a qué cartera aplica cada opción falta ejecutar el SQL de ajustes en la base de datos; mientras tanto todas aplican a Clientes y Alianzas.');
        }
        const aviso = $('cat-aviso');
        aviso.innerHTML = avisos.map((a) => `<p>${esc(a)}</p>`).join('');
        aviso.style.display = avisos.length ? 'block' : 'none';

        $('cat-thead').innerHTML = `<tr><th>Nombre</th>${meta.iso ? '<th>Código ISO</th>' : ''}<th>Se usa en</th><th>Registros que la usan</th><th>Estado</th><th>Acciones</th></tr>`;
        const columnas = meta.iso ? 6 : 5;

        if (opciones.length === 0) {
            this.tbody.innerHTML = `<tr><td colspan="${columnas}" style="text-align:center;padding:40px;color:#9CA3AF;">No hay opciones para mostrar.</td></tr>`;
            return;
        }
        this.tbody.innerHTML = opciones.map((o) => `
            <tr class="ticket-row" style="${o.activo ? '' : 'opacity:0.65;'}">
                <td><strong>${esc(o.nombre)}</strong></td>
                ${meta.iso ? `<td>${esc(o.iso || '-')}</td>` : ''}
                <td>${this.badgeCartera(o)}</td>
                <td>${o.en_uso}</td>
                <td><span class="${o.activo ? 'badge-status resuelto' : 'badge-status neutro'}">${o.activo ? 'Activa' : 'Inactiva'}</span></td>
                <td style="white-space:nowrap;">
                    <button class="btn-secondary" style="padding:6px 12px;font-size:0.8rem;" data-action="editar" data-id="${o.id}">Editar</button>
                    <button class="btn-secondary" style="padding:6px 12px;font-size:0.8rem;" data-action="activo" data-id="${o.id}">${o.activo ? 'Desactivar' : 'Activar'}</button>
                </td>
            </tr>`).join('');
    }

    badgeCartera(o) {
        if (o.aplica_clientes && o.aplica_alianzas) return '<span class="badge-status neutro">Clientes y alianzas</span>';
        if (o.aplica_clientes) return '<span class="badge-cartera badge-cartera--cliente">Clientes</span>';
        return '<span class="badge-cartera badge-cartera--alianza">Alianzas</span>';
    }

    /* ---------- Modal ---------- */
    abrirModal(clave, soportaCartera, opcion = null) {
        const meta = CATALOGOS[clave];
        $('opcion-modal-titulo').textContent = (opcion ? 'Editar opción · ' : 'Nueva opción · ') + meta.titulo;
        $('opcion-nombre').value = opcion?.nombre || '';
        $('opcion-iso').value = opcion?.iso || '';
        $('grp-opcion-iso').style.display = meta.iso ? '' : 'none';

        // Las carteras solo se eligen en catálogos compartidos y cuando la base de datos ya las separa
        const elegible = !meta.fijo && soportaCartera;
        $('grp-opcion-carteras').style.display = elegible ? '' : 'none';
        $('opcion-clientes').checked = opcion ? Boolean(opcion.aplica_clientes) : true;
        $('opcion-alianzas').checked = opcion ? Boolean(opcion.aplica_alianzas) : true;
        abrirOverlay(this.modal);
    }
    cerrarModal() { cerrarOverlay(this.modal); }

    leerFormulario() {
        return {
            nombre: $('opcion-nombre').value.trim(),
            iso: $('opcion-iso').value.trim(),
            aplica_clientes: $('opcion-clientes').checked ? 1 : 0,
            aplica_alianzas: $('opcion-alianzas').checked ? 1 : 0,
        };
    }
    bloquearGuardar(b) {
        const btn = $('btn-guardar-opcion');
        btn.disabled = b; btn.textContent = b ? 'Guardando…' : 'Guardar';
    }
    hayCarteraElegible() { return $('grp-opcion-carteras').style.display !== 'none'; }
}
