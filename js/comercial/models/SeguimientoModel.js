import { api } from '../api.js';

/* Historial de seguimiento de una empresa. tipo = 'cliente' | 'alianza' */
export class SeguimientoModel {
    constructor(tipo) {
        this.tipo = tipo;
        this.lista = [];
    }

    async cargar(idEmpresa) {
        this.lista = await api(`seguimiento.php?tipo=${this.tipo}&id=${Number(idEmpresa)}`);
        return this.lista;
    }

    async agregar(idEmpresa, { comentario, id_intento, id_status_comercial }) {
        await api('seguimiento.php', {
            method: 'POST',
            body: { accion: 'agregar', tipo: this.tipo, id: idEmpresa, comentario, id_intento, id_status_comercial },
        });
        return this.cargar(idEmpresa);
    }
}
