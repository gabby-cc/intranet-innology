import {
    $, esc, formatearFecha, claseEstatus, llenarSelect, pintarPaginacion,
    abrirOverlay, cerrarOverlay, isoDe, fechaDeISO, hoyISO,
} from './util.js';
import { CamposInvitacion, pintarEnvio } from '../../invitacionCorreo.js';

const DIAS = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
const MAX_POR_DIA = 3;

export const lunesDe = (fecha) => {
    const d = new Date(fecha.getFullYear(), fecha.getMonth(), fecha.getDate());
    d.setDate(d.getDate() - ((d.getDay() + 6) % 7));
    return d;
};

const claseTipo = (e) => `cal-evt--${e.tipo_cartera === 'Cliente' ? 'cliente' : 'alianza'}`;
const claseCancel = (e) => (e.estatus === 'Cancelada' ? ' cal-evt--cancelada' : '');

export class CalendarioView {
    constructor() {
        this.cont = $('cal-contenedor');
        this.tbody = $('reuniones-tbody');
        this.modal = $('reunion-modal');
        this.detalle = $('reunion-detalle-modal');
        this.btnGuardar = $('btn-guardar-reunion');

        this.filtros = {
            texto: $('filter-reunion-texto'),
            tipo: $('filter-reunion-tipo'),
            desde: $('filter-reunion-desde'),
            hasta: $('filter-reunion-hasta'),
            estatus: $('filter-reunion-estatus'),
        };
        this.campos = {
            titulo: $('reunion-titulo'),
            tipo_cartera: $('reunion-tipo'),
            id_empresa: $('reunion-empresa'),
            fecha: $('reunion-fecha'),
            hora_inicio: $('reunion-hora-inicio'),
            hora_fin: $('reunion-hora-fin'),
            id_usuario_responsable: $('reunion-responsable'),
            modalidad: $('reunion-modalidad'),
            liga_meet: $('reunion-liga'),
            descripcion: $('reunion-descripcion'),
            estatus: $('reunion-estatus'),
        };
        // Nombre, correo, ubicación e información para la persona invitada
        this.inv = new CamposInvitacion('reunion', { pideNombre: true });
    }

    /* ---------- Eventos ---------- */
    alCambiarFiltros(cb) {
        [...Object.values(this.filtros), $('reuniones-listado')].forEach((el) => {
            if (!el) return;
            el.addEventListener('input', cb);
            el.addEventListener('change', cb);
        });
    }
    alLimpiarFiltros(cb) { $('btn-limpiar-filtros-reuniones')?.addEventListener('click', cb); }
    alNavegar(cb) {
        $('cal-prev')?.addEventListener('click', () => cb('prev'));
        $('cal-next')?.addEventListener('click', () => cb('next'));
        $('cal-hoy')?.addEventListener('click', () => cb('hoy'));
    }
    alCambiarVista(cb) {
        document.querySelectorAll('.cal-vista-btn').forEach((b) => b.addEventListener('click', () => cb(b.dataset.vista)));
    }
    alClicCalendario(cbEvento, cbDia) {
        this.cont?.addEventListener('click', (e) => {
            const ev = e.target.closest('[data-evento]');
            if (ev) { cbEvento(Number(ev.dataset.evento)); return; }
            const dia = e.target.closest('[data-dia]');
            if (dia) cbDia(dia.dataset.dia);
        });
    }
    alClicTabla(cb) {
        this.tbody?.addEventListener('click', (e) => {
            const b = e.target.closest('button[data-action]');
            if (b) cb(Number(b.dataset.id));
        });
    }
    alClicNueva(cb) { $('btn-nueva-reunion')?.addEventListener('click', cb); }
    alCambiarTipo(cb) { this.campos.tipo_cartera?.addEventListener('change', cb); }
    alCambiarEmpresa(cb) { this.campos.id_empresa?.addEventListener('change', cb); }
    alCambiarModalidad(cb) { this.campos.modalidad?.addEventListener('change', cb); }
    alGuardar(cb) { this.btnGuardar?.addEventListener('click', cb); }
    alCerrarModal(cb) {
        ['btn-cerrar-modal-reunion', 'btn-cancelar-modal-reunion'].forEach((id) => $(id)?.addEventListener('click', cb));
        this.modal?.addEventListener('click', (e) => { if (e.target === this.modal) cb(); });
    }
    alCerrarDetalle(cb) {
        ['btn-cerrar-detalle-reunion', 'btn-detalle-cerrar'].forEach((id) => $(id)?.addEventListener('click', cb));
        this.detalle?.addEventListener('click', (e) => { if (e.target === this.detalle) cb(); });
    }
    alAccionDetalle({ editar, realizada, cancelar, correo }) {
        $('btn-reunion-correo')?.addEventListener('click', correo);
        $('btn-reunion-editar')?.addEventListener('click', editar);
        $('btn-reunion-realizada')?.addEventListener('click', realizada);
        $('btn-reunion-cancelar')?.addEventListener('click', cancelar);
    }

    /* ---------- Filtros y desplegables ---------- */
    llenarOpciones(opciones) {
        llenarSelect(this.campos.id_usuario_responsable, opciones.responsables, 'Selecciona un responsable');
        this.inv.direccion = opciones.direccion || '';
    }
    llenarEmpresas(lista, seleccionada = '') {
        llenarSelect(this.campos.id_empresa, lista, 'Selecciona una empresa');
        this.campos.id_empresa.value = seleccionada;
    }
    obtenerFiltros() {
        const v = (el) => el?.value || '';
        const f = this.filtros;
        return {
            texto: v(f.texto), tipo: v(f.tipo), responsable: '',
            estatus: v(f.estatus), desde: v(f.desde), hasta: v(f.hasta),
        };
    }
    limpiarFiltros() { Object.values(this.filtros).forEach((el) => { if (el) el.value = ''; }); }
    valorListado() { return $('reuniones-listado')?.value || 'periodo'; }

    /* ---------- Calendario ---------- */
    marcarVista(vista) {
        document.querySelectorAll('.cal-vista-btn').forEach((b) => b.classList.toggle('activa', b.dataset.vista === vista));
    }

    renderTitulo(vista, ref) {
        let t;
        if (vista === 'mes') {
            const mes = ref.toLocaleDateString('es-MX', { month: 'long' });
            t = `${mes.charAt(0).toUpperCase()}${mes.slice(1)} ${ref.getFullYear()}`;   // "Noviembre 2026"
        } else if (vista === 'semana') {
            const ini = lunesDe(ref); const fin = new Date(ini); fin.setDate(fin.getDate() + 6);
            const f = (d) => d.toLocaleDateString('es-MX', { day: 'numeric', month: 'short' });
            t = `${f(ini)} – ${f(fin)} ${fin.getFullYear()}`;
        } else {
            t = ref.toLocaleDateString('es-MX', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
        }
        $('cal-titulo').textContent = t;
    }

    renderCalendario(vista, ref, eventos, hoy) {
        const porDia = {};
        eventos.forEach((e) => { (porDia[e.fecha] ||= []).push(e); });
        Object.values(porDia).forEach((l) => l.sort((a, b) => a.hora_inicio.localeCompare(b.hora_inicio)));
        this.renderTitulo(vista, ref);
        this.marcarVista(vista);
        this.cont.innerHTML = vista === 'mes' ? this.htmlMes(ref, porDia, hoy)
            : vista === 'semana' ? this.htmlSemana(ref, porDia, hoy)
                : this.htmlDia(ref, porDia);
    }

    chip(e) {
        const hora = e.hora_inicio;
        return `<button class="cal-evt ${claseTipo(e)}${claseCancel(e)}" data-evento="${e.id}"
                    title="${esc(`${hora} · ${e.titulo} · ${e.empresa} (${e.estatus})`)}">${hora} ${esc(e.empresa)}</button>`;
    }

    tarjeta(e) {
        const rango = e.hora_fin ? `${e.hora_inicio} – ${e.hora_fin}` : e.hora_inicio;
        const meet = e.liga_meet
            ? `<a href="${esc(e.liga_meet)}" target="_blank" rel="noopener noreferrer" class="cal-meet">Unirse a Meet</a>` : '';
        return `<div class="cal-card ${claseTipo(e)}${claseCancel(e)}" data-evento="${e.id}">
                    <div class="cal-card-hora">${rango}</div>
                    <div class="cal-card-titulo">${esc(e.titulo)}</div>
                    <div class="cal-card-sub">${esc(e.empresa)} · ${e.tipo_cartera}</div>
                    <div class="cal-card-sub">${esc(e.responsable)}</div>
                    <div style="margin-top:6px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                        <span class="${claseEstatus(e.estatus)}">${e.estatus}</span>${meet}
                    </div>
                </div>`;
    }

    htmlMes(ref, porDia, hoy) {
        const primero = new Date(ref.getFullYear(), ref.getMonth(), 1);
        const ultimo = new Date(ref.getFullYear(), ref.getMonth() + 1, 0);
        let html = `<div class="cal-mes">${DIAS.map((d) => `<div class="cal-dow">${d}</div>`).join('')}`;
        for (let d = lunesDe(primero); d <= ultimo; d.setDate(d.getDate() + 1)) {
            const iso = isoDe(d);
            const lista = porDia[iso] || [];
            const clases = ['cal-dia'];
            if (d.getMonth() !== ref.getMonth()) clases.push('cal-dia--otro');
            if (iso === hoy) clases.push('cal-dia--hoy');
            const dataDia = (d.getMonth() === ref.getMonth() && iso >= hoy) ? ` data-dia="${iso}"` : '';
            html += `<div class="${clases.join(' ')}"${dataDia}><span class="cal-num">${d.getDate()}</span>` +
                lista.map((e) => this.chip(e)).join('') +
                '</div>';
        }
        return html + '</div>';
    }

    htmlSemana(ref, porDia, hoy) {
        let html = '<div class="cal-semana">';
        const d = lunesDe(ref);
        for (let i = 0; i < 7; i++, d.setDate(d.getDate() + 1)) {
            const iso = isoDe(d);
            const lista = porDia[iso] || [];
            html += `<div class="cal-col${iso === hoy ? ' cal-col--hoy' : ''}">
                        <button class="cal-col-head" data-dia="${iso}">${DIAS[i]} ${d.getDate()}</button>
                        ${lista.length ? lista.map((e) => this.tarjeta(e)).join('') : '<p class="cal-vacio">Sin reuniones</p>'}
                     </div>`;
        }
        return html + '</div>';
    }

    htmlDia(ref, porDia) {
        const lista = porDia[isoDe(ref)] || [];
        return `<div class="cal-dia-lista">${lista.length
            ? lista.map((e) => this.tarjeta(e)).join('')
            : '<p class="cal-vacio" style="padding:30px;text-align:center;">No hay reuniones este día.</p>'}</div>`;
    }

    /* ---------- Listado ---------- */
    renderTabla(registros) {
        if (!this.tbody) return;
        if (registros.length === 0) {
            this.tbody.innerHTML = '<tr><td colspan="10" style="text-align:center;padding:40px;color:#9CA3AF;">No hay reuniones para mostrar.</td></tr>';
            return;
        }
        this.tbody.innerHTML = registros.map((r) => `
            <tr class="ticket-row">
                <td><strong>${esc(r.empresa)}</strong></td>
                <td><span class="badge-cartera badge-cartera--${r.tipo_cartera === 'Cliente' ? 'cliente' : 'alianza'}">${r.tipo_cartera}</span></td>
                <td>${esc(r.titulo)}</td>
                <td>${formatearFecha(r.fecha)}</td>
                <td>${r.hora_inicio}${r.hora_fin ? ' – ' + r.hora_fin : ''}</td>
                <td>${esc(r.responsable)}</td>
                <td>${esc(r.modalidad)}</td>
                <td>${r.liga_meet ? `<a href="${esc(r.liga_meet)}" target="_blank" rel="noopener noreferrer" style="color:var(--primary-red);font-weight:600;">Meet</a>` : '-'}</td>
                <td><span class="${claseEstatus(r.estatus)}">${r.estatus}</span></td>
                <td><button class="btn-action" data-action="ver" data-id="${r.id}"
                    style="padding:8px 14px;background:var(--primary-red);color:white;border-radius:6px;font-weight:600;font-size:0.8rem;">Consultar</button></td>
            </tr>`).join('');
    }
    renderPaginacion(datos, cb) { pintarPaginacion($('reuniones-pagination-info'), $('reuniones-pagination'), datos, cb); }
    mostrarError(m) {
        if (this.tbody) this.tbody.innerHTML = `<tr><td colspan="10" style="text-align:center;padding:40px;color:#C8102E;white-space:normal;">No se pudieron cargar las reuniones: ${esc(m)}</td></tr>`;
    }

    /* ---------- Modal de captura ---------- */
    abrirModal(reunion, valoresIniciales) {
        const c = this.campos;
        Object.values(c).forEach((el) => { if (el) el.value = ''; });
        c.modalidad.value = 'En línea';
        c.estatus.value = 'Programada';
        if (reunion) {
            c.titulo.value = reunion.titulo;
            c.tipo_cartera.value = reunion.tipo_cartera === 'Cliente' ? 'cliente' : 'alianza';
            c.fecha.value = reunion.fecha;
            c.hora_inicio.value = reunion.hora_inicio;
            c.hora_fin.value = reunion.hora_fin || '';
            c.id_usuario_responsable.value = reunion.id_usuario_responsable;
            c.modalidad.value = reunion.modalidad;
            c.liga_meet.value = reunion.liga_meet || '';
            c.descripcion.value = reunion.descripcion || '';
            c.estatus.value = reunion.estatus;
        } else {
            Object.entries(valoresIniciales || {}).forEach(([k, v]) => { if (c[k]) c[k].value = v; });
        }
        $('reunion-modal-titulo').textContent = reunion ? 'Editar reunión' : 'Nueva reunión';
        const esPasada = Boolean(reunion && reunion.fecha < hoyISO());
        c.fecha.disabled = esPasada;                       // reunión pasada: se edita, pero sin cambiar la fecha
        c.fecha.min = esPasada ? '' : hoyISO();            // no se puede elegir una fecha anterior a hoy
        c.fecha.title = esPasada ? 'La fecha de una reunión pasada no se puede cambiar' : '';
        this.inv.llenar(reunion ? {
            nombre: reunion.nombre_invitado, correo: reunion.correo_invitado, ubicacion: reunion.ubicacion,
            indicaciones: reunion.indicaciones, enviar: Boolean(reunion.correo_invitado),
        } : {});
        this.mostrarLiga();
        abrirOverlay(this.modal);
    }
    mostrarLiga() {
        $('grp-reunion-liga').style.display = this.campos.modalidad.value === 'En línea' ? '' : 'none';
        this.inv.cambiarModalidad(this.campos.modalidad.value === 'Presencial');
    }
    cerrarModal() { cerrarOverlay(this.modal); }
    leerFormulario() {
        const d = {};
        Object.entries(this.campos).forEach(([k, el]) => { d[k] = (el?.value || '').trim(); });
        return { ...d, ...this.inv.leer() };
    }
    bloquearGuardar(b) {
        if (!this.btnGuardar) return;
        this.btnGuardar.disabled = b;
        this.btnGuardar.textContent = b ? 'Guardando…' : 'Guardar';
    }

    /* ---------- Detalle ---------- */
    abrirDetalle(r) {
        const t = (id, v) => { $(id).textContent = v; };
        t('rdet-titulo', r.titulo);
        t('rdet-empresa', `${r.empresa} (${r.numero_empresa || '-'})`);
        t('rdet-tipo', r.tipo_cartera);
        t('rdet-fecha', formatearFecha(r.fecha));
        t('rdet-hora', r.hora_fin ? `${r.hora_inicio} – ${r.hora_fin}` : r.hora_inicio);
        t('rdet-responsable', r.responsable);
        t('rdet-modalidad', r.modalidad);
        t('rdet-ubicacion', r.ubicacion || '-');
        pintarEnvio($('rdet-correo'), $('btn-reunion-correo'), r.envio, {
            vigente: ['Programada', 'Reprogramada'].includes(r.estatus) && r.fecha >= hoyISO(), cancelada: r.estatus === 'Cancelada',
        });
        t('rdet-descripcion', r.descripcion || 'Sin observaciones.');
        t('rdet-registro', `Registrada por ${r.registrado_por}`);
        const badge = $('rdet-estatus');
        badge.textContent = r.estatus;
        badge.className = claseEstatus(r.estatus);
        $('rdet-liga').innerHTML = r.liga_meet
            ? `<a href="${esc(r.liga_meet)}" target="_blank" rel="noopener noreferrer" style="color:var(--primary-red);font-weight:600;">${esc(r.liga_meet)}</a>` : '-';

        $('grp-reunion-acciones').style.display = r.puede_modificar ? '' : 'none';
        $('btn-reunion-realizada').style.display = r.estatus === 'Realizada' ? 'none' : '';
        $('btn-reunion-cancelar').style.display = r.estatus === 'Cancelada' ? 'none' : '';
        abrirOverlay(this.detalle);
    }
    cerrarDetalle() { cerrarOverlay(this.detalle); }
}
