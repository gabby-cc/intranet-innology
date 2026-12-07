import { api } from '../api.js';

/* Datos del tablero de Inicio (todo lo calcula inicio.php) */
export class InicioModel {
    constructor() {
        this.datos = {
            resumen: { clientes: 0, alianzas: 0, pendientes: 0, reuniones: 0, documentos: 0, dias_sin_seguimiento: 7, dias_proximas: 7 },
            proximas: [], seguimientos: [], pendientes: [], notificaciones: [],
        };
    }

    async cargar() {
        this.datos = await api('inicio.php');
        return this.datos;
    }
}
