import { api } from './api.js';
import { CatalogoModel } from './models/CatalogoModel.js';
import { ClienteController } from './controllers/ClienteController.js';
import { AlianzaController } from './controllers/AlianzaController.js';
import { CalendarioController } from './controllers/CalendarioController.js';
import { DocumentoController } from './controllers/DocumentoController.js';
import { CatalogoController } from './controllers/CatalogoController.js';
import { InicioController } from './controllers/InicioController.js';

/* =========================================
   PANEL COMERCIAL - NAVEGACIÓN E INICIO DE CADA MÓDULO
   ========================================= */

document.addEventListener('DOMContentLoaded', async () => {

    /* ---------- 1. Navegación del menú lateral ---------- */
    const menuItems = document.querySelectorAll('.menu-item');
    const views = document.querySelectorAll('.view-section');

    function showView(targetId) {
        views.forEach((v) => v.classList.remove('active'));
        const target = document.getElementById(targetId);
        if (target) {
            target.classList.add('active');
            const main = document.querySelector('.main-content');
            if (main) main.scrollTop = 0;
        }
    }

    function marcarMenuActivo(targetId) {
        menuItems.forEach((i) => i.classList.remove('active'));
        document.querySelector(`.menu-item[data-target="${targetId}"]`)?.classList.add('active');
    }

    let inicio = null;   // se crea más abajo; se recarga cada vez que se vuelve a esa pantalla

    menuItems.forEach((item) => {
        item.addEventListener('click', (e) => {
            e.preventDefault();
            const targetId = item.getAttribute('data-target');
            if (!targetId) return;
            if (targetId === 'view-com-inicio') inicio?.cargar();
            marcarMenuActivo(targetId);
            showView(targetId);
            document.getElementById('sidebar')?.classList.remove('open');
            document.getElementById('overlay')?.classList.remove('active');
        });
    });

    // Menú móvil
    const mobileBtn = document.getElementById('mobile-menu-btn');
    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('overlay');
    if (mobileBtn && sidebar && overlay) {
        mobileBtn.addEventListener('click', () => { sidebar.classList.toggle('open'); overlay.classList.toggle('active'); });
        overlay.addEventListener('click', () => { sidebar.classList.remove('open'); overlay.classList.remove('active'); });
    }

    /* ---------- 2. Fecha actual en el encabezado ---------- */
    const fecha = document.getElementById('fecha-hoy');
    if (fecha) {
        fecha.textContent = new Date().toLocaleDateString('es-MX', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
    }

    /* ---------- 3. Usuario que inició sesión ---------- */
    let sesion = { esAdmin: false, nombre: '', rol: '' };
    try {
        sesion = await api('sesion.php');
        document.getElementById('user-nombre').textContent = sesion.nombre;
        document.getElementById('user-rol').textContent = sesion.rol;
        document.getElementById('user-avatar').textContent = sesion.nombre.split(' ').map((p) => p[0]).slice(0, 2).join('').toUpperCase();
    } catch (e) {
        console.error(e);
    }

    // Lo que solo ve el Administrador (el servidor también lo valida)
    document.querySelectorAll('.solo-admin').forEach((el) => { el.hidden = !sesion.esAdmin; });

    /* ---------- 4. Catálogos y módulos ---------- */
    const catalogos = new CatalogoModel();
    try {
        await catalogos.cargar();
    } catch (e) {
        alert('No se pudieron cargar los catálogos: ' + e.message);
    }

    const navegar = (vista, menu) => { showView(vista); marcarMenuActivo(menu); };

    const clientes = new ClienteController({ catalogos, sesion, navegar });
    const alianzas = new AlianzaController({ catalogos, sesion, navegar });
    const calendario = new CalendarioController({ sesion });
    new DocumentoController({ sesion });

    // Inicio: tarjetas, próximas reuniones, seguimientos recientes y notificaciones
    inicio = new InicioController({
        sesion,
        navegar,
        abrirReunion: (id) => calendario.abrirReunion(id),
        abrirExpediente: (tipo, id) => (tipo === 'Cliente' ? clientes : alianzas).abrirExpediente(id),
    });

    // Cuando el Administrador cambia un catálogo, Clientes y Alianzas vuelven a llenar sus desplegables
    new CatalogoController({
        catalogos,
        alActualizar: () => {
            clientes.view.llenarCatalogos(catalogos);
            alianzas.view.llenarCatalogos(catalogos);
        },
    });
});
