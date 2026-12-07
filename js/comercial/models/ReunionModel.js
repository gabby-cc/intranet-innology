import { api } from '../api.js';

export class ReunionModel {
    constructor() {
        this.lista = [];
        this.opciones = { clientes: [], alianzas: [], responsables: [] };
    }

    async cargar() {
        this.lista = await api('reuniones.php');
        return this.lista;
    }

    // Empresas de ambas carteras y responsables posibles (se recarga al abrir el formulario)
    async cargarOpciones() {
        this.opciones = await api('reuniones.php?opciones=1');
        return this.opciones;
    }

    // Reuniones de una sola empresa (para su expediente). No toca this.lista.
    porEmpresa(tipo, id) {
        return api(`reuniones.php?tipo=${encodeURIComponent(tipo)}&id=${Number(id)}`);
    }

    obtener(id) {
        return this.lista.find((r) => r.id === Number(id));
    }

    filtrar({ texto = '', tipo = '', responsable = '', estatus = '' } = {}) {
        const buscar = texto.toLowerCase().trim();
        return this.lista.filter((r) => {
            if (buscar && !`${r.empresa} ${r.titulo}`.toLowerCase().includes(buscar)) return false;
            if (tipo && r.tipo_cartera !== tipo) return false;
            if (responsable && String(r.id_usuario_responsable) !== responsable) return false;
            if (estatus && r.estatus !== estatus) return false;
            return true;
        });
    }

    async crear(datos) {
        const { id } = await api('reuniones.php', { method: 'POST', body: { accion: 'crear', ...datos } });
        await this.cargar();
        return id;
    }

    async actualizar(id, datos) {
        await api('reuniones.php', { method: 'POST', body: { accion: 'actualizar', id, ...datos } });
        await this.cargar();
    }

    async cambiarEstatus(id, estatus) {
        await api('reuniones.php', { method: 'POST', body: { accion: 'cambiar_estatus', id, estatus } });
        await this.cargar();
    }
}
