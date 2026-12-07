import { InicioModel } from '../models/InicioModel.js';
import { InicioView } from '../views/InicioView.js';

const CADA_MS = 60000;   // las notificaciones se refrescan cada minuto

export class InicioController {
    /**
     * @param sesion          { id, nombre, ... } usuario que usa el panel
     * @param navegar         (vista, menu) => cambia de pantalla
     * @param abrirReunion    (id) => abre el detalle de una reunión (lo resuelve el Calendario)
     * @param abrirExpediente (tipo, id) => abre el expediente de un cliente o una alianza
     */
    constructor({ sesion, navegar, abrirReunion, abrirExpediente }) {
        this.model = new InicioModel();
        this.view = new InicioView();
        this.sesion = sesion;
        this.navegar = navegar;
        this.abrirReunion = abrirReunion;
        this.abrirExpediente = abrirExpediente;
        this.leidas = this.leerLeidas();

        const v = this.view;
        v.renderSaludo(sesion.nombre);
        v.alClicTarjeta((destino, accion) => this.clicTarjeta(destino, accion));
        v.alClicProxima((id) => this.abrirReunion(id));
        v.alClicEmpresa((tipo, id) => { v.cerrarPendientes(); this.abrirExpediente(tipo, id); });
        v.alClicVerCalendario(() => this.navegar('view-com-calendario', 'view-com-calendario'));
        v.alCerrarPendientes(() => v.cerrarPendientes());
        v.alAlternarNotificaciones(() => v.alternarNotificaciones());
        v.alClicNotificacion((clave, idReunion) => this.clicNotificacion(clave, idReunion));
        v.alMarcarLeidas(() => this.marcarTodasLeidas());

        this.cargar();
        this.temporizador = setInterval(() => this.cargar(), CADA_MS);
    }

    detener() { clearInterval(this.temporizador); }

    async cargar() {
        try {
            const d = await this.model.cargar();
            this.view.renderResumen(d.resumen);
            this.view.renderProximas(d.proximas);
            this.view.renderSeguimientos(d.seguimientos);
            this.view.renderPendientes(d.pendientes, d.resumen.dias_sin_seguimiento);
            this.pintarNotificaciones();
        } catch (e) {
            this.view.mostrarError(e.message);
        }
    }

    clicTarjeta(destino, accion) {
        if (accion === 'pendientes') this.view.abrirPendientes();
        else if (destino) this.navegar(destino, destino);
    }

    /* ---------- Notificaciones: "leídas" se recuerdan en este navegador, por usuario ---------- */
    get claveAlmacen() { return `innology_com_leidas_${this.sesion.id ?? 'x'}`; }

    leerLeidas() {
        try {
            return new Set(JSON.parse(localStorage.getItem(this.claveAlmacen) || '[]'));
        } catch {
            return new Set();
        }
    }

    guardarLeidas() {
        try {
            // solo se conservan las últimas 200 para que no crezca sin límite
            localStorage.setItem(this.claveAlmacen, JSON.stringify([...this.leidas].slice(-200)));
        } catch { /* sin almacenamiento: las notificaciones solo se marcan en esta sesión */ }
    }

    pintarNotificaciones() {
        this.view.renderNotificaciones(this.model.datos.notificaciones, this.leidas);
    }

    clicNotificacion(clave, idReunion) {
        this.leidas.add(clave);
        this.guardarLeidas();
        this.pintarNotificaciones();
        this.view.cerrarNotificaciones();
        this.abrirReunion(idReunion);
    }

    marcarTodasLeidas() {
        this.model.datos.notificaciones.forEach((n) => this.leidas.add(n.clave));
        this.guardarLeidas();
        this.pintarNotificaciones();
    }
}
