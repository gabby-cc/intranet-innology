import {
    $, esc, formatearFecha, formatearFechaHora, llenarSelect, pintarPaginacion, abrirOverlay, cerrarOverlay, claseEstatus,
} from './util.js';
import { accionesDocumento } from './panelEmpresa.js';
import { urlDescarga } from '../api.js';

export class DocumentoView {
    constructor() {
        this.tbodyDocs = $('documentos-tbody');
        this.tbodyPlant = $('plantillas-tbody');
        this.modalDoc = $('documento-modal');
        this.modalPlant = $('plantilla-modal');
        this.tabs = document.querySelectorAll('.doc-tab');
        this.tabs.forEach((t) => t.addEventListener('click', () => this.activarPestana(t.dataset.tab)));
    }

    /* ---------- Pestañas ---------- */
    activarPestana(nombre) {
        this.tabs.forEach((tab) => {
            const activa = tab.dataset.tab === nombre;
            tab.style.color = activa ? 'var(--primary-red)' : 'var(--text-light)';
            tab.style.borderBottomColor = activa ? 'var(--primary-red)' : 'transparent';
        });
        ['empresas', 'plantillas'].forEach((n) => {
            const p = $('doc-panel-' + n);
            if (p) p.style.display = n === nombre ? 'block' : 'none';
        });
    }

    /* ---------- Eventos ---------- */
    alCambiarFiltrosDocs(cb) {
        ['filter-doc-texto', 'filter-doc-tipo', 'filter-doc-cartera'].forEach((id) => {
            $(id)?.addEventListener('input', cb);
            $(id)?.addEventListener('change', cb);
        });
    }
    alLimpiarFiltrosDocs(cb) { $('btn-limpiar-filtros-docs')?.addEventListener('click', cb); }
    alCambiarFiltrosPlant(cb) {
        ['filter-plantilla-texto', 'filter-plantilla-categoria'].forEach((id) => {
            $(id)?.addEventListener('input', cb);
            $(id)?.addEventListener('change', cb);
        });
    }
    alClicSubirDocumento(cb) { $('btn-subir-documento')?.addEventListener('click', cb); }
    // En intranet.html RH ya usa "btn-subir-plantilla", por eso el de Comercial lleva "com-"
    alClicSubirPlantilla(cb) { $('com-btn-subir-plantilla')?.addEventListener('click', cb); }
    alClicTablaDocs(cb) {
        this.tbodyDocs?.addEventListener('click', (e) => {
            const b = e.target.closest('[data-doc-eliminar]');
            if (b) cb(Number(b.dataset.docEliminar));
        });
    }
    alClicTablaPlantillas(cb) {
        this.tbodyPlant?.addEventListener('click', (e) => {
            const b = e.target.closest('button[data-action]');
            if (b) cb(b.dataset.action, Number(b.dataset.id));
        });
    }
    alCambiarTipoCartera(cb) { $('doc-tipo-cartera')?.addEventListener('change', cb); }
    alGuardarDocumento(cb) { $('btn-guardar-documento')?.addEventListener('click', cb); }
    alGuardarPlantilla(cb) { $('btn-guardar-plantilla')?.addEventListener('click', cb); }
    alCerrarModales(cbDoc, cbPlant) {
        ['btn-cerrar-modal-documento', 'btn-cancelar-modal-documento'].forEach((id) => $(id)?.addEventListener('click', cbDoc));
        ['btn-cerrar-modal-plantilla', 'btn-cancelar-modal-plantilla'].forEach((id) => $(id)?.addEventListener('click', cbPlant));
        this.modalDoc?.addEventListener('click', (e) => { if (e.target === this.modalDoc) cbDoc(); });
        this.modalPlant?.addEventListener('click', (e) => { if (e.target === this.modalPlant) cbPlant(); });
    }

    /* ---------- Filtros ---------- */
    obtenerFiltrosDocs() {
        const v = (id) => $(id)?.value || '';
        return { texto: v('filter-doc-texto'), tipo: v('filter-doc-tipo'), cartera: v('filter-doc-cartera') };
    }
    limpiarFiltrosDocs() { ['filter-doc-texto', 'filter-doc-tipo', 'filter-doc-cartera'].forEach((id) => { if ($(id)) $(id).value = ''; }); }
    obtenerFiltrosPlant() {
        const v = (id) => $(id)?.value || '';
        return { texto: v('filter-plantilla-texto'), categoria: v('filter-plantilla-categoria') };
    }

    /* ---------- Tabla de documentos ---------- */
    renderDocumentos(registros, puedeEliminar) {
        if (!this.tbodyDocs) return;
        if (registros.length === 0) {
            this.tbodyDocs.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:40px;color:#9CA3AF;">No hay documentos para mostrar.</td></tr>';
            return;
        }
        this.tbodyDocs.innerHTML = registros.map((d) => `
            <tr class="ticket-row">
                <td><strong>${esc(d.nombre_archivo)}</strong></td>
                <td>${esc(d.tipo_documento || '-')}</td>
                <td>${esc(d.empresa)}</td>
                <td><span class="badge-cartera badge-cartera--${d.tipo_cartera === 'Cliente' ? 'cliente' : 'alianza'}">${d.tipo_cartera}</span></td>
                <td>${formatearFechaHora(d.fecha_carga)}</td>
                <td>${esc(d.usuario)}</td>
                <td style="white-space:nowrap;">${accionesDocumento(d, puedeEliminar)}</td>
            </tr>`).join('');
    }
    renderPaginacionDocs(datos, cb) { pintarPaginacion($('documentos-pagination-info'), $('documentos-pagination'), datos, cb); }
    mostrarErrorDocs(m) {
        if (this.tbodyDocs) this.tbodyDocs.innerHTML = `<tr><td colspan="7" style="text-align:center;padding:40px;color:#C8102E;white-space:normal;">No se pudieron cargar los documentos: ${esc(m)}</td></tr>`;
    }

    /* ---------- Tabla de plantillas ---------- */
    renderPlantillas(registros, esAdmin) {
        if (!this.tbodyPlant) return;
        if (registros.length === 0) {
            this.tbodyPlant.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:40px;color:#9CA3AF;">No hay plantillas para mostrar.</td></tr>';
            return;
        }
        this.tbodyPlant.innerHTML = registros.map((p) => `
            <tr class="ticket-row">
                <td><strong>${esc(p.nombre)}</strong>${p.descripcion ? `<div style="font-size:0.78rem;color:var(--text-light);white-space:normal;max-width:320px;">${esc(p.descripcion)}</div>` : ''}</td>
                <td>${esc(p.categoria)}</td>
                <td>${esc(p.archivo)}</td>
                <td>${formatearFecha(p.fecha_carga)}</td>
                <td><span class="${p.activo ? 'badge-status resuelto' : 'badge-status neutro'}">${p.activo ? 'Activa' : 'Inactiva'}</span></td>
                <td style="white-space:nowrap;">
                    <a class="btn-secondary" style="padding:6px 12px;text-decoration:none;font-size:0.8rem;" href="${urlDescarga('plantilla', p.id)}">Descargar</a>
                    ${esAdmin ? `
                    <button class="btn-secondary" style="padding:6px 12px;font-size:0.8rem;" data-action="editar" data-id="${p.id}">Editar</button>
                    <button class="btn-secondary" style="padding:6px 12px;font-size:0.8rem;" data-action="activo" data-id="${p.id}">${p.activo ? 'Desactivar' : 'Activar'}</button>` : ''}
                </td>
            </tr>`).join('');
    }

    /* ---------- Modal: subir documento ---------- */
    llenarEmpresas(lista) { llenarSelect($('doc-empresa'), lista, 'Selecciona una empresa'); }
    abrirModalDocumento() {
        $('doc-tipo-cartera').value = 'cliente';
        $('doc-tipo-documento').value = '';
        $('doc-archivo').value = '';
        abrirOverlay(this.modalDoc);
    }
    cerrarModalDocumento() { cerrarOverlay(this.modalDoc); }
    leerDocumento() {
        return {
            tipo_cartera: $('doc-tipo-cartera').value,
            id_empresa: $('doc-empresa').value,
            tipo_documento: $('doc-tipo-documento').value,
            archivo: $('doc-archivo').files?.[0] || null,
        };
    }
    bloquearGuardarDocumento(b) {
        const btn = $('btn-guardar-documento');
        btn.disabled = b; btn.textContent = b ? 'Subiendo…' : 'Subir';
    }

    /* ---------- Modal: plantilla ---------- */
    abrirModalPlantilla(p = null) {
        $('plantilla-nombre').value = p?.nombre || '';
        $('plantilla-categoria').value = p?.categoria || '';
        $('plantilla-descripcion').value = p?.descripcion || '';
        $('plantilla-activo').value = p ? (p.activo ? '1' : '0') : '1';
        $('plantilla-archivo').value = '';
        $('plantilla-modal-titulo').textContent = p ? 'Editar plantilla' : 'Subir plantilla';
        $('plantilla-archivo-ayuda').textContent = p
            ? `Archivo actual: ${p.archivo}. Déjalo vacío para conservarlo o elige otro para reemplazarlo.` : 'Formatos permitidos: PDF, Word, Excel, PowerPoint o TXT (máx. 10 MB).';
        abrirOverlay(this.modalPlant);
    }
    cerrarModalPlantilla() { cerrarOverlay(this.modalPlant); }
    leerPlantilla() {
        return {
            nombre: $('plantilla-nombre').value.trim(),
            categoria: $('plantilla-categoria').value,
            descripcion: $('plantilla-descripcion').value.trim(),
            activo: $('plantilla-activo').value,
            archivo: $('plantilla-archivo').files?.[0] || null,
        };
    }
    bloquearGuardarPlantilla(b) {
        const btn = $('btn-guardar-plantilla');
        btn.disabled = b; btn.textContent = b ? 'Guardando…' : 'Guardar';
    }
}
