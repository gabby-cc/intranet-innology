import { api } from '../api.js';

export class AlianzaModel {
    constructor() {
        this.lista = [];
    }

    async cargar() {
        this.lista = await api('alianzas.php');
        return this.lista;
    }

    obtener(id) {
        return this.lista.find((c) => c.id === Number(id));
    }

    filtrar({ texto = '', pais = '', tipo = '', status = '', intento = '', desde = '', hasta = '' } = {}) {
        const buscar = texto.toLowerCase().trim();
        return this.lista.filter((c) => {
            if (buscar && !`${c.empresa} ${c.contacto_nombre || ''}`.toLowerCase().includes(buscar)) return false;
            if (pais && !c.paises.some((p) => String(p.id) === pais)) return false;
            if (tipo && String(c.id_tipo_alianza) !== tipo) return false;
            if (status && String(c.id_status_comercial) !== status) return false;
            if (intento && String(c.id_intento) !== intento) return false;
            if (desde && (c.fecha || '') < desde) return false;
            if (hasta && (c.fecha || '') > hasta) return false;
            return true;
        });
    }

    contarPorStatus() {
        const cuenta = (nombre) => this.lista.filter((c) => c.status === nombre).length;
        return {
            total: this.lista.length,
            efectivo: cuenta('Efectivo'),
            espera: cuenta('En espera'),
            propuesta: cuenta('Propuesta'),
        };
    }

    async crear(datos) {
        const { id } = await api('alianzas.php', { method: 'POST', body: { accion: 'crear', ...datos } });
        await this.cargar();
        return id;
    }

    async actualizar(id, datos) {
        await api('alianzas.php', { method: 'POST', body: { accion: 'actualizar', id, ...datos } });
        await this.cargar();
    }

    async cambiarStatus(id, idStatus) {
        await api('alianzas.php', { method: 'POST', body: { accion: 'cambiar_status', id, id_status_comercial: idStatus } });
        await this.cargar();
    }

    async eliminar(id) {
        await api('alianzas.php', { method: 'POST', body: { accion: 'eliminar', id } });
        await this.cargar();
    }
}
