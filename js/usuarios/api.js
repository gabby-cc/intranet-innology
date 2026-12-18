// Funciones para hablar con los archivos PHP de php/usuarios/
// Todas las respuestas tienen el formato { ok: true, data } o { ok: false, error }.
const BASE = 'php/usuarios/';

export async function api(archivo, { method = 'GET', body = null } = {}) {
    const opciones = { method, credentials: 'same-origin' };
    if (body) {
        opciones.headers = { 'Content-Type': 'application/json' };
        opciones.body = JSON.stringify(body);
    }

    let respuesta;
    try {
        respuesta = await fetch(BASE + archivo, opciones);
    } catch {
        throw new Error('No se pudo conectar con el servidor. Verifica que Apache y MySQL estén activos.');
    }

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
        throw new Error(`El servidor no devolvió JSON (${archivo}). Revisa que Apache y MySQL estén activos.`);
    }

    if (!respuesta.ok || !json.ok) {
        // `detalle` solo llega en modo desarrollo (APP_DEBUG = true en conexion.php)
        const error = new Error((json.error || 'Error en el servidor.') + (json.detalle ? ` — ${json.detalle}` : ''));
        error.duplicado = json.duplicado || null;   // registro repetido: ver js/avisoDuplicado.js
        throw error;
    }
    return json.data;
}
