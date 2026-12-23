import { api } from './api.js';
import { CatalogoModel } from './models/CatalogoModel.js';
import { ClienteController } from './controllers/ClienteController.js';
import { AlianzaController } from './controllers/AlianzaController.js';
import { CalendarioController } from './controllers/CalendarioController.js';
import { DocumentoController } from './controllers/DocumentoController.js';
import { CatalogoController } from './controllers/CatalogoController.js';

/* =========================================
   PANEL COMERCIAL DENTRO DE LA INTRANET
   La intranet (js/main.js) ya se encarga del menú lateral, el cambio de pantalla, la fecha,
   el usuario del encabezado y la campana. Aquí solo se arrancan los módulos de Comercial.
   main.js llama a esta función únicamente si el usuario tiene el módulo "Comercial".
   ========================================= */

/**
 * @param navegar (vista, menu) => cambia de pantalla y marca en el menú la opción "menu"
 */
export async function iniciarComercial({ navegar }) {

    /* ---------- 1. Usuario que inició sesión (el servidor valida el módulo Comercial) ---------- */
    let sesion = { esAdmin: false, nombre: '', rol: '' };
    try {
        sesion = await api('sesion.php');
    } catch (e) {
        console.error('Comercial: no se pudo leer la sesión:', e);
        return null;
    }

    // Lo que solo ve el Administrador (el servidor también lo valida)
    document.querySelectorAll('.solo-admin').forEach((el) => { el.hidden = !sesion.esAdmin; });

    /* ---------- 2. Catálogos y módulos ---------- */
    const catalogos = new CatalogoModel();
    try {
        await catalogos.cargar();
    } catch (e) {
        alert('No se pudieron cargar los catálogos: ' + e.message);
    }

    const clientes = new ClienteController({ catalogos, sesion, navegar });
    const alianzas = new AlianzaController({ catalogos, sesion, navegar });
    new CalendarioController({ sesion });
    new DocumentoController({ sesion });

    // El "Inicio comercial" (InicioController) no se usa dentro de la intranet: se decidió quitar esa pantalla.

    // Cuando el Administrador cambia un catálogo, Clientes y Alianzas vuelven a llenar sus desplegables
    new CatalogoController({
        catalogos,
        alActualizar: () => {
            clientes.view.llenarCatalogos(catalogos);
            alianzas.view.llenarCatalogos(catalogos);
        },
    });

    // La intranet los usa para volver a abrir un expediente al refrescar la página
    return { clientes, alianzas };
}
