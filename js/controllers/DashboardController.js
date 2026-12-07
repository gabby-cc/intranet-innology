import { DashboardView } from '../views/DashboardView.js';

export class DashboardController {
    constructor() {
        this.view = new DashboardView();
        this.init();
    }

    init() {
        // El usuario viene del servidor: login.php lo guarda y main.js lo confirma con sesion.php
        let usuario = null;
        try {
            usuario = JSON.parse(sessionStorage.getItem('innology_user'));
        } catch (error) {
            console.warn('No se pudo leer el usuario de la sesión:', error);
        }
        if (!usuario) return;

        const fecha = new Date().toLocaleDateString('es-MX', {
            weekday: 'long', day: 'numeric', month: 'long', year: 'numeric'
        });

        this.view.renderUser({
            // nombre de pila ("Juan Carlos"); si la sesión es anterior a este cambio, se usa la primera palabra
            name: usuario.nombrePila || String(usuario.nombre || '').split(' ')[0],
            role: usuario.rol === 'Solicitante' ? 'Cliente' : usuario.rol,
            date: fecha.charAt(0).toUpperCase() + fecha.slice(1)
        });
    }
}
