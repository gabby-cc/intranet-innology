import { formatearFecha } from './PersonalView.js';
import { ESTATUS } from '../models/EntrevistaModel.js';
import { CamposInvitacion, pintarEnvio } from '../../invitacionCorreo.js';

const $ = (id) => document.getElementById(id);

const MESES = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
const DIAS = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];

function esc(texto) {
    return String(texto ?? '').replace(/[&<>"']/g, (c) => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
    ));
}

function claseBadge(estatus) {
    if (estatus === 'Realizada') return 'badge-status resuelto';
    if (estatus === 'Cancelada' || estatus === 'No asistio') return 'badge-status atencion';
    return 'badge-status espera';
}

export const hoyISO = () => new Date().toLocaleDateString('en-CA');

const abrirOverlay = (el) => {
    if (!el) return;
    el.classList.add('active');
    Object.assign(el.style, { display: 'flex', opacity: '1', visibility: 'visible' });
};
const cerrarOverlay = (el) => {
    if (!el) return;
    el.classList.remove('active');
    Object.assign(el.style, { display: '', opacity: '', visibility: '' });
};

const ICONO_EDITAR = '<svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor"><path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04c.39-.39.39-1.02 0-1.41l-2.34-2.34c-.39-.39-1.02-.39-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"/></svg>';
const ESTILO_BTN_EDITAR = 'padding: 6px 12px; background: var(--primary-red); color: white; border-radius: 6px; font-size: 0.8rem; font-weight: 600; display: inline-flex; align-items: center; gap: 6px;';
const ESTILO_BTN_CONSULTAR = 'padding: 8px 14px; background: var(--primary-red); color: white; border-radius: 6px; font-weight: 600; font-size: 0.8rem;';

export class EntrevistaView {
    constructor() {
        this.grid = $('calendar-grid');
        // En intranet.html el calendario general ya usa "calendar-month-year"/"btn-prev-month", por eso RH lleva "rh-"
        this.mesAnio = $('rh-calendar-month-year');
        this.tbody = $('interviews-tbody');
        this.modal = $('interview-modal');
        this.detalle = $('interview-detail-modal');
        this.titulo = $('interview-modal-title');
        this.btnGuardar = $('btn-guardar-interview');
        this.grupoEnlace = $('group-enlace');
        this.pagInfo = $('interviews-pagination-info');
        this.pagContenedor = $('interviews-pagination');

        this.filtros = {
            texto: $('filter-entrevista-nombre'),
            tipo: $('filter-entrevista-tipo'),
            estatus: $('filter-entrevista-estado'),
            desde: $('filter-entrevista-desde'),
            hasta: $('filter-entrevista-hasta'),
            activo: $('filter-entrevista-activo'),   // por defecto solo candidatos activos
        };

        this.campos = {
            tipo: $('interview-tipo'),
            candidato: $('interview-candidato'),
            fecha: $('interview-fecha'),
            hora: $('interview-hora'),
            modalidad: $('interview-modalidad'),
            enlace: $('interview-enlace'),
            estatus: $('interview-estado'),
            observaciones: $('interview-observaciones'),
            responsable: $('interview-responsable'),
        };
        this.inv = new CamposInvitacion('interview');   // correo, ubicación e información para el invitado

        // Pestaña "Entrevistas" del expediente de Personal (la misma para Trainee y JCF)
        this.paneles = {
            Trainee: $('exp-panel-entrevistas'),
            JCF: $('exp-panel-entrevistas'),
        };

        // El enlace solo se muestra si la entrevista es online
        this.campos.modalidad?.addEventListener('change', () => this.actualizarEnlace());
        this.campos.candidato?.addEventListener('change', () => {
            this.inv.ponerContacto({ correo: this.correoDe(this.campos.tipo.value, Number(this.campos.candidato.value)) });
        });
    }

    actualizarEnlace() {
        if (this.grupoEnlace) {
            this.grupoEnlace.style.display = this.campos.modalidad.value === 'Online' ? 'block' : 'none';
        }
        this.inv.cambiarModalidad(this.campos.modalidad.value === 'Presencial');
    }

    /* ---------- Eventos ---------- */
    alClicNueva(cb) { $('btn-nueva-entrevista')?.addEventListener('click', cb); }
    alCambiarMes(cb) {
        $('rh-btn-prev-month')?.addEventListener('click', () => cb(-1));
        $('rh-btn-next-month')?.addEventListener('click', () => cb(1));
    }
    alClicCalendario(cb) {
        this.grid?.addEventListener('click', (e) => {
            const chip = e.target.closest('.cal-evt');
            if (chip) { cb('ver', { id: Number(chip.dataset.id) }); return; }
            const dia = e.target.closest('.cal-dia[data-fecha]');
            if (dia) cb('nueva', { fecha: dia.dataset.fecha });
        });
    }
    alCambiarFiltros(cb) {
        [...Object.values(this.filtros), $('entrevistas-listado')].forEach((el) => {
            if (!el) return;
            el.addEventListener('input', cb);
            el.addEventListener('change', cb);
        });
    }
    alLimpiarFiltros(cb) { $('btn-limpiar-filtros-entrevistas')?.addEventListener('click', cb); }
    alClicTabla(cb) {
        this.tbody?.addEventListener('click', (e) => {
            const btn = e.target.closest('button[data-action="ver"]');
            if (btn) cb(Number(btn.dataset.id));
        });
    }
    alClicPaneles(cb) {
        // Set: el mismo panel sirve a los dos tipos y solo debe escucharse una vez
        new Set(Object.values(this.paneles)).forEach((panel) => {
            panel?.addEventListener('click', (e) => {
                const btn = e.target.closest('button[data-action]');
                if (!btn) return;
                cb(btn.dataset.action, {
                    id: Number(btn.dataset.id),
                    tipo: btn.dataset.tipo,
                    candidatoId: Number(btn.dataset.candidato),
                });
            });
        });
    }
    alCerrarModal(cb) {
        ['btn-cerrar-modal-interview', 'btn-cancelar-modal-interview'].forEach((id) => $(id)?.addEventListener('click', cb));
        this.modal?.addEventListener('click', (e) => { if (e.target === this.modal) cb(); });
    }
    alCerrarDetalle(cb) {
        ['btn-cerrar-detalle-entrevista', 'btn-detalle-entrevista-cerrar'].forEach((id) => $(id)?.addEventListener('click', cb));
        this.detalle?.addEventListener('click', (e) => { if (e.target === this.detalle) cb(); });
    }
    alAccionDetalle({ editar, realizada, cancelar, correo }) {
        $('btn-entrevista-correo')?.addEventListener('click', correo);
        $('btn-entrevista-editar')?.addEventListener('click', editar);
        $('btn-entrevista-realizada')?.addEventListener('click', realizada);
        $('btn-entrevista-cancelar')?.addEventListener('click', cancelar);
    }
    alGuardar(cb) { this.btnGuardar?.addEventListener('click', cb); }
    alCambiarTipo(cb) { this.campos.tipo?.addEventListener('change', (e) => cb(e.target.value)); }

    /* ---------- Filtros ---------- */
    obtenerFiltros() {
        const f = this.filtros;
        return {
            texto: f.texto?.value || '',
            tipo: f.tipo?.value || 'todos',
            estatus: f.estatus?.value || 'todos',
            desde: f.desde?.value || '',
            hasta: f.hasta?.value || '',
            activo: f.activo?.value || 'activos',
        };
    }
    limpiarFiltros() {
        if (this.filtros.activo) this.filtros.activo.value = 'activos';
        const f = this.filtros;
        if (f.texto) f.texto.value = '';
        if (f.tipo) f.tipo.value = 'todos';
        if (f.estatus) f.estatus.value = 'todos';
        if (f.desde) f.desde.value = '';
        if (f.hasta) f.hasta.value = '';
    }
    valorListado() { return $('entrevistas-listado')?.value || 'periodo'; }

    /* ---------- Calendario ---------- */
    renderCalendario(fechaMes, entrevistasDelDia) {
        if (!this.grid) return;

        const year = fechaMes.getFullYear();
        const month = fechaMes.getMonth();
        if (this.mesAnio) this.mesAnio.textContent = `${MESES[month]} ${year}`;

        let html = DIAS.map((d) => `<div class="cal-dow">${d}</div>`).join('');

        // El calendario arranca en el lunes de la primera semana y termina en el domingo de la última
        const primero = new Date(year, month, 1);
        const ultimo = new Date(year, month + 1, 0);
        const inicio = new Date(year, month, 1 - ((primero.getDay() + 6) % 7));
        const fin = new Date(year, month, ultimo.getDate() + (6 - ((ultimo.getDay() + 6) % 7)));
        const hoy = hoyISO();

        for (const d = new Date(inicio); d <= fin; d.setDate(d.getDate() + 1)) {
            // Días de otros meses: se ven en gris y no se pueden usar
            if (d.getMonth() !== month) {
                html += `<div class="cal-dia cal-dia--otro"><span class="cal-num">${d.getDate()}</span></div>`;
                continue;
            }

            const fecha = d.toLocaleDateString('en-CA');   // AAAA-MM-DD

            const chips = entrevistasDelDia(fecha).map((e) => {
                const apagada = e.estatus === 'Cancelada' || e.estatus === 'No asistio';
                const clase = `cal-evt cal-evt--${e.tipo === 'JCF' ? 'jcf' : 'trainee'}${apagada ? ' cal-evt--cancelada' : ''}`;
                return `<button type="button" class="${clase}" data-id="${e.id}"
                            title="${esc(e.hora)} - ${esc(e.candidato_nombre)} (${esc(ESTATUS[e.estatus])})">${esc(e.hora)} ${esc(e.candidato_nombre.split(' ')[0])}</button>`;
            }).join('');

            // Solo hoy y los días futuros sirven para programar
            const dataFecha = fecha >= hoy ? ` data-fecha="${fecha}"` : '';
            html += `<div class="cal-dia${fecha === hoy ? ' cal-dia--hoy' : ''}"${dataFecha}>
                        <span class="cal-num">${d.getDate()}</span>${chips}
                     </div>`;
        }
        this.grid.innerHTML = html;
    }

    /* ---------- Tabla ---------- */
    renderTabla(entrevistas) {
        if (!this.tbody) return;
        if (entrevistas.length === 0) {
            this.tbody.innerHTML = '<tr><td colspan="8" style="text-align:center;padding:40px;color:#9CA3AF;">No hay entrevistas para mostrar.</td></tr>';
            return;
        }
        this.tbody.innerHTML = entrevistas.map((e) => {
            const enlace = e.enlace
                ? `<a href="${esc(e.enlace)}" target="_blank" rel="noopener noreferrer" style="color:var(--primary-red);font-weight:600;">Meet</a>`
                : '-';
            return `
                <tr class="ticket-row">
                    <td><strong>${esc(e.candidato_nombre)}</strong> <small style="color:var(--text-light);">· Filtro ${e.filtro}</small></td>
                    <td><span class="badge-type ${e.tipo === 'JCF' ? 'jcf' : 'trainee'}">${esc(e.tipo)}</span></td>
                    <td>${formatearFecha(e.fecha)}</td>
                    <td>${esc(e.hora)}</td>
                    <td>${esc(e.modalidad)}</td>
                    <td>${enlace}</td>
                    <td><span class="${claseBadge(e.estatus)}">${esc(ESTATUS[e.estatus])}</span></td>
                    <td><button class="btn-action" data-action="ver" data-id="${e.id}" style="${ESTILO_BTN_CONSULTAR}">Consultar</button></td>
                </tr>`;
        }).join('');
    }

    renderPaginacion({ pagina, totalPaginas, desde, hasta, total }, cb) {
        if (this.pagInfo) {
            this.pagInfo.textContent = total
                ? `Mostrando ${desde}–${hasta} de ${total} registros`
                : 'Mostrando 0 de 0 registros';
        }
        if (!this.pagContenedor) return;

        const boton = (texto, p, { activo = false, apagado = false } = {}) =>
            `<button type="button" class="btn-secondary" data-pagina="${p}" ${apagado ? 'disabled' : ''}
                style="padding:6px 12px;font-size:0.85rem;${activo ? 'background:var(--primary-red);color:#fff;border-color:var(--primary-red);' : ''}${apagado ? 'opacity:.5;cursor:default;' : ''}">${texto}</button>`;

        let html = boton('‹', pagina - 1, { apagado: pagina <= 1 });
        for (let p = 1; p <= totalPaginas; p++) html += boton(p, p, { activo: p === pagina });
        html += boton('›', pagina + 1, { apagado: pagina >= totalPaginas });

        this.pagContenedor.innerHTML = html;
        this.pagContenedor.onclick = (e) => {
            const b = e.target.closest('button[data-pagina]');
            if (b && !b.disabled) cb(Number(b.dataset.pagina));
        };
    }

    mostrarError(mensaje) {
        if (this.tbody) {
            this.tbody.innerHTML = `<tr><td colspan="8" style="text-align:center;padding:30px;color:#C8102E;">No se pudieron cargar las entrevistas: ${esc(mensaje)}</td></tr>`;
        }
    }

    /* ---------- Pestaña "Entrevistas" de los expedientes ---------- */
    renderPanel(tipo, candidatoId, entrevistas) {
        const panel = this.paneles[tipo];
        if (!panel) return;

        const tabla = entrevistas.length === 0
            ? '<p style="color: var(--text-light); text-align:center; padding: 30px 0;">Aún no hay entrevistas programadas para este candidato.</p>'
            : `<div class="table-container"><table class="tickets-table">
                    <thead><tr><th>Filtro</th><th>Fecha</th><th>Hora</th><th>Modalidad</th><th>Estado</th><th>Acciones</th></tr></thead>
                    <tbody>${entrevistas.map((e) => `
                        <tr>
                            <td>Filtro ${e.filtro}</td>
                            <td>${formatearFecha(e.fecha)}</td>
                            <td>${esc(e.hora)}</td>
                            <td>${esc(e.modalidad)} ${e.enlace ? `<a href="${esc(e.enlace)}" target="_blank" rel="noopener noreferrer" style="color:var(--primary-red); font-size:0.8rem;">(Link)</a>` : ''}</td>
                            <td><span class="${claseBadge(e.estatus)}">${esc(ESTATUS[e.estatus])}</span></td>
                            <td><button class="btn-action" data-action="editar" data-id="${e.id}" style="${ESTILO_BTN_EDITAR}">${ICONO_EDITAR} Editar</button></td>
                        </tr>`).join('')}
                    </tbody></table></div>`;

        panel.innerHTML = `
            <div class="card" style="padding: 24px;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; gap:12px; flex-wrap:wrap;">
                    <h3 style="margin:0;">Historial de entrevistas</h3>
                    <button class="btn-primary" data-action="programar" data-tipo="${tipo}" data-candidato="${candidatoId}" style="width:auto; padding:10px 18px;">+ Programar entrevista</button>
                </div>
                ${tabla}
            </div>`;
    }

    /* ---------- Modal de captura ---------- */
    llenarCandidatos(candidatos, seleccionadoId = null) {
        const select = this.campos.candidato;
        select.innerHTML = '<option value="">Selecciona un candidato</option>' +
            candidatos.map((c) => `<option value="${c.id}">${esc(c.nombre)}</option>`).join('');
        select.value = seleccionadoId ? String(seleccionadoId) : '';
    }

    // Responsables (equipo de RH). Si el de la entrevista ya no está en la lista, se conserva.
    llenarResponsables(lista, actual) {
        const opciones = actual && !lista.some((r) => r.id === actual.id) ? [...lista, actual] : lista;
        this.campos.responsable.innerHTML = opciones.map((r) => `<option value="${r.id}">${esc(r.nombre)}</option>`).join('');
        if (actual) this.campos.responsable.value = String(actual.id);
    }

    // Correo conocido de un candidato; lo define el controlador
    correoDe() { return ''; }

    abrirModalNueva({ fecha, tipo, candidatos, candidatoId }) {
        const c = this.campos;
        const hoy = hoyISO();
        this.titulo.textContent = 'Nueva Entrevista';
        c.tipo.disabled = false;
        c.candidato.disabled = false;
        c.tipo.value = tipo;
        this.llenarCandidatos(candidatos, candidatoId);
        c.fecha.disabled = false;
        c.fecha.min = hoy;                                   // no se puede elegir una fecha pasada
        c.fecha.title = '';
        c.fecha.value = fecha && fecha >= hoy ? fecha : hoy;
        c.hora.value = '10:00';
        c.modalidad.value = 'Online';
        c.enlace.value = '';
        c.estatus.value = 'Programada';
        c.observaciones.value = '';
        this.inv.llenar({ correo: candidatoId ? this.correoDe(tipo, candidatoId) : '' });
        this.mostrarModal();
    }

    abrirModalEditar(e) {
        const c = this.campos;
        const esPasada = e.fecha < hoyISO();
        this.titulo.textContent = 'Editar Entrevista';
        c.tipo.value = e.tipo;
        c.candidato.innerHTML = `<option value="${e.candidato_id}">${esc(e.candidato_nombre)}</option>`;
        c.candidato.value = String(e.candidato_id);
        c.tipo.disabled = true;        // el candidato no se puede cambiar al editar
        c.candidato.disabled = true;
        c.fecha.value = e.fecha;
        c.fecha.disabled = esPasada;   // entrevista pasada: se edita todo menos la fecha
        c.fecha.min = esPasada ? '' : hoyISO();
        c.fecha.title = esPasada ? 'La fecha de una entrevista pasada no se puede cambiar' : '';
        c.hora.value = e.hora;
        c.modalidad.value = e.modalidad;
        c.enlace.value = e.enlace || '';
        c.estatus.value = e.estatus;
        c.observaciones.value = e.observaciones || '';
        const correo = e.correo_invitado || this.correoDe(e.tipo, e.candidato_id);
        this.inv.llenar({ correo, ubicacion: e.ubicacion, indicaciones: e.indicaciones, enviar: Boolean(correo) });
        this.mostrarModal();
    }

    mostrarModal() {
        this.actualizarEnlace();
        abrirOverlay(this.modal);
    }

    cerrarModal() { cerrarOverlay(this.modal); }

    leerFormulario() {
        const c = this.campos;
        return {
            tipo: c.tipo.value,
            candidato_id: Number(c.candidato.value) || 0,
            fecha: c.fecha.value,
            hora: c.hora.value,
            modalidad: c.modalidad.value,
            enlace: c.enlace.value.trim(),
            estatus: c.estatus.value,
            observaciones: c.observaciones.value.trim(),
            responsable_id: Number(c.responsable.value) || 0,
            ...this.inv.leer(),
        };
    }

    bloquearGuardar(bloqueado) {
        if (!this.btnGuardar) return;
        this.btnGuardar.disabled = bloqueado;
        this.btnGuardar.textContent = bloqueado ? 'Guardando…' : 'Guardar';
    }

    /* ---------- Detalle (solo lectura) ---------- */
    abrirDetalle(e) {
        const t = (id, v) => { const el = $(id); if (el) el.textContent = v; };
        t('edet-titulo', e.candidato_nombre);
        t('edet-tipo', e.tipo === 'JCF' ? 'Jóvenes Construyendo el Futuro' : 'Trainee');
        t('edet-filtro', `Filtro ${e.filtro}`);
        t('edet-fecha', formatearFecha(e.fecha));
        t('edet-hora', e.hora);
        t('edet-modalidad', e.modalidad);
        t('edet-responsable', e.responsable || '-');
        t('edet-ubicacion', e.ubicacion || '-');
        pintarEnvio($('edet-correo'), $('btn-entrevista-correo'), e.envio, {
            vigente: e.estatus === 'Programada' && e.fecha >= hoyISO(), cancelada: e.estatus === 'Cancelada',
        });
        t('edet-observaciones', e.observaciones || 'Sin observaciones.');

        const badge = $('edet-estatus');
        if (badge) {
            badge.textContent = ESTATUS[e.estatus] || e.estatus;
            badge.className = claseBadge(e.estatus);
        }
        const enlace = $('edet-enlace');
        if (enlace) {
            enlace.innerHTML = e.enlace
                ? `<a href="${esc(e.enlace)}" target="_blank" rel="noopener noreferrer" style="color:var(--primary-red);font-weight:600;">${esc(e.enlace)}</a>`
                : '-';
        }

        $('btn-entrevista-realizada').style.display = e.estatus === 'Realizada' ? 'none' : '';
        $('btn-entrevista-cancelar').style.display = e.estatus === 'Cancelada' ? 'none' : '';
        abrirOverlay(this.detalle);
    }

    cerrarDetalle() { cerrarOverlay(this.detalle); }
}