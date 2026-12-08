import { ReportModel } from '../models/ReportModel.js';
import { UserModel } from '../models/UserModel.js';
import { TicketModel } from '../models/TicketModel.js';
import { esc } from '../servidor.js';

const MESES = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

export class ReportController {
    constructor() {
        this.model = new ReportModel();
        this.logoBase64 = null;
        this.init();
    }

    init() {
        if (!document.getElementById('view-reportes')) return;

        this.poblarSelectEmpresas();

        const selectMes = document.getElementById('rep-periodo');
        if (selectMes) {
            selectMes.innerHTML = MESES.map(m => `<option value="${m}">${m}</option>`).join('');
        }

        const hoy = new Date();
        if (selectMes) selectMes.value = MESES[hoy.getMonth()];
        const selectAnio = document.getElementById('rep-anio');
        if (selectAnio) selectAnio.value = hoy.getFullYear();

        this.configurarFechasAutomaticas();

        const inputLogo = document.getElementById('rep-logo');
        if (inputLogo) {
            inputLogo.addEventListener('change', (e) => {
                const file = e.target.files[0];
                if (file) {
                    const reader = new FileReader();
                    reader.onload = (ev) => { this.logoBase64 = ev.target.result; };
                    reader.readAsDataURL(file);
                }
            });
        }

        const btnGenerar = document.getElementById('btn-generar-reporte');
        if (btnGenerar) {
            btnGenerar.addEventListener('click', () => this.generarReporte());
        }

        // Volver a descargar un reporte del historial (se regenera con los datos actuales de la base)
        window.descargarReporteHistorial = (indice) => {
            const r = this.model.obtenerHistorialReportes()[indice];
            if (r) this.construirYDescargar(r, false);
        };

        // Los tickets llegan del servidor después de crear esta pantalla: se actualiza al recibirlos
        document.addEventListener('ticketUpdated', () => {
            this.poblarSelectEmpresas();
            this.renderVistaPrevia();
        });

        this.renderVistaPrevia();
        this.cargarHistorial();
    }

    async cargarHistorial() {
        try {
            await this.model.cargarHistorial();
        } catch (error) {
            console.warn('No se pudo cargar el historial de reportes:', error);
        }
        this.renderHistorial();
    }

    poblarSelectEmpresas() {
        const select = document.getElementById('rep-empresa');
        if (!select) return;
        const seleccionada = select.value;

        const empresasUsuarios = new UserModel().getAllUsers()
            .filter(u => u.tipo === 'cliente' && u.empresa).map(u => u.empresa);
        const empresasTickets = new TicketModel().getAllTickets().map(t => t.empresa).filter(e => e);
        const empresas = [...new Set([...empresasUsuarios, ...empresasTickets])].filter(e => e !== '').sort((a, b) => a.localeCompare(b, 'es'));

        select.innerHTML = '<option value="" disabled selected>Selecciona una empresa...</option>';
        if (empresas.length === 0) {
            select.innerHTML += '<option value="" disabled>No hay empresas registradas</option>';
        } else {
            empresas.forEach(emp => select.add(new Option(emp, emp)));
        }
        if (seleccionada && empresas.includes(seleccionada)) select.value = seleccionada;
    }

    configurarFechasAutomaticas() {
        const selectMes = document.getElementById('rep-periodo');
        const selectAnio = document.getElementById('rep-anio');
        const inputInicio = document.getElementById('rep-fecha-inicio');
        const inputFin = document.getElementById('rep-fecha-fin');
        if (!selectMes || !selectAnio || !inputInicio || !inputFin) return;

        const formatear = (f) => `${f.getFullYear()}-${String(f.getMonth() + 1).padStart(2, '0')}-${String(f.getDate()).padStart(2, '0')}`;
        const actualizarFechas = () => {
            const mesIndex = MESES.indexOf(selectMes.value);
            const anio = parseInt(selectAnio.value, 10);
            if (mesIndex === -1 || isNaN(anio)) return;
            inputInicio.value = formatear(new Date(anio, mesIndex, 1));
            inputFin.value = formatear(new Date(anio, mesIndex + 1, 0));
        };

        selectMes.addEventListener('change', actualizarFechas);
        selectAnio.addEventListener('change', actualizarFechas);
        actualizarFechas();
    }

    async generarReporte() {
        const empresa = document.getElementById('rep-empresa').value.trim();
        const objetivo = document.getElementById('rep-objetivo').value.trim() || 'Registrar y dar seguimiento a los tickets y actividades atendidos por la mesa de ayuda durante el período indicado.';
        const fechaInicio = document.getElementById('rep-fecha-inicio').value;
        const fechaFin = document.getElementById('rep-fecha-fin').value;
        const periodo = document.getElementById('rep-periodo').value;
        const anio = parseInt(document.getElementById('rep-anio').value, 10);

        if (!empresa) {
            alert('Selecciona la empresa del reporte.');
            return;
        }
        if (!fechaInicio || !fechaFin) {
            alert('Por favor, selecciona las fechas de inicio y fin.');
            return;
        }

        const btn = document.getElementById('btn-generar-reporte');
        if (btn) btn.disabled = true;
        try {
            await this.construirYDescargar({ empresa, objetivo, fechaInicio, fechaFin, periodo, anio }, true);
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    /** Arma el Excel con la plantilla y lo descarga. Con `guardar` lo registra en el historial de la base. */
    async construirYDescargar({ empresa, objetivo, fechaInicio, fechaFin, periodo, anio }, guardar) {
        const datos = this.model.obtenerDatosReporte({ fechaInicio, fechaFin, empresa });
        if (datos.length === 0) {
            alert('No hay tickets de esta empresa en este período.');
            return;
        }

        const totalTickets = datos.length;
        const totalHoras = Math.round(datos.reduce((sum, d) => sum + (parseFloat(d.horas) || 0), 0) * 100) / 100;
        const nombreArchivo = `Bitacora_${empresa.replace(/[^\wÁÉÍÓÚÑáéíóúñ-]+/g, '_')}_${periodo}_${anio}.xlsx`;

        try {
            const response = await fetch(`plantillas%20excel/Plantilla_Exportacion_Bitacora_Soporte.xlsx?v=${Date.now()}`);
            if (!response.ok) throw new Error('No se encontró la plantilla.');

            const workbook = new ExcelJS.Workbook();
            await workbook.xlsx.load(await response.arrayBuffer());

            // HOJA 1: PORTADA
            const wsPortada = workbook.getWorksheet('Portada');
            if (wsPortada) {
                wsPortada.getCell('D17').value = empresa.toUpperCase();
                wsPortada.getCell('D18').value = window.currentUser?.nombre || 'Sistema';
                wsPortada.getCell('J17').value = fechaInicio;
                wsPortada.getCell('J18').value = fechaFin;
                wsPortada.getCell('J19').value = new Date().toISOString().split('T')[0];
                wsPortada.getCell('D20').value = objetivo;

                if (this.logoBase64) {
                    const extension = this.logoBase64.includes('jpeg') ? 'jpeg' : 'png';
                    const imageId = workbook.addImage({ base64: this.logoBase64.split(',')[1], extension });
                    wsPortada.addImage(imageId, { tl: { col: 10, row: 1.5 }, ext: { width: 140, height: 90 }, editAs: 'oneCell' });
                }
            }

            // HOJA 2: TICKETS
            const wsTickets = workbook.getWorksheet('Tickets');
            if (wsTickets) {
                wsTickets.getCell('D4').value = totalTickets;
                wsTickets.getCell('G4').value = totalHoras;

                const ultimaFila = Math.max(50, 6 + datos.length);
                for (let i = 7; i <= ultimaFila; i++) {
                    for (let col = 2; col <= 13; col++) wsTickets.getCell(i, col).value = null;
                }

                let fila = 7;
                datos.forEach(d => {
                    const valores = [d.fechaInicio, d.fechaFin, d.ticket, d.usuario, d.medio, d.clasificacion,
                                     d.prioridad, d.estatus, parseFloat(d.horas) || 0, d.consultor, d.tipo, d.pais];
                    valores.forEach((valor, i) => {
                        const cell = wsTickets.getCell(fila, i + 2);
                        cell.value = valor;
                        cell.border = {
                            top: { style: 'thin', color: { argb: 'FFD1D5DB' } },
                            left: { style: 'thin', color: { argb: 'FFD1D5DB' } },
                            bottom: { style: 'thin', color: { argb: 'FFD1D5DB' } },
                            right: { style: 'thin', color: { argb: 'FFD1D5DB' } }
                        };
                        const col = i + 2;
                        cell.alignment = { vertical: 'middle', horizontal: (col === 5 || col === 7 || col === 11) ? 'left' : 'center' };
                    });
                    fila++;
                });
            }

            const wsResumen = workbook.getWorksheet('Resumen');
            if (wsResumen) workbook.removeWorksheet(wsResumen.id);

            workbook.views = [{ x: 0, y: 0, width: 10000, height: 20000, firstSheet: 0, activeTab: 0, visibility: 'visible' }];

            const buffer = await workbook.xlsx.writeBuffer();
            const blob = new Blob([buffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = nombreArchivo;
            a.click();
            setTimeout(() => window.URL.revokeObjectURL(url), 1000);
        } catch (error) {
            console.error('Error al generar el Excel:', error);
            alert('Hubo un error al generar el reporte: ' + error.message);
            return;
        }

        if (guardar) {
            try {
                await this.model.guardarReporte({
                    empresa, objetivo, periodo, anio, fechaInicio, fechaFin, nombreArchivo, totalTickets, totalHoras
                });
            } catch (error) {
                alert('El reporte se descargó, pero no se pudo guardar en el historial: ' + error.message);
            }
            this.renderHistorial();
            alert(`✅ Reporte generado con éxito: ${nombreArchivo}`);
        }
    }

    renderVistaPrevia() {
        const tbody = document.getElementById('tabla-reportes-preview');
        if (!tbody) return;

        const datos = this.model.obtenerDatosReporte();
        if (datos.length === 0) {
            tbody.innerHTML = '<tr><td colspan="12" style="text-align:center;padding:20px;color:#9CA3AF;">No hay tickets para mostrar.</td></tr>';
            return;
        }

        tbody.innerHTML = datos.map(d => `
            <tr class="ticket-row">
                <td>${esc(d.fechaInicio)}</td>
                <td>${esc(d.fechaFin)}</td>
                <td>${esc(d.ticket)}</td>
                <td>${esc(d.usuario)}</td>
                <td>${esc(d.medio)}</td>
                <td>${esc(d.clasificacion)}</td>
                <td>${esc(d.prioridad)}</td>
                <td>${esc(d.estatus)}</td>
                <td>${esc(d.horas)}</td>
                <td>${esc(d.consultor)}</td>
                <td>${esc(d.tipo)}</td>
                <td>${esc(d.pais)}</td>
            </tr>
        `).join('');
    }

    renderHistorial() {
        const tbody = document.getElementById('tabla-reportes-historial');
        if (!tbody) return;

        const reportes = this.model.obtenerHistorialReportes();
        if (reportes.length === 0) {
            tbody.innerHTML = '<tr><td colspan="3" style="text-align:center;padding:10px;color:#9CA3AF;">No hay reportes generados.</td></tr>';
            return;
        }

        tbody.innerHTML = reportes.map((r, index) => `
            <tr>
                <td title="${esc(r.empresa)}">${esc(r.periodo)} ${esc(r.anio)}<br><span style="font-size:.75rem;color:#6B7280;">${esc(r.empresa)}</span></td>
                <td>${esc(new Date(String(r.fechaCreacion).replace(' ', 'T')).toLocaleDateString('es-ES'))}</td>
                <td>
                    <button class="btn-action" title="Volver a descargar" onclick="window.descargarReporteHistorial(${index})">📥</button>
                </td>
            </tr>
        `).join('');
    }
}
