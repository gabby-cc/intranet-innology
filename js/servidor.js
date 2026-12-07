// Petición genérica a cualquier archivo PHP del proyecto (rutas relativas a la raíz, p. ej. 'php/reuniones/listar.php').
// Todas las respuestas tienen el formato { ok: true, data } o { ok: false, error }.
//   pedir(ruta)                                → GET
//   pedir(ruta, { method: 'POST', body })      → JSON
//   pedir(ruta, { formData })                  → POST con archivos

export async function pedir(ruta, { method = 'GET', body = null, formData = null } = {}) {
    const opciones = { method, credentials: 'same-origin' };
    if (formData) {
        opciones.method = 'POST';
        opciones.body = formData;
    } else if (body) {
        opciones.headers = { 'Content-Type': 'application/json' };
        opciones.body = JSON.stringify(body);
    }

    let respuesta;
    try {
        respuesta = await fetch(ruta, opciones);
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
        if (respuesta.status === 413) throw new Error('El archivo es demasiado grande para el servidor.');
        throw new Error(`El servidor no devolvió JSON (${ruta}). Revisa que Apache y MySQL estén activos.`);
    }

    if (!respuesta.ok || !json.ok) {
        // `detalle` solo llega en modo desarrollo (APP_DEBUG = true en conexion.php)
        throw new Error((json.error || 'Error en el servidor.') + (json.detalle ? ` — ${json.detalle}` : ''));
    }
    return json.data;
}

/** Escapa texto para insertarlo dentro de HTML (evita que un título o nombre rompa la página o inyecte código). */
export function esc(texto) {
    return String(texto ?? '')
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

/** "2026-12-07 10:35:00" → Date local */
export function fechaSQL(sql) {
    return new Date(String(sql || '').replace(' ', 'T'));
}

/** 1536 → "1.5 KB" */
export function tamanoLegible(bytes) {
    const b = Number(bytes) || 0;
    if (b < 1024) return `${b} B`;
    if (b < 1024 * 1024) return `${Math.round(b / 1024)} KB`;
    return `${(b / 1048576).toFixed(1)} MB`;
}
