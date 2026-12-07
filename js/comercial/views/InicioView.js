import { $, esc, formatearFecha, formatearFechaHora, claseEstatus, claseStatus, abrirOverlay, cerrarOverlay } from './util.js';

const ICONO_NOTIF = {
    vencida: ['ticket', 'VENC'], cancelada: ['ticket', 'CANC'],
    pronto: ['system', 'YA'], hoy: ['system', 'HOY'], reprogramada: ['system', 'REPR'],
    manana: ['doc', 'MAÑ'], asignada: ['doc', 'NUEVA'],
};

const recortar = (texto, max = 90) => (texto.length > max ? texto.slice(0, max - 1).trimEnd() + '…' : texto);
const badgeCartera = (tipo) => `<span class="badge-cartera badge-cartera--${tipo === 'Cliente' ? 'cliente' : 'alianza'}">${tipo}</span>`;

export class InicioView {
    constructor() {
        this.modalPendientes = $('pendientes-modal');
        this.dropdown = $('notif-dropdown');
    }

    /* ---------- Eventos ---------- */
    alClicTarjeta(cb) {
        document.querySelectorAll('.inicio-card').forEach((card) => {
            card.addEventListener('click', () => cb(card.dataset.destino || '', card.dataset.accion || ''));
        });
    }
    alClicProxima(cb) {
        $('inicio-proximas')?.addEventListener('click', (e) => {
            const b = e.target.closest('[data-reunion]');
            if (b) cb(Number(b.dataset.reunion));
        });
    }
    alClicEmpresa(cb) {
        ['inicio-seguimientos', 'pendientes-tbody'].forEach((id) => {
            $(id)?.addEventListener('click', (e) => {
                const b = e.target.closest('[data-empresa]');
                if (b) cb(b.dataset.tipo, Number(b.dataset.empresa));
            });
        });
    }
    alClicVerCalendario(cb) { $('btn-inicio-calendario')?.addEventListener('click', cb); }
    alCerrarPendientes(cb) {
        ['btn-cerrar-pendientes', 'btn-pendientes-cerrar'].forEach((id) => $(id)?.addEventListener('click', cb));
        this.modalPendientes?.addEventListener('click', (e) => { if (e.target === this.modalPendientes) cb(); });
    }

    /* Campana: abre/cierra el panel; clic fuera lo cierra */
    alAlternarNotificaciones(cb) {
        // En la intranet la campana (#bell-icon) es la general: los avisos de Comercial se ven en una tarjeta del Inicio
        $('com-bell-icon')?.addEventListener('click', (e) => { e.stopPropagation(); cb(); });
        document.addEventListener('click', (e) => {
            if (this.dropdown?.classList.contains('active') && !e.target.closest('#notif-dropdown')) this.cerrarNotificaciones();
        });
    }
    alClicNotificacion(cb) {
        $('notif-lista')?.addEventListener('click', (e) => {
            const item = e.target.closest('[data-clave]');
            if (item) cb(item.dataset.clave, Number(item.dataset.reunion));
        });
    }
    alMarcarLeidas(cb) { $('btn-notif-leidas')?.addEventListener('click', cb); }

    /* ---------- Tarjetas ---------- */
    renderSaludo(nombre) {
        const primero = (nombre || '').split(' ')[0];
        $('inicio-saludo').textContent = primero ? `Hola, ${primero}. Este es el resumen de la actividad comercial.` : 'Resumen de la actividad comercial.';
    }

    renderResumen(r) {
        $('inicio-total-clientes').textContent = r.clientes;
        $('inicio-total-alianzas').textContent = r.alianzas;
        $('inicio-total-pendientes').textContent = r.pendientes;
        $('inicio-total-reuniones').textContent = r.reuniones;
        $('inicio-total-documentos').textContent = r.documentos;
        $('inicio-sub-pendientes').textContent = `sin contacto en ${r.dias_sin_seguimiento}+ días`;
        $('inicio-sub-reuniones').textContent = `en los próximos ${r.dias_proximas} días`;
    }

    /* ---------- Próximas reuniones ---------- */
    renderProximas(lista) {
        const cont = $('inicio-proximas');
        if (lista.length === 0) {
            cont.innerHTML = '<p class="inicio-vacio">No hay reuniones próximas programadas.</p>';
            return;
        }
        cont.innerHTML = `<div class="tabla-scroll"><table class="tickets-table" style="min-width: 720px;">
            <thead><tr><th>Empresa</th><th>Cartera</th><th>Fecha</th><th>Hora</th><th>Responsable</th><th>Meet</th><th>Estado</th><th></th></tr></thead>
            <tbody>${lista.map((r) => `
                <tr class="ticket-row">
                    <td><strong>${esc(r.empresa)}</strong><div class="inicio-sub">${esc(r.titulo)}</div></td>
                    <td>${badgeCartera(r.tipo_cartera)}</td>
                    <td>${formatearFecha(r.fecha)}</td>
                    <td>${r.hora_inicio}${r.hora_fin ? ' – ' + r.hora_fin : ''}</td>
                    <td>${esc(r.responsable)}</td>
                    <td>${r.liga_meet ? `<a href="${esc(r.liga_meet)}" target="_blank" rel="noopener noreferrer" style="color:var(--primary-red);font-weight:600;">Unirse</a>` : '-'}</td>
                    <td><span class="${claseEstatus(r.estatus)}">${r.estatus}</span></td>
                    <td><button class="btn-secondary" style="padding:6px 12px;font-size:0.8rem;" data-reunion="${r.id}">Detalles</button></td>
                </tr>`).join('')}</tbody></table></div>`;
    }

    /* ---------- Seguimientos recientes ---------- */
    renderSeguimientos(lista) {
        const cont = $('inicio-seguimientos');
        if (lista.length === 0) {
            cont.innerHTML = '<p class="inicio-vacio">Aún no hay seguimientos registrados.</p>';
            return;
        }
        cont.innerHTML = `<div class="tabla-scroll"><table class="tickets-table" style="min-width: 640px;">
            <thead><tr><th>Empresa</th><th>Cartera</th><th>Último seguimiento</th><th>Fecha</th></tr></thead>
            <tbody>${lista.map((s) => `
                <tr class="ticket-row inicio-fila" data-empresa="${s.id}" data-tipo="${s.tipo_cartera}" title="Abrir expediente">
                    <td><strong>${esc(s.empresa)}</strong></td>
                    <td>${badgeCartera(s.tipo_cartera)}</td>
                    <td style="white-space:normal;">${esc(recortar(s.comentario))}</td>
                    <td>${formatearFechaHora(s.fecha_comentario)}</td>
                </tr>`).join('')}</tbody></table></div>`;
    }

    /* ---------- Empresas con seguimiento pendiente (modal) ---------- */
    renderPendientes(lista, dias) {
        $('pendientes-descripcion').textContent =
            `Empresas con estado comercial abierto que llevan ${dias} días o más sin un seguimiento nuevo.`;
        const tbody = $('pendientes-tbody');
        if (lista.length === 0) {
            tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:30px;color:#9CA3AF;">No hay seguimientos pendientes. ¡Todo al día!</td></tr>';
            return;
        }
        tbody.innerHTML = lista.map((p) => `
            <tr class="ticket-row">
                <td><strong>${esc(p.empresa)}</strong></td>
                <td>${badgeCartera(p.tipo_cartera)}</td>
                <td>${p.status ? `<span class="${claseStatus(p.status)}">${esc(p.status)}</span>` : '-'}</td>
                <td>${formatearFecha(p.ultimo)}</td>
                <td><strong>${p.dias}</strong> días</td>
                <td><button class="btn-secondary" style="padding:6px 12px;font-size:0.8rem;" data-empresa="${p.id}" data-tipo="${p.tipo_cartera}">Abrir expediente</button></td>
            </tr>`).join('');
    }
    abrirPendientes() { abrirOverlay(this.modalPendientes); }
    cerrarPendientes() { cerrarOverlay(this.modalPendientes); }

    mostrarError(mensaje) {
        ['inicio-proximas', 'inicio-seguimientos'].forEach((id) => {
            $(id).innerHTML = `<p class="inicio-vacio" style="color:#C8102E;">No se pudo cargar el Inicio: ${esc(mensaje)}</p>`;
        });
    }

    /* ---------- Notificaciones (campana) ---------- */
    renderNotificaciones(lista, leidas) {
        const sinLeer = lista.filter((n) => !leidas.has(n.clave)).length;
        const punto = $('notif-dot');
        if (punto) punto.style.display = sinLeer > 0 ? 'block' : 'none';
        $('notif-titulo').textContent = sinLeer > 0 ? `Avisos de reuniones (${sinLeer} sin leer)` : 'Avisos de reuniones';
        $('btn-notif-leidas').style.display = sinLeer > 0 ? '' : 'none';

        const cont = $('notif-lista');
        if (lista.length === 0) {
            cont.innerHTML = '<p class="inicio-vacio" style="padding:25px;">No tienes notificaciones.</p>';
            return;
        }
        cont.innerHTML = lista.map((n) => {
            const [clase, texto] = ICONO_NOTIF[n.tipo] || ['system', '•'];
            const leida = leidas.has(n.clave);
            return `<div class="notif-item${leida ? ' notif-leida' : ''}" data-clave="${esc(n.clave)}" data-reunion="${n.id_reunion}">
                        <div class="notif-icon ${clase}">${texto}</div>
                        <div class="notif-text"><strong>${esc(n.titulo)}</strong><span>${esc(n.detalle)}</span></div>
                    </div>`;
        }).join('');
    }
    alternarNotificaciones() { this.dropdown?.classList.toggle('active'); }
    cerrarNotificaciones() { this.dropdown?.classList.remove('active'); }
}
