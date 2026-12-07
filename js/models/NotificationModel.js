import { pedir, fechaSQL } from '../servidor.js';

/**
 * Notificaciones: viven en la base de datos (php/notificaciones/). Las crea el SERVIDOR cuando pasa algo
 * (ticket creado/asignado/cerrado, comentario, reunión, documento...), así le llegan a la persona correcta
 * aunque esté en otra computadora. Aquí solo se leen y se marcan como leídas.
 */
export class NotificationModel {
    constructor() {
        this.notifications = [];
    }

    async cargar() {
        const data = await pedir('php/notificaciones/listar.php');
        this.notifications = (data.notificaciones || []).map(n => ({ ...n, fecha: textoFecha(n.fecha) }));
        return this.notifications;
    }

    getAll() {
        return this.notifications;
    }

    async marcarLeida(id) {
        this.notifications = this.notifications.filter(n => String(n.id) !== String(id));
        await pedir('php/notificaciones/marcar.php', { method: 'POST', body: { id: Number(id) } });
    }

    async marcarTodas() {
        this.notifications = [];
        await pedir('php/notificaciones/marcar.php', { method: 'POST', body: { todas: true } });
    }
}

function textoFecha(sql) {
    const f = fechaSQL(sql);
    if (isNaN(f.getTime())) return String(sql || '');
    return f.toLocaleDateString('es-ES', { day: 'numeric', month: 'short' }) + ', ' +
           f.toLocaleTimeString('es-ES', { hour: '2-digit', minute: '2-digit' });
}
