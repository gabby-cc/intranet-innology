import { nombreCompleto } from '../models/PersonalModel.js';

const $ = (id) => document.getElementById(id);

const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

export function formatearFecha(iso) {
    if (!iso) return '-';
    const [y, m, d] = String(iso).slice(0, 10).split('-');
    return `${d} ${MESES[parseInt(m, 10) - 1]} ${y}`;
}

// Evita que un texto guardado en la BD se interprete como HTML
export function esc(texto) {
    return String(texto ?? '').replace(/[&<>"']/g, (c) => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
    ));
}

// Etiqueta "Inactivo" junto al nombre (sql/010: activo = 0)
export const BADGE_INACTIVO = ' <span class="badge-inactivo">Inactivo</span>';

/** Pone o quita la etiqueta "Inactivo" junto al nombre del expediente. */
export function marcarInactivo(el, inactivo) {
    if (!el) return;
    el.querySelector('.badge-inactivo')?.remove();
    if (inactivo) el.insertAdjacentHTML('beforeend', BADGE_INACTIVO);
}

/** Etiqueta de color por tipo de personal. */
export const badgeTipo = (tipo) => `<span class="badge-type ${String(tipo).toLowerCase()}">${esc(tipo)}</span>`;

const idVisible = (id) => 'PE-' + String(id).padStart(3, '0');

function claseSeleccion(estatus) {
    if (estatus === 'Aprobado') return 'badge-status resuelto';
    if (estatus === 'Rechazado') return 'badge-status atencion';
    return 'badge-status espera';
}

/** Liberación de un JCF: un año exacto después de su inicio ('YYYY-MM-DD'). El 29 de febrero pasa al 28, igual que en la base. */
export function liberacionJcf(inicio) {
    if (!inicio) return '';
    const [y, m, d] = inicio.slice(0, 10).split('-').map(Number);
    const dia = m === 2 && d === 29 ? 28 : d;
    return `${y + 1}-${String(m).padStart(2, '0')}-${String(dia).padStart(2, '0')}`;
}

/** Texto de días restantes con su semáforo (los calcula el servidor: php/rh/_personal.php). */
export function textoDiasRestantes(t) {
    if (!t || t.dias_restantes == null) return null;
    const texto = t.terminado ? 'Ya terminó' : (t.dias_restantes === 0 ? 'Termina hoy' : `${t.dias_restantes} día${t.dias_restantes === 1 ? '' : 's'}`);
    return `<span class="semaforo semaforo--${t.semaforo}"></span> ${texto}`;
}

/** "54 días hábiles de 9 h": lo que le falta a un Trainee según su turno. */
export const textoDiasHabiles = (t) => `${t.dias_habiles} día${t.dias_habiles === 1 ? '' : 's'} hábil${t.dias_habiles === 1 ? '' : 'es'} de ${t.horas_dia} h`;

// Pestañas del expediente que tiene cada tipo
const PESTANAS = {
    Trainee: ['general', 'entrevistas', 'horas', 'documentos'],
    JCF: ['general', 'entrevistas', 'asistencia', 'documentos'],
    Interno: ['general', 'documentos'],
    Externo: ['general', 'documentos'],
};

const ICONO_OJO = '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z"/></svg>';

export class PersonalView {
    constructor() {
        this.tbody = $('personal-tbody');
        this.info = $('personal-pagination-info');
        this.paginacion = $('personal-pagination');
        this.modal = $('personal-modal');
        this.btnGuardar = $('btn-guardar-personal');

        this.filtros = {
            texto: $('filter-personal-text'),
            tipo: $('filter-personal-tipo'),
            activo: $('filter-personal-activo'),   // por defecto "Solo activos"
        };

        this.campos = {
            tipo: $('personal-tipo'),
            nombre: $('personal-nombre'),
            apellido_paterno: $('personal-apellido-paterno'),
            apellido_materno: $('personal-apellido-materno'),
            telefono: $('personal-telefono'),
            correo: $('personal-correo'),
            fecha_nacimiento: $('personal-fecha-nacimiento'),
            direccion: $('personal-direccion'),
            universidad: $('personal-universidad'),
            carrera: $('personal-carrera'),
            turno: $('personal-turno'),
            trainee_fecha_inicio: $('personal-trainee-fecha-inicio'),
            horas_requeridas: $('personal-horas-requeridas'),
            experiencia: $('personal-experiencia'),
            profesion: $('personal-profesion'),
            jcf_fecha_inicio: $('personal-jcf-fecha-inicio'),
            liberacion: $('personal-jcf-liberacion'),   // solo se muestra: inicio + 1 año
            activo: $('personal-activo'),
            fecha_registro: $('personal-fecha-registro'),
            estatus: $('personal-estado'),
            observaciones: $('personal-observaciones'),
        };

        // Al elegir el tipo se muestran sus campos
        this.campos.tipo?.addEventListener('change', () => this.mostrarCamposDeTipo(this.campos.tipo.value));
        // JCF: la liberación se calcula sola con la fecha de inicio
        this.campos.jcf_fecha_inicio?.addEventListener('input', () => this.ponerLiberacion());
        this.campos.jcf_fecha_inicio?.addEventListener('change', () => this.ponerLiberacion());

        this.tabs = document.querySelectorAll('.exp-tab');
        this.tabs.forEach((tab) => tab.addEventListener('click', () => this.activarPestana(tab.dataset.expTab)));

        this.tabsPersonal = document.querySelectorAll('.personal-tab');
    }

    /* ---------- Eventos (el controlador decide qué hacer con ellos) ---------- */
    alCambiarFiltros(cb) {
        Object.values(this.filtros).forEach((el) => {
            if (!el) return;
            el.addEventListener('input', cb);
            el.addEventListener('change', cb);
        });
    }
    alClicNuevo(cb) { $('btn-nuevo-personal')?.addEventListener('click', cb); }
    alGuardar(cb) { this.btnGuardar?.addEventListener('click', cb); }
    alCerrarModal(cb) {
        ['btn-cerrar-modal-personal', 'btn-cancelar-modal-personal'].forEach((id) => $(id)?.addEventListener('click', cb));
        this.modal?.addEventListener('click', (e) => { if (e.target === this.modal) cb(); });
    }
    alClicTabla(cb) {
        [this.tbody, $('proyeccion-tbody')].forEach((tbody) => tbody?.addEventListener('click', (e) => {
            const btn = e.target.closest('button[data-action]');
            if (btn) cb(btn.dataset.action, Number(btn.dataset.id));
        }));
    }
    alVolver(cb) { $('btn-volver-personal')?.addEventListener('click', cb); }
    alEditarExpediente(cb) { $('btn-editar-personal')?.addEventListener('click', cb); }
    alCambiarActivoExpediente(cb) {
        $('exp-select-activo')?.addEventListener('change', (e) => cb(e.target.value));
    }
    alCambiarPestanaPersonal(cb) {
        this.tabsPersonal.forEach((tab) => tab.addEventListener('click', () => cb(tab.dataset.personalTab)));
    }

    /* ---------- Pestañas "Personal" / "Proyección" ---------- */
    activarPestanaPersonal(nombre) {
        this.tabsPersonal.forEach((tab) => {
            const activa = tab.dataset.personalTab === nombre;
            tab.classList.toggle('active', activa);
            tab.style.color = activa ? 'var(--primary-red)' : 'var(--text-light)';
            tab.style.borderBottomColor = activa ? 'var(--primary-red)' : 'transparent';
        });
        $('personal-panel-lista').style.display = nombre === 'lista' ? 'block' : 'none';
        $('personal-panel-proyeccion').style.display = nombre === 'proyeccion' ? 'block' : 'none';
    }

    /* ---------- Filtros ---------- */
    obtenerFiltros() {
        const f = this.filtros;
        return {
            texto: f.texto?.value || '',
            tipo: f.tipo?.value || 'todos',
            activo: f.activo?.value || 'activos',
        };
    }

    /* ---------- Tabla, contadores y paginación ---------- */
    renderContadores(c) {
        $('count-personal-total').textContent = c.total;
        $('count-personal-trainee').textContent = c.Trainee;
        $('count-personal-jcf').textContent = c.JCF;
        $('count-personal-interno').textContent = c.Interno;
        $('count-personal-externo').textContent = c.Externo;
    }

    renderTabla(registros) {
        if (!this.tbody) return;
        if (registros.length === 0) {
            this.tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:40px;color:#9CA3AF;">No se encontró personal con esos filtros.</td></tr>';
            return;
        }
        this.tbody.innerHTML = registros.map((p) => {
            const escuelaPuesto = p.tipo === 'Trainee'
                ? [p.carrera, p.universidad].filter(Boolean).join(' · ')
                : (p.profesion || '');
            return `
            <tr class="ticket-row${p.activo === 0 ? ' fila-inactiva' : ''}">
                <td><strong>${esc(nombreCompleto(p))}</strong><div style="font-size:0.75rem;color:var(--text-light);">${idVisible(p.id)}</div></td>
                <td>${badgeTipo(p.tipo)}</td>
                <td>${esc(escuelaPuesto) || '<span style="color:#9CA3AF;">-</span>'}</td>
                <td>${formatearFecha(p.fecha_registro)}</td>
                <td>
                    ${p.activo === 0 ? '<span class="badge-inactivo" style="margin-left:0;">Inactivo</span>' : '<span class="badge-status resuelto">Activo</span>'}
                    ${p.estatus ? `<div style="margin-top:4px;"><span class="${claseSeleccion(p.estatus)}" style="font-size:0.7rem;">${esc(p.estatus)}</span></div>` : ''}
                </td>
                <td>
                    <button class="btn-action" data-action="ver" data-id="${p.id}" title="Consultar expediente"
                        style="padding: 8px 14px; background: var(--primary-red); color: white; border-radius: 6px; font-weight: 600; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 6px;">
                        ${ICONO_OJO} Consultar
                    </button>
                </td>
            </tr>`;
        }).join('');
    }

    mostrarError(mensaje) {
        if (this.tbody) {
            this.tbody.innerHTML = `<tr><td colspan="6" style="text-align:center;padding:40px;color:#C8102E;">No se pudo cargar el personal: ${esc(mensaje)}</td></tr>`;
        }
    }

    renderPaginacion({ pagina, totalPaginas, desde, hasta, total }, alCambiarPagina) {
        if (this.info) this.info.textContent = `Mostrando ${desde}–${hasta} de ${total} registros`;
        if (!this.paginacion) return;

        this.paginacion.innerHTML = '';
        const boton = (texto, clase, deshabilitado, destino) => {
            const b = document.createElement('button');
            b.className = clase;
            b.textContent = texto;
            b.disabled = deshabilitado;
            if (/^\d+$/.test(texto)) { b.style.width = '36px'; b.style.padding = '6px 0'; }
            b.addEventListener('click', () => alCambiarPagina(destino));
            this.paginacion.appendChild(b);
        };

        boton('‹', 'btn-secondary', pagina === 1, pagina - 1);
        for (let i = 1; i <= totalPaginas; i++) {
            boton(String(i), i === pagina ? 'btn-primary' : 'btn-secondary', false, i);
        }
        boton('›', 'btn-secondary', pagina === totalPaginas, pagina + 1);
    }

    /* ---------- Modal (alta / edición) ---------- */
    mostrarCamposDeTipo(tipo) {
        $('personal-campos').style.display = tipo ? 'block' : 'none';
        $('personal-campos-trainee').style.display = tipo === 'Trainee' ? 'block' : 'none';
        $('personal-campos-jcf').style.display = tipo === 'JCF' ? 'block' : 'none';
        // Experiencia y puesto: JCF, Interno y Externo
        $('personal-campos-puesto').style.display = tipo && tipo !== 'Trainee' ? 'block' : 'none';
        $('personal-titulo-puesto').textContent = tipo === 'JCF' ? 'Datos del programa' : 'Datos laborales';
        $('personal-profesion-label').textContent = tipo === 'JCF' ? 'Profesión o puesto de interés *' : 'Puesto o profesión *';
        $('personal-grupo-estado').style.display = tipo === 'Trainee' || tipo === 'JCF' ? 'block' : 'none';
        $('personal-telefono-label').textContent = tipo === 'Trainee' ? 'Teléfono *' : 'Teléfono';
    }

    ponerLiberacion() {
        const fin = liberacionJcf(this.campos.jcf_fecha_inicio.value);
        this.campos.liberacion.value = fin ? formatearFecha(fin) : '';
    }

    abrirModal(persona = null) {
        if (!this.modal) return;
        const c = this.campos;

        Object.values(c).forEach((el) => { if (el) el.value = ''; });
        c.estatus.value = 'Pendiente';
        c.activo.value = '1';
        c.fecha_registro.value = new Date().toLocaleDateString('en-CA');

        if (persona) {
            Object.keys(c).forEach((k) => { if (c[k] && persona[k] !== undefined) c[k].value = persona[k] ?? ''; });
            c.trainee_fecha_inicio.value = persona.tipo === 'Trainee' ? (persona.fecha_inicio || '') : '';
            c.jcf_fecha_inicio.value = persona.tipo === 'JCF' ? (persona.fecha_inicio || '') : '';
            c.estatus.value = persona.estatus || 'Pendiente';
            c.activo.value = persona.activo === 0 ? '0' : '1';
            c.fecha_registro.value = String(persona.fecha_registro || '').slice(0, 10);
        }
        this.ponerLiberacion();
        // El tipo se elige solo en el alta
        c.tipo.disabled = !!persona;
        $('personal-tipo-nota').style.display = persona ? 'block' : 'none';
        this.mostrarCamposDeTipo(c.tipo.value);
        $('personal-modal-titulo').textContent = persona ? `Editar ${persona.tipo}` : 'Nuevo registro';

        this.modal.classList.add('active');
        Object.assign(this.modal.style, { display: 'flex', opacity: '1', visibility: 'visible', zIndex: '9999' });
    }

    cerrarModal() {
        if (!this.modal) return;
        this.modal.classList.remove('active');
        Object.assign(this.modal.style, { display: '', opacity: '', visibility: '', zIndex: '' });
    }

    leerFormulario() {
        const c = this.campos;
        const val = (el) => (el?.value || '').trim();
        const tipo = val(c.tipo);
        return {
            tipo,
            nombre: val(c.nombre),
            apellido_paterno: val(c.apellido_paterno),
            apellido_materno: val(c.apellido_materno),
            telefono: val(c.telefono),
            correo: val(c.correo),
            fecha_nacimiento: val(c.fecha_nacimiento),
            direccion: val(c.direccion),
            universidad: val(c.universidad),
            carrera: val(c.carrera),
            turno: val(c.turno),
            horas_requeridas: val(c.horas_requeridas),
            experiencia: val(c.experiencia),
            profesion: val(c.profesion),
            fecha_inicio: tipo === 'Trainee' ? val(c.trainee_fecha_inicio) : (tipo === 'JCF' ? val(c.jcf_fecha_inicio) : ''),
            activo: val(c.activo),
            estatus: val(c.estatus),
            observaciones: val(c.observaciones),
        };
    }

    bloquearGuardar(bloqueado) {
        if (!this.btnGuardar) return;
        this.btnGuardar.disabled = bloqueado;
        this.btnGuardar.textContent = bloqueado ? 'Guardando…' : 'Guardar';
    }

    /* ---------- Expediente ---------- */
    renderExpediente(p) {
        const nombre = nombreCompleto(p);
        const poner = (id, texto) => { $(id).textContent = texto; };

        poner('exp-id', idVisible(p.id));
        poner('exp-nombre', nombre);
        marcarInactivo($('exp-nombre'), p.activo === 0);
        poner('exp-nombre-completo', nombre);
        poner('exp-telefono', p.telefono || '-');
        poner('exp-correo', p.correo || '-');
        poner('exp-fecha-nacimiento', formatearFecha(p.fecha_nacimiento));
        poner('exp-direccion', p.direccion || '-');
        poner('exp-fecha-registro', formatearFecha(p.fecha_registro));
        poner('exp-observaciones', p.observaciones || 'Sin observaciones.');

        const tipo = $('exp-tipo');
        tipo.textContent = p.tipo;
        tipo.className = `badge-type ${String(p.tipo).toLowerCase()}`;

        const estado = $('exp-estado');
        estado.style.display = p.estatus ? '' : 'none';
        estado.textContent = p.estatus || '';
        estado.className = claseSeleccion(p.estatus);

        const select = $('exp-select-activo');
        if (select) {
            select.value = p.activo === 0 ? '0' : '1';
            select.classList.toggle('select-inactivo', p.activo === 0);   // en rojo si está inactivo
        }

        this.renderDatosDeTipo(p);

        // Solo se ven las pestañas de su tipo
        const permitidas = PESTANAS[p.tipo] || ['general'];
        this.tabs.forEach((tab) => { tab.style.display = permitidas.includes(tab.dataset.expTab) ? '' : 'none'; });
    }

    /** Tarjeta de la derecha: datos de estadía (Trainee), del programa (JCF) o laborales (Interno y Externo). */
    renderDatosDeTipo(p) {
        const tarjeta = $('exp-card-tipo');
        const grid = tarjeta.parentElement;
        const fila = (etiqueta, valor) => `<p style="margin-bottom: 10px; font-size: 0.9rem;"><span style="color: var(--text-light);">${etiqueta}:</span> <strong>${valor}</strong></p>`;
        let titulo = '';
        let html = '';

        // 'termino' viene del servidor (php/rh/personal.php?id=): fecha de término, días restantes y semáforo.
        // Mientras llega, se muestra 'Calculando…'.
        const t = p.termino;
        const pendiente = '<span style="color:#9CA3AF;">Calculando…</span>';
        const sinDato = (nota) => `<span style="color:#B45309;">${esc(nota)}</span>`;

        if (p.tipo === 'Trainee') {
            titulo = 'Datos de estadía';
            const requeridas = p.horas_requeridas;
            let avance = pendiente;
            if (t && requeridas) {
                avance = `${t.horas_cumplidas} de ${requeridas} h (${t.avance}%)<div class="barra-avance"><span style="width:${t.avance}%"></span></div>`;
            } else if (t) {
                avance = `${t.horas_cumplidas} h registradas`;
            }
            let termino = pendiente;
            if (t) termino = t.fecha_termino ? formatearFecha(t.fecha_termino) + (t.terminado ? ' (ya cumplió sus horas)' : '') : sinDato(t.nota);
            html = fila('Universidad', esc(p.universidad || '-'))
                + fila('Carrera', esc(p.carrera || '-'))
                + fila('Turno', esc(p.turno || '-'))
                + fila('Fecha de inicio', formatearFecha(p.fecha_inicio))
                + fila('Horas requeridas', requeridas ? `${requeridas} h` : sinDato('Sin capturar'))
                + fila('Avance', avance)
                + (t?.horas_restantes != null ? fila('Horas restantes', `${t.horas_restantes} h${t.dias_habiles ? ` · ${textoDiasHabiles(t)}` : ''}`) : '')
                + fila('Fecha de término proyectada', termino)
                + fila('Días restantes', t ? (textoDiasRestantes(t) || '-') : pendiente);
        } else if (p.tipo === 'JCF') {
            titulo = 'Datos del programa';
            html = fila('Profesión / Puesto', esc(p.profesion || '-'))
                + fila('Experiencia', esc(p.experiencia || '-'))
                + fila('Fecha de inicio', p.fecha_inicio ? formatearFecha(p.fecha_inicio) : sinDato('Sin capturar'))
                + fila('Liberación (1 año)', formatearFecha(p.fecha_fin))
                + fila('Días restantes', t ? (textoDiasRestantes(t) || sinDato(t.nota || '-')) : pendiente);
        } else if (p.tipo === 'Interno' || p.tipo === 'Externo') {
            titulo = 'Datos laborales';
            html = fila('Puesto / Profesión', p.profesion ? esc(p.profesion) : sinDato('Sin capturar'))
                + fila('Experiencia', esc(p.experiencia || '-'));
        }

        tarjeta.style.display = html ? '' : 'none';
        grid.style.gridTemplateColumns = html ? '1fr 1fr' : '1fr';
        $('exp-card-tipo-titulo').textContent = titulo;
        $('exp-card-tipo-datos').innerHTML = html;
    }

    activarPestana(nombre) {
        this.tabs.forEach((tab) => {
            const activa = tab.dataset.expTab === nombre;
            tab.classList.toggle('active', activa);
            tab.style.color = activa ? 'var(--primary-red)' : 'var(--text-light)';
            tab.style.borderBottomColor = activa ? 'var(--primary-red)' : 'transparent';
        });
        ['general', 'entrevistas', 'horas', 'asistencia', 'documentos'].forEach((n) => {
            const panel = $('exp-panel-' + n);
            if (!panel) return;
            const activo = n === nombre;
            panel.classList.toggle('active', activo);
            panel.style.display = activo ? 'block' : 'none';
        });
    }
}
