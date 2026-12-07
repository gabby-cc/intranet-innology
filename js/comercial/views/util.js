/* Funciones de ayuda compartidas por las vistas de Comercial */

export const $ = (id) => document.getElementById(id);

const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

// Evita que un texto guardado en la BD se interprete como HTML
export function esc(texto) {
    return String(texto ?? '').replace(/[&<>"']/g, (c) => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
    ));
}

export function formatearFecha(iso) {
    if (!iso) return '-';
    const [y, m, d] = String(iso).slice(0, 10).split('-');
    return `${d} ${MESES[parseInt(m, 10) - 1]} ${y}`;
}

export function formatearFechaHora(iso) {
    if (!iso) return '-';
    const [fecha, hora = ''] = String(iso).split(' ');
    return `${formatearFecha(fecha)} · ${hora.slice(0, 5)}`;
}

export function hoyISO() {
    return new Date().toLocaleDateString('en-CA');
}

export function claseStatus(nombre) {
    switch (nombre) {
        case 'Efectivo': return 'badge-status resuelto';
        case 'No efectivo': return 'badge-status atencion';
        case 'En espera': return 'badge-status espera';
        case 'Propuesta': return 'badge-status propuesta';
        default: return 'badge-status neutro';
    }
}

/* Llena un <select> con las opciones de un catálogo.
   textoInicial: la opción vacía (ej. "Todos los países" o "Selecciona un país") */
export function llenarSelect(select, opciones, textoInicial) {
    if (!select) return;
    const actual = select.value;
    select.innerHTML = `<option value="">${esc(textoInicial)}</option>` +
        opciones.map((o) => `<option value="${o.id}">${esc(o.nombre)}</option>`).join('');
    select.value = actual;
}

/* Paginación con el mismo estilo que RH */
export function pintarPaginacion(info, contenedor, { pagina, totalPaginas, desde, hasta, total }, alCambiarPagina) {
    if (info) info.textContent = `Mostrando ${desde}–${hasta} de ${total} registros`;
    if (!contenedor) return;
    contenedor.innerHTML = '';
    const boton = (texto, clase, deshabilitado, destino) => {
        const b = document.createElement('button');
        b.className = clase;
        b.textContent = texto;
        b.disabled = deshabilitado;
        if (/^\d+$/.test(texto)) { b.style.width = '36px'; b.style.padding = '6px 0'; }
        b.addEventListener('click', () => alCambiarPagina(destino));
        contenedor.appendChild(b);
    };
    boton('‹', 'btn-secondary', pagina === 1, pagina - 1);
    for (let i = 1; i <= totalPaginas; i++) {
        boton(String(i), i === pagina ? 'btn-primary' : 'btn-secondary', false, i);
    }
    boton('›', 'btn-secondary', pagina === totalPaginas, pagina + 1);
}

/* Abrir / cerrar un modal (mismo mecanismo que RH) */
export function abrirOverlay(modal) {
    if (!modal) return;
    modal.classList.add('active');
    Object.assign(modal.style, { display: 'flex', opacity: '1', visibility: 'visible', zIndex: '9999' });
}
export function cerrarOverlay(modal) {
    if (!modal) return;
    modal.classList.remove('active');
    Object.assign(modal.style, { display: '', opacity: '', visibility: '', zIndex: '' });
}

/* Exportar a Excel con la librería xlsx que ya se carga en el HTML */
export function exportarExcel(nombreArchivo, filas, nombreHoja = 'Registros') {
    if (typeof XLSX === 'undefined') {
        alert('No se cargó la librería de Excel (xlsx). Revisa tu conexión a internet.');
        return;
    }
    const hoja = XLSX.utils.json_to_sheet(filas);
    const libro = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(libro, hoja, nombreHoja);
    XLSX.writeFile(libro, `${nombreArchivo}_${hoyISO()}.xlsx`);
}

/* ---------- Fechas (siempre en hora local, sin saltos por zona horaria) ---------- */
export function isoDe(fecha) {
    const p = (n) => String(n).padStart(2, '0');
    return `${fecha.getFullYear()}-${p(fecha.getMonth() + 1)}-${p(fecha.getDate())}`;
}
export function fechaDeISO(iso) {
    const [y, m, d] = String(iso).slice(0, 10).split('-').map(Number);
    return new Date(y, m - 1, d);
}

export function claseEstatus(estatus) {
    switch (estatus) {
        case 'Programada': return 'badge-status propuesta';
        case 'Realizada': return 'badge-status resuelto';
        case 'Cancelada': return 'badge-status atencion';
        case 'Reprogramada': return 'badge-status espera';
        default: return 'badge-status neutro';
    }
}

/* Si un registro usa una opción que ya está desactivada (o que dejó de aplicar a esa cartera),
   se agrega temporalmente al desplegable para que al editar el registro NO se pierda ese dato. */
export function asegurarOpcion(select, valor, texto) {
    if (!select) return;
    select.querySelectorAll('option[data-temporal]').forEach((o) => o.remove());
    if (valor === null || valor === undefined || valor === '') return;
    if ([...select.options].some((o) => o.value === String(valor))) return;
    const op = document.createElement('option');
    op.value = String(valor);
    op.textContent = `${texto} (inactiva)`;
    op.dataset.temporal = '1';
    select.appendChild(op);
}
