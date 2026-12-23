import { pedir, esc, fechaSQL, tamanoLegible } from '../servidor.js';
import { UbicarFirmas, CAMPOS_FIRMA } from '../contratos/UbicarFirmas.js';

/*
 * Contratos. Los datos y los permisos los da php/contratos/:
 *   nivel 'admin'   → módulo Contratos, con sus submenús:
 *                       Panel de contratos (view-contratos-panel) · Todos los contratos (view-contratos)
 *                       Clientes (view-contratos-clientes y su detalle view-contratos-cliente) · Nuevo contrato (view-contratos-nuevo)
 *                     y el detalle del contrato (view-detalle-contrato): enviar, reenviar correo y cancelar.
 *   nivel 'cliente' → "Mis contratos" (view-contratos) y el detalle, donde firma.
 * Firman las dos partes: primero el cliente y después Innology Services (solo un administrador; el servidor dice
 * en "puedeFirmar" si al usuario le toca firmar el contrato abierto).
 * Los clientes se crean, editan y activan con php/usuarios/guardar.php y estado.php (misma tabla que Gestión de Usuarios).
 */

const ORDEN_ESTADOS = ['Borrador', 'Enviado', 'Visto', 'Firmado por el cliente', 'Firmado', 'Cancelado'];
const VOLVER_A = {
    'view-contratos': 'Volver a Todos los contratos',
    'view-contratos-panel': 'Volver al Panel de contratos',
    'view-contratos-cliente': 'Volver al cliente',
};

const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
const MAX_PDF = 10 * 1024 * 1024;   // lo mismo valida php/contratos/guardar.php
const ACEPTA_ANEXO = '.pdf,.doc,.docx,.xlsx,.png,.jpg,.jpeg';   // lo mismo valida php/contratos/adjuntar.php

/** "2026-08-09" → "09 ago 2026" */
function fecha(sql) {
    const [a, m, d] = String(sql || '').slice(0, 10).split('-');
    return a && m && d ? `${d} ${MESES[Number(m) - 1]} ${a}` : '—';
}

/** "2026-08-09 14:21:00" → "09 ago 2026, 14:21" */
function fechaHora(sql) {
    if (!sql) return '—';
    const f = fechaSQL(sql);
    return isNaN(f) ? String(sql) : `${fecha(sql)}, ${String(f.getHours()).padStart(2, '0')}:${String(f.getMinutes()).padStart(2, '0')}`;
}

function insignia(ct) {
    return `<span class="badge-status" style="background: ${esc(ct.color)}22; color: ${esc(ct.color)}; border: 1px solid ${esc(ct.color)}55;">${esc(ct.estado)}</span>`;
}

export class ContratosController {
    constructor({ nivel, nombre = '' }) {
        this.nivel = nivel;                 // 'admin' | 'cliente'
        this.esAdmin = nivel === 'admin';
        this.nombre = nombre;
        this.contratos = [];
        this.clientes = [];
        this.actual = null;                 // contrato abierto en el detalle
        this.puedeFirmar = false;           // si al usuario le toca firmar el contrato abierto
        this.ubicacion = null;              // dónde van las firmas dentro del PDF (solo el módulo Contratos)
        this.documentos = [];
        this.clienteActual = null;          // id del cliente abierto en Clientes → detalle
        this.origen = 'view-contratos';     // a dónde regresa "Volver" desde el detalle del contrato
        this.origenNuevo = 'view-contratos';
        this.peticion = 0;

        this.prepararPantalla();
        this.conectarNavegacion();
        this.conectarLista();
        this.conectarDetalle();
        this.conectarNuevo();
        this.conectarFirma();
        this.conectarCancelar();
        this.conectarClientes();
        this.conectarDocumentos();
        this.conectarDrive();
        this.conectarUbicacion();
    }

    /** main.js lo llama al entrar a cualquier pantalla de Contratos (también la que abrió el enlace #contratos-…). */
    async alEntrar(vista) {
        const nuevo = vista === 'view-contratos-nuevo';
        if (nuevo) this.prepararNuevo();   // el formulario se ve al instante; la lista de clientes se completa al llegar
        await this.cargar();
        if (nuevo) this.llenarClientesNuevo();
        if (vista === 'view-contratos-panel') this.cargarDrive();
    }

    vistaActiva() {
        return document.querySelector('.view-section.active')?.id || '';
    }

    /** Enlaces y tarjetas con data-ir="vista" (y data-filtro="estado" para abrir la lista ya filtrada). */
    conectarNavegacion() {
        document.addEventListener('click', (e) => {
            const enlace = e.target.closest('[data-ir]');
            if (!enlace || !enlace.closest('#view-contratos-panel, #view-contratos-nuevo, #view-contratos-cliente, #view-contratos-clientes')) return;
            e.preventDefault();
            const filtro = enlace.dataset.filtro;
            if (enlace.dataset.ir === 'view-contratos') {
                const texto = document.getElementById('filtro-contratos-texto');
                const estado = document.getElementById('filtro-contratos-estado');
                if (texto) texto.value = '';
                if (estado) estado.value = filtro || '';
            }
            window.switchView(enlace.dataset.ir);
        });
    }

    /* ------------------------------------------------------------ lista */

    prepararPantalla() {
        if (!this.esAdmin) {
            document.querySelectorAll('#view-contratos [data-solo-admin], #view-detalle-contrato [data-solo-admin]').forEach(el => el.remove());
            const set = (id, texto) => { const el = document.getElementById(id); if (el) el.textContent = texto; };
            set('contratos-titulo', 'Mis contratos');
            set('contratos-subtitulo', 'Contratos que Innology Services te compartió para revisar y firmar.');
            set('btn-volver-contratos-texto', 'Volver a Mis contratos');
        } else {
            const boton = document.getElementById('btn-nuevo-contrato');
            if (boton) boton.style.display = 'flex';
            const titulo = document.getElementById('contratos-titulo');
            if (titulo) titulo.textContent = 'Todos los contratos';
        }
    }

    conectarLista() {
        let espera = null;
        const alCambiar = () => { clearTimeout(espera); espera = setTimeout(() => this.pintarLista(), 150); };
        ['filtro-contratos-texto', 'filtro-contratos-estado'].forEach(id => {
            const campo = document.getElementById(id);
            campo?.addEventListener('input', alCambiar);
            campo?.addEventListener('change', alCambiar);
        });
        // Contratos clicables en la lista, el panel y el detalle del cliente
        ['contratos-tbody', 'panel-ct-recientes', 'panel-ct-pendientes-lista', 'cc-contratos'].forEach(id => {
            document.getElementById(id)?.addEventListener('click', (e) => {
                const fila = e.target.closest('[data-id]');
                if (fila) this.abrir(Number(fila.dataset.id));
            });
        });
        document.getElementById('panel-ct-clientes-lista')?.addEventListener('click', (e) => {
            const fila = e.target.closest('[data-cliente]');
            if (fila) this.abrirCliente(Number(fila.dataset.cliente));
        });
    }

    async cargar() {
        const numero = ++this.peticion;
        let datos;
        try {
            datos = await pedir('php/contratos/listar.php');
        } catch (error) {
            if (numero !== this.peticion) return;
            const tbody = document.getElementById('contratos-tbody');
            if (tbody) tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; padding: 30px; color: #DC2626;">${esc(error.message)}</td></tr>`;
            return;
        }
        if (numero !== this.peticion) return;
        this.contratos = datos.contratos || [];
        this.clientes = datos.clientes || [];

        const r = datos.resumen;
        const set = (id, valor) => { const el = document.getElementById(id); if (el) el.textContent = valor; };
        set('contratos-total', r.total);
        set('contratos-pendientes', r.pendientes);
        set('contratos-firmados', r.firmados);
        set('contratos-vencidos', r.vencidos);

        // Al cliente se le marca en el menú cuántos tiene por firmar
        const badge = document.getElementById('badge-contratos');
        if (badge) {
            badge.textContent = r.pendientes;
            badge.style.display = !this.esAdmin && r.pendientes > 0 ? 'inline-block' : 'none';
        }
        this.pintarLista();
        if (this.esAdmin) {
            this.pintarPanel();
            this.pintarClientes();
            if (this.clienteActual) this.pintarCliente();
        }
    }

    /** Fila de tabla de un contrato (Panel y detalle del cliente). Al hacer clic se abre el contrato. */
    filaContrato(ct, conCliente) {
        return `
            <tr class="ticket-row" data-id="${Number(ct.id)}" style="cursor: pointer;">
                <td class="ticket-id">${esc(ct.folio)}</td>
                <td>${esc(conCliente ? ct.empresa : ct.titulo)}</td>
                <td>${esc(fecha(ct.fechaCreacion))}</td>
                <td>${insignia(ct)}</td>
            </tr>`;
    }

    /* ------------------------------------------------------------ panel */

    pintarPanel() {
        const set = (id, valor) => { const el = document.getElementById(id); if (el) el.textContent = valor; };
        const saludo = document.getElementById('panel-contratos-saludo');
        if (saludo && this.nombre) saludo.textContent = `Hola, ${this.nombre}. Este es el resumen de los contratos de los clientes.`;
        const lista = this.contratos;
        set('panel-ct-clientes', this.clientes.length);
        set('panel-ct-total', lista.length);
        set('panel-ct-pendientes', lista.filter(c => c.pendiente).length);
        set('panel-ct-firmados', lista.filter(c => c.estado === 'Firmado').length);

        // Seguimiento por estado: barras de un solo tono con su número y porcentaje (el texto es la lectura;
        // el color del estado va solo en la insignia de cada contrato). Clic → la lista filtrada por ese estado.
        const caja = document.getElementById('panel-ct-estados');
        if (caja) {
            const total = lista.length;
            caja.innerHTML = total === 0
                ? '<p style="color: #9CA3AF; margin: 0;">Todavía no hay contratos.</p>'
                : ORDEN_ESTADOS.map(estado => {
                    const n = lista.filter(c => c.estado === estado).length;
                    const pct = Math.round(n * 100 / total);
                    return `
                    <a href="#" data-ir="view-contratos" data-filtro="${esc(estado)}" title="${esc(estado)}: ${n} de ${total} contratos (${pct}%)"
                       style="display: flex; align-items: center; gap: 12px; padding: 7px 4px; text-decoration: none; color: inherit; border-radius: 6px;">
                        <span style="font-size: 0.9rem; color: #374151; width: 150px; flex-shrink: 0;">${esc(estado)}</span>
                        <span style="flex: 1; min-width: 40px; background: #F3F4F6; border-radius: 4px; height: 14px; overflow: hidden;">
                            <span style="display: block; height: 100%; width: ${n > 0 ? Math.max(pct, 1) : 0}%; background: #4B5563; border-radius: 0 4px 4px 0;"></span>
                        </span>
                        <span style="font-size: 0.9rem; text-align: right; color: #111827; width: 72px; flex-shrink: 0;"><strong>${n}</strong> <span style="color: #6B7280;">· ${pct}%</span></span>
                    </a>`;
                }).join('');
        }

        const recientes = document.getElementById('panel-ct-recientes');
        if (recientes) {
            const ultimos = [...lista].sort((a, b) => Number(b.id) - Number(a.id)).slice(0, 5);
            recientes.innerHTML = ultimos.length === 0
                ? '<tr><td colspan="4" style="text-align:center; padding: 20px; color: #9CA3AF;">Sin contratos.</td></tr>'
                : ultimos.map(ct => this.filaContrato(ct, true)).join('');
        }

        // Esperando firma: primero los que ya firmó el cliente (falta Innology) y luego los que vencen antes
        const pendientes = document.getElementById('panel-ct-pendientes-lista');
        if (pendientes) {
            const espera = lista.filter(c => c.pendiente || c.faltaInnology)
                .sort((a, b) => (b.faltaInnology - a.faltaInnology) || String(a.fechaLimite).localeCompare(String(b.fechaLimite))).slice(0, 10);
            pendientes.innerHTML = espera.length === 0
                ? '<li style="color: #9CA3AF;">Ningún contrato espera firma.</li>'
                : espera.map(ct => `
                    <li data-id="${Number(ct.id)}" style="padding: 9px 0; border-bottom: 1px solid #F3F4F6; cursor: pointer;">
                        <strong style="color: #111827;">${esc(ct.folio)}</strong> · ${esc(ct.empresa)}
                        <div style="font-size: 0.8rem; color: ${ct.faltaInnology ? '#6D28D9' : ct.vencido ? '#B91C1C' : '#6B7280'};">
                            ${ct.faltaInnology ? 'Ya firmó el cliente · falta la firma de Innology'
                                : `${ct.vencido ? 'Venció el' : 'Fecha límite:'} ${esc(fecha(ct.fechaLimite))} · ${esc(ct.estado)}`}
                        </div>
                    </li>`).join('');
        }

        const clientes = document.getElementById('panel-ct-clientes-lista');
        if (clientes) {
            clientes.innerHTML = this.clientes.length === 0
                ? '<li style="color: #9CA3AF;">Todavía no hay clientes.</li>'
                : this.clientes.slice(0, 5).map(c => `
                    <li data-cliente="${Number(c.id)}" style="padding: 9px 0; border-bottom: 1px solid #F3F4F6; cursor: pointer;">
                        <strong style="color: #111827;">${esc(c.empresa)}</strong>
                        <div style="font-size: 0.8rem; color: #6B7280;">${esc(c.contacto)} · ${esc(fecha(c.fechaRegistro))}</div>
                    </li>`).join('');
        }
    }

    pintarLista() {
        const tbody = document.getElementById('contratos-tbody');
        if (!tbody) return;
        const sinAcentos = (t) => String(t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
        const texto = sinAcentos(document.getElementById('filtro-contratos-texto')?.value.trim());
        const estado = document.getElementById('filtro-contratos-estado')?.value || '';
        const columnas = this.esAdmin ? 6 : 5;

        const lista = this.contratos.filter(ct => {
            if (estado === 'pendientes' && !ct.pendiente) return false;
            if (estado === 'vencidos' && !ct.vencido) return false;
            if (estado && !['pendientes', 'vencidos'].includes(estado) && ct.estado !== estado) return false;
            return !texto || sinAcentos(`${ct.folio} ${ct.titulo} ${ct.empresa} ${ct.contacto}`).includes(texto);
        });

        if (lista.length === 0) {
            const vacio = this.contratos.length === 0
                ? (this.esAdmin ? 'Todavía no hay contratos. Crea el primero con «Nuevo contrato».' : 'Todavía no tienes contratos.')
                : 'No hay contratos con estos filtros.';
            tbody.innerHTML = `<tr><td colspan="${columnas}" style="text-align:center; padding: 30px; color: #9CA3AF;">${vacio}</td></tr>`;
            return;
        }

        tbody.innerHTML = lista.map(ct => `
            <tr class="ticket-row" data-id="${Number(ct.id)}" style="cursor: pointer;">
                <td class="ticket-id">${esc(ct.folio)}</td>
                <td>${esc(ct.titulo)}</td>
                ${this.esAdmin ? `<td>${esc(ct.empresa)}<br><span style="font-size: 0.78rem; color: #6B7280;">${esc(ct.contacto)}</span></td>` : ''}
                <td>${insignia(ct)}${ct.vencido ? '<div style="font-size: 0.75rem; color: #B91C1C; margin-top: 4px;">Vencido</div>' : ''}</td>
                <td>${esc(fecha(ct.fechaLimite))}</td>
                <td>${esc(fecha(ct.fechaCreacion))}</td>
            </tr>`).join('');
    }

    /* ------------------------------------------------------------ detalle */

    conectarDetalle() {
        document.getElementById('btn-volver-contratos')?.addEventListener('click', () => window.switchView(this.origen));
        document.getElementById('btn-enviar-contrato')?.addEventListener('click', () => this.enviar());
        document.getElementById('btn-reenviar-contrato')?.addEventListener('click', () => this.reenviar());
    }

    async abrir(id) {
        let datos;
        try {
            datos = await pedir(`php/contratos/detalle.php?id=${encodeURIComponent(id)}`);
        } catch (error) {
            alert(error.message);
            return;
        }
        // "Volver" regresa a la pantalla desde la que se abrió (lista, panel o cliente)
        const desde = this.vistaActiva();
        if (VOLVER_A[desde]) this.origen = desde;
        else if (desde !== 'view-detalle-contrato') this.origen = 'view-contratos';
        const volver = document.getElementById('btn-volver-contratos-texto');
        if (volver) volver.textContent = this.esAdmin ? VOLVER_A[this.origen] : 'Volver a Mis contratos';

        this.pintarDetalle(datos);
        window.switchView('view-detalle-contrato');
        // Abrirlo puede cambiar su estado (Enviado → Visto): la lista se actualiza en segundo plano
        this.cargar();
    }

    /** Enlace de los correos: intranet.html#contrato=CT-2026-0001 */
    async abrirPorFolio(folio) {
        if (this.contratos.length === 0) await this.cargar();
        const ct = this.contratos.find(c => c.folio === folio);
        if (ct) {
            await this.abrir(ct.id);
        } else {
            alert(`⛔ El contrato ${folio} no existe o no tienes acceso a él.`);
            window.switchView('view-contratos');
        }
    }

    pintarDetalle({ contrato: ct, documentos, firmas, historial, puedeFirmar, ubicacion }) {
        this.actual = ct;
        this.documentos = documentos;
        this.ubicacion = ubicacion || null;
        this.pintarUbicacion();
        this.puedeFirmar = Boolean(puedeFirmar);
        const firmaCliente = firmas?.cliente || null;
        const firmaInnology = firmas?.innology || null;
        const set = (id, texto) => { const el = document.getElementById(id); if (el) el.textContent = texto; };
        set('dc-folio', ct.folio);
        set('dc-titulo', ct.titulo);
        set('dc-descripcion', ct.descripcion || 'Sin descripción.');
        set('dc-creado', fechaHora(ct.fechaCreacion));
        set('dc-limite', fecha(ct.fechaLimite));
        set('dc-firmado', ct.faltaInnology ? 'Por el cliente; falta Innology'
            : ct.estado === 'Firmado' ? fechaHora(firmaInnology?.fecha || ct.fechaFirma) : 'Pendiente');
        set('dc-creado-por', ct.creadoPor);
        set('dc-empresa', ct.empresa);
        set('dc-contacto', ct.contacto);
        set('dc-correo', ct.correoCliente);
        set('dc-telefono', ct.telefono || '');

        const estado = document.getElementById('dc-estado');
        if (estado) estado.outerHTML = insignia(ct).replace('<span ', '<span id="dc-estado" ');
        const vencido = document.getElementById('dc-vencido');
        if (vencido) vencido.style.display = ct.vencido ? '' : 'none';

        // Botones según quién es y en qué estado está
        const mostrar = (id, si) => { const el = document.getElementById(id); if (el) el.style.display = si ? '' : 'none'; };
        mostrar('btn-firmar-contrato', this.puedeFirmar);
        set('btn-firmar-contrato', this.esAdmin ? 'Firmar por Innology' : 'Firmar contrato');
        mostrar('btn-enviar-contrato', this.esAdmin && ct.estado === 'Borrador');
        mostrar('btn-reenviar-contrato', this.esAdmin && ct.pendiente);
        mostrar('btn-cancelar-contrato', this.esAdmin && !['Firmado', 'Cancelado'].includes(ct.estado));

        // Adjuntar: el PDF del contrato solo se cambia en borrador; los anexos, mientras no esté cancelado
        const adjuntar = document.getElementById('dc-adjuntar');
        if (adjuntar) {
            adjuntar.style.display = this.esAdmin && ct.estado !== 'Cancelado' ? 'flex' : 'none';
            document.getElementById('dc-adjuntar-tipo').innerHTML = '<option value="Anexo">Anexo</option>'
                + (ct.estado === 'Borrador' ? '<option value="Contrato">Nueva versión del contrato</option>' : '');
            const archivo = document.getElementById('dc-adjuntar-archivo');
            archivo.value = '';
            archivo.accept = ACEPTA_ANEXO;
        }

        // Documentos: primero el contrato más reciente (si ya se firmó, es la copia firmada), que se muestra en el visor
        const lista = document.getElementById('dc-documentos');
        if (lista) {
            lista.innerHTML = documentos.length === 0
                ? '<li style="color: #9CA3AF; font-size: 0.9rem;">No hay documentos.</li>'
                : documentos.map((d, i) => `
                    <li style="display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 8px 0; border-bottom: 1px solid #F3F4F6; flex-wrap: wrap;">
                        <span style="font-size: 0.9rem; word-break: break-word; min-width: 0;">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="#DC2626" style="vertical-align: -3px;"><path d="M14 2H6c-1.1 0-2 .9-2 2v16c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V8l-6-6zm-1 7V3.5L18.5 9H13z"/></svg>
                            ${esc(d.nombre)}${i === 0 && documentos.length > 1 && d.tipo !== 'Anexo' ? ' <span style="font-size: 0.75rem; color: #047857; font-weight: 600;">(más reciente)</span>' : ''}
                            <span style="display: block; font-size: 0.75rem; color: #6B7280;">${esc(d.tipo)} · ${esc(fechaHora(d.fecha))}${d.tamano ? ' · ' + esc(tamanoLegible(d.tamano)) : ''}</span>
                        </span>
                        <span style="display: flex; gap: 8px; flex-wrap: wrap;">
                            ${d.seVe ? `<a href="${esc(d.url)}&ver=1" target="_blank" rel="noopener" class="btn-secondary" style="width: auto; padding: 6px 12px; text-decoration: none; font-size: 0.85rem;">Ver</a>` : ''}
                            <a href="${esc(d.url)}" class="btn-secondary" style="width: auto; padding: 6px 12px; text-decoration: none; font-size: 0.85rem;">Descargar</a>
                            ${this.esAdmin ? `<button type="button" class="btn-secondary" data-detalles="${Number(d.id)}" style="width: auto; padding: 6px 12px; font-size: 0.85rem;">Detalles</button>` : ''}
                            ${d.puedeEliminar ? `<button type="button" class="btn-secondary" data-eliminar="${Number(d.id)}" data-nombre="${esc(d.nombre)}" style="width: auto; padding: 6px 12px; font-size: 0.85rem; color: #B91C1C;">Eliminar</button>` : ''}
                        </span>
                        <div data-info="${Number(d.id)}" hidden style="flex-basis: 100%; font-size: 0.82rem; color: #374151; background: #F9FAFB; border-radius: 6px; padding: 10px 12px; word-break: break-word;"></div>
                    </li>`).join('');
        }
        const visor = document.getElementById('dc-visor');
        if (visor) {
            const principal = documentos.find(d => d.tipo !== 'Anexo' && d.seVe);
            const url = principal ? `${principal.url}&ver=1` : '';
            if (visor.dataset.url !== url) {
                visor.dataset.url = url;
                visor.src = url || 'about:blank';
            }
            visor.style.display = url ? 'block' : 'none';
        }

        // Firmas: la del cliente y la de Innology (la de Innology no aparece en los firmados antes de pedirla).
        // Mientras espera la firma del cliente también se ve, para que quede claro quién firma y en qué orden.
        const tarjetaFirma = document.getElementById('dc-card-firma');
        if (tarjetaFirma) tarjetaFirma.style.display = firmaCliente || firmaInnology || ct.pendiente || ct.faltaInnology ? '' : 'none';
        const pintarFirma = (texto, imagen, firma, quien, pendiente) => {
            set(texto, firma ? `Firmado por ${quien} el ${fechaHora(firma.fecha)}${firma.ip ? ` desde la IP ${firma.ip}` : ''}.` : pendiente);
            const img = document.getElementById(imagen);
            if (img) {
                img.style.display = firma?.imagen ? '' : 'none';
                if (firma?.imagen) img.src = firma.imagen;
                else img.removeAttribute('src');
            }
        };
        pintarFirma('dc-firma-texto', 'dc-firma-imagen', firmaCliente, ct.contacto,
            this.esAdmin ? `Pendiente: esperando la firma de ${ct.contacto}.` : 'Pendiente: firma el contrato con el botón «Firmar contrato».');
        pintarFirma('dc-firma-innology-texto', 'dc-firma-innology-imagen', firmaInnology, `${firmaInnology?.nombre || ''} en representación de Innology Services`,
            ct.pendiente
                ? 'Pendiente: la firma un administrador después de que firme el cliente.'
                : this.puedeFirmar ? 'Pendiente: fírmalo con el botón «Firmar por Innology».' : 'Pendiente: la firma un administrador de Innology Services.');
        mostrar('dc-firma-innology', firmaInnology || ct.faltaInnology || ct.pendiente);

        const ul = document.getElementById('dc-historial');
        if (ul) {
            ul.innerHTML = historial.length === 0
                ? '<li style="color: #9CA3AF;">Sin movimientos.</li>'
                : historial.map(h => `
                    <li style="padding: 8px 0; border-bottom: 1px solid #F3F4F6;">
                        <strong style="color: #111827;">${esc(h.estado)}</strong>
                        <span style="color: #9CA3AF;"> · ${esc(fechaHora(h.fecha))}</span>
                        ${h.comentario ? `<div style="margin-top: 3px; word-break: break-word;">${esc(h.comentario)}</div>` : ''}
                    </li>`).join('');
        }
    }

    /* ------------------------------------------------------------ documentos */

    conectarDocumentos() {
        if (!this.esAdmin) return;
        document.getElementById('dc-documentos')?.addEventListener('click', (e) => {
            const boton = e.target.closest('button');
            if (boton?.dataset.detalles) this.verDetallesDocumento(boton.dataset.detalles, boton);
            else if (boton?.dataset.eliminar) this.eliminarDocumento(boton);
        });
        document.getElementById('dc-adjuntar-tipo')?.addEventListener('change', (e) => {
            document.getElementById('dc-adjuntar-archivo').accept = e.target.value === 'Contrato' ? '.pdf' : ACEPTA_ANEXO;
        });
        document.getElementById('btn-adjuntar-documento')?.addEventListener('click', (e) => this.adjuntarDocumento(e.currentTarget));
    }

    async adjuntarDocumento(boton) {
        const campo = document.getElementById('dc-adjuntar-archivo');
        const archivo = campo.files[0];
        if (!archivo) { alert('Selecciona el documento.'); return; }
        if (archivo.size > MAX_PDF) { alert('El documento pesa más de 10 MB.'); return; }
        const formData = new FormData();
        formData.append('id', this.actual.id);
        formData.append('tipo', document.getElementById('dc-adjuntar-tipo').value);
        formData.append('archivo', archivo);
        boton.disabled = true;
        boton.textContent = 'Subiendo…';
        try {
            this.pintarDetalle(await pedir('php/contratos/adjuntar.php', { formData }));
            alert(`✅ Se guardó «${archivo.name}».`);
        } catch (error) {
            alert('No se pudo guardar el documento: ' + error.message);
        } finally {
            boton.disabled = false;
            boton.textContent = 'Adjuntar';
        }
    }

    async verDetallesDocumento(id, boton) {
        const caja = document.querySelector(`#dc-documentos [data-info="${Number(id)}"]`);
        if (!caja) return;
        if (!caja.hidden) { caja.hidden = true; return; }
        boton.disabled = true;
        try {
            const d = await pedir(`php/contratos/documento.php?id=${Number(id)}`);
            const filas = [
                ['Cliente', d.cliente], ['Tipo', d.tipo], ['Formato', d.extension ? '.' + d.extension : '—'],
                ['Tamaño', d.tamano !== null ? tamanoLegible(d.tamano) : '—'], ['Subido', fechaHora(d.fecha)], ['Subido por', d.subidoPor],
                ['Guardado en', d.ubicacion + (d.enDrive ? ` (${d.enDrive})` : '')],
            ];
            if (d.sha256) filas.push(['Huella SHA-256', d.sha256]);
            caja.innerHTML = filas.map(([k, v]) => `<div><span style="color: #6B7280;">${esc(k)}:</span> ${esc(v)}</div>`).join('');
            caja.hidden = false;
        } catch (error) {
            alert('No se pudieron consultar los detalles: ' + error.message);
        } finally {
            boton.disabled = false;
        }
    }

    async eliminarDocumento(boton) {
        if (!confirm(`¿Eliminar «${boton.dataset.nombre}»?\nYa no se podrá ver ni descargar desde la intranet.`)) return;
        boton.disabled = true;
        try {
            this.pintarDetalle(await pedir('php/contratos/documento.php', { method: 'POST', body: { id: Number(boton.dataset.eliminar), accion: 'eliminar' } }));
        } catch (error) {
            alert('No se pudo eliminar: ' + error.message);
            boton.disabled = false;
        }
    }

    /** Documentos de todos los contratos del cliente abierto (Clientes → detalle). */
    async cargarDocumentosCliente(idCliente) {
        const ul = document.getElementById('cc-documentos');
        if (!ul) return;
        let html;
        try {
            const docs = await pedir(`php/contratos/documento.php?cliente=${Number(idCliente)}`);
            html = docs.length === 0 ? '<li style="color: #9CA3AF;">Sin documentos.</li>' : docs.map(d => `
                <li style="display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 8px 0; border-bottom: 1px solid #F3F4F6; flex-wrap: wrap;">
                    <span style="font-size: 0.9rem; word-break: break-word; min-width: 0;">${esc(d.nombre)}
                        <span style="display: block; font-size: 0.75rem; color: #6B7280;">${esc(d.folio)} · ${esc(d.tipo)} · ${esc(fechaHora(d.fecha))}</span></span>
                    <a href="${esc(d.url)}" class="btn-secondary" style="width: auto; padding: 6px 12px; text-decoration: none; font-size: 0.85rem;">Descargar</a>
                </li>`).join('');
        } catch (error) {
            html = `<li style="color: #B91C1C;">${esc(error.message)}</li>`;
        }
        if (Number(idCliente) === Number(this.clienteActual)) ul.innerHTML = html;   // pudo abrir otro cliente mientras tanto
    }

    /* ------------------------------------------------------------ Google Drive (Panel) */

    conectarDrive() {
        if (!this.esAdmin) return;
        document.getElementById('panel-ct-drive')?.addEventListener('click', (e) => {
            const boton = e.target.closest('button[data-drive]');
            if (boton) this.accionDrive(boton.dataset.drive, boton);
        });
    }

    async cargarDrive() {
        const caja = document.getElementById('panel-ct-drive');
        if (!caja || !this.esAdmin) return;
        let d;
        try {
            d = await pedir('php/contratos/drive.php');
        } catch (error) {
            caja.innerHTML = `<p style="color: #B91C1C; margin: 0;">${esc(error.message)}</p>`;
            return;
        }
        const p = (texto, color = '#374151') => `<p style="margin: 0 0 10px; color: ${color}; word-break: break-word;">${texto}</p>`;
        const boton = (accion, texto, clase = 'btn-secondary') =>
            `<button type="button" class="${clase}" data-drive="${accion}" style="width: auto; padding: 6px 12px; font-size: 0.85rem;">${texto}</button>`;
        let html;
        const botones = [];
        if (!d.configurado) {
            html = p('Los documentos se guardan en el <strong>hosting</strong>. Google Drive no está configurado.');
            if (d.falta) html += p('Falta: ' + esc(d.falta.join(', ')) + '.', '#6B7280');
        } else if (!d.autorizado) {
            html = p('⚠️ <strong>Falta autorizar Google Drive.</strong> Mientras tanto no se pueden guardar ni abrir documentos en Drive.', '#B45309')
                + p('Cuenta: ' + esc(d.cuenta), '#6B7280');
            if (d.puedeAdministrar) botones.push(boton('conectar', 'Autorizar cuenta', 'btn-primary'));
        } else {
            html = p('✅ <strong>Google Drive conectado</strong>', '#047857')
                + p(`Cuenta: ${esc(d.cuenta)}<br>Carpeta: ${esc(d.carpeta)}${d.entorno === 'produccion' ? '' : ' · entorno ' + esc(d.entorno)}`, '#6B7280');
            if (d.porPasar > 0) html += p(`${Number(d.porPasar)} documento(s) siguen en el hosting.`);
            if (d.puedeAdministrar) {
                if (d.porPasar > 0) botones.push(boton('pasar', 'Pasarlos a Drive'));
                botones.push(boton('probar', 'Probar conexión'), boton('desconectar', 'Desconectar'));
            }
        }
        caja.innerHTML = html + `<div style="display: flex; gap: 8px; flex-wrap: wrap;">${botones.join('')}</div>`;
    }

    async accionDrive(accion, boton) {
        if (accion === 'desconectar' && !confirm('¿Desconectar Google Drive?\nLos archivos se quedan en Drive, pero no se podrán guardar ni abrir documentos hasta volver a autorizar la cuenta.')) return;
        if (accion === 'pasar' && !confirm('¿Subir a Google Drive los documentos que están en el hosting?\nLa copia del hosting se conserva como respaldo.')) return;
        const enviar = () => pedir('php/contratos/drive.php', { method: 'POST', body: { accion } });
        boton.disabled = true;
        try {
            if (accion === 'conectar') {
                window.location.href = (await enviar()).url;
                return;
            }
            if (accion === 'pasar') {
                let total = 0;
                let r;
                do {
                    r = await enviar();   // de 5 en 5, para no pasar del tiempo límite del servidor
                    total += r.pasados;
                    boton.textContent = `Faltan ${r.pendientes}…`;
                } while (r.pasados > 0 && r.pendientes > 0);
                alert(`✅ ${total} documento(s) ya están en Google Drive.`);
            } else {
                await enviar();
                if (accion === 'probar') alert('✅ Google Drive funciona: se subió, consultó, descargó y borró un archivo de prueba.');
            }
        } catch (error) {
            alert('No se pudo completar: ' + error.message);
        }
        this.cargarDrive();
    }

    async accion(cuerpo, boton) {
        if (boton) boton.disabled = true;
        try {
            const datos = await pedir('php/contratos/accion.php', { method: 'POST', body: { id: this.actual.id, ...cuerpo } });
            return datos;
        } catch (error) {
            alert('No se pudo completar: ' + error.message);
            return null;
        } finally {
            if (boton) boton.disabled = false;
        }
    }

    avisarCorreo(correo) {
        if (!correo) return;
        if (correo.estado === 'enviado') alert(`✅ Se envió el correo a ${correo.para}.`);
        else alert(`⚠️ El contrato quedó listo, pero el correo a ${correo.para} no salió: ${correo.error}\nEl cliente igual lo ve en la intranet y tiene el aviso en su campana.`);
    }

    async enviar() {
        const ct = this.actual;
        if (!ct) return;
        // Antes de enviarlo: dónde van las firmas y la fecha dentro del PDF (se buscan solas y se revisan)
        const u = this.ubicacion;
        if (u?.editable && Object.keys(u.campos || {}).length === 0) {
            const r = await this.ubicador.abrir({ url: this.urlPdfPrincipal(), campos: {}, modo: 'enviar', folio: ct.folio });
            if (!r) return;
            if (r.accion === 'guardar' && !(await this.guardarUbicacion(r.campos))) return;
        }
        if (!confirm(`¿Enviar el contrato ${ct.folio} a ${ct.contacto} (${ct.empresa}) para que lo firme?\nSe le avisará por la intranet y por correo a ${ct.correoCliente}.`)) return;
        const datos = await this.accion({ accion: 'enviar' }, document.getElementById('btn-enviar-contrato'));
        if (!datos) return;
        this.avisarCorreo(datos.correo);
        await this.abrir(ct.id);
    }

    async reenviar() {
        const ct = this.actual;
        if (!ct || !confirm(`¿Reenviar el correo del contrato ${ct.folio} a ${ct.correoCliente}?`)) return;
        const datos = await this.accion({ accion: 'reenviar' }, document.getElementById('btn-reenviar-contrato'));
        if (datos) this.avisarCorreo(datos.correo);
    }

    /* ------------------------------------------------------------ firmas dentro del PDF */

    conectarUbicacion() {
        if (!this.esAdmin) return;
        this.ubicador = new UbicarFirmas();
        document.getElementById('btn-ubicar-firmas')?.addEventListener('click', async () => {
            if (!this.actual || !this.ubicacion?.editable) return;
            const r = await this.ubicador.abrir({ url: this.urlPdfPrincipal(), campos: this.ubicacion.campos, modo: 'editar', folio: this.actual.folio });
            if (r?.accion === 'guardar' && await this.guardarUbicacion(r.campos)) alert('✅ Se guardó dónde van las firmas y la fecha.');
        });
    }

    /** PDF vigente del contrato (el que se firma). */
    urlPdfPrincipal() {
        const doc = this.documentos.find(d => d.id === this.ubicacion?.documento) || this.documentos.find(d => d.tipo === 'Contrato');
        return doc ? `${doc.url}&ver=1` : '';
    }

    async guardarUbicacion(campos) {
        try {
            this.pintarDetalle(await pedir('php/contratos/ubicacion.php', { method: 'POST', body: { id: this.actual.id, campos } }));
            return true;
        } catch (error) {
            alert('No se pudo guardar dónde van las firmas: ' + error.message);
            return false;
        }
    }

    pintarUbicacion() {
        const caja = document.getElementById('dc-ubicacion');
        if (!caja) return;
        const u = this.ubicacion;
        caja.style.display = this.esAdmin && u?.documento ? 'flex' : 'none';
        if (!u?.documento) return;
        const puestos = CAMPOS_FIRMA.filter(c => u.campos?.[c.id]).map(c => `${c.nombre.toLowerCase()} (pág. ${u.campos[c.id].pagina})`);
        const texto = document.getElementById('dc-ubicacion-texto');
        if (texto) {
            texto.textContent = puestos.length > 0
                ? `Dentro del contrato van: ${puestos.join(', ')}.`
                : (u.editable ? 'Todavía no se ubican las firmas dentro del contrato: solo irían en la hoja de firmas al final.'
                    : 'Las firmas van solo en la hoja de firmas al final del contrato.');
        }
        const boton = document.getElementById('btn-ubicar-firmas');
        if (boton) {
            boton.style.display = u.editable ? '' : 'none';
            boton.textContent = puestos.length > 0 ? 'Revisar ubicación' : 'Ubicar firmas en el PDF';
        }
    }

    /* ------------------------------------------------------------ nuevo contrato */

    conectarNuevo() {
        document.getElementById('btn-nuevo-contrato')?.addEventListener('click', () => this.irANuevo(null));
        document.getElementById('btn-cancelar-nuevo-contrato')?.addEventListener('click', () => window.switchView(this.origenNuevo));
        document.getElementById('btn-guardar-contrato')?.addEventListener('click', () => this.guardarNuevo());
    }

    /** Abre "Nuevo contrato"; con idCliente llega con ese cliente ya elegido (desde el detalle del cliente). */
    irANuevo(idCliente) {
        const desde = this.vistaActiva();
        this.origenNuevo = VOLVER_A[desde] ? desde : 'view-contratos-panel';
        this.clienteElegido = idCliente;
        this.desdeBoton = true;
        window.switchView('view-contratos-nuevo');
    }

    /** Formulario en blanco (se llama al entrar a la pantalla, también desde el menú). */
    prepararNuevo() {
        if (!this.esAdmin) return;
        // Desde el menú no se viene de ninguna pantalla en particular: Cancelar lleva al panel
        if (!this.desdeBoton) this.origenNuevo = 'view-contratos-panel';
        this.desdeBoton = false;
        ['contrato-cliente', 'contrato-titulo-input', 'contrato-descripcion', 'contrato-archivo'].forEach(id => { const el = document.getElementById(id); if (el) el.value = ''; });
        const fechaInput = document.getElementById('contrato-fecha-limite');
        if (fechaInput) {
            const hoy = new Date();
            const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
            fechaInput.min = iso(hoy);
            fechaInput.value = iso(new Date(hoy.getFullYear(), hoy.getMonth(), hoy.getDate() + 15));
        }
        const select = document.getElementById('contrato-cliente');
        if (select) select.dataset.elegido = this.clienteElegido ? String(this.clienteElegido) : '';
        this.llenarClientesNuevo();
        this.clienteElegido = null;
    }

    /** Solo clientes activos: los inactivos no pueden entrar a firmar. */
    llenarClientesNuevo() {
        const select = document.getElementById('contrato-cliente');
        if (!select) return;
        const elegido = select.value || select.dataset.elegido || '';
        const activos = this.clientes.filter(c => c.activo)
            .sort((a, b) => String(a.empresa).localeCompare(String(b.empresa), 'es'));
        select.innerHTML = '<option value="">Elige el cliente</option>' + activos.map(c =>
            `<option value="${Number(c.id)}">${esc(c.empresa)} — ${esc(c.contacto)} (${esc(c.correo)})</option>`).join('');
        if (activos.some(c => String(c.id) === elegido)) select.value = elegido;
    }

    async guardarNuevo() {
        const valor = (id) => (document.getElementById(id)?.value || '').trim();
        const idCliente = valor('contrato-cliente');
        const titulo = valor('contrato-titulo-input');
        const fechaLimite = valor('contrato-fecha-limite');
        const archivo = document.getElementById('contrato-archivo')?.files[0];

        let falta = null;
        if (!idCliente) falta = 'Elige el cliente.';
        else if (!titulo) falta = 'Escribe el título del contrato.';
        else if (!fechaLimite) falta = 'Elige la fecha límite para firmar.';
        else if (!archivo) falta = 'Selecciona el contrato en PDF.';
        else if (!/\.pdf$/i.test(archivo.name)) falta = 'El contrato debe ser un archivo PDF.';
        else if (archivo.size > MAX_PDF) falta = 'El PDF pesa más de 10 MB.';
        if (falta) { alert(falta); return; }

        const formData = new FormData();
        formData.append('idCliente', idCliente);
        formData.append('titulo', titulo);
        formData.append('descripcion', valor('contrato-descripcion'));
        formData.append('fechaLimite', fechaLimite);
        formData.append('archivo', archivo);

        const boton = document.getElementById('btn-guardar-contrato');
        if (boton) { boton.disabled = true; boton.textContent = 'Guardando…'; }
        let datos;
        try {
            datos = await pedir('php/contratos/guardar.php', { formData });
        } catch (error) {
            alert('No se pudo guardar el contrato: ' + error.message);
            return;
        } finally {
            if (boton) { boton.disabled = false; boton.textContent = 'Guardar borrador'; }
        }
        await this.abrir(datos.contrato.id);
    }

    /* ------------------------------------------------------------ clientes */

    conectarClientes() {
        if (!this.esAdmin) return;
        let espera = null;
        const alCambiar = () => { clearTimeout(espera); espera = setTimeout(() => this.pintarClientes(), 150); };
        ['filtro-clientes-ct-texto', 'filtro-clientes-ct-estado'].forEach(id => {
            const campo = document.getElementById(id);
            campo?.addEventListener('input', alCambiar);
            campo?.addEventListener('change', alCambiar);
        });
        document.getElementById('clientes-ct-tbody')?.addEventListener('click', (e) => {
            const fila = e.target.closest('tr[data-cliente]');
            if (!fila) return;
            const id = Number(fila.dataset.cliente);
            const boton = e.target.closest('button[data-accion]');
            if (boton?.dataset.accion === 'editar') this.abrirEditorCliente(id);
            else if (boton?.dataset.accion === 'estado') this.cambiarEstadoCliente(id, boton);
            else this.abrirCliente(id);
        });

        document.getElementById('btn-nuevo-cliente-ct')?.addEventListener('click', () => this.abrirEditorCliente(null));
        document.getElementById('btn-cc-editar')?.addEventListener('click', () => this.abrirEditorCliente(this.clienteActual));
        document.getElementById('btn-cc-estatus')?.addEventListener('click', (e) => this.cambiarEstadoCliente(this.clienteActual, e.currentTarget));
        document.getElementById('btn-cc-nuevo-contrato')?.addEventListener('click', () => this.irANuevo(this.clienteActual));

        const modal = document.getElementById('cliente-ct-modal');
        const cerrar = () => modal?.classList.remove('active');
        document.getElementById('btn-cerrar-cliente-ct')?.addEventListener('click', cerrar);
        document.getElementById('btn-cancelar-cliente-ct')?.addEventListener('click', cerrar);
        document.getElementById('btn-guardar-cliente-ct')?.addEventListener('click', (e) => this.guardarCliente(e.currentTarget));
    }

    cliente(id) {
        return this.clientes.find(c => Number(c.id) === Number(id)) || null;
    }

    insigniaCliente(c) {
        return c.activo
            ? '<span class="badge-status" style="background: #D1FAE5; color: #047857;">Activo</span>'
            : '<span class="badge-status" style="background: #F3F4F6; color: #4B5563;">Inactivo</span>';
    }

    pintarClientes() {
        const tbody = document.getElementById('clientes-ct-tbody');
        if (!tbody) return;
        const sinAcentos = (t) => String(t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
        const texto = sinAcentos(document.getElementById('filtro-clientes-ct-texto')?.value.trim());
        const estado = document.getElementById('filtro-clientes-ct-estado')?.value || '';
        const lista = this.clientes.filter(c => {
            if (estado === 'activos' && !c.activo) return false;
            if (estado === 'inactivos' && c.activo) return false;
            return !texto || sinAcentos(`${c.empresa} ${c.contacto} ${c.correo}`).includes(texto);
        });
        if (lista.length === 0) {
            tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; padding: 30px; color: #9CA3AF;">${
                this.clientes.length === 0 ? 'Todavía no hay clientes. Registra el primero con «Nuevo cliente».' : 'No hay clientes con estos filtros.'}</td></tr>`;
            return;
        }
        const botonChico = 'width: auto; padding: 5px 10px; font-size: 0.8rem;';
        tbody.innerHTML = lista.map(c => `
            <tr class="ticket-row" data-cliente="${Number(c.id)}" style="cursor: pointer;">
                <td><strong>${esc(c.empresa)}</strong></td>
                <td>${esc(c.contacto)}</td>
                <td style="word-break: break-all;">${esc(c.correo)}</td>
                <td>${esc(c.telefono || '—')}</td>
                <td>${Number(c.contratos.total)}${c.contratos.pendientes ? `<div style="font-size: 0.75rem; color: #1D4ED8;">${Number(c.contratos.pendientes)} por firmar</div>` : ''}</td>
                <td>${this.insigniaCliente(c)}</td>
                <td style="text-align: right; white-space: nowrap;">
                    <button type="button" class="btn-secondary" data-accion="ver" style="${botonChico}">Ver</button>
                    <button type="button" class="btn-secondary" data-accion="editar" style="${botonChico}">Editar</button>
                    <button type="button" class="btn-secondary" data-accion="estado" style="${botonChico}">${c.activo ? 'Desactivar' : 'Activar'}</button>
                </td>
            </tr>`).join('');
    }

    abrirCliente(id) {
        if (!this.cliente(id)) return;
        this.clienteActual = Number(id);
        this.pintarCliente();
        this.cargarDocumentosCliente(id);
        window.switchView('view-contratos-cliente');
    }

    pintarCliente() {
        const c = this.cliente(this.clienteActual);
        if (!c) return;
        const set = (id, texto) => { const el = document.getElementById(id); if (el) el.textContent = texto; };
        set('cc-empresa', c.empresa);
        const estado = document.getElementById('cc-estado');
        if (estado) estado.outerHTML = this.insigniaCliente(c).replace('<span ', '<span id="cc-estado" ');
        set('btn-cc-estatus', c.activo ? 'Desactivar' : 'Activar');
        const nuevo = document.getElementById('btn-cc-nuevo-contrato');
        if (nuevo) {
            nuevo.disabled = !c.activo;
            nuevo.title = c.activo ? '' : 'Activa al cliente para hacerle un contrato';
        }

        const dato = (etiqueta, valor) => `
            <div><div style="font-size: 0.75rem; color: #6B7280; text-transform: uppercase; letter-spacing: .03em;">${etiqueta}</div>
            <div style="color: #111827; word-break: break-word;">${esc(valor || '—')}</div></div>`;
        const info = document.getElementById('cc-info');
        if (info) {
            info.innerHTML = dato('Contacto', c.contacto) + dato('Correo', c.correo) + dato('Teléfono', c.telefono)
                + dato('Dirección', c.direccion) + dato('País', c.pais) + dato('Registrado', fecha(c.fechaRegistro));
        }

        const tbody = document.getElementById('cc-contratos');
        if (tbody) {
            const suyos = this.contratos.filter(ct => Number(ct.idCliente) === Number(c.id))
                .sort((a, b) => Number(b.id) - Number(a.id));
            tbody.innerHTML = suyos.length === 0
                ? '<tr><td colspan="4" style="text-align:center; padding: 20px; color: #9CA3AF;">Este cliente todavía no tiene contratos.</td></tr>'
                : suyos.map(ct => this.filaContrato(ct, false)).join('');
        }
    }

    abrirEditorCliente(id) {
        const c = id ? this.cliente(id) : null;
        this.editandoCliente = c ? Number(c.id) : null;
        const set = (campo, valor) => { const el = document.getElementById(campo); if (el) el.value = valor; };
        set('cliente-ct-empresa', c?.empresa || '');
        set('cliente-ct-contacto', c?.contacto || '');
        set('cliente-ct-correo', c?.correo || '');
        set('cliente-ct-telefono', c?.telefono || '');
        set('cliente-ct-direccion', c?.direccion || '');
        set('cliente-ct-password', '');
        const titulo = document.getElementById('cliente-ct-modal-titulo');
        if (titulo) titulo.textContent = c ? `Editar cliente: ${c.empresa}` : 'Nuevo cliente';
        const etiqueta = document.getElementById('cliente-ct-password-label');
        if (etiqueta) {
            etiqueta.innerHTML = c
                ? 'Nueva contraseña <span style="font-weight: normal; color: #9CA3AF;">(déjala vacía para no cambiarla)</span>'
                : 'Contraseña * <span style="font-weight: normal; color: #9CA3AF;">(mínimo 8 caracteres)</span>';
        }
        document.getElementById('cliente-ct-modal')?.classList.add('active');
    }

    async guardarCliente(boton) {
        const valor = (id) => (document.getElementById(id)?.value || '').trim();
        const c = this.editandoCliente ? this.cliente(this.editandoCliente) : null;
        const cuerpo = {
            tipo: 'cliente',
            empresa: valor('cliente-ct-empresa'),
            contacto: valor('cliente-ct-contacto'),
            correo: valor('cliente-ct-correo'),
            telefono: valor('cliente-ct-telefono'),
            direccion: valor('cliente-ct-direccion'),
            password: document.getElementById('cliente-ct-password')?.value || '',
            // Al editar se conservan el estado y el país que ya tenía (el país se cambia en Gestión de Usuarios)
            estado: c && !c.activo ? 'Inactivo' : 'Activo',
            paisSolicitante: c?.pais || '',
        };
        if (c) cuerpo.id = `C-${Number(c.id)}`;

        let falta = null;
        if (!cuerpo.empresa) falta = 'Escribe el nombre de la empresa.';
        else if (!cuerpo.contacto) falta = 'Escribe el nombre del contacto.';
        else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(cuerpo.correo)) falta = 'Escribe un correo válido.';
        else if (!c && cuerpo.password.length < 8) falta = 'La contraseña debe tener al menos 8 caracteres.';
        else if (c && cuerpo.password && cuerpo.password.length < 8) falta = 'La nueva contraseña debe tener al menos 8 caracteres.';
        if (falta) { alert(falta); return; }

        boton.disabled = true;
        try {
            await pedir('php/usuarios/guardar.php', { method: 'POST', body: cuerpo });
        } catch (error) {
            alert('No se pudo guardar el cliente: ' + error.message);
            return;
        } finally {
            boton.disabled = false;
        }
        document.getElementById('cliente-ct-modal')?.classList.remove('active');
        await this.cargar();
        if (!c) {
            const nuevo = this.clientes.find(x => String(x.correo).toLowerCase() === cuerpo.correo.toLowerCase());
            if (nuevo) this.abrirCliente(nuevo.id);
        }
    }

    async cambiarEstadoCliente(id, boton) {
        const c = this.cliente(id);
        if (!c) return;
        const pregunta = c.activo
            ? `¿Desactivar a ${c.empresa}?\n${c.contacto} ya no podrá entrar a la intranet (ni firmar sus contratos) hasta que lo vuelvas a activar.`
            : `¿Activar a ${c.empresa}?\n${c.contacto} podrá volver a entrar a la intranet.`;
        if (!confirm(pregunta)) return;
        if (boton) boton.disabled = true;
        try {
            await pedir('php/usuarios/estado.php', { method: 'POST', body: { id: `C-${Number(c.id)}` } });
        } catch (error) {
            alert('No se pudo cambiar el estado: ' + error.message);
            return;
        } finally {
            if (boton) boton.disabled = false;
        }
        await this.cargar();
    }

    /* ------------------------------------------------------------ cancelar */

    conectarCancelar() {
        const modal = document.getElementById('cancelar-contrato-modal');
        const cerrar = () => modal?.classList.remove('active');
        document.getElementById('btn-cancelar-contrato')?.addEventListener('click', () => {
            const motivo = document.getElementById('cancelar-contrato-motivo');
            if (motivo) motivo.value = '';
            modal?.classList.add('active');
        });
        document.getElementById('btn-cerrar-cancelar-contrato')?.addEventListener('click', cerrar);
        document.getElementById('btn-volver-cancelar-contrato')?.addEventListener('click', cerrar);
        document.getElementById('btn-confirmar-cancelar-contrato')?.addEventListener('click', async (e) => {
            const motivo = (document.getElementById('cancelar-contrato-motivo')?.value || '').trim();
            const datos = await this.accion({ accion: 'cancelar', motivo }, e.currentTarget);
            if (!datos) return;
            cerrar();
            await this.abrir(this.actual.id);
        });
    }

    /* ------------------------------------------------------------ firma */

    conectarFirma() {
        this.canvas = document.getElementById('firma-canvas');
        const modal = document.getElementById('firma-modal');
        const cerrar = () => modal?.classList.remove('active');
        document.getElementById('btn-firmar-contrato')?.addEventListener('click', () => this.abrirFirma());
        document.getElementById('btn-cerrar-firma')?.addEventListener('click', cerrar);
        document.getElementById('btn-cancelar-firma')?.addEventListener('click', cerrar);
        document.getElementById('btn-limpiar-firma')?.addEventListener('click', () => this.limpiarFirma());
        document.getElementById('btn-confirmar-firma')?.addEventListener('click', (e) => this.firmar(e.currentTarget));
        const archivo = document.getElementById('firma-archivo');
        document.getElementById('btn-subir-firma')?.addEventListener('click', () => archivo?.click());
        archivo?.addEventListener('change', () => {
            const elegido = archivo.files?.[0];
            archivo.value = '';   // permite volver a elegir el mismo archivo
            if (elegido) this.cargarImagenFirma(elegido);
        });
        if (!this.canvas) return;

        // Trazo con mouse, dedo o lápiz (Pointer Events)
        let dibujando = false;
        let ultimo = null;
        const punto = (e) => {
            const r = this.canvas.getBoundingClientRect();
            return { x: e.clientX - r.left, y: e.clientY - r.top };
        };
        this.canvas.addEventListener('pointerdown', (e) => {
            e.preventDefault();
            this.canvas.setPointerCapture(e.pointerId);
            dibujando = true;
            ultimo = punto(e);
            const ctx = this.canvas.getContext('2d');
            ctx.beginPath();
            ctx.arc(ultimo.x, ultimo.y, 1.2, 0, Math.PI * 2);
            ctx.fill();
            this.hayTrazo = true;
        });
        this.canvas.addEventListener('pointermove', (e) => {
            if (!dibujando) return;
            e.preventDefault();
            const p = punto(e);
            const ctx = this.canvas.getContext('2d');
            ctx.beginPath();
            ctx.moveTo(ultimo.x, ultimo.y);
            ctx.lineTo(p.x, p.y);
            ctx.stroke();
            ultimo = p;
            this.hayTrazo = true;
        });
        const soltar = () => { dibujando = false; };
        this.canvas.addEventListener('pointerup', soltar);
        this.canvas.addEventListener('pointercancel', soltar);
    }

    abrirFirma() {
        if (!this.actual || !this.puedeFirmar) return;
        document.getElementById('firma-folio').textContent = this.actual.folio;
        const set = (id, texto) => { const el = document.getElementById(id); if (el) el.textContent = texto; };
        set('firma-titulo', this.esAdmin ? 'Firmar por Innology el contrato' : 'Firmar contrato');
        set('firma-acepto-texto', this.esAdmin
            ? 'Firmo este contrato en representación de Innology Services. Entiendo que esta firma electrónica tiene el mismo efecto que mi firma autógrafa.'
            : 'Leí, comprendo y acepto el contenido de este contrato. Entiendo que esta firma electrónica tiene el mismo efecto que mi firma autógrafa.');
        set('btn-confirmar-firma', 'Confirmar firma');
        const acepto = document.getElementById('firma-acepto');
        if (acepto) acepto.checked = false;
        document.getElementById('firma-modal')?.classList.add('active');
        // El tamaño real del lienzo se toma ya visible (depende del ancho de la pantalla)
        requestAnimationFrame(() => this.limpiarFirma());
    }

    limpiarFirma() {
        const c = this.canvas;
        if (!c) return;
        const r = c.getBoundingClientRect();
        const escala = window.devicePixelRatio || 1;
        c.width = Math.max(1, Math.round(r.width * escala));
        c.height = Math.max(1, Math.round(r.height * escala));
        const ctx = c.getContext('2d');
        ctx.setTransform(escala, 0, 0, escala, 0, 0);
        ctx.fillStyle = '#FFFFFF';
        ctx.fillRect(0, 0, r.width, r.height);
        ctx.strokeStyle = ctx.fillStyle = '#111827';
        ctx.lineWidth = 2.2;
        ctx.lineCap = ctx.lineJoin = 'round';
        this.hayTrazo = false;
        this.origenFirma = 'dibujo';
    }

    /**
     * Firma ya hecha (PNG o JPG): se acomoda dentro del recuadro y se limpia el fondo (papel gris o fotografía con
     * sombra → blanco), así sigue el mismo camino que una firma dibujada: recorte, fondo transparente y confirmación.
     */
    async cargarImagenFirma(archivo) {
        if (!this.canvas) return;
        if (!['image/png', 'image/jpeg'].includes(archivo.type)) {
            alert('La imagen de la firma debe ser PNG o JPG.');
            return;
        }
        if (archivo.size > 8 * 1024 * 1024) {
            alert('La imagen pesa más de 8 MB. Usa una más ligera o recórtala a solo la firma.');
            return;
        }
        let imagen;
        try {
            imagen = await createImageBitmap(archivo);
        } catch {
            alert('No se pudo leer la imagen. Prueba con otro archivo PNG o JPG.');
            return;
        }

        this.limpiarFirma();
        const c = this.canvas;
        const r = c.getBoundingClientRect();
        const margen = 12;
        const escala = Math.min((r.width - margen * 2) / imagen.width, (r.height - margen * 2) / imagen.height);
        const w = imagen.width * escala;
        const h = imagen.height * escala;
        const ctx = c.getContext('2d');
        const izq = (r.width - w) / 2;
        const arriba = (r.height - h) / 2;
        ctx.drawImage(imagen, izq, arriba, w, h);   // sobre el fondo blanco: lo transparente queda blanco
        imagen.close?.();

        // Fondo → blanco y tinta más nítida, en píxeles reales del lienzo y solo en la zona de la imagen
        const dpr = c.width / r.width;
        // Un píxel hacia adentro: la orilla mezcla la imagen con el margen blanco y se confundiría con tinta
        const x0 = Math.ceil(izq * dpr) + 1;
        const y0 = Math.ceil(arriba * dpr) + 1;
        const an = Math.max(1, Math.floor((izq + w) * dpr) - 1 - x0);
        const al = Math.max(1, Math.floor((arriba + h) * dpr) - 1 - y0);
        ctx.save();
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        // Fuera de esa zona, todo blanco
        ctx.fillStyle = '#FFFFFF';
        ctx.fillRect(0, 0, c.width, y0);
        ctx.fillRect(0, y0 + al, c.width, c.height - y0 - al);
        ctx.fillRect(0, y0, x0, al);
        ctx.fillRect(x0 + an, y0, c.width - x0 - an, al);
        const datos = ctx.getImageData(x0, y0, an, al);
        const px = datos.data;
        const luz = new Float32Array(an * al);
        for (let i = 0, j = 0; i < px.length; i += 4, j++) {
            luz[j] = 0.299 * px[i] + 0.587 * px[i + 1] + 0.114 * px[i + 2];
        }
        // Tono del papel por zonas (aguanta sombras y luz dispareja de una foto): lo más claro de cada celda,
        // extendido a las celdas vecinas para que una celda cubierta de tinta tome el papel de al lado
        const celda = Math.max(8, Math.round(16 * dpr));
        const cx = Math.ceil(an / celda);
        const cy = Math.ceil(al / celda);
        const claro = new Float32Array(cx * cy);
        for (let y = 0; y < al; y++) {
            for (let x = 0; x < an; x++) {
                const k = Math.floor(y / celda) * cx + Math.floor(x / celda);
                if (luz[y * an + x] > claro[k]) claro[k] = luz[y * an + x];
            }
        }
        const papel = new Float32Array(cx * cy);
        for (let j = 0; j < cy; j++) {
            for (let i = 0; i < cx; i++) {
                let m = 0;
                for (let dj = -1; dj <= 1; dj++) {
                    for (let di = -1; di <= 1; di++) {
                        const ii = i + di, jj = j + dj;
                        if (ii >= 0 && jj >= 0 && ii < cx && jj < cy) m = Math.max(m, claro[jj * cx + ii]);
                    }
                }
                papel[j * cx + i] = Math.max(m, 60);
            }
        }
        // Papel de cada píxel: interpolación entre los centros de las celdas
        const papelEn = (x, y) => {
            const fx = Math.min(Math.max(x / celda - 0.5, 0), cx - 1);
            const fy = Math.min(Math.max(y / celda - 0.5, 0), cy - 1);
            const i = Math.floor(fx), j = Math.floor(fy);
            const i1 = Math.min(i + 1, cx - 1), j1 = Math.min(j + 1, cy - 1);
            const tx = fx - i, ty = fy - j;
            const a = papel[j * cx + i] * (1 - tx) + papel[j * cx + i1] * tx;
            const b = papel[j1 * cx + i] * (1 - tx) + papel[j1 * cx + i1] * tx;
            return a * (1 - ty) + b * ty;
        };
        let tinta = 0;
        for (let y = 0, j = 0; y < al; y++) {
            for (let x = 0; x < an; x++, j++) {
                const rel = luz[j] / papelEn(x, y);
                const v = rel >= 0.78 ? 255 : rel <= 0.45 ? 0 : Math.round((rel - 0.45) / 0.33 * 255);
                if (v < 128) tinta++;
                const i = j * 4;
                px[i] = px[i + 1] = px[i + 2] = v;
                px[i + 3] = 255;
            }
        }
        ctx.putImageData(datos, x0, y0);
        ctx.restore();

        if (tinta < 30 * dpr * dpr) {
            this.limpiarFirma();
            alert('No se distingue una firma en la imagen. Usa una foto o escaneo con la firma en tinta oscura sobre fondo claro.');
            return;
        }
        this.hayTrazo = true;
        this.origenFirma = 'imagen';
    }

    /**
     * La firma en PNG, al tamaño en pantalla (sin multiplicar por la densidad de píxeles: pesa menos), recortada a lo
     * que se dibujó y con el fondo transparente: así se ve bien dentro del contrato, sobre la línea de firma.
     */
    imagenFirma() {
        const r = this.canvas.getBoundingClientRect();
        const ancho = Math.round(r.width);
        const alto = Math.round(r.height);
        const copia = document.createElement('canvas');
        copia.width = ancho;
        copia.height = alto;
        const ctx = copia.getContext('2d');
        ctx.fillStyle = '#FFFFFF';
        ctx.fillRect(0, 0, ancho, alto);
        ctx.drawImage(this.canvas, 0, 0, ancho, alto);

        // Tinta = lo oscuro; el blanco se vuelve transparente
        const img = ctx.getImageData(0, 0, ancho, alto);
        const px = img.data;
        let x0 = ancho, y0 = alto, x1 = -1, y1 = -1;
        for (let y = 0; y < alto; y++) {
            for (let x = 0; x < ancho; x++) {
                const i = (y * ancho + x) * 4;
                const tinta = 255 - Math.round(0.299 * px[i] + 0.587 * px[i + 1] + 0.114 * px[i + 2]);
                px[i] = 17; px[i + 1] = 24; px[i + 2] = 39;
                px[i + 3] = tinta < 12 ? 0 : Math.min(255, Math.round(tinta * 1.15));
                if (px[i + 3] > 0) {
                    if (x < x0) x0 = x;
                    if (x > x1) x1 = x;
                    if (y < y0) y0 = y;
                    if (y > y1) y1 = y;
                }
            }
        }
        ctx.putImageData(img, 0, 0);
        if (x1 < 0) return copia.toDataURL('image/png');

        // Recorte con un margen, de al menos 80 × 30 (lo mínimo que acepta el servidor es 50 × 20)
        const margen = 6;
        let w = x1 - x0 + 1 + margen * 2;
        let h = y1 - y0 + 1 + margen * 2;
        const minW = Math.max(w, 80);
        const minH = Math.max(h, 30);
        const recorte = document.createElement('canvas');
        recorte.width = minW;
        recorte.height = minH;
        recorte.getContext('2d').drawImage(copia, x0 - margen, y0 - margen, w, h, (minW - w) / 2, (minH - h) / 2, w, h);
        return recorte.toDataURL('image/png');
    }

    async firmar(boton) {
        if (!this.hayTrazo) { alert('Dibuja tu firma en el recuadro o sube una imagen de tu firma.'); return; }
        if (!document.getElementById('firma-acepto')?.checked) {
            alert(this.esAdmin ? 'Marca la casilla para confirmar que firmas en representación de Innology Services.'
                : 'Marca la casilla para confirmar que leíste y aceptas el contrato.');
            return;
        }
        if (!confirm('¿Confirmas tu firma? Una vez confirmada ya no se puede borrar ni cambiar.')) return;
        boton.disabled = true;
        boton.textContent = 'Firmando…';
        let datos;
        try {
            datos = await pedir('php/contratos/firmar.php', {
                method: 'POST',
                body: { id: this.actual.id, firma: this.imagenFirma(), acepto: true, origen: this.origenFirma === 'imagen' ? 'imagen' : 'dibujo' },
            });
        } catch (error) {
            alert('No se pudo firmar: ' + error.message);
            return;
        } finally {
            boton.disabled = false;
            boton.textContent = 'Confirmar firma';
        }
        document.getElementById('firma-modal')?.classList.remove('active');
        this.pintarDetalle(datos);
        this.cargar();
        alert(this.esAdmin
            ? (datos.pdfFirmado
                ? '✅ Contrato firmado por ambas partes. La copia firmada ya está en «Documento» y se le envió por correo al cliente.'
                : '✅ Contrato firmado por ambas partes. La firma quedó registrada.')
            : '✅ Tu firma quedó registrada. Falta la firma de Innology Services; cuando firme, te enviaremos el contrato firmado por ambas partes.');
    }
}
