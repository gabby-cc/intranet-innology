import { NotificationModel } from '../models/NotificationModel.js';
import { esc } from '../servidor.js';

const CADA_CUANTO_MS = 60000;   // se vuelve a preguntar al servidor cada minuto

export class NotificationController {
    constructor() {
        this.model = new NotificationModel();
        this.container = document.getElementById('notifications-dropdown');
        this.list = this.container ? this.container.querySelector('.notif-list') : null;
        this.init();
    }

    init() {
        if (!this.list) return;

        // Cualquier pantalla puede pedir que se actualice la campana después de una acción
        window.recargarNotificaciones = () => this.refrescar();
        // Compatibilidad: los avisos ya los crea el servidor; si algún código viejo llama a notify, solo se refresca
        window.notify = () => this.refrescar();

        this.refrescar();
        setInterval(() => { if (!document.hidden) this.refrescar(); }, CADA_CUANTO_MS);
        document.addEventListener('visibilitychange', () => { if (!document.hidden) this.refrescar(); });

        const marcarTodas = document.getElementById('notif-marcar-todas');
        if (marcarTodas) {
            marcarTodas.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                this.model.marcarTodas().catch(error => console.warn('No se pudieron marcar los avisos:', error));
                this.render();
            });
        }

        this.list.addEventListener('click', (e) => {
            const item = e.target.closest('.notif-item');
            if (!item) return;

            const targetView = item.getAttribute('data-target');
            const targetTicketId = item.getAttribute('data-ticket');
            const notifId = item.getAttribute('data-id');

            this.container.classList.remove('active');

            this.model.marcarLeida(notifId).catch(error => console.warn('No se pudo marcar el aviso como leído:', error));
            this.render();

            if (!targetView) return;
            if (typeof window.switchView === 'function') window.switchView(targetView);

            if (targetView === 'view-tickets' && targetTicketId && window.ticketDetailController) {
                const abrir = () => window.ticketDetailController.openTicket(targetTicketId);
                // Si el ticket todavía no está en la lista (llegó hace poco), se recargan los tickets primero
                if (typeof window.recargarTickets === 'function' && !window.ticketDetailController.model.getTicketById(targetTicketId)) {
                    window.recargarTickets().then(abrir);
                } else {
                    setTimeout(abrir, 150);
                }
            }
        });
    }

    async refrescar() {
        try {
            await this.model.cargar();
        } catch (error) {
            console.warn('No se pudieron cargar las notificaciones:', error);
        }
        this.render();
    }

    render() {
        if (!this.list) return;

        const avisos = this.model.getAll();
        const dot = document.querySelector('.notification-dot');

        if (avisos.length === 0) {
            this.list.innerHTML = '<div style="padding: 20px; text-align: center; color: #9CA3AF; font-size: 0.9rem;">No tienes notificaciones nuevas.</div>';
            if (dot) dot.style.display = 'none';
            return;
        }

        if (dot) dot.style.display = 'block';

        const iconos = {
            ticket:    ['ticket', 'TK'],
            documento: ['doc', 'DOC'],
            reunion:   ['system', 'CAL'],
            usuario:   ['doc', 'USR'],
            entrevista:['system', 'ENT'],
            rh:        ['doc', 'RH'],
            comercial: ['ticket', 'COM'],
            reporte:   ['doc', 'REP'],
            noticia:   ['doc', 'NOT'],
        };

        this.list.innerHTML = avisos.map(n => {
            const [clase, texto] = iconos[n.tipo] || ['system', 'SYS'];
            return `
                <div class="notif-item" data-id="${esc(n.id)}" data-target="${esc(n.targetView)}" data-ticket="${esc(n.targetId)}">
                    <div class="notif-icon ${clase}">${texto}</div>
                    <div class="notif-text">
                        <strong>${esc(n.titulo)}</strong>
                        <span>${esc(n.mensaje)}</span>
                        <span style="font-size: 0.7rem; color: #9CA3AF; margin-top: 2px;">${esc(n.fecha)}</span>
                    </div>
                </div>`;
        }).join('');
    }
}
