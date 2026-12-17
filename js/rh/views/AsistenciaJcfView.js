import { formatearFecha, BADGE_INACTIVO } from './PersonalView.js';
import { ASISTENCIA_TEXTO, esRetardoJcf, estadoJcf } from '../models/AsistenciaJcfModel.js';

/* Asistencia y retardos de los JCF. Aquí no se muestran ni se calculan horas. */

const $ = (id) => document.getElementById(id);

function esc(texto) {
    return String(texto ?? '').replace(/[&<>"']/g, (c) => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
    ));
}

const ICONO_EDITAR = '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04c.39-.39.39-1.02 0-1.41l-2.34-2.34c-.39-.39-1.02-.39-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"/></svg>';

const DIAS = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
const MARCA = { Puntual: '✓', Retardo: 'R', Falta: 'F', Justificada: 'J' };
const hoyIso = () => new Date().toLocaleDateString('en-CA');

function mostrar(modal) {
    modal.classList.add('active');
    Object.assign(modal.style, { display: 'flex', opacity: '1', visibility: 'visible' });
}
function ocultar(modal) {
    modal.classList.remove('active');
    Object.assign(modal.style, { display: '', opacity: '', visibility: '' });
}

/* ---------- Celdas comunes (historial y expediente) ---------- */
const estiloFila = (r) => (esRetardoJcf(r) ? 'background:#FEF2F2;' : '');

function celdasRegistro(r) {
    const entrada = !r.entrada ? '-'
        : (esRetardoJcf(r) ? `<span style="color:#DC2626; font-weight:700;" title="Retardo de ${r.retardo_min} min">${esc(r.entrada)}</span>` : esc(r.entrada));
    const asistencia = `<span class="jcf-estado ${r.asistencia.toLowerCase()}">${ASISTENCIA_TEXTO[r.asistencia]}</span>`;

    return `<td>${formatearFecha(r.fecha)}</td><td>${entrada}</td><td>${asistencia}</td>
            <td>${esc(r.observaciones) || '-'}</td>
            <td><button class="btn-action" data-accion="editar" data-id="${r.id}" title="Editar / corregir">${ICONO_EDITAR}</button></td>`;
}

export class AsistenciaJcfView {
    constructor() {
        this.tbody = $('jcf-asistencia-tbody');
        this.semana = $('jcf-semana-tbody');
        this.panel = $('exp-panel-asistencia');   // pestaña "Asistencia" del expediente de un JCF
        this.modal = $('jcf-asistencia-modal');
        this.pase = $('jcf-pase-modal');
        this.paseTbody = $('jcf-pase-tbody');

        this.filtros = {
            texto: $('filter-jcfas-texto'),
            desde: $('filter-jcfas-desde'),
            hasta: $('filter-jcfas-hasta'),
            estado: $('filter-jcfas-estado'),
            activo: $('filter-jcfas-activo'),
        };
        this.campos = {
            joven: $('jcfas-joven'),
            fecha: $('jcfas-fecha'),
            asistencia: $('jcfas-asistencia'),
            entrada: $('jcfas-entrada'),
            observaciones: $('jcfas-observaciones'),
        };
        this.horario = { entrada: null, tolerancia: null };

        ['input', 'change'].forEach((ev) => this.modal?.addEventListener(ev, () => this.actualizarFormulario()));
        this.paseTbody?.addEventListener('change', (e) => {
            if (e.target.matches('[data-campo="asistencia"]')) this.actualizarFilaPase(e.target.closest('tr'));
        });
        $('jcf-pase-todos')?.addEventListener('click', () => {
            this.paseTbody.querySelectorAll('[data-campo="asistencia"]').forEach((sel) => {
                sel.value = 'Asistio';
                this.actualizarFilaPase(sel.closest('tr'));
            });
        });
    }

    /* ---------- Eventos ---------- */
    alCambiarFiltros(cb) {
        Object.values(this.filtros).forEach((el) => {
            el?.addEventListener('input', cb);
            el?.addEventListener('change', cb);
        });
    }
    alRegistrar(cb) { $('btn-jcf-registrar')?.addEventListener('click', cb); }
    alPaseLista(cb) { $('btn-jcf-pase-lista')?.addEventListener('click', cb); }
    alMoverSemana(cb) {
        $('jcf-semana-prev')?.addEventListener('click', () => cb(-1));
        $('jcf-semana-next')?.addEventListener('click', () => cb(1));
        $('jcf-semana-hoy')?.addEventListener('click', () => cb(0));
    }
    // Botones de las tablas y del expediente: cb(accion, dataset)
    alClicAccion(cb) {
        [this.tbody, this.semana, this.panel].forEach((zona) => zona?.addEventListener('click', (e) => {
            const btn = e.target.closest('button[data-accion]');
            if (btn) cb(btn.dataset.accion, btn.dataset);
        }));
    }
    alFiltrarPanel(cb) {
        this.panel?.addEventListener('change', (e) => { if (e.target.closest('[data-filtro]')) cb(); });
    }
    alGuardar(cb) { $('btn-guardar-jcf-asistencia')?.addEventListener('click', cb); }
    alGuardarPase(cb) { $('btn-guardar-jcf-pase')?.addEventListener('click', cb); }
    alCambiarFechaPase(cb) { $('jcf-pase-fecha')?.addEventListener('change', (e) => cb(e.target.value)); }
    alCerrarModal(cb) {
        ['btn-cerrar-jcf-asistencia', 'btn-cancelar-jcf-asistencia'].forEach((id) => $(id)?.addEventListener('click', cb));
    }
    alCerrarPase(cb) {
        ['btn-cerrar-jcf-pase', 'btn-cancelar-jcf-pase'].forEach((id) => $(id)?.addEventListener('click', cb));
    }

    obtenerFiltros() {
        const f = this.filtros;
        return {
            texto: f.texto?.value || '',
            desde: f.desde?.value || '',
            hasta: f.hasta?.value || '',
            estado: f.estado?.value || 'todos',
            activo: f.activo?.value || 'activos',
        };
    }

    /* ---------- Pantalla ---------- */
    renderHorario(horario) {
        this.horario = horario;
        const el = $('jcf-horario-texto');
        if (el) {
            el.textContent = horario.entrada
                ? `Hora de entrada de los JCF: ${horario.entrada} (tolerancia de ${horario.tolerancia} min)`
                : 'No hay hora de entrada configurada para los JCF: no se detectarán retardos.';
        }
    }

    renderSemana({ dias, filas, totales }) {
        if (!this.semana) return;
        const hoy = hoyIso();
        $('jcf-semana-texto').textContent = `${formatearFecha(dias[0])} al ${formatearFecha(dias[6])}`;
        $('jcf-sem-asistencias').textContent = totales.asistencias;
        $('jcf-sem-retardos').textContent = totales.retardos;
        $('jcf-sem-faltas').textContent = totales.faltas;
        $('jcf-sem-justificadas').textContent = totales.justificadas;

        $('jcf-semana-thead').innerHTML = `<tr><th>Joven</th>${dias.map((f, i) =>
            `<th class="${f === hoy ? 'hoy' : ''}">${DIAS[i]} ${Number(f.slice(8))}</th>`).join('')}<th>Asistencias</th><th>Retardos</th><th>Faltas</th></tr>`;

        this.semana.innerHTML = filas.length === 0
            ? '<tr><td colspan="11" style="text-align:center;padding:40px;color:#9CA3AF;">No hay jóvenes activos.</td></tr>'
            : filas.map((j) => `
                <tr>
                    <td><strong>${esc(j.nombre)}</strong></td>
                    ${j.dias.map((r, i) => `<td>${this.celdaDia(j, dias[i], r, hoy)}</td>`).join('')}
                    <td>${j.asistencias}</td>
                    <td>${j.retardos ? `<strong style="color:#DC2626;">${j.retardos}</strong>` : '0'}</td>
                    <td>${j.faltas}</td>
                </tr>`).join('');
    }

    // Cada día es un botón: con registro se edita; sin registro se registra ese día
    celdaDia(joven, fecha, r, hoy) {
        if (r) {
            const estado = estadoJcf(r);
            const titulo = `${estado}${r.entrada ? ` · Entrada ${r.entrada}` : ''}${esRetardoJcf(r) ? ` (${r.retardo_min} min tarde)` : ''}`;
            return `<button type="button" class="jcf-dia ${estado.toLowerCase()}" data-accion="editar" data-id="${r.id}" title="${esc(titulo)}">${MARCA[estado]}</button>`;
        }
        if (fecha > hoy) return '<span class="jcf-dia vacio">·</span>';
        return `<button type="button" class="jcf-dia vacio" data-accion="registrar" data-joven="${joven.id}" data-fecha="${fecha}" title="Sin registro · clic para registrar">·</button>`;
    }

    renderHistorial(registros) {
        if (!this.tbody) return;
        this.tbody.innerHTML = registros.length === 0
            ? '<tr><td colspan="6" style="text-align:center;padding:40px;color:#9CA3AF;">No hay registros que coincidan.</td></tr>'
            : registros.map((r) => `
                <tr class="ticket-row${r.joven_activo === 0 ? ' fila-inactiva' : ''}" style="${estiloFila(r)}">
                    <td><strong>${esc(r.joven_nombre)}</strong>${r.joven_activo === 0 ? BADGE_INACTIVO : ''}</td>
                    ${celdasRegistro(r)}
                </tr>`).join('');
    }

    mostrarError(mensaje) {
        if (this.tbody) {
            this.tbody.innerHTML = `<tr><td colspan="6" style="text-align:center;padding:40px;color:#C8102E;">No se pudo cargar la asistencia: ${esc(mensaje)}</td></tr>`;
        }
    }

    /* ---------- Pestaña "Asistencia" del expediente del joven ---------- */
    renderPanel(jovenId) {
        if (!this.panel) return;
        const opcion = (v, t) => `<option value="${v}">${t}</option>`;
        this.panel.innerHTML = `
            <div data-asistencia-tarjetas></div>
            <div class="card" style="padding: 24px;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; gap:12px; flex-wrap:wrap;">
                    <h3 style="margin:0;">Historial de asistencia</h3>
                    <button class="btn-primary" data-accion="registrar" data-joven="${jovenId}" style="width:auto; padding:10px 18px;">+ Registrar asistencia</button>
                </div>
                <div class="table-filters" style="flex-wrap:wrap; align-items:center; margin-bottom:16px; gap:12px;">
                    <input type="date" class="filter-select" style="width:160px;" data-filtro="desde" title="Desde">
                    <input type="date" class="filter-select" style="width:160px;" data-filtro="hasta" title="Hasta">
                    <select class="filter-select" style="width:180px;" data-filtro="estado">
                        ${opcion('todos', 'Todos los registros')}${opcion('Puntual', 'Puntual')}${opcion('Retardo', 'Con retardo')}${opcion('Falta', 'Falta')}${opcion('Justificada', 'Justificada')}
                    </select>
                    <div class="rango-rapido">
                        <button type="button" class="btn-secondary" data-rango="hoy">Hoy</button>
                        <button type="button" class="btn-secondary" data-rango="semana">Esta semana</button>
                        <button type="button" class="btn-secondary" data-rango="semana-anterior">Semana anterior</button>
                        <button type="button" class="btn-secondary" data-rango="todo">Todo</button>
                    </div>
                </div>
                <div data-asistencia-tabla></div>
            </div>`;
    }

    obtenerFiltrosPanel() {
        const valor = (k) => this.panel?.querySelector(`[data-filtro="${k}"]`)?.value || '';
        return { desde: valor('desde'), hasta: valor('hasta'), estado: valor('estado') || 'todos' };
    }

    actualizarPanel(registros, resumen, retardosSemana) {
        const tarjetas = this.panel?.querySelector('[data-asistencia-tarjetas]');
        const tabla = this.panel?.querySelector('[data-asistencia-tabla]');
        if (!tarjetas || !tabla) return;

        const tarjeta = (valor, texto, color) =>
            `<div class="summary-card" style="border-top-color:${color};"><h2>${valor}</h2><p>${texto}</p></div>`;
        tarjetas.innerHTML = `<div class="tickets-summary-grid" style="grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));">
            ${tarjeta(retardosSemana, 'Retardos esta semana', '#DC2626')}
            ${tarjeta(resumen.retardos, 'Retardos (según filtros)', '#DC2626')}
            ${tarjeta(resumen.asistencias, 'Asistencias', '#10B981')}
            ${tarjeta(resumen.faltas, 'Faltas', 'var(--text-dark)')}
            ${tarjeta(resumen.justificadas, 'Justificadas', '#3B82F6')}
        </div>`;

        tabla.innerHTML = registros.length === 0
            ? '<p style="color:var(--text-light); text-align:center; padding:30px 0;">No hay asistencias que mostrar.</p>'
            : `<div class="table-container"><table class="tickets-table">
                <thead><tr><th>Fecha</th><th>Hora de entrada</th><th>Asistencia</th><th>Observaciones</th><th>Acciones</th></tr></thead>
                <tbody>${registros.map((r) => `<tr style="${estiloFila(r)}">${celdasRegistro(r)}</tr>`).join('')}</tbody>
               </table></div>`;
    }

    /* ---------- Modal: un registro ---------- */
    abrirModal({ jovenes, registro = null, jovenId = null, fecha = null }) {
        const c = this.campos;
        const hoy = hoyIso();
        const dia = registro?.fecha || fecha || hoy;
        const ahora = new Date().toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });

        $('jcf-asistencia-titulo').textContent = registro ? 'Editar asistencia' : 'Registrar asistencia';
        c.joven.innerHTML = '<option value="">Selecciona un joven</option>' +
            jovenes.map((j) => `<option value="${j.id}">${esc(j.nombre)}</option>`).join('');
        c.joven.value = String(registro?.joven_id || jovenId || '');
        c.fecha.value = dia;
        c.fecha.max = hoy;
        c.asistencia.value = registro?.asistencia || 'Asistio';
        // Si es de hoy se propone la hora actual (va llegando); si es de otro día, la hora oficial
        c.entrada.value = registro?.entrada || (dia === hoy && !registro ? ahora : (this.horario.entrada || ''));
        c.observaciones.value = registro?.observaciones || '';
        this.actualizarFormulario();
        mostrar(this.modal);
    }

    // Sin asistencia no hay hora de entrada; si llegó tarde se avisa antes de guardar
    actualizarFormulario() {
        const c = this.campos;
        const asistio = c.asistencia.value === 'Asistio';
        $('jcfas-grupo-entrada').style.display = asistio ? '' : 'none';

        const min = (t) => { const [h, m] = t.split(':').map(Number); return h * 60 + m; };
        const { entrada, tolerancia } = this.horario;
        const tarde = asistio && entrada && c.entrada.value ? min(c.entrada.value) - min(entrada) : 0;
        $('jcfas-aviso').textContent = tarde > (tolerancia ?? 0) ? `Se registrará como retardo de ${tarde} min (entrada: ${entrada}).` : '';
    }

    cerrarModal() { ocultar(this.modal); }

    leerFormulario() {
        const c = this.campos;
        return {
            joven_id: Number(c.joven.value) || 0,
            fecha: c.fecha.value,
            asistencia: c.asistencia.value,
            entrada: c.asistencia.value === 'Asistio' ? c.entrada.value : '',
            observaciones: c.observaciones.value.trim(),
        };
    }

    /* ---------- Modal: pase de lista ---------- */
    // filas: [{ id, nombre, registro|undefined }]
    abrirPase(fecha, filas) {
        $('jcf-pase-fecha').value = fecha;
        $('jcf-pase-fecha').max = hoyIso();
        this.renderPase(filas);
        mostrar(this.pase);
    }

    renderPase(filas) {
        this.paseTbody.innerHTML = filas.length === 0
            ? '<tr><td colspan="4" style="text-align:center;padding:30px;color:#9CA3AF;">No hay jóvenes activos.</td></tr>'
            : filas.map(({ id, nombre, registro }) => {
                const opcion = (v, t) => `<option value="${v}" ${(registro?.asistencia || '') === v ? 'selected' : ''}>${t}</option>`;
                return `<tr data-joven="${id}">
                    <td><strong>${esc(nombre)}</strong></td>
                    <td><select class="form-control" data-campo="asistencia">
                        ${registro ? '' : opcion('', 'Sin registrar')}${opcion('Asistio', 'Asistió')}${opcion('Falta', 'Falta')}${opcion('Justificada', 'Falta justificada')}
                    </select></td>
                    <td><input type="time" class="form-control" data-campo="entrada" value="${esc(registro?.entrada || this.horario.entrada || '')}"></td>
                    <td><input type="text" class="form-control" data-campo="observaciones" value="${esc(registro?.observaciones || '')}"></td>
                </tr>`;
            }).join('');
        this.paseTbody.querySelectorAll('tr[data-joven]').forEach((tr) => this.actualizarFilaPase(tr));
    }

    actualizarFilaPase(tr) {
        const valor = tr.querySelector('[data-campo="asistencia"]').value;
        tr.querySelector('[data-campo="entrada"]').disabled = valor !== 'Asistio';
        tr.querySelector('[data-campo="observaciones"]').disabled = valor === '';
    }

    leerPase() {
        const registros = [...this.paseTbody.querySelectorAll('tr[data-joven]')].map((tr) => {
            const valor = (k) => tr.querySelector(`[data-campo="${k}"]`).value.trim();
            const asistencia = valor('asistencia');
            return {
                joven_id: Number(tr.dataset.joven),
                nombre: tr.querySelector('strong').textContent,
                asistencia,
                entrada: asistencia === 'Asistio' ? valor('entrada') : '',
                observaciones: valor('observaciones'),
            };
        }).filter((r) => r.asistencia);
        return { fecha: $('jcf-pase-fecha').value, registros };
    }

    cerrarPase() { ocultar(this.pase); }

    bloquear(idBoton, bloqueado, texto) {
        const b = $(idBoton);
        if (!b) return;
        b.disabled = bloqueado;
        b.textContent = bloqueado ? 'Guardando…' : texto;
    }
}
