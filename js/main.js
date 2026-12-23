import { DashboardController } from './controllers/DashboardController.js';
import { DocumentController } from './controllers/DocumentController.js';
import { GlobalSearchController } from './controllers/GlobalSearchController.js';
import { TicketDetailController } from './controllers/TicketDetailController.js';
import { NotificationController } from './controllers/NotificationController.js';
import { TicketModel } from './models/TicketModel.js';
import { DocumentModel } from './models/DocumentModel.js';
import { UserModel } from './models/UserModel.js';
import { HoursController } from './controllers/HoursController.js';
import { ReportController } from './controllers/ReportController.js';
import { NoticiasInicio } from './noticias/NoticiasInicio.js';
import { pedir, esc } from './servidor.js';
import { CamposInvitacion, avisarCorreo } from './invitacionCorreo.js';

/*
 * Todo lo que se muestra viene de la base de datos (carpeta php/):
 *   sesión y permisos → php/auth/        tickets y adjuntos → php/tickets/
 *   usuarios          → php/usuarios/    documentos         → php/documentos/
 *   reuniones         → php/reuniones/   notificaciones     → php/notificaciones/
 *   reportes          → php/reportes/    Recursos Humanos   → php/rh/
 *   Comercial         → php/comercial/  (se arranca desde js/comercial/main-comercial.js)
 *   Noticias          → php/noticias/   (js/noticias/: Inicio para todos, gestión con el módulo Noticias)
 * En el navegador solo queda una copia del usuario en sessionStorage (para mostrar nombre y rol).
 */

document.addEventListener('DOMContentLoaded', async () => {

// La sesión real vive en el servidor (PHP). Se confirma con sesion.php antes de mostrar nada;
// lo que haya en sessionStorage solo se usa como copia para mostrar nombre y rol.
let currentUser = null;
try {
    const respuestaSesion = await fetch('php/auth/sesion.php', { credentials: 'same-origin' });
    const datosSesion = await respuestaSesion.json();
    if (respuestaSesion.ok && datosSesion.ok) {
        currentUser = datosSesion.data.usuario;
        sessionStorage.setItem('innology_user', JSON.stringify(currentUser));
        sessionStorage.setItem('innology_auth', 'true');
    }
} catch (error) {
    console.error('No se pudo verificar la sesión con el servidor:', error);
}

if (!currentUser || currentUser.estado === 'Inactivo') {
    sessionStorage.removeItem('innology_user');
    sessionStorage.removeItem('innology_auth');
    // Vino de un enlace a un ticket o contrato (correo): después de entrar, se abre (lo lee js/login.js)
    if (/^#(ticket|contrato)=[A-Za-z0-9-]{1,30}$/.test(window.location.hash)) {
        sessionStorage.setItem('innology_volver', window.location.hash);
    } else {
        alert('⛔ Tu cuenta ha sido desactivada o la sesión expiró.');
    }
    window.location.href = 'index.html';
    return;
}

window.currentUser = currentUser;
let noticiasInicio = null;   // noticias del Inicio (se crea con los demás controladores)

// Permisos: salen de la base de datos (roles_modulos y usuario_permisos). El código solo comprueba.
const modulos = currentUser.modulos || [];
const tieneModulo = (nombre) => modulos.includes(nombre);
const esAdminTier = tieneModulo('Administración');   // todos los tickets, usuarios, horas y reportes
const tieneRH = tieneModulo('RH');                   // módulo de Recursos Humanos
const tieneComercial = currentUser.tipo === 'empleado' && tieneModulo('Comercial');   // panel de Gestión Comercial
const tieneNoticias = currentUser.tipo === 'empleado' && tieneModulo('Noticias');     // administrar las noticias del Inicio
const nivelTickets = currentUser.nivel || null;      // 'admin' | 'consultor' | 'cliente' | null (sin acceso a tickets)
// Contratos: el módulo Contratos los gestiona; cada cliente ve y firma los suyos (php/contratos/ también lo valida)
const nivelContratos = currentUser.tipo === 'cliente' ? 'cliente' : (tieneModulo('Contratos') ? 'admin' : null);
// Id del usuario en el directorio de usuarios: "E-12" (empleado) o "C-5" (cliente)
const miIdDirectorio = (currentUser.tipo === 'cliente' ? 'C-' : 'E-') + currentUser.id;
console.log(`👤 Sesión iniciada como: ${currentUser.nombre} (${currentUser.rol})`);

    const menuUsuarios = document.querySelector('.menu-item[data-target="view-usuarios"]');
    if (menuUsuarios) {
        menuUsuarios.style.display = esAdminTier ? 'flex' : 'none';
    }

    const menuHoras = document.querySelector('.menu-item[data-target="view-dashboard"]');
    if (menuHoras) {
        menuHoras.style.display = esAdminTier ? 'flex' : 'none';
    }

    const menuReportes = document.querySelector('.menu-item[data-target="view-reportes"]');
    if (menuReportes) {
        menuReportes.style.display = esAdminTier ? 'flex' : 'none';
    }

    const menuNoticias = document.querySelector('.menu-item[data-target="view-noticias"]');
    if (menuNoticias) menuNoticias.style.display = tieneNoticias ? 'flex' : 'none';

    // Bitácora de correos de tickets: solo Administración (el servidor también lo valida)
    const menuBitacora = document.querySelector('.menu-item[data-target="view-bitacora-correos"]');
    if (menuBitacora) menuBitacora.style.display = esAdminTier ? 'flex' : 'none';

    // Submenú "Administración" (Gestión de Usuarios y Gestión de Noticias): cada opción conserva su permiso
    // de siempre; el submenú solo aparece si el usuario ve al menos una de ellas.
    const grupoAdministracion = document.getElementById('grupo-menu-administracion');
    if (grupoAdministracion) grupoAdministracion.style.display = (esAdminTier || tieneNoticias) ? '' : 'none';

    // Menú según los módulos del usuario: lo que no tiene no aparece, ni el nombre de su menú.
    const seccionRH = document.getElementById('titulo-rh')?.closest('.menu-section');
    if (seccionRH) seccionRH.style.display = tieneRH ? '' : 'none';

    const seccionComercial = document.getElementById('titulo-comercial')?.closest('.menu-section');
    if (seccionComercial) seccionComercial.style.display = tieneComercial ? '' : 'none';

    // Gestión de Soporte = módulo Tickets: tickets, documentos y calendario. Quien no lo tiene no ve ni el nombre
    // del menú (si es de Administración, solo ve ahí Horas y Reportes).
    ['view-tickets', 'view-documentos', 'view-calendario'].forEach(vista => {
        const item = document.querySelector(`.menu-item[data-target="${vista}"]`);
        if (item) item.style.display = nivelTickets ? 'flex' : 'none';
    });
    const separadorSoporte = document.getElementById('separador-menu-soporte');
    if (separadorSoporte) separadorSoporte.style.display = nivelTickets && esAdminTier ? '' : 'none';
    const grupoSoporte = document.getElementById('grupo-menu-soporte');
    if (grupoSoporte) grupoSoporte.style.display = nivelTickets || esAdminTier ? '' : 'none';

    const grupoContratos = document.getElementById('grupo-menu-contratos');
    if (grupoContratos) grupoContratos.style.display = nivelContratos ? '' : 'none';
    // Módulo Contratos: desplegable con Panel, Todos, Clientes y Nuevo · Cliente: solo "Mis contratos"
    // (se quita del todo el que no toca, para que el menú activo y los atajos no apunten a uno oculto)
    document.getElementById(nivelContratos === 'admin' ? 'menu-contratos-cliente' : 'menu-contratos-admin')?.remove();

    const userNameEl = document.querySelector('.user-text strong');
    const userRoleEl = document.querySelector('.user-text span');
    const avatarEl = document.querySelector('.avatar');

    if (userNameEl) userNameEl.textContent = currentUser.nombre;
    if (userRoleEl) userRoleEl.textContent = currentUser.rol;
    if (avatarEl) {
        const initials = currentUser.nombre.split(' ').filter(Boolean).map(n => n[0]).join('').substring(0, 2).toUpperCase();
        avatarEl.textContent = initials;
    }

    // 1. Lógica de Pestañas
    const menuItems = document.querySelectorAll('.menu-item');
    const views = document.querySelectorAll('.view-section');

    // Desplegables del menú lateral (RH, Comercial...): solo uno abierto a la vez
    function cerrarSubmenu(sub) {
        sub.style.display = 'none';
        const chev = sub.parentElement.querySelector('.chevron-icon');
        if (chev) chev.style.transform = '';
    }
    function abrirSubmenu(sub) {
        document.querySelectorAll('.submenu-list').forEach(otro => { if (otro !== sub) cerrarSubmenu(otro); });
        sub.style.display = 'block';
        const chev = sub.parentElement.querySelector('.chevron-icon');
        if (chev) chev.style.transform = 'rotate(180deg)';
        // Que se vea completo el desplegable recién abierto
        sub.parentElement.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }

    // Pantallas que se unieron en "Personal" (sql/022): los avisos viejos que apuntan a ellas abren Personal
    const VISTAS_ANTERIORES = { 'view-rh-trainees': 'view-rh-personal', 'view-rh-jcf': 'view-rh-personal', 'view-rh-expediente-jcf': 'view-rh-personal' };

    // Al refrescar la página se vuelve a la misma pantalla (va en la dirección: #tickets, #rh-personal...).
    // Las de detalle guardan además qué registro mostraban (#ticket=TK-0005, #contrato=CT-2026-0001,
    // #rh-expediente=12...): al refrescar se abre su lista y, en cuanto cargan los datos, el mismo registro.
    const modulosDetalle = {};   // controladores que se cargan aparte (contratos, RH, comercial)
    const DETALLES = {
        'view-detalle-ticket':          { clave: 'ticket',            lista: 'view-tickets',            id: () => window.ticketDetailController?.currentTicketId },
        'view-detalle-contrato':        { clave: 'contrato',          lista: 'view-contratos',          id: () => modulosDetalle.contratos?.actual?.folio },
        'view-contratos-cliente':       { clave: 'contratos-cliente', lista: 'view-contratos-clientes', id: () => modulosDetalle.contratos?.clienteActual },
        'view-rh-expediente':           { clave: 'rh-expediente',     lista: 'view-rh-personal',        id: () => modulosDetalle.personal?.expedienteId },
        'view-com-clientes-expediente': { clave: 'com-cliente',       lista: 'view-com-clientes',       id: () => modulosDetalle.comercial?.clientes?.expedienteId },
        'view-com-alianzas-expediente': { clave: 'com-alianza',       lista: 'view-com-alianzas',       id: () => modulosDetalle.comercial?.alianzas?.expedienteId },
    };
    // Lo que pedía la dirección al cargar la página: { vista, id } de una pantalla de detalle
    const detalleAlCargar = (() => {
        const m = /^#([a-z-]+)=([A-Za-z0-9-]{1,40})$/.exec(window.location.hash);
        const vista = m && Object.keys(DETALLES).find(v => DETALLES[v].clave === m[1]);
        return vista ? { vista, id: m[2] } : null;
    })();

    function switchView(targetId) {
        targetId = VISTAS_ANTERIORES[targetId] || targetId;
        // Lo que no está en los módulos del usuario no se abre (el servidor también lo valida)
        if ((targetId === 'view-dashboard' || targetId === 'view-reportes' || targetId === 'view-usuarios' || targetId === 'view-bitacora-correos') && !esAdminTier) {
            return;
        }
        if (targetId.startsWith('view-rh') && !tieneRH) {
            return;
        }
        if (targetId.startsWith('view-com-') && !tieneComercial) {
            return;
        }
        if (['view-tickets', 'view-detalle-ticket', 'view-documentos', 'view-calendario'].includes(targetId) && !nivelTickets) {
            return;
        }
        if (targetId === 'view-noticias' && !tieneNoticias) {
            return;
        }
        // Contratos: el cliente solo tiene "Mis contratos" y el detalle; el panel, clientes y nuevo son del módulo
        if ((targetId === 'view-contratos' || targetId === 'view-detalle-contrato') && !nivelContratos) {
            return;
        }
        if (targetId.startsWith('view-contratos-') && nivelContratos !== 'admin') {
            return;
        }

        menuItems.forEach(i => i.classList.remove('active'));
        views.forEach(v => v.classList.remove('active'));

        const target = document.getElementById(targetId);
        if (target) target.classList.add('active');

        const activeMenu = document.querySelector(`.menu-item[data-target="${targetId}"]`);
        if (activeMenu) {
            activeMenu.classList.add('active');
            const sub = activeMenu.closest('.submenu-list');
            if (sub) abrirSubmenu(sub);
        }

        const detalle = DETALLES[targetId];
        const idDetalle = detalle ? detalle.id() : null;
        window.location.hash = idDetalle !== null && idDetalle !== undefined && idDetalle !== ''
            ? `${detalle.clave}=${encodeURIComponent(idDetalle)}`
            : targetId.replace('view-', '');

        // Al entrar a una pantalla se vuelve a consultar el servidor (otros usuarios pueden haber cambiado algo)
        if (targetId === 'view-tickets' && typeof window.recargarTickets === 'function') window.recargarTickets();
        if (targetId === 'view-calendario' && typeof window.recargarReuniones === 'function') window.recargarReuniones();
        if (targetId === 'view-inicio' && typeof window.recargarInicio === 'function') window.recargarInicio();
        if (targetId === 'view-noticias' && typeof window.recargarGestionNoticias === 'function') window.recargarGestionNoticias();
        if (targetId === 'view-bitacora-correos') {
            if (typeof window.recargarBitacoraCorreos === 'function') window.recargarBitacoraCorreos();
            else window.abrirBitacoraAlCargar = true;   // se abrió (p. ej. por el enlace #bitacora-correos) antes de que cargara
        }
        if ((targetId === 'view-contratos' || targetId.startsWith('view-contratos-')) && typeof window.alEntrarContratos === 'function') {
            window.alEntrarContratos(targetId);
        }
    }
    window.switchView = switchView;

    menuItems.forEach(item => {
        item.addEventListener('click', (e) => {
            if (item.classList.contains('toggle-submenu')) {
                return;
            }

            e.preventDefault();

            const target = item.getAttribute('data-target');
            if (target) {
                switchView(target);
            }

            // mismo corte que css/responsive.css. Mientras la página termina de cargar todavía no existe
            // closeMobileMenu (ni el botón que abre el menú en celular), así que no hay nada que cerrar.
            if (window.innerWidth <= 1024) window.closeMobileMenu?.();
        });
    });

    document.querySelectorAll('.toggle-submenu').forEach(toggle => {
        const submenu = toggle.parentElement.querySelector('.submenu-list');
        if (!submenu) return;

        toggle.addEventListener('click', (e) => {
            e.stopPropagation();
            e.stopImmediatePropagation();
            if (submenu.style.display !== 'none') cerrarSubmenu(submenu);
            else abrirSubmenu(submenu);
        });
    });

    const hash = window.location.hash.replace('#', '');
    if (detalleAlCargar) {
        // Mientras cargan los datos se muestra la lista; el registro se abre más abajo (abrirDetalleAlCargar)
        switchView(DETALLES[detalleAlCargar.vista].lista);
    } else if (DETALLES['view-' + hash]) {
        // Pantalla de detalle sin registro (dirección vieja): su lista
        switchView(DETALLES['view-' + hash].lista);
    } else if (hash && document.getElementById('view-' + hash)) {
        switchView('view-' + hash);
    }

    // 2. Inicializar Modelos
    const ticketModel = new TicketModel();
    const documentModel = new DocumentModel();

    // Directorio de usuarios (participantes de reuniones, empresas de reportes...): viene de la base de datos
    try {
        await new UserModel().cargar();
    } catch (error) {
        console.warn('No se pudo cargar el directorio de usuarios:', error);
    }

    // Papel dentro de Tickets (lo calcula el servidor según los módulos): 'admin' | 'consultor' | 'cliente'
    const userRoleNormalized = nivelTickets || 'cliente';

    // 3. Inicializar Controladores
    if (document.getElementById('view-inicio')) new DashboardController();
    // Noticias del Inicio: las ve todo el mundo (el servidor filtra por destinatarios)
    noticiasInicio = document.getElementById('noticias-destacada') ? new NoticiasInicio() : null;
    if (tieneNoticias && document.getElementById('view-noticias')) {
        import('./noticias/NoticiasAdmin.js')
            .then(({ NoticiasAdmin }) => {
                const admin = new NoticiasAdmin({ alCambiar: () => noticiasInicio?.cargar() });
                window.recargarGestionNoticias = () => admin.cargar();
            })
            .catch(error => console.warn('⚠️ Gestión de noticias no cargada:', error));
    }
    if (document.getElementById('view-documentos')) new DocumentController(documentModel);
    else documentModel.cargar().catch(error => console.warn('No se pudieron cargar los documentos:', error));
    // Buscador de la barra superior: busca en todos los módulos del usuario (php/busqueda/buscar.php)
    window.abrirNoticia = (id) => noticiasInicio?.abrir(id);
    new GlobalSearchController();

    window.ticketDetailController = new TicketDetailController(ticketModel, userRoleNormalized, currentUser.nombre);

    if (document.getElementById('view-dashboard') && esAdminTier) {
        new HoursController();
    }

    if (document.getElementById('view-reportes') && esAdminTier) {
        new ReportController();
    }

    new NotificationController();

    if (document.getElementById('view-bitacora-correos') && esAdminTier) {
        import('./controllers/BitacoraCorreosController.js')
            .then(({ BitacoraCorreosController }) => {
                const bitacora = new BitacoraCorreosController();
                window.recargarBitacoraCorreos = () => bitacora.cargar();
                if (window.abrirBitacoraAlCargar) bitacora.cargar();
            })
            .catch(error => console.warn('⚠️ Bitácora de correos no cargada:', error));
    }

    // Contratos: se carga al entrar (al cliente se le marca en el menú cuántos tiene por firmar)
    let contratosListos = Promise.resolve(null);
    if (nivelContratos && document.getElementById('view-contratos')) {
        contratosListos = import('./controllers/ContratosController.js')
            .then(({ ContratosController }) => {
                const contratos = new ContratosController({ nivel: nivelContratos, nombre: currentUser.nombre || '' });
                modulosDetalle.contratos = contratos;
                window.recargarContratos = () => contratos.cargar();
                window.alEntrarContratos = (vista) => contratos.alEntrar(vista);
                // Si ya se abrió una pantalla de Contratos (p. ej. por #contratos-nuevo) antes de cargar el módulo
                const vista = document.querySelector('.view-section.active')?.id || '';
                if (vista === 'view-contratos' || vista.startsWith('view-contratos-')) contratos.alEntrar(vista);
                else contratos.cargar();
                return contratos;
            })
            .catch(error => { console.warn('⚠️ Módulo de contratos no cargado:', error); return null; });
    }

    if (document.getElementById('view-usuarios') && esAdminTier) {
        import('./controllers/UserController.js')
            .then(module => new module.UserController())
            .catch(error => console.warn("⚠️ Módulo de usuarios no cargado:", error));
    }

    // Botón "Limpiar" de las barras de filtros (Tickets, Usuarios, Noticias, Documentos, Calendario):
    // vacía los campos de texto, regresa cada lista a su primera opción ("Todos...") y avisa a la pantalla para que se redibuje.
    document.addEventListener('click', (e) => {
        const boton = e.target.closest('.btn-limpiar-tabla');
        if (!boton) return;
        const barra = boton.closest('.table-filters');
        if (!barra) return;
        barra.querySelectorAll('input, select').forEach(campo => {
            if (campo.tagName === 'SELECT') campo.selectedIndex = 0;
            else campo.value = '';
            campo.dispatchEvent(new Event('input', { bubbles: true }));
            campo.dispatchEvent(new Event('change', { bubbles: true }));
        });
    });

    // ✅ Lógica de los Accesos Rápidos del Inicio
    const btnQuickTicket = document.getElementById('btn-quick-ticket');
    if (btnQuickTicket) {
        if (!nivelTickets) btnQuickTicket.style.display = 'none';
        btnQuickTicket.addEventListener('click', () => {
            switchView('view-tickets');
            abrirModalTicket();
        });
    }

    // Documentos y reuniones son de Gestión de Soporte: sin ese módulo no se muestran sus accesos
    const btnQuickDocs = document.getElementById('btn-quick-docs');
    if (btnQuickDocs) {
        if (!nivelTickets) btnQuickDocs.style.display = 'none';
        btnQuickDocs.addEventListener('click', () => switchView('view-documentos'));
    }

    const btnQuickCalendar = document.getElementById('btn-quick-calendar');
    if (btnQuickCalendar) {
        if (!nivelTickets) btnQuickCalendar.style.display = 'none';
        btnQuickCalendar.addEventListener('click', () => switchView('view-calendario'));
    }

    // Sin ningún acceso rápido visible, la tarjeta no se muestra vacía
    const tarjetaAccesos = document.querySelector('.quick-access');
    if (tarjetaAccesos && ![btnQuickTicket, btnQuickDocs, btnQuickCalendar].some(b => b && b.style.display !== 'none')) {
        tarjetaAccesos.style.display = 'none';
    }

    const linkVerCalendario = document.getElementById('link-ver-calendario');
    if (linkVerCalendario && !nivelTickets) linkVerCalendario.style.display = 'none';
    if (linkVerCalendario) {
        linkVerCalendario.addEventListener('click', (e) => {
            e.preventDefault();
            switchView('view-calendario');
        });
    }

    // =============================================
    // 4. ARCHIVOS PARA ADJUNTAR AL NUEVO TICKET
    // =============================================
    let archivosTemporales = [];
    const MAX_ADJUNTO = 10 * 1024 * 1024;   // 10 MB por archivo (lo mismo valida el servidor)

    function renderFilePreview() {
        const preview = document.getElementById('file-preview');
        if (!preview) return;

        preview.innerHTML = '';
        archivosTemporales.forEach((file, index) => {
            const tag = document.createElement('div');
            tag.className = 'file-tag';
            tag.style.cssText = 'display: inline-flex; align-items: center; background: #F3F4F6; border: 1px solid #D1D5DB; border-radius: 4px; padding: 4px 8px; font-size: 0.8rem; color: #333; margin: 0 8px 8px 0;';
            tag.innerHTML = `
                <span style="max-width: 150px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-right: 8px;" title="${esc(file.name)}">${esc(file.name)}</span>
                <button type="button" onclick="window.removeTempFile(${index})" style="background: none; border: none; color: #9CA3AF; cursor: pointer; font-weight: bold; font-size: 1rem; padding: 0; line-height: 1;">✕</button>
            `;
            preview.appendChild(tag);
        });
    }

    window.removeTempFile = function(index) {
        archivosTemporales.splice(index, 1);
        renderFilePreview();
    };

    const fileInput = document.getElementById('new-ticket-files');
    if (fileInput) {
        fileInput.addEventListener('change', (e) => {
            const files = e.target.files;
            for (let i = 0; i < files.length; i++) {
                if (files[i].size > MAX_ADJUNTO) {
                    alert(`El archivo "${files[i].name}" pesa más de 10 MB y no se adjuntará.`);
                    continue;
                }
                if (!archivosTemporales.find(f => f.name === files[i].name)) {
                    archivosTemporales.push({ file: files[i], name: files[i].name });
                }
            }
            renderFilePreview();
            fileInput.value = '';
        });
    }

    // =============================================
    // 5. LÓGICA DE TICKETS (el filtro por rol lo aplica el servidor)
    // =============================================
    function claseEstado(status) {
        return status === 'En atención' ? 'atencion' : status === 'En espera' ? 'espera' : status === 'Resuelto' ? 'resuelto' : 'abierto';
    }
    function clasePrioridad(priority) {
        return ['Alta', 'Critica', 'Crítica'].includes(priority) ? 'alta' : priority === 'Media' ? 'media' : 'baja';
    }

    function renderTickets() {
        const tbody = document.getElementById('tickets-tbody');
        if (!tbody) return;
        tbody.innerHTML = '';

        const filtroTexto = document.getElementById('filter-text')?.value.toLowerCase().trim() || '';
        const filtroEstado = document.getElementById('filter-status')?.value || 'todos';
        const filtroPrioridad = document.getElementById('filter-priority')?.value || 'todas';

        const ticketsAMostrar = ticketModel.getAllTickets().filter(ticket => {
            const coincideTexto = filtroTexto === '' ||
                ticket.id.toLowerCase().includes(filtroTexto) ||
                ticket.title.toLowerCase().includes(filtroTexto);

            const estadoParaFiltro = (!ticket.responsable || ticket.responsable === 'Sin asignar') && ticket.status !== 'Resuelto'
                ? 'En espera'
                : ticket.status;

            const coincideEstado = filtroEstado === 'todos' || estadoParaFiltro === filtroEstado;
            const coincidePrioridad = filtroPrioridad === 'todas' || ticket.priority === filtroPrioridad;

            return coincideTexto && coincideEstado && coincidePrioridad;
        });

        if (ticketsAMostrar.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:30px;color:#9CA3AF;">No hay tickets para mostrar.</td></tr>';
            return;
        }

        ticketsAMostrar.forEach(ticket => {
            const tr = document.createElement('tr');
            tr.className = 'ticket-row';
            tr.dataset.id = ticket.id;
            tr.style.cursor = 'pointer';

            const priorityClass = clasePrioridad(ticket.priority);
            const statusClass = claseEstado(ticket.status);

            tr.innerHTML = `
                <td class="ticket-id">${esc(ticket.id)}</td>
                <td>${esc(ticket.title)}</td>
                <td>${esc(ticket.category)}</td>
                <td><span class="badge-priority ${priorityClass}">${esc(ticket.priority)}</span></td>
                <td><span class="badge-status ${statusClass}">${esc(ticket.status)}</span></td>
                <td>${esc(ticket.responsable || 'Sin asignar')}</td>
                <td>${esc(ticket.date)}</td>
            `;

            tr.addEventListener('click', () => abrirDrawer(ticket.id));
            tbody.appendChild(tr);
        });
    }

    // Panel lateral con el resumen del ticket
    async function abrirDrawer(folio) {
        try {
            await ticketModel.cargarDetalle(folio);   // comentarios, historial y adjuntos vienen del servidor
        } catch (error) {
            console.warn('No se pudo cargar el detalle del ticket:', error);
        }
        const ticket = ticketModel.getTicketById(folio);
        const drawer = document.getElementById('ticket-drawer');
        const overlay = document.getElementById('drawer-overlay');
        if (!ticket || !drawer || !overlay) return;

        document.getElementById('drawer-id').textContent = ticket.id;
        document.getElementById('drawer-title').textContent = ticket.title;
        document.getElementById('drawer-category').textContent = ticket.category;
        document.getElementById('drawer-solicitante').textContent = ticket.solicitante;
        document.getElementById('drawer-empresa').textContent = ticket.empresa;
        document.getElementById('drawer-date').textContent = ticket.date;
        document.getElementById('drawer-description').textContent = ticket.description;

        const statusBadge = document.getElementById('drawer-status');
        statusBadge.textContent = ticket.status;
        statusBadge.className = 'badge-status ' + claseEstado(ticket.status);

        const priorityBadge = document.getElementById('drawer-priority');
        priorityBadge.textContent = ticket.priority;
        priorityBadge.className = 'badge-priority ' + clasePrioridad(ticket.priority);

        const timeline = document.getElementById('drawer-timeline');
        if (timeline) {
            const esAdmin = userRoleNormalized === 'admin';
            const historialFiltrado = (ticketModel.getHistoryByTicketId(ticket.id) || [])
                .filter(item => !(item.tipo === 'horas' && !esAdmin));

            timeline.innerHTML = historialFiltrado.map(item => {
                const contenido = item.tipo === 'comentario'
                    ? `<p style="margin-top: 5px; font-size: 0.85rem; color: #333; background: #F3F4F6; padding: 8px; border-radius: 4px;">${esc(item.accion)}</p>`
                    : `<strong>${esc(item.accion)}</strong>`;
                return `
                    <div class="timeline-item">
                        <div class="timeline-dot ${item.tipo === 'comentario' ? 'active' : ''}"></div>
                        <div class="timeline-content">${contenido}<span>${esc(item.autor)}, ${esc(item.fecha)}</span></div>
                    </div>`;
            }).join('');
        }

        const filesList = document.getElementById('drawer-files-list');
        const filesSection = document.getElementById('drawer-files-section');
        if (filesList && filesSection) {
            const archivos = ticket.archivos || [];
            filesSection.style.display = archivos.length > 0 ? 'block' : 'none';
            filesList.innerHTML = archivos.map(a => `
                <li>
                    <div class="attachment-item">
                        <div class="attachment-info">
                            <svg viewBox="0 0 24 24"><path d="M14 2H6c-1.1 0-1.99.9-1.99 2L4 20c0 1.1.89 2 1.99 2H18c1.1 0 2-.9 2-2V8l-6-6zm2 16H8v-2h8v2zm0-4H8v-2h8v2zm-3-5V3.5L18.5 9H13z"/></svg>
                            <span class="attachment-name" title="${esc(a.name)}">${esc(a.name)}</span>
                        </div>
                        <div class="attachment-actions">
                            <a href="${esc(a.urlVer)}" target="_blank" rel="noopener" class="btn-action" title="Previsualizar" style="text-decoration:none;">
                                <svg viewBox="0 0 24 24"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z"/></svg>
                            </a>
                            <a href="${esc(a.url)}" class="btn-action" title="Descargar" style="text-decoration:none;">
                                <svg viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
                            </a>
                        </div>
                    </div>
                </li>`).join('');
        }

        drawer.classList.add('open');
        overlay.classList.add('active');

        const btnDetalle = document.getElementById('btn-ver-detalle-completo');
        if (btnDetalle) {
            btnDetalle.onclick = () => {
                drawer.classList.remove('open');
                overlay.classList.remove('active');
                if (window.ticketDetailController) {
                    window.ticketDetailController.openTicket(ticket.id);
                }
            };
        }
    }

    // Cualquier cambio en un ticket (comentario, asignación, cierre...) vuelve a pintar la lista y los contadores
    document.addEventListener('ticketUpdated', () => {
        renderTickets();
        updateBadge();
    });

    const filterText = document.getElementById('filter-text');
    const filterStatus = document.getElementById('filter-status');
    const filterPriority = document.getElementById('filter-priority');

    if (filterText) filterText.addEventListener('input', () => renderTickets());
    if (filterStatus) filterStatus.addEventListener('change', () => renderTickets());
    if (filterPriority) filterPriority.addEventListener('change', () => renderTickets());

    function updateBadge() {
        const allTickets = ticketModel.getAllTickets();

        const abiertos = allTickets.filter(t => t.status !== 'Resuelto').length;

        const badgeMenu = document.querySelector('.menu-item[data-target="view-tickets"] .badge');
        if (badgeMenu) {
            badgeMenu.textContent = abiertos;
            badgeMenu.style.display = abiertos > 0 ? 'inline-block' : 'none';
        }

        const countAbiertos = document.getElementById('count-abiertos');
        if (countAbiertos) countAbiertos.textContent = abiertos;

        const sinAsignar = allTickets.filter(t => (!t.responsable || t.responsable === 'Sin asignar') && t.status !== 'Resuelto').length;
        const countEspera = document.getElementById('count-espera');
        if (countEspera) countEspera.textContent = sinAsignar;

        const resueltos = allTickets.filter(t => t.status === 'Resuelto').length;
        const countResueltos = document.getElementById('count-resueltos');
        if (countResueltos) countResueltos.textContent = resueltos;
    }

    // Los tickets viven en la base de datos: se cargan al entrar y cada vez que se abre la vista de Tickets
    async function recargarTickets() {
        if (!nivelTickets) return;
        try {
            await ticketModel.cargar();
        } catch (error) {
            console.error('No se pudieron cargar los tickets:', error);
        }
        // avisa a quien dependa de los tickets (lista, contadores, dashboard de horas, reportes, documentos...)
        document.dispatchEvent(new CustomEvent('ticketUpdated', { detail: {} }));
        document.dispatchEvent(new CustomEvent('documentAdded'));
    }
    window.recargarTickets = recargarTickets;

    // Opciones de los formularios (tipos, prioridades, países): salen de los catálogos de la base de datos
    async function cargarCatalogosTickets() {
        try {
            const catalogos = await ticketModel.catalogos();
            const llenar = (id, valores, { vacio = null, predeterminado = null } = {}) => {
                const select = document.getElementById(id);
                if (!select) return;
                select.innerHTML = '';
                if (vacio) select.add(new Option(vacio.texto, vacio.valor));
                valores.forEach(valor => select.add(new Option(valor, valor)));
                if (predeterminado && valores.includes(predeterminado)) select.value = predeterminado;
            };
            // Sin tipo elegido de entrada: el cliente debe decir si su ticket es técnico o funcional
            llenar('new-ticket-type', catalogos.tipos, { vacio: { texto: 'Elige el tipo de ticket', valor: '' } });
            llenar('new-ticket-ambiente', catalogos.ambientes || [], { vacio: { texto: 'Elige el ambiente', valor: '' } });
            llenar('new-ticket-tipo-falla', catalogos.tiposFalla || [], { vacio: { texto: 'Elige el tipo de falla', valor: '' } });
            llenar('new-ticket-country', catalogos.paises, { vacio: { texto: 'Sin especificar', valor: '' } });
            llenar('new-ticket-priority', catalogos.prioridades, { predeterminado: 'Media' });
            llenar('filter-priority', catalogos.prioridades, { vacio: { texto: 'Todas las prioridades', valor: 'todas' } });
        } catch (error) {
            console.error('No se pudieron cargar los catálogos de tickets:', error);
        }
    }

    const drawerOverlay = document.getElementById('drawer-overlay');
    const btnCerrarDrawer = document.getElementById('btn-cerrar-drawer');

    if (drawerOverlay) {
        drawerOverlay.addEventListener('click', () => {
            document.getElementById('ticket-drawer').classList.remove('open');
            drawerOverlay.classList.remove('active');
        });
    }

    if (btnCerrarDrawer) {
        btnCerrarDrawer.addEventListener('click', () => {
            document.getElementById('ticket-drawer').classList.remove('open');
            if (drawerOverlay) drawerOverlay.classList.remove('active');
        });
    }

    // Solo crean tickets los clientes y Administración (lo mismo valida crear.php)
    const puedeCrearTickets = nivelTickets === 'cliente' || nivelTickets === 'admin';
    const btnNuevoTicket = document.getElementById('btn-nuevo-ticket');
    if (btnNuevoTicket && !puedeCrearTickets) btnNuevoTicket.style.display = 'none';
    if (btnQuickTicket && !puedeCrearTickets) btnQuickTicket.style.display = 'none';

    // Clientes activos del directorio (Administración recibe la lista completa desde php/usuarios/listar.php)
    function clientesActivos() {
        return new UserModel().getAllUsers().filter(u => u.tipo === 'cliente' && u.estado === 'Activo' && u.empresa);
    }

    // ¿El admin registra el ticket a nombre de un cliente? ('propio' | 'cliente'); el cliente siempre es 'propio'
    function ticketANombreDe() {
        if (currentUser.tipo === 'cliente') return 'propio';
        return document.querySelector('input[name="ticket-a-nombre"]:checked')?.value || 'propio';
    }

    // Llena y bloquea/desbloquea Solicitante y Empresa según a nombre de quién es el ticket
    function aplicarANombreDe() {
        const inputSolicitante = document.getElementById('new-ticket-solicitante');
        const inputEmpresa = document.getElementById('new-ticket-empresa');
        if (!inputSolicitante || !inputEmpresa) return;
        const propio = ticketANombreDe() === 'propio';
        inputSolicitante.value = propio ? (currentUser.nombre || '') : '';
        inputEmpresa.value = propio ? (currentUser.empresa || '') : '';
        inputSolicitante.readOnly = propio;
        inputEmpresa.readOnly = propio;
        inputSolicitante.placeholder = propio ? '' : 'Quién solicita (se llena con el contacto del cliente)';
        inputEmpresa.placeholder = propio ? '' : 'Elige la empresa del cliente';
        delete inputSolicitante.dataset.editado;
    }

    document.querySelectorAll('input[name="ticket-a-nombre"]').forEach(r => r.addEventListener('change', aplicarANombreDe));

    // A nombre de un cliente: al elegir la empresa se propone su contacto como solicitante (se puede cambiar)
    document.getElementById('new-ticket-solicitante')?.addEventListener('input', (e) => { e.target.dataset.editado = '1'; });
    document.getElementById('new-ticket-empresa')?.addEventListener('input', (e) => {
        const solicitante = document.getElementById('new-ticket-solicitante');
        if (ticketANombreDe() !== 'cliente' || !solicitante || solicitante.dataset.editado) return;
        const cliente = clientesActivos().find(u => u.empresa === e.target.value.trim());
        solicitante.value = cliente ? cliente.nombre : '';
    });

    // Campos del ticket según su tipo (sql/026): Técnico o Funcional. Los elementos con data-solo-tipo
    // solo se ven con ese tipo; sistema afectado y descripción son de los dos.
    const CAMPOS_TIPO_TICKET = ['new-ticket-sistema', 'new-ticket-ambiente', 'new-ticket-tipo-falla', 'new-ticket-modulo',
        'new-ticket-funcionalidad', 'new-ticket-mensaje-error', 'new-ticket-resultado-esperado'];

    function mostrarCamposTipoTicket() {
        const tipo = document.getElementById('new-ticket-type')?.value || '';
        const campos = document.getElementById('ticket-campos-tipo');
        if (campos) campos.hidden = !tipo;
        document.querySelectorAll('#ticket-modal [data-solo-tipo]').forEach(el => {
            el.style.display = el.dataset.soloTipo === tipo ? '' : 'none';
        });
        const titulo = document.getElementById('ticket-campos-titulo');
        if (titulo) titulo.textContent = tipo === 'Técnico' ? 'Datos del ticket técnico'
            : tipo === 'Funcional' ? 'Datos del ticket funcional' : 'Datos del ticket';
        const etiqueta = document.getElementById('new-ticket-description-label');
        if (etiqueta) etiqueta.textContent = tipo === 'Funcional' ? 'Descripción del problema o solicitud *' : 'Descripción del problema *';
    }
    document.getElementById('new-ticket-type')?.addEventListener('change', mostrarCamposTipoTicket);

    function abrirModalTicket() {
        const modal = document.getElementById('ticket-modal');
        if (!modal || !puedeCrearTickets) return;
        document.getElementById('new-ticket-title').value = '';
        document.getElementById('new-ticket-description').value = '';
        CAMPOS_TIPO_TICKET.forEach(id => { const el = document.getElementById(id); if (el) el.value = ''; });
        archivosTemporales = [];
        renderFilePreview();

        // Solicitante y empresa: por defecto, los del usuario con sesión activa.
        //   cliente → los suyos, fijos · admin → los suyos (Innology) o, si elige "a nombre de un cliente", los del cliente
        const grupoANombre = document.getElementById('grupo-ticket-a-nombre');
        if (grupoANombre) grupoANombre.hidden = currentUser.tipo === 'cliente';
        document.querySelectorAll('input[name="ticket-a-nombre"]').forEach(r => { r.checked = r.value === 'propio'; });
        // Sugerencias de empresa: clientes activos registrados en Gestión de Usuarios
        const listaEmpresas = document.getElementById('lista-empresas-clientes');
        if (listaEmpresas && currentUser.tipo !== 'cliente') {
            const empresas = [...new Set(clientesActivos().map(u => u.empresa))].sort((a, b) => a.localeCompare(b, 'es'));
            listaEmpresas.innerHTML = empresas.map(e => `<option value="${esc(e)}">`).join('');
        }
        aplicarANombreDe();

        document.getElementById('new-ticket-type').selectedIndex = 0;
        mostrarCamposTipoTicket();
        modal.classList.add('active');
    }

    if (btnNuevoTicket) {
        btnNuevoTicket.addEventListener('click', (e) => {
            e.preventDefault();
            abrirModalTicket();
        });
    }

    const closeModal = () => document.getElementById('ticket-modal').classList.remove('active');
    const btnCerrarModal = document.getElementById('btn-cerrar-modal');
    const btnCancelarModal = document.getElementById('btn-cancelar-modal');
    if (btnCerrarModal) btnCerrarModal.addEventListener('click', closeModal);
    if (btnCancelarModal) btnCancelarModal.addEventListener('click', closeModal);

    const btnSubmitTicket = document.getElementById('btn-submit-ticket');
    if (btnSubmitTicket) {
        btnSubmitTicket.addEventListener('click', async () => {
            const title = document.getElementById('new-ticket-title').value.trim();
            const priority = document.getElementById('new-ticket-priority').value;
            const description = document.getElementById('new-ticket-description').value.trim();
            const typeValue = document.getElementById('new-ticket-type').value;
            const empresaTicket = document.getElementById('new-ticket-empresa').value.trim();

            const valor = (id) => (document.getElementById(id)?.value || '').trim();
            const sistema = valor('new-ticket-sistema');
            const ambiente = valor('new-ticket-ambiente');
            const tipoFalla = valor('new-ticket-tipo-falla');
            const modulo = valor('new-ticket-modulo');
            const funcionalidad = valor('new-ticket-funcionalidad');
            const mensajeError = valor('new-ticket-mensaje-error');
            const resultadoEsperado = valor('new-ticket-resultado-esperado');

            // Lo mismo valida php/tickets/crear.php
            let faltante = null;
            if (title === '') faltante = 'el asunto';
            else if (!typeValue) faltante = 'el tipo de ticket (técnico o funcional)';
            else if ((typeValue === 'Técnico' || typeValue === 'Funcional') && !sistema) faltante = 'el sistema afectado';
            else if (typeValue === 'Técnico' && !ambiente) faltante = 'el ambiente (producción o pruebas)';
            else if (typeValue === 'Técnico' && !tipoFalla) faltante = 'el tipo de falla';
            else if (typeValue === 'Funcional' && !modulo) faltante = 'el módulo afectado';
            else if (typeValue === 'Funcional' && !funcionalidad) faltante = 'la funcionalidad involucrada';
            else if (description === '') faltante = typeValue === 'Funcional' ? 'la descripción del problema o solicitud' : 'la descripción del problema';
            else if (typeValue === 'Funcional' && !resultadoEsperado) faltante = 'qué se esperaba obtener';
            if (faltante) {
                alert(`Falta ${faltante}.`);
                return;
            }
            const aNombreDeCliente = ticketANombreDe() === 'cliente';
            const solicitanteTicket = document.getElementById('new-ticket-solicitante')?.value.trim() || '';
            if (aNombreDeCliente) {
                if (!clientesActivos().some(u => u.empresa === empresaTicket)) {
                    alert('Elige la empresa del cliente de la lista (debe ser un cliente activo registrado).');
                    return;
                }
                if (!solicitanteTicket) {
                    alert('Escribe quién solicita el ticket.');
                    return;
                }
            }

            const category = modulo || sistema || typeValue;
            const esTecnico = typeValue === 'Técnico';
            const esFuncional = typeValue === 'Funcional';

            // Solo se mandan los datos del tipo elegido (el servidor también descarta los del otro tipo)
            const extraData = {
                tipoTicket: typeValue,
                pais: document.getElementById('new-ticket-country').value,
                sistema,
                ambiente: esFuncional ? '' : ambiente,
                tipoFalla: esTecnico ? tipoFalla : '',
                mensajeError: esTecnico ? mensajeError : '',
                modulo: esTecnico ? '' : modulo,
                funcionalidad: esFuncional ? funcionalidad : '',
                resultadoEsperado: esFuncional ? resultadoEsperado : '',
                // El servidor vuelve a decidir: el cliente siempre usa sus datos y el ticket propio del admin los suyos
                aNombreDeCliente,
                empresa: aNombreDeCliente ? empresaTicket : (currentUser.empresa || ''),
                solicitante: aNombreDeCliente ? solicitanteTicket : (currentUser.nombre || '')
            };

            btnSubmitTicket.disabled = true;   // evita crear el mismo ticket dos veces con un doble clic
            let newTicket;
            try {
                // crea el ticket y después sube los adjuntos (php/tickets/crear.php + adjuntar.php)
                newTicket = await ticketModel.createTicket(title, category, priority, description, archivosTemporales, extraData);
            } catch (error) {
                console.error('Error al crear el ticket:', error);
                alert('No se pudo crear el ticket: ' + error.message);
                return;
            } finally {
                btnSubmitTicket.disabled = false;
            }

            if (!newTicket || !newTicket.id) {
                alert('No se pudo crear el ticket. Revisa la consola (F12).');
                return;
            }
            if (newTicket.errorAdjuntos) {
                alert(`El ticket ${newTicket.id} se creó, pero los archivos no se pudieron adjuntar: ${newTicket.errorAdjuntos}\nPuedes adjuntarlos desde el detalle del ticket.`);
            }

            renderTickets();
            updateBadge();
            document.dispatchEvent(new CustomEvent('documentAdded'));
            if (window.recargarNotificaciones) window.recargarNotificaciones();   // los avisos los crea el servidor

            archivosTemporales = [];
            renderFilePreview();
            closeModal();

            if (window.ticketDetailController) {
                window.ticketDetailController.openTicket(newTicket.id);
            }
        });
    }

    const sidebar = document.getElementById('sidebar');
    const mobileMenuBtn = document.getElementById('mobile-menu-btn');
    const overlay = document.getElementById('overlay');

    window.closeMobileMenu = function() {
        if (sidebar) sidebar.classList.remove('open');
        if (overlay) overlay.classList.remove('active');
    };

    if (mobileMenuBtn) mobileMenuBtn.addEventListener('click', () => {
        sidebar.classList.add('open');
        overlay.classList.add('active');
    });
    if (overlay) overlay.addEventListener('click', window.closeMobileMenu);

    const logoutBtn = document.querySelector('.btn-logout');
    if (logoutBtn) {
        logoutBtn.addEventListener('click', async (e) => {
            e.preventDefault();
            try {
                await fetch('php/auth/logout.php', { method: 'POST', credentials: 'same-origin' });
            } catch (error) {
                console.warn('No se pudo cerrar la sesión en el servidor:', error);
            }
            sessionStorage.removeItem('innology_auth');
            sessionStorage.removeItem('innology_user');
            window.location.href = 'index.html';
        });
    }

    const notifContainer = document.getElementById('notifications-container');
    const notifDropdown = document.getElementById('notifications-dropdown');
    const bellIcon = document.getElementById('bell-icon');

    if (bellIcon) {
        bellIcon.addEventListener('click', (e) => {
            e.stopPropagation();
            notifDropdown.classList.toggle('active');
        });
    }

    document.addEventListener('click', (e) => {
        if (notifContainer && !notifContainer.contains(e.target)) {
            notifDropdown.classList.remove('active');
        }
    });

    // =============================================
    // CALENDARIO (fechas exactas, sin desbordes)
    // =============================================

    // ==== NÚCLEO DE FECHAS (inicio) ====================================
    // Toda la lógica de fechas del calendario vive aquí. Cualquier vista
    // (mensual, semanal, diaria) debe usar estas funciones y ninguna otra.

    // ✅ Días de cada mes (febrero = 28, y 29 solo en año bisiesto)
    const DIAS_POR_MES = [31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

    function esBisiesto(anio) {
        return (anio % 4 === 0 && anio % 100 !== 0) || (anio % 400 === 0);
    }

    function diasDelMes(anio, mes) {
        return (mes === 1 && esBisiesto(anio)) ? 29 : DIAS_POR_MES[mes];
    }

    // Día de la semana del día 1 del mes: 0 = Lunes ... 6 = Domingo (la semana empieza en Lun)
    function primerDiaSemanaLunes(anio, mes) {
        const t = [0, 3, 2, 5, 0, 3, 5, 1, 4, 6, 2, 4];
        let y = anio;
        if (mes < 2) y -= 1;
        const dow = (y + Math.floor(y / 4) - Math.floor(y / 100) + Math.floor(y / 400) + t[mes] + 1) % 7; // 0 = Domingo
        return (dow + 6) % 7;
    }

    // Texto AAAA-MM-DD armado a mano (sin Date ni UTC): mismo formato que usan los eventos guardados
    function fechaISO(anio, mes, dia) {
        return `${anio}-${String(mes + 1).padStart(2, '0')}-${String(dia).padStart(2, '0')}`;
    }

    // Fecha local de un objeto Date en AAAA-MM-DD (toISOString usa UTC y a veces "salta" un día)
    function fechaLocalISO(fecha) {
        return fechaISO(fecha.getFullYear(), fecha.getMonth(), fecha.getDate());
    }

    // Celdas del mes en semanas completas de Lun a Dom:
    // { dia: null } = espacio vacío | { dia, fecha, columna } = día real (columna 0 = Lunes ... 6 = Domingo)
    function generarCeldasMes(anio, mes) {
        const celdas = [];
        const inicio = primerDiaSemanaLunes(anio, mes);
        const total = diasDelMes(anio, mes);
        for (let i = 0; i < inicio; i++) celdas.push({ dia: null, fecha: null, columna: i });
        for (let d = 1; d <= total; d++) {
            celdas.push({ dia: d, fecha: fechaISO(anio, mes, d), columna: (inicio + d - 1) % 7 });
        }
        while (celdas.length % 7 !== 0) celdas.push({ dia: null, fecha: null, columna: celdas.length % 7 });
        return celdas;
    }

    // fechaActual SIEMPRE es el día 1 del mes que se muestra
    let fechaActual = new Date();
    fechaActual = new Date(fechaActual.getFullYear(), fechaActual.getMonth(), 1);

    function irAMes(anio, mes) {
        while (mes < 0) { mes += 12; anio -= 1; }
        while (mes > 11) { mes -= 12; anio += 1; }
        fechaActual = new Date(anio, mes, 1);
    }
    // ==== NÚCLEO DE FECHAS (fin) =======================================

    // Reuniones: vienen de la base (php/reuniones/). El servidor ya filtra:
    // Administración ve todas; los demás, las que crearon y a las que los invitaron.
    let events = [];

    // Ubicación, información adicional y "Enviar invitación por correo" del formulario de reuniones
    const invReunion = document.getElementById('meeting-inv-enviar') ? new CamposInvitacion('meeting') : null;

    // A quién le llega el correo: participantes (usuarios) + correos de otras personas
    const invitadosDe = (ev) => [...(ev.participantes || []).map(p => p.nombre), ...(ev.correosExternos || [])];

    // Invitar a personas sin usuario en la intranet (un cliente solo puede invitar a personal de Innology)
    const campoExternos = document.getElementById('meeting-externos');
    if (campoExternos && currentUser.tipo === 'cliente') document.getElementById('meeting-grupo-externos').style.display = 'none';

    async function recargarReuniones() {
        try {
            const data = await pedir('php/reuniones/listar.php');
            events = data.reuniones || [];
            if (invReunion) invReunion.direccion = data.direccion || '';
        } catch (error) {
            console.error('No se pudieron cargar las reuniones:', error);
        }
        renderCalendario();
    }
    window.recargarReuniones = recargarReuniones;

    // Datos de RH para el inicio (cumpleaños y entrevistas). Solo para quien tiene el módulo RH.
    const datosRH = { personal: [], entrevistas: [] };

    async function cargarDatosRH() {
        if (!tieneRH) return;
        const [personal, entrevistas] = await Promise.allSettled([
            pedir('php/rh/personal.php?activo=todos'), pedir('php/rh/entrevistas.php')
        ]);
        if (personal.status === 'fulfilled') datosRH.personal = personal.value || [];
        if (entrevistas.status === 'fulfilled') datosRH.entrevistas = entrevistas.value || [];
    }

    // Al volver al inicio se refrescan los datos que cambian seguido
    window.recargarInicio = async () => {
        noticiasInicio?.cargar();
        try { await cargarDatosRH(); } catch (e) { console.warn('No se pudieron cargar los datos de RH:', e); }
        await recargarReuniones();
        try { renderCumpleanos(); } catch (e) { console.error('Error en Cumpleaños:', e); }
    };

    function obtenerEventosVisibles() {
        return events;
    }

    // Filtros de la pantalla Calendario (no afectan a "Próximos eventos" del Inicio)
    const sinAcentos = (t) => String(t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').trim();
    function eventosDelCalendario() {
        const texto = sinAcentos(document.getElementById('filter-cal-texto')?.value);
        const estado = document.getElementById('filter-cal-estado')?.value || '';
        const modalidad = document.getElementById('filter-cal-modalidad')?.value || '';
        return obtenerEventosVisibles().filter(ev => {
            if (estado && (ev.estado || 'Programada') !== estado) return false;
            if (modalidad && (ev.modalidad || 'Online') !== modalidad) return false;
            if (texto) {
                const enTexto = [ev.title, ev.creador, ...(ev.participantes || []).map(p => p.nombre)].map(sinAcentos).join(' ');
                if (!enTexto.includes(texto)) return false;
            }
            return true;
        });
    }
    ['filter-cal-texto', 'filter-cal-estado', 'filter-cal-modalidad'].forEach(id => {
        const campo = document.getElementById(id);
        if (campo) campo.addEventListener(campo.tagName === 'SELECT' ? 'change' : 'input', () => renderCalendario());
    });

    function getMonthName(m) {
        const meses = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
        return meses[m];
    }

    function formatoHora(hora) {
        if (!hora) return '';
        const [h, m] = hora.split(':');
        const ampm = parseInt(h, 10) >= 12 ? 'PM' : 'AM';
        const h12 = parseInt(h, 10) % 12 || 12;
        return `${h12}:${m} ${ampm}`;
    }

    function renderCalendario() {
        // Se busca DENTRO de la vista del calendario porque el módulo de RH repite estos IDs
        const mesAnioTexto = document.querySelector('#view-calendario #calendar-month-year');
        if (mesAnioTexto) {
            try {
                const year = fechaActual.getFullYear();
                const month = fechaActual.getMonth();

                mesAnioTexto.textContent = `${getMonthName(month)} ${year}`;
                document.getElementById('view-cal-month').style.display = 'block';
                document.getElementById('view-cal-list').style.display = 'none';
                dibujarMes(year, month);
                renderTablaInferior();
            } catch (e) {
                console.error('Error al dibujar el calendario:', e);
            }
        }

        try { renderProximosEventos(); } catch (e) { console.error('Error en Próximos eventos:', e); }
    }

    function dibujarMes(year, month) {
        const contenedor = document.getElementById('calendar-days');
        if (!contenedor) return;

        const eventosVisibles = eventosDelCalendario();
        const hoyStr = fechaLocalISO(new Date());

        let html = '';
        generarCeldasMes(year, month).forEach(celda => {
            if (celda.dia === null) {
                html += `<div class="calendar-cell empty"></div>`;
                return;
            }

            const htmlEventos = eventosVisibles
                .filter(e => e.date === celda.fecha && e.estado !== 'Cancelada')
                .map(ev => `<div class="event-pill jcf" title="${esc(ev.title)} - ${esc(ev.time)}">${esc(ev.time)} - ${esc(ev.title)}</div>`)
                .join('');

            html += `
                <div class="calendar-cell ${celda.fecha === hoyStr ? 'today' : ''}">
                    <span class="calendar-date-num">${celda.dia}</span>
                    ${htmlEventos}
                </div>
            `;
        });

        contenedor.innerHTML = html;
    }

    function renderTablaInferior() {
        const tbody = document.getElementById('entrevistas-tbody');
        if (!tbody) return;

        const year = fechaActual.getFullYear();
        const month = fechaActual.getMonth();
        const prefijoMes = fechaISO(year, month, 1).slice(0, 7);   // "AAAA-MM"

        const eventosDelMes = eventosDelCalendario()
            .filter(e => e.date && e.date.startsWith(prefijoMes))
            .sort((a, b) => a.date !== b.date ? a.date.localeCompare(b.date) : (a.time || '').localeCompare(b.time || ''));

        if (eventosDelMes.length === 0) {
            tbody.innerHTML = `<tr><td colspan="8" style="text-align:center;padding:40px;color:#9CA3AF;">No hay eventos programados para este mes.</td></tr>`;
            return;
        }

        tbody.innerHTML = eventosDelMes.map(ev => {
            const [anio, mesNum, dia] = ev.date.split('-');
            const fechaFormateada = `${dia} ${getMonthName(Number(mesNum) - 1).substring(0, 3).toLowerCase()} ${anio}`;

            const estado = ev.estado || 'Programada';
            let badgeEstado = 'espera';                               // Amarillo
            if (estado === 'En proceso') badgeEstado = 'atencion';    // Morado
            if (estado === 'Completada') badgeEstado = 'resuelto';    // Verde
            if (estado === 'Cancelada') badgeEstado = 'cancelada';    // Rojo

            const enlaceHTML = ev.enlace && /^https?:\/\//i.test(ev.enlace)
                ? `<a href="${esc(ev.enlace)}" target="_blank" rel="noopener" style="color:var(--primary-red); font-weight:600; font-size:0.8rem;">Link</a>`
                : '-';

            const invitados = (ev.participantes || []).map(p => p.nombre).join(', ');
            // Correos de invitación: cuántos salieron y cuántos fallaron (solo lo ve quien organiza)
            const envios = ev.envios && ev.puedeEditar
                ? `<br><span style="font-size:0.75rem;color:${ev.envios.errores ? '#B91C1C' : '#047857'};">${ev.envios.errores
                    ? `Correo: ${ev.envios.errores} sin enviar` : `Correo enviado a ${ev.envios.enviados}`}</span>` : '';
            const puedeEnviar = estado === 'Programada' && ev.date >= fechaLocalISO(new Date()) && invitadosDe(ev).length > 0;
            const accionesHTML = ev.puedeEditar
                ? `
                    <div style="display:flex; gap:5px;">
                        <button class="btn-action" title="Editar" onclick="window.editarReunion(${Number(ev.id)})">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04c.39-.39.39-1.02 0-1.41l-2.34-2.34c-.39-.39-1.02-.39-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"/></svg>
                        </button>
                        ${puedeEnviar ? `<button class="btn-action" title="Enviar o reenviar la invitación por correo" onclick="window.enviarCorreoReunion(${Number(ev.id)}, this)">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M20 4H4c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 4-8 5-8-5V6l8 5 8-5v2z"/></svg>
                        </button>` : ''}
                    </div>
                  `
                : `<span style="color:#9CA3AF; font-size:0.8rem;">-</span>`;

            return `
                <tr class="ticket-row">
                    <td><strong>${esc(ev.title)}</strong><br><span style="font-size:0.75rem;color:#6B7280;" title="${esc(invitados)}">Organiza: ${esc(ev.creador || '-')}</span>${envios}</td>
                    <td><span class="event-pill jcf" style="display:inline-block; border:none; background:transparent; padding:0; font-size: 0.75rem; font-weight: 600;">Reunión</span></td>
                    <td>${fechaFormateada}</td>
                    <td>${formatoHora(ev.time)}</td>
                    <td>${esc(ev.modalidad || 'Online')}</td>
                    <td>${enlaceHTML}</td>
                    <td><span class="badge-status ${badgeEstado}">${esc(estado)}</span></td>
                    <td>${accionesHTML}</td>
                </tr>
            `;
        }).join('');
    }

    function renderProximosEventos() {
        const cont = document.getElementById('proximos-eventos-list');
        if (!cont) return;

        const hoyStr = fechaLocalISO(new Date());

        const proximos = obtenerEventosVisibles()
            .filter(ev => ev.date && ev.date >= hoyStr && ev.estado !== 'Cancelada' && ev.estado !== 'Completada')
            .map(ev => ({ titulo: ev.title, fecha: ev.date, hora: ev.time, modalidad: ev.modalidad || 'Online' }));

        datosRH.entrevistas.forEach(ev => {
            if (ev.estatus === 'Cancelada' || ev.estatus === 'Realizada') return;
            if (Number(ev.candidato_activo ?? 1) === 0) return;   // candidato inactivo (sql/010)
            if (ev.fecha && ev.fecha >= hoyStr) {
                proximos.push({
                    titulo: `Entrevista: ${ev.candidato_nombre || 'Candidato'}`,
                    fecha: ev.fecha,
                    hora: ev.hora,
                    modalidad: ev.modalidad || 'Online'
                });
            }
        });

        const ordenados = proximos
            .sort((a, b) => a.fecha !== b.fecha ? a.fecha.localeCompare(b.fecha) : (a.hora || '').localeCompare(b.hora || ''))
            .slice(0, 4);

        if (ordenados.length === 0) {
            cont.innerHTML = `<p class="inicio-vacio">No hay eventos próximos.</p>`;
            return;
        }

        cont.innerHTML = ordenados.map(ev => {
            const [, mesNum, diaNum] = ev.fecha.split('-');
            const mes = getMonthName(Number(mesNum) - 1).substring(0, 3);
            const detalle = [formatoHora(ev.hora), ev.modalidad].filter(Boolean).join(' · ');
            return `
                <div class="inicio-evento">
                    <div class="inicio-evento-fecha"><strong>${esc(diaNum)}</strong><span>${mes}</span></div>
                    <div class="inicio-evento-texto">
                        <div class="inicio-evento-titulo">${esc(ev.titulo)}</div>
                        <div class="inicio-evento-detalle">${esc(detalle)}</div>
                    </div>
                </div>`;
        }).join('');
    }

    function renderCumpleanos() {
        const cont = document.getElementById('cumpleanos-list');
        if (!cont) return;

        const hoy = new Date();
        hoy.setHours(0, 0, 0, 0);

        // Fechas de nacimiento: Personal de RH (Trainees, JCF, internos y externos). Los usuarios del directorio no la tienen.
        // Los inactivos (sql/010) ya no aparecen.
        const activo = (p) => Number(p.activo ?? 1) === 1;
        const candidatos = datosRH.personal.filter(activo)
            .map(p => ({ nombre: `${p.nombre} ${p.apellidos || ''}`.trim(), fecha: p.fecha_nacimiento }));

        // Una persona puede estar como Trainee y como JCF: se muestra una sola vez
        const vistos = new Set();
        const unicos = candidatos.filter(c => {
            const clave = `${c.nombre.toLowerCase()}|${String(c.fecha || '').slice(0, 10)}`;
            if (vistos.has(clave)) return false;
            vistos.add(clave);
            return true;
        });

        const cumples = unicos.map(c => {
            if (!c.fecha || typeof c.fecha !== 'string') return null;
            const [, m, d] = c.fecha.substring(0, 10).split('-').map(Number);
            if (!m || !d) return null;

            let proximo = new Date(hoy.getFullYear(), m - 1, d);
            if (proximo < hoy) proximo = new Date(hoy.getFullYear() + 1, m - 1, d);
            const dias = Math.round((proximo - hoy) / 86400000);

            return { nombre: c.nombre, dia: d, mes: m - 1, dias };
        })
        .filter(c => c && c.dias <= 30)
        .sort((a, b) => a.dias - b.dias)
        .slice(0, 4);

        if (cumples.length === 0) {
            cont.innerHTML = `<p class="inicio-vacio">No hay cumpleaños próximos.</p>`;
            return;
        }

        const iniciales = (nombre) => nombre.split(/\s+/).filter(Boolean).slice(0, 2).map(p => p[0]).join('').toUpperCase();
        cont.innerHTML = cumples.map(c => `
            <div class="inicio-cumple ${c.dias === 0 ? 'hoy' : ''}">
                <div class="inicio-cumple-avatar">${esc(iniciales(c.nombre))}</div>
                <div class="inicio-cumple-texto">
                    <div class="inicio-cumple-nombre">${esc(c.nombre)}</div>
                    <div class="inicio-cumple-fecha">${c.dias === 0 ? '🎉 ¡Hoy es su cumpleaños!' : `${c.dia} de ${getMonthName(c.mes).toLowerCase()}`}</div>
                </div>
            </div>`).join('');
    }

    // Lista de invitados: directorio de usuarios activos (de la base), sin incluir al propio usuario.
    // `seleccionados` son ids del directorio ("E-12", "C-5").
    function poblarParticipantes(seleccionados = []) {
        const usuariosActivos = new UserModel().getAllUsers().filter(u => u.estado === 'Activo' && u.id !== miIdDirectorio);
        const listaParticipantes = document.querySelector('#dropdown-participantes .items');
        const anchorParticipantes = document.querySelector('#dropdown-participantes .anchor');

        if (!listaParticipantes || !anchorParticipantes) return;

        listaParticipantes.innerHTML = usuariosActivos.length === 0
            ? '<li style="color:#9CA3AF; padding:8px 12px; font-size:0.85rem;">No hay otros usuarios activos</li>'
            : usuariosActivos.map(u => {
                const detalle = u.tipo === 'cliente' ? (u.empresa || u.rol) : u.rol;
                return `<li><label><input type="checkbox" value="${esc(u.id)}" data-nombre="${esc(u.nombre)}" ${seleccionados.includes(u.id) ? 'checked' : ''}> ${esc(u.nombre)} (${esc(detalle)})</label></li>`;
            }).join('');

        const checkboxes = listaParticipantes.querySelectorAll('input[type="checkbox"]');
        const actualizarTexto = () => {
            const nombres = Array.from(checkboxes).filter(c => c.checked).map(c => c.getAttribute('data-nombre'));
            anchorParticipantes.textContent = nombres.length > 0 ? nombres.join(', ') : 'Seleccionar participantes...';
        };
        checkboxes.forEach(cb => cb.addEventListener('change', actualizarTexto));
        actualizarTexto();
    }

    const btnAgendar = document.getElementById('btn-agendar-reunion');
    const meetingModal = document.getElementById('meeting-modal');
    const btnCerrarMeeting = document.getElementById('btn-cerrar-modal-meeting');
    const btnCancelarMeeting = document.getElementById('btn-cancelar-modal-meeting');
    const btnSubmitMeeting = document.getElementById('btn-submit-meeting');

    window.editarReunion = function(id) {
        const ev = events.find(e => Number(e.id) === Number(id));
        if (!ev || !meetingModal) return;

        document.getElementById('modal-meeting-title').textContent = 'Editar reunión';
        document.getElementById('meeting-id').value = ev.id;
        document.getElementById('meeting-title').value = ev.title;
        document.getElementById('meeting-date').value = ev.date;
        document.getElementById('meeting-time').value = ev.time;
        document.getElementById('meeting-estado').value = ev.estado || 'Programada';
        document.getElementById('meeting-modalidad').value = ev.modalidad || 'Online';
        document.getElementById('meeting-enlace').value = ev.enlace || '';
        document.getElementById('meeting-date').removeAttribute('min');

        if (campoExternos) campoExternos.value = (ev.correosExternos || []).join(', ');
        invReunion?.llenar({ ubicacion: ev.ubicacion, indicaciones: ev.indicaciones });
        document.getElementById('meeting-modalidad').dispatchEvent(new Event('change'));

        poblarParticipantes((ev.participantes || []).map(p => p.id));

        meetingModal.classList.add('active');
    };

    // Botón del sobre: envía (o reenvía) la invitación a los participantes
    window.enviarCorreoReunion = async function(id, boton) {
        const ev = events.find(e => Number(e.id) === Number(id));
        if (!ev) return;
        const nombres = invitadosDe(ev).join(', ');
        if (!confirm(`¿Enviar la invitación de "${ev.title}" por correo a ${nombres}?`)) return;
        boton.disabled = true;
        try {
            const { correo } = await pedir('php/reuniones/enviar_correo.php', { method: 'POST', body: { id: ev.id } });
            avisarCorreo(correo, { guardado: false });
        } catch (error) {
            alert('No se pudo enviar el correo: ' + error.message);
        } finally {
            boton.disabled = false;
        }
        await recargarReuniones();
    };

    const selectModalidad = document.getElementById('meeting-modalidad');
    if (selectModalidad) {
        selectModalidad.addEventListener('change', (e) => {
            const groupEnlace = document.getElementById('group-meeting-enlace');
            if (groupEnlace) {
                groupEnlace.style.display = e.target.value === 'Online' ? 'block' : 'none';
            }
            invReunion?.cambiarModalidad(e.target.value === 'Presencial');
        });
    }

    // Se buscan DENTRO de #view-calendario (el módulo de RH repite estos IDs)
    const btnPrev = document.querySelector('#view-calendario #btn-prev-month');
    const btnNext = document.querySelector('#view-calendario #btn-next-month');
    const btnToday = document.querySelector('#view-calendario #btn-today');

    // ✅ Navegación por año y mes (nunca depende del día, así no se salta ni inventa meses)
    if (btnPrev) {
        btnPrev.onclick = () => {
            irAMes(fechaActual.getFullYear(), fechaActual.getMonth() - 1);
            renderCalendario();
        };
    }
    if (btnNext) {
        btnNext.onclick = () => {
            irAMes(fechaActual.getFullYear(), fechaActual.getMonth() + 1);
            renderCalendario();
        };
    }
    if (btnToday) {
        btnToday.onclick = () => {
            const hoy = new Date();
            irAMes(hoy.getFullYear(), hoy.getMonth());
            renderCalendario();
        };
    }

    const dropdownParticipantes = document.getElementById('dropdown-participantes');
    if (dropdownParticipantes) {
        const anchor = dropdownParticipantes.querySelector('.anchor');
        const items = dropdownParticipantes.querySelector('.items');
        if (anchor && items) {
            anchor.addEventListener('click', (e) => {
                e.stopPropagation();
                items.classList.toggle('visible');
                // La lista se abre dentro del modal: se desplaza para que quede completa a la vista
                if (items.classList.contains('visible')) items.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            });

            items.addEventListener('click', (e) => e.stopPropagation());
            document.addEventListener('click', () => items.classList.remove('visible'));
        }
    }

    if (btnAgendar) {
        btnAgendar.addEventListener('click', () => {
            document.getElementById('meeting-id').value = '';
            document.getElementById('modal-meeting-title').textContent = 'Agendar reunión';
            document.getElementById('meeting-title').value = '';
            document.getElementById('meeting-time').value = '10:00';
            document.getElementById('meeting-estado').value = 'Programada';
            document.getElementById('meeting-modalidad').value = 'Online';
            document.getElementById('meeting-enlace').value = '';
            document.getElementById('meeting-enlace').parentElement.style.display = 'block';
            if (campoExternos) campoExternos.value = '';
            invReunion?.llenar();
            invReunion?.cambiarModalidad(false);

            const tomorrow = new Date();
            tomorrow.setDate(tomorrow.getDate() + 1);
            const minDate = fechaLocalISO(tomorrow); // ✅ fecha local (toISOString podía adelantar un día)
            const dateInput = document.getElementById('meeting-date');
            dateInput.min = minDate;
            dateInput.value = minDate;

            poblarParticipantes([]);

            meetingModal.classList.add('active');
        });
    }

    const closeMeetingModal = () => { if (meetingModal) meetingModal.classList.remove('active'); };
    if (btnCerrarMeeting) btnCerrarMeeting.addEventListener('click', closeMeetingModal);
    if (btnCancelarMeeting) btnCancelarMeeting.addEventListener('click', closeMeetingModal);

    if (btnSubmitMeeting) {
        btnSubmitMeeting.addEventListener('click', async () => {
            const idEditando = Number(document.getElementById('meeting-id').value) || null;
            const titulo = document.getElementById('meeting-title').value.trim();
            const fecha = document.getElementById('meeting-date').value;
            const hora = document.getElementById('meeting-time').value;
            const modalidad = document.getElementById('meeting-modalidad').value;
            const participantes = Array.from(document.querySelectorAll('#dropdown-participantes .items input[type="checkbox"]:checked'))
                .map(cb => cb.value);
            const externos = (campoExternos?.value || '').trim();
            const hayInvitados = participantes.length > 0 || externos !== '';

            if (titulo === '' || fecha === '' || hora === '') {
                alert('Por favor, llena el título, la fecha y la hora.');
                return;
            }
            if (!idEditando && fecha <= fechaLocalISO(new Date())) {
                alert('No puedes agendar una reunión para hoy ni para días pasados. Debe ser con al menos 1 día de anticipación.');
                return;
            }

            const estado = document.getElementById('meeting-estado').value;
            const enlace = modalidad === 'Online' ? document.getElementById('meeting-enlace').value.trim() : '';
            const invitacion = invReunion ? invReunion.leer() : {};
            const errorInvitacion = invReunion?.validar(invitacion, {
                presencial: modalidad === 'Presencial',
                enlace,
                vigente: estado === 'Programada' && hayInvitados && fecha >= fechaLocalISO(new Date()),
            });
            if (errorInvitacion) { alert(errorInvitacion); return; }

            let correo = null;
            btnSubmitMeeting.disabled = true;
            if (invitacion.enviar_correo && hayInvitados) btnSubmitMeeting.textContent = 'Guardando y enviando…';
            try {
                ({ correo } = await pedir('php/reuniones/guardar.php', {
                    method: 'POST',
                    body: {
                        id: idEditando,
                        titulo,
                        fecha,
                        hora,
                        estado,
                        modalidad,
                        enlace,
                        ubicacion: invitacion.ubicacion,
                        indicaciones: invitacion.indicaciones,
                        correos_externos: externos,
                        enviar_correo: invitacion.enviar_correo,
                        participantes
                    }
                }));
            } catch (error) {
                alert('No se pudo guardar la reunión: ' + error.message);
                return;
            } finally {
                btnSubmitMeeting.disabled = false;
                btnSubmitMeeting.textContent = 'Guardar';
            }
            // Sin participantes no hay a quién escribirle: no hace falta avisar nada
            if (hayInvitados || correo?.estado !== 'omitido') avisarCorreo(correo);

            const [anio, mes] = fecha.split('-').map(Number);
            irAMes(anio, mes - 1);   // ✅ siempre día 1 del mes de la reunión
            closeMeetingModal();
            document.getElementById('meeting-id').value = '';
            await recargarReuniones();
            // los avisos a los invitados los crea el servidor
        });
    }

    // ✅ Carga inicial: tickets, reuniones y datos del inicio
    if (nivelTickets) {
        await cargarCatalogosTickets();
        await recargarTickets();
    }
    try { await cargarDatosRH(); } catch (e) { console.warn('No se pudieron cargar los datos de RH:', e); }
    await recargarReuniones();
    try { renderCumpleanos(); } catch (e) { console.error('Error en Cumpleaños:', e); }

    // Enlace directo a un ticket (viene en los correos) o página refrescada en su detalle: intranet.html#ticket=TK-0005
    const folioDelEnlace = detalleAlCargar?.vista === 'view-detalle-ticket' ? detalleAlCargar.id : null;
    if (folioDelEnlace) {
        if (nivelTickets && window.ticketDetailController && ticketModel.getTicketById(folioDelEnlace)) {
            await window.ticketDetailController.openTicket(folioDelEnlace);
        } else {
            alert(`⛔ El ticket ${folioDelEnlace} no existe o no tienes acceso a él.`);
            if (nivelTickets) switchView('view-tickets');
        }
    }

    // Enlace directo a un contrato (viene en los correos) o página refrescada en su detalle: intranet.html#contrato=CT-2026-0001
    const contratoDelEnlace = detalleAlCargar?.vista === 'view-detalle-contrato' ? detalleAlCargar.id : null;
    if (contratoDelEnlace) {
        const contratos = await contratosListos;
        if (contratos) await contratos.abrirPorFolio(contratoDelEnlace);
        else alert(`⛔ El contrato ${contratoDelEnlace} no existe o no tienes acceso a él.`);
    }

    // Página refrescada en la ficha de un cliente de Contratos: #contratos-cliente=6
    if (detalleAlCargar?.vista === 'view-contratos-cliente') {
        const contratos = await contratosListos;
        if (contratos) {
            if (!contratos.cliente(detalleAlCargar.id)) await contratos.cargar();
            if (contratos.cliente(detalleAlCargar.id)) contratos.abrirCliente(detalleAlCargar.id);
        }
    }

    // Cambios hechos en las pantallas de RH: se actualiza el inicio
    window.addEventListener('rhDataUpdated', () => {
        try { renderProximosEventos(); } catch (e) { console.error('Error en Próximos eventos:', e); }
        try { renderCumpleanos(); } catch (e) { console.error('Error en Cumpleaños:', e); }
    });

    // =============================================
    // MÓDULO DE RECURSOS HUMANOS (solo con el módulo RH)
    // =============================================
    if (tieneRH && document.getElementById('view-rh-inicio')) {
        Promise.all([
            import('./rh/controllers/PersonalController.js'),
            import('./rh/controllers/EntrevistaController.js'),
            import('./rh/controllers/HorasController.js'),
            import('./rh/controllers/DocumentoController.js'),
            import('./rh/controllers/AsistenciaJcfController.js'),
            import('./rh/rangoRapido.js'),
        ]).then(([{ PersonalController }, { EntrevistaController }, { HorasController }, { DocumentoController }, { AsistenciaJcfController }, { conectarPantallaHoras }]) => {
            conectarPantallaHoras();   // pestañas y botones de fechas de "Registro de Horas"
            // Personal por tipo (sql/022). Los ids son id_personal, únicos entre todos los tipos.
            const trainees = [];
            const jcfData = [];

            // En los formularios solo se ofrecen los activos (sql/010). Con "incluirId" se agrega también esa persona
            // aunque esté inactiva (p. ej. al editar un registro suyo o programar desde su expediente).
            const soloActivos = (lista, incluirId = null) => lista
                .filter(c => Number(c.activo ?? 1) === 1 || (incluirId && Number(c.id) === Number(incluirId)))
                .map(c => ({ id: Number(c.id), nombre: `${c.nombre} ${c.apellidos}`, correo: c.correo || '' }));

            const rhEntrevistas = new EntrevistaController({
                obtenerCandidatos: (tipo, incluirId = null) => soloActivos(tipo === 'Trainee' ? trainees : jcfData, incluirId),
            });

            const rhHoras = new HorasController({
                obtenerTrainees: (incluirId = null) => soloActivos(trainees, incluirId),
                // El Excel del checador también trae a los JCF: su asistencia va a rhAsistencia
                obtenerJovenes: () => soloActivos(jcfData),
                existeAsistencia: (jovenId, fecha) => !!rhAsistencia.model.delDia(jovenId, fecha),
                alImportarJcf: (ultimaFecha) => rhAsistencia.mostrarSemanaDe(ultimaFecha),
            });

            // JCF: asistencia y retardos, sin conteo de horas
            const rhAsistencia = new AsistenciaJcfController({
                obtenerJovenes: (incluirId = null) => soloActivos(jcfData, incluirId),
            });

            // Al marcar a alguien Activo / Inactivo, Entrevistas y Horas (que traen ese dato del servidor) se recargan,
            // igual que las entrevistas de "Próximos eventos" del Inicio
            window.addEventListener('rhActivoCambiado', async () => {
                rhEntrevistas.cargar();
                rhHoras.cargar();
                rhAsistencia.cargar();
                try {
                    datosRH.entrevistas = await pedir('php/rh/entrevistas.php') || [];
                    renderProximosEventos();
                } catch (e) { console.warn('No se pudieron recargar las entrevistas del Inicio:', e); }
            });

            // El botón "Subir plantilla" y los botones del modal los maneja DocumentoController/DocumentoView
            const rhDocumentos = new DocumentoController();

            const personal = new PersonalController({
                navegar: (vista) => { window.switchView(vista); },
                // Cada tipo llena solo las pestañas que tiene su expediente
                alAbrirExpediente: ({ id, tipo }) => {
                    if (tipo === 'Trainee' || tipo === 'JCF') rhEntrevistas.mostrarEnExpediente(tipo, id);
                    if (tipo === 'Trainee') rhHoras.mostrarEnExpediente(id);
                    if (tipo === 'JCF') rhAsistencia.mostrarEnExpediente(id);
                    rhDocumentos.mostrarEnExpediente(tipo, id);
                },
                alCambiar: (lista) => {
                    trainees.splice(0, trainees.length, ...lista.filter(p => p.tipo === 'Trainee'));
                    jcfData.splice(0, jcfData.length, ...lista.filter(p => p.tipo === 'JCF'));
                    datosRH.personal = [...lista];   // para los cumpleaños del inicio
                    rhAsistencia.pintarSemana();   // el resumen semanal lista a los jóvenes activos
                },
            });
            modulosDetalle.personal = personal;

            // Página refrescada en un expediente: #rh-expediente=12
            if (detalleAlCargar?.vista === 'view-rh-expediente') {
                const id = Number(detalleAlCargar.id);
                (async () => {
                    if (!personal.model.obtener(id)) await personal.model.cargar();
                    if (personal.model.obtener(id)) await personal.mostrarExpediente(id);
                })().catch(e => console.warn('No se pudo reabrir el expediente:', e));
            }
        }).catch(error => console.error('⚠️ No se pudo cargar el módulo de Recursos Humanos:', error));
    }

    // =============================================
    // MÓDULO COMERCIAL (solo con el módulo Comercial)
    // =============================================
    if (tieneComercial && document.getElementById('view-com-clientes')) {
        import('./comercial/main-comercial.js')
            .then(({ iniciarComercial }) => iniciarComercial({
                // (vista, menu): las pantallas de expediente marcan en el menú la cartera de la que vienen
                navegar: (vista, menu) => {
                    window.switchView(vista);
                    if (menu && menu !== vista) {
                        document.querySelector(`.menu-item[data-target="${menu}"]`)?.classList.add('active');
                    }
                },
            }))
            .then(async (comercial) => {
                if (!comercial || typeof comercial !== 'object') return;
                modulosDetalle.comercial = comercial;
                // Página refrescada en un expediente: #com-cliente=3 / #com-alianza=3
                if (detalleAlCargar?.vista === 'view-com-clientes-expediente') await comercial.clientes.abrirExpediente(Number(detalleAlCargar.id));
                if (detalleAlCargar?.vista === 'view-com-alianzas-expediente') await comercial.alianzas.abrirExpediente(Number(detalleAlCargar.id));
            })
            .catch(error => console.error('⚠️ No se pudo cargar el módulo Comercial:', error));
    }

}); // Fin del DOMContentLoaded
