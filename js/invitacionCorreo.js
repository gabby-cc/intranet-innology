/*
 * Invitación por correo de las citas. Lo usan igual el calendario de RH (entrevistas), el de Comercial (reuniones)
 * y el calendario general (reuniones con participantes: ahí no se pide correo, se usa el de cada usuario).
 * El servidor (php/_invitaciones.php) decide si el correo se envía, si se repite o si es un aviso de cambio.
 */

const $ = (id) => document.getElementById(id);

const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
const fechaHora = (sql) => {
    const [f, h = ''] = String(sql).split(' ');
    const [y, m, d] = f.split('-');
    return `${d} ${MESES[Number(m) - 1]} ${y}, ${h.slice(0, 5)}`;
};

/** Campos de la invitación dentro de un formulario. prefijo: 'interview' (RH), 'reunion' (Comercial) o 'meeting' (general). */
export class CamposInvitacion {
    constructor(prefijo, { pideNombre = false } = {}) {
        this.pideNombre = pideNombre;
        this.direccion = '';   // dirección de Innology: se propone en las citas presenciales
        const el = (k) => $(`${prefijo}-${k}`);
        this.c = {
            enviar: el('inv-enviar'),
            nombre: el('inv-nombre'),
            correo: el('inv-correo'),
            ubicacion: el('ubicacion'),
            indicaciones: el('indicaciones'),
        };
        this.grupoUbicacion = el('grupo-ubicacion');
        this.cuerpo = el('inv-cuerpo');
        this.c.enviar?.addEventListener('change', () => this.pintar());
    }

    pintar() { this.cuerpo.style.display = this.c.enviar.checked ? '' : 'none'; }

    llenar({ nombre = '', correo = '', ubicacion = '', indicaciones = '', enviar = true } = {}) {
        if (this.c.nombre) this.c.nombre.value = nombre || '';
        if (this.c.correo) this.c.correo.value = correo || '';
        this.c.ubicacion.value = ubicacion || '';
        this.c.indicaciones.value = indicaciones || '';
        this.c.enviar.checked = enviar;
        this.pintar();
    }

    /** Al elegir a otra persona o empresa se ponen sus datos. */
    ponerContacto({ nombre = '', correo = '' } = {}) {
        if (this.c.nombre) this.c.nombre.value = nombre || '';
        if (this.c.correo) this.c.correo.value = correo || '';
    }

    cambiarModalidad(presencial) {
        this.grupoUbicacion.style.display = presencial ? '' : 'none';
        if (presencial && !this.c.ubicacion.value) this.c.ubicacion.value = this.direccion;
    }

    leer() {
        const v = (el) => (el?.value || '').trim();
        return {
            enviar_correo: this.c.enviar.checked,
            nombre_invitado: v(this.c.nombre),
            correo_invitado: v(this.c.correo),
            ubicacion: v(this.c.ubicacion),
            indicaciones: v(this.c.indicaciones),
        };
    }

    /** Mensaje de error, o null si todo está bien. d = leer(). Solo se exige si la cita sigue vigente. */
    validar(d, { presencial, enlace, vigente }) {
        if (d.correo_invitado && !this.c.correo.checkValidity()) return 'El correo electrónico no es válido.';
        if (!d.enviar_correo || !vigente) return null;
        const ayuda = '\n\nSi no quieres enviar el correo, desmarca "Enviar invitación por correo".';
        if (this.pideNombre && !d.nombre_invitado) return 'Escribe el nombre de la persona que recibirá la invitación.' + ayuda;
        if (this.c.correo && !d.correo_invitado) return 'Esta persona no tiene correo registrado. Escríbelo para enviarle la invitación.' + ayuda;
        if (!presencial && !enlace) return 'Escribe el enlace de la reunión para incluirlo en el correo.' + ayuda;
        if (presencial && !d.ubicacion) return 'Escribe la ubicación de la reunión para incluirla en el correo.' + ayuda;
        return null;
    }
}

/** Texto para el detalle de la cita. envio = último intento { estado, tipo, destinatario, fecha, error } o null. */
export function textoEnvio(envio) {
    if (!envio) return 'No se ha enviado';
    if (envio.estado === 'error') return `No se pudo enviar a ${envio.destinatario}: ${envio.error}`;
    const que = { invitacion: 'Invitación enviada', cambio: 'Aviso de cambio enviado', cancelacion: 'Aviso de cancelación enviado' }[envio.tipo];
    return `${que} a ${envio.destinatario} (${fechaHora(envio.fecha)})`;
}

/** Pinta el estado del correo en el detalle y ajusta el botón "Enviar / Reenviar correo". */
export function pintarEnvio(textoEl, boton, envio, { vigente, cancelada }) {
    if (textoEl) {
        textoEl.textContent = textoEnvio(envio);
        textoEl.style.color = envio?.estado === 'error' ? '#B91C1C' : (envio ? '#047857' : '');
    }
    if (!boton) return;
    // En una cancelada solo tiene sentido reintentar el aviso que falló
    const reintentoCancelacion = cancelada && envio?.estado === 'error' && envio.tipo === 'cancelacion';
    boton.style.display = vigente || reintentoCancelacion ? '' : 'none';
    boton.textContent = !envio ? 'Enviar invitación' : (envio.estado === 'error' ? 'Reintentar correo' : 'Reenviar correo');
}

/** Pregunta antes de reenviar un correo que ya salió. */
export function confirmarReenvio(envio) {
    if (envio?.estado !== 'enviado') return true;
    return confirm(`Ya se le envió un correo a ${envio.destinatario} (${fechaHora(envio.fecha)}).\n\n¿Quieres enviarlo de nuevo?`);
}

/** Avisa en pantalla cómo salió el envío. correo = { estado, mensaje } que devuelve el servidor (o null). */
export function avisarCorreo(correo, { guardado = true } = {}) {
    if (!correo || !correo.mensaje) return;
    const error = correo.estado === 'error';
    const aviso = document.createElement('div');
    aviso.className = `aviso-correo ${correo.estado}`;
    aviso.setAttribute('role', error ? 'alert' : 'status');
    const texto = document.createElement('span');
    texto.textContent = error
        ? `${guardado ? 'Se guardó, pero hubo' : 'Hubo'} un problema con el correo. ${correo.mensaje}${guardado ? ' Puedes reintentarlo después.' : ''}`
        : correo.mensaje;
    const cerrar = document.createElement('button');
    cerrar.type = 'button';
    cerrar.textContent = '✕';
    cerrar.setAttribute('aria-label', 'Cerrar aviso');
    cerrar.addEventListener('click', () => aviso.remove());
    aviso.append(texto, cerrar);
    document.querySelectorAll('.aviso-correo').forEach((a) => a.remove());
    document.body.appendChild(aviso);
    if (!error) setTimeout(() => aviso.remove(), 7000);   // los errores se quedan hasta que se cierran
}
