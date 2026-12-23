import { TicketModel } from '../models/TicketModel.js';

export class TicketDetailController {
    constructor(model, userRole = 'cliente', currentUser = 'Laura Méndez') {
        this.model = model || new TicketModel();
        this.currentTicketId = null;
        this.currentUser = currentUser;
        this.userRole = userRole;
        this.init();
    }

    escapeHTML(text) {
        return String(text ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    setText(id, value) {
        const el = document.getElementById(id);
        if (el) el.textContent = value;
    }

    goTo(viewId) {
        if (typeof window.switchView === 'function') {
            window.switchView(viewId);
        } else {
            document.querySelectorAll('.view-section').forEach(v => v.classList.remove('active'));
            const target = document.getElementById(viewId);
            if (target) target.classList.add('active');
        }
    }

    notifyChange() {
        document.dispatchEvent(new CustomEvent('ticketUpdated', { detail: { id: this.currentTicketId } }));
    }

    puedeRegistrarHoras() {
        return this.userRole === 'admin' || this.userRole === 'consultor';
    }

    aplicarPermisosPorRol() {
        const esAdmin = this.userRole === 'admin';
        const puedeHoras = this.puedeRegistrarHoras();

        const adminActions = document.getElementById('dt-admin-actions');
        if (adminActions) adminActions.style.display = esAdmin ? 'flex' : 'none';

        const btnAsignar = document.getElementById('btn-asignar-consultor');
        if (btnAsignar) btnAsignar.style.display = esAdmin ? 'block' : 'none';

        const avisoAsignacion = document.getElementById('dt-asignacion-aviso');
        if (avisoAsignacion) avisoAsignacion.style.display = esAdmin ? 'none' : 'block';

        const btnRegistrarHoras = document.getElementById('btn-registrar-horas');
        if (btnRegistrarHoras) btnRegistrarHoras.style.display = puedeHoras ? 'inline-block' : 'none';
    }

    init() {
        this.aplicarPermisosPorRol();

        const btnVolver = document.getElementById('btn-volver-tickets');
        if (btnVolver) btnVolver.addEventListener('click', () => this.goTo('view-tickets'));

        const btnEnviar = document.getElementById('dt-btn-enviar');
        if (btnEnviar) btnEnviar.addEventListener('click', () => this.enviarComentario());

        const btnGuardarSolucion = document.getElementById('btn-guardar-solucion');
        if (btnGuardarSolucion) btnGuardarSolucion.onclick = () => this.guardarSolucion();

        const btnAdjuntar = document.getElementById('btn-dt-adjuntar');
        if (btnAdjuntar) btnAdjuntar.addEventListener('click', () => this.adjuntarArchivos());

        if (this.userRole === 'admin') {
            const btnCerrar = document.getElementById('btn-cerrar-ticket');
            if (btnCerrar) btnCerrar.addEventListener('click', () => this.cerrarTicket());

            const btnEscalar = document.getElementById('btn-escalar-ticket');
            if (btnEscalar) btnEscalar.addEventListener('click', () => this.escalarTicket());

            const btnAsignar = document.getElementById('btn-asignar-consultor');
            if (btnAsignar) btnAsignar.addEventListener('click', () => this.abrirModalAsignacion());
        }

        const btnRegistrarHoras = document.getElementById('btn-registrar-horas');
        if (btnRegistrarHoras) {
            btnRegistrarHoras.addEventListener('click', () => this.abrirModalHoras());
        }

        const btnCerrarModalAssign = document.getElementById('btn-cerrar-modal-assign');
        const btnCancelarAssign = document.getElementById('btn-cancelar-assign');
        const btnConfirmarAssign = document.getElementById('btn-confirmar-assign');
        
        if (btnCerrarModalAssign) btnCerrarModalAssign.addEventListener('click', () => this.cerrarModalAsignacion());
        if (btnCancelarAssign) btnCancelarAssign.addEventListener('click', () => this.cerrarModalAsignacion());
        if (btnConfirmarAssign) btnConfirmarAssign.addEventListener('click', () => this.confirmarAsignacion());

        const btnCerrarModalHours = document.getElementById('btn-cerrar-modal-hours');
        const btnCancelarHours = document.getElementById('btn-cancelar-hours');
        const btnConfirmarHours = document.getElementById('btn-confirmar-hours');
        
        if (btnCerrarModalHours) btnCerrarModalHours.addEventListener('click', () => this.cerrarModalHoras());
        if (btnCancelarHours) btnCancelarHours.addEventListener('click', () => this.cerrarModalHoras());
        if (btnConfirmarHours) btnConfirmarHours.addEventListener('click', () => this.confirmarHoras());

        // Historial en PDF: descargarlo y enviarlo por correo, solo admin y consultor (el cliente no ve el botón)
        const btnHistorial = document.getElementById('btn-historial-pdf');
        if (btnHistorial) {
            btnHistorial.style.display = this.puedeRegistrarHoras() ? '' : 'none';
            btnHistorial.addEventListener('click', () => this.descargarHistorialPdf());
        }
        const btnEnviarHistorial = document.getElementById('btn-enviar-historial-pdf');
        if (btnEnviarHistorial) {
            btnEnviarHistorial.style.display = this.puedeRegistrarHoras() ? '' : 'none';
            btnEnviarHistorial.addEventListener('click', () => this.abrirModalHistorialPdf());
        }
        document.getElementById('btn-cerrar-modal-historial')?.addEventListener('click', () => this.cerrarModalHistorialPdf());
        document.getElementById('btn-cancelar-historial')?.addEventListener('click', () => this.cerrarModalHistorialPdf());
        document.getElementById('btn-confirmar-historial')?.addEventListener('click', () => this.enviarHistorialPdf());
    }

    /* ---------- Historial en PDF (php/tickets/historial_pdf.php) ---------- */

    async descargarHistorialPdf() {
        if (!this.currentTicketId) return;
        const boton = document.getElementById('btn-historial-pdf');
        const texto = boton?.textContent;
        if (boton) { boton.disabled = true; boton.textContent = 'Generando PDF…'; }
        try {
            const { blob, nombre } = await this.model.descargarHistorialPdf(this.currentTicketId);
            const url = URL.createObjectURL(blob);
            const enlace = document.createElement('a');
            enlace.href = url;
            enlace.download = nombre;
            document.body.appendChild(enlace);
            enlace.click();
            enlace.remove();
            setTimeout(() => URL.revokeObjectURL(url), 10000);
        } catch (error) {
            alert('No se pudo descargar el historial: ' + error.message);
        } finally {
            if (boton) { boton.disabled = false; boton.textContent = texto; }
        }
    }

    abrirModalHistorialPdf() {
        if (!this.puedeRegistrarHoras()) return;
        const ticket = this.model.getTicketById(this.currentTicketId);
        const select = document.getElementById('select-destinatario-historial');
        if (select && ticket) {
            // Ticket interno (sin cliente) o sin consultor: esas opciones no aplican
            const opcion = (valor) => select.querySelector(`option[value="${valor}"]`);
            opcion('cliente').disabled = !!ticket.interno;
            opcion('consultor').disabled = !ticket.idResponsable;
            if (select.selectedOptions[0]?.disabled) {
                select.value = [...select.options].find(o => !o.disabled)?.value || '';
            }
        }
        document.getElementById('historial-pdf-modal')?.classList.add('active');
    }

    cerrarModalHistorialPdf() {
        document.getElementById('historial-pdf-modal')?.classList.remove('active');
    }

    async enviarHistorialPdf() {
        const destinatario = document.getElementById('select-destinatario-historial')?.value;
        if (!this.currentTicketId || !destinatario) return;
        const boton = document.getElementById('btn-confirmar-historial');
        if (boton) { boton.disabled = true; boton.textContent = 'Enviando…'; }
        try {
            const r = await this.model.enviarHistorialPdf(this.currentTicketId, destinatario);
            this.cerrarModalHistorialPdf();
            if (r.estado === 'exitoso') {
                alert(`Historial enviado a: ${r.destinatarios.join(', ')}\n\nHuella SHA-256 del PDF:\n${r.huella}`);
            } else {
                const errores = Object.entries(r.errores || {}).map(([correo, error]) => `• ${correo}: ${error}`).join('\n');
                alert((r.estado === 'parcial' ? `Se envió a ${r.enviados}, pero falló con ${r.fallidos}:\n` : 'No se pudo enviar el historial:\n')
                    + errores + '\n\nEl PDF y su huella quedaron registrados; el intento quedó en la bitácora de correos.');
            }
            // El envío queda en el historial del ticket
            await this.model.cargarDetalle(this.currentTicketId);
            this.loadTicket(this.currentTicketId);
        } catch (error) {
            alert('No se pudo enviar el historial: ' + error.message);
        } finally {
            if (boton) { boton.disabled = false; boton.textContent = 'Enviar'; }
        }
    }

    async openTicket(ticketId) {
        const ticket = this.model.getTicketById(ticketId);
        if (!ticket) {
            console.error('❌ No se encontró el ticket', ticketId);
            alert('Este ticket (' + ticketId + ') ya no existe.');
            return;
        }

        // Comentarios, soluciones, historial y horas se piden al servidor
        try {
            await this.model.cargarDetalle(ticketId);
        } catch (error) {
            console.error('❌ No se pudo cargar el detalle del ticket', ticketId, error);
            alert('No se pudo cargar el detalle del ticket: ' + error.message);
            return;
        }

        try {
            this.loadTicket(ticketId);
        } catch (error) {
            console.error('❌ Error al mostrar el detalle del ticket', ticketId, error);
            alert('⚠️ [DEPURACIÓN] Error al mostrar el detalle: ' + error.message);
        }

        this.goTo('view-detalle-ticket');
        document.querySelectorAll('.menu-item').forEach(m => m.classList.remove('active'));
        const menuItem = document.querySelector('.menu-item[data-target="view-tickets"]');
        if (menuItem) menuItem.classList.add('active');
    }

    loadTicket(ticketId) {
        const ticket = this.model.getTicketById(ticketId);
        if (!ticket) {
            console.warn("⚠️ Ticket no encontrado en loadTicket");
            return;
        }
        this.currentTicketId = ticketId;

        this.setText('dt-folio', ticket.id);
        this.setText('dt-title', ticket.title);
        
        const statusClass = ticket.status === 'En atención' ? 'atencion' : ticket.status === 'En espera' ? 'espera' : ticket.status === 'Resuelto' ? 'resuelto' : 'abierto';
        const priorityClass = ['Alta', 'Critica', 'Crítica'].includes(ticket.priority) ? 'alta' : ticket.priority === 'Media' ? 'media' : 'baja';
        
        const statusEl = document.getElementById('dt-status');
        if (statusEl) { statusEl.textContent = ticket.status; statusEl.className = 'badge-status ' + statusClass; }
        const priorityEl = document.getElementById('dt-priority');
        if (priorityEl) { priorityEl.textContent = ticket.priority; priorityEl.className = 'badge-priority ' + priorityClass; }

        this.setText('dt-description', ticket.description || '-');
        this.setText('dt-solicitante', ticket.solicitante || '-');
        this.setText('dt-medio', ticket.medioRecepcion || 'Portal');
        this.setText('dt-tipo', ticket.tipoTicket || '-');
        this.setText('dt-pais', ticket.pais || '-');

        const show = (id, visible) => { const el = document.getElementById(id); if (el) el.style.display = visible ? 'block' : 'none'; };
        // Datos del tipo (técnico o funcional, sql/026): solo se muestran los que tienen valor
        const datosTipo = {
            'modulo': ticket.modulo,
            'sistema': ticket.sistema,
            'ambiente': ticket.ambiente,
            'tipo-falla': ticket.tipoFalla,
            'funcionalidad': ticket.funcionalidad,
            'mensaje-error': ticket.mensajeError,
            'resultado-esperado': ticket.resultadoEsperado,
        };
        Object.entries(datosTipo).forEach(([clave, valor]) => {
            show('dt-row-' + clave, !!valor);
            this.setText('dt-' + clave, valor || '-');
        });
        
        const responsableNombre = ticket.responsable || 'Sin asignar';
        this.setText('dt-responsable', responsableNombre);
        this.setText('dt-perfil', ticket.perfil || '-');
        this.setText('dt-fecha-creacion', ticket.date || '-');
        this.setText('dt-fecha-compromiso', ticket.fechaCompromiso || '-');
        this.setText('dt-plazo', '1 día hábil');
        this.setText('dt-total-horas', ticket.horas || '0h 0m');

        this.renderSoluciones(ticket);
        this.renderAdjuntos(ticket);

        const estaCerrado = ticket.status === 'Resuelto';
        const esCliente = this.userRole === 'cliente';
        const esAdmin = this.userRole === 'admin';
        const esConsultor = this.userRole === 'consultor';

        const puedeVerHoras = !esCliente;   // el cliente no ve las horas, ni con el ticket cerrado
        const cardHoras = document.getElementById('dt-card-horas');
        if (cardHoras) cardHoras.style.display = puedeVerHoras ? 'block' : 'none';
        
        const puedeVerDesglose = (this.userRole === 'admin');
        this.renderDesgloseHoras(ticket, puedeVerDesglose);
            
        const btnAsignar = document.getElementById('btn-asignar-consultor');
        const btnCerrar = document.getElementById('btn-cerrar-ticket');
        const btnEscalar = document.getElementById('btn-escalar-ticket');
        const chatInput = document.getElementById('dt-comment-input');
        const btnEnviar = document.getElementById('dt-btn-enviar');
        const inputSolucion = document.getElementById('dt-solucion-input');
        const btnGuardarSolucion = document.getElementById('btn-guardar-solucion');
        const btnRegistrarHoras = document.getElementById('btn-registrar-horas');

        // ✅ AQUÍ ESTÁ EL CAMBIO: Ocultar input y botón de solución para el cliente
        if (inputSolucion) {
            inputSolucion.style.display = esCliente ? 'none' : 'block';
        }
        if (btnGuardarSolucion) {
            btnGuardarSolucion.style.display = esCliente ? 'none' : 'inline-block';
        }

        if (estaCerrado) {
            if (chatInput) { chatInput.disabled = true; chatInput.placeholder = 'Ticket cerrado.'; chatInput.style.background = '#F3F4F6'; chatInput.style.cursor = 'not-allowed'; }
            if (btnEnviar) { btnEnviar.disabled = true; btnEnviar.style.opacity = '0.5'; btnEnviar.style.cursor = 'not-allowed'; }
            if (inputSolucion) { inputSolucion.disabled = true; inputSolucion.style.background = '#F3F4F6'; inputSolucion.style.cursor = 'not-allowed'; }
            if (btnGuardarSolucion) { btnGuardarSolucion.disabled = true; btnGuardarSolucion.style.opacity = '0.5'; btnGuardarSolucion.style.cursor = 'not-allowed'; }
        } else {
            if (chatInput) { chatInput.disabled = false; chatInput.placeholder = 'Escribe un comentario...'; chatInput.style.background = '#fff'; chatInput.style.cursor = 'text'; }
            if (btnEnviar) { btnEnviar.disabled = false; btnEnviar.style.opacity = '1'; btnEnviar.style.cursor = 'pointer'; }
            if (inputSolucion) { inputSolucion.disabled = false; inputSolucion.style.background = '#fff'; inputSolucion.style.cursor = 'text'; }
            if (btnGuardarSolucion) { btnGuardarSolucion.disabled = false; btnGuardarSolucion.style.opacity = '1'; btnGuardarSolucion.style.cursor = 'pointer'; }
        }

        if (esAdmin) {
            if (btnCerrar) { btnCerrar.disabled = estaCerrado; btnCerrar.style.opacity = estaCerrado ? '0.5' : '1'; btnCerrar.style.cursor = estaCerrado ? 'not-allowed' : 'pointer'; }
            if (btnEscalar) { btnEscalar.disabled = estaCerrado; btnEscalar.style.opacity = estaCerrado ? '0.5' : '1'; btnEscalar.style.cursor = estaCerrado ? 'not-allowed' : 'pointer'; }
            if (btnAsignar) {
                btnAsignar.disabled = estaCerrado;
                btnAsignar.style.opacity = estaCerrado ? '0.5' : '1';
                btnAsignar.style.cursor = estaCerrado ? 'not-allowed' : 'pointer';
                btnAsignar.textContent = (ticket.responsable && ticket.responsable !== 'Sin asignar') ? 'Reasignar' : 'Asignar / Reasignar';
            }
        }

        if (btnRegistrarHoras) {
            if (this.puedeRegistrarHoras()) {
                btnRegistrarHoras.style.display = 'inline-block';
                btnRegistrarHoras.disabled = estaCerrado;
                btnRegistrarHoras.style.opacity = estaCerrado ? '0.5' : '1';
                btnRegistrarHoras.style.cursor = estaCerrado ? 'not-allowed' : 'pointer';
            } else {
                btnRegistrarHoras.style.display = 'none';
            }
        }

        this.renderHistorial();
    }

    renderDesgloseHoras(ticket, visible) {
        const contenedor = document.getElementById('dt-desglose-horas');
        if (!contenedor) return;

        if (!visible) {
            contenedor.style.display = 'none';
            return;
        }
        contenedor.style.display = 'block';

        const desglose = (typeof this.model.horasPorConsultor === 'function'
            ? this.model.horasPorConsultor(this.currentTicketId)
            : null) || {};
        const autores = Object.keys(desglose);

        if (autores.length === 0) {
            contenedor.innerHTML = '<p style="color:#9CA3AF;font-size:.85rem;text-align:center;padding:10px;">Sin horas registradas aún.</p>';
            return;
        }

        contenedor.innerHTML = autores.map(autor => {
            const data = desglose[autor];
            return `
                <div style="display:flex;justify-content:space-between;align-items:center; padding: 8px 0; border-bottom: 1px solid #E5E7EB;">
                    <strong style="font-size:.9rem;color:#374151;">${this.escapeHTML(autor)}</strong>
                    <span style="font-size:.85rem;color:#DC2626;font-weight:600;">${data.total}</span>
                </div>
            `;
        }).join('');
    }

    /** modo: 'asignar' (botón Asignar / Reasignar) o 'escalar' (botón Escalar: se elige a quién pasa el ticket). */
    async abrirModalAsignacion(modo = 'asignar') {
        if (this.userRole !== 'admin') {
            alert('⛔ Solo el administrador puede reasignar tickets.');
            return;
        }
        const ticket = this.model.getTicketById(this.currentTicketId);
        if (ticket && ticket.status === 'Resuelto') return;

        this.modoModalAsignacion = modo;
        const titulo = document.getElementById('assign-modal-titulo');
        if (titulo) titulo.textContent = modo === 'escalar' ? 'Escalar ticket' : 'Asignar Consultor';
        const nota = document.getElementById('assign-modal-nota');
        if (nota) nota.style.display = modo === 'escalar' ? 'block' : 'none';
        const btnAceptar = document.getElementById('btn-confirmar-assign');
        if (btnAceptar) btnAceptar.textContent = modo === 'escalar' ? 'Escalar' : 'Aceptar';

        const modal = document.getElementById('assign-modal');
        const select = document.getElementById('select-consultor');

        if (select) {
            select.innerHTML = '<option value="" disabled selected>Cargando consultores...</option>';

            // Los consultores salen de la base de datos (empleados con rol Consultor y cuenta activa)
            let consultores = [];
            try {
                consultores = await this.model.consultores();
            } catch (error) {
                alert('No se pudo cargar la lista de consultores: ' + error.message);
                return;
            }

            select.innerHTML = consultores.length
                ? '<option value="" disabled selected>Selecciona un consultor...</option>'
                : '<option value="" disabled selected>No hay consultores activos</option>';

            consultores.forEach(c => {
                const option = document.createElement('option');
                option.value = c.id;               // se asigna por id, no por nombre
                option.textContent = c.nombre;
                select.appendChild(option);
            });

            if (ticket && ticket.idResponsable) {
                select.value = String(ticket.idResponsable);
            }
        }

        if (modal) modal.classList.add('active');
    }

    cerrarModalAsignacion() {
        const modal = document.getElementById('assign-modal');
        if (modal) modal.classList.remove('active');
    }

    async confirmarAsignacion() {
        if (this.userRole !== 'admin') {
            alert('⛔ Solo el administrador puede reasignar tickets.');
            return;
        }
        const select = document.getElementById('select-consultor');
        const idConsultor = select ? parseInt(select.value, 10) : 0;
        if (!this.currentTicketId || !idConsultor) return;
        const escalando = this.modoModalAsignacion === 'escalar';

        try {
            if (escalando) {
                await this.model.escalar(this.currentTicketId, '', idConsultor);
            } else {
                await this.model.asignarResponsable(this.currentTicketId, idConsultor);
            }
        } catch (error) {
            alert((escalando ? 'No se pudo escalar el ticket: ' : 'No se pudo asignar el ticket: ') + error.message);
            return;
        }

        this.cerrarModalAsignacion();
        this.loadTicket(this.currentTicketId);
        this.notifyChange();
        // Los avisos (campana y correo al consultor que lo recibe) los crea el servidor (asignar.php / escalar.php)
    }

    abrirModalHoras() {
        if (!this.puedeRegistrarHoras()) {
            alert('⛔ Solo consultores y administradores pueden registrar horas.');
            return;
        }
        const ticket = this.model.getTicketById(this.currentTicketId);
        if (ticket && ticket.status === 'Resuelto') {
            alert('El ticket está cerrado. No se pueden registrar horas.');
            return;
        }

        const inputH = document.getElementById('input-horas');
        const inputM = document.getElementById('input-minutos');
        const inputN = document.getElementById('input-nota-horas');

        if (inputH) inputH.value = '0';
        if (inputM) inputM.value = '0';
        if (inputN) inputN.value = '';
        
        const modal = document.getElementById('hours-modal');
        if (modal) modal.classList.add('active');
    }

    cerrarModalHoras() {
        const modal = document.getElementById('hours-modal');
        if (modal) modal.classList.remove('active');
    }

    async confirmarHoras() {
        if (!this.puedeRegistrarHoras()) {
            alert('⛔ Solo consultores y administradores pueden registrar horas.');
            return;
        }
        const h = document.getElementById('input-horas').value;
        const m = document.getElementById('input-minutos').value;
        const nota = document.getElementById('input-nota-horas').value.trim();

        if (h === '0' && m === '0') {
            alert('Por favor, ingresa al menos 1 hora o 1 minuto.');
            return;
        }
        if (!this.currentTicketId) return;

        try {
            await this.model.registrarHoras(this.currentTicketId, h, m, nota);
        } catch (error) {
            alert('No se pudieron registrar las horas: ' + error.message);
            return;
        }

        this.cerrarModalHoras();
        this.loadTicket(this.currentTicketId);
        this.notifyChange();
    }

    renderSoluciones(ticket) {
        const lista = document.getElementById('lista-soluciones');
        if (!lista) return;
        if (!ticket.soluciones || ticket.soluciones.length === 0) {
            lista.innerHTML = '<p style="color:#9CA3AF;font-size:.85rem;text-align:center;padding:10px;">Aún no hay soluciones documentadas.</p>';
        } else {
            lista.style.textAlign = 'left';
            lista.innerHTML = ticket.soluciones.map(sol => `
                <div style="margin-bottom: 12px; text-align: left;">
                    <div style="font-size: 0.75rem; color: #6B7280; margin-bottom: 4px; text-align: left;"><strong>${this.escapeHTML(sol.autor)}</strong> · ${this.escapeHTML(sol.fecha)}</div>
                    <div style="display: inline-block; background: #fff; border: 1px solid #E5E7EB; border-radius: 8px; padding: 10px; font-size: 0.9rem; color: #374151; white-space: pre-wrap; text-align: left; max-width: 100%;">${this.escapeHTML(sol.texto)}</div>
                </div>
            `).join('');
        }
    }

    renderHistorial() {
        const historial = this.model.getHistoryByTicketId(this.currentTicketId) || [];
        const chat = document.getElementById('dt-chat');
        if (chat) {
            const comentarios = historial.filter(h => h.tipo === 'comentario');
            if (comentarios.length === 0) { chat.innerHTML = '<p style="color:#9CA3AF;font-size:.85rem;text-align:center;padding:20px;">Aún no hay comentarios.</p>'; } 
            else {
                chat.innerHTML = comentarios.map(c => `
                    <div style="margin-bottom:12px;">
                        <div style="font-size:.75rem;color:#6B7280;margin-bottom:4px;"><strong>${this.escapeHTML(c.autor)}</strong> · ${this.escapeHTML(c.fecha)}</div>
                        <div style="background:#fff;border:1px solid #E5E7EB;border-radius:8px;padding:10px;font-size:.9rem;color:#374151;">${this.escapeHTML(c.accion)}</div>
                    </div>
                `).join('');
            }
            chat.scrollTop = chat.scrollHeight;
        }
        const lista = document.getElementById('dt-history-list');
        if (lista) {
            const esAdmin = this.userRole === 'admin';
            const eventos = historial.filter(h => {
                if (h.tipo === 'comentario') return false;
                if (h.tipo === 'horas' && !esAdmin) return false;
                return true;
            });

            if (eventos.length === 0) { lista.innerHTML = '<li style="color:#9CA3AF;font-size:.85rem;">Sin eventos registrados.</li>'; } 
            else {
                lista.innerHTML = eventos.map(h => `
                    <li style="margin-bottom:10px; padding-bottom:10px; border-bottom:1px solid #F3F4F6;">
                        <strong style="color:#374151;">${this.escapeHTML(h.accion)}</strong><br>
                        <span style="color:#9CA3AF;font-size:.8rem;">${this.escapeHTML(h.autor)}, ${this.escapeHTML(h.fecha)}</span>
                    </li>
                `).join('');
            }
        }
    }

    async enviarComentario() {
        if (!this.currentTicketId) return;
        const input = document.getElementById('dt-comment-input');
        const text = input ? input.value.trim() : '';
        if (!text) return;
        const ticket = this.model.getTicketById(this.currentTicketId);
        if (ticket && ticket.status === 'Resuelto') { alert('El ticket está cerrado.'); return; }

        try {
            await this.model.addComment(this.currentTicketId, text);
        } catch (error) {
            alert('No se pudo enviar el comentario: ' + error.message);
            return;
        }

        input.value = '';
        this.renderHistorial();
        this.notifyChange();
    }

    async guardarSolucion() {
        if (!this.currentTicketId) return;
        const inputSolucion = document.getElementById('dt-solucion-input');
        if (!inputSolucion) return;
        const text = inputSolucion.value.trim();
        if (!text) { alert('Escribe una solución.'); return; }

        const ticket = { ...this.model.getTicketById(this.currentTicketId) };   // copia para los avisos
        if (ticket.status === 'Resuelto') { alert('El ticket está cerrado.'); return; }

        try {
            await this.model.guardarSolucion(this.currentTicketId, text);
        } catch (error) {
            alert('No se pudo guardar la solución: ' + error.message);
            return;
        }

        inputSolucion.value = '';
        this.loadTicket(this.currentTicketId);
        this.notifyChange();
        // El aviso al cliente lo crea el servidor (solucion.php)
    }

    async escalarTicket() {
        if (this.userRole !== 'admin') {
            alert('⛔ Solo el administrador puede escalar tickets.');
            return;
        }
        if (!this.currentTicketId) return;
        // Se elige a quién pasa el ticket en la misma ventana de asignación (confirmarAsignacion lo envía)
        await this.abrirModalAsignacion('escalar');
    }

    async cerrarTicket() {
        if (this.userRole !== 'admin') {
            alert('⛔ Solo el administrador puede cerrar tickets.');
            return;
        }
        if (!this.currentTicketId) return;
        const ticket = { ...this.model.getTicketById(this.currentTicketId) };   // copia para los avisos
        if (ticket.status === 'Resuelto') return;
        if (!confirm('¿Cerrar este ticket? Todo pasará a solo lectura.')) return;

        try {
            await this.model.updateStatus(this.currentTicketId, 'Resuelto');
        } catch (error) {
            alert('No se pudo cerrar el ticket: ' + error.message);
            return;
        }

        this.loadTicket(this.currentTicketId);
        this.notifyChange();
        // Los avisos al cliente y al consultor los crea el servidor (cerrar.php)
    }

    /* ---------- Archivos adjuntos ---------- */

    renderAdjuntos(ticket) {
        const lista = document.getElementById('dt-adjuntos-list');
        if (lista) {
            const archivos = ticket.archivos || [];
            if (archivos.length === 0) {
                lista.innerHTML = '<li style="color:#9CA3AF;font-size:.85rem;">Este ticket no tiene archivos adjuntos.</li>';
            } else {
                lista.innerHTML = archivos.map(a => `
                    <li style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:8px 0;border-bottom:1px solid #F3F4F6;">
                        <div style="min-width:0;">
                            <strong style="font-size:.88rem;color:#374151;display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="${this.escapeHTML(a.name)}">${this.escapeHTML(a.name)}</strong>
                            <span style="font-size:.75rem;color:#9CA3AF;">${this.escapeHTML(a.autor)} · ${this.escapeHTML(a.fecha)}</span>
                        </div>
                        <div style="display:flex;gap:6px;flex-shrink:0;">
                            <a class="btn-secondary" href="${this.escapeHTML(a.urlVer)}" target="_blank" rel="noopener" style="text-decoration:none;font-size:.78rem;padding:5px 10px;">Ver</a>
                            <a class="btn-secondary" href="${this.escapeHTML(a.url)}" style="text-decoration:none;font-size:.78rem;padding:5px 10px;">Descargar</a>
                        </div>
                    </li>`).join('');
            }
        }

        const caja = document.getElementById('dt-adjuntar-box');
        if (caja) caja.style.display = ticket.status === 'Resuelto' ? 'none' : 'flex';
    }

    async adjuntarArchivos() {
        if (!this.currentTicketId) return;
        const input = document.getElementById('dt-adjuntos-input');
        const btn = document.getElementById('btn-dt-adjuntar');
        if (!input || input.files.length === 0) {
            alert('Selecciona al menos un archivo.');
            return;
        }
        const grande = Array.from(input.files).find(f => f.size > 10 * 1024 * 1024);
        if (grande) {
            alert(`El archivo "${grande.name}" pesa más de 10 MB.`);
            return;
        }

        if (btn) btn.disabled = true;
        try {
            await this.model.adjuntar(this.currentTicketId, input.files);
        } catch (error) {
            alert('No se pudieron adjuntar los archivos: ' + error.message);
            return;
        } finally {
            if (btn) btn.disabled = false;
        }

        input.value = '';
        this.loadTicket(this.currentTicketId);
        this.notifyChange();
        document.dispatchEvent(new CustomEvent('documentAdded'));
    }
}