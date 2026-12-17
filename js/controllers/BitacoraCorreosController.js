import { pedir, esc } from '../servidor.js';

/*
 * Bitácora de correos de tickets (menú Administración → Bitácora de correos).
 * Los datos y el permiso los da php/tickets/bitacora_correos.php (solo Administración).
 */

const TIPOS = {
    ticket_nuevo:  'Ticket nuevo',
    asignacion:    'Asignación',
    recordatorio:  'Recordatorio',
    historial_pdf: 'Historial PDF',
};

export class BitacoraCorreosController {
    constructor() {
        this.pagina = 1;
        this.peticion = 0;          // si llegan respuestas fuera de orden, solo se pinta la última
        this.tbody = document.getElementById('bitacora-tbody');
        this.filtros = ['texto', 'estado', 'tipo', 'desde', 'hasta'].map(id => document.getElementById(`filtro-bitacora-${id}`));

        let espera = null;
        const alCambiar = () => {
            clearTimeout(espera);
            espera = setTimeout(() => { this.pagina = 1; this.cargar(); }, 300);
        };
        this.filtros.forEach(campo => {
            campo?.addEventListener('input', alCambiar);
            campo?.addEventListener('change', alCambiar);
        });
        document.getElementById('bitacora-anterior')?.addEventListener('click', () => { this.pagina--; this.cargar(); });
        document.getElementById('bitacora-siguiente')?.addEventListener('click', () => { this.pagina++; this.cargar(); });

        // Clic en el folio: abre el ticket
        this.tbody?.addEventListener('click', (e) => {
            const enlace = e.target.closest('[data-folio]');
            if (enlace) {
                e.preventDefault();
                this.abrirTicket(enlace.dataset.folio);
            }
        });
    }

    async cargar() {
        if (!this.tbody) return;
        const [texto, estado, tipo, desde, hasta] = this.filtros.map(c => (c?.value || '').trim());
        const parametros = new URLSearchParams({ pagina: String(Math.max(1, this.pagina)) });
        Object.entries({ texto, estado, tipo, desde, hasta }).forEach(([k, v]) => { if (v) parametros.set(k, v); });

        const numero = ++this.peticion;
        let datos;
        try {
            datos = await pedir(`php/tickets/bitacora_correos.php?${parametros}`);
        } catch (error) {
            if (numero !== this.peticion) return;
            this.tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; padding: 30px; color: #DC2626;">${esc(error.message)}</td></tr>`;
            return;
        }
        if (numero !== this.peticion) return;
        this.pagina = datos.pagina;

        document.getElementById('bitacora-total').textContent = datos.resumen.total;
        document.getElementById('bitacora-exitosos').textContent = datos.resumen.exitosos;
        document.getElementById('bitacora-fallidos').textContent = datos.resumen.fallidos;

        this.tbody.innerHTML = datos.filas.length === 0
            ? '<tr><td colspan="6" style="text-align:center; padding: 30px; color: #9CA3AF;">No hay correos con estos filtros.</td></tr>'
            : datos.filas.map(f => this.fila(f)).join('');

        const info = document.getElementById('bitacora-info');
        if (info) {
            const inicio = datos.total === 0 ? 0 : (datos.pagina - 1) * 50 + 1;
            info.textContent = `${inicio}–${(datos.pagina - 1) * 50 + datos.filas.length} de ${datos.total} · página ${datos.pagina} de ${datos.paginas}`;
        }
        const anterior = document.getElementById('bitacora-anterior');
        const siguiente = document.getElementById('bitacora-siguiente');
        if (anterior) anterior.disabled = datos.pagina <= 1;
        if (siguiente) siguiente.disabled = datos.pagina >= datos.paginas;
    }

    fila(f) {
        const fecha = new Date(f.fecha.replace(' ', 'T'));
        const textoFecha = isNaN(fecha) ? f.fecha
            : fecha.toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' }) + ' ' +
              fecha.toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' });
        const ok = f.estado === 'exitoso';
        const estado = `<span class="badge-status" style="background: ${ok ? '#D1FAE5' : '#FEE2E2'}; color: ${ok ? '#047857' : '#B91C1C'};">${ok ? 'Enviado' : 'Fallido'}</span>`
            + (!ok && f.error ? `<div style="font-size: 0.78rem; color: #B91C1C; margin-top: 4px; max-width: 260px;">${esc(f.error)}</div>` : '');
        return `<tr>
            <td style="white-space: nowrap;">${esc(textoFecha)}</td>
            <td><a href="#" data-folio="${esc(f.folio)}" style="color: var(--primary-red); font-weight: 600;">${esc(f.folio)}</a></td>
            <td>${esc(TIPOS[f.tipo] || f.tipo)}</td>
            <td style="word-break: break-all;">${esc(f.destinatario)}</td>
            <td>${esc(f.asunto || '-')}</td>
            <td>${estado}</td>
        </tr>`;
    }

    async abrirTicket(folio) {
        const detalle = window.ticketDetailController;
        if (!detalle) return;
        if (!detalle.model.getTicketById(folio) && typeof window.recargarTickets === 'function') {
            await window.recargarTickets();   // la lista de tickets puede no estar cargada todavía
        }
        if (detalle.model.getTicketById(folio)) {
            await detalle.openTicket(folio);
        } else {
            alert(`El ticket ${folio} ya no está disponible.`);
        }
    }
}
