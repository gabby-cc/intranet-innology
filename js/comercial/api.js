// Funciones compartidas para hablar con los archivos PHP de php/comercial/
const BASE = 'php/comercial/';

async function procesar(respuesta, archivo) {
    let json;
    try {
        json = await respuesta.json();
    } catch {
        throw new Error(`El servidor no devolvió JSON (${archivo}). Revisa que Apache y MySQL estén activos en XAMPP.`);
    }
    if (!respuesta.ok || !json.ok) {
        const error = new Error(json.error || 'Error en el servidor.');
        error.duplicado = json.duplicado || null;   // registro repetido: ver js/avisoDuplicado.js
        throw error;
    }
    return json.data;
}

// Peticiones normales (JSON)
export async function api(archivo, { method = 'GET', body = null } = {}) {
    const opciones = { method };
    if (body) {
        opciones.headers = { 'Content-Type': 'application/json' };
        opciones.body = JSON.stringify(body);
    }
    return procesar(await fetch(BASE + archivo, opciones), archivo);
}

// Peticiones con archivos (FormData) — se usará en Documentos
export async function apiForm(archivo, formData) {
    return procesar(await fetch(BASE + archivo, { method: 'POST', body: formData }), archivo);
}

// Enlace de descarga (tipo = 'documento' | 'plantilla'). ver=true abre PDF/TXT en el navegador para imprimir.
export const urlDescarga = (tipo, id, ver = false) =>
    `${BASE}descargar.php?tipo=${encodeURIComponent(tipo)}&id=${Number(id)}${ver ? '&ver=1' : ''}`;
