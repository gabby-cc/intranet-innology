import { esc, formatearFecha, formatearFechaHora, claseEstatus } from './util.js';
import { urlDescarga } from '../api.js';

/* Piezas compartidas por los expedientes de Clientes y Alianzas (pestañas Documentos y Reuniones) */

export function htmlDocumentosEmpresa(lista, puedeEliminar) {
    if (lista.length === 0) {
        return '<p style="color:#9CA3AF;text-align:center;padding:25px;">Esta empresa aún no tiene documentos.</p>';
    }
    return `<div class="tabla-scroll"><table class="tickets-table" style="min-width:640px;">
        <thead><tr><th>Archivo</th><th>Tipo</th><th>Fecha de carga</th><th>Subido por</th><th>Acciones</th></tr></thead>
        <tbody>${lista.map((d) => `
            <tr class="ticket-row">
                <td><strong>${esc(d.nombre_archivo)}</strong></td>
                <td>${esc(d.tipo_documento || '-')}</td>
                <td>${formatearFechaHora(d.fecha_carga)}</td>
                <td>${esc(d.usuario)}</td>
                <td style="white-space:nowrap;">${accionesDocumento(d, puedeEliminar)}</td>
            </tr>`).join('')}
        </tbody></table></div>`;
}

/* Botones de un documento: descargar, ver/imprimir (solo PDF y TXT) y eliminar (solo Administrador) */
export function accionesDocumento(d, puedeEliminar) {
    const ver = ['pdf', 'txt'].includes(d.formato)
        ? `<a class="btn-secondary" style="padding:6px 12px;text-decoration:none;font-size:0.8rem;" href="${urlDescarga('documento', d.id, true)}" target="_blank" rel="noopener" title="Abrir para imprimir">Ver / imprimir</a>` : '';
    const borrar = puedeEliminar
        ? `<button class="btn-peligro" style="padding:6px 12px;font-size:0.8rem;" data-doc-eliminar="${d.id}">Eliminar</button>` : '';
    return `<a class="btn-secondary" style="padding:6px 12px;text-decoration:none;font-size:0.8rem;" href="${urlDescarga('documento', d.id)}">Descargar</a> ${ver} ${borrar}`;
}

export function htmlReunionesEmpresa(lista) {
    if (lista.length === 0) {
        return '<p style="color:#9CA3AF;text-align:center;padding:25px;">Esta empresa aún no tiene reuniones. Se programan desde el Calendario.</p>';
    }
    return `<div class="tabla-scroll"><table class="tickets-table" style="min-width:640px;">
        <thead><tr><th>Título</th><th>Fecha</th><th>Hora</th><th>Responsable</th><th>Enlace</th><th>Estado</th></tr></thead>
        <tbody>${lista.map((r) => `
            <tr class="ticket-row">
                <td><strong>${esc(r.titulo)}</strong></td>
                <td>${formatearFecha(r.fecha)}</td>
                <td>${r.hora_inicio}${r.hora_fin ? ' – ' + r.hora_fin : ''}</td>
                <td>${esc(r.responsable)}</td>
                <td>${r.liga_meet ? `<a href="${esc(r.liga_meet)}" target="_blank" rel="noopener noreferrer" style="color:var(--primary-red);font-weight:600;">Meet</a>` : '-'}</td>
                <td><span class="${claseEstatus(r.estatus)}">${r.estatus}</span></td>
            </tr>`).join('')}
        </tbody></table></div>`;
}
