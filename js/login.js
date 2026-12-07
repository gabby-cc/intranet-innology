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

document.addEventListener('DOMContentLoaded', () => {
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
                window.location.href = 'intranet.html';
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
