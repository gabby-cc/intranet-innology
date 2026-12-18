import { formatearFecha, esc, badgeTipo, textoDiasHabiles } from './PersonalView.js';

const $ = (id) => document.getElementById(id);

const NOMBRE_MES = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

const ETIQUETA_SEMAFORO = { verde: 'Más de 30 días', amarillo: '30 días o menos', rojo: '7 días o menos o ya terminó' };

/** "2027-01" → "Enero 2027" */
function nombreMes(clave) {
    const [y, m] = clave.split('-').map(Number);
    return `${NOMBRE_MES[m - 1]} ${y}`;
}

/** Pestaña "Proyección" de Personal: cuándo termina cada Trainee (por horas) y cada JCF (por fecha de fin). */
export class ProyeccionView {
    constructor() {
        this.tbody = $('proyeccion-tbody');
        this.meses = $('proyeccion-por-mes');
    }

    mostrarCargando() {
        if (this.tbody) this.tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:40px;color:#9CA3AF;">Cargando…</td></tr>';
    }

    mostrarError(mensaje) {
        if (this.tbody) this.tbody.innerHTML = `<tr><td colspan="6" style="text-align:center;padding:40px;color:#C8102E;">No se pudo calcular la proyección: ${esc(mensaje)}</td></tr>`;
        if (this.meses) this.meses.innerHTML = '';
    }

    render({ filas, por_mes: porMes }) {
        // Resumen: cuántos terminan por mes
        if (this.meses) {
            this.meses.innerHTML = porMes.length === 0
                ? '<span style="color: var(--text-light);">Todavía no hay fechas de término para calcular.</span>'
                : porMes.map((m) => `<span class="proyeccion-mes"><strong>${esc(nombreMes(m.mes))}:</strong> ${m.total}</span>`).join('');
        }
        if (!this.tbody) return;
        if (filas.length === 0) {
            this.tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:40px;color:#9CA3AF;">No hay Trainees ni JCF activos.</td></tr>';
            return;
        }
        this.tbody.innerHTML = filas.map((f) => `
            <tr class="ticket-row">
                <td><strong>${esc(f.nombre)}</strong>${f.estatus && f.estatus !== 'Aprobado' ? `<div style="font-size:0.75rem;color:var(--text-light);">${esc(f.estatus)}</div>` : ''}</td>
                <td>${badgeTipo(f.tipo)}</td>
                <td>${this.avance(f)}</td>
                <td>${f.fecha_termino ? formatearFecha(f.fecha_termino) : `<span style="color:#9CA3AF;">${esc(f.nota || '-')}</span>`}
                    ${f.tipo === 'Trainee' && f.fecha_termino && !f.terminado ? '<div style="font-size:0.75rem;color:var(--text-light);">estimada</div>' : ''}</td>
                <td>${this.diasRestantes(f)}</td>
                <td><button class="btn-action" data-action="ver" data-id="${f.id}" title="Consultar expediente">Ver</button></td>
            </tr>`).join('');
    }

    avance(f) {
        if (f.tipo === 'JCF') {
            return f.fecha_inicio ? `<span style="font-size:0.85rem;">Desde ${formatearFecha(f.fecha_inicio)}</span>` : '<span style="color:#9CA3AF;">-</span>';
        }
        if (f.horas_requeridas == null) {
            return `<span style="font-size:0.85rem;">${f.horas_cumplidas} h cumplidas</span><div style="font-size:0.75rem;color:#B45309;">${esc(f.nota)}</div>`;
        }
        const detalle = f.dias_habiles ? ` · ${textoDiasHabiles(f)}` : '';
        return `<span style="font-size:0.85rem;">${f.horas_cumplidas} de ${f.horas_requeridas} h (${f.avance}%)</span>
                <div class="barra-avance"><span style="width:${f.avance}%"></span></div>
                <div style="font-size:0.75rem;color:var(--text-light);">Faltan ${f.horas_restantes} h${detalle}</div>`;
    }

    diasRestantes(f) {
        if (f.dias_restantes == null) return '<span style="color:#9CA3AF;">-</span>';
        const texto = f.terminado ? 'Ya terminó' : (f.dias_restantes === 0 ? 'Hoy' : `${f.dias_restantes} día${f.dias_restantes === 1 ? '' : 's'}`);
        return `<span class="semaforo semaforo--${f.semaforo}" title="${ETIQUETA_SEMAFORO[f.semaforo] || ''}"></span> ${texto}`;
    }
}
