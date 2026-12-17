// Inicio de sesión: valida contra el backend PHP (php/auth/login.php), que consulta la base de datos.
// La contraseña solo se verifica en el servidor; aquí nunca se guarda ni se compara.

function explicarFallo(error) {
    if (window.location.protocol === 'file:') {
        return 'Abriste la página como archivo. Ábrela desde Apache, por ejemplo: http://localhost/intranet-innology/index.html';
    }
    if (window.location.port === '5500') {
        return 'Estás usando Live Server (puerto 5500), que no ejecuta PHP. Abre el sitio desde Apache: http://localhost/intranet-innology/index.html';
    }
    return 'No se pudo conectar con el servidor. Verifica que Apache y MySQL estén activos en XAMPP y que la ruta php/auth/login.php exista. (' + error.message + ')';
}

/*
 * "¿Olvidaste tu contraseña?" (php/auth/recuperar.php)
 *   1. Pregunta si de verdad quiere solicitarla (por si dio clic por accidente).
 *   2. Pide el correo.
 *   3. El servidor avisa a los administradores; ellos asignan la nueva contraseña desde Usuarios.
 */
function prepararRecuperacion() {
    const modal = document.getElementById('modal-recuperar');
    const enlace = document.querySelector('.forgot-password');
    if (!modal || !enlace) return;

    const form = document.getElementById('form-recuperar');
    const campo = document.getElementById('recuperar-correo');
    const error = document.getElementById('recuperar-error');
    const btnEnviar = document.getElementById('btn-recuperar-enviar');

    const paso = (nombre) => modal.querySelectorAll('[data-paso]').forEach(p => { p.hidden = p.dataset.paso !== nombre; });
    const mostrarError = (texto) => { error.textContent = texto; error.hidden = !texto; };
    const cerrar = () => modal.classList.remove('active');

    enlace.addEventListener('click', (e) => {
        e.preventDefault();
        paso('confirmar');
        mostrarError('');
        modal.classList.add('active');
        document.getElementById('btn-recuperar-si').focus();
    });

    document.getElementById('btn-recuperar-si').addEventListener('click', () => {
        // Se aprovecha el correo que ya haya escrito en el login
        campo.value = document.getElementById('email')?.value.trim() || '';
        paso('correo');
        campo.focus();
    });

    modal.querySelectorAll('[data-cerrar-recuperar]').forEach(b => b.addEventListener('click', cerrar));
    modal.addEventListener('click', (e) => { if (e.target === modal) cerrar(); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && modal.classList.contains('active')) cerrar(); });

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const correo = campo.value.trim();
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(correo)) {
            mostrarError('Escribe un correo válido.');
            campo.focus();
            return;
        }
        mostrarError('');
        const texto = btnEnviar.textContent;
        btnEnviar.textContent = 'Enviando...';
        btnEnviar.disabled = true;
        try {
            const respuesta = await fetch('php/auth/recuperar.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({ correo })
            });
            const data = await respuesta.json().catch(() => null);
            if (!respuesta.ok || !data?.ok) {
                mostrarError(data?.error || 'No se pudo enviar la solicitud. Intenta de nuevo.');
                return;
            }
            document.getElementById('recuperar-mensaje').textContent = data.mensaje;
            paso('listo');
        } catch (err) {
            console.error('Error al solicitar la recuperación:', err);
            mostrarError(explicarFallo(err));
        } finally {
            btnEnviar.textContent = texto;
            btnEnviar.disabled = false;
        }
    });
}

document.addEventListener('DOMContentLoaded', () => {
    prepararRecuperacion();

    const loginForm = document.getElementById('login-form');
    const errorMessage = document.getElementById('error-message');

    if (!loginForm) return;

    const mostrarError = (texto) => {
        if (errorMessage) {
            errorMessage.style.display = 'block';
            errorMessage.textContent = texto;
        } else {
            alert(texto);
        }
    };

    loginForm.addEventListener('submit', async (e) => {
        e.preventDefault();

        const correo = document.getElementById('email').value.trim();
        const password = document.getElementById('password').value;

        if (errorMessage) errorMessage.style.display = 'none';

        const btnSubmit = loginForm.querySelector('button[type="submit"]');
        const textoOriginal = btnSubmit.textContent;
        btnSubmit.textContent = 'Validando...';
        btnSubmit.disabled = true;

        try {
            const respuesta = await fetch('php/auth/login.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({ correo, password })
            });

            // Se lee el JSON siempre (también en errores 401/403/500) para mostrar el mensaje real
            let data = null;
            try {
                data = await respuesta.json();
            } catch {
                throw new Error('el servidor respondió ' + respuesta.status + ' pero no devolvió JSON');
            }

            if (respuesta.ok && data.ok) {
                // Solo para mostrar nombre y rol en pantalla. Los permisos reales los valida PHP.
                sessionStorage.setItem('innology_user', JSON.stringify(data.data.usuario));
                sessionStorage.setItem('innology_auth', 'true');
                // Si llegó desde el enlace de un correo (js/main.js lo guarda), se abre ese ticket
                const volver = sessionStorage.getItem('innology_volver') || '';
                sessionStorage.removeItem('innology_volver');
                window.location.href = 'intranet.html' + (/^#(ticket|contrato)=[A-Za-z0-9-]{1,30}$/.test(volver) ? volver : '');
                return;
            }

            // Credenciales incorrectas, cuenta desactivada o error del servidor
            if (data.detalle) {
                console.error('Detalle técnico del servidor (solo modo desarrollo):', data.detalle);
            }
            mostrarError((data.error || 'Correo o contraseña incorrectos.') + (data.detalle ? ' — ' + data.detalle : ''));
        } catch (error) {
            console.error('Error al iniciar sesión:', error);
            mostrarError(explicarFallo(error));
        } finally {
            btnSubmit.textContent = textoOriginal;
            btnSubmit.disabled = false;
        }
    });
});
