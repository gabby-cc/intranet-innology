import { htmlDocumentosEmpresa, htmlReunionesEmpresa } from './panelEmpresa.js';
import {
    $, esc, formatearFecha, formatearFechaHora, hoyISO, claseStatus,
    llenarSelect, pintarPaginacion, abrirOverlay, cerrarOverlay, asegurarOpcion,
} from './util.js';
import { SelectorMultiple } from './SelectorMultiple.js';

const ICONO_OJO = '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z"/></svg>';

export class AlianzaView {
    constructor() {
        this.tbody = $('alianzas-tbody');
        this.modal = $('alianza-modal');
        this.tituloModal = this.modal?.querySelector('.modal-header h2');
        this.btnGuardar = $('btn-guardar-alianza');

        this.filtros = {
            texto: $('filter-alianza-texto'),
            pais: $('filter-alianza-pais'),
            tipo: $('filter-alianza-tipo'),
            status: $('filter-alianza-status'),
            intento: $('filter-alianza-intento'),
            desde: $('filter-alianza-desde'),
            hasta: $('filter-alianza-hasta'),
        };

        // clave de la API -> campo del formulario
        this.campos = {
            empresa: $('alianza-empresa'),
            id_tipo_alianza: $('alianza-tipo'),
            estado_region: $('alianza-estado-region'),
            sitio_web: $('alianza-sitio-web'),
            contacto_nombre: $('alianza-contacto'),
            contacto_correo: $('alianza-contacto-correo'),
            cargo: $('alianza-cargo'),
            fecha: $('alianza-fecha'),
            id_status_comercial: $('alianza-status'),
            id_intento: $('alianza-intento'),
            comentario: $('alianza-comentario'),
            observaciones: $('alianza-observaciones'),
        };

        // Países y redes sociales: se pueden elegir varios
        this.paises = new SelectorMultiple($('alianza-paises'), { vacio: 'Selecciona uno o varios países', etiqueta: 'Países' });
        this.redes = new SelectorMultiple($('alianza-redes'), { vacio: 'Selecciona una o varias redes sociales', etiqueta: 'Redes sociales' });

        this.tabs = document.querySelectorAll('.aexp-tab');
        this.tabs.forEach((t) => t.addEventListener('click', () => this.activarPestana(t.dataset.tab)));
    }

    /* ---------- Catálogos en filtros y formulario ---------- */
    llenarCatalogos(cat) {
        const f = this.filtros;
        llenarSelect(f.pais, cat.todos('paises'), 'Todos los países');
        llenarSelect(f.tipo, cat.todos('tipos_alianza'), 'Todos los tipos');
        llenarSelect(f.status, cat.todos('status'), 'Todos los estados');
        llenarSelect(f.intento, cat.todos('intentos'), 'Todos los intentos');

        const c = this.campos;
        llenarSelect(c.id_tipo_alianza, cat.activos('tipos_alianza', 'alianzas'), 'Selecciona un tipo');
        this.paises.opciones(cat.activos('paises', 'alianzas'));
        this.redes.opciones(cat.activos('redes', 'alianzas'));
        llenarSelect(c.id_status_comercial, cat.activos('status', 'alianzas'), 'Sin estado');
        llenarSelect(c.id_intento, cat.activos('intentos', 'alianzas'), 'Sin intento');
        llenarSelect($('seg-alianza-intento'), cat.activos('intentos', 'alianzas'), 'Intento (opcional)');
        llenarSelect($('seg-alianza-status'), cat.activos('status', 'alianzas'), 'Estado (sin cambios)');
        llenarSelect($('aexp-select-status'), cat.activos('status', 'alianzas'), 'Sin estado');
    }

    /* ---------- Eventos (el controlador decide qué hacer) ---------- */
    alCambiarFiltros(cb) {
        Object.values(this.filtros).forEach((el) => {
            if (!el) return;
            el.addEventListener('input', cb);
            el.addEventListener('change', cb);
        });
    }
    alLimpiarFiltros(cb) { $('btn-limpiar-filtros-alianzas')?.addEventListener('click', cb); }
    alClicNuevo(cb) { $('btn-nuevo-alianza')?.addEventListener('click', cb); }
    alClicExportar(cb) { $('btn-exportar-alianzas')?.addEventListener('click', cb); }
    alGuardar(cb) { this.btnGuardar?.addEventListener('click', cb); }
    alCerrarModal(cb) {
        ['btn-cerrar-modal-alianza', 'btn-cancelar-modal-alianza'].forEach((id) => $(id)?.addEventListener('click', cb));
        this.modal?.addEventListener('click', (e) => { if (e.target === this.modal) cb(); });
    }
    alClicTabla(cb) {
        this.tbody?.addEventListener('click', (e) => {
            const btn = e.target.closest('button[data-action]');
            if (btn) cb(btn.dataset.action, Number(btn.dataset.id));
        });
    }
    alVolver(cb) { $('btn-volver-alianzas')?.addEventListener('click', cb); }
    alEditarExpediente(cb) { $('btn-editar-alianza')?.addEventListener('click', cb); }
    alEliminarExpediente(cb) { $('btn-eliminar-alianza')?.addEventListener('click', cb); }
    alCambiarStatusExpediente(cb) {
        $('aexp-select-status')?.addEventListener('change', (e) => cb(e.target.value));
    }
    alGuardarSeguimiento(cb) { $('btn-seg-alianza-guardar')?.addEventListener('click', cb); }

    /* ---------- Filtros ---------- */
    obtenerFiltros() {
        const f = this.filtros;
        const v = (el) => el?.value || '';
        return {
            texto: v(f.texto), pais: v(f.pais), tipo: v(f.tipo), status: v(f.status),
            intento: v(f.intento), desde: v(f.desde), hasta: v(f.hasta),
        };
    }
    limpiarFiltros() {
        Object.values(this.filtros).forEach((el) => { if (el) el.value = ''; });
    }

    /* ---------- Tabla, contadores y paginación ---------- */
    renderContadores({ total, efectivo, espera, propuesta }) {
        $('count-alianzas-total').textContent = total;
        $('count-alianzas-efectivo').textContent = efectivo;
        $('count-alianzas-espera').textContent = espera;
        $('count-alianzas-propuesta').textContent = propuesta;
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
                <td>${esc(c.tipo || '-')}</td>
                <td>${esc(c.contacto_nombre || '-')}</td>
                <td>${esc(c.cargo || '-')}</td>
                <td style="white-space: normal; min-width: 110px;">${esc(c.pais || '-')}</td>
                <td style="white-space: normal; min-width: 130px;">${esc(c.red_social || '-')}</td>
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
        pintarPaginacion($('alianzas-pagination-info'), $('alianzas-pagination'), datos, alCambiarPagina);
    }

    /* ---------- Modal (nueva / editar) ---------- */
    abrirModal(alianza = null) {
        if (!this.modal) return;
        const c = this.campos;
        this.asegurarOpciones(alianza);
        Object.values(c).forEach((el) => { if (el) el.value = ''; });

        this.paises.poner(alianza?.paises || []);
        this.redes.poner(alianza?.redes || []);
        c.fecha.value = hoyISO();
        $('alianza-numero').value = alianza ? (alianza.numero_registro || '') : 'Se genera automáticamente';

        // Al registrar: comentario inicial. Al editar: observaciones generales (el historial se maneja en Seguimiento).
        $('grp-alianza-comentario').style.display = alianza ? 'none' : '';
        $('grp-alianza-observaciones').style.display = alianza ? '' : 'none';

        if (alianza) {
            Object.keys(c).forEach((k) => {
                if (!c[k] || k === 'comentario') return;
                c[k].value = alianza[k] ?? '';
            });
            c.fecha.value = String(alianza.fecha || hoyISO()).slice(0, 10);
        }
        if (this.tituloModal) this.tituloModal.textContent = alianza ? 'Editar empresa' : 'Nueva empresa';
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
        poner('aexp-numero', c.numero_registro || '-');
        poner('aexp-empresa', c.empresa);
        poner('aexp-fecha-registro', formatearFecha(c.fecha_registro));
        poner('aexp-registrado-por', c.usuario_registro || '-');

        poner('aexp-d-empresa', c.empresa);
        poner('aexp-d-tipo', c.tipo || '-');
        poner('aexp-d-pais', c.pais || '-');
        poner('aexp-d-estado-region', c.estado_region || '-');

        poner('aexp-d-contacto', c.contacto_nombre || '-');
        poner('aexp-d-cargo', c.cargo || '-');
        poner('aexp-d-correo', c.contacto_correo || '-');
        poner('aexp-d-red', c.red_social || '-');

        poner('aexp-d-fecha', formatearFecha(c.fecha));
        poner('aexp-d-intento', c.intento || '-');
        poner('aexp-d-observaciones', c.observaciones || 'Sin observaciones.');

        const web = $('aexp-d-sitio');
        if (c.sitio_web) {
            web.innerHTML = `<a href="${esc(c.sitio_web)}" target="_blank" rel="noopener noreferrer" style="color: var(--primary-red);">${esc(c.sitio_web)}</a>`;
        } else {
            web.textContent = '-';
        }

        const badge = $('aexp-status');
        badge.textContent = c.status || 'Sin estado';
        badge.className = claseStatus(c.status);

        const select = $('aexp-select-status');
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
            const panel = $('aexp-panel-' + n);
            if (panel) panel.style.display = n === nombre ? 'block' : 'none';
        });
    }

    /* ---------- Seguimiento ---------- */
    renderSeguimiento(lista) {
        const cont = $('seg-alianza-lista');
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
            comentario: ($('seg-alianza-texto')?.value || '').trim(),
            id_intento: $('seg-alianza-intento')?.value || '',
            id_status_comercial: $('seg-alianza-status')?.value || '',
        };
    }

    limpiarSeguimiento() {
        ['seg-alianza-texto', 'seg-alianza-intento', 'seg-alianza-status'].forEach((id) => { if ($(id)) $(id).value = ''; });
    }

    bloquearSeguimiento(bloqueado) {
        const b = $('btn-seg-alianza-guardar');
        if (!b) return;
        b.disabled = bloqueado;
        b.textContent = bloqueado ? 'Guardando…' : 'Agregar seguimiento';
    }

    /* ---------- Documentos y reuniones del expediente ---------- */
    renderDocumentos(lista, puedeEliminar) { $('aexp-docs-lista').innerHTML = htmlDocumentosEmpresa(lista, puedeEliminar); }
    renderReuniones(lista) { $('aexp-reu-lista').innerHTML = htmlReunionesEmpresa(lista); }
    alSubirDocumento(cb) { $('btn-aexp-doc-subir')?.addEventListener('click', cb); }
    alClicDocumentos(cb) {
        $('aexp-docs-lista')?.addEventListener('click', (e) => {
            const b = e.target.closest('[data-doc-eliminar]');
            if (b) cb(Number(b.dataset.docEliminar));
        });
    }
    leerDocumento() {
        return { tipo_documento: $('aexp-doc-tipo').value, archivo: $('aexp-doc-archivo').files?.[0] || null };
    }
    limpiarDocumento() { $('aexp-doc-tipo').value = ''; $('aexp-doc-archivo').value = ''; }
    bloquearDocumento(b) {
        const btn = $('btn-aexp-doc-subir');
        btn.disabled = b; btn.textContent = b ? 'Subiendo…' : 'Subir documento';
    }

    /* Al editar, si el registro usa una opción desactivada, se muestra en el desplegable para no perderla */
    asegurarOpciones(registro) {
        [
            ['id_tipo_alianza', 'tipo'],
            ['id_status_comercial', 'status'],
            ['id_intento', 'intento'],
        ].forEach(([campo, nombre]) => asegurarOpcion(this.campos[campo], registro?.[campo], registro?.[nombre]));
    }
}
