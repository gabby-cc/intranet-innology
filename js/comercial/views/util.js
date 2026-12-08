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

/*
 * Exporta una cartera usando su plantilla de "plantillas excel/" (ExcelJS, ya cargado en el HTML).
 * La plantilla trae 2 hojas: "Portada" (resumen con fórmulas) y la hoja de datos (encabezados en la fila 6,
 * registros desde la fila 7 en las columnas B..K, con formato preparado hasta la fila 506).
 *   plantilla     nombre del archivo dentro de "plantillas excel/"
 *   hoja          nombre de la hoja de datos ("Clientes" / "Alianzas")
 *   filas         arreglo de arreglos con 10 valores (B..K) en el orden de la plantilla
 *   alcance       texto para Portada!D20 (qué filtros se aplicaron)
 */
const FILA_INICIO = 7;
const FILA_FIN_PLANTILLA = 506;
const COLUMNA_ESTADO = 8;   // posición de "Estado" dentro de cada fila (B=0 … J=8)

export async function exportarCarteraConPlantilla({ plantilla, hoja, nombreArchivo, filas, alcance }) {
    if (typeof ExcelJS === 'undefined') {
        throw new Error('No se cargó la librería de Excel (ExcelJS). Revisa tu conexión a internet.');
    }
    const respuesta = await fetch(`plantillas%20excel/${encodeURIComponent(plantilla)}?v=${Date.now()}`);
    if (!respuesta.ok) throw new Error(`No se encontró la plantilla "${plantilla}" en la carpeta "plantillas excel".`);

    const libro = new ExcelJS.Workbook();
    await libro.xlsx.load(normalizarDibujos(await respuesta.arrayBuffer()));
    const portada = libro.getWorksheet('Portada');
    const datos = libro.getWorksheet(hoja);
    if (!datos) throw new Error(`La plantilla no tiene la hoja "${hoja}".`);

    // Más de 500 registros: se copian el formato de la fila 7 y se amplían los rangos de las fórmulas
    const ultimaFila = Math.max(FILA_FIN_PLANTILLA, FILA_INICIO + filas.length - 1);
    const ajustarRango = (f) => (ultimaFila > FILA_FIN_PLANTILLA ? f.replaceAll(String(FILA_FIN_PLANTILLA), String(ultimaFila)) : f);

    filas.forEach((valores, i) => {
        const fila = datos.getRow(FILA_INICIO + i);
        valores.forEach((valor, c) => {
            const celda = fila.getCell(c + 2);   // B = 2
            if (FILA_INICIO + i > FILA_FIN_PLANTILLA) celda.style = { ...datos.getRow(FILA_INICIO).getCell(c + 2).style };
            celda.value = valor === '' || valor === undefined ? null : valor;
        });
        fila.height = datos.getRow(FILA_INICIO).height;
    });

    // Contadores: se dejan las fórmulas de la plantilla y se agrega el resultado (Excel los recalcula al abrir)
    const estados = filas.map((f) => f[COLUMNA_ESTADO]);
    const cuenta = (e) => estados.filter((x) => x === e).length;
    const resultados = { total: filas.length, Efectivo: cuenta('Efectivo'), 'En espera': cuenta('En espera'), Propuesta: cuenta('Propuesta') };
    const conResultado = (hojaExcel, ref) => {
        const celda = hojaExcel?.getCell(ref);
        const formula = celda?.formula;
        if (!formula) return;
        const estado = Object.keys(resultados).find((e) => formula.includes(`"${e}"`));
        celda.value = { formula: ajustarRango(formula), result: estado ? resultados[estado] : resultados.total };
    };
    ['D4', 'F4', 'H4', 'J4'].forEach((ref) => conResultado(datos, ref));
    if (portada) {
        ['D17', 'D18', 'D19', 'J17'].forEach((ref) => conResultado(portada, ref));
        const hoy = new Date();
        portada.getCell('J18').value = new Date(Date.UTC(hoy.getFullYear(), hoy.getMonth(), hoy.getDate()));
        portada.getCell('J19').value = window.currentUser?.nombre || 'Sistema';
        if (alcance) portada.getCell('D20').value = alcance;
    }
    if (ultimaFila > FILA_FIN_PLANTILLA && typeof datos.autoFilter === 'string') datos.autoFilter = ajustarRango(datos.autoFilter);

    libro.calcProperties = { ...(libro.calcProperties || {}), fullCalcOnLoad: true };

    // ExcelJS escribe <pageSetUpPr> antes de <outlinePr> y Excel marca el archivo como dañado (lo abre en blanco).
    // La plantilla solo trae los valores predeterminados de esquema, así que se quitan sin perder nada.
    libro.worksheets.forEach((ws) => { if (ws.properties) delete ws.properties.outlineProperties; });

    const buffer = await libro.xlsx.writeBuffer();
    const url = URL.createObjectURL(new Blob([buffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = `${nombreArchivo}_${hoyISO()}.xlsx`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/*
 * Algunas plantillas (p. ej. las generadas con Python/openpyxl) guardan los dibujos (logos) sin el prefijo "xdr:".
 * Es XML válido y Excel lo abre, pero ExcelJS no lo reconoce y falla al escribir ("reading 'anchors'").
 * Aquí se agrega el prefijo a xl/drawings/*.xml antes de dárselo a ExcelJS. Se usa el lector de ZIP de SheetJS
 * (XLSX.CFB), que ya está cargado en la página. Si algo falla, se devuelve el archivo tal cual.
 */
function normalizarDibujos(buffer) {
    try {
        if (typeof XLSX === 'undefined' || !XLSX.CFB) return buffer;
        const zip = XLSX.CFB.read(new Uint8Array(buffer), { type: 'array' });
        const NS = 'http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing';
        let cambio = false;
        zip.FullPaths.forEach((ruta, i) => {
            if (!/xl\/drawings\/drawing\d+\.xml$/.test(ruta)) return;
            const archivo = zip.FileIndex[i];
            const xml = new TextDecoder().decode(archivo.content);
            if (!xml.includes(`xmlns="${NS}"`)) return;   // ya trae prefijo: no se toca
            const nuevo = xml
                .replace(`xmlns="${NS}"`, `xmlns:xdr="${NS}"`)
                .replace(/<(\/?)([A-Za-z][\w.-]*)(?=[\s>\/])/g, (m, cierre, nombre) => `<${cierre}xdr:${nombre}`);
            archivo.content = new TextEncoder().encode(nuevo);
            archivo.size = archivo.content.length;
            cambio = true;
        });
        return cambio ? new Uint8Array(XLSX.CFB.write(zip, { type: 'array', fileType: 'zip' })).buffer : buffer;
    } catch (e) {
        console.warn('No se pudo normalizar la plantilla; se usa tal cual:', e);
        return buffer;
    }
}

/** "2026-12-08" → fecha de Excel (sin desfase de zona horaria); vacío → null */
export function fechaExcel(iso) {
    if (!iso) return null;
    const [y, m, d] = String(iso).slice(0, 10).split('-').map(Number);
    return y && m && d ? new Date(Date.UTC(y, m - 1, d)) : String(iso);
}

/**
 * Texto de "Alcance" para la portada según los filtros que estén aplicados en pantalla.
 * campos: [[etiqueta, elemento input/select], ...]
 */
export function describirFiltros(nombreCartera, campos) {
    const partes = campos
        .filter(([, el]) => el && el.value)
        .map(([etiqueta, el]) => {
            const texto = el.tagName === 'SELECT' ? el.options[el.selectedIndex]?.text : el.value;
            return `${etiqueta}: ${texto}`;
        });
    return partes.length === 0
        ? `Incluye todos los registros de la cartera de ${nombreCartera}, sin filtros aplicados.`
        : `Registros de la cartera de ${nombreCartera} con los filtros: ${partes.join(' · ')}.`;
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
