// Funciones compartidas para hablar con los archivos PHP de php/rh/
const BASE = 'php/rh/';

async function procesar(respuesta, archivo) {
    // Sesión vencida o no iniciada: se limpia lo local y se regresa al login
    if (respuesta.status === 401) {
        sessionStorage.removeItem('innology_user');
        sessionStorage.removeItem('innology_auth');
        window.location.href = 'index.html';
        throw new Error('Tu sesión expiró. Inicia sesión de nuevo.');
    }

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
    const opciones = { method, credentials: 'same-origin' };
    if (body) {
        opciones.headers = { 'Content-Type': 'application/json' };
        opciones.body = JSON.stringify(body);
    }
    return procesar(await fetch(BASE + archivo, opciones), archivo);
}

// Peticiones con archivos (FormData)
export async function apiForm(archivo, formData) {
    return procesar(await fetch(BASE + archivo, { method: 'POST', body: formData, credentials: 'same-origin' }), archivo);
}

// Dirección para descargar un documento: tipo = 'cv' | 'plantilla'
export const urlDescarga = (tipo, id) => `${BASE}descargar.php?tipo=${encodeURIComponent(tipo)}&id=${Number(id)}`;
