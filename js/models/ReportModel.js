import { TicketModel } from './TicketModel.js';
import { pedir } from '../servidor.js';

/**
 * Reportes mensuales. Los datos salen de los tickets de la base (TicketModel, que ya filtra el servidor);
 * el historial de reportes generados se guarda en la base (php/reportes/historial.php).
 */
export class ReportModel {
    constructor() {
        this.ticketModel = new TicketModel();
        this.historial = [];
    }

    obtenerDatosReporte(filtros = {}) {
        let tickets = this.ticketModel.getAllTickets();

        // 1. Filtrar por empresa
        if (filtros.empresa) {
            const empresa = filtros.empresa.toLowerCase();
            tickets = tickets.filter(t => t.empresa && t.empresa.toLowerCase() === empresa);
        }

        // 2. Filtrar por fecha de creación (AAAA-MM-DD, se compara como texto)
        if (filtros.fechaInicio && filtros.fechaFin) {
            tickets = tickets.filter(t => t.fechaExacta && t.fechaExacta >= filtros.fechaInicio && t.fechaExacta <= filtros.fechaFin);
        }

        return tickets.map(ticket => {
            const minutos = (ticket.horasNum ? ticket.horasNum.h * 60 + ticket.horasNum.m : 0);
            return {
                fechaInicio: ticket.fechaExacta || 'N/A',
                fechaFin: ticket.fechaCierre || 'N/A',
                ticket: ticket.id,
                usuario: ticket.solicitante,
                medio: ticket.medioRecepcion || 'Portal',
                clasificacion: ticket.title,
                prioridad: ticket.priority,
                estatus: ticket.status,
                horas: Math.round((minutos / 60) * 100) / 100,   // horas en decimal
                consultor: ticket.responsable || 'Sin asignar',
                tipo: ticket.tipoTicket,
                pais: ticket.pais || '',
                empresa: ticket.empresa || 'Sin Empresa'
            };
        });
    }

    async cargarHistorial() {
        const data = await pedir('php/reportes/historial.php');
        this.historial = data.reportes || [];
        return this.historial;
    }

    obtenerHistorialReportes() {
        return this.historial;
    }

    async guardarReporte(reporte) {
        await pedir('php/reportes/historial.php', { method: 'POST', body: reporte });
        return this.cargarHistorial();
    }
}
