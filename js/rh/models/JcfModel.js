import { api } from '../api.js';

export class JcfModel {
    constructor() {
        this.lista = [];
    }

    async cargar() {
        this.lista = await api('jcf.php');
        return this.lista;
    }

    obtener(id) {
        return this.lista.find((j) => j.id === Number(id));
    }

    /** activo: 'activos' (por defecto) | 'inactivos' | 'todos' */
    porActivo(activo = 'activos') {
        if (activo === 'todos') return this.lista;
        const quiero = activo === 'inactivos' ? 0 : 1;
        return this.lista.filter((j) => Number(j.activo ?? 1) === quiero);
    }

    filtrar({ texto = '', estatus = 'todos', profesion = '', experiencia = '', activo = 'activos' } = {}) {
        const buscar = texto.toLowerCase().trim();
        const prof = profesion.toLowerCase().trim();
        const exp = experiencia.toLowerCase().trim();

        return this.porActivo(activo).filter((j) => {
            if (buscar && !`${j.nombre} ${j.apellidos}`.toLowerCase().includes(buscar)) return false;
            if (prof && !(j.profesion || '').toLowerCase().includes(prof)) return false;
            if (exp && !(j.experiencia || '').toLowerCase().includes(exp)) return false;
            if (estatus !== 'todos' && j.estatus !== estatus) return false;
            return true;
        });
    }

    // Los contadores de arriba siguen al filtro Activo/Inactivo (por defecto cuentan solo activos)
    contarPorEstatus(activo = 'activos') {
        const lista = this.porActivo(activo);
        const cuenta = (e) => lista.filter((j) => j.estatus === e).length;
        return {
            total: lista.length,
            pendientes: cuenta('Pendiente'),
            aprobados: cuenta('Aprobado'),
            rechazados: cuenta('Rechazado'),
        };
    }

    async crear(datos) {
        await api('jcf.php', { method: 'POST', body: { accion: 'crear', ...datos } });
        await this.cargar();
    }

    async actualizar(id, datos) {
        await api('jcf.php', { method: 'POST', body: { accion: 'actualizar', id, ...datos } });
        await this.cargar();
    }

    async cambiarActivo(id, activo) {
        await api('jcf.php', { method: 'POST', body: { accion: 'cambiar_activo', id, activo: String(activo) } });
        await this.cargar();
    }

    async cambiarEstatus(id, estatus) {
        await api('jcf.php', { method: 'POST', body: { accion: 'cambiar_estatus', id, estatus } });
        await this.cargar();
    }
}
