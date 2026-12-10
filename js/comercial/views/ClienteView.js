import { htmlDocumentosEmpresa, htmlReunionesEmpresa } from './panelEmpresa.js';
import {
    $, esc, formatearFecha, formatearFechaHora, hoyISO, claseStatus,
    llenarSelect, pintarPaginacion, abrirOverlay, cerrarOverlay, asegurarOpcion,
} from './util.js';
import { SelectorMultiple } from './SelectorMultiple.js';

const ICONO_OJO = '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z"/></svg>';

export class ClienteView {
    constructor() {
        this.tbody = $('clientes-tbody');
        this.modal = $('cliente-modal');
        this.tituloModal = this.modal?.querySelector('.modal-header h2');
        this.btnGuardar = $('btn-guardar-cliente');

        this.filtros = {
            texto: $('filter-cliente-texto'),
            pais: $('filter-cliente-pais'),
            giro: $('filter-cliente-giro'),
            status: $('filter-cliente-status'),
            erp: $('filter-cliente-erp'),
            intento: $('filter-cliente-intento'),
            desde: $('filter-cliente-desde'),
            hasta: $('filter-cliente-hasta'),
        };

        // clave de la API -> campo del formulario
        this.campos = {
            empresa: $('cliente-empresa'),
            id_giro: $('cliente-giro'),
            estado_region: $('cliente-estado-region'),
            ubicacion: $('cliente-ubicacion'),
            sitio_web: $('cliente-sitio-web'),
            contacto_nombre: $('cliente-contacto'),
            contacto_correo: $('cliente-contacto-correo'),
            cargo: $('cliente-cargo'),
            id_erp: $('cliente-erp'),
            version_erp: $('cliente-version-erp'),
            fecha: $('cliente-fecha'),
            id_status_comercial: $('cliente-status'),
            id_intento: $('cliente-intento'),
            comentario: $('cliente-comentario'),
            observaciones: $('cliente-observaciones'),
        };

        // Países y redes sociales: se pueden elegir varios
        this.paises = new SelectorMultiple($('cliente-paises'), { vacio: 'Selecciona uno o varios países', etiqueta: 'Países' });
        this.redes = new SelectorMultiple($('cliente-redes'), { vacio: 'Selecciona una o varias redes sociales', etiqueta: 'Redes sociales' });

        this.tabs = document.querySelectorAll('.cexp-tab');
        this.tabs.forEach((t) => t.addEventListener('click', () => this.activarPestana(t.dataset.tab)));
    }

    /* ---------- Catálogos en filtros y formulario ---------- */
    llenarCatalogos(cat) {
        const f = this.filtros;
        llenarSelect(f.pais, cat.todos('paises'), 'Todos los países');
        llenarSelect(f.giro, cat.todos('giros'), 'Todos los giros');
        llenarSelect(f.status, cat.todos('status'), 'Todos los estados');
        llenarSelect(f.erp, cat.todos('erp'), 'Todos los ERP');
        llenarSelect(f.intento, cat.todos('intentos'), 'Todos los intentos');

        const c = this.campos;
        llenarSelect(c.id_giro, cat.activos('giros', 'clientes'), 'Selecciona un giro');
        this.paises.opciones(cat.activos('paises', 'clientes'));
        this.redes.opciones(cat.activos('redes', 'clientes'));
        llenarSelect(c.id_erp, cat.activos('erp', 'clientes'), 'Sin ERP / No sabe');
        llenarSelect(c.id_status_comercial, cat.activos('status', 'clientes'), 'Sin estado');
        llenarSelect(c.id_intento, cat.activos('intentos', 'clientes'), 'Sin intento');
        llenarSelect($('seg-cliente-intento'), cat.activos('intentos', 'clientes'), 'Intento (opcional)');
        llenarSelect($('seg-cliente-status'), cat.activos('status', 'clientes'), 'Estado (sin cambios)');
        llenarSelect($('cexp-select-status'), cat.activos('status', 'clientes'), 'Sin estado');
    }

    /* ---------- Eventos (el controlador decide qué hacer) ---------- */
    alCambiarFiltros(cb) {
        Object.values(this.filtros).forEach((el) => {
            if (!el) return;
            el.addEventListener('input', cb);
            el.addEventListener('change', cb);
        });
    }
    alLimpiarFiltros(cb) { $('btn-limpiar-filtros-clientes')?.addEventListener('click', cb); }
    alClicNuevo(cb) { $('btn-nuevo-cliente')?.addEventListener('click', cb); }
    alClicExportar(cb) { $('btn-exportar-clientes')?.addEventListener('click', cb); }
    alGuardar(cb) { this.btnGuardar?.addEventListener('click', cb); }
    alCerrarModal(cb) {
        ['btn-cerrar-modal-cliente', 'btn-cancelar-modal-cliente'].forEach((id) => $(id)?.addEventListener('click', cb));
        this.modal?.addEventListener('click', (e) => { if (e.target === this.modal) cb(); });
    }
    alClicTabla(cb) {
        this.tbody?.addEventListener('click', (e) => {
            const btn = e.target.closest('button[data-action]');
            if (btn) cb(btn.dataset.action, Number(btn.dataset.id));
        });
    }
    alVolver(cb) { $('btn-volver-clientes')?.addEventListener('click', cb); }
    alEditarExpediente(cb) { $('btn-editar-cliente')?.addEventListener('click', cb); }
    alEliminarExpediente(cb) { $('btn-eliminar-cliente')?.addEventListener('click', cb); }
    alCambiarStatusExpediente(cb) {
        $('cexp-select-status')?.addEventListener('change', (e) => cb(e.target.value));
    }
    alGuardarSeguimiento(cb) { $('btn-seg-cliente-guardar')?.addEventListener('click', cb); }

    /* ---------- Filtros ---------- */
    obtenerFiltros() {
        const f = this.filtros;
        const v = (el) => el?.value || '';
        return {
            texto: v(f.texto), pais: v(f.pais), giro: v(f.giro), status: v(f.status),
            erp: v(f.erp), intento: v(f.intento), desde: v(f.desde), hasta: v(f.hasta),
        };
    }
    limpiarFiltros() {
        Object.values(this.filtros).forEach((el) => { if (el) el.value = ''; });
    }

    /* ---------- Tabla, contadores y paginación ---------- */
    renderContadores({ total, efectivo, espera, propuesta }) {
        $('count-clientes-total').textContent = total;
        $('count-clientes-efectivo').textContent = efectivo;
        $('count-clientes-espera').textContent = espera;
        $('count-clientes-propuesta').textContent = propuesta;
    }

    renderTabla(registros) {
        if (!this.tbody) return;
        if (registros.length === 0) {
            this.tbody.innerHTML = '<tr><td colspan="11" style="text-align:center;padding:40px;color:#9CA3AF;">No se encontraron empresas.</td></tr>';
            return;
        }
        this.tbody.innerHTML = registros.map((c) => `
            <tr class="ticket-row">
                <td class="ticket-id">${esc(c.numero_registro || '-')}</td>
                <td>${formatearFecha(c.fecha)}</td>
                <td><strong>${esc(c.empresa)}</strong></td>
                <td>${esc(c.giro || '-')}</td>
                <td>${esc(c.contacto_nombre || '-')}</td>
                <td>${esc(c.cargo || '-')}</td>
                <td style="white-space: normal; min-width: 110px;">${esc(c.pais || '-')}</td>
                <td>${esc(c.erp || '-')}</td>
                <td>${c.status ? `<span class="${claseStatus(c.status)}">${esc(c.status)}</span>` : '-'}</td>
                <td>${c.intento ? `<span class="badge-intento">${esc(c.intento)}</span>` : '-'}</td>
                <td>
                    <button class="btn-action" data-action="ver" data-id="${c.id}" title="Consultar expediente"
                        style="padding: 8px 14px; background: var(--primary-red); color: white; border-radius: 6px; font-weight: 600; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 6px;">
                        ${ICONO_OJO} Consultar
                    </button>
                </td>
            </tr>`).join('');
    }

    mostrarError(mensaje) {
        if (this.tbody) {
            this.tbody.innerHTML = `<tr><td colspan="11" style="text-align:center;padding:40px;color:#C8102E;white-space:normal;">No se pudieron cargar las empresas: ${esc(mensaje)}</td></tr>`;
        }
    }

    renderPaginacion(datos, alCambiarPagina) {
        pintarPaginacion($('clientes-pagination-info'), $('clientes-pagination'), datos, alCambiarPagina);
    }

    /* ---------- Modal (nueva / editar) ---------- */
    abrirModal(cliente = null) {
        if (!this.modal) return;
        const c = this.campos;
        this.asegurarOpciones(cliente);
        Object.values(c).forEach((el) => { if (el) el.value = ''; });

        this.paises.poner(cliente?.paises || []);
        this.redes.poner(cliente?.redes || []);
        c.fecha.value = hoyISO();
        $('cliente-numero').value = cliente ? (cliente.numero_registro || '') : 'Se genera automáticamente';

        // Al registrar: comentario inicial. Al editar: observaciones generales (el historial se maneja en Seguimiento).
        $('grp-cliente-comentario').style.display = cliente ? 'none' : '';
        $('grp-cliente-observaciones').style.display = cliente ? '' : 'none';

        if (cliente) {
            Object.keys(c).forEach((k) => {
                if (!c[k] || k === 'comentario') return;
                c[k].value = cliente[k] ?? '';
            });
            c.fecha.value = String(cliente.fecha || hoyISO()).slice(0, 10);
        }
        if (this.tituloModal) this.tituloModal.textContent = cliente ? 'Editar empresa' : 'Nueva empresa';
        abrirOverlay(this.modal);
    }

    cerrarModal() { cerrarOverlay(this.modal); }

    leerFormulario() {
        const datos = {};
        Object.entries(this.campos).forEach(([k, el]) => { datos[k] = (el?.value || '').trim(); });
        datos.paises = this.paises.valores();
        datos.redes = this.redes.valores();
        return datos;
    }

    bloquearGuardar(bloqueado) {
        if (!this.btnGuardar) return;
        this.btnGuardar.disabled = bloqueado;
        this.btnGuardar.textContent = bloqueado ? 'Guardando…' : 'Guardar';
    }

    /* ---------- Expediente ---------- */
    renderExpediente(c) {
        const poner = (id, texto) => { $(id).textContent = texto; };
        poner('cexp-numero', c.numero_registro || '-');
        poner('cexp-empresa', c.empresa);
        poner('cexp-fecha-registro', formatearFecha(c.fecha_registro));
        poner('cexp-registrado-por', c.usuario_registro || '-');

        poner('cexp-d-empresa', c.empresa);
        poner('cexp-d-giro', c.giro || '-');
        poner('cexp-d-pais', c.pais || '-');
        poner('cexp-d-estado-region', c.estado_region || '-');
        poner('cexp-d-ubicacion', c.ubicacion || '-');

        poner('cexp-d-contacto', c.contacto_nombre || '-');
        poner('cexp-d-cargo', c.cargo || '-');
        poner('cexp-d-correo', c.contacto_correo || '-');
        poner('cexp-d-red', c.red_social || '-');

        poner('cexp-d-erp', c.erp || '-');
        poner('cexp-d-version', c.version_erp || '-');

        poner('cexp-d-fecha', formatearFecha(c.fecha));
        poner('cexp-d-intento', c.intento || '-');
        poner('cexp-d-observaciones', c.observaciones || 'Sin observaciones.');

        const web = $('cexp-d-sitio');
        if (c.sitio_web) {
            web.innerHTML = `<a href="${esc(c.sitio_web)}" target="_blank" rel="noopener noreferrer" style="color: var(--primary-red);">${esc(c.sitio_web)}</a>`;
        } else {
            web.textContent = '-';
        }

        const badge = $('cexp-status');
        badge.textContent = c.status || 'Sin estado';
        badge.className = claseStatus(c.status);

        const select = $('cexp-select-status');
        asegurarOpcion(select, c.id_status_comercial, c.status);
        if (select) select.value = c.id_status_comercial ?? '';
    }

    activarPestana(nombre) {
        this.tabs.forEach((tab) => {
            const activa = tab.dataset.tab === nombre;
            tab.classList.toggle('active', activa);
            tab.style.color = activa ? 'var(--primary-red)' : 'var(--text-light)';
            tab.style.borderBottomColor = activa ? 'var(--primary-red)' : 'transparent';
        });
        ['general', 'seguimiento', 'documentos', 'reuniones'].forEach((n) => {
            const panel = $('cexp-panel-' + n);
            if (panel) panel.style.display = n === nombre ? 'block' : 'none';
        });
    }

    /* ---------- Seguimiento ---------- */
    renderSeguimiento(lista) {
        const cont = $('seg-cliente-lista');
        if (!cont) return;
        if (lista.length === 0) {
            cont.innerHTML = '<p style="color:#9CA3AF;text-align:center;padding:25px;">Aún no hay comentarios de seguimiento.</p>';
            return;
        }
        cont.innerHTML = lista.map((s, i) => `
            <div class="seg-item">
                <div class="seg-meta">
                    <strong style="color: var(--text-dark);">${i + 1}. ${esc(s.intento || 'Seguimiento')}</strong>
                    <span>${formatearFechaHora(s.fecha_comentario)}</span>
                    <span>· ${esc(s.usuario || '-')}</span>
                </div>
                <p>${esc(s.comentario)}</p>
            </div>`).join('');
    }

    leerSeguimiento() {
        return {
            comentario: ($('seg-cliente-texto')?.value || '').trim(),
            id_intento: $('seg-cliente-intento')?.value || '',
            id_status_comercial: $('seg-cliente-status')?.value || '',
        };
    }

    limpiarSeguimiento() {
        ['seg-cliente-texto', 'seg-cliente-intento', 'seg-cliente-status'].forEach((id) => { if ($(id)) $(id).value = ''; });
    }

    bloquearSeguimiento(bloqueado) {
        const b = $('btn-seg-cliente-guardar');
        if (!b) return;
        b.disabled = bloqueado;
        b.textContent = bloqueado ? 'Guardando…' : 'Agregar seguimiento';
    }

    /* ---------- Documentos y reuniones del expediente ---------- */
    renderDocumentos(lista, puedeEliminar) { $('cexp-docs-lista').innerHTML = htmlDocumentosEmpresa(lista, puedeEliminar); }
    renderReuniones(lista) { $('cexp-reu-lista').innerHTML = htmlReunionesEmpresa(lista); }
    alSubirDocumento(cb) { $('btn-cexp-doc-subir')?.addEventListener('click', cb); }
    alClicDocumentos(cb) {
        $('cexp-docs-lista')?.addEventListener('click', (e) => {
            const b = e.target.closest('[data-doc-eliminar]');
            if (b) cb(Number(b.dataset.docEliminar));
        });
    }
    leerDocumento() {
        return { tipo_documento: $('cexp-doc-tipo').value, archivo: $('cexp-doc-archivo').files?.[0] || null };
    }
    limpiarDocumento() { $('cexp-doc-tipo').value = ''; $('cexp-doc-archivo').value = ''; }
    bloquearDocumento(b) {
        const btn = $('btn-cexp-doc-subir');
        btn.disabled = b; btn.textContent = b ? 'Subiendo…' : 'Subir documento';
    }

    /* Al editar, si el registro usa una opción desactivada, se muestra en el desplegable para no perderla */
    asegurarOpciones(registro) {
        [
            ['id_giro', 'giro'],
            ['id_erp', 'erp'],
            ['id_status_comercial', 'status'],
            ['id_intento', 'intento'],
        ].forEach(([campo, nombre]) => asegurarOpcion(this.campos[campo], registro?.[campo], registro?.[nombre]));
    }
}
