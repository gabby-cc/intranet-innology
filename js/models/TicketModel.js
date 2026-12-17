import { api } from '../tickets/api.js';
import { pedir } from '../servidor.js';

/**
 * Los tickets viven en la base de datos (php/tickets/*.php). Este modelo:
 *
 *  - guarda una copia en memoria COMPARTIDA por todas las instancias (varios controladores hacen
 *    `new TicketModel()`, y todos ven los mismos datos);
 *  - mantiene las lecturas síncronas de siempre (getAllTickets, getTicketById, getHistoryByTicketId...),
 *    para que las pantallas existentes sigan funcionando igual;
 *  - convierte cada acción de escritura en una petición al servidor (son async: hay que usar await).
 *
 * El filtro por rol y los permisos los aplica PHP; aquí no se decide quién ve qué.
 */

const estado = {
    tickets: [],     // tickets con el formato que usa la interfaz
    historial: {}    // folio → [{ autor, accion, fecha, tipo }] (se llena al abrir el detalle)
};

/* ---------------------------------------------------------------- fechas */

function parsearFecha(sql) {
    return new Date(String(sql).replace(' ', 'T'));
}

function esHoy(fecha) {
    const hoy = new Date();
    return fecha.getDate() === hoy.getDate() && fecha.getMonth() === hoy.getMonth() && fecha.getFullYear() === hoy.getFullYear();
}

/** "Hoy, 10:35" si es de hoy; si no, "22 oct 2026" (con hora si conHora = true). */
function textoFecha(sql, conHora = false) {
    if (!sql) return '-';
    const fecha = parsearFecha(sql);
    if (isNaN(fecha.getTime())) return String(sql);

    const hora = fecha.toLocaleTimeString('es-ES', { hour: '2-digit', minute: '2-digit' });
    if (esHoy(fecha)) return `Hoy, ${hora}`;

    const dia = fecha.toLocaleDateString('es-ES', { day: 'numeric', month: 'short', year: 'numeric' });
    return conHora ? `${dia}, ${hora}` : dia;
}

/** Plazo de atención: 1 día hábil después de crear el ticket (la base no guarda este dato). */
function fechaCompromiso(sql) {
    if (!sql) return '-';
    const fecha = parsearFecha(sql);
    if (isNaN(fecha.getTime())) return '-';
    do {
        fecha.setDate(fecha.getDate() + 1);
    } while (fecha.getDay() === 0 || fecha.getDay() === 6);
    return fecha.toLocaleDateString('es-ES', { day: 'numeric', month: 'short', year: 'numeric' });
}

/* ------------------------------------------------- servidor → interfaz */

function aTicketUI(t, previo = null) {
    const registrosHoras = (t.actividades || []).map(a => ({
        autor: a.autor,
        horas: Math.floor((a.minutos || 0) / 60),
        minutos: (a.minutos || 0) % 60,
        nota: a.nota || '',
        fecha: textoFecha(a.fechaRegistro),
        fechaISO: a.fechaTrabajo
    }));
    const totalMin = registrosHoras.reduce((suma, r) => suma + r.horas * 60 + r.minutos, 0);
    const horasNum = { h: Math.floor(totalMin / 60), m: totalMin % 60 };

    return {
        id: t.folio,                         // el folio (TK-0001) es el identificador que ve la interfaz
        idTicket: t.idTicket,                // id numérico de la base: lo piden los endpoints
        idResponsable: t.idResponsable ?? null,
        interno: !!t.interno,                // ticket interno (sin cliente): no se le puede enviar el historial al cliente
        title: t.titulo,
        description: t.descripcion,
        category: t.modulo || t.sistema || t.tipoTicket,
        priority: t.prioridad,
        status: t.estado,                    // ya viene con el nombre en pantalla (Abierto → "En espera")
        estadoBD: t.estadoBD,
        esFinal: !!t.esFinal,
        fechaActualizacion: t.fechaActualizacion,
        fechaCierre: t.fechaCierre ? String(t.fechaCierre).slice(0, 10) : '',
        date: textoFecha(t.fechaCreacion),
        fechaExacta: String(t.fechaCreacion || '').slice(0, 10),
        fechaCompromiso: fechaCompromiso(t.fechaCreacion),
        solicitante: t.solicitante,
        empresa: t.empresa,
        responsable: t.responsable,
        tipoTicket: t.tipoTicket,
        pais: t.pais,
        sistema: t.sistema,
        ambiente: t.ambiente,
        modulo: t.modulo,
        tipoFalla: t.tipoFalla || '',
        mensajeError: t.mensajeError || '',
        funcionalidad: t.funcionalidad || '',
        resultadoEsperado: t.resultadoEsperado || '',
        contexto: '',
        medioRecepcion: 'Portal',
        enlaceExterno: '',
        horas: `${horasNum.h}h ${horasNum.m}m`,
        horasNum,
        registrosHoras,
        archivos: previo ? previo.archivos : [],         // se llenan con detalle.php (adjuntos guardados en el servidor)
        soluciones: previo ? previo.soluciones : []
    };
}

/** Comentarios + eventos del sistema + horas, mezclados en orden cronológico. */
function construirHistorial(data) {
    const eventos = [];

    (data.comentarios || []).forEach(c => eventos.push({
        autor: c.autor, accion: c.texto, fecha: textoFecha(c.fecha, true), tipo: 'comentario', orden: c.fecha
    }));
    (data.historial || []).forEach(h => eventos.push({
        autor: h.autor, accion: h.texto, fecha: textoFecha(h.fecha, true), tipo: 'sistema', orden: h.fecha
    }));
    ((data.ticket && data.ticket.actividades) || []).forEach(a => {
        const h = Math.floor((a.minutos || 0) / 60);
        const m = (a.minutos || 0) % 60;
        eventos.push({
            autor: a.autor,
            accion: `Registró ${h}h ${m}m${a.nota ? ` - ${a.nota}` : ''}`,
            fecha: textoFecha(a.fechaRegistro, true),
            tipo: 'horas',
            orden: a.fechaRegistro
        });
    });

    eventos.sort((a, b) => String(a.orden).localeCompare(String(b.orden)));
    return eventos.map(({ orden, ...evento }) => evento);
}

/** Guarda en la copia local lo que devolvió detalle.php (o cualquier acción sobre un ticket). */
function aplicarDetalle(data) {
    const folio = data.ticket.folio;
    const indice = estado.tickets.findIndex(t => t.id === folio);
    const previo = indice >= 0 ? estado.tickets[indice] : null;

    const ticket = aTicketUI(data.ticket, previo);
    ticket.soluciones = (data.soluciones || []).map(s => ({
        autor: s.autor, texto: s.texto, fecha: textoFecha(s.fecha, true)
    }));
    ticket.archivos = (data.adjuntos || []).map(a => ({
        id: a.id,
        name: a.nombre,
        bytes: a.bytes,
        autor: a.autor,
        fecha: textoFecha(a.fecha, true),
        url: `php/tickets/adjunto.php?id=${a.id}`,              // descarga
        urlVer: `php/tickets/adjunto.php?id=${a.id}&ver=1`      // ver en el navegador (PDF, imágenes)
    }));

    if (indice >= 0) {
        estado.tickets[indice] = ticket;
    } else {
        estado.tickets.unshift(ticket);
    }
    estado.historial[folio] = construirHistorial(data);
    return ticket;
}

/* ================================================================ modelo */

export class TicketModel {

    /* ---------- lectura (síncrona, sobre la copia en memoria) ---------- */

    getAllTickets() {
        return estado.tickets;
    }

    getTicketById(id) {
        return estado.tickets.find(t => t.id === id);
    }

    /** El historial se llena al abrir el detalle del ticket (cargarDetalle). */
    getHistoryByTicketId(id) {
        return estado.historial[id] || [];
    }

    horasPorConsultor(ticketId) {
        const ticket = this.getTicketById(ticketId);
        if (!ticket || !ticket.registrosHoras) return {};

        const desglose = {};
        ticket.registrosHoras.forEach(r => {
            if (!desglose[r.autor]) desglose[r.autor] = { minutos: 0, registros: [] };
            desglose[r.autor].minutos += (r.horas * 60) + r.minutos;
            desglose[r.autor].registros.push(r);
        });
        Object.keys(desglose).forEach(autor => {
            const totalMin = desglose[autor].minutos;
            desglose[autor].total = `${Math.floor(totalMin / 60)}h ${totalMin % 60}m`;
        });
        return desglose;
    }

    /* ---------- sincronización con el servidor ---------- */

    /** Descarga los tickets que el usuario puede ver (el servidor ya filtra por rol). */
    async cargar() {
        const data = await api('listar.php');
        const previos = new Map(estado.tickets.map(t => [t.id, t]));
        estado.tickets = data.tickets.map(t => aTicketUI(t, previos.get(t.folio)));
        return estado.tickets;
    }

    /** Trae comentarios, soluciones, historial y horas de un ticket. */
    async cargarDetalle(folio) {
        const ticket = this.getTicketById(folio);
        if (!ticket) throw new Error(`El ticket ${folio} no está en la lista.`);
        const data = await api(`detalle.php?idTicket=${ticket.idTicket}`);
        return aplicarDetalle(data);
    }

    /** Consultores activos, para el modal de asignación: [{ id, nombre }] */
    async consultores() {
        const data = await api('consultores.php');
        return data.consultores;
    }

    /**
     * Historial del ticket en PDF (php/tickets/historial_pdf.php). Devuelve { blob, nombre, hash }.
     * El servidor decide qué versión toca (el cliente no ve notas internas) y registra la huella SHA-256.
     */
    async descargarHistorialPdf(folio) {
        const ticket = this.getTicketById(folio);
        if (!ticket) throw new Error(`El ticket ${folio} no está en la lista.`);
        let respuesta;
        try {
            respuesta = await fetch(`php/tickets/historial_pdf.php?idTicket=${ticket.idTicket}`, { credentials: 'same-origin' });
        } catch {
            throw new Error('No se pudo conectar con el servidor.');
        }
        if (!respuesta.ok || !(respuesta.headers.get('Content-Type') || '').includes('application/pdf')) {
            let mensaje = `No se pudo generar el PDF (error ${respuesta.status}).`;
            try {
                const json = await respuesta.json();
                mensaje = (json.error || mensaje) + (json.detalle ? ` — ${json.detalle}` : '');
            } catch { /* la respuesta no era JSON */ }
            throw new Error(mensaje);
        }
        const nombre = /filename="([^"]+)"/.exec(respuesta.headers.get('Content-Disposition') || '')?.[1] || `Historial_${folio}.pdf`;
        return { blob: await respuesta.blob(), nombre, hash: respuesta.headers.get('X-Huella-SHA256') || '' };
    }

    /** Envía el historial en PDF por correo. destinatario = 'administrador' | 'cliente' | 'consultor'. */
    async enviarHistorialPdf(folio, destinatario) {
        const ticket = this.getTicketById(folio);
        if (!ticket) throw new Error(`El ticket ${folio} no está en la lista.`);
        return api('historial_pdf.php', { method: 'POST', body: { idTicket: ticket.idTicket, destinatario } });
    }

    /** Catálogos (tipos, prioridades, estados, países). */
    async catalogos() {
        return api('catalogos.php');
    }

    /* ---------- acciones (asíncronas: lanzan Error si el servidor las rechaza) ---------- */

    // Se conserva la firma anterior; `category` ya no se usa porque se deduce de módulo/sistema.
    async createTicket(title, category, priority, description, archivos = [], extra = {}) {
        const data = await api('crear.php', {
            method: 'POST',
            body: {
                titulo: title,
                descripcion: description,
                prioridad: priority,
                tipoTicket: extra.tipoTicket,
                pais: extra.pais,
                modulo: extra.modulo,
                sistema: extra.sistema,
                ambiente: extra.ambiente,
                // Técnico: tipo de falla y mensaje de error · Funcional: funcionalidad y qué se esperaba (sql/026)
                tipoFalla: extra.tipoFalla,
                mensajeError: extra.mensajeError,
                funcionalidad: extra.funcionalidad,
                resultadoEsperado: extra.resultadoEsperado,
                aNombreDeCliente: !!extra.aNombreDeCliente,
                empresa: extra.empresa,
                solicitante: extra.solicitante   // por defecto, el usuario con sesión activa
            }
        });
        const ticket = aTicketUI(data.ticket);
        estado.tickets.unshift(ticket);

        // Los adjuntos se suben después de crear el ticket. Si fallan, el ticket ya existe:
        // se avisa con `errorAdjuntos` para que la pantalla lo informe.
        const files = (archivos || []).map(a => a.file || a).filter(f => f instanceof Blob);
        if (files.length > 0) {
            try {
                return await this.adjuntar(ticket.id, files);
            } catch (error) {
                ticket.errorAdjuntos = error.message;
            }
        }
        return ticket;
    }

    /** Sube uno o varios archivos al ticket (php/tickets/adjuntar.php). Devuelve el ticket actualizado. */
    async adjuntar(ticketId, files) {
        const ticket = this.getTicketById(ticketId);
        if (!ticket) throw new Error(`El ticket ${ticketId} no está en la lista.`);
        const formData = new FormData();
        formData.append('idTicket', ticket.idTicket);
        Array.from(files).forEach(f => formData.append('archivos[]', f, f.name));
        const data = await pedir('php/tickets/adjuntar.php', { formData });
        return aplicarDetalle(data);
    }

    async addComment(ticketId, texto) {
        const ticket = this.getTicketById(ticketId);
        const data = await api('comentar.php', { method: 'POST', body: { idTicket: ticket.idTicket, texto } });
        return aplicarDetalle(data);
    }

    async guardarSolucion(ticketId, texto) {
        const ticket = this.getTicketById(ticketId);
        const data = await api('solucion.php', { method: 'POST', body: { idTicket: ticket.idTicket, texto } });
        return aplicarDetalle(data);
    }

    /** El administrador asigna o reasigna el ticket a un consultor (por id, no por nombre). */
    async asignarResponsable(ticketId, idConsultor, observaciones = '') {
        const ticket = this.getTicketById(ticketId);
        const data = await api('asignar.php', {
            method: 'POST',
            body: { idTicket: ticket.idTicket, idConsultor, observaciones }
        });
        return aplicarDetalle(data);
    }

    async registrarHoras(ticketId, horas, minutos, nota) {
        const ticket = this.getTicketById(ticketId);
        const data = await api('horas.php', {
            method: 'POST',
            body: { idTicket: ticket.idTicket, horas: parseInt(horas, 10) || 0, minutos: parseInt(minutos, 10) || 0, nota: nota || '' }
        });
        return aplicarDetalle(data);
    }

    /** Escala el ticket; si se da idConsultor (otra persona), el ticket pasa a ese consultor. */
    async escalar(ticketId, motivo = '', idConsultor = 0) {
        const ticket = this.getTicketById(ticketId);
        const data = await api('escalar.php', { method: 'POST', body: { idTicket: ticket.idTicket, motivo, idConsultor } });
        return aplicarDetalle(data);
    }

    /** Hoy solo se permite cerrar ("Resuelto"); los demás estados los mueve el servidor. */
    async updateStatus(ticketId, nuevoEstado) {
        if (nuevoEstado !== 'Resuelto') {
            throw new Error('Este estado lo cambia el sistema automáticamente.');
        }
        const ticket = this.getTicketById(ticketId);
        const data = await api('cerrar.php', { method: 'POST', body: { idTicket: ticket.idTicket } });
        return aplicarDetalle(data);
    }
}
